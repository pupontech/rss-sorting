<?php
declare(strict_types=1);

/** Durable storage for ArticleTopics decisions and the feedback learned from them. */
final class ArticleTopicsFeedbackStore extends FreshRSS_TagDAO {
	private const SUPPORTED_SCHEMA = 2;

	/** Create the feedback tables and migrate the ownership metadata to schema version 2. */
	public function ensureSchema(): void {
		$type = $this->pdo->dbType();
		$engine = $type === 'mysql' ? ' ENGINE=InnoDB' : '';

		if ($this->pdo->exec('CREATE TABLE IF NOT EXISTS `_at_meta` (id INTEGER NOT NULL PRIMARY KEY, schema_version INTEGER NOT NULL)' . $engine) === false) {
			throw new RuntimeException('Could not create ArticleTopics feedback metadata table.');
		}

		$decisions = 'CREATE TABLE IF NOT EXISTS `_at_decisions` ('
			. 'id_entry BIGINT NOT NULL PRIMARY KEY, '
			. 'id_feed ' . ($type === 'mysql' ? 'INT' : 'INTEGER') . ' NOT NULL, '
			. 'method VARCHAR(16) NOT NULL, '
			. 'predicted_json TEXT NOT NULL, '
			. 'matched_json TEXT NOT NULL, '
			. 'scores_json TEXT NOT NULL, '
			. 'decided_at BIGINT NOT NULL, '
			. 'reconciled_at BIGINT NOT NULL DEFAULT 0, '
			. 'pending_diff_hash VARCHAR(64) NULL, '
			. 'pending_diff_seen_at BIGINT NOT NULL DEFAULT 0, '
			. 'FOREIGN KEY (id_entry) REFERENCES `_entry`(id) ON DELETE CASCADE)'
			. $engine;
		if ($this->pdo->exec($decisions) === false) {
			throw new RuntimeException('Could not create ArticleTopics decision table.');
		}

		$feedbackId = $type === 'mysql'
			? 'id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY'
			: ($type === 'pgsql' ? 'id BIGSERIAL PRIMARY KEY' : 'id INTEGER PRIMARY KEY AUTOINCREMENT');
		$feedbackWeight = $type === 'sqlite' ? 'REAL' : 'DOUBLE PRECISION';
		$feedback = 'CREATE TABLE IF NOT EXISTS `_at_feedback` ('
			. $feedbackId . ', '
			. 'id_entry BIGINT NOT NULL UNIQUE, '
			. 'id_feed ' . ($type === 'mysql' ? 'INT' : 'INTEGER') . ' NOT NULL, '
			. 'kind VARCHAR(24) NOT NULL, '
			. 'method VARCHAR(16) NOT NULL, '
			. 'predicted_json TEXT NOT NULL, '
			. 'actual_json TEXT NOT NULL, '
			. 'matched_json TEXT NOT NULL, '
			. 'title_snapshot VARCHAR(500) NOT NULL, '
			. 'excerpt_snapshot TEXT NOT NULL, '
			. 'tags_snapshot TEXT NOT NULL, '
			. 'user_note VARCHAR(500) NOT NULL DEFAULT \'\', '
			. 'weight ' . $feedbackWeight . ' NOT NULL, '
			. 'created_at BIGINT NOT NULL, '
			. 'updated_at BIGINT NOT NULL)'
			. $engine;
		if ($this->pdo->exec($feedback) === false) {
			throw new RuntimeException('Could not create ArticleTopics feedback table.');
		}
		$this->ensureColumn('_at_feedback', 'user_note', 'VARCHAR(500) NOT NULL DEFAULT \'\'', $type);
		$this->ensureIndex('_at_feedback', '_at_feedback_kind_updated', 'kind, updated_at', $type);
		$this->ensureIndex('_at_feedback', '_at_feedback_feed', 'id_feed', $type);

		$version = $this->pdo->query('SELECT schema_version FROM `_at_meta` WHERE id = 1');
		$current = $version === false ? false : $version->fetchColumn();
		if ($current === false) {
			$insert = $this->pdo->prepare('INSERT INTO `_at_meta` (id, schema_version) VALUES (1, 2)');
			if ($insert === false || !$insert->execute()) {
				throw new RuntimeException('Could not initialize ArticleTopics feedback schema version.');
			}
		} else {
			$current = (int)$current;
			if ($current > self::SUPPORTED_SCHEMA) {
				throw new RuntimeException('Unsupported ArticleTopics feedback schema version: ' . $current);
			}
			if ($current < self::SUPPORTED_SCHEMA) {
				$update = $this->pdo->prepare('UPDATE `_at_meta` SET schema_version = 2 WHERE id = 1');
				if ($update === false || !$update->execute()) {
					throw new RuntimeException('Could not upgrade ArticleTopics feedback schema version.');
				}
			}
		}
	}

