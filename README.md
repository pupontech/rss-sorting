# Article Topics for FreshRSS

Automatically sort individual FreshRSS articles into topic labels (`Topic: AI`, `Topic: Gaming`, `Topic: Security & Privacy`, etc.) using fast local keywords first and an optional AI fallback when keywords aren't sure.

## Why I created this

FreshRSS lets you organize *feeds* into folders, which works great when a feed only writes about one thing. In practice, a lot of the best feeds don't work like that — personal blogs, indie-web aggregators, and newsletters jump between software, hardware, books, photography, and everyday life in the same stream.

I wanted to browse my reading list **by what an article is actually about**, without:
- moving articles out of their original feeds or losing read/starred status,
- manually tagging dozens of posts a day, or
- paying to send every single article to an LLM when simple keywords can already tell what it's about.

Article Topics solves this by adding FreshRSS user labels (prefixed with `Topic: `) to each article in the background. If you remove an automatic label, Article Topics respects your choice and won't re-add it.

## How it works

You pick one of three modes:
- **Keywords Only** — 100% local, free, and private. Scores articles against your weighted keyword rules.
- **Hybrid (recommended)** — Runs keywords locally first. Only calls your AI provider when no topic matches, two topics tie, or rules conflict.
- **AI Only** — Always asks your configured OpenAI-compatible provider (OpenAI, OpenRouter, Ollama, LM Studio, etc.) to pick the topic.

Your articles stay in their original feeds, read/starred states are never touched, and manual labels you add yourself are never removed.

---

## What you need to do to use this plugin

### 1. Install the extension

