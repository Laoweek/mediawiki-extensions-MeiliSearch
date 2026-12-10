#!/usr/bin/env bash
# Loads a corpus into a dev wiki and builds its search indexes: installs the wiki when it has no
# LocalSettings.php yet, imports dev/data/<dump>-20261101/corpus/pages.xml, renders every page to
# fill the link tables and the parser cache, updates the site statistics and the database search
# index, and runs MeiliSearch:Sync until the index is ready. Prints how long each step took. See
# dev/README.md.
#
# Usage: load.sh <en|zh> [--reset] [--second-build]
#   en              wiki-en, http://127.0.0.1:8090, corpus from simplewiki
#   zh              wiki-zh, http://127.0.0.1:8091, corpus from zhwiki
#   --reset         first deletes the wiki's database, LocalSettings.php and Meilisearch indexes
#   --second-build  then runs Sync once more with --rebuild, to time a rebuild
# Environment:
#   RENDER_SHARDS         parallel render processes, default 6
#   DEV_DB_ROOT_PASSWORD, DEV_MEILI_MASTER_KEY  as in compose.yaml
set -euo pipefail

DEV_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
usage() {
  echo "usage: $0 <en|zh> [--reset] [--second-build]" >&2
  exit 2
}
case ${1:-} in
  en) DUMP=simplewiki PORT=8090 ;;
  zh) DUMP=zhwiki PORT=8091 ;;
  *) usage ;;
esac
WIKI_LANG=$1
RESET=false
SECOND_BUILD=false
for option in "${@:2}"; do
  case $option in
    --reset) RESET=true ;;
    --second-build) SECOND_BUILD=true ;;
    *) usage ;;
  esac
done
SERVICE=wiki-$WIKI_LANG
DB_NAME=wiki_$WIKI_LANG
DB_PASSWORD=${DEV_DB_ROOT_PASSWORD:-dev-root-password-not-a-secret}
MEILI_MASTER_KEY=${DEV_MEILI_MASTER_KEY:-dev-master-key-not-a-secret}
MEILI_URL=http://127.0.0.1:7710
WIKI_URL=http://127.0.0.1:$PORT
ADMIN_PASSWORD=dev-admin-password-not-a-secret
KEY_DESCRIPTION="MediaWiki dev $DB_NAME"
CORPUS=$DEV_DIR/data/$DUMP-20261101/corpus
RENDER_SHARDS=${RENDER_SHARDS:-6}

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
TIMINGS=$WORK/timings

compose() {
  docker compose -f "$DEV_DIR/compose.yaml" "$@"
}

mw() {
  compose exec -T -u www-data -w /var/www/html "$SERVICE" "$@"
}

maintenance() {
  mw php maintenance/run.php "$@"
}

sql() {
  compose exec -T -e MYSQL_PWD="$DB_PASSWORD" db mariadb -uroot -N -B "$@"
}

meili() {
  local method=$1 path=$2
  shift 2
  curl -sS --noproxy 127.0.0.1 --max-time 30 -X "$method" -H "Authorization: Bearer $MEILI_MASTER_KEY" \
    -H 'Content-Type: application/json' "$@" "$MEILI_URL$path"
}

# record <step> <pages> <seconds>: adds a row to the summary and prints it.
record() {
  local rate
  rate=$(awk -v pages="$2" -v seconds="$3" 'BEGIN { printf "%.1f", pages / (seconds > 0 ? seconds : 1) }')
  printf '%-28s %8s pages %6s s %8s pages/s\n' "$1" "$2" "$3" "$rate" | tee -a "$TIMINGS"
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

has_local_settings() {
  compose exec -T "$SERVICE" test -f /var/www/data/LocalSettings.php
}

reset_wiki() {
  echo "== Reset $DB_NAME"
  sql -e "DROP DATABASE IF EXISTS $DB_NAME"
  compose exec -T "$SERVICE" rm -f /var/www/data/LocalSettings.php
  local uid key
  for uid in $(meili GET '/indexes?limit=1000' | jq -r --arg prefix "${DB_NAME}_" '.results[].uid | select(startswith($prefix))'); do
    meili DELETE "/indexes/$uid" >/dev/null
    echo "Deleted the index $uid"
  done
  for key in $(meili GET '/keys?limit=1000' | jq -r --arg d "$KEY_DESCRIPTION" '.results[] | select(.description == $d) | .uid'); do
    meili DELETE "/keys/$key" >/dev/null
  done
}

# The key README.md tells operators to create.
wiki_key() {
  local actions='["search", "documents.add", "documents.get", "documents.delete", "indexes.create",
    "indexes.get", "indexes.delete", "indexes.swap", "indexes.compact", "settings.update",
    "tasks.get", "stats.get", "version"]'
  meili POST /keys --data-binary \
    "{\"description\": \"$KEY_DESCRIPTION\", \"actions\": $actions, \"indexes\": [\"*\"], \"expiresAt\": null}" |
    jq -r '.key // empty'
}

