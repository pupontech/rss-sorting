<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

final class FeedbackTestEntry extends FreshRSS_Entry {
	public function __construct(string $title, string $content, private bool $readState = false, private array $tagList = []) {
		parent::__construct($title, $content);
	}

	public function isRead(): bool { return $this->readState; }

	public function tags(): array { return $this->tagList; }
}

final class FeedbackTestPrefixSqlitePdo extends PDO {
	public function __construct(string $path, private string $prefixValue) {
		parent::__construct('sqlite:' . $path);
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	}

	public function dbType(): string { return 'sqlite'; }

	public function prefix(): string { return $this->prefixValue; }

	private function autoPrefix(string $sql): string { return str_replace('`_', '`' . $this->prefixValue, $sql); }

	public function exec(string $statement): int|false { return parent::exec($this->autoPrefix($statement)); }

	public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->autoPrefix($query), $options); }

	public function query(string $query, ?int $fetch_mode = null, ...$fetch_mode_args): PDOStatement|false {
		$query = $this->autoPrefix($query);
		return $fetch_mode === null ? parent::query($query) : parent::query($query, $fetch_mode, ...$fetch_mode_args);
	}
}

final class FeedbackTestFakeStatement extends PDOStatement {
	public array $executions = [];

	public function __construct(public string $sql, private mixed $columnResult = false) {}

	public function execute(?array $params = null): bool {
		$this->executions[] = $params ?? [];
		return true;
	}

	public function fetchColumn(int $column = 0): mixed { return $this->columnResult; }
}

final class FeedbackTestRecordingPdo extends PDO {
	/** @var list<string> */ public array $executed = [];
	/** @var list<string> */ public array $prepared = [];
	/** @var list<string> */ public array $queried = [];
	/** @var list<FeedbackTestFakeStatement> */ public array $statements = [];

	public function __construct(private string $type, private string $prefixValue = '', private bool $indexExists = false) {
		parent::__construct('sqlite::memory:');
	}

	public function dbType(): string { return $this->type; }

	public function prefix(): string { return $this->prefixValue; }

	public function exec(string $statement): int|false {
		$this->executed[] = $statement;
		return 0;
	}

	public function prepare(string $query, array $options = []): PDOStatement|false {
		$this->prepared[] = $query;
		$statement = new FeedbackTestFakeStatement($query, str_contains($query, 'information_schema.statistics') && $this->indexExists ? 1 : false);
		$this->statements[] = $statement;
		return $statement;
	}

	public function query(string $query, ?int $fetch_mode = null, ...$fetch_mode_args): PDOStatement|false {
		$this->queried[] = $query;
		return new FeedbackTestFakeStatement($query);
	}
}

$pdo = FreshRSS_TagDAO::$testPdo;
$pdo->exec('DROP TABLE IF EXISTS `_at_decisions`');
$pdo->exec('DROP TABLE IF EXISTS `_at_feedback`');
$pdo->exec('DROP TABLE IF EXISTS `_at_meta`');
$pdo->exec('CREATE TABLE `_at_meta` (id INTEGER NOT NULL PRIMARY KEY, schema_version INTEGER NOT NULL)');
$pdo->exec('INSERT INTO `_at_meta` (id, schema_version) VALUES (1, 1)');

$store = new ArticleTopicsFeedbackStore();
$store->ensureSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'schema version 1 upgrades to 2');
$store->ensureSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'schema ensure is idempotent');
foreach (['_at_decisions', '_at_feedback'] as $table) {
	$check = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
	$check->execute([$table]);
	assertSameValue(1, (int)$check->fetchColumn(), $table . ' is created');
	$check->closeCursor();
}
unset($check);

