#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# ///
"""Run the query sets against search engines over HTTP and score them.

Engines: meili (the dev wiki as configured), database (the same wiki with searchengine=database),
cirrus-live (the public wiki, which runs CirrusSearch, filtered to titles in the corpus) and
cirrus-local (CirrusSearch on wiki-en's pages, dev/cirrus/, English only). Surfaces: fulltext (list=search as Special:Search runs it),
completion (opensearch), completion-rest (REST search/title, local engines) and go (Enter).

Writes dev/bench/results/<UTC time>-<label>.json and a Markdown summary next to it.
"""

import argparse
import collections
import concurrent.futures
import datetime
import hashlib
import http.client
import json
import os
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from benchlib import (  # noqa: E402
    BENCH_DIR,
    DATA_DIR,
    REPO_DIR,
    TOP,
    Pages,
    file_fingerprint,
    judged,
    ndcg,
    percentile,
    read_corpus,
    read_queries,
    recall,
    title_batches,
    reciprocal_rank,
)

USER_AGENT = "MeiliSearchBench/0.1 (search quality research)"
WIKIS = {
    "en": {"local": "http://127.0.0.1:8090", "cirrus": "http://127.0.0.1:8092", "live": "https://simple.wikipedia.org"},
    "zh": {"local": "http://127.0.0.1:8091", "cirrus": None, "live": "https://zh.wikipedia.org"},
}
LOCAL_ENGINES = ("meili", "database", "cirrus-local")
# X-Search-Backend each local engine must answer with; any other value means its scores would
# measure something else, such as the database fallback while the index is built
EXPECTED_BACKENDS = {"meili": "meilisearch", "database": "database", "cirrus-local": "cirrus"}
# Where dev/corpus/select.py writes each wiki's corpus
CORPUS_DUMPS = {"en": "simplewiki-20261101", "zh": "zhwiki-20261101"}
GRADED_CLASSES = {"entity"}
PREFIX_BUCKETS = (("2-3", 2, 3), ("4-6", 4, 6), ("7-10", 7, 10))

# Surfaces each class is evaluated on; completion-rest runs only on local engines
SURFACES = {
    "title-exact": ("fulltext", "go", "completion", "completion-rest"),
    "title-typo": ("fulltext", "go", "completion", "completion-rest"),
    "title-lower-punct": ("fulltext", "go", "completion", "completion-rest"),
    "title-variant": ("fulltext", "go", "completion", "completion-rest"),
    "pinyin": ("fulltext", "go", "completion", "completion-rest"),
    "title-substring": ("fulltext", "completion", "completion-rest"),
    "anchor": ("fulltext", "go", "completion", "completion-rest"),
    "body-phrase": ("fulltext",),
    "entity": ("fulltext",),
    "completion": ("completion", "completion-rest"),
}
SURFACE_ORDER = ("fulltext", "go", "completion", "completion-rest")


class Response:
    def __init__(self, status: int, headers: dict, body: bytes, elapsed: float):
        self.status = status
        self.headers = headers
        self.body = body
        self.elapsed = elapsed


class LocalClient:
    """Keep-alive connections per thread, never through a proxy."""

    def __init__(self, base: str):
        parsed = urllib.parse.urlsplit(base)
        self.host = parsed.hostname
        self.port = parsed.port or 80
        self.local = threading.local()

    def get(self, url: str) -> Response:
        parsed = urllib.parse.urlsplit(url)
        path = parsed.path + ("?" + parsed.query if parsed.query else "")
        for attempt in range(2):
            connection = getattr(self.local, "connection", None)
            if connection is None:
                connection = http.client.HTTPConnection(self.host, self.port, timeout=60)
                self.local.connection = connection
            try:
                started = time.perf_counter()
                connection.request("GET", path, headers={"User-Agent": USER_AGENT, "Accept-Encoding": "identity"})
                response = connection.getresponse()
                body = response.read()
                elapsed = time.perf_counter() - started
                headers = {name.lower(): value for name, value in response.getheaders()}
                if headers.get("connection", "").lower() == "close":
                    connection.close()
                    self.local.connection = None
                return Response(response.status, headers, body, elapsed)
            except (http.client.HTTPException, OSError):
                connection.close()
                self.local.connection = None
                if attempt == 1:
                    raise
        raise AssertionError("unreachable")


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class NotCached(Exception):
    pass


