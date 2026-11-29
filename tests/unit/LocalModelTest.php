<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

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

// Tokenization: namespaced features, URL stripping, stopwords, caps and weights.
$features = ArticleTopicsLocalModel::tokenize([
	'title' => 'Alpha alpha ALPHA alpha https://example.com/secret?q=1',
	'body' => 'Neural neural neural networks.',
	'tags' => ['Machine Learning'],
	'feed_id' => 42,
]);
assertSameValue(6.0, $features['t:alpha'], 'title unigrams are capped at three occurrences');
assertSameValue(6.0, $features['tb:alpha_alpha'], 'title bigrams are weighted');
if (!isset($features['b:neural']) || abs($features['b:neural'] - (1.0 + log(3.0))) > 1e-12) throw new RuntimeException('body unigram weight should be 1 + log(count)');
assertSameValue(1.0, $features['b:networks'], 'single body occurrence has unit weight');
assertSameValue(2.0, $features['tag:machine_learning'], 'tags normalize to namespaced features');
assertSameValue(1.5, $features['feed:42'], 'feed feature is weighted');
foreach (array_keys($features) as $key) {
	if (str_contains($key, 'example') || str_contains($key, 'secret') || str_contains($key, 'https')) throw new RuntimeException('URLs must be stripped before tokenization');
}
assertSameValue([], ArticleTopicsLocalModel::tokenize(['title' => 'The and for with that this from are was were have has not but you your all can']), 'stopwords are removed');
assertSameValue(['t:go' => 2.0], ArticleTopicsLocalModel::tokenize(['title' => 'a i x go']), 'single-character tokens are dropped');
$bodyLimited = ArticleTopicsLocalModel::tokenize(['title' => '', 'body' => str_repeat('word ', 300) . 'beyondlimit']);
if (!isset($bodyLimited['b:word'])) throw new RuntimeException('body within the character limit should produce features');
if (isset($bodyLimited['b:beyondlimit'])) throw new RuntimeException('body tokens beyond 1,500 characters must be ignored');

// Cold start: not enough feedback means the model never resolves locally.
$coldRows = [
	$row('added', ['AI'], 'Neural network model', 1.0),
	$row('added', ['AI'], 'Machine learning model', 1.0),
	$row('added', ['Photography'], 'Camera lens aperture', 1.0),
	$row('added', ['Photography'], 'Mirrorless camera lens', 1.0),
];
$topics = ['AI', 'Photography', 'Gaming'];
$coldModel = ArticleTopicsLocalModel::train($coldRows, $topics);
assertSameValue(false, $coldModel['ready'], 'cold start model is not ready');
$coldPrediction = ArticleTopicsLocalModel::predict($coldModel, ['title' => 'Neural network model', 'body' => '', 'tags' => []], $topics);
assertSameValue(['resolved' => false, 'topic' => null, 'confidence' => 0.0, 'margin' => 0.0, 'scores' => []], $coldPrediction, 'cold start prediction is unresolved');

// Realistic, symmetric corpora so topic competition is fair.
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
$rows = [];
foreach ($corpus as $topic => $titles) {
	foreach ($titles as $title) { $rows[] = $row('added', [$topic], $title); }
}
$model = ArticleTopicsLocalModel::train($rows, $topics);
assertSameValue(ArticleTopicsLocalModel::SCHEMA, $model['schema'], 'model schema is recorded');
assertSameValue(true, $model['ready'], 'enough feedback makes the model ready');
assertSameValue(48.0, $model['total_weight'], 'total feedback weight is tracked');
assertSameValue(16.0, $model['topic_weights']['AI'], 'per-topic positive weight is tracked');
assertSameValue(16.0, $model['topic_weights']['Photography'], 'per-topic positive weight is tracked');
assertSameValue(16.0, $model['topic_weights']['Gaming'], 'per-topic positive weight is tracked');
assertSameValue(3, count($model['ready_topics']), 'each sufficiently weighted topic is ready');
if ($model['vocab_size'] <= 0) throw new RuntimeException('vocabulary must not be empty');
foreach ($topics as $topic) {
	if (!isset($model['default_weight'][$topic], $model['weights'][$topic])) throw new RuntimeException('every topic needs weights and a default baseline');
}

