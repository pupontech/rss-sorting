<?php
declare(strict_types=1);

require_once __DIR__ . '/ArticleTopicsClassifier.php';
require_once __DIR__ . '/ArticleTopicsLlmClient.php';
require_once __DIR__ . '/ArticleTopicsFeedbackStore.php';
require_once __DIR__ . '/ArticleTopicsAdvisor.php';
require_once __DIR__ . '/ArticleTopicsLocalModel.php';

/** Bounded, read-only preview and explicitly requested provider/backfill admin actions. */
final class ArticleTopicsAdmin {
	/** @return array<string,array{message:string,count:int,first_at:int}> */
	public static function failureNotices(string $extensionUserPath): array {
		$statePath = rtrim($extensionUserPath, '/\\') . '/state.json';
		$raw = is_file($statePath) ? file_get_contents($statePath) : false;
		$failures = $raw === false ? [] : (json_decode($raw, true)['failures'] ?? []);
		if (!is_array($failures)) { return []; }
		$notices = [];
		foreach ($failures as $failure) {
			$reason = $failure['reason'] ?? '';
			if (!in_array($reason, ['authentication', 'quota'], true) && empty($failure['exhausted'])) { continue; }
			$message = match ($reason) {
				'authentication' => 'The AI provider rejected access. Check the provider URL and API key.',
				'quota' => 'The AI provider reported exhausted credits or a usage limit.',
				'temporary' => 'The AI provider could not be reached after retries.',
				'response' => 'The AI provider returned an error after retries.',
				default => 'Article classification failed after retries.',
			};
			$group = in_array($reason, ['authentication', 'quota', 'temporary', 'response'], true) ? $reason : 'classification';
			$first = (int)($failure['first_at'] ?? 0);
			$notice = $notices[$group] ?? ['message' => $message, 'count' => 0, 'first_at' => $first];
			$notice['count']++;
			$notice['first_at'] = min($notice['first_at'], $first);
			$notices[$group] = $notice;
		}
		return $notices;
	}

	public static function diagnostics(string $extensionUserPath): array {
		$statePath = rtrim($extensionUserPath, '/\\') . '/state.json';
		$state = is_file($statePath) ? json_decode((string)file_get_contents($statePath), true) : [];
		if (!is_array($state)) { $state = []; }
		$failures = is_array($state['failures'] ?? null) ? $state['failures'] : [];
		$cache = is_array($state['cache'] ?? null) ? $state['cache'] : [];
		$methods = ['keywords'=>0,'hybrid'=>0,'llm'=>0,'local_model'=>0];
		foreach ($cache as $result) { if (is_array($result) && isset($methods[$result['method'] ?? ''])) { $methods[$result['method']]++; } }
		if (is_array($state['metrics']['methods'] ?? null)) { foreach (array_keys($methods) as $method) { $methods[$method] = (int)($state['metrics']['methods'][$method] ?? 0); } }
		$totalMethods = array_sum($methods);
		$recent = [];
		foreach (array_slice(array_reverse($failures, true), 0, 10, true) as $id=>$failure) {
			if (!is_array($failure)) { continue; }
			$recent[] = ['entry_id'=>(string)$id,'attempts'=>(int)($failure['attempts'] ?? 0),'last_error'=>mb_substr((string)($failure['last_error'] ?? ''),0,300)];
		}
		return ['counts'=>['pending'=>count($state['pending'] ?? []),'processed'=>count($state['processed_ids'] ?? []),'failed'=>count($failures)],'methods'=>$methods,'llm_share'=>$totalMethods === 0 ? 0.0 : round(($methods['hybrid'] + $methods['llm']) * 100 / $totalMethods, 1),'recent_failures'=>$recent,
			'trial_started_at' => (int)($state['trial_started_at'] ?? 0), 'trial_articles' => count($state['trial_articles'] ?? [])];
	}

