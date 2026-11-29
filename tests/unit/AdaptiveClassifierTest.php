<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

(static function (): void {
	if (!extension_loaded('curl')) throw new RuntimeException('curl extension is required for the adaptive classifier test');
	$row = static function (string $kind, array $actual, string $title, float $weight = 2.0, array $predicted = []): array {
		return [
			'kind' => $kind,
			'predicted' => $predicted,
			'actual' => $actual,
			'title_snapshot' => $title,
			'excerpt_snapshot' => 'Full article coverage and analysis.',
			'tags_snapshot' => [],
			'id_feed' => 0,
			'weight' => $weight,
		];
	};

	// A realistic, symmetric corpus makes a ready model that resolves clear articles locally.
	$corpus = [
		'AI' => [
			'Neural network model', 'Machine learning model', 'Neural network training', 'Machine learning training',
			'Generative model training', 'Neural learning model', 'Machine learning network', 'Generative network model',
		],
		'Photography' => [
			'Camera lens aperture', 'Mirrorless camera lens', 'Camera sensor aperture', 'Mirrorless camera sensor',
			'Photography lighting aperture', 'Portrait lens lighting', 'Camera photography lighting', 'Mirrorless lens portrait',
		],
		'Gaming' => [
			'Video game console', 'Nintendo switch game', 'Video game review', 'Gaming console review',
			'Nintendo gaming console', 'Playstation game console', 'Video gaming playstation', 'Nintendo game review',
		],
	];
	$topicNames = array_keys($corpus);
	$rows = [];
	foreach ($corpus as $topic => $titles) {
		foreach ($titles as $title) { $rows[] = $row('added', [$topic], $title); }
	}
	$model = ArticleTopicsLocalModel::train($rows, $topicNames);
	assertSameValue(true, $model['ready'], 'the learning test corpus produces a ready model');

	$taxonomy = [
		['name' => 'AI', 'enabled' => true, 'description' => 'machine learning', 'positive_keywords' => [], 'threshold' => 2],
		['name' => 'Photography', 'enabled' => true, 'description' => 'cameras', 'positive_keywords' => [], 'threshold' => 2],
		['name' => 'Gaming', 'enabled' => true, 'description' => 'video games', 'positive_keywords' => [], 'threshold' => 2],
	];
	$inputs = [
		'title' => 'Neural network model training with generative machine learning',
		'body' => 'Machine learning training coverage.',
		'tags' => [],
	];

	// Tier 2: a trained model resolves a no-keyword article without any LLM call.
	$adaptive = new ArticleTopicsClassifier(
		['mode' => 'hybrid', 'api_url' => '', 'model' => 'mock', 'learning_local_model_enabled' => true],
		$model
	);
	$local = $adaptive->classify($inputs, $taxonomy, microtime(true) + 5);
	assertSameValue('local_model', $local['method'], 'a confident local model resolves the article');
	assertSameValue(['AI'], $local['names'], 'the local model picks the expected topic');
	assertSameValue(0, $local['llm_calls'], 'local resolution never calls the LLM');
	if (!isset($local['confidence']['AI']) || $local['confidence']['AI'] < 0.72) throw new RuntimeException('local resolution must report the model confidence');

	// Tier 2 is skipped when keyword topics conflict, so the article still escalates.
	$conflictTaxonomy = [
		['name' => 'Video Games', 'enabled' => true, 'positive_keywords' => ['zelda' => 3], 'threshold' => 2, 'exclusions' => ['Finance']],
		['name' => 'Finance', 'enabled' => true, 'positive_keywords' => ['zelda' => 3, 'markets' => 3], 'threshold' => 2],
	];
	$conflictAdaptive = new ArticleTopicsClassifier(
		['mode' => 'hybrid', 'api_url' => '', 'model' => 'mock', 'learning_local_model_enabled' => true],
		$model
	);
	$escalated = assertThrows(
		static fn() => $conflictAdaptive->classify(['title' => 'Zelda markets', 'body' => '', 'tags' => []], $conflictTaxonomy, microtime(true) + 5),
		ArticleTopicsProviderError::class,
		'a keyword exclusion conflict must skip the local model and escalate to the LLM'
	);
	assertSameValue('authentication', $escalated->reason, 'the escalation reached the LLM transport instead of resolving locally');

	// Tier 2 is never attempted when the setting is off.
	$disabled = new ArticleTopicsClassifier(
		['mode' => 'hybrid', 'api_url' => '', 'model' => 'mock', 'learning_local_model_enabled' => false],
		$model
	);
	assertThrows(
		static fn() => $disabled->classify($inputs, $taxonomy, microtime(true) + 5),
		ArticleTopicsProviderError::class,
		'disabling the local model keeps every article on the LLM path'
	);

	// Learned state must never invalidate cached decisions.
	$cacheConfig = ['mode' => 'hybrid', 'max_topics' => 2];
	$plainKey = (new ArticleTopicsClassifier($cacheConfig))->cacheKey($inputs, $taxonomy);
	$learnedKey = (new ArticleTopicsClassifier($cacheConfig, $model, $rows))->cacheKey($inputs, $taxonomy);
	assertSameValue($plainKey, $learnedKey, 'local model and feedback rows must not change the cache key');

	// A local mock provider captures the outgoing prompt.
	$baseDir = USERS_PATH . '/adaptive-llm';
	if (!is_dir($baseDir)) mkdir($baseDir, 0700, true);
	$capturePath = $baseDir . '/request.json';
	$routerPath = $baseDir . '/router.php';
	$router = <<<'ROUTER'
<?php
file_put_contents(__CAPTURE__, (string)file_get_contents('php://input'));
header('Content-Type: application/json');
echo json_encode(['choices' => [['message' => ['content' => json_encode(['categories' => [['name' => 'AI', 'confidence' => 0.9]]])]]]]);
ROUTER;
	file_put_contents($routerPath, str_replace('__CAPTURE__', var_export($capturePath, true), $router));
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if ($socket === false) throw new RuntimeException('Could not reserve a local mock port: ' . $errstr);
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	$port = (int)substr(strrchr((string)$address, ':'), 1);
	$process = proc_open(
		[PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerPath],
		[0 => ['pipe', 'r'], 1 => ['file', $baseDir . '/server.log', 'a'], 2 => ['file', $baseDir . '/server.log', 'a']],
		$pipes
	);
	if (!is_resource($process)) throw new RuntimeException('Could not start the mock provider');
	try {
		$ready = false;
		for ($i = 0; $i < 40; $i++) {
			$probe = @fsockopen('127.0.0.1', $port, $e, $s, 0.1);
			if ($probe !== false) { fclose($probe); $ready = true; break; }
			usleep(50000);
		}
		if (!$ready) throw new RuntimeException('The mock provider did not start');
		$apiUrl = 'http://127.0.0.1:' . $port;
		$singleTopic = [['name' => 'AI', 'description' => 'machine learning']];
		$examples = [[
			'feed_id' => 0,
			'title' => 'Neural network model training',
			'predicted' => ['Photography'],
			'actual' => ['AI'],
			'kind' => 'reclassified',
		]];
		$expectedExamples = ArticleTopicsFewShotRetriever::formatForPrompt($examples);
		if ($expectedExamples === '') throw new RuntimeException('the fixture should format to a non-empty prompt block');

		// The LLM client appends formatted corrections to the system prompt only.
		$client = new ArticleTopicsLlmClient(['api_url' => $apiUrl, 'model' => 'mock']);
		$client->classify(['title' => 'a title', 'body' => 'a body', 'tags' => []], $singleTopic, microtime(true) + 5, $examples);
		$sent = json_decode((string)file_get_contents($capturePath), true);
		$system = (string)($sent['messages'][0]['content'] ?? '');
		$user = (string)($sent['messages'][1]['content'] ?? '');
		assertSameValue(true, str_contains($system, $expectedExamples), 'few-shot examples are appended to the system prompt');
		assertSameValue(true, str_contains($user, '<article-data-json>') && str_contains($user, '</article-data-json>'), 'the article data envelope is unchanged');
		assertSameValue(false, str_contains($system, '<article-data-json>'), 'article content never enters the system prompt');

		// The 3-argument call remains backward compatible.
		@unlink($capturePath);
		$client->classify(['title' => 'a title', 'body' => 'a body', 'tags' => []], $singleTopic, microtime(true) + 5);
		$sent = json_decode((string)file_get_contents($capturePath), true);
		assertSameValue(false, str_contains((string)($sent['messages'][0]['content'] ?? ''), 'User preference examples'), 'omitted examples leave the system prompt untouched');

		// The classifier passes retrieved corrections when few-shot learning is enabled.
		$feedbackRows = [$row('reclassified', ['AI'], 'Neural network model training', 4.0, ['Photography'])];
		$fewShotClassifier = new ArticleTopicsClassifier(
			['mode' => 'hybrid', 'api_url' => $apiUrl, 'model' => 'mock', 'learning_few_shot_enabled' => true, 'learning_few_shot_max' => 4],
			null,
			$feedbackRows
		);
		$fewShotResult = $fewShotClassifier->classify($inputs, $taxonomy, microtime(true) + 5);
		assertSameValue(['AI'], $fewShotResult['names'], 'the LLM still produces the classification');
		assertSameValue(1, $fewShotResult['llm_calls'], 'few-shot learning goes through the LLM');
		$sent = json_decode((string)file_get_contents($capturePath), true);
		$system = (string)($sent['messages'][0]['content'] ?? '');
		$expectedClassifierPrompt = ArticleTopicsFewShotRetriever::formatForPrompt(
			ArticleTopicsFewShotRetriever::select($inputs, $feedbackRows, [], 4)
		);
		if ($expectedClassifierPrompt === '') throw new RuntimeException('the classifier fixture should retrieve at least one correction');
		assertSameValue(true, str_contains($system, $expectedClassifierPrompt), 'the classifier forwards selected corrections to the LLM client');
	} finally {
		proc_terminate($process);
		proc_close($process);
	}
})();
