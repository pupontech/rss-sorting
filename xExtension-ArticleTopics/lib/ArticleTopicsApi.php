<?php
declare(strict_types=1);

require_once __DIR__ . '/ArticleTopicsAccess.php';
require_once __DIR__ . '/ArticleTopicsStore.php';
require_once __DIR__ . '/ArticleTopicsClassifier.php';
require_once __DIR__ . '/ArticleTopicsFeedbackStore.php';
require_once __DIR__ . '/ArticleTopicsAdvisor.php';
require_once __DIR__ . '/ArticleTopicsAdmin.php';
require_once __DIR__ . '/ArticleTopicsWorker.php';

/**
 * Authenticated JSON API for mobile/external RSS clients (e.g. Capy Reader)
 * to inspect ArticleTopics classifications, submit immediate user feedback
 * (confirmations, reclassifications, notes, keyword hints), and review/apply
 * Rule Health & AI Advisor suggestions.
 */
final class ArticleTopicsApi {
	private const VERSION = '1';
	private const ITEM_PREFIX = 'tag:google.com,2005:reader/item/';

	/** Entry point invoked from FreshRSS `/api/misc.php?ext=ArticleTopicsApi`. */
	public static function handleHttpRequest(): void {
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');

		$authHeader = self::readAuthorizationHeader();
		$username = self::authenticateHeader($authHeader);
		if ($username === null) {
			http_response_code(401);
			echo self::encode(['ok' => false, 'error' => 'Unauthorized.']);
			return;
		}
		if (!ArticleTopicsAccess::allows($username)) {
			http_response_code(403);
			echo self::encode(['ok' => false, 'error' => 'ArticleTopics is not enabled for this user.']);
			return;
		}
		$enabledExtensions = FreshRSS_Context::userConf()->extensions_enabled;
		if (empty($enabledExtensions['ArticleTopics'])) {
			http_response_code(404);
			echo self::encode(['ok' => false, 'error' => 'ArticleTopics extension is not enabled for this user.']);
			return;
		}

		$config = self::loadUserConfig();
		$extensionUserPath = USERS_PATH . '/' . $username . '/extensions/ArticleTopics';
		$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
		$action = is_string($_GET['action'] ?? null) ? trim($_GET['action']) : 'status';
		$rawBody = $method === 'POST' ? (string)file_get_contents('php://input') : '';

		try {
			$result = self::dispatch($method, $action, $_GET, $rawBody, $username, $config, $extensionUserPath);
		} catch (InvalidArgumentException $e) {
			$result = ['status' => 400, 'body' => ['ok' => false, 'error' => $e->getMessage()]];
		} catch (RuntimeException $e) {
			$result = ['status' => 422, 'body' => ['ok' => false, 'error' => $e->getMessage()]];
		} catch (Throwable $e) {
			$result = ['status' => 500, 'body' => ['ok' => false, 'error' => 'Internal server error.']];
		}

		http_response_code((int)$result['status']);
		echo self::encode((array)$result['body']);
	}

	/**
	 * Verify a Google Reader `Authorization: GoogleLogin auth=<user>/<token>` header
	 * using the exact same derivation as FreshRSS `p/api/greader.php`.
	 */
	public static function authenticateHeader(string $header): ?string {
		$header = trim($header);
		if ($header === '' || !preg_match('/^GoogleLogin\s+auth=([^\s]+)$/i', $header, $matches)) {
			return null;
		}
		$parts = explode('/', $matches[1], 2);
		if (count($parts) !== 2) {
			return null;
		}
		[$user, $token] = $parts;
		if ($user === '' || $token === '' || !FreshRSS_user_Controller::checkUsername($user)) {
			return null;
		}
		FreshRSS_Context::initUser($user);
		if (!FreshRSS_Context::hasUserConf() || !FreshRSS_Context::hasSystemConf()) {
			return null;
		}
		$userConf = FreshRSS_Context::userConf();
		$apiHash = (string)$userConf->apiPasswordHash;
		if (!$userConf->enabled || $apiHash === '') {
			return null;
		}
		$expected = sha1(FreshRSS_Context::systemConf()->salt . $user . $apiHash);
		if (!hash_equals($expected, $token)) {
			return null;
		}
		return $user;
	}

