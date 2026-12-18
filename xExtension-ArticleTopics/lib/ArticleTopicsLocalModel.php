<?php
declare(strict_types=1);

/** On-device Complement Naive Bayes classifier trained from local user feedback. */
final class ArticleTopicsLocalModel {
	public const MODEL_FILENAME = 'learned-model.json';
	public const SCHEMA = 1;

	private const BODY_CHAR_LIMIT = 1500;
	private const TITLE_FEATURE_CAP = 3;
	private const TITLE_BIGRAM_LIMIT = 30;
	private const TOP_WEIGHTS_PER_TOPIC = 800;
	private const REJECTION_PENALTY = 2.0;
	private const STOPWORDS = [
		'the' => true, 'and' => true, 'for' => true, 'with' => true, 'that' => true, 'this' => true,
		'from' => true, 'are' => true, 'was' => true, 'were' => true, 'have' => true, 'has' => true,
		'not' => true, 'but' => true, 'you' => true, 'your' => true, 'all' => true, 'can' => true,
		'had' => true, 'her' => true, 'one' => true, 'our' => true, 'out' => true, 'day' => true,
		'get' => true, 'into' => true, 'its' => true, 'may' => true, 'new' => true, 'now' => true,
		'old' => true, 'see' => true, 'two' => true, 'way' => true, 'who' => true, 'did' => true,
		'how' => true, 'man' => true, 'any' => true, 'been' => true, 'call' => true, 'come' => true,
		'could' => true, 'each' => true, 'find' => true, 'first' => true, 'long' => true, 'look' => true,
		'made' => true, 'make' => true, 'more' => true, 'most' => true, 'much' => true, 'must' => true,
		'only' => true, 'over' => true, 'said' => true, 'same' => true, 'some' => true, 'such' => true,
		'take' => true, 'than' => true, 'them' => true, 'then' => true, 'there' => true, 'these' => true,
		'they' => true, 'time' => true, 'very' => true, 'what' => true, 'when' => true, 'which' => true,
		'will' => true, 'would' => true, 'about' => true, 'after' => true, 'also' => true, 'back' => true,
		'because' => true, 'being' => true, 'between' => true, 'both' => true, 'down' => true, 'even' => true,
		'good' => true, 'great' => true, 'here' => true, 'just' => true, 'know' => true, 'like' => true,
		'many' => true, 'other' => true, 'people' => true, 'really' => true, 'right' => true, 'should' => true,
		'since' => true, 'still' => true, 'their' => true, 'think' => true, 'through' => true, 'under' => true,
		'well' => true, 'where' => true, 'while' => true, 'work' => true, 'year' => true, 'years' => true,
	];

	/**
	 * Convert a worker-facing article input into namespaced weighted features.
	 *
	 * @param array{title?:mixed,body?:mixed,tags?:mixed,feed_id?:mixed} $inputs
	 * @return array<string,float>
	 */
	public static function tokenize(array $inputs): array {
		$titleWords = self::words(self::text($inputs['title'] ?? ''));
		$features = [];
		$titleCounts = [];
		foreach ($titleWords as $word) { $titleCounts[$word] = ($titleCounts[$word] ?? 0) + 1; }
		foreach ($titleCounts as $word => $count) {
			$features['t:' . $word] = 2.0 * min(self::TITLE_FEATURE_CAP, $count);
		}
		$bigrams = 0;
		$titleTotal = count($titleWords);
		for ($i = 0; $i + 1 < $titleTotal && $bigrams < self::TITLE_BIGRAM_LIMIT; $i++) {
			$key = 'tb:' . $titleWords[$i] . '_' . $titleWords[$i + 1];
			$features[$key] = ($features[$key] ?? 0.0) + 2.0;
			$bigrams++;
		}
		$body = mb_substr(self::text($inputs['body'] ?? ''), 0, self::BODY_CHAR_LIMIT, 'UTF-8');
		$bodyCounts = [];
		foreach (self::words($body) as $word) { $bodyCounts[$word] = ($bodyCounts[$word] ?? 0) + 1; }
		foreach ($bodyCounts as $word => $count) {
			$features['b:' . $word] = 1.0 + log((float)$count);
		}
		$tags = is_array($inputs['tags'] ?? null) ? $inputs['tags'] : [];
		foreach ($tags as $tag) {
			if (!is_string($tag)) { continue; }
			$normalized = self::normalizeTag($tag);
			if ($normalized !== '') { $features['tag:' . $normalized] = ($features['tag:' . $normalized] ?? 0.0) + 2.0; }
		}
		$feedId = is_numeric($inputs['feed_id'] ?? null) ? (int)$inputs['feed_id'] : 0;
		if ($feedId > 0) { $features['feed:' . $feedId] = 1.5; }
		return $features;
	}

