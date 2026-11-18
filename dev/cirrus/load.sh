#!/usr/bin/env bash
# Builds the CirrusSearch indexes of wiki-en-cirrus from wiki-en's database and prints how long each
# step took, the size of the indexes and the memory of Elasticsearch. See "CirrusSearch" in
# dev/README.md.
#
# Starts Elasticsearch and wiki-en-cirrus, waits until wiki-en is fully loaded, that is its
# Meilisearch index is ready, no build or Sync runs and that holds for WAIT_STABLE_SECONDS, then
# creates the indexes from scratch, indexes every page in the two passes CirrusSearch's README
# describes (parse with --skipLinks, then count links with --skipParse) and builds the completion
# suggester's index.
#
# Usage: load.sh
# Environment:
#   INDEX_PROCESSES       parallel ForceSearchIndex processes, default 4
#   INDEX_CHUNKS          page id ranges the processes take one by one, default 24
#   WAIT_STABLE_SECONDS   how long wiki-en must stay loaded before indexing starts, default 120
set -euo pipefail

CIRRUS_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
DEV_DIR=$(dirname "$CIRRUS_DIR")
ES_URL=http://127.0.0.1:9201
WIKI_EN_URL=http://127.0.0.1:8090
WIKI_URL=http://127.0.0.1:8092
INDEX_BASE_NAME=wiki_en_cirrus
PROCESSES=${INDEX_PROCESSES:-4}
CHUNKS=${INDEX_CHUNKS:-24}
WAIT_STABLE_SECONDS=${WAIT_STABLE_SECONDS:-120}
DB_PASSWORD=${DEV_DB_ROOT_PASSWORD:-dev-root-password-not-a-secret}

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
TIMINGS=$WORK/timings

compose() {
  docker compose -f "$CIRRUS_DIR/compose.yaml" "$@"
}

maintenance() {
  compose exec -T -u www-data wiki-en-cirrus php "$@"
}

es() {
  curl -sS --noproxy 127.0.0.1 --max-time 60 "$@"
}

# record <step> <pages> <seconds>: adds a row to the summary and prints it.
record() {
  local rate
  rate=$(awk -v pages="$2" -v seconds="$3" 'BEGIN { printf "%.1f", pages / (seconds > 0 ? seconds : 1) }')
  printf '%-34s %8s pages %6s s %8s pages/s\n' "$1" "$2" "$3" "$rate" | tee -a "$TIMINGS"
}

wait_for() {
  local what=$1 tries=0
  shift
  until "$@" >/dev/null 2>&1; do
    tries=$((tries + 1))
    if ((tries > 120)); then
      echo "$what did not come up within 120 s" >&2
      exit 1
    fi
    sleep 1
  done
}

wiki_en_status() {
  curl -sS --noproxy 127.0.0.1 --max-time 30 \
    "$WIKI_EN_URL/api.php?action=query&meta=meilisearchstatus&format=json&formatversion=2"
}

wiki_en_loaded() {
  wiki_en_status | jq -e '.query.meilisearchstatus.index | .ready == true and .build == null' >/dev/null &&
    ! docker compose -f "$DEV_DIR/compose.yaml" top wiki-en | grep -q 'MeiliSearch:Sync'
}

wait_for_wiki_en() {
  local stable_since=
  echo "== Waiting until wiki-en is loaded and stays so for $WAIT_STABLE_SECONDS s"
  while true; do
    if wiki_en_loaded; then
      stable_since=${stable_since:-$(date +%s)}
      if (($(date +%s) - stable_since >= WAIT_STABLE_SECONDS)); then
        break
      fi
    else
      stable_since=
    fi
    sleep 15
  done
  wiki_en_status | jq -c '.query.meilisearchstatus | {index: .index.ready, documents}'
}

wiki_pages() {
  curl -sS --noproxy 127.0.0.1 --max-time 30 \
    "$WIKI_URL/api.php?action=query&meta=siteinfo&siprop=statistics&format=json&formatversion=2" |
    jq -r '.query.statistics.pages'
}

index_docs() {
  es "$ES_URL/_cat/count/${INDEX_BASE_NAME}_$1?h=count" | tr -d '[:space:]'
}

create_indexes() {
  local started
  echo "== Create the indexes"
  started=$(date +%s)
  maintenance extensions/CirrusSearch/maintenance/UpdateSearchIndexConfig.php --startOver >"$WORK/config.log" 2>&1 ||
    { tail -n 30 "$WORK/config.log" >&2; exit 1; }
  grep -E 'Scanning available plugins|^\s+analysis-|Picking analyzer' "$WORK/config.log" | sort -u
  record "create indexes" 0 $(($(date +%s) - started))
}

# index_pass <label> <ForceSearchIndex options>: runs ForceSearchIndex over CHUNKS page id ranges,
# PROCESSES at a time, and records the documents it sent.
index_pass() {
  local label=$1 started documents
  shift
  echo "== Index, $label, $CHUNKS ranges in $PROCESSES processes"
  started=$(date +%s)
  # The single-quoted script is for sh, which gets the variables from the environment.
  # shellcheck disable=SC2016
  sed 's/$/ '"$*"'/' "$WORK/ranges" |
    CIRRUS_COMPOSE=$CIRRUS_DIR/compose.yaml LOG_DIR=$WORK LABEL=$label xargs -P "$PROCESSES" -L 1 sh -c '
      docker compose -f "$CIRRUS_COMPOSE" exec -T -u www-data wiki-en-cirrus \
        php extensions/CirrusSearch/maintenance/ForceSearchIndex.php "$@" \
        >"$LOG_DIR/$LABEL-$2.log" 2>&1 || { tail -n 20 "$LOG_DIR/$LABEL-$2.log" >&2; exit 1; }
    ' sh
  documents=$(sed -n 's/^Indexed a total of \([0-9]*\) pages.*/\1/p' "$WORK/$label"-*.log | awk '{ s += $1 } END { print s + 0 }')
  record "index, $label" "$documents" $(($(date +%s) - started))
}

