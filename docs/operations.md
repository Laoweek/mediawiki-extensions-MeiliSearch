# Operating MeiliSearch

This page is for people who run a wiki with the MeiliSearch extension. It covers the `MeiliSearch:Sync` script, index names, health checks, the fallback, recorded misses, backups, measuring search quality and troubleshooting. Installation and settings are in the [README](../README.md), and the index contents and ranking are in [How it works](how-it-works.md).

## Sync

`maintenance/run.php MeiliSearch:Sync` is the only part of the extension that creates, builds, swaps and repairs the indexes. Edits reach a finished index without it, but a new wiki, a changed setting and a lost update all wait for the next Sync run. Each run works within a time and memory budget and saves its progress after every step, so the next run continues where a stopped or killed run left off.

### One run

```mermaid
flowchart TD
    lock{"Lock for this index prefix free?"}
    quit["Print a message, exit with status 0"]
    prepare["Create the meta and misses indexes if missing, read the state"]
    need{"Full build needed or running?"}
    tidy["Delete leftover _next indexes"]
    budget{"Time and memory left?"}
    pause["Save progress"]
    left{"Pages left?"}
    batch["Index the next 50 pages into the _next indexes"]
    guard{"Too many pages failed?"}
    abandon["Delete the _next indexes, record the error"]
    swap["Swap the _next indexes in, delete the old ones, queue compaction"]
    reconcile["Reconcile with the wiki, at most once an hour"]
    prune["Delete recorded misses older than 90 days"]
    save["Save the time of the run"]

    lock -->|no| quit
    lock -->|yes| prepare --> need
    need -->|no| tidy --> reconcile
    need -->|yes| budget
    budget -->|no| pause --> save
    budget -->|yes| left
    left -->|yes| batch --> budget
    left -->|no| guard
    guard -->|yes| abandon --> save
    guard -->|no| swap --> reconcile
    reconcile --> prune --> save
```

If a step throws, the run stores the message as the last error, releases the lock, prints `Sync failed: <message>` and exits with status 1. A run that pauses or abandons a build saves the time of the run, skips reconcile and pruning, and exits with status 0. When the state says the indexes are complete but `<prefix>_pages` or `<prefix>_sections` is gone, the run marks them not ready and starts a full build, or continues the one that runs. If the current schema is one the failed-build guard abandoned, no build starts until Sync runs with `--rebuild`.

### Options

| Option | Default | Effect |
|---|---|---|
| `--rebuild` | off | Starts a new full build even when the schema has not changed, restarts a running build, and starts a build for a schema the failed-build guard abandoned. That build is still abandoned if too many pages fail |
| `--status` | off | Prints the index prefix, whether the indexes are ready, the active and expected schema, build progress, last sync, last reconcile and last error, then exits. Takes no lock and changes nothing in Meilisearch |
| `--max-seconds` | `240` | Starts no new batch once the seconds used plus the slowest batch so far would exceed this |
| `--min-free-mb` | `400` | Starts no new batch while the host has less available memory than this, read from `MemAvailable` in `/proc/meminfo`. In a virtual machine whose memory balloon returns memory on demand (virtio deflate-on-OOM), the ballooned memory counts as available. Ignored where that file does not exist |

A run also starts no new batch once its own PHP process uses more than 512 MB. The budget decides only whether the next batch starts, so a run can last longer than `--max-seconds`. It does not cut short its waits for server caches (up to 31 seconds each), for Meilisearch tasks (up to 120 seconds each) or the comparison step of a reconcile.

### Locking

Each run takes the named lock `meilisearch-sync-<prefix>` on the primary database without waiting for it. A second run for the same wiki prints "Another sync of this wiki is running, so this one exits." and exits with status 0. Wikis with different index prefixes have different locks and can sync at the same time.

### When a full build starts

Sync compares the schema hash stored with the active indexes against the hash of the current code and settings (`includes/Schema.php`). The hash covers the settings of the pages and sections indexes (including `$wgMeiliSearchSettings` and the Meilisearch locale), `DocumentBuilder::VERSION`, `$wgMeiliSearchExcludeSelectors`, `$wgMeiliSearchCategoryRanks`, `$wgLanguageCode`, `$wgDisableLangConversion`, `$wgDisableTitleConversion`, the registered `MeiliSearchNameVariants` handlers, the `MediaWiki:Search-ignored-headings` message, the MediaWiki release (such as 1.43) and, on Chinese wikis, the `overtrue/pinyin` version. A full build starts when `--rebuild` is given, when there are no complete indexes yet, or when the hash differs, and a running build starts over when the hash changes during it.