// A missing metadata row is initialized at the supported version.
$pdo->exec('DROP TABLE `_at_meta`');
$store->ensureSchema();
assertSameValue(2, (int)$pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1')->fetchColumn(), 'missing metadata initializes schema 2');

// A version from a newer extension build is never silently downgraded.
$pdo->exec('UPDATE `_at_meta` SET schema_version = 3');
assertThrows(static fn() => $store->ensureSchema(), RuntimeException::class, 'newer schema version is rejected');
$pdo->exec('UPDATE `_at_meta` SET schema_version = 2');

$pdo->exec('CREATE TABLE IF NOT EXISTS `_at_override` (id_entry INTEGER NOT NULL PRIMARY KEY)');
$pdo->exec('DELETE FROM `_at_override` WHERE id_entry BETWEEN 9001 AND 9020');

$prefix = 'Topic: ';
$allowed = ['AI', 'Finance', 'Software & Web'];
$tagIds = ['Topic: AI' => 9101, 'Topic: Finance' => 9102, 'Topic: Software & Web' => 9103];
$tagId = static function (string $name) use ($pdo, $tagIds): int {
	$insert = $pdo->prepare('INSERT OR IGNORE INTO `_tag` (id, name) VALUES (?, ?)');
	$insert->execute([$tagIds[$name], $name]);
	$select = $pdo->prepare('SELECT id FROM `_tag` WHERE name = ?');
	$select->execute([$name]);
	return (int)$select->fetchColumn();
};
$setLabels = static function (int $entryId, array $names) use ($pdo, $tagId, $prefix): void {
	$delete = $pdo->prepare('DELETE FROM `_entrytag` WHERE id_entry = ?');
	$delete->execute([$entryId]);
	foreach ($names as $name) {
		$insert = $pdo->prepare('INSERT OR IGNORE INTO `_entrytag` (id_tag, id_entry) VALUES (?, ?)');
		$insert->execute([$tagId($prefix . $name), $entryId]);
	}
};
$entryFor = static function (int $entryId, string $title, string $content, bool $read = false, array $tags = []) use ($pdo): void {
	$insert = $pdo->prepare('INSERT OR IGNORE INTO `_entry` (id) VALUES (?)');
	$insert->execute([$entryId]);
	FreshRSS_Factory::$entryDao->entries[(string)$entryId] = new FeedbackTestEntry($title, $content, $read, $tags);
};

$base = time();
$reconciler = new ArticleTopicsFeedbackReconciler($store, ['learning_debounce_seconds' => 300, 'learning_implicit_days' => 7]);

// A changed label set is only recorded after it has remained stable for the debounce window.
$entryFor(9001, 'AI story', '<p>Artificial intelligence</p>', false, ['ai']);
$setLabels(9001, ['AI']);
$store->recordDecision(9001, 1, 'keywords', ['AI'], ['AI' => ['artificial intelligence']], ['AI' => 3], $base);
$setLabels(9001, ['Software & Web']);

$first = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 10);
assertSameValue(1, $first['checked'], 'changed entry is checked');
assertSameValue(1, $first['debounced'], 'first observation starts the debounce window');
assertSameValue(0, $first['explicit'], 'first observation does not record feedback');
$second = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 20);
assertSameValue(1, $second['debounced'], 'an unchanged edit inside the window stays debounced');
assertSameValue(0, $second['explicit'], 'debounced change remains unrecorded');
$third = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 400);
assertSameValue(1, $third['explicit'], 'stable change after the window becomes explicit feedback');
assertSameValue(0, $third['debounced'], 'stable change is no longer debounced');

$reclassified = $store->listFeedback(['reclassified']);
assertSameValue(1, count($reclassified), 'one reclassification is stored');
assertSameValue(9001, (int)$reclassified[0]['id_entry'], 'reclassification keeps the entry ID');
assertSameValue(['AI'], $reclassified[0]['predicted'], 'reclassification keeps the predicted labels');
assertSameValue(['Software & Web'], $reclassified[0]['actual'], 'reclassification keeps the observed labels');
assertSameValue('keywords', $reclassified[0]['method'], 'reclassification keeps the classifier method');
assertSameValue(3.0, (float)$reclassified[0]['weight'], 'reclassification has the strongest weight');
assertSameValue('AI story', $reclassified[0]['title_snapshot'], 'reclassification stores a title snapshot');
assertSameValue('Artificial intelligence', $reclassified[0]['excerpt_snapshot'], 'reclassification stores a plain-text excerpt');
assertSameValue(['ai'], $reclassified[0]['tags'], 'reclassification stores entry tags');

