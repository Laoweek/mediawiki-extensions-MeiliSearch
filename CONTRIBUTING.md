# Contributing

Thanks for helping. A bug report with the search text, the page you expected and the output of
`php maintenance/run.php MeiliSearch:Sync --status` is the most useful thing you can send. For
code changes, this page explains the layout and the checks.

## Layout

| Path | What |
| --- | --- |
| `extension.json`, `includes/`, `maintenance/`, `i18n/` | the extension as a wiki loads it |
| `includes/Document/` | turns a page and its parser output into index documents |
| `includes/Language/` | everything that depends on the content language: locale, name variants, pinyin, folded keys, stems |
| `includes/Search/` | full-text search, exact names, stemmed names, query syntax, "Did you mean", snippets, the circuit breaker |
| `includes/Hooks/` | indexing on edits, Enter (near match), descriptions, recorded misses |
| `includes/Sync/` | Sync, which builds, swaps and repairs the indexes, and the check that queues it as a job |
| `includes/Job/` | the Sync job and the job that updates one page's documents |
| `includes/Misses/` | recording searches that found nothing and listing the most frequent ones |
| `includes/Special/`, `includes/Api/` | `Special:SearchStatus`, `Special:SearchMisses` and `meta=meilisearchstatus` |
| `maintenance/Sync.php` | runs Sync from cron or by hand |
| `maintenance/EvaluateSearch.php` | scores search against a list of queries and expected pages |
| `tests/e2e/` | the end-to-end test and its made-up English and Chinese wikis |
| `scripts/lint.sh` | the static checks |
| `dev/` | local English and Chinese wikis built from public dumps, a local CirrusSearch, and the benchmark that compares the engines, see `dev/README.md` |
| `docs/` | operations and internals |

## Ground rules

- **Content agnostic.** Nothing in the extension may assume a particular wiki, category, template
  or language. A site-specific choice becomes a setting with a neutral default, and the fixtures in
  `tests/e2e/fixtures/` stay made up. `dev/` is the exception: it measures the extension on real
  Wikipedia data on purpose.
- **Search never breaks the wiki.** Every Meilisearch call has a timeout, and a failure falls
  back to the database search or skips the feature. A change that adds a call keeps that
  property and the end-to-end test of the fallback passes.
- **No manual steps for operators.** A change to what is indexed or how indexes are configured
  changes the schema hash (`includes/Schema.php`, or `DocumentBuilder::VERSION`), so Sync
  rebuilds and swaps the index by itself.
- **Behaviour changes come with a test and docs.** `tests/e2e/fixtures/<language>/cases.json`
  holds the queries and the pages they must find. Add a case that fails before your change, and
  update the section of `README.md` or `docs/` that tells operators or editors about it.
- **Both READMEs change together.** `README.zh-CN.md` is a translation of `README.md`.
- **The README's key is tested.** `tests/e2e/run.sh` and `dev/corpus/load.sh` create the wiki's
  Meilisearch key with the same actions as README.md, Install. Change all three together.

## Checks

You need Docker, `curl`, `jq` and bash 4.4 or later first in your `PATH` (on macOS, the bash of
Homebrew, because the system's 3.2 cannot run `tests/e2e/run.sh`). Each check must pass before a
pull request is merged.

| You changed | Run | Pass |
| --- | --- | --- |
| anything | `scripts/lint.sh` | ends `all lint checks passed` |
| PHP, `extension.json`, `i18n/`, fixtures | `tests/e2e/run.sh en` and `tests/e2e/run.sh zh` | each ends `Summary (<language>): N passed, 0 failed` |

`scripts/lint.sh` checks PHP syntax on PHP 8.3, `composer.json`, `extension.json` against the
MediaWiki 1.47 schema, the MediaWiki coding standard (phpcs), that every message is documented in
`qqq.json`, and `scripts/lint.sh` and `tests/e2e/run.sh` with shellcheck.

`tests/e2e/run.sh` installs a throwaway MediaWiki with SQLite and a throwaway Meilisearch,
imports the fixture wiki, builds the index and checks every search surface over HTTP, including
live edits, deletions, recorded misses and the fallback while Meilisearch is stopped. It binds
`127.0.0.1:8080` and `127.0.0.1:7700`. When something else uses those ports, pick others with
`E2E_MW_PORT` and `E2E_MEILI_PORT`, and to run beside another run from a separate checkout, also
give its containers another name prefix with `E2E_NAME` (default `e2e`). Pick the images
with `MEDIAWIKI_TEST_IMAGE` (default `mediawiki:1.47`), `MEILISEARCH_TEST_IMAGE` (default
`getmeili/meilisearch:v1.56`) and `COMPOSER_TEST_IMAGE` (default `composer:2`), for example
`MEILISEARCH_TEST_IMAGE=getmeili/meilisearch:v1 tests/e2e/run.sh zh`. The run installs the
extension's dependencies with `composer update` in your checkout, so it leaves `vendor/` and
`composer.lock` behind, both ignored by git.

The same run also searches the wiki in real browsers: Chrome 96 and Firefox 95, the oldest
versions in Baseline 2021, and the newest Chrome and Firefox. Each browser opens the main page,
types in the search box and checks the first suggestion, presses Enter, and opens a
Special:Search result list. Every page must run MediaWiki's JavaScript and load its modules
without errors. Pick the browsers with `BROWSER_TEST_IMAGES`, a space-separated list of Selenium
standalone images, or set it to an empty value to skip them. Edge 96 runs the engine of Chrome
96, and no Selenium image runs Safari, so Safari is not tested. The images of Chrome 96 and
Firefox 95 exist only for x86-64, so on Apple silicon they run under emulation and take longer.

CI runs the lint and the end-to-end test, browsers included, on MediaWiki 1.47 in both languages, plus one run
against the newest Meilisearch release, on every pull request and weekly. The Security workflow checks `.github/` with zizmor and actionlint.

## Messages

Interface text lives in `i18n/`, split into `core`, `search` and `special`. English (`en.json`)
is the source and `qqq.json` documents each key for translators. A new key needs both.

## Versions

There are no version numbers, tags or releases. Wikis run the latest `main`, so every commit on
it must pass the checks. A change that renames or removes a setting, a right, a hook or an API
field says so in its commit message. Archives made with `git archive` contain only the
extension and its documentation, because `.gitattributes` leaves out the development files.
