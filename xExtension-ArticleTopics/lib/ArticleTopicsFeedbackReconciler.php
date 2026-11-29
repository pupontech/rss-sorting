<?php
declare(strict_types=1);

require_once __DIR__ . '/ArticleTopicsFeedbackStore.php';

/** Reconciles recorded classifier decisions with the labels currently on each entry. */
final class ArticleTopicsFeedbackReconciler {
	public function __construct(private ArticleTopicsFeedbackStore $store, private array $config) {}

	/**
	 * @param list<string> $allowedNames
	 * @return array{checked:int,explicit:int,implicit:int,debounced:int}
	 */
	public function reconcile(array $allowedNames, string $prefix, float $deadline, int $limit = 200, ?int $now = null): array {
		$now ??= time();
		$debounce = (int)($this->config['learning_debounce_seconds'] ?? 300);
		$implicitDelay = (int)($this->config['learning_implicit_days'] ?? 7) * 86400;
		$result = ['checked' => 0, 'explicit' => 0, 'implicit' => 0, 'debounced' => 0];

		foreach ($this->store->listDecisionsForReconcile($limit) as $row) {
			if (microtime(true) >= $deadline) {
				break;
			}
			$result['checked']++;
			$entryId = (int)$row['id_entry'];
			$entry = FreshRSS_Factory::createEntryDao()->searchById((string)$entryId);
			if ($entry === null) {
				$this->store->markReconciled($entryId, $now);
				continue;
			}
			$actual = $this->store->currentTopicLabels($entryId, $prefix, $allowedNames);
			$predicted = $this->predicted($row);
			if ($actual !== $predicted) {
				$hash = hash('sha256', (string)json_encode($actual));
				$pendingHash = $row['pending_diff_hash'] ?? null;
				if ($pendingHash !== $hash) {
					$this->store->updatePendingDiff($entryId, $hash, $now);
					$result['debounced']++;
					continue;
				}
				if ($now - (int)$row['pending_diff_seen_at'] < $debounce) {
					$result['debounced']++;
					continue;
				}
				$removed = array_diff($predicted, $actual);
				$added = array_diff($actual, $predicted);
				if ($removed !== [] && $added !== []) {
					$kind = 'reclassified';
					$weight = 3.0;
				} elseif ($removed !== []) {
					$kind = 'removed';
					$weight = 2.0;
				} else {
					$kind = 'added';
					$weight = 2.0;
				}
				$this->store->upsertFeedback([
					'id_entry' => $entryId,
					'id_feed' => (int)$row['id_feed'],
					'kind' => $kind,
					'method' => (string)$row['method'],
					'predicted' => $predicted,
					'actual' => $actual,
					'matched' => $this->matched($row),
					'title_snapshot' => $this->titleSnapshot($entry),
					'excerpt_snapshot' => $this->excerptSnapshot($entry),
					'tags_snapshot' => $this->tagsSnapshot($entry),
					'weight' => $weight,
					'created_at' => $now,
					'updated_at' => $now,
				]);
				$this->store->markReconciled($entryId, $now);
				$result['explicit']++;
				continue;
			}

			// The entry is back in sync with the prediction; drop any obsolete diff marker.
			if (($row['pending_diff_hash'] ?? null) !== null) {
				$this->store->updatePendingDiff($entryId, null, 0);
			}
			if (!method_exists($entry, 'isRead') || !$entry->isRead() || $now - (int)$row['decided_at'] < $implicitDelay) {
				continue;
			}
			if ($this->store->hasManualOverride($entryId)) {
				continue;
			}
			$this->store->upsertFeedback([
				'id_entry' => $entryId,
				'id_feed' => (int)$row['id_feed'],
				'kind' => 'confirmed_implicit',
				'method' => (string)$row['method'],
				'predicted' => $predicted,
				'actual' => $actual,
				'matched' => $this->matched($row),
				'title_snapshot' => $this->titleSnapshot($entry),
				'excerpt_snapshot' => $this->excerptSnapshot($entry),
				'tags_snapshot' => $this->tagsSnapshot($entry),
				'weight' => 0.5,
				'created_at' => $now,
				'updated_at' => $now,
			]);
			$this->store->markReconciled($entryId, $now);
			$result['implicit']++;
		}
		return $result;
	}

	/** @return list<string> */
	private function predicted(array $row): array {
		$value = $row['predicted'] ?? $row['predicted_json'] ?? [];
		if (is_string($value)) {
			$value = json_decode($value, true);
		}
		$names = [];
		if (is_array($value)) {
			foreach ($value as $name) {
				if (is_string($name) && trim($name) !== '') {
					$names[] = trim($name);
				}
			}
		}
		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);
		return $names;
	}

	/** @return array<mixed> */
	private function matched(array $row): array {
		$value = $row['matched'] ?? $row['matched_json'] ?? [];
		if (is_string($value)) {
			$value = json_decode($value, true);
		}
		return is_array($value) ? $value : [];
	}

	private function titleSnapshot(FreshRSS_Entry $entry): string {
		return mb_substr($this->plainText($entry->title()), 0, 500, 'UTF-8');
	}

	private function excerptSnapshot(FreshRSS_Entry $entry): string {
		return mb_substr($this->plainText($entry->content()), 0, 1000, 'UTF-8');
	}

	/** @return list<string> */
	private function tagsSnapshot(FreshRSS_Entry $entry): array {
		if (!method_exists($entry, 'tags')) {
			return [];
		}
		$tags = $entry->tags();
		if (!is_array($tags)) {
			return [];
		}
		$result = [];
		foreach ($tags as $tag) {
			if (is_string($tag) && trim($tag) !== '') {
				$result[] = trim($tag);
			}
		}
		return array_values(array_unique($result));
	}

	private function plainText(string $text): string {
		return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
}