A change inside the code of a `MeiliSearchNameVariants` handler does not change the hash. After one, run Sync once with `--rebuild`.

### Background build and swap

Searches keep using the active indexes for the whole build. On a wiki without complete indexes, searches use the fallback until the swap. A build goes through these steps:

1. Sync creates empty `<prefix>_pages_next` and `<prefix>_sections_next` indexes with the new settings, makes sure the active indexes exist, counts the non-redirect pages and saves the build in the state.
2. It waits until 31 seconds after the build started. Web servers cache the state for up to 30 seconds, so after this wait every server writes each edit to both the active and the `_next` indexes, and no edit is lost by the swap.
3. It renders pages in batches of 50 in page ID order, reading from a replica, writes them into the `_next` indexes and saves the last page ID after each batch.
4. When no page is left, it swaps `<prefix>_pages` with `<prefix>_pages_next` and `<prefix>_sections` with `<prefix>_sections_next` in one Meilisearch task. If a killed run had already swapped, Sync notices from the creation time of the pages index and skips the swap.
5. It marks the indexes ready with the new schema and waits another 31 seconds, so no server still writes to the old indexes.
6. It deletes the old indexes, which now have the `_next` names, and queues a compaction of each active index without waiting for it. Compaction rewrites the index files without the free pages that many small writes leave behind, and Sync queues it only after a swap.
7. It clears the time of the last reconcile, so the same run reconciles next if its budget allows and catches edits that raced with the build.

### Hourly reconcile

At most once an hour, when the indexes are ready and no build runs, Sync compares the pages index with the wiki. It reads the page ID and stored revision time of every document and the latest revision time of every non-redirect page. It deletes the documents of pages that are gone or became redirects, updates the link count of every other document whose count changed, then indexes pages that are missing or whose latest revision is newer than their document, in batches of 50 within the budget.

Reconcile repairs edits, new pages and deletions whose live update was lost. Apart from link counts, it does not notice changes that create no revision of the indexed page, such as an edited template or a new redirect to it. A reconcile that pauses for the budget starts its comparison again on the next run.

### Failed-build guard

A page fails when its documents cannot be built, for example when rendering it throws. A finished build is not swapped in when more than 10 pages failed, or more than 2% of the pages processed when that is larger. Sync then deletes the `_next` indexes, stores an error that names the schema and the number of failed pages, and does not retry that schema by itself.

Later runs print "The last build with schema … failed, see the last error. Fix the cause, then run with --rebuild." Find the cause in the `MeiliSearch` log, fix it, and run Sync with `--rebuild`. A failed Meilisearch write is different: it fails the whole run, and the next run retries the same batch.

### Pruning recorded misses

Every run deletes recorded misses older than 90 days, except a run that pauses or abandons a build.

### Cron

```
*/5 * * * * php /path/to/mediawiki/maintenance/run.php MeiliSearch:Sync >> /var/log/mediawiki/meilisearch-sync.log 2>&1
```

Every 5 minutes with the default budget of 240 seconds leaves time between runs, and the lock makes an overlapping run exit at once. Run it as the user that runs your other maintenance scripts. Never put `--rebuild` in cron, because each run would restart the build.

### If cron stops

| Area | Effect |
|---|---|
| Searches | Keep working from the active indexes |
| Edits | Still reach a ready index, after each edit or through jobs |
| Lost updates | Stay lost, because no reconcile runs |
| Changes to the schema | Not applied. Searches use the old index, and the status shows `schema-outdated` |
| A running build | Pauses. Its `_next` indexes keep receiving edits. A wiki without complete indexes stays on the fallback |
| Recorded misses | Are no longer pruned after 90 days |
| Status | Shows `sync-stale` one hour after the last run, when the index is ready |

## Index names

The index prefix is `$wgMeiliSearchIndexPrefix`. When that is `null`, it is `$wgDBname`, followed by `_` and `$wgDBprefix` when the table prefix is not empty. Every character other than ASCII letters, digits, `_` and `-` becomes `_`.