class LiveClient:
    """A public wiki: every response cached on disk by URL, fetched at most `per_minute` times a
    minute and never in parallel. Wikimedia allows clients without contact details in the
    User-Agent 10 API requests a minute and answers 429 with Retry-After above that."""

    def __init__(self, cache_dir: str, per_minute: float, cached_only: bool):
        self.cache_dir = cache_dir
        self.interval = 60.0 / per_minute
        self.cached_only = cached_only
        self.lock = threading.Lock()
        self.last = 0.0
        self.fetched = 0
        self.opener = urllib.request.build_opener(_NoRedirect())

    def path(self, url: str) -> str:
        digest = hashlib.sha1(url.encode("utf-8")).hexdigest()
        return os.path.join(self.cache_dir, digest[:2], digest + ".json")

    def get(self, url: str) -> Response:
        path = self.path(url)
        if os.path.exists(path):
            with open(path, encoding="utf-8") as cached:
                entry = json.load(cached)
            return Response(entry["status"], entry["headers"], entry["body"].encode("utf-8"), 0.0)
        if self.cached_only:
            raise NotCached(url)
        with self.lock:
            status = None
            for attempt in range(6):
                wait = self.last + self.interval - time.monotonic()
                if wait > 0:
                    time.sleep(wait)
                self.last = time.monotonic()
                request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
                try:
                    with self.opener.open(request, timeout=60) as response:
                        status, headers, body = response.status, dict(response.headers), response.read()
                except urllib.error.HTTPError as error:
                    status, headers, body = error.code, dict(error.headers), error.read()
                except (urllib.error.URLError, OSError) as error:
                    status = None
                    pause = 30 * (attempt + 1)
                    print(f"{time.strftime('%H:%M:%S')} {error}, retrying in {pause} s", file=sys.stderr, flush=True)
                    time.sleep(pause)
                    continue
                headers = {name.lower(): value for name, value in headers.items()}
                if status != 429:
                    break
                retry_after = headers.get("retry-after", "")
                pause = min(300, int(retry_after) if retry_after.isdigit() else 60) + 1
                print(f"{time.strftime('%H:%M:%S')} HTTP 429, retrying in {pause} s", file=sys.stderr, flush=True)
                time.sleep(pause)
            if status is None:
                raise RuntimeError(f"{url} failed 6 times")
            self.fetched += 1
        if status >= 400:
            raise RuntimeError(f"{url} answered {status}")
        text = body.decode("utf-8", "replace")
        if "/api.php?" in url:
            data = json.loads(text)
            if isinstance(data, dict) and "error" in data:
                raise RuntimeError(f"{url} answered {text[:200]}")
        else:
            # Go needs only the status and Location, not the HTML of the results page
            text = ""
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w", encoding="utf-8") as out:
            json.dump({"url": url, "status": status, "headers": {k: headers[k] for k in ("location",) if k in headers},
                       "body": text}, out, ensure_ascii=False)
        return Response(status, headers, text.encode("utf-8"), 0.0)


class Outcome:
    def __init__(self, titles=None, elapsed=None, backend=None, rewritten=None, error=None):
        self.titles = titles or []
        self.elapsed = elapsed
        self.backend = backend
        self.rewritten = rewritten
        self.error = error


def title_from_location(location: str) -> str | None:
    parsed = urllib.parse.urlsplit(location)
    query = urllib.parse.parse_qs(parsed.query)
    if "title" in query:
        title = query["title"][0]
    else:
        path = urllib.parse.unquote(parsed.path)
        for marker in ("/wiki/", "/index.php/"):
            if marker in path:
                title = path.split(marker, 1)[1]
                break
        else:
            return None
    title = title.replace("_", " ").strip()
    if not title or title.lower().startswith("special:"):
        return None
    return title


class Engine:
    def __init__(self, name: str, base: str, api_path: str, index_path: str, rest_path: str | None,
                 client, extra: dict, depth: int, live: bool, title_matches_first: bool = False):
        self.name = name
        self.title_matches_first = title_matches_first
        self.api = base + api_path
        self.index = base + index_path
        self.rest = base + rest_path if rest_path else None
        self.client = client
        self.extra = extra
        self.depth = depth
        self.live = live

    def url(self, base: str, params: dict) -> str:
        return base + "?" + urllib.parse.urlencode({**params, **self.extra})

    def surfaces(self) -> tuple:
        return tuple(surface for surface in SURFACE_ORDER if surface != "completion-rest" or self.rest)

    def request(self, surface: str, query: str) -> Outcome | None:
        """The outcome, or None when a cached-only engine has no cached response."""
        try:
            return getattr(self, surface.replace("-", "_"))(query)
        except NotCached:
            return None
        except Exception as error:  # recorded per query and counted in the report
            return Outcome(error=f"{type(error).__name__}: {error}")

    def request_url(self, surface: str, query: str, what: str = "text") -> str:
        if surface == "fulltext":
            # srenablerewrites as Special:Search, which shows the results of a rewritten query
            # when the query itself finds nothing
            params = {
                "action": "query", "list": "search", "srsearch": query, "srlimit": self.depth, "srprop": "",
                "srenablerewrites": 1, "srinfo": "rewrittenquery|suggestion", "format": "json", "formatversion": 2,
            }
            # CirrusSearch has no separate title search, so it searches text without srwhat, and the
            # cached URLs of cirrus-live stay valid
            if not self.live:
                params["srwhat"] = what
            return self.url(self.api, params)
        if surface == "completion":
            return self.url(self.api, {"action": "opensearch", "search": query, "limit": self.depth, "namespace": 0,
                                       "format": "json", "formatversion": 2})
        if surface == "completion-rest":
            return self.url(self.rest + "/v1/search/title", {"q": query, "limit": self.depth})
        if surface == "go":
            return self.url(self.index, {"title": "Special:Search", "search": query, "go": "Go"})
        raise ValueError(surface)

    def _get(self, surface: str, query: str, what: str = "text") -> Response:
        response = self.client.get(self.request_url(surface, query, what))
        if response.status >= 400:
            raise RuntimeError(f"HTTP {response.status}")
        return response

    def fulltext(self, query: str) -> Outcome:
        """As Special:Search shows it: engines with a separate title search, such as MediaWiki's
        database search, list title matches above text matches. Without srwhat, list=search would
        run only the title search on those engines."""
        titles = []
        elapsed = 0.0
        for what in ("title", "text") if self.title_matches_first else ("text",):
            response = self._get("fulltext", query, what)
            data = json.loads(response.body)
            if "error" in data:
                raise RuntimeError(data["error"].get("info", "API error"))
            info = data.get("query", {}).get("searchinfo", {})
            titles += [hit["title"] for hit in data.get("query", {}).get("search", [])]
            elapsed += response.elapsed
        return Outcome(titles, elapsed, response.headers.get("x-search-backend"), info.get("rewrittenquery"))

    def completion(self, query: str) -> Outcome:
        response = self._get("completion", query)
        data = json.loads(response.body)
        if isinstance(data, dict):
            raise RuntimeError(data.get("error", {}).get("info", "API error"))
        return Outcome(list(data[1]), response.elapsed, response.headers.get("x-search-backend"))

    def completion_rest(self, query: str) -> Outcome:
        response = self._get("completion-rest", query)
        data = json.loads(response.body)
        titles = [page["title"] for page in data.get("pages", [])]
        return Outcome(titles, response.elapsed, response.headers.get("x-search-backend"))

    def go(self, query: str) -> Outcome:
        response = self._get("go", query)
        title = None
        if response.status in (301, 302, 303, 307, 308):
            title = title_from_location(response.headers.get("location", ""))
        return Outcome([title] if title else [], response.elapsed, response.headers.get("x-search-backend"))


