<?php
declare(strict_types=1);

/**
 * Selects and formats prior user corrections that resemble the article being
 * classified. This is a pure, dependency-free retriever: it performs no I/O
 * and never calls an LLM.
 */
final class ArticleTopicsFewShotRetriever {
	private const HEADER = 'User preference examples from prior corrections (follow these boundaries when ambiguous):';
	private const EXPLICIT_KINDS = ['reclassified', 'removed', 'added'];
	private const STOPWORDS = [
		'a' => true, 'about' => true, 'after' => true, 'again' => true, 'all' => true, 'also' => true,
		'am' => true, 'an' => true, 'and' => true, 'any' => true, 'are' => true, 'as' => true,
		'at' => true, 'be' => true, 'because' => true, 'been' => true, 'before' => true, 'being' => true,
		'below' => true, 'between' => true, 'both' => true, 'but' => true, 'by' => true, 'can' => true,
		'could' => true, 'did' => true, 'do' => true, 'does' => true, 'doing' => true, 'down' => true,
		'during' => true, 'each' => true, 'few' => true, 'for' => true, 'from' => true, 'further' => true,
		'had' => true, 'has' => true, 'have' => true, 'having' => true, 'he' => true, 'her' => true,
		'here' => true, 'hers' => true, 'herself' => true, 'him' => true, 'himself' => true, 'his' => true,
		'how' => true, 'i' => true, 'if' => true, 'in' => true, 'into' => true, 'is' => true,
		'it' => true, 'its' => true, 'itself' => true, 'just' => true, 'me' => true, 'more' => true,
		'most' => true, 'my' => true, 'myself' => true, 'no' => true, 'nor' => true, 'not' => true,
		'now' => true, 'of' => true, 'off' => true, 'on' => true, 'once' => true, 'only' => true,
		'or' => true, 'other' => true, 'our' => true, 'ours' => true, 'ourselves' => true, 'out' => true,
		'over' => true, 'own' => true, 'same' => true, 'she' => true, 'should' => true, 'so' => true,
		'some' => true, 'such' => true, 'than' => true, 'that' => true, 'the' => true, 'their' => true,
		'theirs' => true, 'them' => true, 'themselves' => true, 'then' => true, 'there' => true,
		'these' => true, 'they' => true, 'this' => true, 'those' => true, 'through' => true, 'to' => true,
		'too' => true, 'under' => true, 'until' => true, 'up' => true, 'very' => true, 'was' => true,
		'we' => true, 'were' => true, 'what' => true, 'when' => true, 'where' => true, 'which' => true,
		'while' => true, 'who' => true, 'whom' => true, 'why' => true, 'will' => true, 'with' => true,
		'you' => true, 'your' => true, 'yours' => true, 'yourself' => true, 'yourselves' => true,
	];