install_wiki() {
  echo "== Install $DB_NAME"
  local key
  key=$(wiki_key)
  if [[ -z $key ]]; then
    echo "Could not create the wiki's Meilisearch key" >&2
    exit 1
  fi
  compose exec -T "$SERVICE" sh -c 'mkdir -p /var/www/data/log && chown -R www-data:www-data /var/www/data'
  maintenance install --dbtype=mysql --dbserver=db --dbname="$DB_NAME" --dbuser=root \
    --dbpass="$DB_PASSWORD" --server="$WIKI_URL" --scriptpath= --lang="$WIKI_LANG" \
    --pass="$ADMIN_PASSWORD" --confpath=/var/www/data "Dev $DUMP" Admin
  printf '%s\n' "require_once '/srv/dev/LocalSettings.dev.php';" \
    "\$wgMeiliSearchUrl = 'http://meilisearch:7700';" "\$wgMeiliSearchApiKey = '$key';" |
    mw sh -c 'cat >> /var/www/data/LocalSettings.php'
  # Creates the tables of the extensions that LocalSettings.dev.php loads.
  maintenance update --quick
}

import_corpus() {
  local pages started
  pages=$(($(wc -l <"$CORPUS/titles.tsv") - 1))
  echo "== Import $pages pages from $CORPUS/pages.xml"
  started=$(date +%s)
  maintenance importDump --no-updates --report=5000 <"$CORPUS/pages.xml"
  record import "$pages" $(($(date +%s) - started))
}

# render_phase <phase>: runs dev/mediawiki/RenderPages.php in RENDER_SHARDS parallel processes.
render_phase() {
  local phase=$1 started shard rendered pids=() failed=0
  echo "== Render, phase $phase, in $RENDER_SHARDS processes"
  started=$(date +%s)
  for ((shard = 0; shard < RENDER_SHARDS; shard++)); do
    maintenance /srv/dev/RenderPages.php --phase="$phase" --shards="$RENDER_SHARDS" --shard="$shard" \
      >"$WORK/render-$phase-$shard.log" 2>&1 &
    pids+=($!)
  done
  for shard in "${!pids[@]}"; do
    if ! wait "${pids[$shard]}"; then
      echo "Render shard $shard failed:" >&2
      tail -n 20 "$WORK/render-$phase-$shard.log" >&2
      failed=1
    fi
  done
  if ((failed)); then
    exit 1
  fi
  grep -h 'Could not render' "$WORK"/render-"$phase"-*.log || true
  rendered=$(sed -n 's/^Rendered \([0-9]*\) pages$/\1/p' "$WORK"/render-"$phase"-*.log | awk '{ s += $1 } END { print s + 0 }')
  record "render $phase" "$rendered" $(($(date +%s) - started))
}

# Category pages first, while they have no members, because rendering a hidden category's page
# makes a job touch its members. Members then touch their categories, so a last phase renders
# what became stale.
render_pages() {
  render_phase categories
  maintenance runJobs --quiet
  render_phase others
  maintenance runJobs --quiet
  render_phase stale
}

update_search_tables() {
  local started
  echo "== Site statistics, database search index and jobs"
  started=$(date +%s)
  maintenance initSiteStats --update >/dev/null
  maintenance rebuildtextindex >/dev/null
  maintenance runJobs --quiet
  record "statistics, text index, jobs" "$(sql "$DB_NAME" -e 'SELECT COUNT(*) FROM page')" $(($(date +%s) - started))
}

# What the corpus lacks: pages with script errors and transcluded pages that were not imported.
report_gaps() {
  local category
  category=$(curl -sS --noproxy 127.0.0.1 "$WIKI_URL/api.php?action=query&meta=allmessages&ammessages=scribunto-common-error-category&amenableparser=1&format=json&formatversion=2" |
    jq -r '.query.allmessages[0].content' | tr ' ' '_')
  echo "Pages with script errors: $(sql "$DB_NAME" -e "SELECT COALESCE(SUM(cat_pages), 0) FROM category WHERE cat_title = '$category'")"
  echo "Main namespace pages with script errors: $(sql "$DB_NAME" -e "SELECT COUNT(*) FROM categorylinks JOIN page ON page_id = cl_from WHERE cl_to = '$category' AND page_namespace = 0")"
  echo "Parser cache entries: $(sql "$DB_NAME" -e "SELECT COUNT(*) FROM objectcache WHERE keyname LIKE '%:pcache:%'")"
  echo "Transcluded pages that do not exist, the most used:"
  sql "$DB_NAME" -e "SELECT COUNT(*) AS uses, lt_namespace, lt_title FROM templatelinks
    JOIN linktarget ON lt_id = tl_target_id
    LEFT JOIN page ON page_namespace = lt_namespace AND page_title = lt_title
    WHERE page_id IS NULL GROUP BY lt_namespace, lt_title ORDER BY uses DESC LIMIT 10"
}

