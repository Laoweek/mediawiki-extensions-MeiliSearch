# /// script
# requires-python = ">=3.11"
# dependencies = []
# ///
"""Selects a corpus from a Wikipedia multistream dump and writes it as XML for importDump.

Reads dev/data/<wiki>-<date>/ as dev/corpus/fetch.sh leaves it and writes pages.xml and
titles.tsv to dev/data/<wiki>-<date>/corpus/. The corpus holds:

- the --top articles with the most incoming links from other articles, counting links through
  redirects,
- --random other articles, chosen with --seed,
- every title in --include, by default dev/corpus/<wiki>/include.txt when it exists,
- the redirects in the main namespace to these articles,
- the category pages of these articles and of the templates they use,
- the templates, modules and TemplateStyles pages they use, found transitively in the wikitext
  with regular expressions, which is an approximation, together with the subpages of those
  templates and modules and the families of templates whose names are built from a parameter,
  such as Country data ..., up to --max-family pages each,
- every page whose title starts with an --also-prefix.

titles.tsv has one row per page: title, type, incoming links in the dump and redirect target.

Run it isolated, because the file name shadows the standard library's select module:
    uv run --no-project python -I dev/corpus/select.py simplewiki --top 1000 --random 2000
"""

import sys

if not sys.flags.isolated:
    sys.exit("Run this script with python -I, see its docstring.")

import argparse
import bisect
import bz2
import html
import json
import random
import re
from collections import Counter
from concurrent.futures import ProcessPoolExecutor
from pathlib import Path

DATE = "20261101"
DATA_ROOT = Path(__file__).resolve().parent.parent / "data"
CORPUS_DIR = Path(__file__).resolve().parent
STREAMS_PER_TASK = 40

NS_MAIN, NS_TEMPLATE, NS_CATEGORY, NS_MODULE = 0, 10, 14, 828
# Namespaces whose pages can be transcluded or are imported for the corpus, whose dependencies
# are therefore collected in the first pass.
DEPENDENCY_NAMESPACES = {4, NS_TEMPLATE, NS_CATEGORY, NS_MODULE}
# Subpages of templates and modules are usually their helpers, such as Flag/core, styles.css or data.
SUBPAGES_SKIPPED = ("/doc", "/sandbox", "/testcases")

PAGE_RE = re.compile(r"<page>.*?</page>", re.S)
TITLE_RE = re.compile(r"<title>(.*?)</title>")
NS_RE = re.compile(r"<ns>(-?\d+)</ns>")
REDIRECT_RE = re.compile(r'<redirect title="(.*?)"\s*/>')
TEXT_RE = re.compile(r"<text\b[^>]*>(.*?)</text>", re.S)

LINK_RE = re.compile(r"\[\[([^\[\]|{}<>\n]+)(?:\||\]\])")
# Not {{{parameters}}}.
TEMPLATE_RE = re.compile(r"(?<!\{)\{\{(?!\{)\s*([^{}|<>\[\]#][^{}|<>\[\]]*?)\s*(?:\||\}\})")
INVOKE_RE = re.compile(r"\{\{\s*(?:(?:safe)?subst\s*:\s*)?#invoke\s*:\s*([^{}|]+?)\s*(?:\||\}\})", re.I)
STYLES_RE = re.compile(r"<templatestyles\s+src\s*=\s*[\"']?([^\"'>]+?)[\"']?\s*/?>", re.I)
# Templates such as {{<includeonly>safesubst:</includeonly>#invoke:X|main}} split names with tags.
# Also {{SAFESUBST:<noinclude />#invoke:X|main}} and {{X/core<!-- comment -->|...}}.
MARKUP_RE = re.compile(r"<!--.*?(?:-->|$)|</?(?:includeonly|onlyinclude)\s*>|<noinclude\s*/>", re.S | re.I)
# {{{{{|safesubst:}}}#invoke:X|main}} or {{{{{♥|safesubst:}}}...}} likewise, through a parameter.
SUBST_PARAMETER_RE = re.compile(r"\{\{\{[^{}|]*\|\s*((?:safe)?subst\s*:)\s*\}\}\}", re.I)
# {{Country data {{{1}}}|...}}: every template whose name starts with the fixed part, or the name
# with the parameter's default, as in {{Infobox {{{name|uranium}}} isotopes}}.
DYNAMIC_TEMPLATE_RE = re.compile(
    r"(?<!\{)\{\{(?!\{)\s*([^{}|<>\[\]#:]{3,}?)\{\{\{[^{}|]*(?:\|([^{}|]*))?\}\}\}([^{}|<>\[\]]*?)\s*(?:\||\}\})"
)
PREFIX = "\0prefix\0"
NOINCLUDE_RE = re.compile(r"<noinclude>.*?(?:</noinclude>|$)", re.S | re.I)
TRANSCLUSION_PREFIX_RE = re.compile(r"^(?:safesubst|subst|msgnw|msg|raw)\s*:\s*", re.I)
LUA_STRING_RE = re.compile(r"""["']([^"'\n]+)["']""")
LUA_EXPAND_RE = re.compile(r"""expandTemplate\s*\{\s*title\s*=\s*["']([^"'\n]+)["']""")

