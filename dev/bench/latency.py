#!/usr/bin/env python3
"""Interleaved latency of several engines on the same queries.

Sends each query to every engine in turn, so all engines see the same load on a shared machine,
and reports p50, p95 and p99 per engine and surface after one warm-up pass. Uses the query files
in dev/bench/queries/<wiki>/. Engines are given as name=URL, where the URL is a wiki's base URL,
optionally with extra query parameters after a "?", for example
database=http://127.0.0.1:8090?searchengine=database.

    python3 -I dev/bench/latency.py --engine meili=http://127.0.0.1:8090 \\
        --engine database=http://127.0.0.1:8090?searchengine=database --queries 300
"""
import argparse
import csv
import json
import os
import random
import statistics
import time
import urllib.parse
import urllib.request

BENCH_DIR = os.path.dirname(os.path.abspath(__file__))
OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}))


def load_queries(wiki, classes, count, seed):
    queries = []
    for name in classes:
        path = os.path.join(BENCH_DIR, "queries", wiki, name + ".tsv")
        with open(path, encoding="utf-8") as handle:
            queries += [row["query"] for row in csv.DictReader(handle, delimiter="\t")]
    random.Random(seed).shuffle(queries)
    return queries[:count]


def url_for(base, surface, query):
    base, _, extra = base.partition("?")
    params = dict(urllib.parse.parse_qsl(extra))
    if surface == "fulltext":
        params.update(action="query", list="search", srsearch=query, srwhat="text", srlimit="20",
                      format="json", formatversion="2")
    else:
        params.update(action="opensearch", search=query, limit="10", format="json")
    return base + "/api.php?" + urllib.parse.urlencode(params)


def timed_get(url):
    start = time.perf_counter()
    with OPENER.open(url, timeout=30) as response:
        response.read()
        backend = response.headers.get("X-Search-Backend", "")
    return (time.perf_counter() - start) * 1000, backend


def percentile(values, share):
    ordered = sorted(values)
    return ordered[min(len(ordered) - 1, int(share * len(ordered)))]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--wiki", default="en")
    parser.add_argument("--engine", action="append", required=True, help="name=base URL[?extra params]")
    parser.add_argument("--queries", type=int, default=300)
    parser.add_argument("--seed", type=int, default=1)
    parser.add_argument("--out", help="write the result as JSON to this file")
    args = parser.parse_args()
    engines = [tuple(spec.split("=", 1)) for spec in args.engine]
    surfaces = {
        "fulltext": load_queries(args.wiki, ["anchor", "entity", "title-typo", "body-phrase"], args.queries, args.seed),
        "completion": load_queries(args.wiki, ["completion", "title-typo", "anchor"], args.queries, args.seed),
    }
    result = {}
    for surface, queries in surfaces.items():
        timings = {name: [] for name, _ in engines}
        backends = {name: {} for name, _ in engines}
        for warm_up in (True, False):
            for query in queries:
                for name, base in engines:
                    ms, backend = timed_get(url_for(base, surface, query))
                    if not warm_up:
                        timings[name].append(ms)
                        backends[name][backend] = backends[name].get(backend, 0) + 1
        for name, values in timings.items():
            result.setdefault(surface, {})[name] = {
                "n": len(values),
                "p50_ms": round(statistics.median(values), 1),
                "p95_ms": round(percentile(values, 0.95), 1),
                "p99_ms": round(percentile(values, 0.99), 1),
                "backends": backends[name],
            }
    print(json.dumps(result, indent=1))
    if args.out:
        with open(args.out, "w", encoding="utf-8") as handle:
            json.dump(result, handle, indent=1)


if __name__ == "__main__":
    main()