	/**
	 * Parse a FreshRSS entry ID in decimal, 16-char hex, or Google Reader item URI form.
	 */
	public static function parseEntryId(string $raw): ?int {
		$trimmed = trim($raw);
		if ($trimmed === '') {
			return null;
		}
		$isHex = false;
		if (str_starts_with($trimmed, self::ITEM_PREFIX)) {
			$trimmed = substr($trimmed, strlen(self::ITEM_PREFIX));
			$isHex = true;
		} elseif (strlen($trimmed) === 16 && ctype_xdigit($trimmed) && ($trimmed[0] === '0' || preg_match('/[a-fA-F]/', $trimmed) === 1)) {
			$isHex = true;
		} elseif (!ctype_digit($trimmed) && ctype_xdigit($trimmed)) {
			$isHex = true;
		}

		if ($isHex) {
			if ($trimmed === '' || !ctype_xdigit($trimmed) || strlen($trimmed) > 16) {
				return null;
			}
			$dec = PHP_INT_SIZE < 8 && function_exists('gmp_init')
				? gmp_strval(gmp_init($trimmed, 16), 10)
				: (string)hexdec($trimmed);
			if (!ctype_digit($dec)) {
				return null;
			}
			$id = (int)$dec;
			return $id > 0 ? $id : null;
		}

		if (!ctype_digit($trimmed)) {
			return null;
		}
		$id = (int)$trimmed;
		return $id > 0 ? $id : null;
	}

