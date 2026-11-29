<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$pdo = FreshRSS_TagDAO::$testPdo;
$prefix = 'Topic: ';
$taxonomy = [
	['name' => 'AI', 'enabled' => true, 'description' => 'Artificial intelligence', 'positive_keywords' => ['neural network' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
	['name' => 'Finance', 'enabled' => true, 'description' => 'Markets and investing', 'positive_keywords' => ['stock market' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
];
$originalEntries = FreshRSS_Factory::$entryDao->entries;
$originalSearched = FreshRSS_Factory::$entryDao->searchedIds;

// The ownership schema must accept both the legacy version and the feedback
// upgrade, in either order, so a learning upgrade never blocks classification.
$pdo->exec('DROP TABLE IF EXISTS `_at_decisions`');
$pdo->exec('DROP TABLE IF EXISTS `_at_feedback`');
$pdo->exec('DROP TABLE IF EXISTS `_at_meta`');

$dao = new ArticleTopicsAtomicTagDAO();
$dao->ensureOwnershipSchema();
assertSameValue(1, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'ownership schema starts at version 1');

$store = new ArticleTopicsFeedbackStore();
$store->ensureSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'feedback schema upgrades metadata to version 2');

$dao->ensureOwnershipSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'ownership schema accepts the upgraded version');
$store->ensureSchema();
$dao->ensureOwnershipSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'repeated schema ensures stay at version 2');

$pdo->exec('UPDATE `_at_meta` SET schema_version = 3 WHERE id = 1');
assertThrows(static fn() => $dao->ensureOwnershipSchema(), RuntimeException::class, 'unknown schema versions are still rejected');
$pdo->exec('UPDATE `_at_meta` SET schema_version = 2 WHERE id = 1');

$tagId = static function (string $name) use ($pdo): int {
	$pdo->prepare('INSERT OR IGNORE INTO `_tag`(name) VALUES(?)')->execute([$name]);
	$select = $pdo->prepare('SELECT id FROM `_tag` WHERE name = ?');
	$select->execute([$name]);
	return (int)$select->fetchColumn();
};
$aiTag = $tagId('Topic: AI');
$financeTag = $tagId('Topic: Finance');

// Retention expiry removes owned labels, so it must also mark the recorded
// decision as intentionally expired instead of looking like a user removal.
$pdo->exec('DELETE FROM `_at_override` WHERE id_entry BETWEEN 9501 AND 9520');
$pdo->exec('DELETE FROM `_at_owned` WHERE id_entry BETWEEN 9501 AND 9520');
$pdo->exec('DELETE FROM `_entrytag` WHERE id_entry BETWEEN 9501 AND 9520');
$pdo->exec('DELETE FROM `_at_decisions` WHERE id_entry BETWEEN 9501 AND 9520');
$pdo->exec('DELETE FROM `_at_feedback` WHERE id_entry BETWEEN 9501 AND 9520');
$pdo->exec('DELETE FROM `_entry` WHERE id BETWEEN 9501 AND 9520');

$now = time();
$insertEntry = $pdo->prepare('INSERT INTO `_entry`(id, `date`) VALUES(?, ?)');
$insertPair = $pdo->prepare('INSERT INTO `_entrytag`(id_tag, id_entry) VALUES(?, ?)');
$insertOwned = $pdo->prepare('INSERT INTO `_at_owned`(id_entry, id_tag) VALUES(?, ?)');
foreach ([9501 => $now - 2000, 9502 => $now - 2000, 9503 => $now] as $entryId => $date) {
	$insertEntry->execute([$entryId, $date]);
}
foreach ([9501, 9502, 9503] as $entryId) {
	$insertPair->execute([$aiTag, $entryId]);
	$insertOwned->execute([$entryId, $aiTag]);
}
foreach ([9501, 9502, 9503] as $entryId) {
	$store->recordDecision($entryId, 1, 'keywords', ['AI'], ['AI' => ['neural network']], ['AI' => 3], $now - 10);
	// If retention failed to flag these, the pending diff would immediately be
	// recorded as an explicit "removed" correction on the next reconcile pass.
	$store->updatePendingDiff($entryId, hash('sha256', (string)json_encode([])), $now - 1000);
	FreshRSS_Factory::$entryDao->entries[(string)$entryId] = new FreshRSS_Entry('Neural network story', 'body');
}

$retention = new ArticleTopicsRetention();
assertSameValue(2, $retention->expireOwned(['retention_days' => '0.01'], microtime(true) + 5, 500), 'expired owned labels are removed');
assertSameValue(-1, (int)$pdo->query('SELECT reconciled_at FROM `_at_decisions` WHERE id_entry = 9501')->fetchColumn(), 'expired decision is marked retention-expired');
assertSameValue(-1, (int)$pdo->query('SELECT reconciled_at FROM `_at_decisions` WHERE id_entry = 9502')->fetchColumn(), 'second expired decision is marked retention-expired');
assertSameValue(0, (int)$pdo->query('SELECT reconciled_at FROM `_at_decisions` WHERE id_entry = 9503')->fetchColumn(), 'live decision is left untouched');
assertSameValue(1, (int)$pdo->query('SELECT COUNT(*) FROM `_entrytag` WHERE id_entry = 9503 AND id_tag = ' . $aiTag)->fetchColumn(), 'live owned label remains');

$reconciler = new ArticleTopicsFeedbackReconciler($store, ['learning_debounce_seconds' => 300, 'learning_implicit_days' => 7]);
$afterRetention = $reconciler->reconcile(['AI', 'Finance'], $prefix, microtime(true) + 5, 200, $now);
assertSameValue(0, $afterRetention['explicit'], 'retention expiry is never learned as an explicit removal');
assertSameValue(0, (int)$pdo->query('SELECT COUNT(*) FROM `_at_feedback` WHERE id_entry IN (9501, 9502)')->fetchColumn(), 'retention expiry stores no feedback');
$pendingAfterRetention = array_map('intval', array_column($store->listDecisionsForReconcile(200), 'id_entry'));
assertSameValue(false, in_array(9501, $pendingAfterRetention, true) || in_array(9502, $pendingAfterRetention, true), 'retention decisions are excluded from reconciliation');

// The worker records every applied decision and reconciles user edits on a
// later run without disturbing the classification contract.
$workerDir = USERS_PATH . '/learning-worker/extensions/ArticleTopics';
$removeDir = static function (string $path) use (&$removeDir): void {
	if (!is_dir($path)) { return; }
	foreach (scandir($path) ?: [] as $name) {
		if ($name === '.' || $name === '..') { continue; }
		$child = $path . '/' . $name;
		if (is_dir($child)) { $removeDir($child); } else { unlink($child); }
	}
	rmdir($path);
};
$removeDir($workerDir);

$config = [
	'enabled' => true,
	'mode' => 'keywords',
	'max_topics' => 2,
	'taxonomy_json' => json_encode($taxonomy, JSON_THROW_ON_ERROR),
	'api_url' => 'http://127.0.0.1:1',
	'model' => 'mock',
	'learning_debounce_seconds' => 300,
	'learning_implicit_days' => 7,
];
try {
	$insertEntry->execute([9504, $now]);
	FreshRSS_Factory::$entryDao->entries = ['9504' => new FreshRSS_Entry('Neural network breakthrough', 'A neural network model.')];
	FreshRSS_Factory::$entryDao->searchedIds = [];

	assertSameValue(0, (new ArticleTopicsWorker('learning-worker', $config, 20))->run(10), 'worker run completes with learning capture enabled');

	$decision = $pdo->query('SELECT method, predicted_json, reconciled_at FROM `_at_decisions` WHERE id_entry = 9504')->fetch(PDO::FETCH_ASSOC);
	assertSameValue(true, is_array($decision), 'worker records a decision for the classified entry');
	assertSameValue('keywords', $decision['method'], 'decision keeps the classifier method');
	assertSameValue(['AI'], json_decode((string)$decision['predicted_json'], true), 'decision keeps the predicted labels');
	assertSameValue(0, (int)$decision['reconciled_at'], 'fresh decision starts unreconciled');
	assertSameValue(1, (int)$pdo->query('SELECT COUNT(*) FROM `_entrytag` WHERE id_entry = 9504 AND id_tag = ' . $aiTag)->fetchColumn(), 'worker applies the predicted label');
	assertSameValue(1, (int)$pdo->query('SELECT COUNT(*) FROM `_at_owned` WHERE id_entry = 9504 AND id_tag = ' . $aiTag)->fetchColumn(), 'worker records ownership of the applied label');

	// Simulate the user replacing the predicted label with a different topic.
	$pdo->prepare('DELETE FROM `_entrytag` WHERE id_entry = 9504 AND id_tag = ?')->execute([$aiTag]);
	$insertPair->execute([$financeTag, 9504]);
	$store->updatePendingDiff(9504, hash('sha256', (string)json_encode(['Finance'])), $now - 1000);

	assertSameValue(0, (new ArticleTopicsWorker('learning-worker', $config, 20))->run(10), 'second worker run completes');

	$feedback = $store->listFeedback(['reclassified']);
	assertSameValue(1, count($feedback), 'user edit on the next run becomes explicit feedback');
	assertSameValue(9504, (int)$feedback[0]['id_entry'], 'feedback keeps the edited entry');
	assertSameValue(['AI'], $feedback[0]['predicted'], 'feedback keeps the original prediction');
	assertSameValue(['Finance'], $feedback[0]['actual'], 'feedback keeps the observed labels');
	assertSameValue('keywords', $feedback[0]['method'], 'feedback keeps the decision method');
	assertSameValue(3.0, (float)$feedback[0]['weight'], 'reclassification feedback keeps the strongest weight');
	assertSameValue(true, (int)$pdo->query('SELECT reconciled_at FROM `_at_decisions` WHERE id_entry = 9504')->fetchColumn() > 0, 'reconciled decision is marked done');
	assertSameValue(true, is_file($workerDir . '/' . ArticleTopicsLocalModel::MODEL_FILENAME), 'explicit feedback rebuilds the local model');
} finally {
	FreshRSS_Factory::$entryDao->entries = $originalEntries;
	FreshRSS_Factory::$entryDao->searchedIds = $originalSearched;
	$removeDir($workerDir);
	$pdo->exec('DELETE FROM `_at_feedback` WHERE id_entry BETWEEN 9501 AND 9520');
	$pdo->exec('DELETE FROM `_at_decisions` WHERE id_entry BETWEEN 9501 AND 9520');
	$pdo->exec('DELETE FROM `_at_override` WHERE id_entry BETWEEN 9501 AND 9520');
	$pdo->exec('DELETE FROM `_at_owned` WHERE id_entry BETWEEN 9501 AND 9520');
	$pdo->exec('DELETE FROM `_entrytag` WHERE id_entry BETWEEN 9501 AND 9520');
	$pdo->exec('DELETE FROM `_entry` WHERE id BETWEEN 9501 AND 9520');
}
