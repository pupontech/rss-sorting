# Changelog

## 0.3.0-rc.2

Capy Reader integration release candidate.

- **ArticleTopicsApi bridge**: new optional `xExtension-ArticleTopicsApi` system extension exposing an authenticated JSON API at `/api/misc.php?ext=ArticleTopicsApi` using the existing FreshRSS Google Reader API login. Supports article explanations, immediate confirm/reclassify/remove feedback, feedback notes, quick positive/negative keyword rules, learning status, and AI Advisor analysis/application. Requires `api_enabled` and enabling the system extension; user access follows the ArticleTopics allowlist.
- **Immediate keyword rules vs. debounced corrections**: keyword hints update the active `keyword-profile.json` (or saved taxonomy) immediately, while label corrections and notes follow the existing debounce/reconciliation path. Notes are only sent to the AI provider when AI Advisor analysis is explicitly requested.
- **Capy Reader companion app**: Topics sidebar, reader topic chip with Confirm/Improve feedback, and Settings > Topic Sorting (Rule Health + AI Advisor). Supported companion builds also add Settings > Reader > Reading toolbar position (`Bottom`/`Top`).
- **Packaging**: `php scripts/build-release.php --with-api` builds a combined ZIP with both extensions; the default build still packages the standalone user extension.
- **Verification**: `scripts/lint.php` and `tests/run.php` pass; the bridge was tested against a disposable FreshRSS 1.30.4 instance and a live FreshRSS 1.29.1 SQLite installation (auth, status, learning, article explanation, worker run and schema migration).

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