namespaces = {}  # lower-case name or alias -> namespace number
local_names = {}  # namespace number -> local name


def load_namespaces(siteinfo_path):
    siteinfo = json.loads(siteinfo_path.read_text())["query"]
    for ns in siteinfo["namespaces"].values():
        local_names[ns["id"]] = ns["name"]
        for name in (ns["name"], ns.get("canonical", "")):
            if name:
                namespaces[name.lower()] = ns["id"]
    for alias in siteinfo["namespacealiases"]:
        namespaces[alias["alias"].lower()] = alias["id"]


def normalize(raw, default_ns):
    """The page a link or transclusion names, as (namespace, full title), or None."""
    text = html.unescape(raw).replace("_", " ")
    text = " ".join(text.split("#", 1)[0].split())
    if text.startswith(":"):
        text, default_ns = text[1:].lstrip(), NS_MAIN
    ns = default_ns
    if ":" in text:
        prefix, rest = text.split(":", 1)
        prefix_ns = namespaces.get(prefix.strip().lower())
        if prefix_ns is not None:
            ns, text = prefix_ns, rest.strip()
    if not text or ns < 0:
        return None
    text = text[0].upper() + text[1:]
    return ns, (f"{local_names[ns]}:{text}" if ns else text)


def clean_wikitext(text):
    return SUBST_PARAMETER_RE.sub(r"\1", MARKUP_RE.sub("", text))


def dynamic_prefixes(text):
    """PREFIX markers for the template names the wikitext builds from parameters."""
    found = set()
    for match in DYNAMIC_TEMPLATE_RE.finditer(clean_wikitext(text)):
        fixed, default, suffix = match.groups()
        if default is not None:
            target = normalize(fixed + default + suffix, NS_TEMPLATE)
            if target:
                found.add(target[1])
            # An empty default, as in {{Don't edit this line {{{machine code|}}}}}, says nothing.
            if default.strip():
                continue
        target = normalize(fixed, NS_TEMPLATE)
        if target:
            found.add(PREFIX + target[1] + (" " if fixed.endswith(" ") else ""))
    return found


def wikitext_dependencies(text):
    """Templates, modules and styles the wikitext transcludes."""
    found = set()
    text = clean_wikitext(text)
    for match in TEMPLATE_RE.finditer(text):
        name = TRANSCLUSION_PREFIX_RE.sub("", match.group(1))
        target = normalize(name, NS_TEMPLATE) if name else None
        if target:
            found.add(target[1])
    for pattern, default_ns in ((INVOKE_RE, NS_MODULE), (STYLES_RE, NS_TEMPLATE)):
        for match in pattern.finditer(text):
            target = normalize(match.group(1), default_ns)
            if target:
                found.add(target[1])
    return found