	/** Remember the classifier result for an entry, replacing any previous pending observation. */
	public function recordDecision(int $entryId, int $feedId, string $method, array $predicted, array $matched, array $scores, ?int $now = null): void {
		$now ??= time();
		$params = [
			':entry' => $entryId,
			':feed' => $feedId,
			':method' => $method,
			':predicted' => self::encode($predicted),
			':matched' => self::encode($matched),
			':scores' => self::encode($scores),
			':decided' => $now,
		];
		if ($this->pdo->dbType() === 'mysql') {
			$sql = 'INSERT INTO `_at_decisions` (id_entry, id_feed, method, predicted_json, matched_json, scores_json, decided_at, reconciled_at, pending_diff_hash, pending_diff_seen_at) '
				. 'VALUES (:entry, :feed, :method, :predicted, :matched, :scores, :decided, 0, NULL, 0) '
				. 'ON DUPLICATE KEY UPDATE id_feed = VALUES(id_feed), method = VALUES(method), predicted_json = VALUES(predicted_json), matched_json = VALUES(matched_json), '
				. 'scores_json = VALUES(scores_json), decided_at = VALUES(decided_at), reconciled_at = 0, pending_diff_hash = NULL, pending_diff_seen_at = 0';
		} else {
			$sql = 'INSERT INTO `_at_decisions` (id_entry, id_feed, method, predicted_json, matched_json, scores_json, decided_at, reconciled_at, pending_diff_hash, pending_diff_seen_at) '
				. 'VALUES (:entry, :feed, :method, :predicted, :matched, :scores, :decided, 0, NULL, 0) '
				. 'ON CONFLICT (id_entry) DO UPDATE SET id_feed = EXCLUDED.id_feed, method = EXCLUDED.method, predicted_json = EXCLUDED.predicted_json, '
				. 'matched_json = EXCLUDED.matched_json, scores_json = EXCLUDED.scores_json, decided_at = EXCLUDED.decided_at, '
				. 'reconciled_at = 0, pending_diff_hash = NULL, pending_diff_seen_at = 0';
		}
		$this->run($sql, $params);
	}

	/** Mark a decision as intentionally discarded because retention removed its labels. */
	public function markRetentionExpired(int $entryId): void {
		$this->run('UPDATE `_at_decisions` SET reconciled_at = -1 WHERE id_entry = :entry', [':entry' => $entryId]);
	}

	/** @return array<string,mixed>|null */
	public function getDecision(int $entryId): ?array {
		$stm = $this->pdo->prepare('SELECT id_entry, id_feed, method, predicted_json, matched_json, scores_json, decided_at, reconciled_at, pending_diff_hash, pending_diff_seen_at '
			. 'FROM `_at_decisions` WHERE id_entry = :entry LIMIT 1');
		if ($stm === false || !$stm->execute([':entry' => $entryId])) {
			throw new RuntimeException('Could not read ArticleTopics decision.');
		}
		$row = $stm->fetch(PDO::FETCH_ASSOC);
		if (!is_array($row)) {
			return null;
		}
		$row['predicted'] = self::decode((string)$row['predicted_json']);
		$row['matched'] = self::decode((string)$row['matched_json']);
		$row['scores'] = self::decode((string)$row['scores_json']);
		unset($row['predicted_json'], $row['matched_json'], $row['scores_json']);
		return $row;
	}

