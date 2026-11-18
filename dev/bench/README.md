# Search benchmark

Scores result quality and latency of several search engines on the same dev wiki, per query class and surface, so each ranking change can be measured against MediaWiki's database search and CirrusSearch. It complements `maintenance/EvaluateSearch.php`, which scores only the engine the wiki runs: this runner works over HTTP, so it can score engines the extension does not run.

The scripts need Python 3.12 or later and use only the standard library, except `queries_zh.py`, which needs `pypinyin`. Run them with `python3 -I`, because they read downloaded dumps and datasets, which are untrusted. The query sets in `queries/` are committed, so you rebuild them only for a new corpus. `queries_en.py entity` rewrites `dev/corpus/simplewiki/include.txt`, which changes what `select.py` picks, so the wiki must be loaded again after it. Caches, pools and downloads live in `dev/data/bench/`, which is ignored by git.

## Build the English query sets

```sh
D=dev/data/simplewiki-20261101
python3 -I dev/bench/extract.py --dump $D/simplewiki-20261101-pages-articles-multistream.xml.bz2 \
  --index $D/simplewiki-20261101-pages-articles-multistream-index.txt.bz2 --out dev/data/bench/simplewiki
python3 -I dev/bench/queries_en.py entity      # needs dev/data/bench/dbpedia-entity/{queries,qrels}-v2.txt
python3 -I dev/bench/queries_en.py pools
python3 -I dev/bench/queries_en.py select --corpus dev/data/simplewiki-20261101/corpus/titles.tsv
```