class ApiResolver:
    """Resolves titles through the dev wiki: the article a title leads to, or None when the title is
    not an existing article there. The dev wiki is the corpus."""

    def __init__(self, api: str, client: LocalClient):
        self.api = api
        self.client = client
        self.cache: dict[str, str | None] = {}

    def resolve_many(self, titles) -> None:
        pending = sorted({title for title in titles if title not in self.cache})
        for batch in title_batches(pending):
            url = self.api + "?" + urllib.parse.urlencode({
                "action": "query", "titles": "|".join(batch), "redirects": 1, "format": "json", "formatversion": 2,
            })
            data = json.loads(self.client.get(url).body).get("query", {})
            normalized = {entry["from"]: entry["to"] for entry in data.get("normalized", [])}
            redirects = {entry["from"]: entry["to"] for entry in data.get("redirects", [])}
            existing = {page["title"] for page in data.get("pages", []) if "missing" not in page and "invalid" not in page
                        and page.get("ns") == 0}
            for title in batch:
                current = normalized.get(title, title)
                for _ in range(3):
                    if current not in redirects:
                        break
                    current = redirects[current]
                current = current.split("#", 1)[0]
                self.cache[title] = current if current in existing else None

    def resolve(self, title: str) -> str | None:
        if title not in self.cache:
            self.resolve_many([title])
        return self.cache[title]


class DumpResolver:
    """Resolves titles with the dump's redirects, for runs without the dev wiki."""

    def __init__(self, corpus_path: str | None):
        self.pages = Pages(os.path.join(DATA_DIR, "simplewiki"))
        self.corpus = read_corpus(corpus_path) if corpus_path else None

    def resolve_many(self, titles) -> None:
        pass

    def resolve(self, title: str) -> str | None:
        title = title[:1].upper() + title[1:]
        article = self.pages.resolve(title)
        if article is None or self.corpus is not None and article not in self.corpus:
            return None
        return article


def load_items(query_dir: str, classes: list[str] | None, limit: int | None) -> tuple[list[dict], dict]:
    items = []
    fingerprints = {}
    for name in sorted(os.listdir(query_dir)):
        if not name.endswith(".tsv"):
            continue
        query_class = name[:-4]
        if classes and query_class not in classes:
            continue
        path = os.path.join(query_dir, name)
        fingerprints[query_class] = file_fingerprint(path)
        rows = read_queries(path)
        if limit:
            rows = rows[:limit]
        for row in rows:
            for surface in SURFACES.get(query_class, ("fulltext",)):
                if query_class == "completion":
                    title = row["query"]
                    for length in range(2, min(len(title), 10) + 1):
                        items.append({"class": query_class, "surface": surface, "query": title[:length],
                                      "target_title": title, "prefix_length": length,
                                      "targets": row["targets"], "split": row["split"]})
                else:
                    items.append({"class": query_class, "surface": surface, "query": row["query"],
                                  "targets": row["targets"], "split": row["split"]})
    return items, fingerprints


def other_backend(engine: Engine, outcome: Outcome | None) -> bool:
    """Whether another backend answered, for example the database while the Meilisearch index is
    built or its circuit breaker is open. Go answered by MediaWiki's own exact title match has no header."""
    expected = EXPECTED_BACKENDS.get(engine.name)
    return bool(expected and outcome is not None and outcome.backend not in (None, expected))