	/** @return array<string,mixed>|null */
	public function getFeedback(int $entryId): ?array {
		$stm = $this->pdo->prepare('SELECT id, id_entry, id_feed, kind, method, predicted_json, actual_json, matched_json, title_snapshot, excerpt_snapshot, tags_snapshot, user_note, weight, created_at, updated_at '
			. 'FROM `_at_feedback` WHERE id_entry = :entry LIMIT 1');
		if ($stm === false || !$stm->execute([':entry' => $entryId])) {
			throw new RuntimeException('Could not read ArticleTopics feedback.');
		}
		$row = $stm->fetch(PDO::FETCH_ASSOC);
		if (!is_array($row)) {
			return null;
		}
		$row['predicted'] = self::decode((string)$row['predicted_json']);
		$row['actual'] = self::decode((string)$row['actual_json']);
		$row['matched'] = self::decode((string)$row['matched_json']);
		$row['tags'] = self::decode((string)$row['tags_snapshot']);
		$row['user_note'] = (string)($row['user_note'] ?? '');
		unset($row['predicted_json'], $row['actual_json'], $row['matched_json'], $row['tags_snapshot']);
		return $row;
	}

	/** @return list<array<string,mixed>> */
	public function listDecisionsForReconcile(int $limit = 200): array {
		$stm = $this->pdo->prepare('SELECT id_entry, id_feed, method, predicted_json, matched_json, scores_json, decided_at, reconciled_at, pending_diff_hash, pending_diff_seen_at '
			. 'FROM `_at_decisions` WHERE reconciled_at = 0 ORDER BY decided_at ASC, id_entry ASC LIMIT :limit');
		if ($stm === false) {
			throw new RuntimeException('Could not prepare ArticleTopics decision list.');
		}
		if (!$stm->bindValue(':limit', max(0, $limit), PDO::PARAM_INT) || !$stm->execute()) {
			throw new RuntimeException('Could not list ArticleTopics decisions.');
		}
		return $stm->fetchAll(PDO::FETCH_ASSOC);
	}

	/** @return list<array<string,mixed>> */
	public function listRecentDecisions(int $limit = 5000): array {
		$stm = $this->pdo->prepare('SELECT id_entry, id_feed, method, predicted_json, matched_json, scores_json, decided_at, reconciled_at, pending_diff_hash, pending_diff_seen_at '
			. 'FROM `_at_decisions` ORDER BY decided_at DESC, id_entry DESC LIMIT :limit');
		if ($stm === false) {
			throw new RuntimeException('Could not prepare ArticleTopics recent decision list.');
		}
		if (!$stm->bindValue(':limit', max(0, $limit), PDO::PARAM_INT) || !$stm->execute()) {
			throw new RuntimeException('Could not list recent ArticleTopics decisions.');
		}
		$rows = $stm->fetchAll(PDO::FETCH_ASSOC);
		foreach ($rows as &$row) {
			$row['predicted'] = self::decode((string)$row['predicted_json']);
			$row['matched'] = self::decode((string)$row['matched_json']);
			$row['scores'] = self::decode((string)$row['scores_json']);
			unset($row['predicted_json'], $row['matched_json'], $row['scores_json']);
		}
		unset($row);
		return $rows;
	}