	/**
	 * Train a Complement Naive Bayes model from explicit and implicit feedback rows.
	 *
	 * @return array{schema:int,trained_at:int,total_weight:float,topic_weights:array<string,float>,vocab_size:int,ready_topics:list<string>,ready:bool,default_weight:array<string,float>,weights:array<string,array<string,float>>}
	 */
	public static function train(array $feedbackRows, array $enabledTopicNames, int $maxVocab = 4000, float $alpha = 1.0): array {
		$enabled = [];
		foreach ($enabledTopicNames as $name) {
			if (is_string($name) && trim($name) !== '') { $enabled[trim($name)] = true; }
		}
		$topicNames = array_keys($enabled);
		$maxVocab = max(1, min(20000, $maxVocab));
		$alpha = is_finite($alpha) && $alpha > 0.0 ? $alpha : 1.0;
		$topicWeights = array_fill_keys($topicNames, 0.0);
		$docs = [];
		$documentFrequency = [];
		$explicitFeatures = [];
		foreach ($feedbackRows as $row) {
			if (!is_array($row)) { continue; }
			$kind = is_string($row['kind'] ?? null) ? $row['kind'] : '';
			$actual = self::enabledNames($row['actual'] ?? [], $enabled);
			$predicted = self::enabledNames($row['predicted'] ?? [], $enabled);
			$rejected = in_array($kind, ['reclassified', 'removed'], true) ? array_values(array_diff($predicted, $actual)) : [];
			if ($actual === [] && $rejected === []) { continue; }
			$features = self::tokenize(self::rowInputs($row));
			if ($features === []) { continue; }
			$weight = self::rowWeight($row);
			$explicit = in_array($kind, ['reclassified', 'added', 'removed', 'confirmed_explicit'], true);
			foreach ($actual as $name) { $topicWeights[$name] += $weight; }
			foreach (array_keys($features) as $feature) {
				$documentFrequency[$feature] = ($documentFrequency[$feature] ?? 0) + 1;
				if ($explicit) { $explicitFeatures[$feature] = true; }
			}
			$docs[] = ['features' => $features, 'actual' => $actual, 'rejected' => $rejected, 'weight' => $weight];
		}
		$vocabulary = [];
		if ($documentFrequency !== []) {
			$candidates = array_keys($documentFrequency);
			usort($candidates, static function (string $a, string $b) use ($documentFrequency, $explicitFeatures): int {
				$preferredA = isset($explicitFeatures[$a]) || ($documentFrequency[$a] ?? 0) >= 2 ? 1 : 0;
				$preferredB = isset($explicitFeatures[$b]) || ($documentFrequency[$b] ?? 0) >= 2 ? 1 : 0;
				if ($preferredA !== $preferredB) { return $preferredB <=> $preferredA; }
				$byFrequency = ($documentFrequency[$b] ?? 0) <=> ($documentFrequency[$a] ?? 0);
				return $byFrequency !== 0 ? $byFrequency : strcmp($a, $b);
			});
			$vocabulary = array_slice($candidates, 0, $maxVocab);
		}
		$inVocabulary = array_fill_keys($vocabulary, true);
		// Complement counts: every document not assigned to a topic, plus extra
		// weight for articles the user explicitly rejected from that topic.
		$complement = array_fill_keys($topicNames, []);
		foreach ($docs as $doc) {
			foreach ($topicNames as $name) {
				if (in_array($name, $doc['actual'], true)) { continue; }
				$penalty = in_array($name, $doc['rejected'], true) ? 1.0 + self::REJECTION_PENALTY : 1.0;
				$factor = $doc['weight'] * $penalty;
				foreach ($doc['features'] as $feature => $value) {
					if (isset($inVocabulary[$feature])) {
						$complement[$name][$feature] = ($complement[$name][$feature] ?? 0.0) + $factor * $value;
					}
				}
			}
		}
		$defaults = [];
		$weights = [];
		$vocabSize = count($vocabulary);
		foreach ($topicNames as $name) {
			$defaults[$name] = 0.0;
			$weights[$name] = [];
			if ($vocabSize === 0) { continue; }
			$complementTotal = array_sum($complement[$name]);
			$denominator = $complementTotal + $alpha * $vocabSize;
			$omega = [];
			$sumAbs = 0.0;
			foreach ($vocabulary as $feature) {
				$theta = (($complement[$name][$feature] ?? 0.0) + $alpha) / $denominator;
				$value = -log($theta);
				$omega[$feature] = $value;
				$sumAbs += abs($value);
			}
			if ($sumAbs <= 0.0) { $sumAbs = 1.0; }
			$normalized = [];
			$baseline = INF;
			foreach ($vocabulary as $feature) {
				$value = $omega[$feature] / $sumAbs;
				$normalized[$feature] = $value;
				if ($value < $baseline) { $baseline = $value; }
			}
			if (!is_finite($baseline)) { $baseline = 0.0; }
			$defaults[$name] = $baseline;
			$above = [];
			foreach ($normalized as $feature => $value) {
				if ($value > $baseline) { $above[$feature] = $value; }
			}
			uasort($above, static fn(float $a, float $b): int => $b <=> $a);
			if (count($above) > self::TOP_WEIGHTS_PER_TOPIC) {
				$above = array_slice($above, 0, self::TOP_WEIGHTS_PER_TOPIC, true);
			}
			$weights[$name] = $above;
		}
		$readyTopics = [];
		foreach ($topicNames as $name) {
			if ($topicWeights[$name] >= 5.0) { $readyTopics[] = $name; }
		}
		$totalWeight = array_sum($topicWeights);
		return [
			'schema' => self::SCHEMA,
			'trained_at' => time(),
			'total_weight' => (float)$totalWeight,
			'topic_weights' => array_map(static fn(float $weight): float => (float)$weight, $topicWeights),
			'vocab_size' => $vocabSize,
			'ready_topics' => $readyTopics,
			'ready' => $totalWeight >= 30.0 && count($readyTopics) >= 2,
			'default_weight' => $defaults,
			'weights' => $weights,
		];
	}

