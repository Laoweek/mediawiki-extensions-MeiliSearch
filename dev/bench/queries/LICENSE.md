# Licenses of the query sets

The files in this directory and `dev/corpus/simplewiki/include.txt` are not under the repository's MIT license.

## Wikipedia text

The query sets in `en/` and `zh/`, and `dev/corpus/simplewiki/include.txt`, contain page titles, link texts and short phrases from the 2026-11-01 dumps of [Simple English Wikipedia](https://simple.wikipedia.org) and [Chinese Wikipedia](https://zh.wikipedia.org), written by Wikipedia contributors. They are licensed under the [Creative Commons Attribution-ShareAlike 4.0 International License](https://creativecommons.org/licenses/by-sa/4.0/).

The texts were selected and sampled, and some were changed to make queries: lowercased, stripped of punctuation and accents, given a typo, shortened to a few words with common words and numbers left out, cut to two or three characters of a title, converted between traditional and simplified Chinese, or written in pinyin or its initials. `dev/bench/queries_en.py` and `dev/bench/queries_zh.py` make these changes.

## DBpedia-Entity v2

`en/entity.tsv` contains 404 of the 467 queries of [DBpedia-Entity v2](https://github.com/iai-group/DBpedia-Entity) and their relevance judgements, with the judged entities mapped to Simple English Wikipedia titles. Queries and judgements whose entities have no Simple English Wikipedia article are left out. The titles are Wikipedia text as above. The queries and judgements are under this license:

```
MIT License

Copyright (c) 2017 IAI group

Permission is hereby granted, free of charge, to any person obtaining a copy
of this data collection and associated documentation files, to deal
in the collection without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the collection, and to permit persons to whom the collection is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE COLLECTION IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE COLLECTION OR THE USE OR OTHER DEALINGS IN THE
COLLECTION.
```
