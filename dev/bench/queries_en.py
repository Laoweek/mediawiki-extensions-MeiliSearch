#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# ///
"""Build the English query sets from the simplewiki dump extract (see extract.py).

  entity  map DBpedia-Entity v2 queries and qrels to simplewiki titles, write the entity pool
          and dev/corpus/simplewiki/include.txt
  pools   write candidate pools for every other class from the whole dump
  select  keep the candidates whose targets are in the corpus, sample each class with a fixed
          seed and write dev/bench/queries/en/<class>.tsv

Run with `python3 -I`: the dump and the DBpedia files are untrusted and only parsed as data.
"""

import argparse
import collections
import json
import math
import os
import re
import sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from benchlib import (  # noqa: E402
    BENCH_DIR,
    DATA_DIR,
    REPO_DIR,
    Pages,
    format_targets,
    read_corpus,
    parse_targets,
    split_of,
    stable_unit,
)
from wikitext import REMOVED, STOPWORDS, WORD, loose_key, strip_diacritics  # noqa: E402

SEED = "meilisearch-bench-1"
EXTRACT_DIR = os.path.join(DATA_DIR, "simplewiki")
POOL_DIR = os.path.join(DATA_DIR, "pools", "en")
DBPEDIA_DIR = os.path.join(DATA_DIR, "dbpedia-entity")
INCLUDE_PATH = os.path.join(REPO_DIR, "dev", "corpus", "simplewiki", "include.txt")
QUERY_DIR = os.path.join(BENCH_DIR, "queries", "en")

# Queries per class after the corpus filter; completion counts target pages, each expanded into
# its prefixes by the runner; None keeps every query
SIZES = {
    "title-exact": 150,
    "title-typo": 250,
    "title-lower-punct": 250,
    "anchor": 250,
    "body-phrase": 250,
    "completion": 120,
    "entity": None,
}
GRADED = {"entity"}

KEYBOARD_ROWS = ["qwertyuiop", "asdfghjkl", "zxcvbnm"]


def keyboard_neighbours() -> dict[str, str]:
    position = {char: (row, column) for row, keys in enumerate(KEYBOARD_ROWS) for column, char in enumerate(keys)}
    neighbours = {}
    for char, (row, column) in position.items():
        near = []
        for other, (other_row, other_column) in position.items():
            if other != char and abs(other_row - row) <= 1 and abs(other_column - column) <= 1:
                near.append(other)
        neighbours[char] = "".join(sorted(near))
    return neighbours


NEIGHBOURS = keyboard_neighbours()


def write_pool(name: str, rows: list[dict]) -> None:
    os.makedirs(POOL_DIR, exist_ok=True)
    with open(os.path.join(POOL_DIR, f"{name}.jsonl"), "w", encoding="utf-8") as out:
        for row in rows:
            out.write(json.dumps(row, ensure_ascii=False) + "\n")
    print(f"{name}: {len(rows)} candidates", file=sys.stderr)


def read_pool(name: str) -> list[dict]:
    with open(os.path.join(POOL_DIR, f"{name}.jsonl"), encoding="utf-8") as pool:
        return [json.loads(line) for line in pool]


# entity


def dbpedia_title(entity: str) -> str:
    name = entity.strip().removeprefix("<dbpedia:").removesuffix(">")
    return name.replace("_", " ")


def build_entity(pages: Pages) -> None:
    queries = {}
    with open(os.path.join(DBPEDIA_DIR, "queries-v2.txt"), encoding="utf-8") as file:
        for line in file:
            query_id, _, text = line.rstrip("\n").partition("\t")
            queries[query_id] = text.strip()

    grades: dict[str, dict[str, int]] = collections.defaultdict(dict)
    counts = collections.Counter()
    with open(os.path.join(DBPEDIA_DIR, "qrels-v2.txt"), encoding="utf-8") as file:
        for line in file:
            query_id, _, entity, grade = line.rstrip("\n").split("\t")
            grade = int(grade)
            counts["qrels"] += 1
            counts["relevant qrels"] += grade > 0
            name = dbpedia_title(entity)
            title = pages.resolve(name[:1].upper() + name[1:]) if name else None
            if title is None:
                continue
            if title in pages.disambiguation:
                counts["mapped to a disambiguation page"] += 1
                continue
            counts["qrels mapped"] += 1
            counts["relevant qrels mapped"] += grade > 0
            judged = grades[query_id]
            judged[title] = max(grade, judged.get(title, grade))

    rows = []
    include = set()
    for query_id, text in queries.items():
        judged = grades.get(query_id, {})
        relevant = {title: grade for title, grade in judged.items() if grade > 0}
        if not relevant:
            continue
        ordered = dict(sorted(judged.items(), key=lambda item: (-item[1], item[0])))
        rows.append({"query": text, "id": query_id, "targets": ordered})
        include.update(relevant)
    write_pool("entity", rows)

    os.makedirs(os.path.dirname(INCLUDE_PATH), exist_ok=True)
    with open(INCLUDE_PATH, "w", encoding="utf-8") as out:
        for title in sorted(include):
            out.write(title + "\n")
    kept_relevant = sum(sum(1 for grade in row["targets"].values() if grade > 0) for row in rows)
    print(json.dumps({
        "queries": len(queries),
        "queries kept": len(rows),
        **counts,
        "relevant qrels in kept queries": kept_relevant,
        "titles in include.txt": len(include),
    }, indent=1), file=sys.stderr)