	/**
	 * Resolve one article locally, only when the model is confident enough.
	 *
	 * @return array{resolved:bool,topic:?string,confidence:float,margin:float,scores:array<string,float>}
	 */
	public static function predict(array $model, array $inputs, array $enabledTopicNames, float $minConfidence = 0.72, float $minMargin = 0.25, float $temperature = 0.05): array {
		$unresolved = ['resolved' => false, 'topic' => null, 'confidence' => 0.0, 'margin' => 0.0, 'scores' => []];
		if (!($model['ready'] ?? false)) { return $unresolved; }
		$readyTopics = is_array($model['ready_topics'] ?? null) ? $model['ready_topics'] : [];
		$weights = is_array($model['weights'] ?? null) ? $model['weights'] : [];
		$defaults = is_array($model['default_weight'] ?? null) ? $model['default_weight'] : [];
		$topics = [];
		foreach ($enabledTopicNames as $name) {
			if (!is_string($name)) { continue; }
			$name = trim($name);
			if ($name === '' || isset($topics[$name])) { continue; }
			if (!in_array($name, $readyTopics, true) || !isset($weights[$name]) || !is_array($weights[$name])) { continue; }
			$topics[$name] = true;
		}
		if (count($topics) < 2) { return $unresolved; }
		$features = self::tokenize($inputs);
		if ($features === []) { return $unresolved; }
		// Only features the model has actually seen contribute; unseen values are
		// handled by each topic's default baseline.
		$vocabulary = [];
		foreach (array_keys($topics) as $name) {
			foreach (array_keys($weights[$name]) as $feature) { $vocabulary[$feature] = true; }
		}
		$matched = [];
		foreach ($features as $feature => $value) {
			if (isset($vocabulary[$feature])) { $matched[$feature] = $value; }
		}
		if ($matched === []) { return $unresolved; }
		$scores = [];
		foreach (array_keys($topics) as $name) {
			$default = (float)($defaults[$name] ?? 0.0);
			$score = 0.0;
			foreach ($matched as $feature => $value) {
				$score += $value * (float)($weights[$name][$feature] ?? $default);
			}
			$scores[$name] = $score;
		}
		$temperature = is_finite($temperature) && $temperature > 0.0 ? $temperature : 0.05;
		$maximum = max($scores);
		$exponentials = [];
		$total = 0.0;
		foreach ($scores as $name => $score) {
			$value = exp(($score - $maximum) / $temperature);
			$exponentials[$name] = $value;
			$total += $value;
		}
		if (!is_finite($total) || $total <= 0.0) { return $unresolved; }
		$probabilities = [];
		foreach ($exponentials as $name => $value) { $probabilities[$name] = $value / $total; }
		arsort($probabilities, SORT_NUMERIC);
		$ranked = array_keys($probabilities);
		$top = (string)$ranked[0];
		$confidence = (float)$probabilities[$top];
		$margin = $confidence - (float)($probabilities[$ranked[1]] ?? 0.0);
		$resolved = $confidence >= $minConfidence && $margin >= $minMargin;
		return [
			'resolved' => $resolved,
			'topic' => $resolved ? $top : null,
			'confidence' => $confidence,
			'margin' => $margin,
			'scores' => $probabilities,
		];
	}