	/** Record the latest observed diff so an edit must remain stable for the debounce window. */
	public function updatePendingDiff(int $entryId, ?string $hash, int $seenAt): void {
		$stm = $this->pdo->prepare('UPDATE `_at_decisions` SET pending_diff_hash = :hash, pending_diff_seen_at = :seen WHERE id_entry = :entry');
		if ($stm === false) {
			throw new RuntimeException('Could not prepare an ArticleTopics pending diff update.');
		}
		$stm->bindValue(':hash', $hash, $hash === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
		$stm->bindValue(':seen', $seenAt, PDO::PARAM_INT);
		$stm->bindValue(':entry', $entryId, PDO::PARAM_INT);
		if (!$stm->execute()) {
			throw new RuntimeException('Could not update an ArticleTopics pending diff.');
		}
	}

	public function markReconciled(int $entryId, int $now): void {
		$this->run('UPDATE `_at_decisions` SET reconciled_at = :now, pending_diff_hash = NULL, pending_diff_seen_at = 0 WHERE id_entry = :entry', [':now' => $now, ':entry' => $entryId]);
	}

	/**
	 * Insert or update feedback for one entry. Confirmed implicit feedback is bounded per topic
	 * so a stable feed cannot crowd explicit corrections out of a future prompt.
	 */
	public function upsertFeedback(array $row, int $implicitCapPerTopic = 200): void {
		$entryId = (int)($row['id_entry'] ?? 0);
		if ($entryId <= 0) {
			throw new InvalidArgumentException('ArticleTopics feedback needs a positive entry ID.');
		}
		$feedId = (int)($row['id_feed'] ?? 0);
		$kind = (string)($row['kind'] ?? '');
		$method = (string)($row['method'] ?? '');
		$predicted = self::value($row, 'predicted', 'predicted_json');
		$actual = self::value($row, 'actual', 'actual_json');
		$matched = self::value($row, 'matched', 'matched_json');
		$tags = self::value($row, 'tags', 'tags_snapshot');
		$tags = array_values(array_filter($tags, 'is_string'));
		$title = mb_substr((string)($row['title_snapshot'] ?? ''), 0, 500, 'UTF-8');
		$excerpt = (string)($row['excerpt_snapshot'] ?? '');
		$userNote = mb_substr(trim((string)($row['user_note'] ?? '')), 0, 500, 'UTF-8');
		$weight = (float)($row['weight'] ?? 0.0);
		$createdAt = (int)($row['created_at'] ?? time());
		$updatedAt = (int)($row['updated_at'] ?? $createdAt);

		$params = [
			':entry' => $entryId,
			':feed' => $feedId,
			':kind' => $kind,
			':method' => $method,
			':predicted' => self::encode($predicted),
			':actual' => self::encode($actual),
			':matched' => self::encode($matched),
			':title' => $title,
			':excerpt' => $excerpt,
			':tags' => self::encode($tags),
			':note' => $userNote,
			':weight' => $weight,
			':created' => $createdAt,
			':updated' => $updatedAt,
		];
		if ($this->pdo->dbType() === 'mysql') {
			$sql = 'INSERT INTO `_at_feedback` (id_entry, id_feed, kind, method, predicted_json, actual_json, matched_json, title_snapshot, excerpt_snapshot, tags_snapshot, user_note, weight, created_at, updated_at) '
				. 'VALUES (:entry, :feed, :kind, :method, :predicted, :actual, :matched, :title, :excerpt, :tags, :note, :weight, :created, :updated) '
				. 'ON DUPLICATE KEY UPDATE id_feed = VALUES(id_feed), kind = VALUES(kind), method = VALUES(method), predicted_json = VALUES(predicted_json), '
				. 'actual_json = VALUES(actual_json), matched_json = VALUES(matched_json), title_snapshot = VALUES(title_snapshot), '
				. 'excerpt_snapshot = VALUES(excerpt_snapshot), tags_snapshot = VALUES(tags_snapshot), user_note = VALUES(user_note), weight = VALUES(weight), updated_at = VALUES(updated_at)';
		} else {
			$sql = 'INSERT INTO `_at_feedback` (id_entry, id_feed, kind, method, predicted_json, actual_json, matched_json, title_snapshot, excerpt_snapshot, tags_snapshot, user_note, weight, created_at, updated_at) '
				. 'VALUES (:entry, :feed, :kind, :method, :predicted, :actual, :matched, :title, :excerpt, :tags, :note, :weight, :created, :updated) '
				. 'ON CONFLICT (id_entry) DO UPDATE SET id_feed = EXCLUDED.id_feed, kind = EXCLUDED.kind, method = EXCLUDED.method, '
				. 'predicted_json = EXCLUDED.predicted_json, actual_json = EXCLUDED.actual_json, matched_json = EXCLUDED.matched_json, '
				. 'title_snapshot = EXCLUDED.title_snapshot, excerpt_snapshot = EXCLUDED.excerpt_snapshot, tags_snapshot = EXCLUDED.tags_snapshot, '
				. 'user_note = EXCLUDED.user_note, weight = EXCLUDED.weight, updated_at = EXCLUDED.updated_at';
		}
		$this->run($sql, $params);

		if ($kind === 'confirmed_implicit') {
			$this->enforceImplicitCap($implicitCapPerTopic);
		}
	}

	/** @return list<array<string,mixed>> */
	public function listFeedback(?array $kinds = null, int $limit = 500): array {
		$sql = 'SELECT id, id_entry, id_feed, kind, method, predicted_json, actual_json, matched_json, title_snapshot, excerpt_snapshot, tags_snapshot, user_note, weight, created_at, updated_at FROM `_at_feedback`';
		$params = [];
		if ($kinds !== null) {
			$kinds = array_values(array_filter($kinds, 'is_string'));
			if ($kinds === []) {
				return [];
			}
			$sql .= ' WHERE kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')';
			$params = $kinds;
		}
		$sql .= ' ORDER BY updated_at DESC, id DESC LIMIT ' . max(0, $limit);
		$stm = $this->pdo->prepare($sql);
		if ($stm === false || !$stm->execute($params)) {
			throw new RuntimeException('Could not list ArticleTopics feedback.');
		}
		$rows = $stm->fetchAll(PDO::FETCH_ASSOC);
		foreach ($rows as &$row) {
			$row['predicted'] = self::decode((string)$row['predicted_json']);
			$row['actual'] = self::decode((string)$row['actual_json']);
			$row['matched'] = self::decode((string)$row['matched_json']);
			$row['tags'] = self::decode((string)$row['tags_snapshot']);
			$row['user_note'] = (string)($row['user_note'] ?? '');
			unset($row['predicted_json'], $row['actual_json'], $row['matched_json'], $row['tags_snapshot']);
		}
		unset($row);
		return $rows;
	}