| Index | Holds |
|---|---|
| `<prefix>_pages` | One document per non-redirect page |
| `<prefix>_sections` | One document per section of those pages |
| `<prefix>_meta` | The state document that Sync writes |
| `<prefix>_misses` | Recorded searches that found nothing |
| `<prefix>_pages_next`, `<prefix>_sections_next` | Only during a full build |

Several wikis can share one Meilisearch server as long as their prefixes differ. The Sync lock, the circuit breaker and the cached state are all keyed by the prefix, so wikis never block or trip each other. Prefixes that differ only in replaced characters, such as `wiki.a` and `wiki_a`, name the same indexes, so choose prefixes from letters, digits, `_` and `-`.

## Health

`Special:SearchStatus` shows whether search works and why not. Anyone can open it, and `api.php?action=query&meta=meilisearchstatus&formatversion=2` returns the same data as JSON. Add `msdetailed=1` to the API call for document counts per namespace and the size of each index.

Each web server collects the report at most once every 30 seconds and shows the same report until then, so a burst of visits costs one collection. The `generated` field, "Checked at" on the special page, says when it was collected. Error texts have the API key and credentials in URLs removed. For monitoring, alert when `healthy` is `false`, and read `backend` to see who answers full-text searches: `meilisearch`, `database` or `none`.

| Field | Content |
|---|---|
| `generated` | When the report was collected |
| `healthy` | `true` when `problems` is empty |
| `problems` | Problem codes, see the next table |
| `server` | `reachable`, `version`, `latencyms` of a test search, `error` |
| `breakeropen`, `fallback` | The breaker of the web server that answered, and `$wgMeiliSearchFallback` |
| `index` | `ready`, `expectedschema`, `activeschema`, `build` progress, `lastsync`, `lastreconcile`, `lasterror` |
| `documents` | `wikipages` (non-redirect pages), `pages`, `drift`, `sections`, `misses` |

| Code | Meaning | What to do |
|---|---|---|
| `unreachable` | Asking the server for its version failed: no connection, a timeout, or an HTTP error such as a rejected key | Check that Meilisearch runs, and check `$wgMeiliSearchUrl` and `$wgMeiliSearchApiKey`. The "Server error" row has the message |
| `search-failed` | The index is ready, but an empty test search on `<prefix>_pages` failed | Read the "Server error" row. If the index is gone, the next Sync run rebuilds it |
| `slow` | The test search took more than 500 ms | Check the load on the Meilisearch host. Suggestions give up after 500 ms, and each failure trips the breaker |
| `not-ready` | No complete index exists yet, usually because the first full build has not finished | Let Sync run until the build finishes. If no build is shown, read "Last error" |
| `breaker-open` | A search on this web server failed in the last 30 seconds | Find the failure in the `MeiliSearch` log. The breaker closes by itself |
| `schema-outdated` | The active schema differs from the expected one and no build runs | Run Sync. If "Last error" names a failed build, fix the cause and run Sync with `--rebuild` |
| `drift` | Documents in `<prefix>_pages` differ from non-redirect pages by more than 5 or 0.1% of the pages, whichever is larger | Wait for the hourly reconcile. If it persists, look for failed updates in the log and check that jobs run |
| `sync-stale` | The index is ready, but Sync has not run for more than an hour | Check the cron entry |
| `sync-error` | The last Sync run stored an error | Read "Last error" or `MeiliSearch:Sync --status`. The next run that succeeds clears it, unless a failed build is pending |

## Fallback and the circuit breaker

Meilisearch cannot answer when the breaker is open, the index is not ready, the state cannot be read or the request fails. Each search surface then does this:

| Surface | What answers instead | `X-Search-Backend` |
|---|---|---|
| Full text: Special:Search, `list=search`, REST `search/page` | The database search when `$wgMeiliSearchFallback` is `true`. Otherwise the error "Search is temporarily unavailable. Please try again in a minute." | `database`, or no header when the error is shown |
| Completion: search box, `opensearch`, `list=prefixsearch`, REST `search/title` | MediaWiki's title prefix search on the page table, whatever the setting | `database` |
| Enter | MediaWiki's own near-match rules only. The extension's name and section lookups are skipped | Not set by the lookup |

`$wgMeiliSearchFallback` also decides whether MediaWiki keeps its database search index current on every edit. If it was off and you turn it on, run `php maintenance/run.php rebuildtextindex` once, because that index is out of date.