// CNB prediction resolves clear RSS topics locally with high confidence.
foreach ([
	['Neural network model training with generative machine learning', 'Machine learning training coverage.', 'AI'],
	['Mirrorless camera sensor aperture photography lighting', 'Portrait lens coverage.', 'Photography'],
	['Nintendo switch game console review playstation', 'Video gaming coverage.', 'Gaming'],
] as [$title, $body, $expected]) {
	$prediction = ArticleTopicsLocalModel::predict($model, ['title' => $title, 'body' => $body, 'tags' => []], $topics);
	assertSameValue(true, $prediction['resolved'], 'clear topic should resolve locally: ' . $expected);
	assertSameValue($expected, $prediction['topic'], 'clear topic should be classified correctly: ' . $expected);
	if ($prediction['confidence'] < 0.75) throw new RuntimeException('clear topic confidence should be high: ' . $expected);
	if ($prediction['margin'] < 0.25) throw new RuntimeException('clear topic margin should be high: ' . $expected);
}

// An article split evenly across two topics must fail the margin gate.
$ambiguous = ArticleTopicsLocalModel::predict($model, ['title' => 'Neural lens', 'body' => '', 'tags' => []], $topics);
assertSameValue(false, $ambiguous['resolved'], 'ambiguous article must not resolve locally');
assertSameValue(null, $ambiguous['topic'], 'ambiguous article has no topic');
if ($ambiguous['margin'] >= 0.25) throw new RuntimeException('ambiguous article should have a small margin');

// Negative correction: rejecting an AI article shifts scoring away from AI.
$correctionTitle = 'Neural network model training with generative machine learning';
$before = ArticleTopicsLocalModel::predict($model, ['title' => $correctionTitle, 'body' => '', 'tags' => []], $topics);
$correctedRows = $rows;
$correctedRows[] = [
	'kind' => 'reclassified',
	'predicted' => ['AI'],
	'actual' => ['Photography'],
	'title_snapshot' => 'Neural network model training',
	'excerpt_snapshot' => '',
	'tags_snapshot' => [],
	'id_feed' => 0,
	'weight' => 6.0,
];
$corrected = ArticleTopicsLocalModel::train($correctedRows, $topics);
$after = ArticleTopicsLocalModel::predict($corrected, ['title' => $correctionTitle, 'body' => '', 'tags' => []], $topics);
if (!($after['scores']['AI'] < $before['scores']['AI'])) throw new RuntimeException('explicit rejection must reduce the rejected topic score');
if ($after['topic'] === 'AI' && $after['confidence'] >= $before['confidence']) throw new RuntimeException('explicit rejection must shift the prediction away from the rejected topic');

// Persistence round-trip is atomic and safely removable.
$modelDir = USERS_PATH . '/local-model/extensions/ArticleTopics';
ArticleTopicsLocalModel::save($modelDir, $model);
if (!is_file($modelDir . '/' . ArticleTopicsLocalModel::MODEL_FILENAME)) throw new RuntimeException('model file should exist after save');
$loaded = ArticleTopicsLocalModel::load($modelDir);
if ($loaded === null) throw new RuntimeException('saved model should load');
assertSameValue(json_encode($model, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($loaded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'saved model round-trips through JSON');
assertSameValue($model['ready'], $loaded['ready'], 'loaded model keeps readiness');
ArticleTopicsLocalModel::delete($modelDir);
assertSameValue(null, ArticleTopicsLocalModel::load($modelDir), 'deleted model no longer loads');
if (is_file($modelDir . '/' . ArticleTopicsLocalModel::MODEL_FILENAME)) throw new RuntimeException('model file should be removed after delete');

// Leave-one-out metrics use only explicit positive feedback and report sane ratios.
$holdoutTopics = ['AI', 'Photography'];
$metrics = ArticleTopicsLocalModel::evaluateHoldout($rows, $holdoutTopics);
assertSameValue(16, $metrics['evaluated'], 'all explicit positive rows for the evaluated topics are used');
if ($metrics['resolved'] < 1 || $metrics['resolved'] > $metrics['evaluated']) throw new RuntimeException('resolved count must be within the evaluated range');
if ($metrics['correct'] < 1 || $metrics['correct'] > $metrics['resolved']) throw new RuntimeException('correct count must be within the resolved range');
if (abs($metrics['coverage'] - $metrics['resolved'] / $metrics['evaluated']) > 1e-12) throw new RuntimeException('coverage should equal resolved / evaluated');
if (abs($metrics['accuracy'] - $metrics['correct'] / $metrics['resolved']) > 1e-12) throw new RuntimeException('accuracy should equal correct / resolved');
if ($metrics['coverage'] < 0.5) throw new RuntimeException('holdout coverage should be meaningful');
if ($metrics['accuracy'] < 0.8) throw new RuntimeException('holdout accuracy should be meaningful');
assertSameValue(['evaluated' => 0, 'resolved' => 0, 'correct' => 0, 'coverage' => 0.0, 'accuracy' => 0.0], ArticleTopicsLocalModel::evaluateHoldout([], $topics), 'empty feedback produces empty metrics');