// A pure removal is recorded once its pending diff has been stable.
$entryFor(9002, 'Removed story', 'body');
$setLabels(9002, ['AI', 'Finance']);
$store->recordDecision(9002, 2, 'hybrid', ['AI', 'Finance'], ['AI' => ['ai']], ['AI' => 2, 'Finance' => 2], $base - 100);
$setLabels(9002, ['AI']);
$store->updatePendingDiff(9002, hash('sha256', (string)json_encode(['AI'])), $base - 1000);
$removal = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 500);
assertSameValue(1, $removal['explicit'], 'stable removal is recorded');
$removed = $store->listFeedback(['removed']);
assertSameValue(1, count($removed), 'one removal is stored');
assertSameValue(['AI', 'Finance'], $removed[0]['predicted'], 'removal keeps the full prediction');
assertSameValue(['AI'], $removed[0]['actual'], 'removal keeps the remaining labels');
assertSameValue(2.0, (float)$removed[0]['weight'], 'removal has the removal weight');

// A manual addition is recorded analogously.
$entryFor(9003, 'Added story', 'body');
$setLabels(9003, ['AI']);
$store->recordDecision(9003, 3, 'llm', ['AI'], [], ['AI' => 1], $base - 100);
$setLabels(9003, ['AI', 'Finance']);
$store->updatePendingDiff(9003, hash('sha256', (string)json_encode(['AI', 'Finance'])), $base - 1000);
$addition = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 600);
assertSameValue(1, $addition['explicit'], 'stable manual addition is recorded');
$added = $store->listFeedback(['added']);
assertSameValue(1, count($added), 'one addition is stored');
assertSameValue(['AI'], $added[0]['predicted'], 'addition keeps the prediction');
assertSameValue(['AI', 'Finance'], $added[0]['actual'], 'addition keeps the manual label');
assertSameValue(2.0, (float)$added[0]['weight'], 'addition has the addition weight');

// An untouched read entry confirms implicitly after the configured delay.
$entryFor(9004, 'Implicit read', 'body', true);
$setLabels(9004, ['AI']);
$store->recordDecision(9004, 4, 'keywords', ['AI'], [], ['AI' => 2], $base - 8 * 86400);
$entryFor(9005, 'Implicit unread', 'body', false);
$setLabels(9005, ['AI']);
$store->recordDecision(9005, 5, 'keywords', ['AI'], [], ['AI' => 2], $base - 8 * 86400);
$entryFor(9006, 'Implicit recent', 'body', true);
$setLabels(9006, ['AI']);
$store->recordDecision(9006, 6, 'keywords', ['AI'], [], ['AI' => 2], $base - 86400);

$implicit = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 700);
assertSameValue(3, $implicit['checked'], 'read and unread untouched decisions are checked');
assertSameValue(1, $implicit['implicit'], 'only the old read untouched entry is confirmed');
assertSameValue(0, $implicit['explicit'], 'untouched entries do not create explicit feedback');
$confirmed = $store->listFeedback(['confirmed_implicit']);
assertSameValue(1, count($confirmed), 'one implicit confirmation is stored');
assertSameValue(9004, (int)$confirmed[0]['id_entry'], 'implicit confirmation keeps the entry ID');
assertSameValue(0.5, (float)$confirmed[0]['weight'], 'implicit confirmation has the lightest weight');
assertSameValue(['AI'], $confirmed[0]['actual'], 'implicit confirmation keeps the observed labels');

$pending = array_map('intval', array_column($store->listDecisionsForReconcile(200), 'id_entry'));
sort($pending);
assertSameValue([9005, 9006], $pending, 'unread and recent decisions stay pending');

// A manual override suppresses implicit learning.
$entryFor(9007, 'Override read', 'body', true);
$setLabels(9007, ['AI']);
$store->recordDecision(9007, 7, 'keywords', ['AI'], [], ['AI' => 2], $base - 8 * 86400);
$pdo->prepare('INSERT INTO `_at_override` (id_entry) VALUES (?)')->execute([9007]);
$overridden = $reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 800);
assertSameValue(0, $overridden['implicit'], 'manual override suppresses implicit confirmation');
assertSameValue(0, (int)$pdo->query('SELECT COUNT(*) FROM `_at_feedback` WHERE id_entry = 9007')->fetchColumn(), 'override leaves no feedback row');

// Retention expiry marks the decision so later label removal is never learned.
$entryFor(9008, 'Retention story', 'body');
$setLabels(9008, ['AI']);
$store->recordDecision(9008, 8, 'keywords', ['AI'], [], ['AI' => 2], $base);
$setLabels(9008, []);
$store->markRetentionExpired(9008);
$reconciler->reconcile($allowed, $prefix, microtime(true) + 5, 200, $base + 900);
assertSameValue(-1, (int)$pdo->query('SELECT reconciled_at FROM `_at_decisions` WHERE id_entry = 9008')->fetchColumn(), 'retention decision is marked expired');
assertSameValue(0, (int)$pdo->query('SELECT COUNT(*) FROM `_at_feedback` WHERE id_entry = 9008')->fetchColumn(), 'retention removal is not recorded as feedback');
$pending = array_map('intval', array_column($store->listDecisionsForReconcile(200), 'id_entry'));
assertSameValue(false, in_array(9008, $pending, true), 'retention decision is excluded from reconciliation');

