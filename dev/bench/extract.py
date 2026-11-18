#!/usr/bin/env -S uv run --script
# /// script
# requires-python = ">=3.12"
# ///
"""Extract what the query builders need from a MediaWiki pages-articles multistream dump.

Reads the dump in parallel, one worker per range of bz2 streams, and writes to the output
directory:
  pages.tsv   title, page id, redirect target ('' for articles), disambiguation flag (main namespace)
  links.tsv   raw link target, anchor text, uses, source pages (aggregated per chunk)
  text.jsonl  per article: title, lead paragraph and body as plain text
  df.tsv      word, number of articles whose plain text contains it

Run with `python -I` or `uv run --script`: the dump is untrusted input and is only parsed as data.
"""

import argparse
import bz2
import collections
import io
import json
import multiprocessing
import os
import re
import sys
import xml.etree.ElementTree as ET

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from wikitext import (  # noqa: E402
    clean_anchor,
    is_disambiguation,
    lead_and_body,
    normalize_title,
    tokens,
)

LINK = re.compile(r"\[\[([^\[\]|{}<>]+)(?:\|([^\[\]]*))?\]\]([a-z]*)")


def stream_offsets(index_path: str) -> list[int]:
    offsets = set()
    with bz2.open(index_path, "rt", encoding="utf-8") as index:
        for line in index:
            offsets.add(int(line.split(":", 1)[0]))
    return sorted(offsets)


def parse_chunk(task: tuple) -> dict:
    chunk, dump_path, start, end, out_dir = task
    with open(dump_path, "rb") as dump:
        dump.seek(start)
        data = bz2.decompress(dump.read(end - start))
    data = data.replace(b"</mediawiki>", b"")

    pages = []
    links = collections.Counter()
    link_sources = collections.Counter()
    df = collections.Counter()
    text_path = os.path.join(out_dir, f"text.part{chunk:03d}.jsonl")
    with open(text_path, "w", encoding="utf-8") as text_out:
        for _, element in ET.iterparse(io.BytesIO(b"<pages>" + data + b"</pages>"), events=("end",)):
            if element.tag != "page":
                continue
            namespace = element.findtext("ns")
            if namespace != "0":
                element.clear()
                continue
            title = element.findtext("title")
            page_id = element.findtext("id")
            redirect = element.find("redirect")
            wikitext = element.findtext("revision/text") or ""
            element.clear()
            if redirect is not None:
                target = normalize_title(redirect.get("title", ""))
                pages.append((title, page_id, target or "", "0"))
                continue
            pages.append((title, page_id, "", "1" if is_disambiguation(title, wikitext) else "0"))

            seen_targets = set()
            for match in LINK.finditer(wikitext):
                raw_target, anchor, trail = match.group(1), match.group(2), match.group(3)
                target = normalize_title(raw_target)
                if not target:
                    continue
                shown = clean_anchor((anchor if anchor is not None else raw_target) + trail)
                if shown:
                    links[(target, shown)] += 1
                if target not in seen_targets:
                    seen_targets.add(target)
                    link_sources[target] += 1

            lead, body = lead_and_body(wikitext)
            df.update(set(tokens(body)))
            text_out.write(json.dumps({"title": title, "lead": lead, "body": body}, ensure_ascii=False) + "\n")

    with open(os.path.join(out_dir, f"pages.part{chunk:03d}.tsv"), "w", encoding="utf-8") as out:
        for row in pages:
            out.write("\t".join(row) + "\n")
    with open(os.path.join(out_dir, f"links.part{chunk:03d}.tsv"), "w", encoding="utf-8") as out:
        for (target, anchor), uses in links.items():
            out.write(f"{target}\t{anchor}\t{uses}\n")
    with open(os.path.join(out_dir, f"inlinks.part{chunk:03d}.tsv"), "w", encoding="utf-8") as out:
        for target, sources in link_sources.items():
            out.write(f"{target}\t{sources}\n")
    return {"chunk": chunk, "pages": len(pages), "df": df}


def concatenate(out_dir: str, stem: str, suffix: str) -> None:
    parts = sorted(name for name in os.listdir(out_dir) if name.startswith(f"{stem}.part") and name.endswith(suffix))
    with open(os.path.join(out_dir, f"{stem}{suffix}"), "w", encoding="utf-8") as merged:
        for name in parts:
            path = os.path.join(out_dir, name)
            with open(path, encoding="utf-8") as part:
                for line in part:
                    merged.write(line)
            os.remove(path)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--dump", required=True, help="pages-articles-multistream.xml.bz2")
    parser.add_argument("--index", required=True, help="pages-articles-multistream-index.txt.bz2")
    parser.add_argument("--out", required=True, help="output directory")
    parser.add_argument("--workers", type=int, default=max(1, (os.cpu_count() or 2) - 2))
    args = parser.parse_args()

    os.makedirs(args.out, exist_ok=True)
    offsets = stream_offsets(args.index)
    size = os.path.getsize(args.dump)
    chunk_count = args.workers * 4
    per_chunk = -(-len(offsets) // chunk_count)
    tasks = []
    for chunk, first in enumerate(range(0, len(offsets), per_chunk)):
        start = offsets[first]
        end = offsets[first + per_chunk] if first + per_chunk < len(offsets) else size
        tasks.append((chunk, args.dump, start, end, args.out))

    df = collections.Counter()
    total = 0
    with multiprocessing.Pool(args.workers) as pool:
        for result in pool.imap_unordered(parse_chunk, tasks):
            df.update(result["df"])
            total += result["pages"]
            print(f"chunk {result['chunk'] + 1}/{len(tasks)} done, {total} main-namespace pages", file=sys.stderr)

    for stem, suffix in (("pages", ".tsv"), ("links", ".tsv"), ("inlinks", ".tsv"), ("text", ".jsonl")):
        concatenate(args.out, stem, suffix)
    with open(os.path.join(args.out, "df.tsv"), "w", encoding="utf-8") as out:
        for word, count in df.most_common():
            out.write(f"{word}\t{count}\n")
    print(f"wrote {args.out}: {total} main-namespace pages, {len(df)} words", file=sys.stderr)


if __name__ == "__main__":
    main()
