<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

(static function (): void {
	$taxonomy = [
		['name' => 'Artificial Intelligence', 'enabled' => true, 'description' => 'AI', 'positive_keywords' => ['claude' => 2, 'ai' => 1], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
		['name' => 'Software Development', 'enabled' => true, 'description' => 'Code', 'positive_keywords' => ['code' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
		['name' => 'Video Games', 'enabled' => true, 'description' => 'Games', 'positive_keywords' => ['zelda' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
	];

	// Noisy keyword detection: hits >= 3 and precision below 0.65.
	$noisyDecisions = [
		['id_entry' => 1, 'id_feed' => 1, 'predicted' => ['Artificial Intelligence'], 'matched' => ['Artificial Intelligence' => ['claude', 'ai'], 'Software Development' => ['code']]],
		['id_entry' => 2, 'id_feed' => 1, 'predicted' => ['Artificial Intelligence'], 'matched' => ['Artificial Intelligence' => ['claude'], 'Software Development' => ['code']]],
		['id_entry' => 3, 'id_feed' => 1, 'predicted' => ['Artificial Intelligence'], 'matched' => ['Artificial Intelligence' => ['claude', 'ai'], 'Software Development' => ['code']]],
		['id_entry' => 4, 'id_feed' => 1, 'predicted' => ['Artificial Intelligence'], 'matched' => ['Artificial Intelligence' => ['claude']]],
	];
	$noisyFeedback = [
		['id_entry' => 1, 'kind' => 'reclassified', 'predicted' => ['Artificial Intelligence'], 'actual' => ['Video Games'], 'updated_at' => 1],
		['id_entry' => 2, 'kind' => 'reclassified', 'predicted' => ['Artificial Intelligence'], 'actual' => ['Software Development'], 'updated_at' => 2],
		['id_entry' => 3, 'kind' => 'reclassified', 'predicted' => ['Artificial Intelligence'], 'actual' => ['Video Games'], 'updated_at' => 3],
		['id_entry' => 4, 'kind' => 'reclassified', 'predicted' => ['Artificial Intelligence'], 'actual' => ['Artificial Intelligence'], 'updated_at' => 4],
	];
	$noisy = ArticleTopicsAdvisor::ruleHealth($noisyDecisions, $noisyFeedback, $taxonomy)['noisy_keywords'];
	assertSameValue(2, count($noisy), 'only low-precision phrases with at least three hits are reported');
	assertSameValue('claude', $noisy[0]['phrase'], 'the lowest precision phrase sorts first');
	assertSameValue(4, $noisy[0]['hits'], 'hit counts aggregate across decisions');
	assertSameValue(3, $noisy[0]['overridden'], 'overrides count corrections where the topic was not accepted');
	assertSameValue(0.25, round($noisy[0]['precision'], 3), 'precision excludes overridden hits');
	assertSameValue(2.0, $noisy[0]['current_weight'], 'current weight comes from the matched taxonomy topic');
	assertSameValue('code', $noisy[1]['phrase'], 'the second noisy phrase follows precision order');
	assertSameValue(0.333, round($noisy[1]['precision'], 3), 'precision is rounded only in the assertion');

	// Feed priors: >= 10 decisions, >= 85% share, and focused at >= 20 / 95%.
	$priorDecisions = [];
	$priorFeedback = [];
	for ($index = 0; $index < 19; $index++) {
		$priorDecisions[] = ['entry_id' => 100 + $index, 'id_feed' => 7, 'predicted' => ['Video Games'], 'matched' => []];
	}
	$priorDecisions[] = ['entry_id' => 119, 'id_feed' => 7, 'predicted' => ['Finance'], 'matched' => []];
	$priorFeedback[] = ['entry_id' => 119, 'kind' => 'reclassified', 'id_feed' => 7, 'predicted' => ['Finance'], 'actual' => ['Video Games'], 'updated_at' => 119];
	for ($index = 0; $index < 9; $index++) {
		$priorDecisions[] = ['entry_id' => 200 + $index, 'id_feed' => 8, 'predicted' => ['Video Games'], 'matched' => []];
	}
	$priorDecisions[] = ['entry_id' => 209, 'id_feed' => 8, 'predicted' => ['Finance'], 'matched' => []];
	for ($index = 0; $index < 8; $index++) {
		$priorDecisions[] = ['entry_id' => 300 + $index, 'id_feed' => 9, 'predicted' => ['Video Games'], 'matched' => []];
	}
	$priorDecisions[] = ['entry_id' => 308, 'id_feed' => 9, 'predicted' => ['Finance'], 'matched' => []];
	$priorDecisions[] = ['entry_id' => 309, 'id_feed' => 9, 'predicted' => ['Business'], 'matched' => []];
	$priors = ArticleTopicsAdvisor::ruleHealth($priorDecisions, $priorFeedback, $taxonomy)['feed_priors'];
	assertSameValue(2, count($priors), 'feeds below the 85% share are not reported');
	assertSameValue(7, $priors[0]['feed_id'], 'the strongest feed prior sorts first');
	assertSameValue(20, $priors[0]['total'], 'feedback actual topics override predicted topics');
	assertSameValue(20, $priors[0]['count'], 'a focused feed aggregates every accepted article');
	assertSameValue(1.0, $priors[0]['share'], 'the focused feed has a perfect share');
	assertSameValue(true, $priors[0]['focused'], '20 decisions at 95%+ are focused');
	assertSameValue(8, $priors[1]['feed_id'], 'the 90% feed is reported next');
	assertSameValue(10, $priors[1]['total'], 'feed prior totals count one primary topic per decision');
	assertSameValue(0.9, round($priors[1]['share'], 3), 'the second feed is below the focused threshold');
	assertSameValue(false, $priors[1]['focused'], '10 decisions are never marked focused');

	// Candidate keyword extraction uses explicit positives, title bigrams, and tags.
	$candidateTaxonomy = [
		['name' => 'Artificial Intelligence', 'enabled' => true, 'description' => 'AI', 'positive_keywords' => ['ai' => 2, 'claude' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
		['name' => 'Video Games', 'enabled' => true, 'description' => 'Games', 'positive_keywords' => ['zelda' => 3], 'negative_keywords' => [], 'threshold' => 2, 'exclusions' => []],
	];
	$candidateFeedback = [
		['kind' => 'reclassified', 'title_snapshot' => 'Claude Code CLI guide', 'excerpt_snapshot' => 'Claude Code builds CLI apps', 'tags' => ['Anthropic', 'Claude'], 'predicted' => ['Technology'], 'actual' => ['Artificial Intelligence']],
		['kind' => 'added', 'title_snapshot' => 'Claude Code review', 'excerpt_snapshot' => 'Claude Code is great', 'tags' => ['Anthropic'], 'predicted' => ['Artificial Intelligence'], 'actual' => ['Artificial Intelligence']],
		['kind' => 'reclassified', 'title_snapshot' => 'Zelda review', 'excerpt_snapshot' => 'Nintendo game', 'tags' => ['gaming'], 'predicted' => ['Technology'], 'actual' => ['Video Games']],
		['kind' => 'reclassified', 'title_snapshot' => 'Zelda review', 'excerpt_snapshot' => 'Nintendo game', 'tags' => ['gaming'], 'predicted' => ['Technology'], 'actual' => ['Video Games']],
	];
	$candidates = ArticleTopicsAdvisor::ruleHealth([], $candidateFeedback, $candidateTaxonomy)['candidate_keywords'];
	$aiCandidates = $candidates['Artificial Intelligence'] ?? [];
	$aiPhrases = array_column($aiCandidates, 'phrase');
	assertSameValue(true, count($aiCandidates) >= 3, 'the AI topic receives candidate phrases');
	assertSameValue(true, in_array('claude code', $aiPhrases, true), 'title bigrams become candidates');
	assertSameValue(true, in_array('anthropic', $aiPhrases, true), 'RSS tags become candidates');
	assertSameValue(false, in_array('claude', $aiPhrases, true), 'existing positive keywords are excluded');
	assertSameValue(false, in_array('zelda', $aiPhrases, true), 'other topics do not leak candidates');
	assertSameValue(true, count($aiCandidates) <= 5, 'candidate lists are capped at five');
	foreach ($aiCandidates as $candidate) {
		assertSameValue(true, $candidate['count'] >= 2, 'candidates need at least two positive examples');
		assertSameValue(true, $candidate['score'] > 0, 'candidates need a positive log-odds score');
	}

	// The advisor prompt keeps only the last N corrections and sends enabled topics.
	$promptRows = [
		['kind' => 'reclassified', 'entry_id' => 1, 'id_feed' => 1, 'title_snapshot' => 'Correction One', 'tags' => [], 'excerpt_snapshot' => '', 'predicted' => ['AI'], 'actual' => ['Finance'], 'updated_at' => 1],
		['kind' => 'reclassified', 'entry_id' => 2, 'id_feed' => 1, 'title_snapshot' => 'Correction Two', 'tags' => [], 'excerpt_snapshot' => '', 'predicted' => ['AI'], 'actual' => ['Finance'], 'updated_at' => 2],
		['kind' => 'reclassified', 'entry_id' => 3, 'id_feed' => 1, 'title_snapshot' => 'Correction Three', 'tags' => [], 'excerpt_snapshot' => '', 'predicted' => ['AI'], 'actual' => ['Finance'], 'updated_at' => 3],
	];
	$prompt = ArticleTopicsAdvisor::buildLlmPrompt($promptRows, $candidateTaxonomy, 2);
	assertSameValue(['system', 'user'], array_column($prompt['messages'], 'role'), 'the advisor prompt has system and user messages');
	$user = (string)$prompt['messages'][1]['content'];
	assertSameValue(true, str_contains($user, 'Correction Two'), 'the last corrections are included');
	assertSameValue(true, str_contains($user, 'Correction Three'), 'the final correction is included');
	assertSameValue(false, str_contains($user, 'Correction One'), 'older corrections are trimmed');
	assertSameValue(true, str_contains($user, 'Artificial Intelligence'), 'enabled topic names are included');
	assertSameValue('json_schema', $prompt['response_format']['type'], 'the advisor requests structured JSON output');

	// Parsing tolerates fenced JSON and drops out-of-bounds suggestions.
	$content = "```json\n" . json_encode(['suggestions' => [
		['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'claude code', 'weight' => 4, 'description' => '', 'reason' => 'recurring'],
		['action' => 'add_negative', 'topic' => 'Artificial Intelligence', 'phrase' => 'sponsor', 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'update_description', 'topic' => 'Artificial Intelligence', 'phrase' => '', 'weight' => 1, 'description' => 'AI and machine learning.', 'reason' => 'clarify'],
		['action' => 'add_positive', 'topic' => 'Missing Topic', 'phrase' => 'x', 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'obliterate', 'topic' => 'Artificial Intelligence', 'phrase' => 'x', 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'x', 'weight' => 99, 'description' => '', 'reason' => ''],
		['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => str_repeat('a', 201), 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'update_description', 'topic' => 'Artificial Intelligence', 'phrase' => '', 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'long reason', 'weight' => 1, 'description' => '', 'reason' => str_repeat('r', 301)],
		['action' => 'demote_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'ai', 'weight' => 1, 'description' => '', 'reason' => ''],
		['action' => 'remove_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'legacy', 'weight' => 1, 'description' => '', 'reason' => ''],
	]]) . "\n```";
	$parsed = ArticleTopicsAdvisor::parseLlmSuggestions($content, $candidateTaxonomy);
	assertSameValue(['add_positive', 'add_negative', 'update_description', 'demote_positive', 'remove_positive'], array_column($parsed, 'action'), 'unknown actions, topics, and out-of-bounds fields are dropped');
	assertSameValue('Artificial Intelligence', $parsed[0]['topic'], 'topic names are canonicalized');
	assertSameValue(4, $parsed[0]['weight'], 'valid weights survive parsing');
	assertThrows(static fn() => ArticleTopicsAdvisor::parseLlmSuggestions('not JSON at all', $candidateTaxonomy), InvalidArgumentException::class, 'malformed advisor JSON must fail');
	$many = [];
	for ($index = 0; $index < 25; $index++) {
		$many[] = ['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'phrase ' . $index, 'weight' => 1, 'description' => '', 'reason' => ''];
	}
	assertSameValue(20, count(ArticleTopicsAdvisor::parseLlmSuggestions(json_encode(['suggestions' => $many]), $candidateTaxonomy)), 'suggestion lists are capped at twenty');

	// Applying approved suggestions returns a validated taxonomy without mutating the input.
	$applyTaxonomy = ArticleTopicsStore::validateTaxonomy(json_encode([
		['name' => 'Artificial Intelligence', 'enabled' => true, 'description' => 'Old AI description', 'positive_keywords' => ['claude' => 2, 'ai' => 1, 'legacy' => 5], 'negative_keywords' => ['apple orchard'], 'threshold' => 2],
		['name' => 'Video Games', 'enabled' => true, 'description' => 'Games', 'positive_keywords' => ['zelda' => 5], 'negative_keywords' => [], 'threshold' => 2],
	], JSON_THROW_ON_ERROR));
	$updated = ArticleTopicsAdvisor::applySuggestions($applyTaxonomy, [
		['action' => 'add_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'claude code', 'weight' => 4],
		['action' => 'add_negative', 'topic' => 'Artificial Intelligence', 'phrase' => 'sponsor post'],
		['action' => 'demote_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'claude'],
		['action' => 'demote_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'ai'],
		['action' => 'remove_positive', 'topic' => 'Artificial Intelligence', 'phrase' => 'legacy'],
		['action' => 'update_description', 'topic' => 'Artificial Intelligence', 'phrase' => '', 'description' => 'Machine learning and generative AI.'],
	]);
	$ai = null;
	foreach ($updated as $topic) {
		if ($topic['name'] === 'Artificial Intelligence') { $ai = $topic; break; }
	}
	if ($ai === null) { throw new RuntimeException('applied taxonomy is missing the AI topic'); }
	assertSameValue(4, $ai['positive_keywords']['claude code'], 'add_positive inserts a weighted phrase');
	assertSameValue(1, $ai['positive_keywords']['claude'], 'demote_positive lowers a weight by one');
	assertSameValue(false, array_key_exists('ai', $ai['positive_keywords']), 'demoting a weight of one removes the phrase');
	assertSameValue(false, array_key_exists('legacy', $ai['positive_keywords']), 'remove_positive deletes a phrase');
	assertSameValue(true, in_array('sponsor post', $ai['negative_keywords'], true), 'add_negative appends a negative phrase');
	assertSameValue('Machine learning and generative AI.', $ai['description'], 'update_description rewrites the description');
	assertSameValue(2, $applyTaxonomy[0]['positive_keywords']['claude'], 'the input taxonomy is not mutated');
	assertSameValue($updated, ArticleTopicsStore::validateTaxonomy(json_encode($updated, JSON_THROW_ON_ERROR)), 'the applied taxonomy is valid for the store');

	$unchanged = ArticleTopicsAdvisor::applySuggestions($applyTaxonomy, [['action' => 'add_positive', 'topic' => 'Missing Topic', 'phrase' => 'x', 'weight' => 2]]);
	assertSameValue($applyTaxonomy, $unchanged, 'suggestions for unknown topics are ignored');
	assertThrows(static fn() => ArticleTopicsAdvisor::applySuggestions($applyTaxonomy, [[
		'action' => 'update_description', 'topic' => 'Artificial Intelligence', 'description' => str_repeat('d', 1001),
	]]), InvalidArgumentException::class, 'the resulting taxonomy still goes through store validation');
})();