Download the latest release ZIP from [Releases](https://github.com/pupontech/rss-sorting/releases) (or copy `xExtension-ArticleTopics/` from this repo) into your FreshRSS `extensions/` directory:

- **Standard / bare-metal FreshRSS**: copy `xExtension-ArticleTopics` into `/var/www/FreshRSS/extensions/`.
- **LinuxServer Docker (`lscr.io/linuxserver/freshrss`)**: copy `xExtension-ArticleTopics` into `/config/www/freshrss/extensions/`.

Make sure the FreshRSS PHP user (`www-data` or `abc` in LinuxServer Docker) can read the extension files and write to `data/users/<your-user>/extensions/ArticleTopics/` and your user SQLite/DB.

If you want the optional Capy Reader bridge, download the combined `-with-api` release ZIP and extract **both** `xExtension-ArticleTopics` and `xExtension-ArticleTopicsApi` into the extensions directory. See [Capy Reader integration](docs/capy-reader-integration.md).

*(Optional — shared installs)* If multiple people share one FreshRSS server and you only want specific accounts to use Article Topics, add an allowlist to FreshRSS's system `data/config.php`:

```php
'extensions' => [
    'ArticleTopics' => [
        'allowed_users' => ['alice'],
    ],
],
```

### 2. Enable and configure it in FreshRSS

1. Sign in to FreshRSS, open **Configuration (gear icon) → Extensions**.
2. Enable **ArticleTopics**, then click the **gear icon** next to it to open the settings panel.
3. Turn on **Enable automatic topic labels** and pick your mode (**Hybrid**, **Keywords Only**, or **AI Only**).
4. If using **Hybrid** or **AI Only**:
   - Enter your **Provider base URL** (for example `https://api.openai.com/v1` or your local Ollama URL, without `/chat/completions`).
   - Enter your **API key** (leave blank for local providers without auth). Keys are stored per user and never displayed back in the form.
   - Click **Load models** to pick a model from your provider, or type a model ID manually.
5. Click **Save settings**, then click **Check provider** to confirm the connection works right inside the panel.
6. *(Optional)* Use **Test a classification** at the bottom of the panel to test sample text without touching any real articles.

### 3. Schedule the background workers

Article Topics runs outside FreshRSS's web requests so a slow AI provider never blocks feed refreshes or page loads. Add two cron jobs under the same user that runs FreshRSS (replace `alice` with your FreshRSS username):

**Bare metal / standard Docker:**
```cron
2-59/5 * * * * cd /var/www/FreshRSS && php extensions/xExtension-ArticleTopics/cli/classify.php --user=alice
3-59/5 * * * * cd /var/www/FreshRSS && php extensions/xExtension-ArticleTopics/cli/backfill.php --user=alice --next
```

**LinuxServer Docker (`abc` crontab inside the container):**
```cron
2-59/5 * * * * ARTICLETOPICS_FRESHRSS_ROOT=/app/www /usr/bin/php /app/www/extensions/xExtension-ArticleTopics/cli/classify.php --user=alice
3-59/5 * * * * ARTICLETOPICS_FRESHRSS_ROOT=/app/www /usr/bin/php /app/www/extensions/xExtension-ArticleTopics/cli/backfill.php --user=alice --next
```

- `classify.php` runs every 5 minutes (2 minutes past the mark) to label newly arrived articles. When nothing is new, it exits cleanly without rewriting state.
- `backfill.php --next` runs every 5 minutes to process any backfill jobs you queue in the UI.

### 4. Optional: connect Capy Reader

The combined `-with-api` release adds `xExtension-ArticleTopicsApi`, a small system extension that exposes an authenticated bridge for Capy Reader builds with Article Topics support:

- Browse `Topic: ` labels under **Topics** in the sidebar.
- See why an article was sorted and **Confirm** or **Improve** the topic from the reader, with an optional note or quick positive/negative keyword rule.
- Review learning status, Rule Health and AI Advisor suggestions under **Settings → Topic Sorting**.
- Choose **Settings → Reader → Reading toolbar position** (`Bottom` or `Top`) in supported Capy Reader builds.

Enable FreshRSS API access and the `ArticleTopicsApi` system extension, then connect Capy with the FreshRSS account type and API password over HTTPS. Keyword hints apply immediately to the active keyword profile; label corrections and confirmations reconcile after the debounce window; notes are only sent to your AI provider when you run **Analyze corrections with AI**. See [Capy Reader integration](docs/capy-reader-integration.md) and [xExtension-ArticleTopicsApi/README.md](xExtension-ArticleTopicsApi/README.md) for setup, permissions and the API summary.

### 5. Label older articles (optional)

Enabling Article Topics only classifies **new** articles going forward so it doesn't unexpectedly burn API credits on your entire archive. Whenever you want to label older articles:

1. Open **Extensions → ArticleTopics (gear)** and scroll to **Backfill existing articles**.
2. Pick a scope (`Unread`, `Last 7 days`, `Last 30 days`, `Single feed`, `All`, etc.).
3. Check **Dry run** first if you want to see how many articles would be labeled without making changes, then click **Queue backfill**.

Or run it directly from the CLI:
```sh
php extensions/xExtension-ArticleTopics/cli/backfill.php --user=alice --scope=unread --dry-run --limit=50
```

---

## Customizing topics, adaptive learning & reducing AI calls

- **In the UI**: Expand **Topics** in the Article Topics settings panel to add/edit topics, weighted positive phrases (`phrase:2`), negative phrases, and thresholds.
- **With a per-user profile file**: Place a `keyword-profile.json` file in `data/users/<user>/extensions/ArticleTopics/` (see [xExtension-ArticleTopics/profiles/one-topic.json](xExtension-ArticleTopics/profiles/one-topic.json) for a ready-to-use 10-topic starter). When a profile is active, title and feed-tag matches get 2× weight, and you can also map specific feeds to default topics.
- **Adaptive learning & rule health**: Article Topics passively learns whenever you fix `Topic: ` labels in FreshRSS or any Google Reader client (like FeedMe). See [Adaptive learning & rule health](#adaptive-learning--rule-health) below for step-by-step usage.
- **Tips to keep AI calls low in Hybrid mode**:
  - Give unmistakable topic-defining terms a weight of `2` (matching your threshold of `2`) so they resolve locally on the first hit.
  - Keep general supporting terms at weight `1` so two of them together (or one in the title) resolve locally.
  - In single-topic mode (`Max topics = 1`), clear winners and dominant headline matches stay local; only genuine ties or unmatched articles go to the AI.

---

## Adaptive learning & rule health

Article Topics can gradually improve both **Hybrid** local resolution and **AI** fallback accuracy from your normal reading habits—without fine-tuning a model or running any extra services.

### 1. Teach it by editing labels normally
Whenever an article gets the wrong label (or misses one), just fix it in FreshRSS, Capy Reader, or another mobile reader (FeedMe, etc.):
- **Reclassify**: Remove the wrong `Topic: A` label and add the right `Topic: B` label (strongest signal, weight `3.0`).
- **Remove a false positive**: Remove `Topic: A` without adding another topic (weight `2.0`).
- **Add a missed topic**: Add `Topic: B` to an uncategorized or under-tagged article (weight `2.0`).
- **Implicit confirmations**: Read articles whose automatic labels you leave untouched for 7+ days are recorded as a light baseline (`0.5`, capped at 200 per topic) so rare corrections don't overfit.

Edits are debounced for 5 minutes (configurable via **Feedback debounce**) before being recorded on the next `classify.php` cron run, so removing one label and adding another a few seconds later is captured as a single reclassification. Labels removed automatically by retention are never counted as user removals.

### 2. Automatic few-shot AI improvement (enabled by default)
When an article escalates to your AI provider in **Hybrid** or **AI Only** mode, Article Topics automatically selects up to 4 similar past corrections (matching content, tags, and feed) and includes them as preference examples in the system prompt. This takes effect immediately after your first correction and can be adjusted under **Advanced settings → Adaptive learning** (`Use past corrections as AI examples` / `Max AI examples`).

### 3. Review Rule Health & apply AI suggestions
Open **Configuration → Extensions → ArticleTopics (gear)** and expand **Learning & rule health**:
- **Noisy keywords**: Lists phrases in your taxonomy that frequently trigger overrides (precision below 65% across ≥3 hits) so you can demote or remove them.
- **Suggested feed priors**: Identifies feeds where ≥85% of articles belong to one topic (≥10 articles), which you can add to `feeds` / `focused_feeds` in `keyword-profile.json`.
- **Candidate keywords**: Highlights recurring words, title bigrams, and RSS tags from articles you manually added or reclassified.
- **Analyze corrections with AI**: Click this button to send up to 25 recent corrections to your configured AI provider and get a reviewable checklist of suggested `add_positive`, `add_negative`, and `update_description` edits. Check the ones you want and click **Apply selected suggestions** (nothing is ever changed without your approval).

### 4. Turn on the local statistical middle tier (Hybrid mode)
Once you have accumulated enough feedback (at least 30 weighted examples across ≥2 topics, with ≥5 per topic), **Learning & rule health** shows the pure-PHP Complement Naive Bayes model as **Ready** along with its leave-one-out holdout **coverage** and **accuracy** on your own corrections.

To let it resolve clear articles locally before calling your AI provider:
1. Open **Advanced settings → Adaptive learning**.
2. Check **Enable local statistical model in Hybrid mode**.
3. *(Optional)* Tune **Local model min confidence** (default `0.72`) and **Local model min margin** (default `0.25`)—higher values keep it more conservative.
4. Click **Save settings**. Articles resolved by this tier appear under **Activity details** as `Local model` and count as 0 AI calls.

### 5. Resetting learned data
Click **Reset learned data** inside **Learning & rule health** at any time to clear stored decisions, feedback history, and `learned-model.json`. Your existing FreshRSS labels and saved taxonomy rules are never modified.

## Privacy, labels & retention

- **What gets sent to the AI**: Only when an article actually escalates to the provider in Hybrid/AI Only mode, Article Topics sends your topic names/descriptions and the article's title, plain-text content (capped by your content limit), and feed tags. It never fetches article URLs or follows redirects.
- **Label prefix**: Defaults to `Topic: ` (with a space). FreshRSS and the Google Reader API share a namespace between feed categories and user labels, so collisions with existing category names are blocked automatically.
- **Retention**: FreshRSS's `keep_labels` setting keeps labeled articles from being purged. To avoid infinite database growth, Article Topics automatically expires its own labels after FreshRSS's `archiving.keep_period` (or 3 months if unset). You can adjust or disable this under **Advanced settings → Retention**. Manual labels are never touched.
- **Uninstalling**: Disable the extension and remove `xExtension-ArticleTopics/` (and `xExtension-ArticleTopicsApi/` if the Capy Reader bridge is installed). Your existing labels and articles stay intact.

## Development & verification

- Run unit tests and PHP linting: `php scripts/lint.php && php tests/run.php`
- Run static analysis: `phpstan analyse -c phpstan.neon` and `phpstan analyse -c phpstan-contract.neon`
- Build a release ZIP: `php scripts/build-release.php` (add `--with-api` for the combined Capy Reader ZIP)
- Full FreshRSS integration + Playwright test: see [tests/integration/README.md](tests/integration/README.md)

More technical details: [Architecture (ADR-001)](docs/adr-001.md), [Security Review](docs/security-review.md), [FeedMe Checklist](docs/feedme-manual-test.md), and [Changelog](CHANGELOG.md).
