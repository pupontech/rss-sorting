<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if (!class_exists('Minz_Extension')) {
	abstract class Minz_Extension {
		private array $testConfig = [];
		protected function getUserConfigurationValue(string $key, mixed $default = null): mixed { return $this->testConfig[$key] ?? $default; }
		protected function setUserConfigurationValue(string $key, mixed $value): void { $this->testConfig[$key] = $value; }
		protected function getExtensionUserPath(): string { return sys_get_temp_dir() . '/at-learning-admin-test/extensions/ArticleTopics'; }
	}
}
require_once dirname(__DIR__, 2) . '/xExtension-ArticleTopics/extension.php';

$pdo = FreshRSS_TagDAO::$testPdo;
$store = new ArticleTopicsFeedbackStore();
$store->ensureSchema();
$store->resetAll();

// Diagnostics reports local-model classifications and lowers the AI share accordingly.
$dir = USERS_PATH . '/learning-admin/extensions/ArticleTopics';
ArticleTopicsStore::writeState($dir, [
	'pending' => [], 'processed_ids' => [], 'failures' => [],
	'metrics' => ['methods' => ['keywords' => 1, 'hybrid' => 1, 'llm' => 1, 'local_model' => 1]],
]);
$diag = ArticleTopicsAdmin::diagnostics($dir);
assertSameValue(1, $diag['methods']['local_model'], 'diagnostics counts local-model classifications');
assertSameValue(4, array_sum($diag['methods']), 'local-model classifications join the method totals');
assertSameValue(50.0, $diag['llm_share'], 'local-model classifications reduce the AI share');