	/** @return array{counts:array<string,int>,health:array<string,mixed>,model:array{exists:bool,ready:bool,total_weight:float,ready_topics:list<string>,trained_at:int},holdout:?array<string,mixed>} */
	public static function learningSummary(string $extensionUserPath, array $config): array {
		$counts = ['explicit' => 0, 'reclassified' => 0, 'removed' => 0, 'added' => 0, 'confirmed_implicit' => 0, 'decisions' => 0];
		$decisions = [];
		$feedbackRows = [];
		try {
			$store = new ArticleTopicsFeedbackStore();
			$counts = $store->counts();
			$decisions = $store->listRecentDecisions(5000);
			$feedbackRows = $store->listFeedback(null, 2000);
		} catch (Throwable) {
			// A fresh install may not have created the feedback tables yet.
		}
		$taxonomy = self::learningTaxonomy($config);
		$health = ArticleTopicsAdvisor::ruleHealth($decisions, $feedbackRows, $taxonomy);
		$model = ArticleTopicsLocalModel::load($extensionUserPath);
		$status = ['exists' => $model !== null, 'ready' => false, 'total_weight' => 0.0, 'ready_topics' => [], 'trained_at' => 0];
		$holdout = null;
		if ($model !== null) {
			$status['ready'] = !empty($model['ready']);
			$status['total_weight'] = (float)($model['total_weight'] ?? 0.0);
			$status['ready_topics'] = array_values(array_filter(
				is_array($model['ready_topics'] ?? null) ? $model['ready_topics'] : [],
				static fn(mixed $name): bool => is_string($name),
			));
			$status['trained_at'] = (int)($model['trained_at'] ?? 0);
			if ($status['ready']) {
				$enabledNames = [];
				foreach ($taxonomy as $topic) {
					if (!is_array($topic) || ($topic['enabled'] ?? true) === false || !is_string($topic['name'] ?? null)) { continue; }
					$name = trim($topic['name']);
					if ($name !== '') { $enabledNames[] = $name; }
				}
				$holdout = ArticleTopicsLocalModel::evaluateHoldout(
					$feedbackRows,
					$enabledNames,
					(float)($config['learning_local_min_confidence'] ?? 0.72),
					(float)($config['learning_local_min_margin'] ?? 0.25),
				);
			}
		}
		return ['counts' => $counts, 'health' => $health, 'model' => $status, 'holdout' => $holdout];
	}

	/** @return list<array{action:string,topic:string,phrase:string,weight:int|float,description:string,reason:string}> */
	public static function analyzeCorrections(array $config): array {
		try {
			$rows = (new ArticleTopicsFeedbackStore())->listFeedback(['reclassified', 'removed', 'added'], 50);
		} catch (Throwable) {
			$rows = [];
		}
		if ($rows === []) { throw new RuntimeException('No user label corrections have been recorded yet.'); }
		$taxonomy = self::learningTaxonomy($config);
		$prompt = ArticleTopicsAdvisor::buildLlmPrompt($rows, $taxonomy, 25);
		$payload = ['model' => (string)($config['model'] ?? ''), 'messages' => $prompt['messages']];
		$format = strtolower((string)($config['response_format'] ?? 'json_object'));
		if ($format === 'json_schema') { $payload['response_format'] = $prompt['response_format']; }
		elseif ($format === 'json_object') { $payload['response_format'] = ['type' => 'json_object']; }
		elseif ($format !== 'plain') { throw new InvalidArgumentException('response_format must be json_schema, json_object, or plain.'); }
		if (isset($config['reasoning_effort']) && $config['reasoning_effort'] !== '') { $payload['reasoning_effort'] = $config['reasoning_effort']; }
		if (array_key_exists('think', $config) && $config['think'] === false) { $payload['think'] = false; }
		$response = self::http(self::endpoint((string)($config['api_url'] ?? '')), $payload, $config, 15.0, 262144);
		if ($response['status'] < 200 || $response['status'] >= 300) { throw ArticleTopicsLlmClient::httpError($response['status'], $response['body']); }
		$envelope = json_decode($response['body'], true);
		$content = is_array($envelope) ? ($envelope['choices'][0]['message']['content'] ?? null) : null;
		if (!is_string($content)) { throw new RuntimeException('The advisor returned a malformed response envelope.'); }
		return ArticleTopicsAdvisor::parseLlmSuggestions($content, $taxonomy);
	}

