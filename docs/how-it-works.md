# How MeiliSearch works

This page explains what the extension stores in Meilisearch, how it ranks and answers searches, and how edits reach the index. It is for developers and for operators who want to know why a page ranks where it does. Running the extension is covered in [Operations](operations.md).

## Indexes

Each wiki has four indexes named after its index prefix, as [Index names](operations.md#index-names) explains. Redirects have no documents of their own: a redirect's name is part of its target's document when both are in the same namespace.

| Index | One document per | Written by | Read by |
|---|---|---|---|
| `<prefix>_pages` | Non-redirect page, in every namespace | Edits, jobs, Sync | Every search |
| `<prefix>_sections` | Section of a non-redirect page, including the lead | Edits, jobs, Sync | Snippets, Enter on a heading |
| `<prefix>_meta` | Wiki (one document with the ID `state`) | Sync only | Every web server, cached for 30 seconds |
| `<prefix>_misses` | Search on Special:Search that found nothing | Special:Search. Sync creates it, applies its settings and deletes old misses, and dismissing an entry on `Special:SearchMisses` deletes its misses | `Special:SearchMisses` |

During a full build, `<prefix>_pages_next` and `<prefix>_sections_next` hold the next version of the first two.

### How text is extracted

For wikitext pages, `includes/Document/TextExtractor.php` reads the HTML the parser produced and removes elements before it takes the text. Sections start at each heading listed in the parser's table of contents data. Pages of other content models get the `text` their content handler provides for search indexing, as one lead section without headings.

| Elements | Treatment |
|---|---|
| `audio`, `video`, `style`, `sup.reference`, `.mw-cite-backlink`, `h1` to `h6`, `.autocollapse`, `.navigation-not-searchable`, `.wbmi-entityview-emptyCaption`, `.mw-editsection`, and `$wgMeiliSearchExcludeSelectors` | Removed |
| `.thumbcaption`, `figcaption`, `table`, `.rellink`, `.dablink`, `.searchaux` | Moved to `auxiliary_text`, out of the body and section text |

`$wgMeiliSearchExcludeSelectors` accepts tag names, `.class`, `#id`, combinations such as `div.navbox`, and spaces between ancestor and descendant. Sync refuses any other selector: it stops with "Sync failed: Unsupported selector" and the selector, records that as the last error, and starts no build.

### Pages index

`includes/Document/DocumentBuilder.php` builds one document per page. The last column says how searches use the field: "searched" fields are listed in ranking order under [Ranking](#ranking), and "returned" fields come back with hits.

| Field | Value | Use |
|---|---|---|
| `id` | `page_id` | Primary key, filter, returned |
| `namespace` | Namespace number | Filter, returned |
| `title` | Title text without namespace | Searched, returned |
| `display_title` | The display title as plain text without namespace, only when it differs from `title` | Searched, returned |
| `redirects` | Titles of the redirects to the page from the same namespace | Searched, returned |
| `name_variants` | For each name (title, display title, redirects): its other language variants, its NFKC form when that differs, and forms added by `MeiliSearchNameVariants` handlers | Searched |
| `name_chars` | For names with Han, Hiragana, Katakana or Hangul: each such character as its own word, other letter and digit runs whole | Searched |
| `name_latin` | Chinese wikis: the pinyin of each name's Han characters as one word, without tones | Searched |
| `name_initials` | Chinese wikis: the pinyin initials of the same characters | Searched |
| `name_keys` | Folded keys of every name, its `name_variants`, and the `name_latin` of names with two or more Han characters | Filter for Enter, exact names and misses |
| `name_loose_keys` | The same keys without the accents of Latin letters, see [Enter](#enter) | Filter for Enter, exact names and misses |
| `title_key` | Title with namespace, in lower case | Filter for `prefix:` and `subpageof:` |
| `name_stems` | With `$wgMeiliSearchStemming` and a stemmer for the content language: the Snowball stem of every word of the names, so "Overdose" gets `overdos` | Searched first, so a stemmed match scores like a title match, but only by the stemmed search of [full-text search](#full-text-search). Every other search names its attributes without it |
| `defaultsort` | The `DEFAULTSORT` key, when set | Searched |
| `heading` | Section headings, without those listed in `MediaWiki:Search-ignored-headings` | Searched |
| `opening_text` | Text before the first heading, at most 5,000 characters. Empty when the page has no headings | Searched |
| `category` | The page's categories, with spaces instead of underscores | Searched, filter for `incategory:`, returned |
| `templates` | Titles with namespace of the pages the page transcludes, such as `Template:Infobox` | Filter for `hastemplate:` |
| `outgoing_links` | Titles with namespace of the pages the page links to, including links its templates add | Filter for `linksto:` |
| `text` | Body text without removed and auxiliary elements | Searched |
| `auxiliary_text` | Text of each auxiliary element, as a list | Searched |
| `file_text` | File pages only: the text the media handler extracts from the file, at most 50,000 characters | Searched |
| `rank` | 0 for disambiguation pages, otherwise the highest `$wgMeiliSearchCategoryRanks` value of the page's categories, or 1. See [Category rank](#category-rank) | Ranking rule |
| `links` | Number of links from other pages to the page or to one of its redirects, from the `pagelinks` table. It changes without an edit of the page, so edits that add or remove links update it on the pages they link to, and Sync's hourly reconcile repairs it | Ranking rule, returned |
| `popularity` | `links` on a log scale: `floor(log2(links + 1))` | Stored only |
| `touched` | Unix time of the latest revision | Sort, reconcile, returned |
| `created` | Unix time of the first revision | Sort, returned |
| `bytes` | `page_len` | Returned |
| `words` | Number of words in `text`, by ICU word boundaries | Returned |
| `language` | Page language code | Filter for `inlanguage:` |
| `content_model` | The page's content model, such as `wikitext` or `css` | Filter for `contentmodel:` |

### Sections index

| Field | Value |
|---|---|
| `id` | `<page_id>_<n>` |
| `page_id`, `namespace` | Those of the page |
| `n` | 0 for the lead, the text before the first heading, then 1, 2 and so on in table-of-contents order, subsections included |
| `heading` | The heading as plain text, empty for the lead |
| `heading_keys` | Keys for Enter, see [Enter](#enter) |
| `anchor` | The heading's anchor, empty for the lead |
| `text` | The section's text without removed and auxiliary elements, at most 5,000 characters |

The sections index searches `heading` and `text` and filters on `page_id`, `namespace`, `n` and `heading_keys`.

### Meta and misses indexes

The `state` document in `<prefix>_meta` is how Sync and the web servers agree on which indexes to use. Web servers read it through MediaWiki's local server cache, so they see a change after at most 30 seconds.

| `state` field | Content |
|---|---|
| `schema` | Schema hash of the active indexes |
| `ready` | Whether the active indexes are complete and searchable |
| `building` | `null`, or the running build: `schema`, `cursor` (last page ID done), `total`, `done`, `failed`, `started`, and `createdAt`, which tells a later run whether a killed run already swapped |
| `swappedAt` | `null`, or the Unix time of a swap whose old indexes, now under the `_next` names, Sync has not deleted yet |
| `lastSync`, `lastReconcile` | Unix times |
| `reconcileCursor` | `null`, or the last page ID that a paused reconcile got to |
| `lastError` | The last error of Sync |
| `failedSchema` | The schema of a build that the failed-build guard abandoned |

`<prefix>_misses` holds one document per recorded miss with `id`, `key`, `query`, `time`, `go` and `zero`, as [Recorded misses](operations.md#recorded-misses) describes.

## Ranking

`includes/Schema.php` sets the pages index to search these attributes in this order: `name_stems` (only with stemming, see [Full-text search](#full-text-search)), `title`, `display_title`, `redirects`, `name_variants`, `name_chars`, `name_initials`, `name_latin`, `defaultsort`, `heading`, `opening_text`, `category`, `text`, `auxiliary_text`, `file_text`. Meilisearch then orders matches by these ranking rules, each breaking the ties the earlier ones leave:

| Rule | Puts first |
|---|---|
| `words` | Pages that match more of the query words |
| `proximity` | Pages where the query words are closer together |
| `attributeRank` | Matches in an earlier attribute of the list above, so names before headings before body text |
| `typo` | Matches with fewer typos |
| `sort` | Only used for date sorts without query text |
| `wordPosition` | Matches nearer the start of the attribute |
| `rank:desc` | Pages with a higher `rank` |
| `exactness` | Matches of the exact query words |
| `links:desc` | Pages more pages link to |

The link count is the last rule, so it decides only between matches that are equally good by every other rule, such as several titles that start with the typed text. Typo tolerance is off for numbers, so digits must match exactly. Words of 4 to 8 letters allow one typo and longer words two, so `lumn harbor` finds "Lumen Harbor". Pinyin initials allow no typo and come before full pinyin, because initials are abbreviations: with a typo, `hebs` would otherwise find the start of another name's pinyin, `hebei…`, before the page whose initials it is. Stems allow no typo either, because a stem with a typo stands for another word. Meilisearch's default starts at 5 letters, which left a typo in a short word without any result. When the content language has a Meilisearch locale, both indexes declare it for all attributes and the extension's searches send it. `pagination.maxTotalHits` is 1,000.

### Category rank

A page's `rank` is 0 when the parser output has the `disambiguation` page property, which the Disambiguator extension's `__DISAMBIG__` sets. Otherwise it is the highest rank that `$wgMeiliSearchCategoryRanks` gives one of the page's categories, and 1 when none matches.

Because `rank:desc` comes after the relevance rules, a high rank only decides between matches that are otherwise equally good. It cannot lift a page above one that matched more query words, closer together or in an earlier attribute.

### Full-text search

`includes/Search/FullTextSearcher.php` ranks pages in the pages index and takes snippets from the sections index, so the pages index never returns or crops body text. One full-text search makes these requests:

1. A search of the pages index for pages with a name of exactly the query, by the folded key that [Enter](#enter) uses, among the names only, with the same filters and at most 3 hits. Pages whose `name_loose_keys` have the query's loose key follow those whose `name_keys` have its key, so `Rosé` puts "Rosé" before "Rose". It is skipped for queries with phrases or exclusions and for date sorts. These pages come first, because otherwise a title that merely starts with the query ranks above a page whose redirect is the query: `USA` would show "USA Today" before "United States".
2. A search of the pages index with the query text and filters, without the pages of step 1. It returns the page fields and highlights matches in `title`, `display_title`, `redirects` and `category`.
3. With stemming, when a query word has a stem other than itself, a search of `name_stems` for the stems of the query words (`includes/Search/StemmedNames.php`). It needs every stem, as written: no typos and no prefix, because a short stem such as `gild` is one typo from `gold` and the start of many words. It is skipped for phrases, exclusions, `intitle:` and date sorts.
4. One multi-search on the sections index, limited to the pages on the current result page. It asks for the best matching section of each page and for the lead section of each page, cropped to 30 words. A page with no matching section, because it matched by name or category, shows its lead.

Without step 3, the first page of results runs steps 1 and 2 as one multi-search: step 2 asks for 3 more hits than the page holds, and the pages of step 1 are taken out of them. Later pages run step 1 first and leave its pages out of step 2 with a filter, so paging stays consistent. A page whose offset, after the pages of step 1, is a multiple of the page size uses Meilisearch's page mode, which counts matches exactly, so the first page's total is exact. Other offsets get an estimated total.

With step 3, every page of results runs steps 1 to 3 as one multi-search, and steps 2 and 3 read their lists from the first match to 3 hits past the end of the requested page. The pages of step 1 come first. The other two lists merge without reordering either: the next stemmed match goes first when 0.7 times its ranking score beats the next main match's, and a page in both lists appears once, as its main hit, at the earlier of its two places. So `overdosing` puts "Overdose" above pages that have the word only in their text, while the main matches keep their order among themselves. The total is the main search's total plus the pages that only the stemmed search found, and it is approximate when there are any.

Step 2 names the attributes it searches: every searchable one but `name_stems`. It does so also when stemming is off, because an index built with stems keeps them first until Sync swaps in its rebuild. When the index rejects one of the attributes, because it predates a change of the searchable attributes, step 2 runs again without naming any. Date-sorted searches name the same attributes as step 2. Steps 1 and 3, completion and "Did you mean" name their own: the name attributes, or `name_stems`.

An index built by an older version of the extension lacks the fields that a newer one adds, until Sync swaps in its rebuild. The query for the loose key in step 1 and the search of step 3 are optional: when Meilisearch rejects the multi-search with an `invalid_*` error, it runs again without both. Enter's lookup by loose key then falls through to the section lookup, and the misses list hides misses by `name_keys` alone. A keyword whose filter field the old index lacks, such as `hastemplate:` before `templates` existed, makes that search use the database search. None of these rejections opens the circuit breaker.

The extension then drops hits whose title now belongs to another page ID or that the reader may not read. A result says "redirect from" when a redirect matched more characters than the title and display title, and links to a section when its snippet comes from a section other than the lead.

The sorts `last_edit_desc`, `last_edit_asc`, `create_timestamp_desc` and `create_timestamp_asc` order by `touched` and `created`. Without query text Meilisearch sorts. With query text the extension fetches the 1,000 best matches, sorts them by the timestamp itself, then fetches the result page and its snippets.

When the best result of a full-text search matched only through typo tolerance, "Did you mean" offers the query with each misspelled word replaced by the closest word that the best three results matched, within the typos Meilisearch allows for the word, so `brindlewod library` suggests `brindlewood library`. A query word that is the start of a matched word counts as a prefix match, not a typo. Pages found only by stems do not count, because they highlight the stems rather than the words as typed. The best result is the best match of step 2, and "Did you mean" is offered only on the first page of results, not for queries with phrases or exclusions, and not when a page is named like the query. Words with digits or punctuation stay as typed. When a full-text search finds nothing, "Did you mean" searches only the name attributes with Meilisearch's `frequency` matching strategy, so not every query word has to match. The suggestion is the best page name, or the redirect when it matched better, and is not offered when it folds to the same key as the query. When the caller sets the `rewrite` search feature, as Special:Search does, the extension runs the suggestion and shows its results if it finds any.

## Completion and Enter

### Completion

Search box suggestions search only the name attributes of the pages index, with a timeout of 0.5 seconds, and put pages with a name of exactly the typed text first, as full-text search does, except queries that are only a namespace prefix and queries in the Special namespace, which go to MediaWiki's own prefix search. MediaWiki answers a blank query with no suggestions before any backend runs. One request covers every language variant, because the index holds names in all variants, so the extension skips MediaWiki's loop over variants. When a redirect matched more characters than the title and display title, the suggestion is the redirect, so skins can show "redirected from".

### Enter

MediaWiki first looks for a page with the exact title or a simple change of case. When that finds nothing, it calls the `SearchGetNearMatch` hook, once per language variant of the text, and `includes/Hooks/SearchHooks.php` answers it:

1. It parses the text as a title. A namespace prefix limits the lookup to that namespace, with Media treated as File, and without one the lookup covers `$wgContentNamespaces`. Special pages are skipped.
2. It folds the text into a key: NFKC normalization, lower case, then removal of whitespace, punctuation, symbols, separators and control characters.
3. When exactly one page in those namespaces has the key in `name_keys` and the page exists, Enter goes to that page. Otherwise it tries the loose key in `name_loose_keys`: the same key without the marks on Latin letters and after ICU's Latin-ASCII transliteration of Latin letters only, which turns letters such as `ø` and `ß` into `o` and `ss`, while other scripts stay as they are. So `miguel bose` goes to "Miguel Bosé".
4. Otherwise it looks the key up in `heading_keys` of the sections index, when the key is longer than one character, together with the code key of the text. It asks for at most one matching section per page. When only one page has a match, Enter goes to the anchor of that section.

| Typed | Key | Goes to |
|---|---|---|
| `night owl` | `nightowl` | The page named "Night-Owl", or the target of a redirect with that name, if no other page has that key |
| `ＡＢＣ` (full-width) | `abc` | A page named "ABC" |
| `beijing`, on a Chinese wiki | `beijing` | A page named "北京" |
| `7-4` | `code:7-4` | The section "7-4 Night crossing", if it is on one page only |

A code key is made from one word of two or more characters that contains a digit, in lower case after NFKC, with its separators kept, so `74` does not find "7-4". A heading gets a code key from its first word, and only when the heading has more than one word. A heading of a single character, such as a glossary letter, gets no whole-heading key.

Lookups use the 0.5-second timeout and are skipped while the circuit breaker is open or the index is not ready. A failed lookup counts for the breaker like a failed search, by the rules in [Fallback and the circuit breaker](operations.md#fallback-and-the-circuit-breaker), and MediaWiki's own rules still apply.

### Language handling

`includes/Language/LanguageProfile.php` holds everything that depends on the content language.

| Feature | When | Effect |
|---|---|---|
| Meilisearch locale | The content language's base code is in `LanguageProfile::LOCALES` | Both indexes and every search use the locale, so text is segmented for that language |
| Language variants | The content language, or its parent such as `zh` for `zh-cn`, has variants, and `$wgDisableLangConversion` is off | Every name is also indexed in all variants, so `汉语` finds "漢語" |
| NFKC folding | Always | Queries are normalized, names also get their NFKC form, and keys are folded, so full-width `ＡＢＣ` finds "ABC" |
| Character split | The name contains Han, Hiragana, Katakana or Hangul | `北京大学` is also indexed as `北 京 大 学`, and `A380客机` as `A380 客 机` |
| Pinyin | The content language code starts with `zh` | `北京` gets `beijing` in `name_latin` and `bj` in `name_initials`, through `overtrue/pinyin` |
| Stems | `$wgMeiliSearchStemming` is on and `wamania/php-stemmer` has a Snowball stemmer for the base code | Names get `name_stems`, and full-text searches also find names by other forms of the query's words |

## Query syntax

`includes/Search/QueryParser.php` reads the keywords below in the CirrusSearch syntax, in any letter case, at the start of a word. Namespace prefixes such as `Help:` and `all:` at the start of the query are handled by MediaWiki before that.

| Syntax | Effect |
|---|---|
| `"exact phrase"` | Kept in the query text, Meilisearch matches the phrase |
| `-word` | Kept in the query text, Meilisearch excludes pages with the word |
| `intitle:word` or `intitle:"two words"` | The keyword is removed and its value kept, a quoted value as a phrase, and the whole query then searches only the name attributes |
| `incategory:Name` or `incategory:"Two words"` | The page must be in that category |
| `hastemplate:Name` | The page must transclude that page. A name without namespace is in the Template namespace, and `hastemplate::Name` names a page in the main namespace |
| `linksto:Title` | The page must link to that page, directly or through a template |
| `subpageof:Help:Title` | The page must be a subpage of that page: its `title_key` starts with the title in lower case and a slash. A namespace in the title limits the search to that namespace |
| `inlanguage:en` | The page language must have that code |
| `contentmodel:wikitext` | The page must have that content model, such as `css`, `json` or `text` |
| `-incategory:`, `-hastemplate:`, `-linksto:`, `-inlanguage:`, `-contentmodel:` | The page must not match the keyword |
| `prefix:Help:Sea` | Must come last. Everything after `prefix:` is a title prefix, matched in lower case against `title_key`, and a namespace in it limits the search to that namespace |

The keywords from `incategory:` to `-contentmodel:` in this table are removed from the text and become filters, and when a query has several of them, all must match. Values that name pages are read as MediaWiki reads titles, so localized namespace names, aliases and underscores work, and Meilisearch compares the values without regard to letter case. Each keyword takes one value: CirrusSearch's alternatives such as `incategory:A|B` match nothing.

Keywords the parser does not handle, such as `insource:`, `morelike:` or `deepcat:`, stay in the query text and are searched as plain words. So do `-intitle:` and `-subpageof:`, which work like any `-word`. "Did you mean" keeps the namespace prefix, the filter keywords and `prefix:` of the original query as typed, but not `intitle:`, so the suggestion searches all attributes.

## How edits reach the index

`includes/Hooks/IndexHooks.php` reacts to these hooks. "Queues" means it pushes a `meiliSearchUpdate` job for the page. Redirect targets are queued only when they are in the redirect's namespace, because only then is the redirect's name part of their document.

| Hook | What happens |
|---|---|
| `LinksUpdateComplete` | Runs after every edit and again for each page that uses an edited template. Indexes the page from the parser output LinksUpdate already has, after the response is sent. A redirect loses its documents, and its target is queued. Pages the edit added links to or removed links from get their new `links` count in a partial update that never creates documents |
| `PageSaveComplete` | When the previous revision was a redirect, queues its old target, which then drops the redirect's name. Null edits are ignored |
| `PageDeleteComplete` | Removes the page's documents after the response is sent. If the page was a redirect, queues its target |
| `PageMoveComplete` | Queues the moved page, and its target when the moved page is a redirect |
| `UploadComplete` | Queues the file page, because a new file version changes `file_text` |

`LinksUpdateComplete` also checks whether Sync has work and queues a `meiliSearchSync` job if so, as searches and the status report do. [From the job queue](operations.md#from-the-job-queue) describes when.

`includes/Indexer.php` writes to the indexes that the cached state names. Before the first build starts it writes nothing, because that build indexes every page. Once a build has started it writes to the active indexes, and during a build to the `_next` indexes as well, so no edit is lost by the swap.

For each page it replaces the page document, then deletes all of the page's section documents and adds the new ones, because a page can lose sections. A page that is gone or is a redirect loses its documents. Live writes do not wait for Meilisearch to process the task.

A live update falls back to a job when the parser output has no HTML, when building or sending the documents throws, or when the documents cannot be built. `includes/Job/UpdateJob.php` renders the page itself and writes the documents. It fails when the documents cannot be built or Meilisearch fails, so the job queue's retry rules apply, and duplicate jobs for one page are merged.

A write that Meilisearch accepts and later fails is not retried by a job. The hourly reconcile of [Sync](operations.md#hourly-reconcile) repairs such pages when their latest revision is newer than their document. When `$wgMeiliSearchFallback` is `true`, MediaWiki's own search update also keeps the database search index current.

## Extension points

### The `MeiliSearchNameVariants` hook

`LanguageProfile::nameVariants()` runs this hook for every name of a page while building documents: the title, the display title when it differs, and each redirect in the same namespace. It runs for live updates, jobs and Sync, so a handler should be fast and should depend only on the name.

| Parameter | Type | Content |
|---|---|---|
| `$name` | `string` | One name of the page, without namespace |
| `&$fields` | `array` | The lists `name_variants`, `name_chars`, `name_latin` and `name_initials`, already filled by the extension. Change or append to them |

All four lists are searched by completion and full text. Forms added to `name_variants` also become `name_keys`, so Enter finds the page by them. Forms added to `name_latin` become keys only for names with two or more Han characters, and other keys in `$fields` are ignored.

This handler in `LocalSettings.php` adds a Latin transliteration of every name, using PHP's `intl` extension, which the extension already needs:

```php
$wgHooks['MeiliSearchNameVariants'][] = static function ( string $name, array &$fields ): void {
	$latin = transliterator_transliterate( 'Any-Latin; Latin-ASCII', $name );
	if ( is_string( $latin ) && $latin !== $name ) {
		$fields['name_variants'][] = $latin;
	}
};
```

An extension registers it in `extension.json` with `"Hooks": { "MeiliSearchNameVariants": "<handler>" }` and a method `onMeiliSearchNameVariants( string $name, array &$fields )`. The list of registered handlers is part of the schema hash, so adding or removing one makes the next Sync run rebuild. A change inside an existing handler does not change the hash, so run `MeiliSearch:Sync --rebuild` after one.

### `$wgMeiliSearchSettings`

This setting is merged over the computed settings of the pages index with `array_replace`. Each top-level key replaces the computed value whole, and the sections index is not affected. It is part of the schema hash, so changing it makes the next Sync run rebuild in the background.

```php
$wgMeiliSearchSettings = [
	'synonyms' => [ 'car' => [ 'automobile' ], 'automobile' => [ 'car' ] ],
	'stopWords' => [ 'the', 'a' ],
];
```

Keys the extension does not set for the pages index, such as `synonyms`, `stopWords` or `proximityPrecision`, do not conflict with it. A replacement for `searchableAttributes`, `displayedAttributes`, `filterableAttributes`, `sortableAttributes` or `pagination` must keep what the extension relies on: it searches the name attributes on their own and, with stemming, `name_stems` on its own, filters on `id`, `namespace`, `category`, `templates`, `outgoing_links`, `language`, `content_model`, `name_keys`, `name_loose_keys` and `title_key`, sorts on `touched` and `created`, reads the returned fields listed above, and assumes 1,000 hits for date sorts. A replacement for `rankingRules`, `typoTolerance` or `localizedAttributes` drops the extension's choices described under [Ranking](#ranking).