// Pruning removes expired decisions and then trims the oldest rows beyond the row cap.
$store->resetAll();
assertSameValue(['explicit' => 0, 'reclassified' => 0, 'removed' => 0, 'added' => 0, 'confirmed_implicit' => 0, 'decisions' => 0], $store->counts(), 'reset removes all feedback and decisions');
assertSameValue([], $store->listRecentDecisions(10), 'reset leaves no recent decisions');

$entryFor(9010, 'Old decision', 'body');
$entryFor(9011, 'Recent decision', 'body');
$store->recordDecision(9010, 10, 'keywords', ['AI'], [], ['AI' => 1], $base - 100 * 86400);
$store->recordDecision(9011, 11, 'keywords', ['AI'], [], ['AI' => 1], $base - 100);
assertSameValue(1, $store->pruneDecisions(5000, 90 * 86400, $base), 'expired decision is pruned');
assertSameValue(1, $store->counts()['decisions'], 'only the recent decision remains after age pruning');

$entryFor(9012, 'Second decision', 'body');
$entryFor(9013, 'Third decision', 'body');
$entryFor(9014, 'Fourth decision', 'body');
$store->recordDecision(9012, 12, 'keywords', ['AI'], [], ['AI' => 1], $base - 30);
$store->recordDecision(9013, 13, 'keywords', ['AI'], [], ['AI' => 1], $base - 20);
$store->recordDecision(9014, 14, 'keywords', ['AI'], [], ['AI' => 1], $base - 10);
assertSameValue(2, $store->pruneDecisions(2, 7776000, $base), 'oldest excess decisions are pruned');
assertSameValue(2, $store->counts()['decisions'], 'row cap is enforced');
$recent = $store->listRecentDecisions(10);
assertSameValue([9014, 9013], array_map(static fn(array $row): int => (int)$row['id_entry'], $recent), 'recent decisions are newest first');
assertSameValue(['AI'], $recent[0]['predicted'], 'recent decision JSON is decoded');
assertSameValue(['AI' => 1], $recent[0]['scores'], 'recent decision score JSON is decoded');

$store->resetAll();
assertSameValue(0, $store->counts()['decisions'], 'reset clears decisions after pruning');
assertSameValue([], $store->listFeedback(), 'reset clears feedback after pruning');

// Leave the shared test database compatible with the existing ownership schema checks.
$pdo->exec('DELETE FROM `_at_override` WHERE id_entry BETWEEN 9001 AND 9020');
$pdo->exec('UPDATE `_at_meta` SET schema_version = 1 WHERE id = 1');

// Regression: repeated schema setup with Minz_Pdo-style autoPrefix resolves index names consistently.
$withStorePdo = static function (PDO $connection, callable $callback): void {
	$previous = FreshRSS_TagDAO::$testPdo;
	FreshRSS_TagDAO::$testPdo = $connection;
	try {
		$callback(new ArticleTopicsFeedbackStore());
	} finally {
		FreshRSS_TagDAO::$testPdo = $previous;
	}
};
$prefixCases = [
	'' => ['at_feedback_feed', 'at_feedback_kind_updated'],
	'freshrss_' => ['freshrss_at_feedback_feed', 'freshrss_at_feedback_kind_updated'],
];
foreach ($prefixCases as $testPrefix => $expectedIndexes) {
	$sqlitePath = sys_get_temp_dir() . '/article-topics-feedback-index-' . getmypid() . '-' . ($testPrefix === '' ? 'empty' : 'prefixed') . '.sqlite';
	if (is_file($sqlitePath)) {
		unlink($sqlitePath);
	}
	$prefixedPdo = new FeedbackTestPrefixSqlitePdo($sqlitePath, $testPrefix);
	$prefixedPdo->exec('CREATE TABLE `_entry` (id INTEGER PRIMARY KEY)');
	$withStorePdo($prefixedPdo, static function (ArticleTopicsFeedbackStore $prefixedStore): void {
		$prefixedStore->ensureSchema();
		$prefixedStore->ensureSchema();
	});
	$indexRows = $prefixedPdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
	assertSameValue($expectedIndexes, $indexRows, 'repeated ensureSchema creates the expected indexes for prefix "' . $testPrefix . '"');
	$prefixedPdo = null;
	unlink($sqlitePath);
}