The circuit breaker trips when a search request to Meilisearch fails, unless Meilisearch rejected the request with an error code starting with `invalid_`, so one malformed query cannot switch searches off. While it is open, searches on that web server skip Meilisearch for 30 seconds, then the next search tries again.

The breaker lives in MediaWiki's local server cache, keyed by the index prefix, so each web server has its own breaker. Writes, Sync and the status page never trip it.

| Limit | Value |
|---|---|
| Connection timeout | 0.5 s |
| Completion and Enter lookups | 0.5 s per request |
| Full-text search, "Did you mean", status test search | 2 s per request |
| Writes to Meilisearch | 10 s per request |
| Sync waiting for a Meilisearch task | 120 s per task |
| Circuit breaker open | 30 s |
| Index state cached on each server | 30 s |

Full-text responses, completion responses and Enter responses that the extension's lookup answered carry `X-Search-Backend: meilisearch` or `X-Search-Backend: database`, except the error response when the fallback is off, which has none. Completion of a query that is only a namespace prefix, or in the Special namespace, always reports `database`, because those go to MediaWiki's own prefix search. A blank query returns no suggestions and no header.

The extension logs to the `MeiliSearch` channel, for example with `$wgDebugLogGroups['MeiliSearch'] = '/var/log/mediawiki/meilisearch.log';`. Each search request logs a fallback once per surface and reason. The reason is `circuit breaker open`, `index not ready` or the error message.

| Level | Message |
|---|---|
| warning | `Meilisearch did not answer a {surface} search: {reason}`, where the surface is `full text` or `completion` |
| warning | `Meilisearch did not answer a go search: {reason}` |
| warning | `Search index update of page {pageId} failed, queued a job instead` |
| warning | `Could not render page {pageId} for the search index` |
| error | `Could not build the search documents of page {pageId}`, with the exception |
| warning | `Could not record a search that found nothing: {message}` |

## Recorded misses

The extension records searches on Special:Search that found nothing, so editors can see which pages or redirects are missing. A search counts when pressing Enter found no page, when the result list was empty, or when the results shown came from a rewritten query. Searches through the API and the search box suggestions are not recorded.

Each miss is one document in the `<prefix>_misses` index on the Meilisearch server, written after the response is sent:

| Field | Content |
|---|---|
| `id` | 16 random hexadecimal characters |
| `time` | Unix time of the request |
| `query` | The search text with runs of whitespace collapsed. When only Enter failed, it is the text as MediaWiki normalizes it into a title, for example with an upper-case first letter |
| `key` | The folded text that groups spellings of the same search |
| `go`, `zero` | Whether Enter found no page, and whether the result list was empty or showed a rewritten query's results |

No user name, user ID, IP address, session or user agent is stored. The extension reads the user agent and the bot flag only to skip bot accounts and user agents containing `bot`, `crawl`, `spider` or `slurp`. The search text is stored as typed or in its title form, so it holds whatever readers type, and texts longer than 100 characters are not recorded.

Sync deletes misses older than 90 days. Dismissing an entry on `Special:SearchMisses` deletes every recorded miss with that key.

| Right | Allows | Granted by default to |
|---|---|---|
| `meilisearch-misses` | Viewing `Special:SearchMisses` | `autoconfirmed`, `sysop` |
| `meilisearch-dismiss-misses` | Dismissing entries | `sysop` |

To stop recording, set `$wgMeiliSearchRecordMisses = false;`. Records already made stay until Sync prunes them or someone dismisses them, and the special page lists them with a notice. To delete all of them at once, delete the `<prefix>_misses` index in Meilisearch, and the next Sync run creates it empty.

## Backups, upgrades and moving servers

Everything in `<prefix>_pages` and `<prefix>_sections` is built from the wiki: page rows, revisions, redirects, parser output and file text. `<prefix>_meta` holds only Sync's bookkeeping, so the only data that cannot be rebuilt is the recorded misses. Backing up Meilisearch is therefore optional.

Sync decides what to do from the `<prefix>_meta` document and the schema hash. A server that starts empty has no state, so Sync starts a full build and searches use the fallback until the swap. A server that keeps its data, including after a Meilisearch upgrade in place, needs nothing from the extension.

To move to another server, start it, create the wiki's key there as described in the README, change `$wgMeiliSearchUrl` and `$wgMeiliSearchApiKey`, and run Sync or wait for cron. Searches that reach the new server in the first 30 seconds can fail while web servers still cache the old state, and those trip the breaker and use the fallback. If you copy the data to the new server instead, the next reconcile catches up with the edits made since the copy.