build_suggester() {
  local started
  echo "== Completion suggester index"
  started=$(date +%s)
  maintenance extensions/CirrusSearch/maintenance/UpdateSuggesterIndex.php >"$WORK/suggester.log" 2>&1 ||
    { tail -n 30 "$WORK/suggester.log" >&2; exit 1; }
  grep -E 'Exported|Done' "$WORK/suggester.log" || true
  record "completion suggester" "$(index_docs titlesuggest)" $(($(date +%s) - started))
}

report_indexes() {
  local container
  echo
  echo "== Indexes"
  es -X POST "$ES_URL/${INDEX_BASE_NAME}*/_refresh" >/dev/null
  es "$ES_URL/_cat/indices/${INDEX_BASE_NAME}*?v&h=index,docs.count,docs.deleted,store.size&s=index"
  es "$ES_URL/_cat/indices/${INDEX_BASE_NAME}*?h=store.size&bytes=b" |
    awk '{ s += $1 } END { printf "Total on disk: %.1f MiB\n", s / 1048576 }'
  echo
  echo "== Elasticsearch memory"
  es "$ES_URL/_nodes/stats/jvm?filter_path=nodes.*.jvm.mem" |
    jq -r '.nodes[].jvm.mem | "JVM heap: \(.heap_used_in_bytes / 1048576 | floor) MiB used of \(.heap_max_in_bytes / 1048576 | floor) MiB"'
  container=$(compose ps -q elasticsearch)
  docker exec "$container" sh -c 'for s in /proc/[0-9]*/status; do grep -q "^Name:[[:space:]]*java" "$s" && grep VmRSS "$s"; done' |
    awk '{ printf "Java process RSS: %.0f MiB\n", $2 / 1024 }'
  docker stats --no-stream --format 'Container memory: {{.MemUsage}}' "$container"
}

# What else used the CPU, because it slows indexing down.
other_load() {
  echo "Other containers' CPU: $(docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' |
    grep -v '^meilisearch-dev-cirrus-' | awk '$2 + 0 >= 5 { printf "%s %s, ", $1, $2 }')"
}

# check <path and query> <jq filter for titles>: prints the backend that answered and the first titles.
check() {
  local backend
  backend=$(curl -sS --noproxy 127.0.0.1 --max-time 30 -o "$WORK/check.json" -D - "$WIKI_URL/$1" |
    tr -d '\r' | sed -n 's/^[Xx]-[Ss]earch-[Bb]ackend: //p')
  echo "$1: X-Search-Backend: ${backend:-none}, first results: $(jq -r "[$2][:3] | join(\" | \")" "$WORK/check.json")"
}

# check_go <query>: prints where Special:Search sends the search box's Enter.
check_go() {
  curl -sS --noproxy 127.0.0.1 --max-time 30 -o /dev/null -G "$WIKI_URL/index.php" --data-urlencode title=Special:Search \
    --data-urlencode "search=$1" --data-urlencode go=Go -w "Special:Search go '$1': HTTP %{http_code} %{redirect_url}\n"
}

compose up -d --build --quiet-build
wait_for Elasticsearch curl -sf --noproxy 127.0.0.1 "$ES_URL/_cluster/health?wait_for_status=yellow"
wait_for Apache curl -s --noproxy 127.0.0.1 -o /dev/null "$WIKI_URL/"
wait_for_wiki_en

create_indexes
maintenance extensions/CirrusSearch/maintenance/ForceSearchIndex.php --buildChunks "${CHUNKS}total" |
  sed -n 's/.*\(--fromId [0-9]* --toId [0-9]*\)$/\1/p' >"$WORK/ranges"
echo "Pages in the wiki: $(wiki_pages)"
other_load
started=$(date +%s)
index_pass parse --skipLinks --indexOnSkip
other_load
index_pass links --skipParse
other_load
record "index, both passes" "$(($(index_docs content) + $(index_docs general)))" $(($(date +%s) - started))
build_suggester
report_indexes

echo
echo "== Checks"
check 'api.php?action=query&list=search&srsearch=moon&srwhat=text&format=json&formatversion=2' '.query.search[].title'
check 'api.php?action=opensearch&search=moo&namespace=0&format=json&formatversion=2' '.[1][]'
check 'api.php?action=opensearch&search=moo&namespace=0&format=json&cirrusDumpQuery=1' '.[].path'
check 'rest.php/v1/search/title?q=moo&limit=10' '.pages[].title'
check_go moon
echo "Jobs of CirrusSearch in wiki-en's job table: $(docker compose -f "$DEV_DIR/compose.yaml" exec -T \
  -e MYSQL_PWD="$DB_PASSWORD" db mariadb -uroot -N -B wiki_en -e "SELECT COUNT(*) FROM job WHERE job_cmd LIKE 'cirrus%'")"

echo
echo "== Timings"
cat "$TIMINGS"
