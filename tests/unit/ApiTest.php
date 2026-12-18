<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/xExtension-ArticleTopics/lib/ArticleTopicsApi.php';

final class ApiTestEntry extends FreshRSS_Entry {
	public function __construct(string $title, string $content, private int $feed = 7, private array $tagList = ['linux']) {
		parent::__construct($title, $content);
	}

	public function feedId(): int { return $this->feed; }

	public function tags(): array { return $this->tagList; }
}

// 1. Entry ID parsing (decimal, 16-char hex, and full Google Reader item URI)
assertSameValue(12345, ArticleTopicsApi::parseEntryId('12345'), 'decimal entry ID');
assertSameValue(12345, ArticleTopicsApi::parseEntryId('0000000000003039'), '16-char hex entry ID');
assertSameValue(4660, ArticleTopicsApi::parseEntryId('0000000000001234'), '16-char all-digit hex ID with leading zero');
assertSameValue(12345, ArticleTopicsApi::parseEntryId('tag:google.com,2005:reader/item/0000000000003039'), 'Google Reader item URI');
assertSameValue(null, ArticleTopicsApi::parseEntryId(''), 'empty entry ID rejected');
assertSameValue(null, ArticleTopicsApi::parseEntryId('not-an-id'), 'invalid entry ID rejected');

// Use an isolated SQLite database and restore shared globals so other tests in tests/run.php are unaffected.
$previousPdo = FreshRSS_TagDAO::$testPdo;
$previousEntries = FreshRSS_Factory::$entryDao->entries;
$apiDbPath = USERS_PATH . '/api-test-' . getmypid() . '.sqlite';
if (is_file($apiDbPath)) {
	@unlink($apiDbPath);
}
$pdo = new TestPDO('sqlite:' . $apiDbPath);
$pdo->exec('CREATE TABLE `_entry`(id INTEGER PRIMARY KEY, date INTEGER); CREATE TABLE `_tag`(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE); CREATE TABLE `_entrytag`(id_tag INTEGER, id_entry INTEGER, PRIMARY KEY(id_tag,id_entry));');
FreshRSS_TagDAO::$testPdo = $pdo;
FreshRSS_Factory::$entryDao->entries = [];