# shared helpers for the title classes


def name_keys(pages: Pages) -> dict[str, set[str]]:
    """loose_key of every title and redirect -> the articles they lead to."""
    keys = collections.defaultdict(set)
    for title in pages.articles:
        keys[loose_key(title)].add(title)
    for redirect in pages.redirects:
        target = pages.resolve(redirect)
        if target:
            keys[loose_key(redirect)].add(target)
    return keys


def load_df() -> dict[str, int]:
    df = {}
    with open(os.path.join(EXTRACT_DIR, "df.tsv"), encoding="utf-8") as file:
        for line in file:
            word, count = line.rstrip("\n").split("\t")
            df[word] = int(count)
    return df


def candidate_articles(pages: Pages) -> list[str]:
    return [title for title in pages.articles if title not in pages.disambiguation]


def unambiguous(title: str, keys: dict[str, set[str]]) -> bool:
    return keys.get(loose_key(title), set()) <= {title}


# title-typo


def typo_variants(word: str) -> list[tuple[str, str]]:
    """Typos that keep the first letter: adjacent swap, dropped letter, keyboard neighbour."""
    variants = []
    lower = word.lower()
    for i in range(1, len(word) - 1):
        if lower[i] != lower[i + 1]:
            variants.append(("swap", word[:i] + word[i + 1] + word[i] + word[i + 2:]))
    for i in range(1, len(word)):
        if i == len(word) - 1 or lower[i] != lower[i + 1]:
            variants.append(("drop", word[:i] + word[i + 1:]))
    for i in range(1, len(word)):
        for near in NEIGHBOURS.get(lower[i], ""):
            replacement = near.upper() if word[i].isupper() else near
            variants.append(("neighbour", word[:i] + replacement + word[i + 1:]))
    return variants


def build_typo(pages: Pages, keys: dict[str, set[str]], df: dict[str, int]) -> list[dict]:
    rows = []
    for title in candidate_articles(pages):
        words = title.split(" ")
        if len(words) > 5 or not unambiguous(title, keys):
            continue
        eligible = [i for i, word in enumerate(words) if len(word) >= 5 and re.fullmatch(r"[A-Za-z]+", word)]
        if not eligible:
            continue
        index = eligible[int(stable_unit(SEED, "typo-word", title) * len(eligible))]
        kinds = collections.defaultdict(list)
        for kind, variant in typo_variants(words[index]):
            kinds[kind].append(variant)
        kind = sorted(kinds)[int(stable_unit(SEED, "typo-kind", title) * len(kinds))]
        options = kinds[kind]
        variant = options[int(stable_unit(SEED, "typo-variant", title) * len(options))]
        if df.get(variant.lower(), 0) > 1:
            continue
        query = " ".join(words[:index] + [variant] + words[index + 1:])
        if loose_key(query) in keys:
            continue
        rows.append({"query": query, "targets": {title: 1}, "kind": kind})
    return rows


# title-lower-punct


