#!/usr/bin/env bash
# End-to-end test of the MeiliSearch extension, run by .github/workflows/ci.yml.
#
# Starts a throwaway Meilisearch and an official MediaWiki image with SQLite, installs a wiki in
# the fixture language, imports fixtures/<language>/pages.xml, builds the index with
# MeiliSearch:Sync and checks every search surface over HTTP, and the search box, Enter and
# Special:Search in browsers. Last, it removes the index and checks that the job queue alone
# builds it again. The queries and the titles they must find are in
# fixtures/<language>/cases.json, so this script holds no wiki content.
#
# Usage: run.sh <fixture language, for example en>
#
# Needs docker, curl and jq. The images come from these variables:
#   MEDIAWIKI_TEST_IMAGE    official MediaWiki image, default mediawiki:1.47
#   MEILISEARCH_TEST_IMAGE  Meilisearch image, default getmeili/meilisearch:v1.56
#   COMPOSER_TEST_IMAGE     Composer image that installs the extension's dependencies, default composer:2
#   BROWSER_TEST_IMAGES     Selenium standalone images, separated by spaces, each a browser that
#                           searches the wiki. The default runs Chrome 96 and Firefox 95, the
#                           oldest versions in Baseline 2021, and the newest Chrome and Firefox.
#                           Set it empty to skip the browsers.
# It binds 127.0.0.1:8080 and 127.0.0.1:7700 and removes its containers when it ends. To run
# beside something else on those ports, or beside another run from a separate checkout, set:
#   E2E_MW_PORT, E2E_MEILI_PORT  the two host ports, default 8080 and 7700
#   E2E_NAME                     prefix of the container and network names, default e2e
#
# Prints one PASS or FAIL line per check and a summary. When a check fails it prints the
# MediaWiki and Meilisearch logs and exits 1.

set -euo pipefail

