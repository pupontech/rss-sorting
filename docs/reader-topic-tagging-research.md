# Choosing topic tags for FreshRSS

Start the next trial with **one primary automatic topic, ten browsing topics, and an Uncategorized fallback**. Choose the topic a reader would open to find the article later. Keep the feed, author, format, and read status available through their existing metadata. Treat the number of topics as a browsing decision to test with the reader.

## Design the vocabulary

- Give each topic a stable ID, a short display name, and aliases for synonyms and abbreviations. Add a scope note with what belongs, what goes to neighboring topics, and two boundary examples. SKOS is a useful vocabulary model for preferred labels, alternative labels, and scope notes. [W3C SKOS reference](https://www.w3.org/TR/skos-reference/)
- Use the topic for the article's main subject. Keep facets such as source, format, language, geography, or workflow state in metadata or separate filters when the reader uses them for a different search. A programming-book review may belong in Software & Web when it teaches a technique, or Books, Film & Music when it discusses the book as a work.
- Reuse a closed list of topics for incoming articles. Record the vocabulary version with each automatic result, and changes to the vocabulary as explicit revisions. Allow an Uncategorized outcome for ambiguous or out-of-scope articles. Review repeated fallback cases for missing topics, weak excerpts, or unclear boundaries.
- Evaluate the list size by findability. Check whether a merge gives readers a clear destination and whether a split gives them two useful destinations. Validate the labels with tasks in a simple text menu, where the outcome is whether a reader found the expected section and how many choices it took. [NN/g tree testing guide](https://www.nngroup.com/articles/tree-testing/)

## What readers and projects actually do

- **FreshRSS LLM Classification** tags arrivals using a customizable prompt. It supports an allowed-tag list, bounded content, and cached results when the prompt-relevant article fields are unchanged. [Official extension README](https://raw.githubusercontent.com/FreshRSS/Extensions/main/xExtension-LlmClassification/README.md)
- **Inoreader** groups feeds into folders and lets article tags work across feeds. Its suggestions use article content and existing tags, while its rules can automatically assign tags to new articles. [Inoreader folders and tags](https://www.inoreader.com/features/folders-and-tags)
- **Readwise Reader** applies automatic tagging to future documents. Users can invoke the tagging prompt on individual existing documents. [Readwise Ghostreader documentation](https://docs.readwise.io/reader/docs/faqs/ghostreader#can-i-apply-the-auto-summary-or-auto-tag-prompts-to-existing-documents-in-my-account)

These patterns support a stable set of labels and an explicit decision about backfills. The topic count is a local design choice.

## Pilot on 30 FreshRSS articles

The November 20, 2026 pilot sampled 30 of the 276 unread articles that had previously received two tags. Five groups of six covered AI and software, security overlaps, life and society overlaps, topics that would merge, and other overlaps. GPT-6 Luna classified the same articles using titles, bounded excerpts, and source-feed tags in both passes. The previous automatic tag choices were withheld from the model.

| Trial | Results |
| --- | --- |
| Ten topics plus Uncategorized | One tag each. Nine articles went to Life & Society. |
| Eleven topics plus Uncategorized | One tag each. Four went to Life & Wellbeing and four to Society & Ideas. |
| Agreement at the same level | 29 of 30, after folding the two narrower labels into Life & Society. |
| Agreement with the previous broader tag choices | 27 of 30 for each trial, after mapping old labels to the new groups. |

The sole difference between the two trials at the same level concerned a personal post written for an online community event. The two versions chose Life & Society and Internet & Tech Business, respectively. The sample deliberately emphasized overlaps. Neither agreement with prior tags nor agreement between the two trials measures accuracy, since a reader has yet to set reference labels. Photography and Books, Film & Music got no primary assignments in this sample, so include examples from both in the next round.

The ten topics tested were **AI**, **Software & Web**, **Security & Privacy**, **Self-Hosting & Systems**, **Hardware & Devices**, **Internet & Tech Business**, **Gaming**, **Photography & Visual Arts**, **Books, Film & Music**, and **Life & Society**. Use the ten-topic version as the first navigation prototype. Keep the two Life & Society subdivisions as a trial alternative if finding personal essays or public-affairs articles proves difficult.

## Evaluate before another backfill

1. Pick a fresh sample across feeds and days that includes clear cases, rare topics, and ambiguous overlaps. Have the reader choose where they would look before showing either model choice. Use a second reviewer on disputed cases when the taxonomy serves multiple readers.
2. Compare the current and proposed lists with the same search tasks. Track how often the first choice finds the article, how often the reader wants to correct a tag, and which pairs of topics cause confusion. Report fallback rate, assignments per article, and per-topic precision and recall alongside those results. [Google classification metrics guide](https://developers.google.com/machine-learning/crash-course/classification/accuracy-precision-recall)
3. Trial the selected vocabulary on new arrivals. Keep clear local matches local, send unresolved cases to the model with the allowed list, and validate that each result contains one allowed topic or Uncategorized. Use a dated backup and explicit job for any later backfill.
