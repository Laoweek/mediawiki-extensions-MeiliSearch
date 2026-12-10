"""Shared by the benchmark scripts: the dump's page table, query files, splits and metrics."""

import collections
import csv
import hashlib
import math
import os
import urllib.parse

BENCH_DIR = os.path.dirname(os.path.abspath(__file__))
REPO_DIR = os.path.dirname(os.path.dirname(BENCH_DIR))
DATA_DIR = os.path.join(REPO_DIR, "dev", "data", "bench")

TOP = 10


def title_batches(titles: list[str], max_titles: int = 50, max_bytes: int = 4000):
    """Lists of titles for one API request each, short enough for a URL."""
    batch, size = [], 0
    for title in titles:
        length = len(urllib.parse.quote(title)) + 3
        if batch and (len(batch) == max_titles or size + length > max_bytes):
            yield batch
            batch, size = [], 0
        batch.append(title)
        size += length
    if batch:
        yield batch


def stable_unit(*parts: str) -> float:
    """A number in (0, 1) that depends only on the parts."""
    digest = hashlib.sha1("\x1f".join(parts).encode("utf-8")).digest()
    return (int.from_bytes(digest[:8], "big") + 1) / (2**64 + 2)


def split_of(key: str) -> str:
    return "tune" if hashlib.sha1(key.encode("utf-8")).digest()[0] % 2 == 0 else "holdout"


class Pages:
    """Main-namespace pages of the dump: articles, redirects and disambiguation pages."""

    def __init__(self, extract_dir: str):
        self.articles: dict[str, int] = {}
        self.redirects: dict[str, str] = {}
        self.disambiguation: set[str] = set()
        with open(os.path.join(extract_dir, "pages.tsv"), encoding="utf-8") as pages:
            for line in pages:
                title, page_id, target, disambiguation = line.rstrip("\n").split("\t")
                if target:
                    self.redirects[title] = target
                else:
                    self.articles[title] = int(page_id)
                    if disambiguation == "1":
                        self.disambiguation.add(title)

    def resolve(self, title: str) -> str | None:
        """The article a title leads to after at most three redirects, or None."""
        for _ in range(4):
            if title in self.articles:
                return title
            title = self.redirects.get(title)
            if title is None:
                return None
        return None

    def redirects_to(self) -> dict[str, list[str]]:
        names = collections.defaultdict(list)
        for redirect in self.redirects:
            target = self.resolve(redirect)
            if target:
                names[target].append(redirect)
        return names


def read_corpus(path: str) -> set[str]:
    """Article titles from a file with one title per line, or from dev/corpus/select.py's titles.tsv,
    whose `type` column marks articles with types starting with "article"."""
    titles = set()
    with open(path, encoding="utf-8") as file:
        header = file.readline().rstrip("\n").split("\t")
        has_header = header[0].strip().lower() in ("title", "page_title")
        type_column = header.index("type") if has_header and "type" in header else None
        lines = file if has_header else [("\t".join(header) + "\n"), *file]
        for line in lines:
            fields = line.rstrip("\n").split("\t")
            if type_column is not None and not fields[type_column].startswith("article"):
                continue
            if fields[0].strip():
                titles.add(fields[0].strip().replace("_", " "))
    return titles


def parse_targets(field: str) -> dict[str, int]:
    """`A|B=2|C=0` as {title: grade}; a title without a grade has grade 1."""
    targets = {}
    for part in field.split("|"):
        part = part.strip()
        if not part:
            continue
        title, grade = part, 1
        if "=" in part:
            head, _, tail = part.rpartition("=")
            if tail.strip().isdigit():
                title, grade = head.strip(), int(tail)
        targets[title] = max(grade, targets.get(title, grade))
    return targets


def format_targets(targets: dict[str, int], graded: bool) -> str:
    if not graded:
        return "|".join(targets)
    return "|".join(f"{title}={grade}" for title, grade in targets.items())


def read_queries(path: str) -> list[dict]:
    with open(path, encoding="utf-8", newline="") as file:
        rows = list(csv.DictReader(file, delimiter="\t", quoting=csv.QUOTE_NONE))
    for row in rows:
        row["targets"] = parse_targets(row["targets"])
    return rows


def write_queries(path: str, rows: list[dict], graded: bool = False) -> None:
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8", newline="") as file:
        file.write("query\ttargets\tsplit\n")
        for row in rows:
            file.write(f"{row['query']}\t{format_targets(row['targets'], graded)}\t{row['split']}\n")


def sample_queries(rows: list[dict], seed: str, name: str, size: int | None, weighted: bool = False) -> list[dict]:
    """Up to size distinct queries in a fixed pseudo-random order. Weighted samples without
    replacement by each row's weight (Efraimidis and Spirakis)."""
    if weighted:
        rows = sorted(rows, key=lambda row: math.log(stable_unit(seed, name, row["query"])) / row["weight"],
                      reverse=True)
    else:
        rows = sorted(rows, key=lambda row: stable_unit(seed, name, row["query"]))
    seen = set()
    chosen = []
    for row in rows:
        if row["query"] in seen:
            continue
        seen.add(row["query"])
        chosen.append({"query": row["query"], "targets": row["targets"], "split": split_of(row["query"])})
        if size is not None and len(chosen) >= size:
            break
    return chosen


def file_fingerprint(path: str) -> str:
    with open(path, "rb") as file:
        return hashlib.sha1(file.read()).hexdigest()[:12]


# Metrics. `results` are resolved, deduplicated titles in rank order; `targets` maps titles to
# grades, where grade 0 means judged not relevant.


def reciprocal_rank(results: list[str], targets: dict[str, int], depth: int = TOP) -> float:
    for position, title in enumerate(results[:depth], start=1):
        if targets.get(title, 0) > 0:
            return 1.0 / position
    return 0.0


def recall(results: list[str], targets: dict[str, int], depth: int = TOP) -> float:
    relevant = {title for title, grade in targets.items() if grade > 0}
    if not relevant:
        return 0.0
    return len(relevant.intersection(results[:depth])) / len(relevant)


def ndcg(results: list[str], targets: dict[str, int], depth: int = TOP) -> float:
    """Linear gain and log2 discount, as trec_eval computes ndcg_cut."""
    gains = [targets.get(title, 0) for title in results[:depth]]
    dcg = sum(gain / math.log2(position + 1) for position, gain in enumerate(gains, start=1))
    ideal = sorted((grade for grade in targets.values() if grade > 0), reverse=True)[:depth]
    idcg = sum(gain / math.log2(position + 1) for position, gain in enumerate(ideal, start=1))
    return dcg / idcg if idcg else 0.0


def judged(results: list[str], targets: dict[str, int], depth: int = TOP) -> float | None:
    shown = results[:depth]
    if not shown:
        return None
    return sum(1 for title in shown if title in targets) / len(shown)


def percentile(values: list[float], share: float) -> float | None:
    if not values:
        return None
    ordered = sorted(values)
    index = min(len(ordered) - 1, max(0, math.ceil(share * len(ordered)) - 1))
    return ordered[index]