def lua_dependencies(code):
    """Modules and templates a module names in string literals, a superset of what it loads."""
    found = set()
    for match in LUA_STRING_RE.finditer(code):
        string = match.group(1)
        # TemplateStyles pages, for frame:extensionTag("templatestyles", "", { src = "X/styles.css" })
        target = normalize(string, NS_TEMPLATE if string.endswith(".css") else NS_MAIN)
        if target and target[0] in (NS_MODULE, NS_TEMPLATE):
            found.add(target[1])
    for match in LUA_EXPAND_RE.finditer(code):
        target = normalize(match.group(1), NS_TEMPLATE)
        if target:
            found.add(target[1])
    return found


def categories(text):
    found = set()
    for match in LINK_RE.finditer(text):
        raw = match.group(1)
        if raw.lstrip().startswith(":"):
            continue
        target = normalize(raw, NS_MAIN)
        if target and target[0] == NS_CATEGORY:
            found.add(target[1])
    return found


def dependencies(ns, text):
    """(transcluded pages, categories) of a page."""
    if ns == NS_MODULE:
        return lua_dependencies(text), set()
    if ns == NS_TEMPLATE:
        # Only what other pages transclude can pull in a whole family of templates.
        transcluded = NOINCLUDE_RE.sub("", text)
        return wikitext_dependencies(text) | dynamic_prefixes(transcluded), categories(transcluded)
    return wikitext_dependencies(text) | dynamic_prefixes(text), categories(text)


def parse_page(fragment):
    """(title, namespace, redirect target or None, wikitext) of a <page> element."""
    title = html.unescape(TITLE_RE.search(fragment).group(1))
    ns = int(NS_RE.search(fragment).group(1))
    redirect = REDIRECT_RE.search(fragment)
    text = TEXT_RE.search(fragment)
    return (
        title,
        ns,
        html.unescape(redirect.group(1)) if redirect else None,
        html.unescape(text.group(1)) if text else "",
    )


def read_streams(dump, spans):
    """Yields (offset, decompressed text) of each bz2 stream in spans of (offset, length)."""
    with open(dump, "rb") as file:
        for offset, length in spans:
            file.seek(offset)
            decompressor = bz2.BZ2Decompressor()
            yield offset, decompressor.decompress(file.read(length)).decode("utf-8")


def init_worker(siteinfo_path):
    load_namespaces(siteinfo_path)


def scan(dump, spans):
    """First pass over some streams: every page, links between articles, and the dependencies
    of pages in DEPENDENCY_NAMESPACES."""
    pages, links, deps = [], Counter(), {}
    for offset, text in read_streams(dump, spans):
        for fragment in PAGE_RE.findall(text):
            title, ns, redirect, wikitext = parse_page(fragment)
            pages.append((title, ns, redirect, offset))
            if redirect:
                continue
            if ns == NS_MAIN:
                linked = set()
                for match in LINK_RE.finditer(wikitext):
                    target = normalize(match.group(1), NS_MAIN)
                    if target and target[0] == NS_MAIN:
                        linked.add(target[1])
                links.update(linked)
            elif ns in DEPENDENCY_NAMESPACES:
                deps[title] = dependencies(ns, wikitext)
    return pages, links, deps


def extract(dump, spans, wanted):
    """Second pass: the <page> elements of the wanted titles, with their dependencies."""
    found = []
    for _, text in read_streams(dump, spans):
        for fragment in PAGE_RE.findall(text):
            title, ns, redirect, wikitext = parse_page(fragment)
            if title in wanted:
                found.append((title, fragment, dependencies(ns, wikitext)))
    return found


def stream_spans(dump, index):
    """(offset, length) of every stream with pages, from the multistream index."""
    offsets = set()
    with bz2.open(index, "rt", encoding="utf-8") as lines:
        for line in lines:
            offsets.add(int(line.split(":", 1)[0]))
    offsets = sorted(offsets)
    ends = offsets[1:] + [dump.stat().st_size]
    return list(zip(offsets, (end - start for start, end in zip(offsets, ends))))


def looks_like_magic_word(title):
    name = title.split(":", 1)[-1]
    return ":" in name or name.isupper()