	/** @return array{explicit:int,reclassified:int,removed:int,added:int,confirmed_implicit:int,decisions:int} */
	public function counts(): array {
		$counts = ['explicit' => 0, 'reclassified' => 0, 'removed' => 0, 'added' => 0, 'confirmed_implicit' => 0, 'decisions' => 0];
		$stm = $this->pdo->query('SELECT kind, COUNT(*) FROM `_at_feedback` GROUP BY kind');
		if ($stm === false) {
			throw new RuntimeException('Could not count ArticleTopics feedback.');
		}
		foreach ($stm->fetchAll(PDO::FETCH_NUM) as $pair) {
			$kind = (string)$pair[0];
			$count = (int)$pair[1];
			if ($kind === 'confirmed_implicit') {
				$counts['confirmed_implicit'] = $count;
			} elseif (in_array($kind, ['reclassified', 'removed', 'added'], true)) {
				$counts[$kind] = $count;
				$counts['explicit'] += $count;
			} else {
				$counts['explicit'] += $count;
			}
		}
		$decisions = $this->pdo->query('SELECT COUNT(*) FROM `_at_decisions`');
		if ($decisions === false) {
			throw new RuntimeException('Could not count ArticleTopics decisions.');
		}
		$counts['decisions'] = (int)$decisions->fetchColumn();
		return $counts;
	}

	public function countKind(string $kind): int {
		$stm = $this->pdo->prepare('SELECT COUNT(*) FROM `_at_feedback` WHERE kind = :kind');
		if ($stm === false || !$stm->execute([':kind' => $kind])) {
			return 0;
		}
		return (int)$stm->fetchColumn();
	}