$taxonomy = [
	['name' => 'AI', 'enabled' => true, 'description' => '', 'positive_keywords' => ['ai' => 1], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
	['name' => 'Finance', 'enabled' => true, 'description' => '', 'positive_keywords' => ['finance' => 1], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
];
$config = [
	'taxonomy_json' => json_encode($taxonomy, JSON_THROW_ON_ERROR),
	'learning_local_min_confidence' => 0.72,
	'learning_local_min_margin' => 0.25,
];
$base = time();
foreach ([8101, 8102, 8103] as $entryId) {
	$pdo->prepare('INSERT OR IGNORE INTO `_entry` (id) VALUES (?)')->execute([$entryId]);
	$store->recordDecision($entryId, 7, 'keywords', ['AI'], ['AI' => ['ai']], ['AI' => 3], $base + $entryId);
}
foreach ([
	8101 => 'Finance market update',
	8102 => 'Finance market update',
] as $entryId => $title) {
	$store->upsertFeedback([
		'id_entry' => $entryId,
		'id_feed' => 7,
		'kind' => 'reclassified',
		'method' => 'keywords',
		'predicted' => ['AI'],
		'actual' => ['Finance'],
		'matched' => ['AI' => ['ai']],
		'title_snapshot' => $title,
		'excerpt_snapshot' => 'Markets and investing coverage.',
		'tags' => ['markets'],
		'weight' => 3.0,
		'created_at' => $base,
		'updated_at' => $base + $entryId,
	]);
}

$model = [
	'schema' => ArticleTopicsLocalModel::SCHEMA,
	'trained_at' => 1700000000,
	'total_weight' => 42.0,
	'topic_weights' => ['AI' => 21.0, 'Finance' => 21.0],
	'vocab_size' => 10,
	'ready_topics' => ['AI', 'Finance'],
	'ready' => true,
	'default_weight' => ['AI' => 0.0, 'Finance' => 0.0],
	'weights' => ['AI' => ['t:ai' => 1.0], 'Finance' => ['t:finance' => 1.0]],
];
ArticleTopicsLocalModel::save($dir, $model);

$summary = ArticleTopicsAdmin::learningSummary($dir, $config);
assertSameValue(2, $summary['counts']['explicit'], 'learning summary counts explicit corrections');
assertSameValue(2, $summary['counts']['reclassified'], 'learning summary counts reclassifications');
assertSameValue(3, $summary['counts']['decisions'], 'learning summary counts recorded decisions');
assertSameValue(1, count($summary['health']['noisy_keywords']), 'rule health finds a noisy keyword');
assertSameValue('AI', $summary['health']['noisy_keywords'][0]['topic'], 'noisy keyword keeps its topic');
assertSameValue('ai', $summary['health']['noisy_keywords'][0]['phrase'], 'noisy keyword keeps its phrase');
assertSameValue(3, $summary['health']['noisy_keywords'][0]['hits'], 'noisy keyword counts every match');
assertSameValue(2, $summary['health']['noisy_keywords'][0]['overridden'], 'noisy keyword counts corrected matches');
assertSameValue(true, $summary['model']['exists'], 'learning summary reports a stored local model');
assertSameValue(true, $summary['model']['ready'], 'learning summary reports model readiness');
assertSameValue(42.0, $summary['model']['total_weight'], 'learning summary reports model weight');
assertSameValue(['AI', 'Finance'], $summary['model']['ready_topics'], 'learning summary reports ready topics');
assertSameValue(1700000000, $summary['model']['trained_at'], 'learning summary reports the training timestamp');
assertSameValue(2, $summary['holdout']['evaluated'] ?? null, 'ready models expose a holdout evaluation');

// Resetting clears feedback, decisions, and the persisted model.
ArticleTopicsAdmin::resetLearning($dir);
assertSameValue(['explicit' => 0, 'reclassified' => 0, 'removed' => 0, 'added' => 0, 'confirmed_implicit' => 0, 'decisions' => 0], $store->counts(), 'reset clears feedback and decisions');
assertSameValue([], $store->listRecentDecisions(10), 'reset leaves no recent decisions');
assertSameValue(null, ArticleTopicsLocalModel::load($dir), 'reset deletes the local model');
if (is_file($dir . '/' . ArticleTopicsLocalModel::MODEL_FILENAME)) { throw new RuntimeException('reset must remove the local model file'); }
$empty = ArticleTopicsAdmin::learningSummary($dir, $config);
assertSameValue(false, $empty['model']['exists'], 'empty learning summary reports no local model');
assertSameValue(0, $empty['counts']['decisions'], 'empty learning summary reports no decisions');

// The admin-safe configuration keeps learning settings but never the provider key.
$safe = ArticleTopicsExtension::configurationForAdmin([
	'api_key' => 'secret-learning-key',
	'learning_capture_enabled' => true,
	'learning_debounce_seconds' => 120,
	'learning_few_shot_enabled' => false,
	'learning_few_shot_max' => 6,
	'learning_local_model_enabled' => true,
	'learning_local_min_confidence' => 0.8,
	'learning_local_min_margin' => 0.3,
]);
assertSameValue(true, $safe['learning_capture_enabled'], 'admin config preserves learning capture');
assertSameValue(120, $safe['learning_debounce_seconds'], 'admin config preserves the debounce window');
assertSameValue(false, $safe['learning_few_shot_enabled'], 'admin config preserves few-shot capture');
assertSameValue(6, $safe['learning_few_shot_max'], 'admin config preserves the few-shot limit');
assertSameValue(true, $safe['learning_local_model_enabled'], 'admin config preserves the local model switch');
assertSameValue(0.8, $safe['learning_local_min_confidence'], 'admin config preserves the local confidence threshold');
assertSameValue(0.3, $safe['learning_local_min_margin'], 'admin config preserves the local margin threshold');
assertSameValue(true, $safe['api_key_configured'], 'admin config reports a configured provider key');
assertSameValue(false, array_key_exists('api_key', $safe), 'admin config never exposes the provider key');

// Leave the shared test database compatible with the existing ownership schema checks.
$store->resetAll();
$pdo->exec('UPDATE `_at_meta` SET schema_version = 1 WHERE id = 1');