	/**
	 * @param list<array<string,mixed>> $feedbackRows
	 * @param list<string> $candidateTopics
	 * @return list<array{feed_id:int,title:string,predicted:list<string>,actual:list<string>,kind:string,score:float}>
	 */
	public static function select(array $inputs, array $feedbackRows, array $candidateTopics = [], int $limit = 4, int $maxChars = 1200): array {
		$limit = max(0, $limit);
		if ($limit === 0 || $maxChars <= 0) { return []; }
		$rows = [];
		foreach ($feedbackRows as $row) {
			if (!is_array($row)) { continue; }
			$kind = is_string($row['kind'] ?? null) ? strtolower(trim($row['kind'])) : '';
			if (!in_array($kind, self::EXPLICIT_KINDS, true)) { continue; }
			$rows[] = $row;
		}
		if ($rows === []) { return []; }

		$queryTokens = self::documentTokens(self::queryText($inputs));
		$documents = [$queryTokens];
		foreach ($rows as $row) { $documents[] = self::documentTokens(self::feedbackText($row)); }

		$documentCount = count($documents);
		$documentFrequency = [];
		foreach ($documents as $tokenCounts) {
			foreach (array_keys($tokenCounts) as $term) { $documentFrequency[$term] = ($documentFrequency[$term] ?? 0) + 1; }
		}
		$idf = [];
		foreach ($documentFrequency as $term => $frequency) {
			$idf[$term] = log(($documentCount + 1) / ($frequency + 1)) + 1.0;
		}
		$queryVector = self::tfidfVector($queryTokens, $idf);

		$feedId = (int)($inputs['feed_id'] ?? 0);
		$candidateSet = self::topicSet($candidateTopics);
		$scored = [];
		foreach ($rows as $row) {
			$rowVector = self::tfidfVector(self::documentTokens(self::feedbackText($row)), $idf);
			$score = self::cosine($queryVector, $rowVector);
			$predicted = self::topicList($row['predicted'] ?? []);
			$actual = self::topicList($row['actual'] ?? []);
			if ($feedId > 0 && (int)($row['id_feed'] ?? $row['feed_id'] ?? 0) === $feedId) { $score += 0.30; }
			if ($candidateSet !== [] && self::overlapsTopics($candidateSet, $predicted, $actual)) { $score += 0.20; }
			if ($score < 0.10) { continue; }
			$scored[] = [
				'example' => [
					'feed_id' => (int)($row['id_feed'] ?? $row['feed_id'] ?? 0),
					'title' => self::sanitize((string)($row['title_snapshot'] ?? $row['title'] ?? '')),
					'predicted' => $predicted,
					'actual' => $actual,
					'kind' => (string)($row['kind'] ?? ''),
					'score' => $score,
				],
				'updated_at' => self::timestamp($row),
			];
		}

		usort($scored, static function (array $left, array $right): int {
			$comparison = $right['example']['score'] <=> $left['example']['score'];
			if ($comparison !== 0) { return $comparison; }
			return $right['updated_at'] <=> $left['updated_at'];
		});

		$selected = [];
		$topicCounts = [];
		$usedChars = strlen(self::HEADER);
		foreach ($scored as $candidate) {
			if (count($selected) >= $limit) { break; }
			$example = $candidate['example'];
			$primary = $example['actual'][0] ?? '';
			$primaryKey = $primary === '' ? '' : mb_strtolower($primary, 'UTF-8');
			if ($primaryKey !== '' && ($topicCounts[$primaryKey] ?? 0) >= 2) { continue; }
			$lineLength = strlen(self::formatLine($example));
			if ($usedChars + 1 + $lineLength > $maxChars) { continue; }
			$selected[] = $example;
			$usedChars += 1 + $lineLength;
			if ($primaryKey !== '') { $topicCounts[$primaryKey] = ($topicCounts[$primaryKey] ?? 0) + 1; }
		}

		return $selected;
	}

	/** @param list<array{feed_id?:int,title?:string,predicted?:list<string>,actual?:list<string>,kind?:string,score?:float}> $examples */
	public static function formatForPrompt(array $examples): string {
		if ($examples === []) { return ''; }
		$lines = [];
		foreach ($examples as $example) {
			if (!is_array($example)) { continue; }
			$lines[] = self::formatLine($example);
		}
		if ($lines === []) { return ''; }
		return self::HEADER . "\n" . implode("\n", $lines);
	}

	private static function formatLine(array $example): string {
		$title = self::sanitize((string)($example['title'] ?? ''));
		$actual = self::topicList($example['actual'] ?? []);
		$predicted = self::topicList($example['predicted'] ?? []);
		$kind = is_string($example['kind'] ?? null) ? strtolower(trim($example['kind'])) : '';
		$destination = $actual === [] ? 'none' : implode(', ', array_map([self::class, 'sanitize'], $actual));
		$predictedText = $predicted === [] ? '' : implode(', ', array_map([self::class, 'sanitize'], $predicted));
		$suffix = match ($kind) {
			'removed' => $predictedText === '' ? ' (removed)' : ' (removed ' . $predictedText . ')',
			'reclassified' => $predictedText === '' ? '' : ' (corrected from ' . $predictedText . ')',
			'added' => $predictedText === '' ? ' (added)' : ' (corrected from ' . $predictedText . ')',
			default => '',
		};
		return '- "' . $title . '" -> ' . $destination . $suffix;
	}

	private static function queryText(array $inputs): string {
		$title = is_string($inputs['title'] ?? null) ? $inputs['title'] : '';
		$body = is_string($inputs['body'] ?? null) ? mb_substr($inputs['body'], 0, 1000, 'UTF-8') : '';
		return $title . ' ' . self::tagsText($inputs['tags'] ?? []) . ' ' . $body;
	}

	private static function feedbackText(array $row): string {
		$title = (string)($row['title_snapshot'] ?? $row['title'] ?? '');
		$tags = $row['tags'] ?? null;
		if (!is_string($tags) && !is_array($tags)) { $tags = $row['tags_snapshot'] ?? []; }
		elseif ($tags === [] || $tags === '') { $tags = $row['tags_snapshot'] ?? $tags; }
		$excerpt = (string)($row['excerpt_snapshot'] ?? '');
		return $title . ' ' . self::tagsText($tags) . ' ' . $excerpt;
	}