// Regression: PostgreSQL uses backticked identifiers and CREATE INDEX IF NOT EXISTS so Minz_PdoPgsql can rewrite them.
$pgPrefix = 'freshrss_';
$pgsqlPdo = new FeedbackTestRecordingPdo('pgsql', $pgPrefix);
$withStorePdo($pgsqlPdo, static function (ArticleTopicsFeedbackStore $pgsqlStore): void {
	$pgsqlStore->ensureSchema();
});
$pgsqlIndexSql = array_values(array_filter($pgsqlPdo->executed, static fn(string $sql): bool => str_starts_with($sql, 'CREATE INDEX')));
assertSameValue([
	'CREATE INDEX IF NOT EXISTS `_at_feedback_kind_updated` ON `_at_feedback` (kind, updated_at)',
	'CREATE INDEX IF NOT EXISTS `_at_feedback_feed` ON `_at_feedback` (id_feed)',
], $pgsqlIndexSql, 'PostgreSQL index creation uses backticks and IF NOT EXISTS');
assertSameValue([], array_values(array_filter($pgsqlPdo->prepared, static fn(string $sql): bool => str_contains($sql, 'information_schema') || str_contains($sql, 'sqlite_master'))), 'PostgreSQL does not query a catalog for indexes');
assertSameValue([
	'CREATE INDEX IF NOT EXISTS "freshrss_at_feedback_kind_updated" ON "freshrss_at_feedback" (kind, updated_at)',
	'CREATE INDEX IF NOT EXISTS "freshrss_at_feedback_feed" ON "freshrss_at_feedback" (id_feed)',
], array_map(static fn(string $sql): string => str_replace('`', '"', str_replace('`_', '`' . $pgPrefix, $sql)), $pgsqlIndexSql), 'PostgreSQL rewrite yields prefixed double-quoted identifiers');

// Regression: MySQL resolves prefixed table/index names before querying information_schema.statistics.
foreach (array_keys($prefixCases) as $testPrefix) {
	$mysqlPdo = new FeedbackTestRecordingPdo('mysql', $testPrefix);
	$withStorePdo($mysqlPdo, static function (ArticleTopicsFeedbackStore $mysqlStore): void {
		$mysqlStore->ensureSchema();
	});
	$mysqlIndexParams = [];
	foreach ($mysqlPdo->statements as $statement) {
		if (str_contains($statement->sql, 'information_schema.statistics')) {
			$mysqlIndexParams[] = $statement->executions[0] ?? [];
		}
	}
	$resolvedTable = $testPrefix . 'at_feedback';
	assertSameValue([
		[':table' => $resolvedTable, ':name' => $testPrefix . 'at_feedback_kind_updated'],
		[':table' => $resolvedTable, ':name' => $testPrefix . 'at_feedback_feed'],
	], $mysqlIndexParams, 'MySQL information_schema parameters resolve prefix "' . $testPrefix . '"');
	$mysqlIndexSql = array_values(array_filter($mysqlPdo->executed, static fn(string $sql): bool => str_starts_with($sql, 'CREATE INDEX')));
	assertSameValue([
		'CREATE INDEX `_at_feedback_kind_updated` ON `_at_feedback` (kind, updated_at)',
		'CREATE INDEX `_at_feedback_feed` ON `_at_feedback` (id_feed)',
	], $mysqlIndexSql, 'MySQL CREATE INDEX keeps backticks for prefix "' . $testPrefix . '"');
}

// Regression: MySQL skips index creation when information_schema already reports the index.
$mysqlExistingPdo = new FeedbackTestRecordingPdo('mysql', 'freshrss_', true);
$withStorePdo($mysqlExistingPdo, static function (ArticleTopicsFeedbackStore $mysqlStore): void {
	$mysqlStore->ensureSchema();
});
assertSameValue([], array_values(array_filter($mysqlExistingPdo->executed, static fn(string $sql): bool => str_starts_with($sql, 'CREATE INDEX'))), 'MySQL reuses an existing index');