	public static function resetLearning(string $extensionUserPath): void {
		try { (new ArticleTopicsFeedbackStore())->resetAll(); } catch (Throwable) { /* Feedback tables may not exist yet. */ }
		ArticleTopicsLocalModel::delete($extensionUserPath);
	}

	/**
	 * Resolve the taxonomy the worker would use: an active profile first, then the saved fallback rules.
	 * @return list<array<string,mixed>>
	 */
	private static function learningTaxonomy(array $config): array {
		try {
			$profile = ArticleTopicsClassifier::loadProfile();
			if (is_array($profile) && is_array($profile['topics'] ?? null)) { return $profile['topics']; }
		} catch (Throwable) {
			// Fall through to the saved taxonomy.
		}
		try {
			return ArticleTopicsStore::validateTaxonomy((string)($config['taxonomy_json'] ?? ''));
		} catch (Throwable) {
			return [];
		}
	}

	public static function healthCheck(array $config): string {
		$url = self::endpoint((string)($config['api_url'] ?? ''));
		$payload = ['model'=>(string)($config['model'] ?? ''), 'messages'=>[['role'=>'user','content'=>'Reply with OK.']]];
		$payload[parse_url($url, PHP_URL_HOST) === 'api.openai.com' ? 'max_completion_tokens' : 'max_tokens'] = 64;
		if (!empty($config['reasoning_effort'])) { $payload['reasoning_effort'] = $config['reasoning_effort']; }
		$response = self::http($url, $payload, $config, 3.0);
		if ($response['status'] < 200 || $response['status'] >= 300) { throw ArticleTopicsLlmClient::httpError($response['status'], $response['body']); }
		return 'Provider responded successfully.';
	}

	public static function providerBase(string $url): string {
		$base = rtrim(trim($url), '/');
		return preg_replace('#/chat/completions$#i', '', $base) ?? $base;
	}