def chunks(items, size):
    return [items[i : i + size] for i in range(0, len(items), size)]


def run_extract(pool, dump, span_by_offset, titles, offset_of):
    """extract() over the streams that hold the titles, in stream order."""
    by_offset = {}
    for title in titles:
        by_offset.setdefault(offset_of(title), set()).add(title)
    futures = []
    for offsets in chunks(sorted(by_offset), STREAMS_PER_TASK):
        wanted = set().union(*(by_offset[offset] for offset in offsets))
        futures.append(pool.submit(extract, dump, [(o, span_by_offset[o]) for o in offsets], wanted))
    return [page for future in futures for page in future.result()]


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("wiki", choices=["simplewiki", "zhwiki"])
    parser.add_argument("--top", type=int, required=True, help="articles with the most incoming links")
    parser.add_argument("--random", type=int, required=True, help="other articles chosen at random")
    parser.add_argument("--seed", type=int, default=1)
    parser.add_argument("--include", type=Path, help="file with one title per line to include")
    parser.add_argument("--also-prefix", action="append", default=[], help="include every page whose title starts with this")
    parser.add_argument(
        "--max-family",
        type=int,
        default=10000,
        help="leave out a family of subpages or of templates named from a parameter when it has more pages",
    )
    parser.add_argument("--workers", type=int, default=8)
    args = parser.parse_args()

    data_dir = DATA_ROOT / f"{args.wiki}-{DATE}"
    dump = data_dir / f"{args.wiki}-{DATE}-pages-articles-multistream.xml.bz2"
    index = data_dir / f"{args.wiki}-{DATE}-pages-articles-multistream-index.txt.bz2"
    siteinfo = data_dir / "siteinfo.json"
    include = args.include or CORPUS_DIR / args.wiki / "include.txt"
    out_dir = data_dir / "corpus"
    load_namespaces(siteinfo)

    spans = stream_spans(dump, index)
    span_by_offset = dict(spans)
    print(f"{len(spans)} streams", file=sys.stderr)

    pages = {}  # title -> (namespace, redirect target, stream offset)
    links = Counter()
    deps = {}
    with ProcessPoolExecutor(args.workers, initializer=init_worker, initargs=(siteinfo,)) as pool:
        futures = [pool.submit(scan, dump, chunk) for chunk in chunks(spans, STREAMS_PER_TASK)]
        for future in futures:
            chunk_pages, chunk_links, chunk_deps = future.result()
            for title, ns, redirect, offset in chunk_pages:
                pages[title] = (ns, redirect, offset)
            links.update(chunk_links)
            deps.update(chunk_deps)
        print(f"{len(pages)} pages scanned", file=sys.stderr)

        def resolve(title):
            page = pages.get(title)
            return page[1] if page and page[1] else title

        incoming = Counter()
        for title, count in links.items():
            incoming[resolve(title)] += count
        articles = sorted(t for t, (ns, redirect, _) in pages.items() if ns == NS_MAIN and not redirect)

        selected = {}  # article -> how it was selected
        included = []
        if include.exists():
            for line in include.read_text().splitlines():
                line = line.strip()
                if not line or line.startswith("#"):
                    continue
                target = normalize(line, NS_MAIN)
                if not target or target[1] not in pages:
                    print(f"include: no page '{line}'", file=sys.stderr)
                    continue
                included.append(target[1])
                # A redirect brings its target, when the dump has it.
                if pages[target[1]][1] and resolve(target[1]) in pages:
                    included.append(resolve(target[1]))
        for title in included:
            if title in pages and not pages[title][1] and pages[title][0] == NS_MAIN:
                selected[title] = "article-include"
        by_links = sorted(articles, key=lambda t: (-incoming[t], t))
        for title in by_links[: args.top]:
            selected.setdefault(title, "article-top")
        rest = [t for t in articles if t not in selected]
        for title in random.Random(args.seed).sample(rest, min(args.random, len(rest))):
            selected[title] = "article-random"

        redirects = {
            t for t, (ns, redirect, _) in pages.items() if ns == NS_MAIN and redirect and redirect in selected
        }
        extra = {t for t in included if t not in selected}
        for prefix in args.also_prefix:
            extra.update(t for t in pages if t.startswith(prefix))

        # The dependencies of the selected articles, which the first pass did not keep.
        def offset_of(title):
            return pages[title][2]

        start = set(selected) | extra
        queue = []
        for title, _, (transcluded, cats) in run_extract(pool, dump, span_by_offset, start, offset_of):
            queue.extend(transcluded)
            queue.extend(cats)
        titles_sorted = sorted(pages)
        needed = set(start) | redirects
        missing = Counter()
        expanded = Counter()
        skipped = Counter()
        while queue:
            title = queue.pop()
            if title.startswith(PREFIX):
                prefix = title[len(PREFIX) :]
                if prefix in expanded or prefix in skipped:
                    continue
                family = []
                index = bisect.bisect_left(titles_sorted, prefix)
                while index < len(titles_sorted) and titles_sorted[index].startswith(prefix):
                    if not titles_sorted[index].endswith(SUBPAGES_SKIPPED):
                        family.append(titles_sorted[index])
                    index += 1
                if len(family) > args.max_family:
                    skipped[prefix] = len(family)
                    continue
                queue.extend(family)
                expanded[prefix] = len(family)
                continue
            if title in needed:
                continue
            if title not in pages:
                missing[title] += 1
                continue
            needed.add(title)
            ns, redirect, _ = pages[title]
            if redirect:
                queue.append(redirect)
                continue
            transcluded, cats = deps.get(title, ((), ()))
            queue.extend(transcluded)
            # Templates add categories to the articles. Parent categories are left out.
            if ns != NS_CATEGORY:
                queue.extend(cats)
            if ns in (NS_TEMPLATE, NS_MODULE):
                queue.append(PREFIX + title.split("/", 1)[0] + "/")

        out_dir.mkdir(exist_ok=True)
        header_span = (0, spans[0][0])
        header = next(read_streams(dump, [header_span]))[1]
        written = run_extract(pool, dump, span_by_offset, needed, offset_of)

    types = {}
    for title in needed:
        ns, redirect, _ = pages[title]
        if title in selected:
            types[title] = selected[title]
        elif ns == NS_MAIN:
            types[title] = "redirect" if redirect else "article-transcluded"
        else:
            types[title] = {NS_TEMPLATE: "template", NS_CATEGORY: "category", NS_MODULE: "module"}.get(ns, "other")
    with open(out_dir / "pages.xml", "w", encoding="utf-8") as xml:
        xml.write(header)
        for _, fragment, _ in written:
            xml.write(f"  {fragment}\n")
        xml.write("</mediawiki>\n")
    with open(out_dir / "titles.tsv", "w", encoding="utf-8") as tsv:
        tsv.write("title\ttype\tincoming_links\tredirect_target\n")
        for title, _, _ in written:
            redirect = pages[title][1] or ""
            count = incoming[title] if not redirect else links[title]
            tsv.write(f"{title}\t{types[title]}\t{count}\t{redirect}\n")

    summary = Counter(types[title] for title, _, _ in written)
    print(f"wrote {len(written)} pages to {out_dir}: " + ", ".join(f"{n} {t}" for t, n in sorted(summary.items())), file=sys.stderr)
    # Magic words such as {{PAGENAME}} or {{lc:...}} look like missing templates, so leave them out.
    missing = [t for t, _ in missing.most_common() if not looks_like_magic_word(t)]
    print("Dynamic template names, pages included: " + ", ".join(f"{p}* {n}" for p, n in expanded.most_common(10)), file=sys.stderr)
    if skipped:
        print("Left out, more than --max-family pages: " + ", ".join(f"{p}* {n}" for p, n in skipped.most_common()), file=sys.stderr)
    print(f"{len(missing)} transcluded titles have no page, the most used: " + ", ".join(missing[:15]), file=sys.stderr)


if __name__ == "__main__":
    main()
