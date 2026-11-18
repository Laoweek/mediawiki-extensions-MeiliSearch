"""Rough wikitext to plain text, titles and word helpers shared by the benchmark scripts.

Approximate on purpose: templates are dropped, not expanded, so infobox and navbox text that the
wiki indexes is missing here.
"""

import html
import re
import unicodedata

# Prefixes that make a link point outside the main namespace (namespaces, aliases, interwikis)
NON_ARTICLE_PREFIXES = {
    "file", "image", "media", "category", "template", "t", "wikipedia", "wp", "project", "help",
    "portal", "user", "talk", "special", "module", "draft", "mediawiki", "wiktionary", "wikt",
    "commons", "w", "en", "s", "q", "b", "n", "v", "d", "m", "meta", "mw", "wikisource",
    "wikiquote", "wikibooks", "wikinews", "wikiversity", "wikidata", "species", "wikispecies",
    "c", "voy", "wikivoyage", "simple", "metawikimedia", "phab", "doi", "rfc", "gerrit",
    "zh", "文件", "檔案", "档案", "图像", "圖像", "分类", "分類", "模板", "维基百科", "維基百科", "帮助", "幫助",
    "主题", "主題", "用户", "用戶", "特殊", "媒体", "媒體", "模块", "模組", "草稿",
}

STOPWORDS = set("""
a about above after again against all also am an and any are as at be because been before being
below between both but by can could did do does doing down during each few for from further had
has have having he her here hers herself him himself his how i if in into is it its itself just
me more most my myself no nor not now of off on once only or other our ours ourselves out over
own same she should so some such than that the their theirs them themselves then there these
they this those through to too under until up very was we were what when where which while who
whom why will with would you your yours yourself yourselves one two three many much may might
must shall upon within without among around became become becomes made make makes known called
used use uses using like well first second new old part since often usually there's it's
""".split())

DISAMBIGUATION = re.compile(
    r"\{\{\s*(?:disambig\w*|dab|disamb|geodis|hndis|surname|given name|set index\w*|"
    r"letter-number combination disambiguation|place name disambiguation|"
    r"消歧义|消歧義|人名消歧义|人名消歧義|地名消歧义|地名消歧義|分歧|搬家)\s*[|}]",
    re.IGNORECASE,
)
COMMENT = re.compile(r"<!--.*?-->", re.DOTALL)
REF = re.compile(r"<ref[^>/]*/>|<ref[^>]*>.*?</ref>", re.DOTALL | re.IGNORECASE)
DROPPED_ELEMENTS = re.compile(
    r"<(gallery|math|chem|score|timeline|syntaxhighlight|source|pre|code|nowiki|imagemap|mapframe|graph)"
    r"[^>]*>.*?</\1>",
    re.DOTALL | re.IGNORECASE,
)
TEMPLATE = re.compile(r"\{\{[^{}]*\}\}")
TABLE = re.compile(r"\{\|(?:(?!\{\|).)*?\|\}", re.DOTALL)
INNER_LINK = re.compile(r"\[\[([^\[\]]*)\]\]([a-z]*)")
EXTERNAL_LINK = re.compile(r"\[(?:https?:)?//[^\s\]]+(?:\s([^\]]*))?\]")
TAG = re.compile(r"<[^>]+>")
HEADING = re.compile(r"^=+.*=+\s*$", re.MULTILINE)
# Marks where the lead lost a template, table or reference, so phrases never span one
REMOVED = "\u2016"
WORD = re.compile(r"[^\W\d_]+(?:['’][^\W\d_]+)?", re.UNICODE)


def normalize_title(text: str) -> str | None:
    """Main-namespace title as MediaWiki stores it, or None for links to other namespaces."""
    text = html.unescape(text).split("#", 1)[0].replace("_", " ")
    text = re.sub(r"\s+", " ", text).strip()
    if not text or text.startswith(":") and ":" in text[1:]:
        return None
    text = text.lstrip(":").strip()
    if ":" in text and text.split(":", 1)[0].strip().lower() in NON_ARTICLE_PREFIXES:
        return None
    if not text:
        return None
    return text[0].upper() + text[1:]


def clean_anchor(text: str) -> str | None:
    if any(mark in text for mark in ("{{", "}}", "[[", "]]", "|", "=")):
        return None
    text = TAG.sub("", html.unescape(text)).replace("'''", "").replace("''", "")
    text = re.sub(r"\s+", " ", text).strip()
    return text or None


def is_disambiguation(title: str, wikitext: str) -> bool:
    return (title.endswith(("(disambiguation)", "(消歧义)", "(消歧義)"))
            or DISAMBIGUATION.search(wikitext) is not None)


def _replace_link(match: re.Match) -> str:
    inner, trail = match.group(1), match.group(2)
    target, _, shown = inner.partition("|")
    if normalize_title(target) is None:
        return ""
    return (shown.rsplit("|", 1)[-1] if shown else target.lstrip(":")) + trail


def plain_text(wikitext: str, removed: str = " ") -> str:
    """Plain text, with `removed` in place of each template, table, reference and similar element."""
    text = COMMENT.sub("", wikitext)
    text = REF.sub(removed, text)
    text = DROPPED_ELEMENTS.sub(removed, text)
    for pattern in (TEMPLATE, TABLE):
        while True:
            text, count = pattern.subn(removed, text)
            if not count:
                break
    while True:
        text, count = INNER_LINK.subn(_replace_link, text)
        if not count:
            break
    text = EXTERNAL_LINK.sub(lambda match: match.group(1) or "", text)
    text = TAG.sub("", text)
    text = html.unescape(text).replace("'''", "").replace("''", "")
    text = re.sub(r"__[A-Z]+__", "", text)
    return text


def lead_and_body(wikitext: str) -> tuple[str, str]:
    """The first prose paragraph before the first heading (at least 8 words when the lead has them),
    with REMOVED where markup was dropped, and the whole page as plain text without headings."""
    heading = HEADING.search(wikitext)
    lead_source = wikitext[: heading.start()] if heading else wikitext
    paragraphs = []
    for paragraph in re.split(r"\n\s*\n", plain_text(lead_source, f" {REMOVED} ")):
        lines = [line.strip() for line in paragraph.splitlines() if line.strip() and line.strip()[0] not in "*#:;|!"]
        prose = " ".join(lines).strip()
        if prose:
            paragraphs.append(prose)
        if len(" ".join(paragraphs).split()) >= 8:
            break
    lead = re.sub(r"\s+", " ", " ".join(paragraphs)).strip()
    body = re.sub(r"\s+", " ", HEADING.sub(" ", plain_text(wikitext))).strip()
    return lead, body


def tokens(text: str) -> list[str]:
    return [word.lower() for word in WORD.findall(text)]


def strip_diacritics(text: str) -> str:
    decomposed = unicodedata.normalize("NFKD", text)
    return unicodedata.normalize("NFC", "".join(char for char in decomposed if not unicodedata.combining(char)))


def fold_key(text: str) -> str:
    """The extension's Enter key: NFKC, lower case, without whitespace, punctuation and symbols."""
    text = unicodedata.normalize("NFKC", text).lower()
    return "".join(char for char in text if unicodedata.category(char)[0] in "LN")


def loose_key(text: str) -> str:
    """fold_key without diacritics, to tell whether two names differ only in case, punctuation
    or accents."""
    return fold_key(strip_diacritics(text))