	/** @return list<string> */
	public static function modelIds(string $url, #[\SensitiveParameter] string $key, array $saved): array {
		$base = self::providerBase($url);
		$parts = parse_url($base);
		if ($base === '' || !is_array($parts) || empty($parts['host'])
			|| !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			throw new InvalidArgumentException('Enter an HTTP or HTTPS provider base URL.');
		}
		// A saved credential belongs to the saved endpoint, even if the form edits the URL.
		if ($key === '' && $base === self::providerBase((string)($saved['api_url'] ?? ''))) {
			$key = (string)($saved['api_key'] ?? '');
		}
		$response = self::http($base . '/models', null, ['api_key' => $key], 3.0, 2_097_152);
		if (in_array($response['status'], [401, 403], true)) {
			throw new RuntimeException('The provider denied access to its model list. Check the API key or enter a model ID.');
		}
		if ($response['status'] < 200 || $response['status'] >= 300) {
			throw new RuntimeException('The provider could not list models (HTTP ' . $response['status'] . '). Enter a model ID.');
		}
		$models = json_decode($response['body'], true)['data'] ?? null;
		if (!is_array($models) || !array_is_list($models)) {
			throw new RuntimeException('The provider returned an unsupported model list. Enter a model ID.');
		}
		$ids = [];
		foreach ($models as $model) {
			$id = $model['id'] ?? null;
			if (is_string($id) && trim($id) !== '' && strlen($id) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $id)) {
				$ids[] = $id;
			}
		}
		$ids = array_values(array_unique($ids));
		sort($ids, SORT_NATURAL | SORT_FLAG_CASE);
		return $ids;
	}

	public static function preview(array $config, string $title, string $body): array {
		$title = mb_substr($title, 0, 5000, 'UTF-8');
		$body = mb_substr($body, 0, min(20000, max(500,(int)($config['content_limit'] ?? 5000))), 'UTF-8');
		$taxonomy = ArticleTopicsStore::validateTaxonomy((string)($config['taxonomy_json'] ?? ''));
		$taxonomy = array_values(array_filter($taxonomy, static fn(array $topic): bool => (bool)($topic['enabled'] ?? true)));
		$previewConfig = $config;
		$previewConfig['content_limit'] = min(20000, max(500, (int)($config['content_limit'] ?? 5000)));
		$result = (new ArticleTopicsClassifier($previewConfig))->classify(['title'=>$title,'body'=>$body,'tags'=>[]], $taxonomy, microtime(true) + 3.0);
		return ['names'=>$result['names'], 'method'=>$result['method'], 'confidence'=>$result['confidence'], 'matched'=>$result['matched'], 'llm_calls'=>$result['llm_calls']];
	}

	public static function enqueueBackfill(string $extensionUserPath, array $config, string $action): string {
		if (!class_exists('ArticleTopicsBackfill')) { throw new RuntimeException('Backfill service is not installed yet.'); }
		$lockPath = rtrim($extensionUserPath, '/\\') . '/worker.lock';
		$lock = fopen($lockPath, 'c');
		if ($lock === false) { throw new RuntimeException('Could not open the per-user worker lock.'); }
		if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); throw new RuntimeException('A worker or backfill write is already running for this user.'); }
		try {
			$username = basename(dirname(dirname(rtrim($extensionUserPath, '/\\'))));
			$service = new ArticleTopicsBackfill($username, $config);
			if ($action === 'retry_failed') {
				$options = ['scope'=>'failed','dry_run'=>false];
			} else {
				$scope = (string)($_POST['backfill_scope'] ?? 'unread');
				$scopeMap = ['unread'=>'unread','last_7_days'=>'7d','last_30_days'=>'30d','all'=>'all','feed'=>'feed','category'=>'category','failed'=>'failed','taxonomy_changed'=>'taxonomy'];
				if (!isset($scopeMap[$scope])) { throw new InvalidArgumentException('Backfill scope is invalid.'); }
				$options = ['scope'=>$scopeMap[$scope], 'dry_run'=>isset($_POST['backfill_dry_run']), 'feed_id'=>max(0,(int)($_POST['backfill_feed_id'] ?? 0)), 'category_id'=>max(0,(int)($_POST['backfill_category_id'] ?? 0))];
				if ($scope !== 'feed') { $options['feed_id'] = null; }
				if ($scope !== 'category') { $options['category_id'] = null; }
			}
			$created = $service->create($options);
			return 'Backfill queued: ' . htmlspecialchars((string)($created['id'] ?? $created['job_id'] ?? 'job'), ENT_QUOTES, 'UTF-8');
		} finally { flock($lock, LOCK_UN); fclose($lock); }
	}

	/** @return array{status:int,body:string} */
	private static function http(string $url, ?array $payload, array $config, float $seconds, int $maxBytes = 65536): array {
		$headers = ['Accept: application/json'];
		if ($payload !== null) { $headers[] = 'Content-Type: application/json'; }
		if (trim((string)($config['api_key'] ?? '')) !== '') { $headers[] = 'Authorization: Bearer ' . $config['api_key']; }
		$ch = curl_init($url);
		if ($ch === false) { throw new RuntimeException('Could not initialize provider connection.'); }
		curl_setopt_array($ch, [CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT_MS=>min(3000,(int)($seconds*1000)), CURLOPT_TIMEOUT_MS=>min(3000,(int)($seconds*1000)), CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXFILESIZE=>$maxBytes]);
		if ($payload !== null) {
			curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
		}
		$body = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $ok = is_string($body);
		if (!$ok) { throw new RuntimeException('Provider connection failed or exceeded the 3 second limit.'); }
		return ['status'=>$status,'body'=>$body];
	}

	private static function endpoint(string $base): string {
		$base = self::providerBase($base);
		if ($base === '') { throw new RuntimeException('Provider URL is not configured.'); }
		$parts = parse_url($base);
		if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http','https'], true) || empty($parts['host'])) { throw new RuntimeException('Configured provider URL is invalid.'); }
		return $base . '/chat/completions';
	}
}