	/**
	 * Leave-one-out evaluation over the most recent explicit positive feedback.
	 *
	 * @return array{evaluated:int,resolved:int,correct:int,coverage:float,accuracy:float}
	 */
	public static function evaluateHoldout(array $feedbackRows, array $enabledTopicNames, float $minConfidence = 0.72, float $minMargin = 0.25): array {
		$result = ['evaluated' => 0, 'resolved' => 0, 'correct' => 0, 'coverage' => 0.0, 'accuracy' => 0.0];
		$enabled = [];
		foreach ($enabledTopicNames as $name) {
			if (is_string($name) && trim($name) !== '') { $enabled[trim($name)] = true; }
		}
		$explicit = [];
		$hasUpdatedAt = false;
		foreach ($feedbackRows as $key => $row) {
			if (!is_array($row)) { continue; }
			$kind = is_string($row['kind'] ?? null) ? $row['kind'] : '';
			if ($kind !== 'reclassified' && $kind !== 'added') { continue; }
			if (self::enabledNames($row['actual'] ?? [], $enabled) === []) { continue; }
			$updatedAt = is_numeric($row['updated_at'] ?? null) ? (int)$row['updated_at'] : 0;
			if ($updatedAt > 0) { $hasUpdatedAt = true; }
			$explicit[] = ['key' => $key, 'updated_at' => $updatedAt];
		}
		if ($explicit === []) { return $result; }
		if ($hasUpdatedAt) {
			usort($explicit, static fn(array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);
		}
		if (count($explicit) > 100) { $explicit = array_slice($explicit, 0, 100); }
		foreach ($explicit as $entry) {
			$key = $entry['key'];
			$trainingRows = $feedbackRows;
			unset($trainingRows[$key]);
			$model = self::train(array_values($trainingRows), $enabledTopicNames);
			$prediction = self::predict($model, self::rowInputs($feedbackRows[$key]), $enabledTopicNames, $minConfidence, $minMargin);
			$result['evaluated']++;
			if (!$prediction['resolved']) { continue; }
			$result['resolved']++;
			$actual = self::enabledNames($feedbackRows[$key]['actual'] ?? [], $enabled);
			if (in_array($prediction['topic'], $actual, true)) { $result['correct']++; }
		}
		$result['coverage'] = $result['resolved'] / $result['evaluated'];
		$result['accuracy'] = $result['resolved'] > 0 ? $result['correct'] / $result['resolved'] : 0.0;
		return $result;
	}

	public static function save(string $dir, array $model): void {
		if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new RuntimeException('Cannot create the ArticleTopics local model directory.');
		}
		$path = $dir . '/' . self::MODEL_FILENAME;
		$tmp = $path . '.tmp';
		$json = json_encode($model, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$handle = fopen($tmp, 'c');
		if ($handle === false) { throw new RuntimeException('Could not persist the ArticleTopics local model.'); }
		try {
			if (!flock($handle, LOCK_EX) || !ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
				throw new RuntimeException('Could not persist the ArticleTopics local model.');
			}
			if (function_exists('fsync')) { fsync($handle); }
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
		if (!rename($tmp, $path)) { throw new RuntimeException('Could not persist the ArticleTopics local model.'); }
	}

	public static function load(string $dir): ?array {
		$path = $dir . '/' . self::MODEL_FILENAME;
		if (!is_file($path) || filesize($path) > 8388608) { return null; }
		$raw = file_get_contents($path);
		if ($raw === false || trim($raw) === '') { return null; }
		try {
			$model = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}
		if (!is_array($model) || (int)($model['schema'] ?? 0) !== self::SCHEMA
			|| !is_array($model['topic_weights'] ?? null) || !is_array($model['weights'] ?? null)
			|| !is_array($model['default_weight'] ?? null) || !is_array($model['ready_topics'] ?? null)) {
			return null;
		}
		return $model;
	}

	public static function delete(string $dir): void {
		$path = $dir . '/' . self::MODEL_FILENAME;
		if (is_file($path) && !unlink($path)) { throw new RuntimeException('Could not delete the ArticleTopics local model.'); }
	}

	/** @return list<string> */
	private static function words(string $text): array {
		$text = preg_replace('~https?://\S+~iu', ' ', $text) ?? $text;
		$text = mb_strtolower($text, 'UTF-8');
		$parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($parts)) { return []; }
		$words = [];
		foreach ($parts as $word) {
			if (mb_strlen($word, 'UTF-8') < 2 || isset(self::STOPWORDS[$word])) { continue; }
			$words[] = $word;
		}
		return $words;
	}

	private static function normalizeTag(string $tag): string {
		$tag = mb_strtolower(trim($tag), 'UTF-8');
		$tag = preg_replace('/[^\p{L}\p{N}]+/u', '_', $tag) ?? '';
		$tag = trim($tag, '_');
		return mb_substr($tag, 0, 100, 'UTF-8');
	}

	private static function text(mixed $value): string { return is_string($value) ? $value : ''; }

	/** @return array{title:string,body:string,tags:list<string>,feed_id:int} */
	private static function rowInputs(array $row): array {
		$tags = $row['tags_snapshot'] ?? $row['tags'] ?? [];
		if (!is_array($tags)) { $tags = []; }
		return [
			'title' => self::text($row['title_snapshot'] ?? ''),
			'body' => self::text($row['excerpt_snapshot'] ?? ''),
			'tags' => array_values(array_filter($tags, 'is_string')),
			'feed_id' => is_numeric($row['id_feed'] ?? null) ? (int)$row['id_feed'] : 0,
		];
	}

	private static function rowWeight(array $row): float {
		$weight = $row['weight'] ?? 1.0;
		if (!is_numeric($weight) || !is_finite((float)$weight) || (float)$weight <= 0.0) { return 1.0; }
		return min(100.0, (float)$weight);
	}

	/**
	 * @param mixed $names
	 * @param array<string,bool> $enabled
	 * @return list<string>
	 */
	private static function enabledNames(mixed $names, array $enabled): array {
		if (!is_array($names)) { return []; }
		$result = [];
		foreach ($names as $name) {
			if (!is_string($name)) { continue; }
			$name = trim($name);
			if ($name !== '' && isset($enabled[$name]) && !in_array($name, $result, true)) { $result[] = $name; }
		}
		return $result;
	}
}
