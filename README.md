# MeiliSearch

A [Meilisearch](https://www.meilisearch.com) search backend for MediaWiki 1.47. One small server process gives every search box, results page and search API on the wiki fast, typo-tolerant, language-aware search.

The extension knows nothing about any particular wiki. Everything it indexes comes from data every wiki already has (titles, redirects, display titles, headings, categories, page text and the text of uploaded files), and every site-specific choice is a setting. It replaces MediaWiki's built-in database search and needs neither Elasticsearch nor Java.

[中文说明](README.zh-CN.md)

## What readers get

| Surface | Behaviour |
|---|---|
| Search box suggestions in every skin, and link dialogs in VisualEditor and WikiEditor | Matches any word of a title, redirect or display title as you type, with typo tolerance. When a redirect matched, the suggestion is the redirect, so skins show "redirected from". Language variants (for example traditional and simplified Chinese) and, on Chinese wikis, pinyin and pinyin initials work in one request |
| Enter in the search box | Goes straight to the page when the text names exactly one page after ignoring case, character width, spaces, punctuation, script variant and the accents of Latin letters (`miguel bose` finds "Miguel Bosé"). Otherwise goes to a section when the text is its heading, or the code its heading starts with (`7-4` for a heading "7-4 Night crossing"), on exactly one page. Otherwise shows results. Without a namespace prefix, only content namespaces count |
| Special:Search | One ranked list. Each result says why it matched, "(redirect from X)" or "(section Y)" with a link to that section, and the snippet comes from the matching section. Page names in other word forms count too (`overdosing` finds "Overdose"). Sorting by last edit or creation date (`sort=` on Special:Search, `srsort=` in the API: `last_edit_desc`, `last_edit_asc`, `create_timestamp_desc`, `create_timestamp_asc`). "Did you mean" with the misspelled words corrected when results matched only through a typo. When nothing matched, the results for the best matching page name, with a note that the query as typed found nothing |
| Search syntax | `"exact phrase"`, `-exclude`, `intitle:`, `prefix:`, namespace prefixes such as `Help:`, `all:`, and the filters `incategory:`, `hastemplate:`, `linksto:`, `subpageof:`, `inlanguage:` and `contentmodel:`, which combine with each other and, except `subpageof:`, can be negated with `-` |
| APIs | `list=search` (every `srwhat` value except `title`), `opensearch`, `list=prefixsearch`, and the REST endpoints `search/title` and `search/page` |

A page with a name of exactly the query, compared the way Enter compares names, comes first. Other pages are ranked by how many of the query's words they match, how close together, and where: names before headings, the opening paragraph, categories, body text and auxiliary text such as tables and captions. A word of 4 to 8 letters may have one typo and a longer word two, but digits must match exactly. Among equally good matches, pages in categories you rank higher win (`$wgMeiliSearchCategoryRanks`), and disambiguation pages marked with [Disambiguator](https://www.mediawiki.org/wiki/Extension:Disambiguator)'s `__DISAMBIG__` come last. When that still leaves a tie, the page more pages link to comes first, so of the titles that start with what a reader typed, the most linked one is suggested first.

## What editors get

- Edits are searchable within seconds. Pages are indexed from the render MediaWiki already made when the edit was saved, and template changes reach every page that uses them.
- `Special:SearchMisses` lists the most frequent searches that found nothing in the last 7, 30 or 90 days, with one click to see the current results and one click to create the page or a redirect. It needs the `meilisearch-misses` right, which autoconfirmed users have by default. Sysops can also dismiss entries (`meilisearch-dismiss-misses`).
- MediaWiki's own conventions control what is indexed: redirects from the same namespace are aliases, elements with the class `navigation-not-searchable` are left out, and tables and elements with the class `searchaux` count as auxiliary text.

## What operators get

- No manual index management and no cron entry needed. Sync creates the indexes, builds them, rebuilds them in the background when settings or the extension change, swaps the new index in without a search outage, and repairs drift. It runs from MediaWiki's job queue in 20-second jobs when searches, edits or the status page find work for it. On large wikis, `maintenance/run.php MeiliSearch:Sync` from cron does the same in runs of about 4 minutes. Every run stops early when the host runs low on memory, and the next run continues. One case needs a manual step: when a build fails for more than a few pages, Sync stops retrying it and `Special:SearchStatus` says so. Fix the cause, then run `MeiliSearch:Sync --rebuild` ([docs/operations.md](docs/operations.md#failed-build-guard)).
- `Special:SearchStatus` and `api.php?action=query&meta=meilisearchstatus` show whether search is healthy and why not: server version and latency, build progress, document counts against page counts, the last sync and the last error.
- When Meilisearch is down or slow, searches are answered by the database search MediaWiki would use without this extension. A circuit breaker stops trying for 30 seconds when the server cannot be reached or fails, or after 3 of its requests time out within 30 seconds, so a broken server does not slow every search down while one late answer from a busy server does not switch searches off. Every search answered by either backend carries the header `X-Search-Backend: meilisearch` or `X-Search-Backend: database`, and every fallback is logged to the `MeiliSearch` log channel.
- `maintenance/run.php MeiliSearch:EvaluateSearch --file=queries.tsv` scores suggestions, full text and Enter against a list of queries and the pages they should find, so the effect of a settings change can be measured.

[docs/operations.md](docs/operations.md) covers running it in production. [docs/how-it-works.md](docs/how-it-works.md) explains the indexes, ranking and extension points.

## Requirements

| Component | Supported |
|---|---|
| MediaWiki | 1.47 (LTS), tested in CI |
| PHP | 8.3 or later, as MediaWiki 1.47 requires |
| Readers' browsers | Any that MediaWiki 1.47 supports, because the extension adds no JavaScript or CSS. CI searches in Chrome 96 and Firefox 95, the oldest of Baseline 2021, and in the newest Chrome and Firefox |
| Meilisearch | 1.56 or later. CI tests 1.56 and the newest release |
| Composer | To install the dependencies, [`overtrue/pinyin`](https://packagist.org/packages/overtrue/pinyin) and [`wamania/php-stemmer`](https://packagist.org/packages/wamania/php-stemmer) |
| APCu | The PHP extension, strongly recommended. The circuit breaker and the cached index state live in it. Without it, while the server hangs every search waits for request timeouts of up to 2 seconds each |
| A job runner | MediaWiki's job queue runs Sync, and the index updates after page moves, uploads and redirect changes. By default it runs a job after each page view, so nothing needs to be set up |
| A scheduler, optional | cron, a systemd timer or similar, to run the Sync script every few minutes. Recommended for wikis with more than 10,000 pages |

The wiki's web servers and maintenance hosts must reach Meilisearch over HTTP. Browsers never talk to Meilisearch.

## Install

1. Run Meilisearch with a master key. With Docker, for example:

   ```sh
   docker run -d --name meilisearch --restart unless-stopped \
     -p 127.0.0.1:7700:7700 -v meili_data:/meili_data \
     -e MEILI_ENV=production -e MEILI_MASTER_KEY="$MEILI_MASTER_KEY" \
     getmeili/meilisearch:v1.56
   ```

   Any other way of running Meilisearch works too. See [the Meilisearch documentation](https://www.meilisearch.com/docs).

2. Create a key for the wiki that can do only what the extension needs, so the master key stays out of `LocalSettings.php`:

   ```sh
   curl -X POST 'http://127.0.0.1:7700/keys' \
     -H "Authorization: Bearer $MEILI_MASTER_KEY" -H 'Content-Type: application/json' \
     --data-binary '{
       "description": "MediaWiki",
       "actions": ["search", "documents.add", "documents.get", "documents.delete",
         "indexes.create", "indexes.get", "indexes.delete", "indexes.swap", "indexes.compact",
         "settings.update", "tasks.get", "stats.get", "version"],
       "indexes": ["*"],
       "expiresAt": null
     }'
   ```

   The `key` field of the response is the wiki's key. The key must cover all indexes (`["*"]`), because Meilisearch does not let a key limited to some indexes read the server version or see the tasks that swap indexes. The end-to-end tests run with exactly this key.

3. Put the extension in `extensions/MeiliSearch` and install its dependencies:

   ```sh
   cd extensions
   git clone https://github.com/Laoweek/mediawiki-extensions-MeiliSearch.git MeiliSearch
   cd MeiliSearch && composer install --no-dev
   ```

   If your wiki merges extension dependencies through `composer.local.json` (see [Composer on mediawiki.org](https://www.mediawiki.org/wiki/Composer)), run `composer update --no-dev` in the MediaWiki directory instead.

4. Add to `LocalSettings.php`:

   ```php
   wfLoadExtension( 'MeiliSearch' );
   $wgSearchType = MediaWiki\Extension\MeiliSearch\MeiliSearchEngine::class;
   $wgMeiliSearchUrl = 'http://127.0.0.1:7700';
   $wgMeiliSearchApiKey = 'the key from step 2';
   ```

   Keep the key out of anything public, as you do with `$wgSecretKey`. If you read it from an environment variable instead, make sure that variable is set for the web server (PHP-FPM clears the environment by default) and for maintenance scripts, including those that cron runs.

5. Build the index. The first search or edit queues a Sync job, and the job queue builds the index from there. To see it work, or to build it at once, run the Sync script by hand:

   ```sh
   php maintenance/run.php MeiliSearch:Sync
   ```

6. Optionally, run the Sync script from cron. It is recommended for wikis with more than 10,000 pages, and for wikis whose job queue runs only from cron anyway (`$wgJobRunRate = 0`). Add it to the crontab of the user that runs maintenance scripts:

   ```
   */5 * * * * php /path/to/mediawiki/maintenance/run.php MeiliSearch:Sync
   ```

Until the first build finishes, searches use the database search, or say that search is unavailable when `$wgMeiliSearchFallback` is off. `Special:SearchStatus` shows the progress. On a large wiki the first build takes several runs. [docs/operations.md](docs/operations.md#sync) explains how jobs and cron share the work.

## Settings

| Setting | Default | Purpose |
|---|---|---|
| `$wgMeiliSearchUrl` | `http://meilisearch:7700` | Server address |
| `$wgMeiliSearchApiKey` | `null` | Key the wiki's servers use for searches and writes. Never sent to browsers. `null` for a server without a master key |
| `$wgMeiliSearchIndexPrefix` | `$wgDBname`, followed by `_` and `$wgDBprefix` when set | Prefix of this wiki's index names, so several wikis can share one server. Characters other than ASCII letters, digits, `_` and `-` become `_` |
| `$wgMeiliSearchExcludeSelectors` | `[]` | Extra elements to leave out of the index, for example `[ '.navbox' ]`. Tag names, classes, IDs, combinations such as `div.navbox`, and descendants separated by spaces. Sync stops with an error that names any other selector |
| `$wgMeiliSearchCategoryRanks` | `[]` | Category name (without namespace) to rank, 0 to 9. A page takes its highest rank, 1 when no category matches, and 0 when it is a disambiguation page (Disambiguator's `__DISAMBIG__`) |
| `$wgMeiliSearchDescriptionProperty` | `null` | Page property shown as the description in suggestions and REST results when no other extension provides one, for example `description` |
| `$wgMeiliSearchSettings` | `[]` | Meilisearch settings for the pages index, for example `synonyms` or `stopWords`. Each top-level key replaces the computed value of that key. The sections index, which supplies snippets, keeps its computed settings |
| `$wgMeiliSearchStemming` | `true` | In full-text search, also find pages whose names hold the query's words in another form, so `overdosing` finds "Overdose". For Catalan, Danish, Dutch, English, Finnish, French, German, Italian, Norwegian, Portuguese, Romanian, Russian, Spanish and Swedish. A match through another form counts 70% of the same match by the words as written |
| `$wgMeiliSearchFallback` | `true` | Keep the database search index current and use it while Meilisearch is unavailable |
| `$wgMeiliSearchRecordMisses` | `true` | Record searches that found nothing, for `Special:SearchMisses` |
| `$wgMeiliSearchSyncJobs` | `true` | Run Sync from the job queue when it has work, so the wiki needs no cron entry. Searches, edits and the status page check for work at most every 10 seconds per web server. Set it to `false` to leave Sync to cron |

Changing a setting that affects the index (`ExcludeSelectors`, `CategoryRanks`, `Settings`, `Stemming` or the content language) makes the next Sync run build a new index in the background and swap it in when done. So do other inputs of the index, such as `MediaWiki:Search-ignored-headings` or a new MediaWiki release ([docs/operations.md](docs/operations.md#when-a-full-build-starts)). Searches keep using the old index until then.

An example for a wiki with navigation boxes, ranked categories and a synonym:

```php
$wgMeiliSearchExcludeSelectors = [ '.navbox' ];
$wgMeiliSearchCategoryRanks = [ 'Featured articles' => 5, 'Stubs' => 0 ];
$wgMeiliSearchSettings = [ 'synonyms' => [ 'nyc' => [ 'new york' ] ] ];
```

## Languages

The content language sets the Meilisearch locale, so Chinese, Japanese, Korean and Thai text is segmented correctly and short strings are never guessed as the wrong language. Names are indexed in every variant of the language family (for example all Chinese script variants, also on a `zh-cn` wiki), and names with Chinese characters, kana or Hangul are also indexed character by character, so any part of a name finds the page. Chinese wikis get pinyin and pinyin initials for every name. Other extensions can add name forms, such as romanizations, with the `MeiliSearchNameVariants` hook ([docs/how-it-works.md](docs/how-it-works.md)). In full-text search, wikis in the 14 languages that `wamania/php-stemmer` covers also find names by other forms of their words (`$wgMeiliSearchStemming`).

Interface messages are available in English and simplified Chinese.

## Limits

- Keywords other than those listed under Search syntax, such as `insource:`, `morelike:` or `deepcat:`, are searched as plain words. Regular expression search is not available.
- Each keyword takes one value. Alternatives separated by `|`, such as CirrusSearch's `incategory:A|B`, match nothing.
- `intitle:` makes the whole query search page names only, not just its own value as in CirrusSearch. `prefix:` must come last.
- Special:Search pages through at most 1,000 results per query.
- Each wiki searches only its own pages. There is no search across wikis.

## Updating

Pull the latest `main`, run `composer update --no-dev` in the extension directory (or in the MediaWiki directory when you use the merge plugin), and Sync runs from the job queue or cron as usual. When an update changes what is indexed, Sync rebuilds the index in the background and swaps it in. Nothing else is needed. There are no versions or releases: wikis run the latest `main`, and every commit there passed CI.

To remove the extension, delete the `wfLoadExtension` and `$wgSearchType` lines and the cron entry if you added one, then delete this wiki's indexes from Meilisearch: `<prefix>_pages`, `<prefix>_sections`, `<prefix>_meta` and `<prefix>_misses`, and `<prefix>_pages_next` and `<prefix>_sections_next` if they exist. Other wikis on the same server may use a prefix that starts the same way, so delete these names exactly. If `$wgMeiliSearchFallback` was off, run `php maintenance/run.php rebuildtextindex` afterwards, because the database search index was not kept up to date.

## Contributing

Bug reports with the search text, what you expected and the output of `MeiliSearch:Sync --status` are the most useful thing you can send. [CONTRIBUTING.md](CONTRIBUTING.md) explains the layout and the checks, and [SECURITY.md](SECURITY.md) how to report a vulnerability.

## License

MIT, see [LICENSE](LICENSE), except the benchmark's query sets in `dev/bench/queries/` and `dev/corpus/simplewiki/include.txt`, which hold Wikipedia text under CC BY-SA 4.0 and DBpedia-Entity data under MIT, see [dev/bench/queries/LICENSE.md](dev/bench/queries/LICENSE.md). This extension is not affiliated with Meilisearch or the Wikimedia Foundation.