To force a rebuild, run `php maintenance/run.php MeiliSearch:Sync --rebuild` once by hand. That run starts the build and cron continues it, while searches keep using the current indexes until the swap.

## Measuring search quality

`maintenance/run.php MeiliSearch:EvaluateSearch` runs a list of queries against three surfaces and reports how often an acceptable page comes first. Use it before and after a settings change to measure the effect. It refuses to run while the index is not ready, because every search would come from the database.

The input is a tab-separated file with a header row and the columns `query`, `acceptable_targets` and optionally `weight`, which defaults to 1. Separate several acceptable titles with `|`. Rows without targets are skipped and counted, and `tests/e2e/fixtures/en/golden.tsv` is a complete example.

```tsv
query	acceptable_targets	weight
river bridge	River Bridge	3
riverbridge	River Bridge	1
old mill	Old Mill|Old Mill (museum)	1
```

| Surface | How it searches | Results scored |
|---|---|---|
| `completion` | Search box suggestions, as the REST API asks for them | First 10 |
| `fulltext` | Special:Search, including the results of a rewritten query | First 10 |
| `go` | Enter, through MediaWiki's near-match lookup, only for text that can be a title | The one page found |

Completion and full text search the namespaces that `$wgNamespacesToBeSearchedDefault` selects. Both results and targets are compared after following one redirect, and a target with a section link counts as its page. Top-1 is the share of queries whose first result is acceptable, and top-3 the share with an acceptable result in the first three.

The weighted scores divide the weight of the queries that succeed by the total weight, so frequent queries can count more. The report lists, per surface, the queries whose first result is not acceptable, heaviest first, with the first three results. It also counts searches the database answered, because those scores do not measure Meilisearch.

```sh
php maintenance/run.php MeiliSearch:EvaluateSearch --file=queries.tsv --min-top1=fulltext:0.85 --min-top1=go:0.9
```

`--json` prints the report as JSON instead of a table. `--min-top1=<surface>:<share>` can be repeated and makes the script exit with status 1 when that surface's unweighted top-1 is below the share, which suits CI.

## Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Searches carry `X-Search-Backend: database`, the log says `index not ready` | The first full build has not finished, or was abandoned | Run Sync until `Special:SearchStatus` shows the index searchable. Read "Last error" if no build runs |
| The log says `circuit breaker open` | An earlier search failed on this server | Find the earlier log entry with a different reason, which names the failure |
| Special:Search shows "Search is temporarily unavailable" | Meilisearch cannot answer and `$wgMeiliSearchFallback` is `false` | Fix the server, or turn the fallback on and run `rebuildtextindex` |
| `unreachable` with HTTP 401 or 403 in "Server error" | The key is missing or wrong | Create the key as the README shows and set `$wgMeiliSearchApiKey` |
| Sync prints "Another sync of this wiki is running" every time | A run still holds the lock | Normal while a long run works. Otherwise find and stop the stuck process |
| Sync prints "The last build with schema … failed" | The failed-build guard abandoned the build | Read the log for `Could not build` or `Could not render`, fix the cause, run Sync with `--rebuild` |
| Sync fails with `Unsupported selector` | `$wgMeiliSearchExcludeSelectors` has a selector the extension cannot read. Sync starts no build until it is fixed | Use tag names, `.class`, `#id`, combinations such as `div.navbox` and spaces between ancestor and descendant |
| `Sync failed: Meilisearch task … still … after 120 s` | Meilisearch is busy with earlier tasks | Let the next run continue. It retries the same batch |
| Sync pauses with "the host has only … MB of memory available" | Less memory available than `--min-free-mb` | Free memory, or lower `--min-free-mb` if the host can spare it |
| `drift` stays, the log has `queued a job instead` | Live updates fail and the jobs do not run | Check that MediaWiki's job queue runs and that Meilisearch accepts writes |
| A page's indexed text is out of date after a template change | Its re-render has not run yet, or its update was lost and reconcile does not see template changes | Check that the job queue runs. Edit the page, or run Sync with `--rebuild` |
| `Special:SearchMisses` says the search server is not available | Meilisearch cannot be reached | Fix the server, see `Special:SearchStatus` |