E2E_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
if [[ $# -ne 1 || ! -f "$E2E_DIR/fixtures/${1:-}/cases.json" ]]; then
  echo "usage: $0 <fixture language, one of: $(ls "$E2E_DIR/fixtures")>" >&2
  exit 2
fi
MEDIAWIKI_TEST_IMAGE=${MEDIAWIKI_TEST_IMAGE:-mediawiki:1.47}
MEILI_IMAGE=${MEILISEARCH_TEST_IMAGE:-getmeili/meilisearch:v1.56}
COMPOSER_IMAGE=${COMPOSER_TEST_IMAGE:-composer:2}
# Baseline 2021, as browserslist resolves it, starts at Chrome and Edge 96, Firefox 95 and Safari
# 15.2. Edge 96 runs the engine of Chrome 96, and no Selenium image runs Safari.
BROWSER_IMAGES=${BROWSER_TEST_IMAGES-selenium/standalone-chrome:96.0 selenium/standalone-firefox:95.0 selenium/standalone-chrome:latest selenium/standalone-firefox:latest}

FIXTURE_LANG=$1
EXT_DIR=$(cd "$E2E_DIR/../.." && pwd)
CASES=$E2E_DIR/fixtures/$FIXTURE_LANG/cases.json

E2E_NAME=${E2E_NAME:-e2e}
NETWORK=$E2E_NAME-search
MW=$E2E_NAME-mw
MEILI=$E2E_NAME-meili
BROWSER=$E2E_NAME-browser
MW_PORT=${E2E_MW_PORT:-8080}
MEILI_PORT=${E2E_MEILI_PORT:-7700}
# Master key of the test container. The wiki gets the narrower key that create_wiki_key makes.
MEILI_KEY=e2e-throwaway-master-key-not-a-secret
WIKI_KEY=
ADMIN_USER=Admin
ADMIN_PASSWORD=e2e-admin-password-not-a-secret
BASE=http://127.0.0.1:$MW_PORT
MEILI_URL=http://127.0.0.1:$MEILI_PORT
MW_EXT=/var/www/html/extensions/MeiliSearch
MW_FIXTURES=$MW_EXT/tests/e2e/fixtures/$FIXTURE_LANG
SRPROP='snippet|titlesnippet|redirecttitle|redirectsnippet|sectiontitle|sectionsnippet|timestamp|size|wordcount'

WORK=$(mktemp -d)
BODY=$WORK/body
HEADERS=$WORK/headers
COOKIES=$WORK/cookies
COOKIE_ARGS=()
STATUS=000
PROBLEMS=()
PASSED=0
FAILED=()

# --- Reporting -------------------------------------------------------------------------------

pass() {
  PASSED=$((PASSED + 1))
  printf 'PASS %s\n' "$1"
}

fail() {
  FAILED+=("$1")
  printf 'FAIL %s: %s\n' "$1" "$2"
  if [[ ${GITHUB_ACTIONS:-} == true ]]; then
    local message="$1: $2"
    message=${message//'%'/'%25'}
    message=${message//$'\r'/'%0D'}
    message=${message//$'\n'/'%0A'}
    printf '::error title=search e2e (%s)::%s\n' "$FIXTURE_LANG" "$message"
  fi
}

problem() {
  PROBLEMS+=("$1")
}

# finish <label>: PASS when the check collected no problems, FAIL with all of them otherwise.
finish() {
  if ((${#PROBLEMS[@]} == 0)); then
    pass "$1"
  else
    local IFS=';'
    fail "$1" "${PROBLEMS[*]}"
  fi
  PROBLEMS=()
}

group() {
  echo "::group::$1"
}

endgroup() {
  echo "::endgroup::"
}

# --- HTTP ------------------------------------------------------------------------------------

# request <GET|POST> <path> [name=value ...]: calls the wiki with URL-encoded parameters, sets
# STATUS and writes the response body to $BODY and its headers to $HEADERS.
request() {
  local method=$1 path=$2
  shift 2
  local args=() pair
  if [[ $method == GET ]]; then
    args+=(-G)
  fi
  for pair in "$@"; do
    args+=(--data-urlencode "$pair")
  done
  STATUS=$(curl -sS --noproxy 127.0.0.1 --max-time 60 "${COOKIE_ARGS[@]}" -D "$HEADERS" -o "$BODY" \
    -w '%{http_code}' "${args[@]}" "$BASE$path") || STATUS=000
}

get() {
  request GET "$@"
}

api() {
  request GET /api.php format=json formatversion=2 "$@"
}

api_post() {
  request POST /api.php format=json formatversion=2 "$@"
}

# special_title <canonical name>: the page's title in the content language. A wiki in another
# language answers Special:<name> with a redirect to that title, which the checks must not see.
special_title() {
  api action=query meta=siteinfo siprop='namespaces|specialpagealiases'
  jq -r --arg name "$1" \
    '.query.namespaces["-1"].name + ":" + (.query.specialpagealiases[] | select(.realname == $name) | .aliases[0])' \
    "$BODY"
}

backend() {
  { grep -i '^x-search-backend:' "$HEADERS" || true; } | tail -n 1 | cut -d: -f2- | tr -d ' \r' |
    tr '[:upper:]' '[:lower:]'
}

# json [jq options...] <filter>: true when the filter over $BODY yields true.
json() {
  jq -e "$@" "$BODY" >/dev/null 2>&1
}

search_titles() {
  jq -r '[.query.search[]?.title] | join(" | ")' "$BODY" 2>/dev/null || true
}

expect_http() {
  if [[ $STATUS != "$1" ]]; then
    problem "HTTP $STATUS, expected $1"
  fi
}

expect_backend() {
  local actual
  actual=$(backend)
  if [[ $actual != "$1" ]]; then
    problem "X-Search-Backend '$actual', expected '$1'"
  fi
}

# page_info <title>: prints the wiki's page record (title, pageid, fullurl) as JSON.
page_info() {
  curl -sS --noproxy 127.0.0.1 --max-time 30 -G --data-urlencode action=query \
    --data-urlencode prop=info --data-urlencode inprop=url --data-urlencode "titles=$1" \
    --data-urlencode format=json --data-urlencode formatversion=2 "$BASE/api.php" |
    jq -c '.query.pages[0]'
}

# canonical <title>: the title as the wiki displays it, for example with a localized namespace.
canonical() {
  page_info "$1" | jq -r .title
}

# field <json> <key>: a string field of a test item from cases.json, empty when absent or null.
field() {
  jq -r --arg key "$2" '.[$key] // empty' <<<"$1"
}

# poll <seconds> <command...>: runs the command every second until it succeeds.
poll() {
  local deadline=$((SECONDS + $1))
  shift
  until "$@"; do
    if ((SECONDS >= deadline)); then
      return 1
    fi
    sleep 1
  done
}

# --- Meilisearch and the wiki container ------------------------------------------------------

# meili <method> <path> [curl options...]: calls Meilisearch with the master key, prints the body.
meili() {
  local method=$1 path=$2
  shift 2
  curl -sS --noproxy 127.0.0.1 --max-time 10 -X "$method" -H "Authorization: Bearer $MEILI_KEY" \
    -H 'Content-Type: application/json' "$@" "$MEILI_URL$path"
}

meili_http_status() {
  curl -s --noproxy 127.0.0.1 --max-time 10 -o /dev/null -w '%{http_code}' \
    -H "Authorization: Bearer $MEILI_KEY" "$MEILI_URL$1" || true
}

mw() {
  docker exec -u www-data -w /var/www/html "$MW" "$@"
}

mw_stdin() {
  docker exec -i -u www-data -w /var/www/html "$MW" "$@"
}

maintenance() {
  mw php maintenance/run.php "$@"
}

dump_logs() {
  group "MediaWiki container log"
  docker logs --tail 300 "$MW" 2>&1 || true
  endgroup
  group "MediaWiki debug logs"
  docker exec "$MW" sh -c 'for f in /var/www/data/log/*.log; do echo "== $f"; tail -n 300 "$f"; done' || true
  endgroup
  group "MeiliSearch:Sync --status"
  maintenance MeiliSearch:Sync --status || true
  endgroup
  group "Meilisearch log"
  docker logs --tail 300 "$MEILI" 2>&1 || true
  endgroup
  group "Meilisearch indexes and failed tasks"
  meili GET '/indexes?limit=100' | jq . || true
  meili GET '/tasks?statuses=failed&limit=20' | jq . || true
  endgroup
}

on_exit() {
  local status=$?
  if ((status != 0 || ${#FAILED[@]} > 0)); then
    dump_logs
  fi
  docker rm -f "$BROWSER" "$MW" "$MEILI" >/dev/null 2>&1 || true
  docker network rm "$NETWORK" >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap on_exit EXIT

die() {
  fail "$1" "$2"
  exit 1
}

# --- Setup -----------------------------------------------------------------------------------

install_composer_dependencies() {
  local php_version
  php_version=$(docker run --rm --entrypoint php "$MEDIAWIKI_TEST_IMAGE" -r 'echo PHP_VERSION;')
  echo "MediaWiki image runs PHP $php_version"
  # Resolve the dependencies for the PHP of the MediaWiki image, not the composer image's.
  docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer \
    -e COMPOSER_ROOT_VERSION=dev-main -v "$EXT_DIR:/app" -w /app --entrypoint sh "$COMPOSER_IMAGE" -c \
    "composer config --global platform.php $php_version && composer update --no-dev --no-interaction --no-progress"
}

start_containers() {
  docker network create "$NETWORK" >/dev/null
  docker run -d --name "$MEILI" --network "$NETWORK" -p "127.0.0.1:$MEILI_PORT:7700" \
    -e MEILI_MASTER_KEY="$MEILI_KEY" -e MEILI_NO_ANALYTICS=true "$MEILI_IMAGE" >/dev/null
  docker run -d --name "$MW" --network "$NETWORK" -p "127.0.0.1:$MW_PORT:80" \
    -v "$EXT_DIR:$MW_EXT:ro" "$MEDIAWIKI_TEST_IMAGE" >/dev/null
}

wait_for() {
  local seconds=$1 what=$2
  shift 2
  if ! poll "$seconds" "$@" >/dev/null 2>&1; then
    die setup "$what did not come up within $seconds s"
  fi
}

# The key README.md tells operators to create, so the test proves its list of actions suffices.
create_wiki_key() {
  local actions='["search", "documents.add", "documents.get", "documents.delete", "indexes.create",
    "indexes.get", "indexes.delete", "indexes.swap", "indexes.compact", "settings.update",
    "tasks.get", "stats.get", "version"]'
  WIKI_KEY=$(meili POST /keys --data-binary \
    "{\"description\": \"MediaWiki\", \"actions\": $actions, \"indexes\": [\"*\"], \"expiresAt\": null}" |
    jq -r '.key // empty')
  if [[ -z $WIKI_KEY ]]; then
    die setup "could not create the wiki's Meilisearch key"
  fi
}

install_wiki() {
  local lang
  lang=$(jq -r .install_lang "$CASES")
  docker exec "$MW" sh -c 'mkdir -p /var/www/data/log && chown -R www-data:www-data /var/www/data'
  maintenance install --dbtype=sqlite --dbpath=/var/www/data --dbname=wiki \
    --server="$BASE" --scriptpath= --lang="$lang" --pass="$ADMIN_PASSWORD" \
    --confpath=/var/www/data "E2E Search Wiki" "$ADMIN_USER"
  {
    docker exec "$MW" cat /var/www/data/LocalSettings.php
    echo "require_once __DIR__ . '/extensions/MeiliSearch/tests/e2e/LocalSettings.e2e.php';"
    echo "\$wgMeiliSearchUrl = 'http://$MEILI:7700';"
    echo "\$wgMeiliSearchApiKey = '$WIKI_KEY';"
  } | docker exec -i "$MW" sh -c 'cat > /var/www/html/LocalSettings.php'
}

import_fixtures() {
  maintenance importDump "$MW_FIXTURES/pages.xml"
  maintenance refreshLinks
  maintenance initSiteStats --update
  # Fills the database search index, which answers while Meilisearch is down.
  maintenance rebuildtextindex
  maintenance runJobs
}

meta_index() {
  meili GET '/indexes?limit=1000' |
    jq -r '[.results[].uid | select(endswith("_meta"))] | if length == 1 then .[0] else empty end'
}

index_ready() {
  local meta
  meta=$(meta_index) || return 1
  [[ -n $meta ]] || return 1
  meili GET "/indexes/$meta/documents/state" | jq -e '
    ([.. | objects | select(has("ready")) | .ready] | any)
    and ([.. | objects | select(has("building")) | .building] | all(. == null))' >/dev/null
}

build_index() {
  local run
  for run in 1 2 3 4 5 6; do
    echo "MeiliSearch:Sync run $run"
    if ! maintenance MeiliSearch:Sync --max-seconds=60; then
      fail "sync" "MeiliSearch:Sync run $run exited with an error"
    fi
    if index_ready; then
      pass "sync: the index is built and ready after $run run(s) of MeiliSearch:Sync"
      return
    fi
  done
  die sync "the meta index state is not ready after $run runs of MeiliSearch:Sync"
}

# --- Checks ----------------------------------------------------------------------------------

count_wiki_pages() {
  local total=0 namespace count
  api action=query meta=siteinfo siprop=namespaces
  for namespace in $(jq -r '.query.namespaces[] | select(.id >= 0) | .id' "$BODY"); do
    api action=query list=allpages "apnamespace=$namespace" apfilterredir=nonredirects aplimit=max
    count=$(jq '.query.allpages | length' "$BODY")
    total=$((total + count))
  done
  echo "$total"
}

check_status() {
  api action=query meta=meilisearchstatus
  expect_http 200
  if ! json '.error == null and .query.meilisearchstatus != null'; then
    problem "no meilisearchstatus in the response: $(head -c 400 "$BODY")"
  elif ! json '[.query.meilisearchstatus | .. | objects | select(has("ready")) | .ready] | any'; then
    problem "no 'ready: true' in $(jq -c .query.meilisearchstatus "$BODY" | head -c 400)"
  fi
  finish "status: api.php meta=meilisearchstatus answers and reports the index ready"

  local generated
  generated=$(jq -r '.query.meilisearchstatus.generated // empty' "$BODY")
  api action=query meta=meilisearchstatus
  # shellcheck disable=SC2016 # $generated in single quotes is a jq variable
  if [[ -z $generated ]]; then
    problem "the report has no 'generated' time"
  elif ! json --arg generated "$generated" '.query.meilisearchstatus.generated == $generated'; then
    problem "a second request collected a new report at $(jq -r .query.meilisearchstatus.generated "$BODY") instead of reusing the one from $generated"
  fi
  finish "status: a second request right after the first gets the same cached report"

  get /index.php "title=$SPECIAL_SEARCH_STATUS"
  expect_http 200
  finish "status: Special:SearchStatus renders"
}

check_indexes() {
  local wiki_pages index_pages index_sections leftovers suffix
  wiki_pages=$(count_wiki_pages)
  index_pages=$(meili GET "/indexes/$PAGES_INDEX/stats" | jq -r '.numberOfDocuments // "none"')
  index_sections=$(meili GET "/indexes/$SECTIONS_INDEX/stats" | jq -r '.numberOfDocuments // "none"')
  leftovers=$(meili GET '/indexes?limit=1000' | jq -r '[.results[].uid | select(endswith("_next"))] | join(" ")')
  if [[ $index_pages != "$wiki_pages" ]]; then
    problem "$PAGES_INDEX has $index_pages documents, the wiki has $wiki_pages pages that are not redirects"
  fi
  if ! [[ $index_sections =~ ^[0-9]+$ && $index_pages =~ ^[0-9]+$ ]] || ((index_sections < index_pages)); then
    problem "$SECTIONS_INDEX has $index_sections documents, fewer than one lead section per page"
  fi
  if [[ -n $leftovers ]]; then
    problem "build indexes left after the swap: $leftovers"
  fi
  for suffix in pages sections meta misses; do
    if [[ $(meili_http_status "/indexes/${PREFIX}_$suffix") != 200 ]]; then
      problem "index ${PREFIX}_$suffix is missing"
    fi
  done
  finish "indexes: ${PREFIX}_{pages,sections,meta,misses} exist and $PAGES_INDEX holds one document per page ($wiki_pages)"

  local locale
  locale=$(jq -r .locale "$CASES")
  meili GET "/indexes/$PAGES_INDEX/settings" >"$BODY"
  if ! jq -e --arg locale "$locale" '[.localizedAttributes[]?.locales[]] | index($locale) != null' "$BODY" >/dev/null; then
    problem "localizedAttributes $(jq -c .localizedAttributes "$BODY") lack locale $locale"
  fi
  if ! json '.rankingRules | index("rank:desc") != null'; then
    problem "rankingRules $(jq -c .rankingRules "$BODY") lack rank:desc"
  fi
  if ! json '.synonyms.athenaeum == ["library"]'; then
    problem "synonyms $(jq -c .synonyms "$BODY") lack the MeiliSearchSettings value"
  fi
  finish "indexes: $PAGES_INDEX settings use locale $locale, rank:desc and \$wgMeiliSearchSettings"
}

# REST search/title names the page a redirect leads to, so a case whose first suggestion is a
# redirect gives that page as rest_first.
check_completion() {
  local item=$1 id about query first rest_first absent
  id=$(field "$item" id)
  about=$(field "$item" about)
  query=$(field "$item" query)
  first=$(canonical "$(field "$item" first)")
  rest_first=$(field "$item" rest_first)
  rest_first=$(canonical "${rest_first:-$(field "$item" first)}")

  api action=opensearch "search=$query" limit=10
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$first" '.[1][0] == $title' "$BODY" >/dev/null; then
    problem "suggestions $(jq -c '.[1]' "$BODY")"
  fi
  while IFS= read -r absent; do
    absent=$(canonical "$absent")
    if ! jq -e --arg title "$absent" '.[1] | index($title) == null' "$BODY" >/dev/null; then
      problem "'$absent' is suggested as well"
    fi
  done < <(jq -r '.absent[]?' <<<"$item")
  finish "$id opensearch '$query' ($about): first suggestion is '$first'"

  get /rest.php/v1/search/title "q=$query" limit=10
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$rest_first" '.pages[0].title == $title' "$BODY" >/dev/null; then
    problem "pages $(jq -c '[.pages[]?.title]' "$BODY")"
  fi
  finish "$id REST search/title '$query' ($about): first page is '$rest_first'"
}

check_completion_redirect() {
  local item id about query title matched
  item=$(jq -c .completion_redirect "$CASES")
  id=$(field "$item" id)
  about=$(field "$item" about)
  query=$(field "$item" query)
  title=$(canonical "$(field "$item" title)")
  matched=$(canonical "$(field "$item" matched_title)")

  get /rest.php/v1/search/title "q=$query" limit=10
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$title" --arg matched "$matched" \
    '.pages[0].title == $title and .pages[0].matched_title == $matched' "$BODY" >/dev/null; then
    problem "first page $(jq -c '.pages[0] | {title, matched_title}' "$BODY")"
  fi
  finish "$id REST search/title '$query' ($about): '$title' with matched_title '$matched'"

  api action=opensearch "search=$query" limit=10 redirects=resolve
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$title" '.[1][0] == $title' "$BODY" >/dev/null; then
    problem "suggestions $(jq -c '.[1]' "$BODY")"
  fi
  finish "$id opensearch '$query' redirects=resolve ($about): first suggestion is '$title'"
}

check_fulltext() {
  local item=$1 srwhat=$2 id about query first section highlight redirect suggestion title label
  id=$(field "$item" id)
  about=$(field "$item" about)
  query=$(field "$item" query)
  section=$(field "$item" section)
  highlight=$(field "$item" highlight)
  redirect=$(field "$item" redirect)
  suggestion=$(field "$item" suggestion)
  local params=(action=query list=search "srsearch=$query" srlimit=20 "srprop=$SRPROP")
  label="$id list=search"
  if [[ -n $srwhat ]]; then
    params+=("srwhat=$srwhat")
    label+=" srwhat=$srwhat"
  fi

  api "${params[@]}"
  expect_http 200
  expect_backend meilisearch
  if ! json '.error == null'; then
    problem "API error $(jq -c .error "$BODY")"
  fi
  if ! json '[.query.search[].title] | length == (unique | length)'; then
    problem "duplicate titles: $(search_titles)"
  fi
  if [[ -n $(field "$item" first) ]]; then
    first=$(canonical "$(field "$item" first)")
    if ! jq -e --arg title "$first" '.query.search[0].title == $title' "$BODY" >/dev/null; then
      problem "first result is not '$first': $(search_titles)"
    elif ! json '.query.search[0] | .size > 0 and .wordcount > 0 and .timestamp != null'; then
      problem "first result lacks size, word count or timestamp: $(jq -c '.query.search[0]' "$BODY")"
    fi
  fi
  if [[ -n $section ]] && ! jq -e --arg section "$section" \
    '(.query.search[0].sectiontitle // "" | gsub("_"; " ")) == ($section | gsub("_"; " "))' "$BODY" >/dev/null; then
    problem "section '$(jq -r '.query.search[0].sectiontitle // "none"' "$BODY")', expected '$section'"
  fi
  if [[ -n $highlight ]] && ! jq -e --arg term "$highlight" '.query.search[0].snippet // "" |
    contains("class=\"searchmatch\"") and (gsub("<[^>]*>"; "") | ascii_downcase | contains($term | ascii_downcase))' "$BODY" >/dev/null; then
    problem "snippet does not highlight '$highlight': $(jq -r '.query.search[0].snippet // "none"' "$BODY")"
  fi
  if [[ -n $redirect ]] && ! jq -e --arg redirect "$(canonical "$redirect")" \
    '.query.search[0].redirecttitle == $redirect' "$BODY" >/dev/null; then
    problem "redirecttitle '$(jq -r '.query.search[0].redirecttitle // "none"' "$BODY")', expected '$redirect'"
  fi
  if [[ -n $suggestion ]] && ! jq -e --arg suggestion "$suggestion" \
    '.query.searchinfo.suggestion == $suggestion' "$BODY" >/dev/null; then
    problem "suggestion '$(jq -r '.query.searchinfo.suggestion // "none"' "$BODY")', expected '$suggestion'"
  fi
  while IFS= read -r title; do
    if ! jq -e --arg title "$(canonical "$title")" '[.query.search[].title] | index($title) != null' "$BODY" >/dev/null; then
      problem "'$title' missing: $(search_titles)"
    fi
  done < <(jq -r '.contains[]?' <<<"$item")
  while IFS= read -r title; do
    if ! jq -e --arg title "$(canonical "$title")" '[.query.search[].title] | index($title) == null' "$BODY" >/dev/null; then
      problem "'$title' found: $(search_titles)"
    fi
  done < <(jq -r '.absent[]?' <<<"$item")
  finish "$label '$query' ($about)"
}

check_prefix() {
  local item id query plain prefix
  item=$(jq -c .prefix "$CASES")
  id=$(field "$item" id)
  query=$(field "$item" query)
  plain=$(field "$item" plain_query)
  prefix=$(field "$item" prefix)

  api action=query list=search "srsearch=$plain" srlimit=50 srprop=
  if ! jq -e --arg prefix "$prefix" 'any(.query.search[]; .title | startswith($prefix) | not)' "$BODY" >/dev/null; then
    problem "'$plain' alone should also find pages outside '$prefix': $(search_titles)"
  fi
  api action=query list=search "srsearch=$query" srlimit=50 srprop=
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg prefix "$prefix" \
    '(.query.search | length) > 0 and all(.query.search[]; .title | startswith($prefix))' "$BODY" >/dev/null; then
    problem "results $(search_titles)"
  fi
  finish "$id list=search '$query': only titles starting with '$prefix'"
}

check_sorts() {
  local query sort order
  query=$(jq -r .sort_query "$CASES")
  for sort in last_edit_desc last_edit_asc; do
    order='sort'
    if [[ $sort == *_desc ]]; then
      order='sort | reverse'
    fi
    api action=query list=search "srsearch=$query" srlimit=50 srprop=timestamp "srsort=$sort"
    expect_http 200
    expect_backend meilisearch
    if ! json "[.query.search[].timestamp] as \$t | (\$t | length) >= 3 and \$t == (\$t | $order)"; then
      problem "timestamps $(jq -c '[.query.search[]? | [.title, .timestamp]]' "$BODY" | head -c 600) $(jq -c .error "$BODY")"
    fi
    finish "list=search '$query' srsort=$sort: at least 3 results, strictly in edit time order"
  done
}

check_rest_page() {
  local item id query first
  item=$(jq -c .rest_page "$CASES")
  id=$(field "$item" id)
  query=$(field "$item" query)
  first=$(canonical "$(field "$item" first)")
  get /rest.php/v1/search/page "q=$query" limit=10
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$first" '.pages[0].title == $title and (.pages[0].excerpt // "" | contains("searchmatch"))' "$BODY" >/dev/null; then
    problem "first page $(jq -c '.pages[0]' "$BODY" | head -c 400)"
  fi
  finish "$id REST search/page '$query': first page is '$first' with a highlighted excerpt"
}

check_special_search() {
  local item id query page anchor redirect links
  item=$(jq -c .special_search.section "$CASES")
  id=$(field "$item" id)
  query=$(field "$item" query)
  page=$(canonical "$(field "$item" page)")
  anchor=$(field "$item" anchor)
  get /index.php "title=$SPECIAL_SEARCH" "search=$query" fulltext=1 uselang=qqx
  expect_http 200
  expect_backend meilisearch
  links=$(grep -oE "<span class='searchalttitle'>\(search-section: <a [^>]*>" "$BODY" || true)
  if ! grep -F "#$anchor\"" <<<"$links" | grep -F "title=\"$page\"" >/dev/null; then
    problem "no section link to '$page#$anchor', section links: ${links:-none}"
  fi
  finish "$id Special:Search '$query': links the section '$page#$anchor'"

  item=$(jq -c .special_search.redirect "$CASES")
  id=$(field "$item" id)
  query=$(field "$item" query)
  redirect=$(canonical "$(field "$item" redirect)")
  get /index.php "title=$SPECIAL_SEARCH" "search=$query" fulltext=1 uselang=qqx
  expect_http 200
  expect_backend meilisearch
  links=$(grep -oE "<span class='searchalttitle'>\(search-redirect: <a [^>]*>" "$BODY" || true)
  if ! grep -F "title=\"$redirect\"" <<<"$links" >/dev/null; then
    problem "no 'redirect from' label for '$redirect', labels: ${links:-none}"
  fi
  finish "$id Special:Search '$query': shows 'redirect from $redirect'"
}

check_go() {
  local item=$1 id about query target result code location expected
  id=$(field "$item" id)
  about=$(field "$item" about)
  query=$(field "$item" query)
  target=$(field "$item" target)
  result=$(curl -sS --noproxy 127.0.0.1 --max-time 60 -G -o /dev/null -w '%{http_code} %{redirect_url}' \
    --data-urlencode "title=$SPECIAL_SEARCH" --data-urlencode "search=$query" --data-urlencode go=Go \
    "$BASE/index.php") || result=000
  code=${result%% *}
  location=${result#"$code"}
  location=${location# }
  if [[ -z $target ]]; then
    if [[ $code != 200 ]]; then
      problem "HTTP $code to '$location', expected the results page"
    fi
    finish "$id Enter '$query' ($about): shows results instead of jumping"
    return
  fi
  # A target with a #section goes to that section: the page URL plus the heading's anchor.
  local page=${target%%#*} anchor='' fragment=''
  if [[ $target == *'#'* ]]; then
    anchor=${target#*#}
    anchor=${anchor// /_}
  fi
  if [[ $location == *'#'* ]]; then
    fragment=${location#*#}
    fragment=$(printf '%b' "${fragment//%/\\x}")
    location=${location%%#*}
  fi
  expected=$(page_info "$page" | jq -r .fullurl)
  if [[ $code != 302 || $location != "$expected" || $fragment != "$anchor" ]]; then
    problem "HTTP $code to '$location#$fragment', expected 302 to '$expected#$anchor'"
  fi
  finish "$id Enter '$query' ($about): 302 to '$target'"
}

check_evaluate() {
  local thresholds=() threshold
  while IFS= read -r threshold; do
    thresholds+=("--min-top1=$threshold")
  done < <(jq -r '.evaluate[]' "$CASES")
  if maintenance MeiliSearch:EvaluateSearch "--file=$MW_FIXTURES/golden.tsv" "${thresholds[@]}"; then
    pass "EvaluateSearch golden.tsv meets ${thresholds[*]}"
  else
    fail "EvaluateSearch" "golden.tsv is below ${thresholds[*]} or the script failed, see its output above"
  fi
}

# search_has <query> <title>: true when Meilisearch answers and the title is in the results.
search_has() {
  api action=query list=search "srsearch=$1" srlimit=20 "srprop=$SRPROP"
  [[ $(backend) == meilisearch ]] && jq -e --arg title "$2" '[.query.search[].title] | index($title) != null' "$BODY" >/dev/null
}

search_lacks() {
  api action=query list=search "srsearch=$1" srlimit=20 "srprop=$SRPROP"
  [[ $(backend) == meilisearch ]] && jq -e --arg title "$2" '[.query.search[].title] | index($title) == null' "$BODY" >/dev/null
}

check_live_edit() {
  local item title new_word old_word section started
  item=$(jq -c .edit "$CASES")
  title=$(canonical "$(field "$item" title)")
  new_word=$(field "$item" new_word)
  old_word=$(field "$item" old_word)
  section=$(field "$item" section)
  started=$SECONDS
  if ! mw_stdin php maintenance/run.php edit --user="$ADMIN_USER" --summary=e2e "$title" \
    <"$E2E_DIR/fixtures/$FIXTURE_LANG/$(field "$item" file)"; then
    fail "edit" "maintenance/edit.php failed for '$title'"
    return
  fi
  if poll 20 search_has "$new_word" "$title"; then
    if ! jq -e --arg title "$title" --arg section "$section" \
      '.query.search[] | select(.title == $title) | (.sectiontitle // "" | gsub("_"; " ")) == $section' "$BODY" >/dev/null; then
      problem "the hit has section '$(jq -r --arg title "$title" '.query.search[] | select(.title == $title) | .sectiontitle // "none"' "$BODY")', expected '$section'"
    fi
  else
    problem "'$new_word' did not find '$title' within 20 s: $(search_titles)"
  fi
  finish "edit: '$new_word' finds '$title' in section '$section' $((SECONDS - started)) s after edit.php, without Sync"

  if ! poll 20 search_lacks "$old_word" "$title"; then
    problem "'$old_word' still finds '$title' 20 s after the edit"
  fi
  finish "edit: the removed word '$old_word' no longer finds '$title'"
}

page_gone() {
  local page_id=$1 word=$2 title=$3
  [[ $(meili_http_status "/indexes/$PAGES_INDEX/documents/$page_id") == 404 ]] &&
    [[ $(meili POST "/indexes/$SECTIONS_INDEX/documents/fetch" \
      --data "{\"filter\": \"page_id = $page_id\", \"limit\": 1}" | jq '.results | length') == 0 ]] &&
    search_lacks "$word" "$title"
}

check_delete() {
  local item title word page_id started
  item=$(jq -c .delete "$CASES")
  title=$(canonical "$(field "$item" title)")
  word=$(field "$item" word)
  page_id=$(page_info "$title" | jq -r .pageid)
  if ! poll 5 search_has "$word" "$title"; then
    fail "delete" "'$word' does not find '$title' before the deletion: $(search_titles)"
    return
  fi
  started=$SECONDS
  if ! printf '%s\n' "$title" | mw_stdin php maintenance/run.php deleteBatch --u="$ADMIN_USER" --r=e2e; then
    fail "delete" "maintenance/deleteBatch.php failed for '$title'"
    return
  fi
  if ! poll 20 page_gone "$page_id" "$word" "$title"; then
    problem "page $page_id still has documents or search results 20 s after the deletion"
  fi
  finish "delete: '$title' (page $page_id) left both indexes and the results $((SECONDS - started)) s after deleteBatch.php"
}

misses_recorded() {
  mw php maintenance/run.php "$MW_EXT/tests/e2e/TopMisses.php" >"$WORK/misses.out" 2>&1 &&
    grep -E '^[[{]' "$WORK/misses.out" | tail -n 1 |
    jq -e --arg query "$1" 'any(.[]; .query == $query and .go >= 1 and .zero >= 3)' >/dev/null
}

login_as_admin() {
  local token
  : >"$COOKIES"
  COOKIE_ARGS=(-b "$COOKIES" -c "$COOKIES")
  api action=query meta=tokens type=login
  token=$(jq -r '.query.tokens.logintoken // empty' "$BODY")
  api_post action=clientlogin "username=$ADMIN_USER" "password=$ADMIN_PASSWORD" \
    "logintoken=$token" "loginreturnurl=$BASE/"
  json '.clientlogin.status == "PASS"'
}

check_misses() {
  local miss
  miss=$(jq -r .miss "$CASES")
  for _ in 1 2 3; do
    get /index.php "title=$SPECIAL_SEARCH" "search=$miss" fulltext=1
  done
  expect_http 200
  expect_backend meilisearch
  get /index.php "title=$SPECIAL_SEARCH" "search=$miss" go=Go
  expect_http 200
  if ! poll 20 misses_recorded "$miss"; then
    problem "MissRecorder::top() does not list '$miss': $(tail -n 5 "$WORK/misses.out")"
  fi
  finish "misses: three zero-result searches and a failed Enter for '$miss' are recorded"

  if login_as_admin; then
    get /index.php "title=$SPECIAL_SEARCH_MISSES"
    expect_http 200
    if ! grep -F "$miss" "$BODY" >/dev/null; then
      problem "'$miss' is not listed"
    fi
  else
    problem "could not log in as $ADMIN_USER: $(head -c 300 "$BODY")"
  fi
  COOKIE_ARGS=()
  finish "misses: Special:SearchMisses lists '$miss' for a sysop"
}

# top_misses: the queries MissRecorder::top() lists, one per line in lower case, because a
# failed Enter records the title form of the query.
top_misses() {
  mw php maintenance/run.php "$MW_EXT/tests/e2e/TopMisses.php" >"$WORK/misses.out" 2>&1 &&
    grep -E '^[[{]' "$WORK/misses.out" | tail -n 1 | jq -r '.[].query | ascii_downcase'
}

miss_listed() {
  top_misses | grep -Fx -- "$1" >/dev/null
}

miss_unlisted() {
  local queries
  queries=$(top_misses) && ! grep -Fx -- "$1" >/dev/null <<<"$queries"
}

# A miss leaves the list once Enter finds a page for it, also by the loose key.
check_miss_resolved() {
  local item query title
  item=$(jq -c '.miss_resolved // empty' "$CASES")
  if [[ -z $item ]]; then
    return
  fi
  query=$(field "$item" query)
  title=$(field "$item" title)
  get /index.php "title=$SPECIAL_SEARCH" "search=$query" go=Go
  expect_http 200
  if ! poll 20 miss_listed "$query"; then
    problem "MissRecorder::top() does not list '$query': $(tail -n 5 "$WORK/misses.out")"
  elif ! mw_stdin php maintenance/run.php edit --user="$ADMIN_USER" --summary=e2e "$title" \
    <<<"'''$title''' is a page created after readers searched for it."; then
    problem "maintenance/edit.php failed for '$title'"
  elif ! poll 30 miss_unlisted "$query"; then
    problem "MissRecorder::top() still lists '$query' 30 s after '$title' was created"
  fi
  finish "misses: '$query' leaves the list once '$title' exists"
}

backend_is() {
  api action=query list=search "srsearch=$2" srlimit=1 srprop=
  [[ $(backend) == "$1" ]]
}

# A busy server answers a request late now and then. That request falls back alone: only repeated
# timeouts open the breaker, while a server that cannot be reached opens it at once (check_fallback).
check_slow_server() {
  local completion
  completion=$(jq -r '.completion[0].query' "$CASES")
  docker pause "$MEILI" >/dev/null
  api action=opensearch "search=$completion" limit=10
  docker unpause "$MEILI" >/dev/null
  expect_http 200
  expect_backend database
  api action=opensearch "search=$completion" limit=10
  expect_http 200
  expect_backend meilisearch
  finish "breaker: one suggestion request that times out falls back alone, the next answers from Meilisearch"
}

# A server that cannot be reached opens the breaker at once. An address on the Docker network
# that no container holds makes the connection itself time out, unlike check_slow_server.
check_unreachable_server() {
  local completion unused started
  completion=$(jq -r '.completion[0].query' "$CASES")
  unused=$(docker network inspect -f '{{range .IPAM.Config}}{{.Gateway}}{{end}}' "$NETWORK" |
    awk -F. '{ print $1 "." $2 "." $3 ".250" }')
  docker exec "$MW" sh -c "cp /etc/hosts /tmp/hosts.e2e && echo '$unused $MEILI' >>/etc/hosts"
  api action=opensearch "search=$completion" limit=10
  docker exec "$MW" sh -c 'cat /tmp/hosts.e2e >/etc/hosts'
  expect_http 200
  expect_backend database
  api action=opensearch "search=$completion" limit=10
  expect_http 200
  expect_backend database
  finish "breaker: one suggestion request that cannot connect opens the breaker, the next answers from the database"

  started=$SECONDS
  if poll 45 backend_is meilisearch "$completion"; then
    pass "breaker: search is back on Meilisearch $((SECONDS - started)) s after the server could be reached"
  else
    fail "breaker" "search still answers from '$(backend)' 45 s after the server could be reached"
  fi
}

meili_task_succeeded() {
  [[ $(meili GET "/tasks/$1" | jq -r .status) == succeeded ]]
}

# meili_settled <task JSON>: waits up to 30 s until Meilisearch has processed the task.
meili_settled() {
  local uid
  uid=$(jq -r '.taskUid // empty' <<<"$1")
  [[ -n $uid ]] && poll 30 meili_task_succeeded "$uid"
}

# Right after an upgrade or a change of settings, until Sync has rebuilt the index, the code searches
# an index built for other settings. An index without the name_loose_keys filter, the name_stems
# attribute, or another attribute the settings make searchable (file_text here) must still answer
# from Meilisearch.
check_index_from_before() {
  local item query first stems_query filterable searchable queries
  item=$(jq -c '.index_from_before // empty' "$CASES")
  if [[ -z $item ]]; then
    return
  fi
  query=$(field "$item" query)
  first=$(canonical "$(field "$item" first)")
  stems_query=$(field "$item" stems_query)
  queries="'$query'"
  if [[ -n $stems_query ]]; then
    queries+=" and '$stems_query'"
  fi
  filterable=$(meili GET "/indexes/$PAGES_INDEX/settings/filterable-attributes")
  searchable=$(meili GET "/indexes/$PAGES_INDEX/settings/searchable-attributes")
  meili_settled "$(meili PUT "/indexes/$PAGES_INDEX/settings/filterable-attributes" --data \
    "$(jq -c '[.[] | .attributePatterns -= ["name_loose_keys"]]' <<<"$filterable")")" ||
    problem "could not remove name_loose_keys from the filterable attributes"
  meili_settled "$(meili PUT "/indexes/$PAGES_INDEX/settings/searchable-attributes" --data \
    "$(jq -c '. - ["name_stems", "file_text"]' <<<"$searchable")")" ||
    problem "could not remove name_stems and file_text from the searchable attributes"
  api action=query list=search "srsearch=$query" srlimit=10 srprop=
  expect_http 200
  expect_backend meilisearch
  if ! jq -e --arg title "$first" '.query.search[0].title == $title' "$BODY" >/dev/null; then
    problem "first result is not '$first': $(search_titles)"
  fi
  if [[ -n $stems_query ]]; then
    api action=query list=search "srsearch=$stems_query" srlimit=10 srprop=
    expect_http 200
    expect_backend meilisearch
  fi
  meili_settled "$(meili PUT "/indexes/$PAGES_INDEX/settings/filterable-attributes" --data "$filterable")" ||
    problem "could not restore the filterable attributes"
  meili_settled "$(meili PUT "/indexes/$PAGES_INDEX/settings/searchable-attributes" --data "$searchable")" ||
    problem "could not restore the searchable attributes"
  finish "upgrade: an index without name_loose_keys, name_stems and file_text still answers $queries from Meilisearch, '$first' first"
}

check_fallback() {
  local query title live_word live_title completion started
  query=$(jq -r .fallback.query "$CASES")
  title=$(canonical "$(jq -r .fallback.title "$CASES")")
  live_word=$(jq -r .edit.fallback_word "$CASES")
  live_title=$(canonical "$(jq -r .edit.title "$CASES")")
  completion=$(jq -r '.completion[0].query' "$CASES")

  docker stop -t 5 "$MEILI" >/dev/null
  api action=query list=search "srsearch=$query" srlimit=20 srprop=
  expect_http 200
  expect_backend database
  if ! jq -e --arg title "$title" '[.query.search[]?.title] | index($title) != null' "$BODY" >/dev/null; then
    problem "'$title' missing from the database results: $(search_titles) $(jq -c .error "$BODY")"
  fi
  finish "fallback: with Meilisearch stopped, list=search '$query' answers from the database"

  api action=query list=search "srsearch=$live_word" srlimit=20 srprop=
  expect_http 200
  expect_backend database
  if ! jq -e --arg title "$live_title" '[.query.search[]?.title] | index($title) != null' "$BODY" >/dev/null; then
    problem "'$live_title' missing: $(search_titles)"
  fi
  finish "fallback: the database index has the live edit ('$live_word' finds '$live_title')"

  api action=opensearch "search=$completion" limit=10
  expect_http 200
  expect_backend database
  finish "fallback: opensearch '$completion' answers from the database"

  docker start "$MEILI" >/dev/null
  wait_for 60 "Meilisearch after the restart" curl -sf --noproxy 127.0.0.1 "$MEILI_URL/health"
  started=$SECONDS
  if poll 75 backend_is meilisearch "$query"; then
    pass "breaker: search is back on Meilisearch $((SECONDS - started)) s after it restarted"
  else
    fail "breaker" "search still answers from '$(backend)' 75 s after Meilisearch restarted"
  fi
}

suggests_first() {
  api action=opensearch "search=$1" limit=10
  jq -e --arg title "$2" '.[1][0] == $title' "$BODY" >/dev/null
}

suggests_other_first() {
  ! suggests_first "$@"
}

# New pages link to a page whose own revision does not change. Their edits update its link
# count within seconds. When Meilisearch lost such an update, Sync's reconcile repairs it: the
# first Sync run after the build reconciles.
check_link_counts() {
  local item id query target page page_id started
  item=$(jq -c '.link_counts // empty' "$CASES")
  if [[ -z $item ]]; then
    return
  fi
  id=$(field "$item" id)
  query=$(field "$item" query)
  target=$(canonical "$(field "$item" target)")
  started=$SECONDS
  while IFS= read -r page; do
    if ! printf '[[%s]]\n' "$target" |
      mw_stdin php maintenance/run.php edit --user="$ADMIN_USER" --summary=e2e "$page" >/dev/null; then
      problem "maintenance/edit.php failed for '$page'"
    fi
  done < <(jq -r '.linking_pages[]' <<<"$item")
  if ! poll 20 suggests_first "$query" "$target"; then
    problem "suggestions $(jq -c '.[1]' "$BODY") 20 s after the edits"
  fi
  finish "$id links: new links to '$target' make '$query' suggest it first $((SECONDS - started)) s after the edits"

  page_id=$(page_info "$target" | jq -r .pageid)
  meili PUT "/indexes/$PAGES_INDEX/documents" --data "[{\"id\": $page_id, \"links\": 0, \"popularity\": 0}]" >/dev/null
  if ! poll 10 suggests_other_first "$query" "$target"; then
    problem "setting the stored link count to 0 did not change the suggestions"
  fi
  if ! maintenance MeiliSearch:Sync >"$WORK/sync.out" 2>&1; then
    problem "Sync failed: $(tail -n 3 "$WORK/sync.out")"
  elif ! grep -E 'Reconciled .*, [1-9][0-9]* new link counts' "$WORK/sync.out" >/dev/null; then
    problem "Sync updated no link counts: $(tail -n 3 "$WORK/sync.out")"
  fi
  if ! poll 10 suggests_first "$query" "$target"; then
    problem "suggestions $(jq -c '.[1]' "$BODY") after Sync"
  fi
  finish "$id links: Sync's reconcile repairs a link count Meilisearch lost"
}

# schema_line: "<active schema>, expected <schema of the current configuration>" from Sync --status.
schema_line() {
  maintenance MeiliSearch:Sync --status | sed -n 's/^Active schema: //p'
}

check_schema_inputs() {
  local before edited restored
  before=$(schema_line)
  if ! printf 'Example heading\n' |
    mw_stdin php maintenance/run.php edit --user="$ADMIN_USER" --summary=e2e MediaWiki:Search-ignored-headings; then
    fail "schema" "maintenance/edit.php failed for MediaWiki:Search-ignored-headings"
    return
  fi
  edited=$(schema_line)
  printf 'MediaWiki:Search-ignored-headings\n' |
    mw_stdin php maintenance/run.php deleteBatch --u="$ADMIN_USER" --r=e2e >/dev/null
  restored=$(schema_line)
  if [[ -z $before || ${edited##* } == "${before##* }" ]]; then
    problem "editing MediaWiki:Search-ignored-headings left the expected schema at '${before##* }'"
  fi
  if [[ $restored != "$before" ]]; then
    problem "after the message was deleted the schema line is '$restored', before it was '$before'"
  fi
  finish "schema: editing MediaWiki:Search-ignored-headings changes the expected schema, so Sync rebuilds"
}

check_bad_selector() {
  local selector='div > p'
  docker exec -i "$MW" sh -c 'cat >> /var/www/html/LocalSettings.php' \
    <<<"\$wgMeiliSearchExcludeSelectors[] = '$selector';"
  if maintenance MeiliSearch:Sync >"$WORK/sync.out" 2>&1; then
    problem "Sync exited 0 with the selector '$selector': $(tail -n 3 "$WORK/sync.out")"
  elif ! grep -F "$selector" "$WORK/sync.out" >/dev/null; then
    problem "Sync failed without naming the selector: $(tail -n 3 "$WORK/sync.out")"
  fi
  docker exec "$MW" sed -i '$d' /var/www/html/LocalSettings.php
  if ! maintenance MeiliSearch:Sync >"$WORK/sync.out" 2>&1; then
    problem "Sync still fails after the selector was removed: $(tail -n 3 "$WORK/sync.out")"
  fi
  finish "settings: Sync refuses an unsupported \$wgMeiliSearchExcludeSelectors entry and names it"
}

# state_is <schema>: true when the meta index says the indexes are complete with that schema and
# no build runs.
state_is() {
  meili GET "/indexes/$META_INDEX/documents/state" |
    jq -e --arg schema "$1" '.ready == true and .building == null and .schema == $schema' >/dev/null 2>&1
}

wiki_indexes_gone() {
  local suffix
  for suffix in pages sections meta misses; do
    [[ $(meili_http_status "/indexes/${PREFIX}_$suffix") == 404 ]] || return 1
  done
}

no_build_indexes() {
  [[ -z $(meili GET '/indexes?limit=1000' | jq -r --arg prefix "${PREFIX}_" \
    '[.results[].uid | select(startswith($prefix) and endswith("_next"))] | join(" ")') ]]
}

run_jobs() {
  maintenance runJobs >"$WORK/runjobs.out" 2>&1 || problem "runJobs failed: $(tail -n 3 "$WORK/runjobs.out")"
}

# A wiki without a cron entry for Sync: Meilisearch has none of its indexes and its web servers
# have no cached state, as after a new install. Searches queue Sync jobs, and the job queue alone
# builds the index, swaps it in and deletes the old indexes. Runs last, because it turns the jobs on.
check_sync_jobs() {
  local query expected started suffix
  query=$(jq -r .fallback.query "$CASES")
  expected=$(schema_line)
  expected=${expected##* }
  docker exec -i "$MW" sh -c 'cat >> /var/www/html/LocalSettings.php' <<<"\$wgMeiliSearchSyncJobs = true;"
  run_jobs
  for suffix in pages sections meta misses; do
    meili DELETE "/indexes/${PREFIX}_$suffix" >/dev/null
  done
  if ! poll 30 wiki_indexes_gone; then
    die "sync jobs" "Meilisearch did not delete the indexes of $PREFIX within 30 s"
  fi
  # Web servers cache the state in APCu for 30 s. A restart empties it, as on a new wiki.
  docker restart -t 2 "$MW" >/dev/null
  wait_for 60 "Apache after the restart" curl -s --noproxy 127.0.0.1 -o /dev/null "$BASE/"

  started=$SECONDS
  api action=query list=search "srsearch=$query" srlimit=1 srprop=
  expect_backend database
  until state_is "$expected"; do
    if ((SECONDS - started > 150)); then
      problem "no complete index with schema $expected 150 s after the first search, state: $(meili GET "/indexes/$META_INDEX/documents/state" | head -c 300)"
      break
    fi
    run_jobs
    sleep 1
    api action=query list=search "srsearch=$query" srlimit=1 srprop=
  done
  finish "sync jobs: with no indexes and no Sync script, searches and runJobs build the index with schema $expected in $((SECONDS - started)) s"

  started=$SECONDS
  until backend_is meilisearch "$query" && no_build_indexes; do
    if ((SECONDS - started > 90)); then
      problem "90 s after the swap, search answers from '$(backend)' and these build indexes are left: $(meili GET '/indexes?limit=1000' | jq -r '[.results[].uid | select(endswith("_next"))] | join(" ")')"
      break
    fi
    run_jobs
    sleep 1
  done
  finish "sync jobs: search answers from Meilisearch and the jobs deleted the old indexes $((SECONDS - started)) s after the swap"
}

# --- Browsers --------------------------------------------------------------------------------

# webdriver <method> <path> [JSON body]: calls the WebDriver server in the browser container and
# prints the value of its answer. The server listens only inside the container.
webdriver() {
  local method=$1 path=$2 body=${3:-}
  local args=(-sS --max-time 90 -X "$method" -H 'Content-Type: application/json')
  if [[ -n $body ]]; then
    args+=(--data-binary @-)
  fi
  docker exec -i "$BROWSER" curl "${args[@]}" "http://127.0.0.1:4444$path" <<<"$body" | jq -c '.value'
}

# session <method> <path> [JSON body]: the same, for a path of the open session.
session() {
  webdriver "$1" "/session/$SESSION$2" "${3:-}"
}

# script <function body> [argument...]: runs the code in the page with string arguments and
# prints what it returns as JSON.
script() {
  local body=$1
  shift
  session POST /execute/sync "$(jq -nc --arg body "$body" '{script: $body, args: $ARGS.positional}' --args "$@")"
}

# element <CSS selector>: the WebDriver ID of the first element the selector matches.
element() {
  session POST /element "$(jq -nc --arg selector "$1" '{using: "css selector", value: $selector}')" |
    jq -r 'to_entries[0].value'
}

browser_ready() {
  [[ $(webdriver GET /status | jq -r '.ready') == true ]]
}

# The browser shares the network of the wiki's container, so the wiki must answer there on the
# port of its $wgServer too, as it does on the host.
listen_on_server_port() {
  if [[ $MW_PORT == 80 ]]; then
    return
  fi
  docker exec "$MW" sh -c "grep -qx 'Listen $MW_PORT' /etc/apache2/ports.conf || {
    echo 'Listen $MW_PORT' >>/etc/apache2/ports.conf
    sed -i 's/<VirtualHost \*:80>/<VirtualHost *:80 *:$MW_PORT>/' /etc/apache2/sites-enabled/000-default.conf
    apache2ctl -k graceful 2>/dev/null
  }"
  wait_for 30 "Apache on port $MW_PORT" docker exec "$MW" curl -sf -o /dev/null "$BASE/"
}

# start_browser <image>: starts the browser, opens a session and sets BROWSER_NAME to the name
# and version of the browser.
start_browser() {
  local name capabilities
  docker run -d --name "$BROWSER" --network "container:$MW" --shm-size 2g "$1" >/dev/null
  wait_for 180 "$1" browser_ready
  name=$(webdriver GET /status | jq -c '{browserName: .nodes[0].slots[0].stereotype.browserName}')
  capabilities=$(webdriver POST /session "{\"capabilities\": {\"alwaysMatch\": $name}}")
  SESSION=$(jq -r '.sessionId // empty' <<<"$capabilities")
  if [[ -z $SESSION ]]; then
    die "$1" "no WebDriver session: $(jq -r '.message // .' <<<"$capabilities")"
  fi
  BROWSER_NAME=$(jq -r '.capabilities | "\(.browserName) \(.browserVersion)"' <<<"$capabilities")
  session POST /window/rect '{"width": 1400, "height": 1000}' >/dev/null
}

stop_browser() {
  session DELETE '' >/dev/null || true
  docker rm -f "$BROWSER" >/dev/null 2>&1 || true
}

# open_page <URL>: loads the page and waits until the modules it asks for are ready. A problem
# when the page runs without JavaScript, as in a browser MediaWiki does not support, or a module
# fails to load.
open_page() {
  local result
  session POST /url "$(jq -nc --arg url "$1" '{url: $url}')" >/dev/null
  result=$(session POST /execute/async "$(jq -nc --arg body 'const done = arguments[0];
    if (!window.mw || !window.RLPAGEMODULES) { done("the page runs without JavaScript"); return; }
    mw.loader.using(RLPAGEMODULES).then(() => done(""), () => done("modules failed: " +
      mw.loader.getModuleNames().filter((name) => mw.loader.getState(name) === "error").join(", ")));' \
    '{script: $body, args: []}')")
  if [[ $result != '""' ]]; then
    problem "$1: $result"
  fi
}

# search_url <name=value ...>: the URL of Special:Search with these parameters.
search_url() {
  jq -rn --arg base "$BASE/index.php" --arg title "$SPECIAL_SEARCH" \
    '$base + "?" + ([["title", $title]] + ($ARGS.positional | map(split("=") | [.[0], (.[1:] | join("="))]))
      | map("\(.[0])=\(.[1] | @uri)") | join("&"))' --args "$@"
}

# The skin's HTML already has the classes of the app's search box, so only the attribute that Vue
# sets on the element it mounts into tells that the app took the box's place.
search_app_ready() {
  [[ $(script 'return document.activeElement.matches("[data-v-app] .cdx-typeahead-search input[name=search]");') == true ]]
}

# type_in_search_box <text> [enter]: focuses the search box, which loads the skin's search app,
# and types the text into the app once it took the box's place, then presses Enter if asked to.
type_in_search_box() {
  session POST "/element/$(element '#searchInput')/click" '{}' >/dev/null
  if ! poll 30 search_app_ready; then
    problem "the search app did not take the search box's place"
    return 1
  fi
  session POST "/element/$(session GET /element/active | jq -r 'to_entries[0].value')/value" \
    "$(jq -nc --arg text "$1" --arg enter "${2:-}" '{text: ($text + if $enter == "" then "" else "\ue007" end)}')" >/dev/null
}

# first_suggestion: the title of the first suggestion under the search box.
first_suggestion() {
  script 'const label = document.querySelector(".cdx-typeahead-search .cdx-menu-item .cdx-menu-item__text__label");
    return label ? label.textContent.trim() : "";' | jq -r .
}

suggests_first_in_browser() {
  [[ $(first_suggestion) == "$1" ]]
}

page_name_is() {
  [[ $(script 'return document.readyState === "complete" && window.mw ? mw.config.get("wgPageName") : "";' |
    jq -r .) == "${1// /_}" ]]
}

# check_browser <image>: searches as a reader does, in the browser the image runs.
check_browser() {
  local item query first target page results
  start_browser "$1"

  open_page "$BASE/"
  finish "browser $BROWSER_NAME: the main page runs JavaScript and loads its modules"

  item=$(jq -c '.completion[0]' "$CASES")
  query=$(field "$item" query)
  first=$(field "$item" rest_first)
  first=$(canonical "${first:-$(field "$item" first)}")
  if type_in_search_box "$query" && ! poll 20 suggests_first_in_browser "$first"; then
    problem "first suggestion '$(first_suggestion)', search box $(script 'const input = document.activeElement;
      return {value: input.value, items: document.querySelectorAll(".cdx-typeahead-search .cdx-menu-item").length};')"
  fi
  finish "browser $BROWSER_NAME: typing '$query' in the search box suggests '$first' first"

  item=$(jq -c 'first(.go[] | select(.target // "" | . != "" and (contains("#") | not)))' "$CASES")
  query=$(field "$item" query)
  target=$(canonical "$(field "$item" target)")
  open_page "$BASE/"
  if type_in_search_box "$query" enter && ! poll 20 page_name_is "$target"; then
    problem "landed on $(script 'return location.href;')"
  fi
  finish "browser $BROWSER_NAME: Enter on '$query' opens '$target'"

  item=$(jq -c .special_search.section "$CASES")
  query=$(field "$item" query)
  page=$(canonical "$(field "$item" page)")
  open_page "$(search_url "search=$query" fulltext=1)"
  results=$(script 'return [...document.querySelectorAll(".mw-search-result-heading a[title]")].map((link) =>
    link.closest(".mw-search-result").querySelector(".searchmatch") ? link.title : link.title + " (no highlight)");')
  if ! jq -e --arg page "$page" 'index($page) != null' <<<"$results" >/dev/null; then
    problem "results $results"
  fi
  finish "browser $BROWSER_NAME: Special:Search for '$query' lists '$page' with highlights"

  stop_browser
}

check_browsers() {
  local image
  if [[ -z $BROWSER_IMAGES ]]; then
    return
  fi
  listen_on_server_port
  for image in $BROWSER_IMAGES; do
    check_browser "$image"
  done
}

# --- Main ------------------------------------------------------------------------------------

if ! command -v jq >/dev/null; then
  die setup "jq is not installed"
fi
echo "Fixture language $FIXTURE_LANG, MediaWiki $MEDIAWIKI_TEST_IMAGE, Meilisearch $MEILI_IMAGE"

group "Composer dependencies of the extension"
install_composer_dependencies
endgroup

group "Start Meilisearch and MediaWiki"
start_containers
wait_for 60 Meilisearch curl -sf --noproxy 127.0.0.1 "$MEILI_URL/health"
create_wiki_key
wait_for 60 Apache curl -s --noproxy 127.0.0.1 -o /dev/null "$BASE/"
endgroup

group "Install the wiki and import the fixtures"
install_wiki
import_fixtures
endgroup

group "Build the index"
build_index
endgroup
META_INDEX=$(meta_index)
PREFIX=${META_INDEX%_meta}
PAGES_INDEX=${PREFIX}_pages
SECTIONS_INDEX=${PREFIX}_sections
SPECIAL_SEARCH=$(special_title Search)
SPECIAL_SEARCH_STATUS=$(special_title SearchStatus)
SPECIAL_SEARCH_MISSES=$(special_title SearchMisses)

check_status
check_indexes

mapfile -t COMPLETION_CASES < <(jq -c '.completion[]' "$CASES")
for item in "${COMPLETION_CASES[@]}"; do
  check_completion "$item"
done
check_completion_redirect

mapfile -t FULLTEXT_CASES < <(jq -c '.fulltext[]' "$CASES")
for item in "${FULLTEXT_CASES[@]}"; do
  check_fulltext "$item" text
  check_fulltext "$item" ""
done
check_prefix
check_sorts
check_rest_page
check_special_search

mapfile -t GO_CASES < <(jq -c '.go[]' "$CASES")
for item in "${GO_CASES[@]}"; do
  check_go "$item"
done
check_browsers

group "MeiliSearch:EvaluateSearch"
check_evaluate
endgroup

check_live_edit
check_delete
check_misses
check_miss_resolved
check_link_counts
check_slow_server
check_unreachable_server
check_index_from_before
check_fallback
check_schema_inputs
check_bad_selector
check_sync_jobs

echo
echo "Summary ($FIXTURE_LANG): ${PASSED} passed, ${#FAILED[@]} failed"
for label in "${FAILED[@]}"; do
  echo "  FAIL $label"
done
if ((${#FAILED[@]} > 0)); then
  exit 1
fi