def lower_punct(title: str) -> str:
    text = strip_diacritics(title).lower()
    text = re.sub(r"['’`]", "", text)
    text = re.sub(r"[^\w\s]|_", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def build_lower_punct(pages: Pages, keys: dict[str, set[str]]) -> list[dict]:
    rows = []
    for title in candidate_articles(pages):
        query = lower_punct(title)
        if not query or query == title.lower() or not unambiguous(title, keys):
            continue
        if not re.search(r"[^\W_]", query):
            continue
        kind = "diacritics" if strip_diacritics(title) != title else "punctuation"
        rows.append({"query": query, "targets": {title: 1}, "kind": kind})
    return rows


# anchor


def build_anchor(pages: Pages, keys: dict[str, set[str]]) -> list[dict]:
    uses = collections.defaultdict(collections.Counter)
    forms = collections.defaultdict(collections.Counter)
    with open(os.path.join(EXTRACT_DIR, "links.tsv"), encoding="utf-8") as links:
        for line in links:
            raw_target, anchor, count = line.rstrip("\n").split("\t")
            target = pages.resolve(raw_target)
            if target is None:
                continue
            normalized = re.sub(r"\s+", " ", anchor).strip().lower()
            uses[normalized][target] += int(count)
            forms[normalized][anchor] += int(count)

    names = pages.redirects_to()
    rows = []
    for normalized, targets in uses.items():
        total = sum(targets.values())
        if total < 2:
            continue
        target, top = targets.most_common(1)[0]
        if top / total < 0.7 or target in pages.disambiguation:
            continue
        if not 2 <= len(normalized) <= 60 or len(normalized.split()) > 6 or not re.search(r"[^\W\d_]", normalized):
            continue
        key = loose_key(normalized)
        if not key or key in keys:
            continue
        if key == loose_key(target) or any(key == loose_key(name) for name in names.get(target, [])):
            continue
        rows.append({"query": forms[normalized].most_common(1)[0][0], "targets": {target: 1},
                     "uses": total, "share": round(top / total, 3)})
    return rows


# body-phrase


# A phrase's rarest word must be this rare, so the phrase is distinctive and checking that it is
# unique stays cheap
RAREST_WORD_MAX_DF = 1000
CLAUSE_BREAK = re.compile(r"[.!?;:,()\[\]\"“”/–—]|" + REMOVED)


def phrase_windows(lead: str, title: str, df: dict[str, int], size: int) -> list[tuple[float, list[str]]]:
    title_words = {word.lower() for word in WORD.findall(title)}

    def related_to_title(word: str) -> bool:
        return word in title_words or any(len(t) >= 5 and word[:5] == t[:5] for t in title_words)

    windows = []
    for clause in CLAUSE_BREAK.split(lead):
        run: list[str] = []
        for word in WORD.findall(clause):
            lower = word.lower()
            if lower in STOPWORDS:
                continue
            if len(lower) < 3 or related_to_title(lower) or df.get(lower, 0) < 3:
                run = []
                continue
            run.append(word)
            if len(run) >= size:
                window = run[-size:]
                score = sum(math.log(df[w.lower()]) for w in window)
                windows.append((score, window))
    return windows


def build_body_phrase(pages: Pages, df: dict[str, int]) -> list[dict]:
    candidates = []
    eligible = set(candidate_articles(pages))
    with open(os.path.join(EXTRACT_DIR, "text.jsonl"), encoding="utf-8") as texts:
        for line in texts:
            page = json.loads(line)
            title = page["title"]
            if title not in eligible:
                continue
            size = 3 + int(stable_unit(SEED, "phrase-size", title) * 3)
            windows = phrase_windows(page["lead"], title, df, size)
            if not windows:
                continue
            score, window = min(windows, key=lambda item: item[0])
            words = [word.lower() for word in window]
            if len(set(words)) < len(words) or min(df[word] for word in words) > RAREST_WORD_MAX_DF:
                continue
            candidates.append({"query": " ".join(window), "targets": {title: 1}, "words": words})

    # Phrases with the same words on two pages are never unique, as on stubs made from one template
    word_sets = collections.Counter(frozenset(candidate["words"]) for candidate in candidates)
    candidates = [candidate for candidate in candidates if word_sets[frozenset(candidate["words"])] == 1]
    print(f"body-phrase: {len(candidates)} phrases left after dropping shared ones", file=sys.stderr)

    # Keep phrases whose words occur together only in their own page, checked through the
    # pages containing each phrase's rarest word
    by_rarest = collections.defaultdict(list)
    for index, candidate in enumerate(candidates):
        rarest = min(candidate["words"], key=lambda word: df[word])
        by_rarest[rarest].append(index)
    rarest_words = set(by_rarest)
    pages_with_all = collections.Counter()
    with open(os.path.join(EXTRACT_DIR, "text.jsonl"), encoding="utf-8") as texts:
        for line in texts:
            body = json.loads(line)["body"].lower()
            words = set(WORD.findall(body))
            for word in words & rarest_words:
                for index in by_rarest[word]:
                    if words.issuperset(candidates[index]["words"]):
                        pages_with_all[index] += 1
    rows = []
    for index, candidate in enumerate(candidates):
        if pages_with_all[index] == 1:
            rows.append({"query": candidate["query"], "targets": candidate["targets"]})
    print(f"body-phrase: {len(candidates)} phrases, {len(rows)} found on their page only", file=sys.stderr)
    return rows


# completion


def build_completion(pages: Pages) -> list[dict]:
    inlinks = collections.Counter()
    with open(os.path.join(EXTRACT_DIR, "inlinks.tsv"), encoding="utf-8") as file:
        for line in file:
            raw_target, sources = line.rstrip("\n").split("\t")
            target = pages.resolve(raw_target)
            if target:
                inlinks[target] += int(sources)
    rows = []
    for title in candidate_articles(pages):
        if len(title) >= 2 and inlinks[title] > 0:
            rows.append({"query": title, "targets": {title: 1}, "weight": inlinks[title]})
    return rows


# select


def select(corpus: set[str] | None, classes: list[str]) -> None:
    for name in classes:
        pool = read_pool(name)
        graded = name in GRADED
        kept = []
        dropped = 0
        for row in pool:
            targets = row["targets"]
            if corpus is not None:
                targets = {title: grade for title, grade in targets.items() if title in corpus}
            if not any(grade > 0 for grade in targets.values()):
                dropped += 1
                continue
            kept.append({**row, "targets": targets})

        size = SIZES[name]
        if name == "completion":
            # Weighted sampling without replacement by incoming links (Efraimidis and Spirakis)
            kept.sort(key=lambda row: math.log(stable_unit(SEED, name, row["query"])) / row["weight"], reverse=True)
        else:
            kept.sort(key=lambda row: stable_unit(SEED, name, row["query"]))
        seen = set()
        chosen = []
        for row in kept:
            if row["query"] in seen:
                continue
            seen.add(row["query"])
            chosen.append({"query": row["query"], "targets": row["targets"], "split": split_of(row["query"])})
            if size is not None and len(chosen) >= size:
                break

        path = os.path.join(QUERY_DIR, f"{name}.tsv")
        os.makedirs(QUERY_DIR, exist_ok=True)
        with open(path, "w", encoding="utf-8") as out:
            out.write("query\ttargets\tsplit\n")
            for row in chosen:
                out.write(f"{row['query']}\t{format_targets(row['targets'], graded)}\t{row['split']}\n")
        splits = collections.Counter(row["split"] for row in chosen)
        print(f"{name}: {len(pool)} candidates, {dropped} with no target in the corpus, wrote {len(chosen)} "
              f"({splits['tune']} tune, {splits['holdout']} holdout) to {os.path.relpath(path, REPO_DIR)}",
              file=sys.stderr)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("entity")
    pools = commands.add_parser("pools")
    pools.add_argument("--classes", nargs="*", default=["title-exact", "title-typo", "title-lower-punct",
                                                         "anchor", "body-phrase", "completion"])
    selection = commands.add_parser("select")
    selection.add_argument("--corpus", help="file with one corpus title per line (first column of a TSV); "
                                            "without it every dump article counts as in the corpus")
    selection.add_argument("--classes", nargs="*", default=list(SIZES))
    args = parser.parse_args()

    if args.command == "select":
        select(read_corpus(args.corpus) if args.corpus else None, args.classes)
        return

    pages = Pages(EXTRACT_DIR)
    if args.command == "entity":
        build_entity(pages)
        return

    keys = name_keys(pages)
    df = load_df()
    builders = {
        "title-exact": lambda: [{"query": title, "targets": {title: 1}} for title in candidate_articles(pages)
                                if unambiguous(title, keys)],
        "title-typo": lambda: build_typo(pages, keys, df),
        "title-lower-punct": lambda: build_lower_punct(pages, keys),
        "anchor": lambda: build_anchor(pages, keys),
        "body-phrase": lambda: build_body_phrase(pages, df),
        "completion": lambda: build_completion(pages),
    }
    for name in args.classes:
        write_pool(name, builders[name]())


if __name__ == "__main__":
    main()
