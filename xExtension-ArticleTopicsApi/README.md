# ArticleTopicsApi for Capy Reader

This optional FreshRSS system extension lets Capy confirm and correct topics, show why an article was sorted, and review suggested rule changes. It uses the account's existing Google Reader API login. It requires the matching ArticleTopics user extension.

## Installation

1. Back up the FreshRSS user configuration, database and ArticleTopics profile. Pause the sorting worker while replacing the extension files.
2. Extract both folders from the combined ZIP directly into the FreshRSS extensions directory. Keep their names unchanged. Leave the FreshRSS data directory intact.
3. In FreshRSS administration, enable API access and the ArticleTopicsApi system extension. Enable ArticleTopics and sorting for the intended account. Keep the existing worker schedule and resume the worker.
4. Connect Capy using the FreshRSS account type and the account's API password over HTTPS. An existing FreshRSS account works too. Refresh the feeds and open Settings > Topic Sorting.
5. Open a classified article. Confirm accepts the current label. Improve lets you change it or remove it, and optionally add a note or a keyword rule. Check the result in FreshRSS. A manual change protects the article against automatic relabeling.

Capy Reader builds with this integration show the **Topics** sidebar, the reader topic chip with **Confirm**/**Improve**, and **Settings → Topic Sorting** for learning status, Rule Health and AI Advisor suggestions. Supported builds also include **Settings → Reader → Reading toolbar position** (`Bottom` or `Top`) to move the reader action toolbar.

## Data and permissions

The bridge uses the FreshRSS API token and ArticleTopics user allowlist. Enabling it allows authenticated clients for those users to read feedback, change labels and rules, and request analysis from the configured AI provider. Keep the API behind HTTPS and limit access to trusted clients. No additional mobile API key is needed.

With capture enabled, FreshRSS stores feedback with an article snapshot. Feedback reconciliation and few-shot examples are enabled by default; the local Naive Bayes model is off by default and can be enabled in the ArticleTopics settings. Corrections can inform future classifications. Confirmation counts toward local training when enabled. Correction notes can go to the configured provider when you request AI Advisor analysis. Ordinary classification examples omit the notes. Keyword edits take effect immediately in the active keyword profile or saved taxonomy. Advisor suggestions require a separate Apply action.

Without the bridge, Capy can browse and edit existing labels with the default prefix (Topic followed by a colon and space). These edits use the Google Reader API. The worker can pick them up during its normal feedback reconciliation window. Instant confirmations, notes, explanations and rule review require the bridge.

## Packaging

Run `php scripts/build-release.php --with-api` from the rss-sorting repository for a ZIP containing both extensions. The default release command still packages the user extension alone. Combined release assets are named `xExtension-ArticleTopics-<version>-with-api.zip`.

Tested with FreshRSS 1.29.1 and 1.30.4 with SQLite. To disconnect mobile feedback, disable the system extension. Existing labels, rules and feedback remain in FreshRSS. See [Capy Reader integration](../docs/capy-reader-integration.md) for the full feature and API overview.
