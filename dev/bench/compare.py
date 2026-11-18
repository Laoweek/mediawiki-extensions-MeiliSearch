#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# ///
"""Compare two benchmark results of run.py: metric deltas per surface, class and split, and the
queries that got worse or better.

  python3 -I dev/bench/compare.py results/A.json results/B.json [--engine meili] [--engine-b meili]

B minus A: a positive delta means B is better. Per query, the score is nDCG@10 for graded classes
and the reciprocal rank otherwise.
"""

import argparse
import json
import os
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from run import GRADED_CLASSES, SURFACE_ORDER, primary_metric  # noqa: E402

def load(path: str) -> dict:
    with open(path, encoding="utf-8") as file:
        return json.load(file)


def query_key(record: dict) -> tuple:
    return (record["surface"], record["class"], record["query"], record.get("target_title", ""))


def query_score(record: dict) -> float:
    return record["ndcg"] if record["class"] in GRADED_CLASSES else record["rr"]


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("a")
    parser.add_argument("b")
    parser.add_argument("--engine", default="meili", help="engine of A to compare (default meili)")
    parser.add_argument("--engine-b", help="engine of B (default: same as --engine)")
    parser.add_argument("--top", type=int, default=20, help="queries listed per direction")
    args = parser.parse_args()
    engine_a, engine_b = args.engine, args.engine_b or args.engine

    a, b = load(args.a), load(args.b)
    for name in sorted(set(a["meta"]["query_files"]) | set(b["meta"]["query_files"])):
        if a["meta"]["query_files"].get(name) != b["meta"]["query_files"].get(name):
            print(f"warning: the query file of {name} differs between the runs, so its deltas mix two query sets")
    if a["meta"].get("corpus") != b["meta"].get("corpus"):
        print("warning: the corpus differs between the runs")
    if a["meta"].get("limit") != b["meta"].get("limit"):
        print("warning: the runs used different --limit values")

    print(f"\n# {b['meta']['label']} ({engine_b}) minus {a['meta']['label']} ({engine_a})\n")
    print("Primary metric per split as A → B (delta), and the change in the share of queries with no result. "
          "(n A/B) marks cells whose query counts differ, which compare different subsets, as with cirrus-live's "
          "cache; use the paired tables of one run for those.\n")
    print("| surface | class | metric | tune | holdout | zero results |")
    print("|---|---|---|---|---|---|")
    rows = sorted({tuple(key.split("|")[1:3]) for key in b["metrics"] if key.startswith(engine_b + "|")},
                  key=lambda row: (SURFACE_ORDER.index(row[0]), row[1]))
    for surface, query_class in rows:
        metric = primary_metric(query_class, surface)
        cells = []
        for split in ("tune", "holdout", "all"):
            value_a = a["metrics"].get(f"{engine_a}|{surface}|{query_class}|{split}", {})
            value_b = b["metrics"].get(f"{engine_b}|{surface}|{query_class}|{split}", {})
            key = "zero" if split == "all" else metric
            if value_a.get(key) is None or value_b.get(key) is None:
                cells.append("–")
                continue
            cell = f"{value_a[key]:.3f} → {value_b[key]:.3f} ({value_b[key] - value_a[key]:+.3f})"
            if value_a.get("n") != value_b.get("n"):
                cell += f" (n {value_a.get('n')}/{value_b.get('n')})"
            cells.append(cell)
        print(f"| {surface} | {query_class} | {metric} | " + " | ".join(cells) + " |")

    records_a = {query_key(r): r for r in a["records"] if r["engine"] == engine_a}
    changes = []
    for record_b in b["records"]:
        if record_b["engine"] != engine_b:
            continue
        record_a = records_a.get(query_key(record_b))
        if record_a is None:
            continue
        delta = query_score(record_b) - query_score(record_a)
        if delta:
            changes.append((delta, record_a, record_b))

    for title, chosen in (("Worse", sorted(changes, key=lambda c: c[0])[: args.top]),
                          ("Better", sorted(changes, key=lambda c: -c[0])[: args.top])):
        chosen = [change for change in chosen if (change[0] < 0) == (title == "Worse")]
        print(f"\n## {title}: {len(chosen)} of {sum(1 for c in changes if (c[0] < 0) == (title == 'Worse'))}\n")
        for delta, record_a, record_b in chosen:
            target = record_b.get("target_title") or " | ".join(t for t, g in record_b["targets"].items() if g > 0)
            print(f"- {record_b['surface']} {record_b['class']} ({record_b['split']}) `{record_b['query']}` "
                  f"{delta:+.2f}, expected {target[:120]}")
            print(f"  - A: {' | '.join(record_a['results'][:3]) or 'nothing'}")
            print(f"  - B: {' | '.join(record_b['results'][:3]) or 'nothing'}")


if __name__ == "__main__":
    main()