def refuse_fallback(engine: Engine, surface: str, query: str, outcome: Outcome | None) -> None:
    """Scores mean nothing when another backend answered."""
    if other_backend(engine, outcome):
        sys.exit(f"{engine.name} answered {surface} {query!r} with X-Search-Backend: {outcome.backend}, not "
                 f"{EXPECTED_BACKENDS[engine.name]}, so its scores would measure another search. Refusing to score it: wait until "
                 "the engine's index is ready, then run again.")


def run_requests(engine: Engine, requests: list[tuple[str, str]], warmup: bool, concurrency: int) -> dict:
    """Sequential timed pass, after a concurrent warm-up pass for local engines."""
    warmup_backends = collections.Counter()
    if warmup:
        with concurrent.futures.ThreadPoolExecutor(concurrency) as pool:
            for request, outcome in zip(requests, pool.map(lambda request: engine.request(*request), requests)):
                refuse_fallback(engine, *request, outcome)
                warmup_backends[outcome.backend or ("error" if outcome.error else "none")] += 1
    outcomes = {}
    retries = []
    for number, (surface, query) in enumerate(requests, start=1):
        outcome = engine.request(surface, query)
        # A timeout opens the extension's circuit breaker for 30 s; ask again after it closes
        # rather than score the fallback's answer
        for _ in range(3):
            if not other_backend(engine, outcome):
                break
            retries.append(f"{surface} {query}")
            print(f"  {engine.name}: {surface} {query!r} answered by {outcome.backend}, asking again in 31 s",
                  file=sys.stderr)
            time.sleep(31)
            outcome = engine.request(surface, query)
        refuse_fallback(engine, surface, query, outcome)
        outcomes[(surface, query)] = outcome
        if number % 500 == 0:
            print(f"  {engine.name}: {number}/{len(requests)} requests", file=sys.stderr)
    return {"outcomes": outcomes, "warmup_backends": dict(warmup_backends), "retries": retries}


def live_engine(wiki: str, live_base: str | None, depth: int, per_minute: float, cached_only: bool) -> Engine:
    base = live_base or WIKIS[wiki]["live"]
    cache = os.path.join(DATA_DIR, "cache", urllib.parse.urlsplit(base).hostname)
    return Engine("cirrus-live", base, "/w/api.php", "/w/index.php", None, LiveClient(cache, per_minute, cached_only),
                  {}, depth, live=True)


