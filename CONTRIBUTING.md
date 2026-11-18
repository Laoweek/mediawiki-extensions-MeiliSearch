# Contributing

Thanks for helping. A bug report with the search text, the page you expected and the output of
`php maintenance/run.php MeiliSearch:Sync --status` is the most useful thing you can send. For
code changes, this page explains the layout and the checks.

## Layout

| Path | What |
| --- | --- |
| `extension.json`, `includes/`, `maintenance/`, `i18n/` | the extension as a wiki loads it |
| `includes/Document/` | turns a page and its parser output into index documents |
| `includes/Search/` | full-text search, query syntax, snippets, the circuit breaker |
| `includes/Hooks/` | indexing on edits, Enter (near match), descriptions, recorded misses |
| `includes/Sync/` | Sync, which builds, swaps and repairs the indexes, and the check that queues it as a job |
| `maintenance/Sync.php` | runs Sync from cron or by hand |
| `maintenance/EvaluateSearch.php` | scores search against a list of queries and expected pages |
| `tests/e2e/` | the end-to-end test and its made-up English and Chinese wikis |
| `scripts/lint.sh` | the static checks |
| `dev/` | a local wiki with a real public corpus, a local CirrusSearch, and the benchmark that compares them, see `dev/README.md` |
| `docs/` | operations and internals |

## Ground rules

- **Content agnostic.** Nothing in the code may assume a particular wiki, category, template or
  language. A site-specific choice becomes a setting with a neutral default, and the fixtures in
  `tests/e2e/fixtures/` stay made up.
- **Search never breaks the wiki.** Every Meilisearch call has a timeout, and a failure falls
  back to the database search or skips the feature. A change that adds a call keeps that
  property and the end-to-end test of the fallback passes.
- **No manual steps for operators.** A change to what is indexed or how indexes are configured
  changes the schema hash (`includes/Schema.php`, or `DocumentBuilder::VERSION`), so Sync
  rebuilds and swaps the index by itself.
- **Behaviour changes come with a test.** `tests/e2e/fixtures/<language>/cases.json` holds the
  queries and the pages they must find. Add a case that fails before your change.

## Checks

You need Docker, `curl` and `jq`. Each must pass before a pull request is merged.

| You changed | Run | Pass |
| --- | --- | --- |
| anything | `scripts/lint.sh` | ends `all lint checks passed` |
| PHP, `extension.json`, `i18n/`, fixtures | `tests/e2e/run.sh en` and `tests/e2e/run.sh zh` | each ends `Summary (<language>): N passed, 0 failed` |

`scripts/lint.sh` checks PHP syntax on PHP 8.1, `composer.json`, the MediaWiki coding standard
(phpcs), that every message is documented in `qqq.json`, and the shell scripts.

`tests/e2e/run.sh` installs a throwaway MediaWiki with SQLite and a throwaway Meilisearch,
imports the fixture wiki, builds the index and checks every search surface over HTTP, including
live edits, deletions, recorded misses and the fallback while Meilisearch is stopped. It binds
`127.0.0.1:8080` and `127.0.0.1:7700`. When something else uses those ports, pick others with
`E2E_MW_PORT` and `E2E_MEILI_PORT`, and to run beside another run from a separate checkout, also
give its containers another name prefix with `E2E_NAME` (default `e2e`). Pick the images
with `MEDIAWIKI_TEST_IMAGE` (default `mediawiki:1.43`) and `MEILISEARCH_TEST_IMAGE` (default
`getmeili/meilisearch:v1.56`), for example
`MEDIAWIKI_TEST_IMAGE=mediawiki:1.46 tests/e2e/run.sh zh`.

CI runs the lint and the end-to-end test for every supported MediaWiki release in both
languages, plus one run against the newest Meilisearch release, on every pull request and
weekly. The Security workflow checks `.github/` with zizmor and actionlint.

## Messages

Interface text lives in `i18n/`, split into `core`, `search` and `special`. English (`en.json`)
is the source and `qqq.json` documents each key for translators. A new key needs both.

## Versions

There are no version numbers, tags or releases. Wikis run the latest `main`, so every commit on
it must pass the checks. A change that renames or removes a setting, a right, a hook or an API
field says so in its commit message. Archives made with `git archive` contain only the
extension and its documentation, because `.gitattributes` leaves out the development files.