	private static function tagsText(mixed $tags): string {
		if (is_string($tags)) {
			$trimmed = trim($tags);
			$decoded = $trimmed !== '' && $trimmed[0] === '[' ? json_decode($trimmed, true) : null;
			if (is_array($decoded)) { $tags = $decoded; }
			else { return $tags; }
		}
		if (!is_array($tags)) { return ''; }
		$values = [];
		foreach ($tags as $tag) {
			if (is_string($tag) || is_int($tag) || is_float($tag)) {
				$value = trim((string)$tag);
				if ($value !== '') { $values[] = $value; }
			}
		}
		return implode(' ', $values);
	}

	/** @return array<string,int> */
	private static function documentTokens(string $text): array {
		$text = mb_strtolower($text, 'UTF-8');
		$parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($parts)) { return []; }
		$tokens = [];
		foreach ($parts as $part) {
			if (mb_strlen($part, 'UTF-8') < 2 || isset(self::STOPWORDS[$part])) { continue; }
			$tokens[$part] = ($tokens[$part] ?? 0) + 1;
		}
		return $tokens;
	}

	/** @param array<string,int> $tokens @param array<string,float> $idf @return array<string,float> */
	private static function tfidfVector(array $tokens, array $idf): array {
		$vector = [];
		foreach ($tokens as $term => $count) {
			$vector[$term] = (1.0 + log((float)$count)) * ($idf[$term] ?? 1.0);
		}
		return $vector;
	}

	/** @param array<string,float> $left @param array<string,float> $right */
	private static function cosine(array $left, array $right): float {
		if ($left === [] || $right === []) { return 0.0; }
		$dot = 0.0;
		foreach ($left as $term => $value) {
			if (isset($right[$term])) { $dot += $value * $right[$term]; }
		}
		if ($dot <= 0.0) { return 0.0; }
		$leftNorm = sqrt(array_sum(array_map(static fn(float $value): float => $value * $value, $left)));
		$rightNorm = sqrt(array_sum(array_map(static fn(float $value): float => $value * $value, $right)));
		return $leftNorm > 0.0 && $rightNorm > 0.0 ? $dot / ($leftNorm * $rightNorm) : 0.0;
	}

	/** @param list<string>|array<string,mixed> $topics @return array<string,true> */
	private static function topicSet(array $topics): array {
		$values = array_is_list($topics) ? $topics : array_keys($topics);
		$set = [];
		foreach ($values as $topic) {
			if (!is_string($topic)) { continue; }
			$topic = mb_strtolower(trim($topic), 'UTF-8');
			if ($topic !== '') { $set[$topic] = true; }
		}
		return $set;
	}

	/** @param array<string,true> $candidateSet @param list<string> $predicted @param list<string> $actual */
	private static function overlapsTopics(array $candidateSet, array $predicted, array $actual): bool {
		foreach (array_merge($predicted, $actual) as $topic) {
			if (isset($candidateSet[mb_strtolower($topic, 'UTF-8')])) { return true; }
		}
		return false;
	}

	/** @return list<string> */
	private static function topicList(mixed $value): array {
		if (is_string($value)) {
			$value = trim($value);
			if ($value !== '' && $value[0] === '[') {
				$decoded = json_decode($value, true);
				if (is_array($decoded)) { $value = $decoded; }
				else { return [$value]; }
			} else {
				return $value === '' ? [] : [$value];
			}
		}
		if (!is_array($value)) { return []; }
		$topics = [];
		foreach ($value as $topic) {
			if (!is_string($topic)) { continue; }
			$topic = trim($topic);
			if ($topic !== '') { $topics[] = $topic; }
		}
		return array_values(array_unique($topics));
	}

	private static function timestamp(array $row): int {
		$value = $row['updated_at'] ?? $row['created_at'] ?? 0;
		if (is_int($value) || is_float($value)) { return (int)$value; }
		if (is_string($value)) {
			if (is_numeric($value)) { return (int)$value; }
			$parsed = strtotime($value);
			return $parsed === false ? 0 : $parsed;
		}
		return 0;
	}

	private static function sanitize(string $value): string {
		$value = preg_replace('/[\x00-\x1F\x7F\x{2028}\x{2029}]+/u', ' ', $value) ?? '';
		$value = str_replace(['<', '>'], '', $value);
		$value = preg_replace('/\s+/u', ' ', $value) ?? '';
		return trim($value);
	}
}