	/**
	 * Pure testable request dispatcher.
	 *
	 * @param array<string,mixed> $query
	 * @param array<string,mixed> $config
	 * @param callable(string):void|null $saveTaxonomy Optional seam for unit tests.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	public static function dispatch(
		string $method,
		string $action,
		array $query,
		string $rawBody,
		string $username,
		array $config,
		string $extensionUserPath,
		?callable $saveTaxonomy = null,
		?int $now = null,
	): array {
		$now ??= time();
		$prefix = (string)($config['label_prefix'] ?? 'Topic: ');
		if (trim($prefix) === '') {
			$prefix = 'Topic: ';
		}

		if ($method === 'POST' && empty($config['enabled'])) {
			return ['status' => 403, 'body' => ['ok' => false, 'error' => 'Topic sorting is disabled.']];
		}
		if ($method === 'POST' && in_array($action, ['feedback', 'apply_suggestions'], true)) {
			ArticleTopicsStore::ensureDir($extensionUserPath);
			$lock = fopen($extensionUserPath . '/worker.lock', 'c');
			if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
				if ($lock !== false) { fclose($lock); }
				return ['status' => 409, 'body' => ['ok' => false, 'error' => 'Sorting is in progress. Try again shortly.']];
			}
		}
		try {
			return match ($action) {
				'status' => self::handleStatus($method, $config, $prefix),
				'article' => self::handleArticle($method, $query, $config, $prefix),
				'feedback' => self::handleFeedback($method, $rawBody, $config, $prefix, $extensionUserPath, $saveTaxonomy, $now),
				'learning' => self::handleLearning($method, $config, $prefix, $extensionUserPath),
				'analyze' => self::handleAnalyze($method, $config),
				'apply_suggestions' => self::handleApplySuggestions($method, $rawBody, $config, $extensionUserPath, $saveTaxonomy),
				default => ['status' => 404, 'body' => ['ok' => false, 'error' => 'Unknown action.']],
			};
		} finally {
			if (isset($lock)) { fclose($lock); }
		}
	}

	/** @param array<string,mixed> $config @return array{status:int,body:array<string,mixed>} */
	private static function handleStatus(string $method, array $config, string $prefix): array {
		if ($method !== 'GET') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$topics = self::enabledTopics($config);
		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'api_version' => self::VERSION,
				'enabled' => (bool)($config['enabled'] ?? false),
				'mode' => (string)($config['mode'] ?? 'hybrid'),
				'label_prefix' => $prefix,
				'max_topics' => max(1, (int)($config['max_topics'] ?? 1)),
				'learning_capture_enabled' => (bool)($config['learning_capture_enabled'] ?? true),
				'topics' => $topics,
			],
		];
	}

	/** @param array<string,mixed> $query @param array<string,mixed> $config @return array{status:int,body:array<string,mixed>} */
	private static function handleArticle(string $method, array $query, array $config, string $prefix): array {
		if ($method !== 'GET') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$rawId = is_string($query['id'] ?? null) ? $query['id'] : '';
		$entryId = self::parseEntryId($rawId);
		if ($entryId === null) {
			throw new InvalidArgumentException('Missing or invalid article id.');
		}
		$entry = FreshRSS_Factory::createEntryDao()->searchById((string)$entryId);
		if ($entry === null) {
			return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Article not found.']];
		}

		$topics = self::enabledTopics($config);
		$allowedNames = array_values(array_map(static fn(array $t): string => $t['name'], $topics));
		$store = new ArticleTopicsFeedbackStore();
		$store->ensureSchema();

		$currentTopics = $store->currentTopicLabels($entryId, $prefix, $allowedNames);
		$decisionRow = $store->getDecision($entryId);
		$feedbackRow = $store->getFeedback($entryId);

		$decision = null;
		if ($decisionRow !== null) {
			$decision = [
				'method' => (string)($decisionRow['method'] ?? ''),
				'predicted' => is_array($decisionRow['predicted'] ?? null) ? array_values($decisionRow['predicted']) : [],
				'matched' => (object)($decisionRow['matched'] ?? []),
				'scores' => (object)($decisionRow['scores'] ?? []),
				'decided_at' => (int)($decisionRow['decided_at'] ?? 0),
			];
		}

		$feedback = null;
		if ($feedbackRow !== null) {
			$feedback = [
				'kind' => (string)($feedbackRow['kind'] ?? ''),
				'predicted' => is_array($feedbackRow['predicted'] ?? null) ? array_values($feedbackRow['predicted']) : [],
				'actual' => is_array($feedbackRow['actual'] ?? null) ? array_values($feedbackRow['actual']) : [],
				'user_note' => (string)($feedbackRow['user_note'] ?? ''),
				'updated_at' => (int)($feedbackRow['updated_at'] ?? 0),
			];
		}

		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'entry_id' => (string)$entryId,
				'label_prefix' => $prefix,
				'max_topics' => max(1, (int)($config['max_topics'] ?? 1)),
				'current_topics' => $currentTopics,
				'decision' => $decision,
				'feedback' => ($config['learning_capture_enabled'] ?? true) ? $feedback : null,
				'available_topics' => $topics,
			],
		];
	}

	/**
	 * @param array<string,mixed> $config
	 * @param callable(string):void|null $saveTaxonomy
	 * @return array{status:int,body:array<string,mixed>}
	 */
	private static function handleFeedback(
		string $method,
		string $rawBody,
		array $config,
		string $prefix,
		string $extensionUserPath,
		?callable $saveTaxonomy,
		int $now,
	): array {
		if ($method !== 'POST') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$payload = self::decodeJsonBody($rawBody);
		$entryId = self::parseEntryId((string)($payload['id'] ?? ''));
		if ($entryId === null) {
			throw new InvalidArgumentException('Missing or invalid article id.');
		}
		$feedbackAction = strtolower(trim((string)($payload['action'] ?? '')));
		if (!in_array($feedbackAction, ['confirm', 'reclassify', 'remove'], true)) {
			throw new InvalidArgumentException('action must be confirm, reclassify, or remove.');
		}

		$entry = FreshRSS_Factory::createEntryDao()->searchById((string)$entryId);
		if ($entry === null) {
			return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Article not found.']];
		}

		$topics = self::enabledTopics($config);
		$allowedByKey = [];
		foreach ($topics as $t) {
			$allowedByKey[mb_strtolower($t['name'], 'UTF-8')] = $t['name'];
		}
		$allowedNames = array_values($allowedByKey);

		$store = new ArticleTopicsFeedbackStore();
		$store->ensureSchema();
		$tagDao = new ArticleTopicsAtomicTagDAO();
		$tagDao->ensureOwnershipSchema();

		$decisionRow = $store->getDecision($entryId);
		$currentBefore = $store->currentTopicLabels($entryId, $prefix, $allowedNames);
		$predicted = $decisionRow !== null && is_array($decisionRow['predicted'] ?? null)
			? self::normalizeTopicNames($decisionRow['predicted'], $allowedByKey)
			: $currentBefore;

		$note = mb_substr(trim((string)($payload['note'] ?? '')), 0, 500, 'UTF-8');

		$requested = $payload['topics'] ?? [];
		if (!is_array($requested) || !array_is_list($requested)) {
			throw new InvalidArgumentException('Topics must be a list.');
		}
		$targetTopics = self::normalizeTopicNames($requested, $allowedByKey);
		if (count($targetTopics) !== count($requested) || count($targetTopics) > max(1, (int)($config['max_topics'] ?? 1))) {
			throw new InvalidArgumentException('Choose enabled topics within the configured limit.');
		}
		$capture = (bool)($config['learning_capture_enabled'] ?? true);
		if (!$capture && ($feedbackAction === 'confirm' || $note !== '' || isset($payload['keyword_hint']))) {
			return ['status' => 403, 'body' => ['ok' => false, 'error' => 'Feedback capture is disabled.']];
		}
		if ($feedbackAction === 'confirm') {
			if ($currentBefore === [] || ($targetTopics !== [] && $targetTopics !== $currentBefore)) {
				return ['status' => 409, 'body' => ['ok' => false, 'error' => 'Topic changed. Refresh the article before confirming.']];
			}
			$targetTopics = $currentBefore;
			$existing = $store->getFeedback($entryId);
			$preserveCorrection = ($existing['actual'] ?? null) === $targetTopics
				&& in_array($existing['kind'] ?? '', ['reclassified', 'added', 'removed'], true);
			$kind = $preserveCorrection ? $existing['kind'] : 'confirmed_explicit';
			$weight = $preserveCorrection ? (float)$existing['weight'] : 1.5;
			if (!isset($payload['note'])) { $note = (string)($existing['user_note'] ?? ''); }
		} elseif ($feedbackAction === 'remove') {
			$targetTopics = [];
			$kind = 'removed';
			$weight = 2.0;
		} else {
			if ($targetTopics === []) {
				throw new InvalidArgumentException('Choose at least one topic.');
			}
			$removed = array_diff($predicted, $targetTopics);
			$added = array_diff($targetTopics, $predicted);
			if ($removed !== [] && $added !== []) {
				$kind = 'reclassified';
				$weight = 3.0;
			} elseif ($removed !== []) {
				$kind = 'removed';
				$weight = 2.0;
			} elseif ($added !== []) {
				$kind = 'added';
				$weight = 2.0;
			} else {
				$kind = 'confirmed_explicit';
				$weight = 1.5;
			}
		}

		$feedId = method_exists($entry, 'feedId') ? (int)$entry->feedId() : (int)($decisionRow['id_feed'] ?? 0);
		$decisionMethod = $decisionRow !== null ? (string)($decisionRow['method'] ?? 'manual') : 'manual';
		$matched = $decisionRow !== null && is_array($decisionRow['matched'] ?? null) ? $decisionRow['matched'] : [];

		$hintApplied = false;
		if (is_array($payload['keyword_hint'] ?? null)) {
			$hint = $payload['keyword_hint'];
			$hintType = strtolower(trim((string)($hint['type'] ?? '')));
			$hintTopic = trim((string)($hint['topic'] ?? ''));
			$hintPhrase = trim((string)($hint['phrase'] ?? ''));
			$hintWeight = $hint['weight'] ?? 2;
			if ($hintPhrase !== '' && $hintTopic !== '' && in_array($hintType, ['positive', 'negative'], true)) {
				$suggestion = [
					'action' => $hintType === 'positive' ? 'add_positive' : 'add_negative',
					'topic' => $hintTopic,
					'phrase' => $hintPhrase,
					'weight' => is_numeric($hintWeight) ? (float)$hintWeight : 2,
					'description' => '',
					'reason' => $note !== '' ? $note : 'User keyword hint from mobile client',
				];
				$hintApplied = self::applyTaxonomySuggestions($config, $extensionUserPath, [$suggestion], $saveTaxonomy) > 0;
			} else {
				throw new InvalidArgumentException('Invalid keyword rule.');
			}
		}

		$tagDao->beginTransaction();
		try {
			if ($feedbackAction !== 'confirm') {
				self::setManualTopicLabels($tagDao, $entryId, $targetTopics, $prefix, $allowedNames);
			}
			if ($capture) {
				$store->upsertFeedback([
					'id_entry' => $entryId,
					'id_feed' => $feedId,
					'kind' => $kind,
					'method' => $decisionMethod,
					'predicted' => $predicted,
					'actual' => $targetTopics,
					'matched' => $matched,
					'title_snapshot' => mb_substr(self::plainText($entry->title()), 0, 500, 'UTF-8'),
					'excerpt_snapshot' => mb_substr(self::plainText($entry->content()), 0, 1000, 'UTF-8'),
					'tags_snapshot' => self::entryTags($entry),
					'user_note' => $note,
					'weight' => $weight,
					'created_at' => $now,
					'updated_at' => $now,
				]);
				if ($decisionRow !== null) {
					$store->markReconciled($entryId, $now);
				}
			}
			$tagDao->commit();
		} catch (Throwable $e) {
			$tagDao->rollBack();
			throw $e;
		}

		if (function_exists('invalidateHttpCache')) {
			invalidateHttpCache();
		}

		$currentAfter = $store->currentTopicLabels($entryId, $prefix, $allowedNames);
		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'entry_id' => (string)$entryId,
				'current_topics' => $currentAfter,
				'feedback' => !$capture ? null : [
					'kind' => $kind,
					'predicted' => $predicted,
					'actual' => $targetTopics,
					'user_note' => $note,
					'updated_at' => $now,
				],
				'hint_applied' => $hintApplied,
			],
		];
	}

	/** @param array<string,mixed> $config @return array{status:int,body:array<string,mixed>} */
	private static function handleLearning(string $method, array $config, string $prefix, string $extensionUserPath): array {
		if ($method !== 'GET') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$summary = ArticleTopicsAdmin::learningSummary($extensionUserPath, $config);
		$counts = $summary['counts'];
		try {
			$counts['confirmed_explicit'] = (new ArticleTopicsFeedbackStore())->countKind('confirmed_explicit');
		} catch (Throwable) {
			$counts['confirmed_explicit'] = 0;
		}
		$summary['health']['candidate_keywords'] = (object)$summary['health']['candidate_keywords'];
		$feedNames = self::feedNameMap($summary['health']['feed_priors'] ?? []);

		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'enabled' => (bool)($config['enabled'] ?? false),
				'mode' => (string)($config['mode'] ?? 'hybrid'),
				'label_prefix' => $prefix,
				'counts' => $counts,
				'health' => $summary['health'],
				'model' => $summary['model'],
				'holdout' => $summary['holdout'],
				'feed_names' => (object)$feedNames,
			],
		];
	}

	/** @param array<string,mixed> $config @return array{status:int,body:array<string,mixed>} */
	private static function handleAnalyze(string $method, array $config): array {
		if ($method !== 'POST') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$suggestions = ArticleTopicsAdmin::analyzeCorrections($config);
		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'suggestions' => $suggestions,
			],
		];
	}

	/**
	 * @param array<string,mixed> $config
	 * @param callable(string):void|null $saveTaxonomy
	 * @return array{status:int,body:array<string,mixed>}
	 */
	private static function handleApplySuggestions(
		string $method,
		string $rawBody,
		array $config,
		string $extensionUserPath,
		?callable $saveTaxonomy,
	): array {
		if ($method !== 'POST') {
			return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed.']];
		}
		$payload = self::decodeJsonBody($rawBody);
		$suggestions = $payload['suggestions'] ?? null;
		if (!is_array($suggestions) || !array_is_list($suggestions) || $suggestions === []) {
			throw new InvalidArgumentException('suggestions must be a non-empty list.');
		}
		$applied = self::applyTaxonomySuggestions($config, $extensionUserPath, $suggestions, $saveTaxonomy);
		return [
			'status' => 200,
			'body' => [
				'ok' => true,
				'applied' => $applied,
			],
		];
	}

	/**
	 * @param array<string,mixed> $config
	 * @param list<mixed> $suggestions
	 * @param callable(string):void|null $saveTaxonomy
	 */
	private static function applyTaxonomySuggestions(
		array $config,
		string $extensionUserPath,
		array $suggestions,
		?callable $saveTaxonomy,
	): int {
		if (count($suggestions) > 50) {
			throw new InvalidArgumentException('Apply at most 50 rules at a time.');
		}
		$selected = [];
		foreach ($suggestions as $item) {
			if (is_array($item)) {
				$selected[] = $item;
			}
		}
		if ($selected === []) {
			throw new InvalidArgumentException('No valid suggestions provided.');
		}
		$profile = ArticleTopicsClassifier::loadProfile();
		$taxonomy = $profile['topics'] ?? ArticleTopicsStore::validateTaxonomy((string)($config['taxonomy_json'] ?? ArticleTopicsStore::defaultTaxonomyJson()));
		$applied = 0;
		foreach ($selected as $suggestion) {
			$updated = ArticleTopicsAdvisor::applySuggestions($taxonomy, [$suggestion]);
			if ($updated !== $taxonomy) { $applied++; }
			$taxonomy = $updated;
		}
		if ($applied === 0) {
			throw new InvalidArgumentException('No rules changed. Check the topic, phrase and current rules.');
		}
		$taxonomyJson = json_encode($taxonomy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		if ($saveTaxonomy !== null) {
			$saveTaxonomy($taxonomyJson);
		} elseif ($profile !== null) {
			$path = $extensionUserPath . '/keyword-profile.json';
			$raw = json_decode((string)file_get_contents($path), false, 32, JSON_THROW_ON_ERROR);
			$raw->topics = $taxonomy;
			$json = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			if (strlen($json) > 32768 || file_put_contents($path . '.tmp', $json) !== strlen($json) || !rename($path . '.tmp', $path)) {
				throw new RuntimeException('Could not save the keyword profile within its 32 KB limit.');
			}
		} else {
			$conf = FreshRSS_Context::userConf();
			$extensions = $conf->hasParam('extensions') ? $conf->extensions : [];
			$extensions['ArticleTopics']['taxonomy_json'] = $taxonomyJson;
			$conf->extensions = $extensions;
			if (!$conf->save()) {
				throw new RuntimeException('Could not save topic rules.');
			}
		}
		return $applied;
	}

	/**
	 * Replace an entry's topic labels cleanly, marking the entry in `_at_override`
	 * when the user manually changed or removed its topic so the worker won't overwrite it.
	 *
	 * @param list<string> $targetTopics
	 * @param list<string> $allowedNames
	 */
	private static function setManualTopicLabels(
		ArticleTopicsAtomicTagDAO $dao,
		int $entryId,
		array $targetTopics,
		string $prefix,
		array $allowedNames,
	): void {
		$allowedSet = [];
		foreach ($allowedNames as $name) {
			$allowedSet[mb_strtolower(trim($prefix . $name), 'UTF-8')] = true;
		}
		$wantedTagIds = [];
		foreach ($targetTopics as $name) {
			$label = trim($prefix . $name);
			$tag = $dao->searchByName($label);
			if ($tag === null) {
				$tagId = $dao->addTag(['name' => $label]);
				if ($tagId === false) {
					throw new RuntimeException('Could not create topic label ' . $label);
				}
				$wantedTagIds[(int)$tagId] = true;
			} else {
				$wantedTagIds[(int)$tag->id()] = true;
			}
		}

		$currentTopicTagIds = [];
		foreach ($dao->listEntryTags($entryId) as $tag) {
			$tagName = trim($tag['name']);
			if (isset($allowedSet[mb_strtolower($tagName, 'UTF-8')])) {
				$currentTopicTagIds[(int)$tag['id']] = true;
			}
		}

		foreach (array_diff_key($currentTopicTagIds, $wantedTagIds) as $tagId => $_) {
			if (!$dao->removePairAndOwnership($tagId, (string)$entryId)) {
				throw new RuntimeException('Could not remove the previous topic.');
			}
		}
		foreach ($wantedTagIds as $tagId => $_) {
			if (!isset($currentTopicTagIds[$tagId]) && !$dao->insertManualPair($tagId, (string)$entryId)) {
				throw new RuntimeException('Could not add the new topic.');
			}
			if (!$dao->recordOwned($tagId, (string)$entryId, false)) {
				throw new RuntimeException('Could not release automatic topic ownership.');
			}
		}
		if (!$dao->recordManualOverride($entryId)) {
			throw new RuntimeException('Could not save the manual override.');
		}
	}

	/** @param array<string,mixed> $config @return list<array{name:string,description:string}> */
	private static function enabledTopics(array $config): array {
		$profile = ArticleTopicsClassifier::loadProfile();
		$taxonomy = $profile['topics'] ?? ArticleTopicsStore::validateTaxonomy((string)($config['taxonomy_json'] ?? ArticleTopicsStore::defaultTaxonomyJson()));
		$topics = [];
		foreach ($taxonomy as $topic) {
			if ($topic['enabled']) {
				$topics[] = ['name' => $topic['name'], 'description' => $topic['description']];
			}
		}
		$fallback = $profile['fallback'] ?? ((int)($config['max_topics'] ?? 1) === 1 ? 'Uncategorized' : '');
		if ($fallback !== '' && !in_array($fallback, array_column($topics, 'name'), true)) {
			$topics[] = ['name' => $fallback, 'description' => 'Fallback topic for uncategorized articles.'];
		}
		return $topics;
	}

	/** @param array<mixed> $raw @param array<string,string> $allowedByKey @return list<string> */
	private static function normalizeTopicNames(array $raw, array $allowedByKey): array {
		$out = [];
		foreach ($raw as $item) {
			if (!is_string($item)) {
				continue;
			}
			$key = mb_strtolower(trim($item), 'UTF-8');
			if ($key !== '' && isset($allowedByKey[$key])) {
				$out[$allowedByKey[$key]] = true;
			}
		}
		$names = array_keys($out);
		sort($names, SORT_STRING);
		return $names;
	}

	/** @param list<array<string,mixed>> $feedPriors @return array<string,string> */
	private static function feedNameMap(array $feedPriors): array {
		if ($feedPriors === []) {
			return [];
		}
		$map = [];
		try {
			$feedDao = FreshRSS_Factory::createFeedDao();
			foreach ($feedPriors as $prior) {
				$feedId = (int)($prior['feed_id'] ?? 0);
				if ($feedId <= 0 || isset($map[(string)$feedId])) {
					continue;
				}
				$feed = $feedDao->searchById($feedId);
				if ($feed !== null && method_exists($feed, 'name')) {
					$map[(string)$feedId] = (string)$feed->name();
				}
			}
		} catch (Throwable) {
			// Feed DAO may not be initialized in unit tests.
		}
		return $map;
	}

	/** @return array<string,mixed> */
	private static function loadUserConfig(): array {
		$defaults = [
			'enabled' => false, 'api_url' => '', 'api_key' => '', 'model' => 'gpt-4o-mini',
			'label_prefix' => 'Topic: ', 'content_limit' => 5000,
			'taxonomy_json' => ArticleTopicsStore::defaultTaxonomyJson(),
			'mode' => 'hybrid', 'max_topics' => 1, 'confidence_threshold' => 0,
			'response_format' => 'json_object', 'reasoning_effort' => '', 'think' => true,
			'learning_capture_enabled' => true, 'learning_debounce_seconds' => 300,
			'learning_few_shot_enabled' => true, 'learning_few_shot_max' => 4,
			'learning_local_model_enabled' => false, 'learning_local_min_confidence' => 0.72,
			'learning_local_min_margin' => 0.25,
		];
		$conf = FreshRSS_Context::userConf();
		$saved = $conf->hasParam('extensions') && is_array($conf->extensions['ArticleTopics'] ?? null)
			? $conf->extensions['ArticleTopics']
			: [];
		return array_merge($defaults, $saved);
	}

	/** @return array<string,mixed> */
	private static function decodeJsonBody(string $rawBody): array {
		if (trim($rawBody) === '') {
			throw new InvalidArgumentException('Request body must be valid JSON.');
		}
		try {
			$decoded = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new InvalidArgumentException('Request body must be valid JSON.');
		}
		if (!is_array($decoded)) {
			throw new InvalidArgumentException('Request body must be a JSON object.');
		}
		return $decoded;
	}

	private static function readAuthorizationHeader(): string {
		if (is_string($_SERVER['HTTP_AUTHORIZATION'] ?? null) && $_SERVER['HTTP_AUTHORIZATION'] !== '') {
			return $_SERVER['HTTP_AUTHORIZATION'];
		}
		if (is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null) && $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] !== '') {
			return $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		}
		if (function_exists('getallheaders')) {
			$headers = getallheaders();
			if (is_array($headers)) {
				foreach ($headers as $k => $v) {
					if (is_string($k) && strtolower($k) === 'authorization' && is_string($v)) {
						return $v;
					}
				}
			}
		}
		return '';
	}

	/** @return list<string> */
	private static function entryTags(FreshRSS_Entry $entry): array {
		if (!method_exists($entry, 'tags')) {
			return [];
		}
		$tags = $entry->tags();
		if (!is_array($tags)) {
			return [];
		}
		$out = [];
		foreach ($tags as $tag) {
			if (is_string($tag) && trim($tag) !== '') {
				$out[] = trim($tag);
			}
		}
		return array_values(array_unique($out));
	}

	private static function plainText(string $text): string {
		return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/** @param array<string,mixed> $data */
	private static function encode(array $data): string {
		return json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}
}
