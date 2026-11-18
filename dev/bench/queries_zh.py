#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# dependencies = ["pypinyin==0.55.0"]
# ///
"""Build the Chinese query sets from the zh corpus and the zhwiki dump extract.

Reads the corpus from dev/corpus/select.py's titles.tsv and links, incoming links and lead text
from dev/data/bench/zhwiki (extract.py). title-variant and anchor also need wiki-zh running,
because they use the wiki's own conversion between Chinese variants. Writes
dev/bench/queries/zh/<class>.tsv. Run it as

  uv run --with pypinyin==0.55.0 python3 -I dev/bench/queries_zh.py --classes title-exact pinyin
"""

import argparse
import collections
import csv
import json
import math
import os
import re
import sys
import unicodedata
import urllib.parse

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from benchlib import (  # noqa: E402
    BENCH_DIR,
    DATA_DIR,
    REPO_DIR,
    Pages,
    read_corpus,
    split_of,
    stable_unit,
    title_batches,
    write_queries,
)
from run import LocalClient  # noqa: E402
from wikitext import REMOVED, loose_key  # noqa: E402

SEED = "meilisearch-bench-zh-1"
EXTRACT_DIR = os.path.join(DATA_DIR, "zhwiki")
QUERY_DIR = os.path.join(BENCH_DIR, "queries", "zh")
SIZES = {
    "title-exact": 150,
    "title-variant": 250,
    "pinyin": 250,
    "title-substring": 250,
    "anchor": 250,
    "body-phrase": 250,
    "completion": 120,
}
HAN = re.compile(r"[㐀-䶿一-鿿豈-﫿]")
ONLY_HAN = re.compile(r"[㐀-䶿一-鿿豈-﫿]+")
CLAUSE_BREAK = re.compile(r"[，。、；：（）「」『』《》〈〉“”‘’！？,.;:()\[\]\"'!?\s·—–-]|" + REMOVED)
CONVERSION = re.compile(r"-\{(.*?)\}-")


class Wiki:
    def __init__(self, base: str):
        self.api = base + "/api.php"
        self.client = LocalClient(base)

    def query(self, params: dict) -> dict:
        url = self.api + "?" + urllib.parse.urlencode({**params, "format": "json", "formatversion": 2})
        return json.loads(self.client.get(url).body)

    def variant_titles(self, titles: list[str]) -> dict[str, dict[str, str]]:
        """The wiki's own conversion of each title into every variant, as `inprop=varianttitles`."""
        variants = {}
        for batch in title_batches(titles):
            data = self.query({"action": "query", "titles": "|".join(batch), "prop": "info",
                               "inprop": "varianttitles"})
            for page in data["query"]["pages"]:
                variants[page["title"]] = page.get("varianttitles", {})
        return variants


def unique_rows(name: str, rows: list[dict], weighted: bool = False) -> list[dict]:
    if weighted:
        rows.sort(key=lambda row: math.log(stable_unit(SEED, name, row["query"])) / row["weight"], reverse=True)
    else:
        rows.sort(key=lambda row: stable_unit(SEED, name, row["query"]))
    seen = set()
    chosen = []
    for row in rows:
        if row["query"] in seen:
            continue
        seen.add(row["query"])
        chosen.append({"query": row["query"], "targets": row["targets"], "split": split_of(row["query"])})
        if len(chosen) >= SIZES[name]:
            break
    return chosen