`extract.py` reads the dump in parallel (about 15 seconds) and writes the page table, links, plain text and word frequencies. `entity` maps [DBpedia-Entity v2](https://github.com/iai-group/DBpedia-Entity) to simplewiki and writes `dev/corpus/simplewiki/include.txt`, the titles the corpus must contain. Download its `collection/v2/queries-v2.txt` and `qrels-v2.txt` first. `pools` builds candidates for every other class from the whole dump. `select` drops candidates whose targets are not in the corpus, samples each class with a fixed seed and writes `queries/en/<class>.tsv`, reporting how many it dropped. Without `--corpus` it treats the whole dump as the corpus.

## Build the Chinese query sets

```sh
D=dev/data/zhwiki-20261101
python3 -I dev/bench/extract.py --dump $D/zhwiki-20261101-pages-articles-multistream.xml.bz2 \
  --index $D/zhwiki-20261101-pages-articles-multistream-index.txt.bz2 --out dev/data/bench/zhwiki
uv run --with pypinyin==0.55.0 python3 -I dev/bench/queries_zh.py
```

`queries_zh.py` reads the corpus from `dev/data/zhwiki-20261101/corpus/titles.tsv` and the rest from the extract. `title-variant` and `anchor` also need wiki-zh on `127.0.0.1:8091`, because they use the wiki's own conversion between traditional and simplified Chinese (`prop=info&inprop=varianttitles`). Pass `--classes` to build only some classes.

Query files have the columns `query`, `targets` and `split`. Targets are titles separated by `|`, with a grade as `Title=2` where grades exist, and `Title=0` for a judged page that is not relevant. The split is `tune` or `holdout` by a SHA-1 of the query, so tune ranking on `tune` and confirm on `holdout`.

## Run and compare

Load the wikis as `dev/README.md` describes, optionally load the local CirrusSearch with `dev/cirrus/load.sh`, then run and compare:

```sh
python3 -I dev/bench/run.py --label baseline-origin-main --engines meili database cirrus-local cirrus-live --no-latency
python3 -I dev/bench/run.py --label baseline-origin-main-latency --engines meili database cirrus-local   # on a quiet machine
python3 -I dev/bench/compare.py dev/bench/results/A.json dev/bench/results/B.json
```

`run.py` writes `results/<UTC time>-<label>.json` with every query's top 10 and the metrics, and a Markdown summary next to it. The default engines are `meili`, `database` and `cirrus-live`. Useful options are `--wiki zh` for the Chinese query sets, `--engines`, `--classes`, `--limit 20` for a quick check, `--no-latency` to score quality only while something else loads the machine, `--no-throughput`, `--local-url http://127.0.0.1:8093` to score `wiki-en-next` instead of wiki-en, and `--resolver dump` to resolve English titles without the dev wiki. The result records the commit of the checkout that `run.py` runs from, not the one a `-next` wiki runs, so give such runs a label that names the code. `compare.py` prints each surface and class's main metric for tune and holdout as A → B with the delta, and the change in queries without results, then the 20 queries that got most worse and most better. It compares `meili` by default, and `--engine` and `--engine-b` compare other engines, also across runs. It warns when the query files or the corpus differ between the two runs.

| Engine | What it is |
|---|---|
| `meili` | The dev wiki as configured, on `127.0.0.1:8090` (en) or `:8091` (zh) |
| `database` | The same wiki with `searchengine=database`, MediaWiki's default search |
| `cirrus-live` | The public Simple English Wikipedia, which runs CirrusSearch. Results are resolved through the dev wiki and filtered to the corpus. It fetches 500 results, the most the API returns without an account, to have 10 left after the filter |
| `cirrus-local` | A second MediaWiki on `127.0.0.1:8092` that reads the same database as wiki-en and runs CirrusSearch with Elasticsearch 7.10 (`dev/cirrus/`). Its titles resolve through wiki-en. English only |

| Surface | Request | Classes |
|---|---|---|
| `fulltext` | `api.php?action=query&list=search&srwhat=text&srlimit=10&srprop=&srenablerewrites=1`, as Special:Search runs it. For `database`, title matches (`srwhat=title`) come first and text matches after, as Special:Search lists them for an engine with a separate title search | all but `completion` |
| `go` | `index.php?title=Special:Search&search=…&go=Go` without following the redirect, and the result is the page in `Location` or nothing | `title-exact`, `title-typo`, `title-lower-punct`, `title-variant`, `pinyin` and `anchor` |
| `completion` | `api.php?action=opensearch&limit=10` | title classes, `anchor`, `completion` |
| `completion-rest` | `rest.php/v1/search/title?limit=10`, which skins use | as `completion`, local engines only |

Results and targets are resolved through redirects before matching, and duplicates after resolving are dropped. Metrics per class and split are success@1, MRR@10, recall@10, the share of queries with no result, nDCG@10 and judged@10 for graded classes, and for `go` the share that landed on a wrong page. The `completion` class reports MRR@10 averaged over prefix lengths 2 to 10 and success@1 per bucket of 2–3, 4–6 and 7–10 characters. Every local response's `X-Search-Backend` header is recorded. When a local engine's response names another backend, such as `database` from `meili` while its circuit breaker is open, `run.py` asks again after 31 seconds, up to 3 times, and stops without writing results when the engine still does not answer, because the scores would measure another search. Such an answer during the warm-up pass stops the run at once. The summary warns how many requests were asked again. Go answered by MediaWiki's own exact title match carries no header and is accepted. `run.py` also reads `meta=meilisearchstatus` before and after the run, and the summary opens with a warning when the index was not serving, a build ran or the wiki's pages changed during the run.

Latency is measured client side on 127.0.0.1: one warm-up pass with 4 threads, then a sequential pass that records results and latency (p50, p95, p99). After all engines, a throughput run sends `fulltext` and `completion` requests from 8 threads for 30 seconds. `database` full-text latency is the sum of its title and text requests. `cirrus-live` has no latency, because it runs on another network.

Single latency runs on a shared machine drift by tens of milliseconds. `latency.py` measures several engines interleaved query by query, so the drift hits all of them alike, which suits comparing wiki-en with `wiki-en-next`. It reads the English query sets only.

```sh
python3 -I dev/bench/latency.py --engine before=http://127.0.0.1:8090 --engine after=http://127.0.0.1:8093 \
  --engine 'database=http://127.0.0.1:8090?searchengine=database' --queries 300 --out dev/bench/results/latency.json
```

### cirrus-live is rate limited

Wikimedia allows clients whose User-Agent has no contact details 10 API requests a minute and answers HTTP 429 above that ([rate limits](https://www.mediawiki.org/wiki/Wikimedia_APIs/Rate_limits)). The runner's User-Agent has none, so a whole English set takes hours. `warm_live.py` fills the cache at 6 requests a minute, retrying on 429 and dropped connections, in rounds that add one query of every class and surface, and can be stopped and restarted. `run.py` scores `cirrus-live` only on cached queries unless you pass `--live-fetch`. When the cache covers only part of a class, the summary adds a "paired" table that scores every engine on the same queries.

```sh
nohup python3 -I dev/bench/warm_live.py --wiki en --hours 9 > dev/data/bench/warm-en.log 2>&1 &
pkill -f dev/bench/warm_live.py   # to stop it
```

## Classes and their biases

| Class | Query → target | Known biases |
|---|---|---|
| `title-exact` | An article's title | Saturated: every engine should score near 1. Read it as a regression check |
| `title-typo` | A title with one typo in a word of 5 or more letters: adjacent swap, dropped letter or keyboard neighbour, never the first letter, and not a word that occurs elsewhere in the dump | Real typos also hit the first letter and short words |
| `title-lower-punct` | A title in lower case without diacritics and punctuation ("bowie texas" for "Bowie, Texas") | Mostly comma and parenthesis qualifiers, because simplewiki has many "Town, State" titles. No number rewrites such as "world war 2" |
| `anchor` | Link text used at least twice, where one article gets 70% of the uses, that differs from the article's title and redirects and names no other page | Many anchors are inflections ("kisses" for "Kiss"), which favours stemming |
| `body-phrase` | 3 to 5 content words in a row (stop words skipped) from an article's lead, none from its title, whose words occur together in no other article of the dump | Text comes from wikitext with templates dropped, so the wiki may also find the words in infoboxes of other pages. Because the words occur together on one page only, any engine that requires all words, MediaWiki's database search included, scores near 1. Read it as a regression check for matching words in body text, not as a way to rank engines |
| `completion` | One row per target article, sampled by incoming links; the runner types its prefixes of 2 to 10 characters | Short prefixes are ambiguous by nature, so absolute values are low. `cirrus-live` ranks among the whole public wiki before the filter, so its short prefixes are a lower bound |
| `entity` | DBpedia-Entity v2 queries with graded judgements (2 highly relevant, 1 relevant), mapped to simplewiki titles directly or through redirects | Only about a fifth of the relevant English Wikipedia entities exist in simplewiki. Pages without a judgement count as not relevant, so check judged@10 before trusting a gain |

The Chinese classes follow the same ideas with Chinese text:

| Class | Query → target | Known biases |
|---|---|---|
| `title-exact`, `completion` | As in English | The same |
| `title-variant` | A title in the other script, by the wiki's own conversion (zh-hans or zh-tw) | Titles without characters that differ between scripts are left out |
| `pinyin` | Toneless pinyin ("beijing") or pinyin initials ("bj") of a title of 2 to 4 Han characters, kept only when no other corpus title has the same string | `pypinyin` picks one reading for characters with several |
| `title-substring` | 2 or 3 Han characters from a title of 5 or more characters that are a page name somewhere in zhwiki and found in no other corpus title | Measures partial name matching, which only engines that split Chinese names into characters do well |
| `anchor` | As in English, without anchors that are only another script of the title | The same |
| `body-phrase` | The first or last 6 to 8 Han characters of a clause in an article's lead that share no two-character pair with its title and occur in no other corpus article | Chinese has no spaces, so this tests segmentation as much as ranking |

`cirrus-live` differs from the dev wiki in more than the engine: it ranks among about 290,000 articles before the filter, uses live page views and incoming links from the whole wiki, and has edits made after the dump. Its `go` surface may land on a page outside the corpus, which counts as a miss.

Every class except `entity` is generated from the dump, so it measures how well engines find pages by their names and wording. Real queries are shorter and messier. Use `entity` and `Special:SearchMisses` to keep that in view.

The query sets in `queries/` hold titles, link texts and short phrases from the 2026-11-01 dumps of Simple English Wikipedia and Chinese Wikipedia, which are under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/), and the `entity` queries of [DBpedia-Entity v2](https://github.com/iai-group/DBpedia-Entity), which is under the MIT license. `dev/corpus/simplewiki/include.txt` holds Simple English Wikipedia titles. [`queries/LICENSE.md`](queries/LICENSE.md) gives the licenses of these files.
