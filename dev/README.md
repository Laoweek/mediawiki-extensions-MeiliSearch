# Dev wikis

Two local MediaWiki 1.43 wikis with samples of Wikipedia and this extension, to measure search quality and speed of different engines on the same pages. Nothing here is part of the extension or its releases.

| Service | Address | Content |
|---|---|---|
| `wiki-en` | http://127.0.0.1:8090 | Articles from Simple English Wikipedia |
| `wiki-zh` | http://127.0.0.1:8091 | Articles from Chinese Wikipedia, with variant conversion |
| `meilisearch` | http://127.0.0.1:7710 | Meilisearch 1.57.0, with the indexes of both wikis |
| `db` | Inside the compose network | MariaDB 11.4, one database per wiki |

Every password and key is a fixed development default and no secret: the wikis' `Admin` user has the password `dev-admin-password-not-a-secret`, and the Meilisearch master key is `dev-master-key-not-a-secret`. The environment variables `DEV_DB_ROOT_PASSWORD` and `DEV_MEILI_MASTER_KEY` override the database and Meilisearch ones.

## Load a wiki

Needs Docker with Compose, curl, jq and uv, and the extension's `vendor/`, which `tests/e2e/run.sh` installs. Without it, Sync on the Chinese wiki fails on every page with a Chinese name. Run from the repository root.

```sh
dev/corpus/fetch.sh simplewiki
uv run --no-project python -I dev/corpus/select.py simplewiki --top 10000 --random 6000
dev/corpus/load.sh en
```

`fetch.sh` downloads the pinned dump of 2026-11-01 into `dev/data/`, which git ignores, and checks its sha1. `select.py` picks the articles with the most incoming links (`--top`), other articles at random (`--random`), and every title in `dev/corpus/<wiki>/include.txt`, and adds their redirects, categories, templates and modules. `load.sh` starts the containers, installs the wiki, imports the pages and renders them with `dev/mediawiki/RenderPages.php` in parallel (`RENDER_SHARDS`, default 6), which fills the link tables and the parser cache. Then it runs `MeiliSearch:Sync` until the index is ready, and with `--second-build` once more with `--rebuild`, to time a rebuild. It prints how long each step took. The render pass exists because Sync reads renders from the parser cache but never writes them, so without it every Sync build renders every page again in one process.

For the Chinese wiki, use `zhwiki` and `zh`, and add `--also-prefix MediaWiki:Conversiontable` to `select.py` so the wiki gets Wikipedia's local conversion rules. Its dump is 3.6 GB.

```sh
dev/corpus/fetch.sh zhwiki
uv run --no-project python -I dev/corpus/select.py zhwiki --top 1500 --random 2500 --also-prefix MediaWiki:Conversiontable
dev/corpus/load.sh zh
```

Loads of about this size took these times on a 6-CPU Docker VM that other work shared, so take the times as rough.

| | wiki-en | wiki-zh |
|---|---|---|
| Articles | 18,310 | 4,000 |
| All pages, with redirects, categories, templates and modules | 98,546 | 66,113 |
| Pages that Sync indexes | 66,335 | 44,521 |
| Import | 4 min | 4 min |
| Render, 6 processes | 54 min | 109 min |
| Sync, first build | 39 min | 65 min |

Sync finds almost every render in the parser cache, but not those of module pages, which never get there. It waits for Meilisearch after each batch of 50 pages, so it slows down as the index grows.

`select.py` finds the templates and modules that pages use with regular expressions, so a few are missing and some pages show "Script error". Modules that read Wikidata always fail, because the wikis have no Wikibase. `load.sh` prints the number of pages with script errors and the most used missing pages. So that the index holds what a real Wikipedia page shows, `LocalSettings.dev.php` leaves script errors and the names and alt texts of the missing files out of it.

## Compare engines

Every request takes the parameter `searchengine`. Without it, the extension answers. With `searchengine=database`, the request runs as on a wiki without the extension and MediaWiki's own database search answers. The header `X-Search-Backend` names the engine that answered.