def main() -> None:
    from pypinyin import Style, lazy_pinyin

    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--corpus", default=os.path.join(REPO_DIR, "dev", "data", "zhwiki-20261101", "corpus",
                                                         "titles.tsv"))
    parser.add_argument("--wiki-url", default="http://127.0.0.1:8091")
    parser.add_argument("--classes", nargs="*", default=list(SIZES))
    args = parser.parse_args()

    wiki = Wiki(args.wiki_url)
    dump = Pages(EXTRACT_DIR)
    articles = read_corpus(args.corpus)
    redirects = {}
    with open(args.corpus, encoding="utf-8") as file:
        for row in csv.DictReader(file, delimiter="\t", quoting=csv.QUOTE_NONE):
            if row["type"] == "redirect" and row["redirect_target"]:
                target = dump.resolve(row["redirect_target"]) or row["redirect_target"]
                if target in articles:
                    redirects[row["title"]] = target
    disambiguation = articles & dump.disambiguation
    candidates = sorted(title for title in articles if title not in disambiguation)
    print(f"zh corpus: {len(articles)} articles, {len(redirects)} redirects, {len(disambiguation)} disambiguation "
          f"pages", file=sys.stderr)

    keys = collections.defaultdict(set)
    for title in articles:
        keys[loose_key(title)].add(title)
    for redirect, target in redirects.items():
        if target in articles:
            keys[loose_key(redirect)].add(target)

    def unambiguous(title: str) -> bool:
        return keys.get(loose_key(title), set()) <= {title}

    han_titles = [title for title in candidates if HAN.search(title)]
    variants = wiki.variant_titles(han_titles) if {"title-variant", "anchor"} & set(args.classes) else {}
    names_by_variant = collections.defaultdict(set)
    for title, forms in variants.items():
        for form in forms.values():
            names_by_variant[loose_key(form)].add(title)
    out = {}

    if "title-exact" in args.classes:
        out["title-exact"] = unique_rows("title-exact", [{"query": t, "targets": {t: 1}} for t in candidates
                                                         if unambiguous(t)])

    if "title-variant" in args.classes:
        rows = []
        for title in han_titles:
            forms = variants.get(title, {})
            hans, hant = forms.get("zh-hans", title), forms.get("zh-tw", forms.get("zh-hant", title))
            query = hant if hans == title else hans if hant == title else None
            if not query or query == title or names_by_variant[loose_key(query)] - {title} or loose_key(query) in keys:
                continue
            rows.append({"query": query, "targets": {title: 1}})
        out["title-variant"] = unique_rows("title-variant", rows)

    if "pinyin" in args.classes:
        short = [title for title in candidates if ONLY_HAN.fullmatch(title) and 2 <= len(title) <= 4]
        full = {title: "".join(lazy_pinyin(title)) for title in short}
        initials = {title: "".join(syllable[0] for syllable in lazy_pinyin(title, style=Style.NORMAL)) for title in short}
        full_count = collections.Counter(full.values())
        initial_count = collections.Counter(initials.values())
        rows = []
        for title in short:
            if full_count[full[title]] == 1 and full[title] not in keys:
                rows.append({"query": full[title], "targets": {title: 1}})
            if initial_count[initials[title]] == 1 and initials[title] not in keys:
                rows.append({"query": initials[title], "targets": {title: 1}})
        out["pinyin"] = unique_rows("pinyin", rows)

    if "title-substring" in args.classes:
        rows = []
        han_runs = {title: ONLY_HAN.findall(title) for title in candidates}
        containing = collections.Counter()
        for title, runs in han_runs.items():
            parts = {run[i:i + n] for run in runs for n in (2, 3) for i in range(len(run) - n + 1)}
            containing.update(parts)
        for title in candidates:
            if len(title) < 5:
                continue
            parts = sorted({run[i:i + n] for run in han_runs[title] for n in (2, 3) for i in range(len(run) - n + 1)})
            # Parts that are a page name somewhere in zhwiki are words or names, not fragments of two
            unique = [part for part in parts if containing[part] == 1 and loose_key(part) not in keys
                      and (part in dump.articles or part in dump.redirects)]
            if unique:
                part = unique[int(stable_unit(SEED, "substring", title) * len(unique))]
                rows.append({"query": part, "targets": {title: 1}})
        out["title-substring"] = unique_rows("title-substring", rows)

    if "completion" in args.classes:
        inlinks = collections.Counter()
        with open(os.path.join(EXTRACT_DIR, "inlinks.tsv"), encoding="utf-8") as file:
            for line in file:
                raw_target, sources = line.rstrip("\n").split("\t")
                target = dump.resolve(raw_target)
                if target in articles:
                    inlinks[target] += int(sources)
        rows = [{"query": t, "targets": {t: 1}, "weight": inlinks[t]} for t in candidates
                if len(t) >= 2 and inlinks[t] > 0]
        out["completion"] = unique_rows("completion", rows, weighted=True)

    if "anchor" in args.classes:
        uses = collections.defaultdict(collections.Counter)
        forms = collections.defaultdict(collections.Counter)
        with open(os.path.join(EXTRACT_DIR, "links.tsv"), encoding="utf-8") as links:
            for line in links:
                raw_target, anchor, count = line.rstrip("\n").split("\t")
                if "-{" in anchor:
                    continue
                target = dump.resolve(raw_target)
                if target is None:
                    continue
                normalized = unicodedata.normalize("NFKC", re.sub(r"\s+", " ", anchor).strip()).lower()
                uses[normalized][target] += int(count)
                forms[normalized][anchor] += int(count)
        names = collections.defaultdict(list)
        for redirect, target in redirects.items():
            names[target].append(redirect)
        rows = []
        for normalized, targets in uses.items():
            total = sum(targets.values())
            target, top = targets.most_common(1)[0]
            if total < 2 or top / total < 0.7 or target not in articles or target in disambiguation:
                continue
            if not 2 <= len(normalized) <= 30 or not re.search(r"[^\W\d_]", normalized):
                continue
            key = loose_key(normalized)
            if not key or key in keys or key in names_by_variant:
                continue
            if any(key == loose_key(name) for name in [target, *names[target]]):
                continue
            rows.append({"query": forms[normalized].most_common(1)[0][0], "targets": {target: 1}})
        # An anchor that is only another script of the title is a variant, not an anchor
        sample = unique_rows("anchor", rows)
        anchor_variants = wiki.variant_titles([row["query"] for row in sample])
        out["anchor"] = [row for row in sample
                         if not {loose_key(form) for form in anchor_variants.get(row["query"], {}).values()}
                         & {loose_key(form) for title in row["targets"]
                            for form in variants.get(title, {title: title}).values()}]

    if "body-phrase" in args.classes:
        bodies = {}
        leads = {}
        with open(os.path.join(EXTRACT_DIR, "text.jsonl"), encoding="utf-8") as texts:
            for line in texts:
                page = json.loads(line)
                if page["title"] in articles:
                    bodies[page["title"]] = CONVERSION.sub(r"\1", page["body"])
                    leads[page["title"]] = page["lead"]
        rows = []
        for title in candidates:
            lead = leads.get(title, "")
            if not lead or "-{" in lead:
                continue
            size = 6 + int(stable_unit(SEED, "phrase-size", title) * 3)
            title_bigrams = {title[i:i + 2] for i in range(len(title) - 1)}
            # Spans start or end at punctuation, so they do not cut words at both ends
            spans = []
            for clause in CLAUSE_BREAK.split(lead):
                if len(clause) < size or not ONLY_HAN.fullmatch(clause):
                    continue
                for span in {clause[:size], clause[-size:]}:
                    if not any(span[j:j + 2] in title_bigrams for j in range(size - 1)):
                        spans.append(span)
            if not spans:
                continue
            span = spans[int(stable_unit(SEED, "phrase", title) * len(spans))]
            rows.append({"query": span, "targets": {title: 1}})
        rows.sort(key=lambda row: stable_unit(SEED, "body-phrase", row["query"]))
        unique = []
        for row in rows:
            holders = [title for title, body in bodies.items() if row["query"] in body]
            if holders == list(row["targets"]):
                unique.append(row)
            if len(unique) >= SIZES["body-phrase"] * 2:
                break
        out["body-phrase"] = unique_rows("body-phrase", unique)

    for name, rows in out.items():
        write_queries(os.path.join(QUERY_DIR, f"{name}.tsv"), rows)
        splits = collections.Counter(row["split"] for row in rows)
        print(f"{name}: wrote {len(rows)} ({splits['tune']} tune, {splits['holdout']} holdout)", file=sys.stderr)


if __name__ == "__main__":
    main()