def throughput(engine: Engine, surface: str, queries: list[str], seconds: float, concurrency: int) -> dict:
    stop = time.monotonic() + seconds
    latencies = []
    backends = collections.Counter()
    errors = 0
    lock = threading.Lock()

    def worker(offset: int) -> None:
        nonlocal errors
        index = offset
        while time.monotonic() < stop:
            outcome = engine.request(surface, queries[index % len(queries)])
            index += concurrency
            with lock:
                if outcome.error:
                    errors += 1
                else:
                    latencies.append(outcome.elapsed * 1000)
                    backends[outcome.backend or "none"] += 1

    started = time.monotonic()
    threads = [threading.Thread(target=worker, args=(offset,)) for offset in range(concurrency)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    duration = time.monotonic() - started
    return {
        "concurrency": concurrency, "seconds": round(duration, 1), "requests": len(latencies), "errors": errors,
        "qps": round(len(latencies) / duration, 1),
        "p50_ms": round(percentile(latencies, 0.5) or 0, 1), "p95_ms": round(percentile(latencies, 0.95) or 0, 1),
        "backends": dict(backends),
    }


def dedupe(titles: list) -> list:
    seen = set()
    ordered = []
    for title in titles:
        if title is not None and title not in seen:
            seen.add(title)
            ordered.append(title)
    return ordered


def score_group(records: list[dict], graded: bool) -> dict:
    count = len(records)
    if not count:
        return {}
    summary = {
        "n": count,
        "success@1": sum(1 for r in records if r["rr"] == 1.0) / count,
        "mrr@10": sum(r["rr"] for r in records) / count,
        "recall@10": sum(r["recall"] for r in records) / count,
        # What the engine returned, before cirrus-live's corpus filter, which "under10" covers
        "zero": sum(1 for r in records if not r["returned"]) / count,
        "errors": sum(1 for r in records if r.get("error")),
    }
    if graded:
        summary["ndcg@10"] = sum(r["ndcg"] for r in records) / count
        coverage = [r["judged"] for r in records if r["judged"] is not None]
        summary["judged@10"] = sum(coverage) / len(coverage) if coverage else None
    survivors = [r["survivors"] for r in records if r.get("survivors") is not None]
    if survivors:
        summary["under10"] = sum(1 for value in survivors if value < TOP) / len(survivors)
    if records[0]["surface"] == "go":
        summary["wrong"] = sum(1 for r in records if r["returned"] and r["rr"] < 1.0) / count
    if records[0]["class"] == "completion":
        by_length = collections.defaultdict(list)
        for r in records:
            by_length[r["prefix_length"]].append(r)
        mrr_by_length = {length: sum(r["rr"] for r in rs) / len(rs) for length, rs in sorted(by_length.items())}
        summary["mrr@10_by_length"] = mrr_by_length
        summary["mrr@10_over_lengths"] = sum(mrr_by_length.values()) / len(mrr_by_length)
        for bucket, low, high in PREFIX_BUCKETS:
            rs = [r for r in records if low <= r["prefix_length"] <= high]
            summary[f"success@1_{bucket}"] = sum(1 for r in rs if r["rr"] == 1.0) / len(rs) if rs else None
    return {key: round(value, 4) if isinstance(value, float) else value for key, value in summary.items()}


def record_key(record: dict) -> tuple:
    return (record["surface"], record["class"], record["query"], record.get("target_title", ""))


def primary_metric(query_class: str, surface: str) -> str:
    if query_class in GRADED_CLASSES:
        return "ndcg@10"
    if query_class == "completion":
        return "mrr@10_over_lengths"
    if surface == "go":
        return "success@1"
    return "mrr@10"


def fmt(value) -> str:
    return "–" if value is None else f"{value:.3f}"


def markdown(report: dict) -> str:
    meta = report["meta"]
    engines = meta["engines"]
    lines = [
        f"# Search benchmark {meta['label']} ({meta['wiki']})",
        "",
        f"{meta['started']}, commit `{meta['commit']}`. Cells are tune / holdout. "
        "MRR@10 for full text and completion of whole queries, success@1 for go, nDCG@10 for entity, "
        "and MRR@10 averaged over prefix lengths 2 to 10 for the completion class.",
    ]
    for warning in meta.get("warnings", []):
        lines += ["", f"**Warning: {warning}.**"]
    metrics = report["metrics"]
    for surface in SURFACE_ORDER:
        classes = sorted({key.split("|")[2] for key in metrics if key.split("|")[1] == surface})
        if not classes:
            continue
        columns = [engine for engine in engines if any(f"{engine}|{surface}|" in key for key in metrics)]
        lines += ["", f"## {surface}", "", "| class | metric | n | " + " | ".join(columns) + " |",
                  "|---|---|---|" + "---|" * len(columns)]
        for query_class in classes:
            metric = primary_metric(query_class, surface)
            n_tune = metrics.get(f"{columns[0]}|{surface}|{query_class}|tune", {}).get("n", 0)
            n_holdout = metrics.get(f"{columns[0]}|{surface}|{query_class}|holdout", {}).get("n", 0)
            cells = []
            for engine in columns:
                tune = metrics.get(f"{engine}|{surface}|{query_class}|tune", {})
                holdout = metrics.get(f"{engine}|{surface}|{query_class}|holdout", {})
                cell = f"{fmt(tune.get(metric))} / {fmt(holdout.get(metric))}"
                if (tune.get("n", 0), holdout.get("n", 0)) != (n_tune, n_holdout):
                    cell += f" (n {tune.get('n', 0)}/{holdout.get('n', 0)})"
                cells.append(cell)
            lines.append(f"| {query_class} | {metric} | {n_tune}/{n_holdout} | " + " | ".join(cells) + " |")
        paired = [query_class for query_class in classes
                  if any(f"{engine}|{surface}|{query_class}|paired" in metrics for engine in columns)]
        partial = any(metrics.get(f"{engine}|{surface}|{query_class}|all", {}).get("n") !=
                      metrics.get(f"{columns[0]}|{surface}|{query_class}|all", {}).get("n")
                      for engine in columns for query_class in classes)
        if paired and partial:
            lines += ["", f"{surface}, paired: only the evaluations every engine answered, all splits.", "",
                      "| class | metric | n | " + " | ".join(columns) + " |", "|---|---|---|" + "---|" * len(columns)]
            for query_class in paired:
                metric = primary_metric(query_class, surface)
                n = metrics.get(f"{columns[0]}|{surface}|{query_class}|paired", {}).get("n", 0)
                cells = [fmt(metrics.get(f"{engine}|{surface}|{query_class}|paired", {}).get(metric))
                         for engine in columns]
                lines.append(f"| {query_class} | {metric} | {n} | " + " | ".join(cells) + " |")

    completion_keys = [key for key in metrics if key.split("|")[2] == "completion"
                       and key.split("|")[3] in ("all", "paired")]
    if completion_keys:
        lines += ["", "## completion class: success@1 by prefix length", "",
                  "Rows marked paired count only the prefixes every engine answered.", "",
                  "| engine | surface | prefixes | " + " | ".join(bucket for bucket, _, _ in PREFIX_BUCKETS) + " |",
                  "|---|---|---|" + "---|" * len(PREFIX_BUCKETS)]
        for key in sorted(completion_keys, key=lambda key: (key.split("|")[3], key)):
            engine, surface, _, split = key.split("|")
            values = [fmt(metrics[key].get(f"success@1_{bucket}")) for bucket, _, _ in PREFIX_BUCKETS]
            label = f"{metrics[key]['n']}" + (" paired" if split == "paired" else "")
            lines.append(f"| {engine} | {surface} | {label} | " + " | ".join(values) + " |")

    lines += ["", "## Zero results, wrong go and errors (all splits)", "",
              "Zero: share of queries the engine answered with nothing (go: stayed on the search page), before "
              "cirrus-live's corpus filter. Wrong: go landed on another page, for cirrus-live also one outside "
              "the corpus. Under 10: cirrus-live queries with fewer than 10 results left after the corpus "
              "filter.", "",
              "| surface | class | engine | zero | wrong | errors | under 10 |", "|---|---|---|---|---|---|---|"]
    for key in sorted(metrics):
        if not key.endswith("|all"):
            continue
        engine, surface, query_class, _ = key.split("|")
        m = metrics[key]
        lines.append(f"| {surface} | {query_class} | {engine} | {fmt(m.get('zero'))} | {fmt(m.get('wrong'))} | "
                     f"{m.get('errors', 0)} | {fmt(m.get('under10'))} |")

    if report["latency"]:
        lines += ["", "## Latency (ms, sequential, client side on 127.0.0.1, p50 / p95 / p99)", "",
                  "| surface | " + " | ".join(report["latency"]) + " |", "|---|" + "---|" * len(report["latency"])]
        for surface in SURFACE_ORDER:
            cells = []
            for engine, by_surface in report["latency"].items():
                value = by_surface.get(surface)
                cells.append("–" if not value else f"{value['p50']} / {value['p95']} / {value['p99']}")
            if any(cell != "–" for cell in cells):
                lines.append(f"| {surface} | " + " | ".join(cells) + " |")
    measured = [value for by_surface in report["throughput"].values() for value in by_surface.values()]
    if measured:
        first = measured[0]
        lines += ["", f"## Throughput (concurrency {first['concurrency']}, {round(first['seconds'])} s)", "",
                  "| engine | surface | requests/s | p50 ms | p95 ms | errors | backends |", "|---|---|---|---|---|---|---|"]
        for engine, by_surface in report["throughput"].items():
            for surface, value in by_surface.items():
                lines.append(f"| {engine} | {surface} | {value['qps']} | {value['p50_ms']} | {value['p95_ms']} | "
                             f"{value['errors']} | {', '.join(f'{k} {v}' for k, v in value['backends'].items())} |")
    return "\n".join(lines) + "\n"


def wiki_state(client: LocalClient, api: str) -> dict:
    """What the dev wiki holds and whether Meilisearch serves it, to tell whether it changed during a run."""
    url = api + "?" + urllib.parse.urlencode({"action": "query", "meta": "siteinfo|meilisearchstatus",
                                              "siprop": "statistics", "format": "json", "formatversion": 2})
    try:
        data = json.loads(client.get(url).body)["query"]
    except Exception as error:  # reported as a warning, the run itself goes on
        return {"error": f"{type(error).__name__}: {error}"}
    status = data.get("meilisearchstatus", {})
    return {
        "articles": data["statistics"]["articles"],
        "wikipages": status.get("documents", {}).get("wikipages"),
        "documents": status.get("documents", {}).get("pages"),
        "ready": status.get("index", {}).get("ready"),
        "schema": status.get("index", {}).get("activeschema"),
        "building": status.get("index", {}).get("build") is not None,
        "backend": status.get("backend"),
    }


def run_warnings(before: dict, after: dict) -> list[str]:
    warnings = []
    if before.get("ready") is not True or before.get("backend") != "meilisearch":
        warnings.append(f"The index was not ready or not serving at the start: {before}")
    if before.get("building") or after.get("building"):
        warnings.append("A Sync build ran during the run, so latency includes its load")
    for key in ("articles", "wikipages", "documents", "schema"):
        if before.get(key) != after.get(key):
            warnings.append(f"The wiki changed during the run: {key} {before.get(key)} -> {after.get(key)}")
    return warnings


def git_commit() -> str:
    """HEAD of the extension, with "+changes" when files outside dev/ differ from it, because the dev
    wikis run the working tree."""
    try:
        commit = subprocess.run(["git", "-C", REPO_DIR, "rev-parse", "--short", "HEAD"], capture_output=True,
                                text=True, check=True).stdout.strip()
        changes = subprocess.run(["git", "-C", REPO_DIR, "status", "--porcelain", "--", ".", ":!dev"],
                                 capture_output=True, text=True, check=True).stdout.strip()
    except (OSError, subprocess.CalledProcessError):
        return "unknown"
    return commit + ("+changes" if changes else "")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--wiki", choices=sorted(WIKIS), default="en")
    parser.add_argument("--label", required=True)
    parser.add_argument("--engines", nargs="+", default=["meili", "database", "cirrus-live"])
    parser.add_argument("--classes", nargs="*", help="default: every file in dev/bench/queries/<wiki>/")
    parser.add_argument("--limit", type=int, help="first N queries of each class, for a quick check")
    parser.add_argument("--local-url", help="dev wiki base URL (default per wiki)")
    parser.add_argument("--api-path", default="/api.php")
    parser.add_argument("--index-path", default="/index.php")
    parser.add_argument("--rest-path", default="/rest.php")
    parser.add_argument("--cirrus-url", help="base URL of the dev wiki that runs CirrusSearch on the same database "
                                             "(default http://127.0.0.1:8092 for en)")
    parser.add_argument("--live-url", help="public wiki base URL (default per wiki)")
    parser.add_argument("--live-depth", type=int, default=500,
                        help="results fetched from cirrus-live before the corpus filter (default 500, the most "
                             "the API returns without an account; part of the cached URL)")
    parser.add_argument("--live-per-minute", type=float, default=6.0,
                        help="cirrus-live requests a minute (default 6; Wikimedia allows 10 without contact details)")
    parser.add_argument("--live-fetch", action="store_true",
                        help="fetch cirrus-live responses missing from the cache; by default cirrus-live scores only "
                             "the queries warm_live.py or earlier runs cached")
    parser.add_argument("--resolver", choices=["api", "dump"], default="api",
                        help="resolve titles through the dev wiki (default) or the simplewiki dump")
    parser.add_argument("--corpus", help="with --resolver dump: corpus titles, one per line")
    parser.add_argument("--throughput-seconds", type=float, default=30.0)
    parser.add_argument("--no-throughput", action="store_true")
    parser.add_argument("--no-latency", action="store_true",
                        help="score quality only: no warm-up pass, no latency and no throughput, for runs while "
                             "something else loads the machine")
    parser.add_argument("--concurrency", type=int, default=8)
    parser.add_argument("--out", default=os.path.join(BENCH_DIR, "results"))
    args = parser.parse_args()

    started = datetime.datetime.now(datetime.timezone.utc)
    local_base = args.local_url or WIKIS[args.wiki]["local"]
    live_base = args.live_url or WIKIS[args.wiki]["live"]
    local_client = LocalClient(local_base)
    engines = {}
    for name in args.engines:
        if name == "cirrus-local":
            cirrus_base = args.cirrus_url or WIKIS[args.wiki]["cirrus"]
            if not cirrus_base:
                sys.exit(f"no cirrus-local wiki for {args.wiki}; pass --cirrus-url")
            engines[name] = Engine(name, cirrus_base, args.api_path, args.index_path, args.rest_path,
                                   LocalClient(cirrus_base), {}, TOP, live=False)
        elif name in LOCAL_ENGINES:
            extra = {"searchengine": "database"} if name == "database" else {}
            engines[name] = Engine(name, local_base, args.api_path, args.index_path, args.rest_path, local_client,
                                   extra, TOP, live=False, title_matches_first=name == "database")
        elif name == "cirrus-live":
            engines[name] = live_engine(args.wiki, live_base, args.live_depth, args.live_per_minute,
                                        cached_only=not args.live_fetch)
        else:
            sys.exit(f"unknown engine {name}")

    if args.resolver == "api":
        resolver = ApiResolver(local_base + args.api_path, local_client)
    else:
        resolver = DumpResolver(args.corpus)

    local_runs = any(name in LOCAL_ENGINES for name in engines)
    state_before = wiki_state(local_client, local_base + args.api_path) if local_runs else {}

    query_dir = os.path.join(BENCH_DIR, "queries", args.wiki)
    items, fingerprints = load_items(query_dir, args.classes, args.limit)
    resolver.resolve_many({title for item in items for title in item["targets"]})
    dropped_targets = 0
    for item in items:
        resolved = {}
        for title, grade in item["targets"].items():
            target = resolver.resolve(title)
            if target is None:
                dropped_targets += 1
                continue
            resolved[target] = max(grade, resolved.get(target, grade))
        item["targets"] = resolved
    items = [item for item in items if any(grade > 0 for grade in item["targets"].values())]
    print(f"{len(items)} evaluations, {dropped_targets} targets not in the corpus dropped", file=sys.stderr)

    outcomes = {}
    latency = {}
    retries = {}
    for name, engine in engines.items():
        requests = sorted({(item["surface"], item["query"]) for item in items if item["surface"] in engine.surfaces()})
        print(f"{name}: {len(requests)} distinct requests", file=sys.stderr)
        result = run_requests(engine, requests, warmup=not engine.live and not args.no_latency, concurrency=4)
        outcomes[name] = result["outcomes"]
        if result["retries"]:
            retries[name] = result["retries"]
        if engine.live:
            missing = sum(1 for outcome in result["outcomes"].values() if outcome is None)
            print(f"{name}: {engine.client.fetched} fetched, {missing} not cached and skipped", file=sys.stderr)
        if engine.live or args.no_latency:
            continue
        latency[name] = {}
        for surface in SURFACE_ORDER:
            values = [outcome.elapsed * 1000 for (s, _), outcome in result["outcomes"].items()
                      if s == surface and outcome and outcome.elapsed is not None and not outcome.error]
            if values:
                latency[name][surface] = {"n": len(values), "p50": round(percentile(values, 0.5), 1),
                                          "p95": round(percentile(values, 0.95), 1),
                                          "p99": round(percentile(values, 0.99), 1),
                                          "warmup_backends": result["warmup_backends"]}

    resolver.resolve_many({title for by_request in outcomes.values() for outcome in by_request.values()
                           if outcome for title in outcome.titles})
    records = []
    for name, engine in engines.items():
        for item in items:
            if item["surface"] not in engine.surfaces():
                continue
            outcome = outcomes[name][(item["surface"], item["query"])]
            if outcome is None:
                continue
            resolved = [resolver.resolve(title) for title in outcome.titles]
            if engine.live:
                results = dedupe(resolved)
                survivors = len(results)
            else:
                results = dedupe([r if r is not None else raw for r, raw in zip(resolved, outcome.titles)])
                survivors = None
            results = results[:TOP]
            targets = item["targets"]
            record = {
                "engine": name, "surface": item["surface"], "class": item["class"], "split": item["split"],
                "query": item["query"], "targets": targets, "results": results, "returned": len(outcome.titles),
                "rr": reciprocal_rank(results, targets), "recall": recall(results, targets),
                "ms": round(outcome.elapsed * 1000, 1) if outcome.elapsed and not engine.live else None,
                "backend": outcome.backend,
            }
            if item["class"] == "completion":
                record["target_title"] = item["target_title"]
                record["prefix_length"] = item["prefix_length"]
            if item["class"] in GRADED_CLASSES:
                record["ndcg"] = ndcg(results, targets)
                record["judged"] = judged(results, targets)
            if survivors is not None:
                record["survivors"] = survivors
            if outcome.rewritten:
                record["rewritten"] = outcome.rewritten
            if outcome.error:
                record["error"] = outcome.error
            records.append(record)

    # "paired": the evaluations every engine of the run answered, for a like-for-like comparison
    # when cirrus-live covers only part of the set
    answered = collections.Counter(record_key(record) for record in records)
    metrics = {}
    groups = collections.defaultdict(list)
    for record in records:
        splits = [record["split"], "all"]
        if len(engines) > 1 and answered[record_key(record)] == len(
                [engine for engine in engines.values() if record["surface"] in engine.surfaces()]):
            splits.append("paired")
        for split in splits:
            groups[(record["engine"], record["surface"], record["class"], split)].append(record)
    for (engine, surface, query_class, split), group in sorted(groups.items()):
        metrics[f"{engine}|{surface}|{query_class}|{split}"] = score_group(group, query_class in GRADED_CLASSES)

    throughput_results = {}
    if not args.no_throughput and not args.no_latency:
        for name, engine in engines.items():
            if engine.live:
                continue
            throughput_results[name] = {}
            for surface in ("fulltext", "completion"):
                queries = sorted({item["query"] for item in items if item["surface"] == surface})
                if queries:
                    print(f"{name}: throughput on {surface}", file=sys.stderr)
                    result = throughput(engine, surface, queries, args.throughput_seconds, args.concurrency)
                    others = {backend: count for backend, count in result["backends"].items()
                              if backend not in ("none", EXPECTED_BACKENDS[name])}
                    if others:
                        print(f"{name} throughput on {surface} was answered by {others}; dropping it", file=sys.stderr)
                        continue
                    throughput_results[name][surface] = result

    state_after = wiki_state(local_client, local_base + args.api_path) if local_runs else {}
    warnings = run_warnings(state_before, state_after) if local_runs else []
    for name, asked_again in retries.items():
        warnings.append(f"{name} answered {len(asked_again)} requests from another backend, which were asked "
                        "again after the circuit breaker closed and scored on the engine's own answer")
    for warning in warnings:
        print(f"WARNING: {warning}", file=sys.stderr)

    corpus_path = os.path.join(REPO_DIR, "dev", "data", CORPUS_DUMPS[args.wiki], "corpus", "titles.tsv")
    report = {
        "meta": {
            "label": args.label, "wiki": args.wiki, "started": started.isoformat(timespec="seconds"),
            "finished": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds"),
            "commit": git_commit(), "engines": list(engines), "local_url": local_base, "live_url": live_base,
            "live_depth": args.live_depth, "resolver": args.resolver, "limit": args.limit,
            "latency_measured": not args.no_latency,
            "cirrus_url": engines["cirrus-local"].api if "cirrus-local" in engines else None,
            "query_files": fingerprints,
            "corpus": file_fingerprint(corpus_path) if os.path.exists(corpus_path) else None,
            "dropped_targets": dropped_targets,
            "wiki_before": state_before, "wiki_after": state_after, "warnings": warnings, "retries": retries,
        },
        "metrics": metrics,
        "latency": latency,
        "throughput": throughput_results,
        "records": records,
    }
    os.makedirs(args.out, exist_ok=True)
    stem = os.path.join(args.out, started.strftime("%Y%m%dT%H%M%SZ") + "-" + args.label)
    with open(stem + ".json", "w", encoding="utf-8") as out:
        json.dump(report, out, ensure_ascii=False, indent=1)
    with open(stem + ".md", "w", encoding="utf-8") as out:
        out.write(markdown(report))
    print(f"wrote {stem}.json and .md", file=sys.stderr)


if __name__ == "__main__":
    main()