	/** Remove decisions older than the retention window, then trim the oldest rows beyond maxRows. */
	public function pruneDecisions(int $maxRows = 5000, int $maxAgeSeconds = 7776000, ?int $now = null): int {
		$now ??= time();
		$deleted = 0;
		if ($maxAgeSeconds > 0) {
			$stm = $this->pdo->prepare('DELETE FROM `_at_decisions` WHERE decided_at < :cutoff');
			if ($stm === false || !$stm->bindValue(':cutoff', $now - $maxAgeSeconds, PDO::PARAM_INT) || !$stm->execute()) {
				throw new RuntimeException('Could not prune expired ArticleTopics decisions.');
			}
			$deleted += $stm->rowCount();
		}
		if ($maxRows >= 0) {
			$total = $this->pdo->query('SELECT COUNT(*) FROM `_at_decisions`');
			if ($total === false) {
				throw new RuntimeException('Could not count ArticleTopics decisions for pruning.');
			}
			$excess = (int)$total->fetchColumn() - max(0, $maxRows);
			if ($excess > 0) {
				$select = $this->pdo->prepare('SELECT id_entry FROM `_at_decisions` ORDER BY decided_at ASC, id_entry ASC LIMIT :limit');
				if ($select === false || !$select->bindValue(':limit', $excess, PDO::PARAM_INT) || !$select->execute()) {
					throw new RuntimeException('Could not select ArticleTopics decisions for pruning.');
				}
				$ids = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
				if ($ids !== []) {
					$placeholders = implode(', ', array_fill(0, count($ids), '?'));
					$delete = $this->pdo->prepare('DELETE FROM `_at_decisions` WHERE id_entry IN (' . $placeholders . ')');
					if ($delete === false || !$delete->execute($ids)) {
						throw new RuntimeException('Could not prune excess ArticleTopics decisions.');
					}
					$deleted += $delete->rowCount();
				}
			}
		}
		return $deleted;
	}

	public function resetAll(): void {
		if ($this->pdo->exec('DELETE FROM `_at_feedback`') === false) {
			throw new RuntimeException('Could not reset ArticleTopics feedback.');
		}
		if ($this->pdo->exec('DELETE FROM `_at_decisions`') === false) {
			throw new RuntimeException('Could not reset ArticleTopics decisions.');
		}
	}

	/** @return list<string> */
	public function currentTopicLabels(int $entryId, string $prefix, array $allowedNames): array {
		$stm = $this->pdo->prepare('SELECT t.name FROM `_tag` t INNER JOIN `_entrytag` e ON e.id_tag = t.id WHERE e.id_entry = :entry');
		if ($stm === false || !$stm->execute([':entry' => $entryId])) {
			throw new RuntimeException('Could not read ArticleTopics entry labels.');
		}
		$allowed = array_fill_keys(array_map('strval', $allowedNames), true);
		$trimmedPrefix = trim($prefix);
		$labels = [];
		foreach ($stm->fetchAll(PDO::FETCH_COLUMN) as $name) {
			$name = trim((string)$name);
			if ($trimmedPrefix !== '') {
				if (!str_starts_with($name, $trimmedPrefix)) {
					continue;
				}
				$name = trim(substr($name, strlen($trimmedPrefix)));
			}
			if ($name !== '' && isset($allowed[$name])) {
				$labels[$name] = true;
			}
		}
		$labels = array_keys($labels);
		sort($labels, SORT_STRING);
		return $labels;
	}

	/** Whether a manual label override exists, tolerating installations without the ownership table. */
	public function hasManualOverride(int $entryId): bool {
		try {
			$stm = $this->pdo->prepare('SELECT 1 FROM `_at_override` WHERE id_entry = :entry');
			if ($stm === false || !$stm->execute([':entry' => $entryId])) {
				return false;
			}
			return $stm->fetchColumn() !== false;
		} catch (Throwable) {
			return false;
		}
	}