try {

$entryId = 5001;
$hexEntryId = sprintf('%016x', $entryId);
$pdo->exec("INSERT INTO `_entry`(id, date) VALUES ({$entryId}, 1700000000)");
FreshRSS_Factory::$entryDao->entries[(string)$entryId] = new ApiTestEntry(
	'10GbE Network Switch Benchmark',
	'A deep dive into managed 10GbE homelab network switches.',
	12,
	['networking', 'homelab'],
);

$extDir = USERS_PATH . '/alice/extensions/ArticleTopics';
ArticleTopicsStore::ensureDir($extDir);
$taxonomyJson = ArticleTopicsStore::defaultTaxonomyJson();
$config = [
	'enabled' => true,
	'mode' => 'hybrid',
	'label_prefix' => 'Topic: ',
	'max_topics' => 1,
	'learning_capture_enabled' => true,
	'taxonomy_json' => $taxonomyJson,
];

// 2. Status endpoint
$statusRes = ArticleTopicsApi::dispatch('GET', 'status', [], '', 'alice', $config, $extDir);
assertSameValue(200, $statusRes['status'], 'status returns 200');
assertSameValue(true, $statusRes['body']['ok'], 'status ok');
assertSameValue('Topic: ', $statusRes['body']['label_prefix'], 'status prefix');
assertSameValue(true, count($statusRes['body']['topics']) >= 5, 'status includes enabled topics');

// Seed an automated decision + owned label ("Topic: Video Games")
$tagDao = new ArticleTopicsAtomicTagDAO();
$tagDao->ensureOwnershipSchema();
$feedbackStore = new ArticleTopicsFeedbackStore();
$feedbackStore->ensureSchema();

$vgTagId = $tagDao->addTag(['name' => 'Topic: Video Games']);
$tagDao->insertPairAndOwnership((int)$vgTagId, (string)$entryId);
$feedbackStore->recordDecision(
	$entryId,
	12,
	'keywords',
	['Video Games'],
	['Video Games' => ['switch']],
	['Video Games' => 0.88],
	1700000100,
);

// 3. Article inspection via Google Reader item URI
$articleRes = ArticleTopicsApi::dispatch(
	'GET',
	'article',
	['id' => 'tag:google.com,2005:reader/item/' . $hexEntryId],
	'',
	'alice',
	$config,
	$extDir,
);
assertSameValue(200, $articleRes['status'], 'article returns 200');
assertSameValue(['Video Games'], $articleRes['body']['current_topics'], 'article returns current topic');
assertSameValue('keywords', $articleRes['body']['decision']['method'], 'article returns decision method');
assertSameValue(['Video Games' => ['switch']], (array)$articleRes['body']['decision']['matched'], 'article returns matched keywords');

// 4. Reclassify with user note + negative keyword hint
$savedTaxonomy = null;
$reclassifyBody = json_encode([
	'id' => 'tag:google.com,2005:reader/item/' . $hexEntryId,
	'action' => 'reclassify',
	'topics' => ['Hardware'],
	'note' => 'Network switch, not Nintendo Switch',
	'keyword_hint' => [
		'type' => 'negative',
		'topic' => 'Video Games',
		'phrase' => 'network switch',
	],
], JSON_THROW_ON_ERROR);

$feedbackRes = ArticleTopicsApi::dispatch(
	'POST',
	'feedback',
	[],
	$reclassifyBody,
	'alice',
	$config,
	$extDir,
	static function (string $json) use (&$savedTaxonomy): void { $savedTaxonomy = $json; },
	1700000200,
);
assertSameValue(200, $feedbackRes['status'], 'reclassify returns 200');
assertSameValue(['Hardware'], $feedbackRes['body']['current_topics'], 'entry relabeled to Hardware');
assertSameValue('reclassified', $feedbackRes['body']['feedback']['kind'], 'feedback recorded as reclassified');
assertSameValue('Network switch, not Nintendo Switch', $feedbackRes['body']['feedback']['user_note'], 'user note persisted');
assertSameValue(true, $feedbackRes['body']['hint_applied'], 'keyword hint applied');
assertSameValue(true, $tagDao->hasManualOverride((string)$entryId), 'manual override set on entry');
assertSameValue(true, is_string($savedTaxonomy) && str_contains($savedTaxonomy, 'network switch'), 'negative keyword added to taxonomy');

// Verify decision is reconciled and user_note flows into Advisor prompt
$reconcilePending = $feedbackStore->listDecisionsForReconcile(50);
assertSameValue(0, count($reconcilePending), 'decision marked reconciled immediately');
$storedRows = $feedbackStore->listFeedback(['reclassified'], 10);
assertSameValue('Network switch, not Nintendo Switch', $storedRows[0]['user_note'], 'stored feedback has user_note');
$advisorPrompt = ArticleTopicsAdvisor::buildLlmPrompt($storedRows, ArticleTopicsStore::validateTaxonomy($taxonomyJson));
assertSameValue(true, str_contains($advisorPrompt['messages'][1]['content'], 'Network switch, not Nintendo Switch'), 'advisor prompt includes user_note');

// 5. Explicit confirmation on another article
$entryId2 = 5002;
$pdo->exec("INSERT INTO `_entry`(id, date) VALUES ({$entryId2}, 1700000010)");
FreshRSS_Factory::$entryDao->entries[(string)$entryId2] = new ApiTestEntry('New Zelda Trailer', 'Nintendo announces Zelda.', 12, []);
$tagDao->insertPairAndOwnership((int)$vgTagId, (string)$entryId2);
$feedbackStore->recordDecision($entryId2, 12, 'keywords', ['Video Games'], ['Video Games' => ['zelda']], ['Video Games' => 0.95], 1700000110);

$confirmRes = ArticleTopicsApi::dispatch(
	'POST',
	'feedback',
	[],
	json_encode(['id' => (string)$entryId2, 'action' => 'confirm'], JSON_THROW_ON_ERROR),
	'alice',
	$config,
	$extDir,
	null,
	1700000250,
);
assertSameValue(200, $confirmRes['status'], 'confirm returns 200');
assertSameValue('confirmed_explicit', $confirmRes['body']['feedback']['kind'], 'confirm records confirmed_explicit');
assertSameValue(['Video Games'], $confirmRes['body']['current_topics'], 'confirm preserves topic');

// 6. Learning summary endpoint
$learningRes = ArticleTopicsApi::dispatch('GET', 'learning', [], '', 'alice', $config, $extDir);
assertSameValue(200, $learningRes['status'], 'learning returns 200');
assertSameValue(1, $learningRes['body']['counts']['reclassified'], 'learning counts reclassified');
assertSameValue(1, $learningRes['body']['counts']['confirmed_explicit'], 'learning counts confirmed_explicit');

// 7. Apply suggestions endpoint
$appliedJson = null;
$applyRes = ArticleTopicsApi::dispatch(
	'POST',
	'apply_suggestions',
	[],
	json_encode([
		'suggestions' => [[
			'action' => 'add_positive',
			'topic' => 'Hardware',
			'phrase' => 'managed switch',
			'weight' => 3,
			'description' => '',
			'reason' => 'Repeated homelab networking articles',
		]],
	], JSON_THROW_ON_ERROR),
	'alice',
	$config,
	$extDir,
	static function (string $json) use (&$appliedJson): void { $appliedJson = $json; },
);
assertSameValue(200, $applyRes['status'], 'apply_suggestions returns 200');
assertSameValue(1, $applyRes['body']['applied'], 'apply_suggestions count');
assertSameValue(true, is_string($appliedJson) && str_contains($appliedJson, 'managed switch'), 'positive keyword saved');

// Empty maps must be objects on the wire for the Android JSON decoder.
assertSameValue(true, is_object($learningRes['body']['health']['candidate_keywords']), 'candidate map is an object');
assertSameValue(true, is_object($learningRes['body']['feed_names']), 'feed map is an object');
$feedbackStore->recordDecision($entryId2, 12, 'llm', ['Video Games'], [], [], 1700000300);
$details = ArticleTopicsApi::dispatch('GET', 'article', ['id' => (string)$entryId2], '', 'alice', $config, $extDir);
assertSameValue('{}', json_encode($details['body']['decision']['matched']), 'empty matches use object encoding');
assertSameValue('{}', json_encode($details['body']['decision']['scores']), 'empty scores use object encoding');

$stale = ArticleTopicsApi::dispatch('POST', 'feedback', [], json_encode([
	'id' => (string)$entryId, 'action' => 'confirm', 'topics' => ['Video Games'],
], JSON_THROW_ON_ERROR), 'alice', $config, $extDir);
assertSameValue(409, $stale['status'], 'stale confirmation rejected');
$repeat = ArticleTopicsApi::dispatch('POST', 'feedback', [], json_encode([
	'id' => (string)$entryId, 'action' => 'confirm', 'topics' => ['Hardware'],
], JSON_THROW_ON_ERROR), 'alice', $config, $extDir);
assertSameValue('reclassified', $repeat['body']['feedback']['kind'], 'confirmation keeps correction');
assertSameValue('Network switch, not Nintendo Switch', $repeat['body']['feedback']['user_note'], 'confirmation preserves omitted note');

$disabled = array_replace($config, ['learning_capture_enabled' => false]);
$before = $feedbackStore->getFeedback($entryId2);
$noCapture = ArticleTopicsApi::dispatch('POST', 'feedback', [], json_encode([
	'id' => (string)$entryId2, 'action' => 'remove',
], JSON_THROW_ON_ERROR), 'alice', $disabled, $extDir);
assertSameValue([], $noCapture['body']['current_topics'], 'removing label is allowed with capture disabled');
assertSameValue(null, $noCapture['body']['feedback'], 'label-only response');
assertSameValue($before, $feedbackStore->getFeedback($entryId2), 'capture disabled preserves prior feedback');
$locked = fopen($extDir . '/worker.lock', 'c');
flock($locked, LOCK_EX);
try {
	$busy = ArticleTopicsApi::dispatch('POST', 'feedback', [], $reclassifyBody, 'alice', $config, $extDir);
	assertSameValue(409, $busy['status'], 'active worker prevents competing edits');
} finally {
	fclose($locked);
}
} finally {
	FreshRSS_TagDAO::$testPdo = $previousPdo;
	FreshRSS_Factory::$entryDao->entries = $previousEntries;
	unset($pdo);
	@unlink($apiDbPath);
}

echo "PASS ApiTest\n";
