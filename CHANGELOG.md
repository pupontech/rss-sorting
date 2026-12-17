# Changelog

## 0.3.0-rc.1

Adaptive-learning release candidate. All existing classification modes, ownership rules, and manual-label protections remain in place.

- **Human-in-the-loop feedback reconciliation**: label corrections are recorded as decisions and reconciled after the debounce window (default 300 seconds) on later `cli/classify.php` runs.
- **Local Naive Bayes middle tier**: an opt-in (off by default) pure-PHP Complement Naive Bayes model trained from local feedback can resolve eligible Hybrid articles without an AI call once the model is ready (`learned-model.json`).
- **Few-shot example retrieval**: escalated AI prompts can include retrieved past corrections (default maximum 4) as preference examples.
- **Rule Health advisor**: the settings panel reports noisy keywords, feed-prior suggestions, and candidate keywords, plus an on-demand AI analysis of corrections whose suggestions are reviewed before applying taxonomy changes.
- **Database prefix fix**: `ArticleTopicsFeedbackStore::ensureIndex()` now uses `CREATE INDEX IF NOT EXISTS` with backtick-quoted identifiers for SQLite and PostgreSQL so Minz PDO applies the configured prefix, and resolves prefixed table/index names before querying `information_schema.statistics` on MySQL.
- **Verification for this candidate**: `scripts/lint.php` (47 PHP files) and `tests/run.php` (16 unit test files) pass on PHP 8.4.28. SQLite prefix behavior is tested against a real SQLite file; PostgreSQL and MySQL index behavior is covered by simulated-PDO unit tests only, not live database servers.

## 1.30.4 — release scope documentation

This is the FreshRSS target version; it is not the Article Topics extension version.

- Documented the current Milestone 1 and 2 scope, installation and configuration, worker and retry operation, ownership, retention, and privacy behavior.
- Recorded the current Milestone 3 UI/backfill snapshot and its blocking contract gaps; preview and health-check actions are present but not validated, diagnostics are incomplete, and Milestone 4 release validation/package work is not complete.
- Recorded the read-only source security audit and implementation risks for the parent to address in `docs/security-review.md`.
- No 50-real-article evaluation was provided; precision and recall remain unmeasured. No FeedMe compatibility claim is made.
- No implementation, test, or API result is asserted by this documentation update. Historical M1/M2 reports remain unchanged.

## Historical milestones

See `docs/milestone-1-report.md` and `docs/milestone-2-report.md` for historical scope and their recorded test/API outputs. Those reports have not been revised as part of this release documentation update.