	private function enforceImplicitCap(int $cap): void {
		$cap = max(0, $cap);
		$stm = $this->pdo->prepare('SELECT id_entry, actual_json FROM `_at_feedback` WHERE kind = :kind ORDER BY updated_at DESC, id DESC');
		if ($stm === false || !$stm->execute([':kind' => 'confirmed_implicit'])) {
			throw new RuntimeException('Could not inspect ArticleTopics implicit feedback.');
		}
		$counts = [];
		$delete = [];
		foreach ($stm->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$topics = array_values(array_unique(array_filter(self::decode((string)$row['actual_json']), 'is_string')));
			$over = false;
			foreach ($topics as $topic) {
				if (($counts[$topic] ?? 0) >= $cap) {
					$over = true;
					break;
				}
			}
			if ($over) {
				$delete[] = (int)$row['id_entry'];
				continue;
			}
			foreach ($topics as $topic) {
				$counts[$topic] = ($counts[$topic] ?? 0) + 1;
			}
		}
		foreach (array_chunk($delete, 500) as $chunk) {
			if ($chunk === []) {
				continue;
			}
			$sql = 'DELETE FROM `_at_feedback` WHERE id_entry IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')';
			$deleteStm = $this->pdo->prepare($sql);
			if ($deleteStm === false || !$deleteStm->execute($chunk)) {
				throw new RuntimeException('Could not cap ArticleTopics implicit feedback.');
			}
		}
	}

	private function ensureColumn(string $table, string $column, string $definition, string $type): void {
		if ($type === 'sqlite') {
			$stm = $this->pdo->query('PRAGMA table_info(`' . $table . '`)');
			if ($stm !== false) {
				foreach ($stm->fetchAll(PDO::FETCH_ASSOC) as $info) {
					if (($info['name'] ?? '') === $column) {
						return;
					}
				}
			}
			$this->pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
			return;
		}
		if ($type === 'pgsql') {
			$this->pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN IF NOT EXISTS `' . $column . '` ' . $definition);
			return;
		}
		$prefix = method_exists($this->pdo, 'prefix') ? $this->pdo->prefix() : '';
		$tableName = str_starts_with($table, '_') ? $prefix . substr($table, 1) : $table;
		$stm = $this->pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :col LIMIT 1');
		if ($stm !== false && $stm->execute([':table' => $tableName, ':col' => $column]) && $stm->fetchColumn() !== false) {
			return;
		}
		$mysqlDef = str_starts_with($definition, 'TEXT') ? 'TEXT NULL' : $definition;
		$this->pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $mysqlDef);
	}

	private function ensureIndex(string $table, string $index, string $columns, string $type): void {
		if ($type === 'sqlite' || $type === 'pgsql') {
			if ($this->pdo->exec('CREATE INDEX IF NOT EXISTS `' . $index . '` ON `' . $table . '` (' . $columns . ')') === false) {
				throw new RuntimeException('Could not create ArticleTopics feedback index.');
			}
			return;
		}
		$prefix = $this->pdo->prefix();
		$tableName = str_starts_with($table, '_') ? $prefix . substr($table, 1) : $table;
		$indexName = str_starts_with($index, '_') ? $prefix . substr($index, 1) : $index;
		$stm = $this->pdo->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :table AND index_name = :name LIMIT 1');
		if ($stm === false || !$stm->execute([':table' => $tableName, ':name' => $indexName])) {
			throw new RuntimeException('Could not inspect ArticleTopics feedback indexes.');
		}
		if ($stm->fetchColumn() !== false) {
			return;
		}
		if ($this->pdo->exec('CREATE INDEX `' . $index . '` ON `' . $table . '` (' . $columns . ')') === false) {
			throw new RuntimeException('Could not create ArticleTopics feedback index.');
		}
	}

	private function run(string $sql, array $params = []): void {
		$stm = $this->pdo->prepare($sql);
		if ($stm === false || !$stm->execute($params)) {
			throw new RuntimeException('Could not persist ArticleTopics feedback state.');
		}
	}

	private static function encode(array $value): string {
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/** @return array<mixed> */
	private static function decode(string $value): array {
		if ($value === '') {
			return [];
		}
		try {
			$decoded = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return [];
		}
		return is_array($decoded) ? $decoded : [];
	}

	/** @return array<mixed> */
	private static function value(array $row, string $arrayKey, string $jsonKey): array {
		$value = $row[$arrayKey] ?? $row[$jsonKey] ?? [];
		if (is_string($value)) {
			return self::decode($value);
		}
		return is_array($value) ? $value : [];
	}
}
