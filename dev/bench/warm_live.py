#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# ///
"""Fill the cirrus-live cache with the responses run.py needs, slowly enough for Wikimedia's limit.

Wikimedia allows clients without contact details in the User-Agent 10 API requests a minute, so a
whole English set (several thousand requests) takes hours. This script fetches in rounds: each
round adds the next query of every class and surface (all prefixes of one target for the
completion class), so the cache covers every class evenly when it stops. Stop it any time; it
continues where it left off. run.py then scores cirrus-live on the cached queries.

  python3 -I dev/bench/warm_live.py --wiki en --hours 9
"""

import argparse
import collections
import os
import sys
import time

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from benchlib import BENCH_DIR  # noqa: E402
from run import load_items, live_engine  # noqa: E402


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--wiki", default="en")
    parser.add_argument("--classes", nargs="*")
    parser.add_argument("--surfaces", nargs="*", default=["fulltext", "go", "completion"])
    parser.add_argument("--live-url")
    parser.add_argument("--live-depth", type=int, default=500, help="must match run.py --live-depth")
    parser.add_argument("--per-minute", type=float, default=6.0)
    parser.add_argument("--hours", type=float, default=9.0, help="stop after this long")
    args = parser.parse_args()

    engine = live_engine(args.wiki, args.live_url, args.live_depth, args.per_minute, cached_only=False)
    items, _ = load_items(os.path.join(BENCH_DIR, "queries", args.wiki), args.classes, None)

    # One list of units per class and surface, in file order; a unit is the requests of one query
    lists = collections.defaultdict(list)
    for item in items:
        if item["surface"] not in args.surfaces:
            continue
        units = lists[(item["class"], item["surface"])]
        unit_key = item.get("target_title", item["query"])
        if not units or units[-1][0] != unit_key:
            units.append((unit_key, []))
        units[-1][1].append((item["surface"], item["query"]))

    order = []
    seen = set()
    for rank in range(max(len(units) for units in lists.values())):
        for key in sorted(lists):
            if rank < len(lists[key]):
                for request in lists[key][rank][1]:
                    if request not in seen:
                        seen.add(request)
                        order.append(request)

    pending = [request for request in order
               if not os.path.exists(engine.client.path(engine.request_url(*request)))]
    print(f"{len(order)} requests, {len(order) - len(pending)} cached, {len(pending)} to fetch "
          f"(about {len(pending) / args.per_minute / 60:.1f} hours)", file=sys.stderr, flush=True)
    deadline = time.monotonic() + args.hours * 3600
    errors = 0
    for number, (surface, query) in enumerate(pending, start=1):
        if time.monotonic() > deadline:
            print(f"stopped at the deadline after {number - 1} requests", file=sys.stderr)
            break
        outcome = engine.request(surface, query)
        if outcome is not None and outcome.error:
            errors += 1
            print(f"error: {surface} {query!r}: {outcome.error}", file=sys.stderr, flush=True)
        if number % 50 == 0:
            print(f"{time.strftime('%H:%M:%S')} {number}/{len(pending)} fetched, {errors} errors",
                  file=sys.stderr, flush=True)
    else:
        print(f"done: {len(pending)} fetched, {errors} errors", file=sys.stderr)


if __name__ == "__main__":
    main()
