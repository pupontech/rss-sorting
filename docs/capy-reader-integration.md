# Capy Reader integration

Article Topics includes an optional bridge for [Capy Reader](https://github.com/jocmp/capyreader) builds that support FreshRSS Article Topics. The bridge is split into two extensions:

- `xExtension-ArticleTopics` — the existing user extension; stores decisions, feedback and keyword rules.
- `xExtension-ArticleTopicsApi` — a small `system` extension that registers the authenticated `/api/misc.php?ext=ArticleTopicsApi` endpoint. It is shipped only in the combined `-with-api` release ZIP.

## Pairing

1. Back up FreshRSS data (`data/`, including the user database and `data/users/<user>/extensions/ArticleTopics/`).
2. Extract both extension folders from the combined release ZIP into FreshRSS's `extensions/` directory. Keep the existing per-user ArticleTopics data directory intact. Pause the sorting worker (or hold `worker.lock`) while replacing files.
3. In FreshRSS: enable API access (`api_enabled`), enable the `ArticleTopicsApi` system extension (`extensions_enabled['ArticleTopicsApi'] = true` in `data/config.php`, or via the admin UI), and ensure `ArticleTopics` is enabled for the user. Configure `allowed_users` as needed; the API uses the ArticleTopics user allowlist.
4. Connect Capy Reader with the FreshRSS account type and the account's API password over HTTPS. Refresh feeds, then open **Settings → Topic Sorting**.

## What the app can do

- Browse `Topic: ` labels under **Topics** in the sidebar.
- See why an article was sorted (`keywords`, `local_model`, `llm`) and the matched keywords.
- **Confirm** the current topic or **Improve** it (reclassify/remove, optional note, optional positive/negative keyword rule).
- Review learning status, Rule Health (noisy keywords, feed priors, candidate keywords), and request AI Advisor suggestions in **Settings → Topic Sorting**.
- In supported Capy Reader builds, choose **Settings → Reader → Reading toolbar position** (`Bottom` or `Top`) to move the reader action toolbar (mark read, star, next article, extract content, share).

## Learning behavior

- **Keyword rules** added from the app (`Quick keyword rule`) are applied immediately to the active `keyword-profile.json` (or saved `taxonomy_json`) and are used by the next classifier run. The same feedback row is recorded for the article.
- **Topic corrections, confirmations and removals** are stored immediately and reconciled by `cli/classify.php` after the debounce window (`learning_debounce_seconds`, default 300 seconds). Manual changes mark the article as overridden so automatic labeling will not revert it.
- **Notes** are stored with feedback but only sent to the configured AI provider when the user explicitly runs **Analyze corrections with AI** in the AI Rule Advisor; routine classification and few-shot examples omit notes.
- **Few-shot examples** are enabled by default (`learning_few_shot_max` 4). The local Naive Bayes tier (`learning_local_model_enabled`) is off by default and can be enabled in the ArticleTopics settings.
- **AI Advisor suggestions** are never applied automatically; the app has a separate **Apply selected** step.

## API summary

All endpoints are under `/api/misc.php?ext=ArticleTopicsApi` and require `Authorization: GoogleLogin auth=<user>/<token>` using the FreshRSS Google Reader API token. JSON responses use `{"ok": true, ...}` or `{"ok": false, "error": "..."}`.

| Action | Method | Purpose |
| --- | --- | --- |
| `status` | GET | Enabled topics, mode, prefix, limits |
| `article&id=...` | GET | Current topics, decision explanation, feedback and available topics |
| `feedback` | POST | Confirm, reclassify/remove, note, quick keyword rule |
| `learning` | GET | Counts, Rule Health, local model and holdout summary |
| `analyze` | POST | Request AI Advisor suggestions from recent corrections |
| `apply_suggestions` | POST | Apply selected reviewed taxonomy suggestions |

POST requests use the same ArticleTopics worker lock and return `409` while the worker is busy. The bridge accepts the FreshRSS API token and never exposes the configured AI key.

## Packaging

`php scripts/build-release.php --with-api` creates the combined ZIP; `php scripts/build-release.php` still builds the standalone user extension ZIP. See [xExtension-ArticleTopicsApi/README.md](../xExtension-ArticleTopicsApi/README.md) for permissions/security notes. Tested with FreshRSS 1.29.1 and 1.30.4 (SQLite).
