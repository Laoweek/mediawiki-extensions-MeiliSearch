# MeiliSearch

A MediaWiki 1.43+ extension that replaces the built-in search with Meilisearch: search-box
suggestions, Enter, Special:Search and the search APIs, with indexing on edits, a
`MeiliSearch:Sync` that runs from cron or the job queue and builds and swaps indexes, a status page
and a fallback to the database search.

- The repository root is the extension. `README.md` is the overview for wiki operators,
  `docs/operations.md` and `docs/how-it-works.md` hold the details, and `CONTRIBUTING.md` is the
  human version of this file.
- `README.zh-CN.md` is a translation of `README.md`. Change both together.

## Rules

- **Content agnostic.** No code, default or message may assume a particular wiki, category,
  template or language. Site-specific choices are settings. The fixtures in
  `tests/e2e/fixtures/` are made up and stay that way. `dev/` is exempt: it measures the
  extension on real Wikipedia data on purpose.
- **Search never breaks the wiki.** Every Meilisearch call has a timeout and a fallback.
- **No manual steps for operators.** Changes to documents or index settings change the schema
  hash, so Sync rebuilds by itself.
- **The README's key is tested.** `tests/e2e/run.sh` and `dev/corpus/load.sh` create the wiki's
  Meilisearch key with the same actions as README.md, Install. Change all three together.

## Done means green

Needs Docker, curl, jq and bash 4.4 or later (on macOS, Homebrew's bash). To run beside an e2e
run from another checkout, set `E2E_NAME`, `E2E_MW_PORT` and `E2E_MEILI_PORT`, and set `MEDIAWIKI_TEST_IMAGE`, such
as `mediawiki:1.46`, to test another MediaWiki release.

| You changed | Run | Pass |
| --- | --- | --- |
| anything | `scripts/lint.sh` | ends `all lint checks passed` |
| PHP, `extension.json`, `i18n/`, fixtures | `tests/e2e/run.sh en` and `tests/e2e/run.sh zh` | each ends `N passed, 0 failed` |

A behaviour change lands with a case in `tests/e2e/fixtures/<language>/cases.json` that fails
before the change, and the README or `docs/` section that tells operators or editors.
