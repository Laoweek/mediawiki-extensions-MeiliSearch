#!/usr/bin/env bash
# Downloads the pinned Wikipedia dump of one wiki into dev/data/<wiki>-<date>/ and checks its sha1:
# the pages-articles multistream file, its index, and the wiki's namespace names and aliases.
# A file that is already there with the right sha1 is not downloaded again.
#
# Usage: fetch.sh <simplewiki|zhwiki>
set -euo pipefail

DATE=20261101
case ${1:-} in
  simplewiki | zhwiki) WIKI=$1 ;;
  *)
    echo "usage: $0 <simplewiki|zhwiki>" >&2
    exit 2
    ;;
esac

DATA_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/data/$WIKI-$DATE
BASE_URL=https://dumps.wikimedia.org/$WIKI/$DATE
API_URL=https://${WIKI%wiki}.wikipedia.org/w/api.php
FILES="$WIKI-$DATE-pages-articles-multistream.xml.bz2 $WIKI-$DATE-pages-articles-multistream-index.txt.bz2"

mkdir -p "$DATA_DIR"
cd "$DATA_DIR"

curl -fsS --retry 3 -o sha1sums.txt "$BASE_URL/$WIKI-$DATE-sha1sums.txt"

for file in $FILES; do
  expected=$(awk -v name="$file" '$2 == name { print $1 }' sha1sums.txt)
  if [[ -z $expected ]]; then
    echo "$file is not listed in $BASE_URL/$WIKI-$DATE-sha1sums.txt" >&2
    exit 1
  fi
  if [[ -f $file ]] && [[ $(shasum -a 1 "$file" | cut -d' ' -f1) == "$expected" ]]; then
    echo "$file: present, sha1 OK"
    continue
  fi
  echo "$file: downloading"
  curl -fS --progress-bar --retry 3 -C - -o "$file" "$BASE_URL/$file"
  actual=$(shasum -a 1 "$file" | cut -d' ' -f1)
  if [[ $actual != "$expected" ]]; then
    echo "$file: sha1 $actual, expected $expected. Delete the file and run again." >&2
    exit 1
  fi
  echo "$file: sha1 OK"
done

# select.py needs the namespace aliases, for example "Image:" for "File:", which the dump lacks.
curl -fsS --retry 3 -o siteinfo.json -G "$API_URL" --data-urlencode action=query \
  --data-urlencode meta=siteinfo --data-urlencode 'siprop=namespaces|namespacealiases' \
  --data-urlencode format=json --data-urlencode formatversion=2
echo "siteinfo.json: saved"