```sh
curl -sD - -o /dev/null 'http://127.0.0.1:8090/api.php?action=query&list=search&srsearch=moon'
curl -sD - -o /dev/null 'http://127.0.0.1:8090/api.php?action=query&list=search&srsearch=moon&searchengine=database&srwhat=text'
```

On the database search, `list=search` without `srwhat=text` searches only titles, an old default of MediaWiki's API, so add it when comparing full text.

`dev/mediawiki/LocalSettings.dev.php` sets this up, and has a marked place for CirrusSearch.

## CirrusSearch

A third wiki searches wiki-en's pages with CirrusSearch, as Wikipedia does. It is a compose project of its own, `dev/cirrus/compose.yaml`, so it never recreates the services above.

| Service | Address | Content |
|---|---|---|
| `wiki-en-cirrus` | http://127.0.0.1:8092 | wiki-en's database and renders, with CirrusSearch and Elastica REL1_43 instead of this extension |
| `elasticsearch` | http://127.0.0.1:9201 | Elasticsearch 7.10.2 OSS, 2 GB heap, with `analysis-icu` and Wikimedia's `extra`, `extra-analysis-textify` and `extra-analysis-homoglyph` |

CirrusSearch REL1_43 supports only Elasticsearch 7.10, and it finds Wikimedia's plugins by their Elasticsearch names, which their OpenSearch builds do not have. Once wiki-en is loaded, build the indexes:

```sh
dev/cirrus/load.sh
```

`load.sh` starts both services and waits until wiki-en's index is ready and no Sync runs. Then it creates the indexes from scratch, indexes every page in the two passes of CirrusSearch's README, first the text and then the links, in 4 processes (`INDEX_PROCESSES`), and builds the index of the completion suggester. It prints how long each step took, the size of the indexes, the memory of Elasticsearch and the results of a few searches. Run it again after wiki-en's pages change.

wiki-en-cirrus only reads wiki-en's database: CirrusSearch writes to Elasticsearch directly, and the wiki's jobs stay in the process that creates them. So never run `update.php` or `runJobs` on it. Unlike the Meilisearch index, CirrusSearch also indexes the script errors and names of missing files that `LocalSettings.dev.php` leaves out, and unlike Wikipedia's CirrusSearch, it ranks without page views. `docker compose -f dev/cirrus/compose.yaml down -v` deletes both services and the indexes.

## Work on the extension

The wikis load the extension from the repository root, read-only, so maintenance scripts use a change to its code at once and web requests within a minute, when PHP's opcache checks the files again. A change to what is indexed makes the next Sync rebuild the index:

```sh
docker compose -f dev/compose.yaml exec -u www-data wiki-en php maintenance/run.php MeiliSearch:Sync
```

To run the wikis on another checkout, such as a git worktree, set `MEILISEARCH_EXT_DIR` to its absolute path when you start them. The checkout needs `vendor/`, which `tests/e2e/run.sh` installs.

```sh
MEILISEARCH_EXT_DIR=/path/to/worktree docker compose -f dev/compose.yaml up -d
```

To measure two versions side by side, `dev/compose.next.yaml` adds `wiki-en-next` on `127.0.0.1:8093` and `wiki-zh-next` on `127.0.0.1:8094`. They run the checkout in `MEILISEARCH_NEXT_EXT_DIR` on the same databases, with their own Meilisearch indexes. Give each the LocalSettings.php of its wiki plus another `$wgMeiliSearchIndexPrefix`, `$wgMeiliSearchSyncJobs = false` and `$wgInvalidateCacheOnLocalSettingsChange = false`, so it reuses the cached renders, then run Sync in it until the index is ready.

```sh
MEILISEARCH_NEXT_EXT_DIR=/path/to/worktree docker compose -f dev/compose.yaml -f dev/compose.next.yaml up -d wiki-en-next
```

Web requests run no jobs, so they do not slow down measured searches. After editing pages, run `maintenance/run.php runJobs` the same way as Sync above.

## Reset

`dev/corpus/load.sh en --reset` deletes the wiki's database, settings and indexes, then loads it again, for example after a new selection. `docker compose -f dev/compose.yaml down -v` deletes the containers and all data of both wikis.