index_ready() {
  local status
  status=$(maintenance MeiliSearch:Sync --status) &&
    grep -q '^Build: none' <<<"$status" && grep -q '^Ready: yes' <<<"$status"
}

# sync <label> [--rebuild]: runs Sync until the index is ready. Only the first run gets --rebuild,
# because Sync restarts a running build whenever it sees the option.
sync_index() {
  local label=$1 option=${2:-} run pages waited elapsed started
  echo "== MeiliSearch:Sync, $label"
  started=$(date +%s)
  # A run stops at Sync's memory limit, or fails when Meilisearch is busy with other indexes, and
  # the next run continues the build.
  for ((run = 1; run <= 30; run++)); do
    if ! maintenance MeiliSearch:Sync --max-seconds=86400 ${option:+"$option"} | tee -a "$WORK/sync-$label.log"; then
      echo "Sync run $run failed, see above. The next run continues."
    fi
    option=
    if index_ready; then
      break
    fi
    if ((run == 30)); then
      echo "The index is not ready after 30 runs of Sync" >&2
      exit 1
    fi
  done
  elapsed=$(($(date +%s) - started))
  pages=$(sed -n 's/^Started a full build of \([0-9]*\) pages.*/\1/p' "$WORK/sync-$label.log" | tail -n 1)
  # Sync waits twice for the web servers' cached index state, which says nothing about its speed.
  waited=$(sed -n 's/^Waiting \([0-9]*\) seconds.*/\1/p' "$WORK/sync-$label.log" | awk '{ s += $1 } END { print s + 0 }')
  if grep -q 'the host has only' "$WORK/sync-$label.log"; then
    echo "Sync paused because the host seemed short of memory, see above."
  fi
  record "Sync $label" "${pages:-0}" $((elapsed - waited))
}

# check_backend <engine parameter or empty> <expected X-Search-Backend>
check_backend() {
  local query actual
  query=$(awk -F'\t' 'NR > 1 && $2 ~ /^article/ { print $1; exit }' "$CORPUS/titles.tsv")
  actual=$(curl -sS --noproxy 127.0.0.1 -o "$WORK/search.json" -D - -G "$WIKI_URL/api.php" \
    --data-urlencode action=query --data-urlencode list=search --data-urlencode "srsearch=$query" \
    --data-urlencode format=json --data-urlencode formatversion=2 ${1:+--data-urlencode "searchengine=$1"} |
    tr -d '\r' | sed -n 's/^[Xx]-[Ss]earch-[Bb]ackend: //p' | tail -n 1)
  echo "list=search '$query'${1:+ with searchengine=$1}: X-Search-Backend: ${actual:-none}," \
    "first results: $(jq -r '[.query.search[:3][].title] | join(" | ")' "$WORK/search.json")"
  [[ $actual == "$2" ]]
}

if [[ ! -f $CORPUS/pages.xml ]]; then
  echo "No corpus at $CORPUS/pages.xml. Run dev/corpus/select.py first, see dev/README.md." >&2
  exit 1
fi

compose up -d db meilisearch "$SERVICE"
wait_for MariaDB compose exec -T db healthcheck.sh --connect --innodb_initialized
wait_for Meilisearch curl -sf --noproxy 127.0.0.1 "$MEILI_URL/health"
wait_for Apache curl -s --noproxy 127.0.0.1 -o /dev/null "$WIKI_URL/"

if $RESET; then
  reset_wiki
fi
if ! has_local_settings; then
  install_wiki
fi
if (($(sql "$DB_NAME" -e 'SELECT COUNT(*) FROM page') > 1)); then
  echo "$DB_NAME already has pages. Run $0 $WIKI_LANG --reset to load it again." >&2
  exit 1
fi

import_corpus
render_pages
update_search_tables
report_gaps
sync_index "first build"
if $SECOND_BUILD; then
  sync_index "second build" --rebuild
fi

echo "== Checks"
check_backend "" meilisearch
check_backend database database

echo
echo "== Timings"
cat "$TIMINGS"
