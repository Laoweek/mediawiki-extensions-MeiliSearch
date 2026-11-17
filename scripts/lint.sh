#!/usr/bin/env bash
# The check functions run through check(), which shellcheck cannot follow.
# shellcheck disable=SC2329
# Static checks of the extension, run by .github/workflows/ci.yml and before every pull request:
# PHP syntax on the oldest supported PHP, composer.json, extension.json against MediaWiki's schema,
# MediaWiki coding style (phpcs), message documentation and the shell scripts. Needs Docker, curl
# and jq. Prints one line per check and ends with "all lint checks passed".
set -uo pipefail

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
# MediaWiki 1.43, the oldest supported release, needs PHP 8.1.
PHP_IMAGE=php:8.1-cli
COMPOSER_IMAGE=composer:2
SHELLCHECK_IMAGE=koalaman/shellcheck:stable
CODESNIFFER_VERSION=52.0.1
JSON_SCHEMA_VERSION=6.14.0
# The schema of the oldest supported release, which accepts only what that release understands.
REGISTRATION_SCHEMA=https://raw.githubusercontent.com/wikimedia/mediawiki/REL1_43/docs/extension.schema.v2.json

status=0
check() {
	local label=$1
	shift
	echo "== $label"
	if "$@"; then
		echo "-- $label: pass"
	else
		echo "-- $label: FAIL"
		status=1
	fi
}

php_syntax() {
	docker run --rm -v "$ROOT:/ext:ro" -w /ext --entrypoint sh "$PHP_IMAGE" -c \
		'find . -name "*.php" -not -path "./vendor/*" -print0 | xargs -0 -n 1 php -l > /dev/null'
}

composer_validate() {
	docker run --rm -v "$ROOT:/app:ro" -w /app "$COMPOSER_IMAGE" validate --strict --no-check-publish --no-check-lock
}

registration() {
	local schema
	schema=$(mktemp -d)
	if ! curl -fsSL --retry 3 "$REGISTRATION_SCHEMA" -o "$schema/schema.json"; then
		rm -rf "$schema"
		return 1
	fi
	docker run --rm -v "$ROOT:/ext:ro" -v "$schema:/schema:ro" -w /ext --entrypoint sh "$COMPOSER_IMAGE" -c "
		composer global require --quiet --no-interaction justinrainbow/json-schema:$JSON_SCHEMA_VERSION &&
		cd \$(composer global config home --quiet) &&
		php vendor/justinrainbow/json-schema/bin/validate-json /ext/extension.json /schema/schema.json"
	local status=$?
	rm -rf "$schema"
	return "$status"
}

# The coding standard is installed outside the extension, so composer.json stays free of
# development packages that would be merged into a wiki's own dependencies.
codesniffer() {
	docker run --rm -v "$ROOT:/ext:ro" -w /ext --entrypoint sh "$COMPOSER_IMAGE" -c "
		composer global config --no-interaction allow-plugins.dealerdirect/phpcodesniffer-composer-installer true &&
		composer global require --quiet --no-interaction mediawiki/mediawiki-codesniffer:$CODESNIFFER_VERSION &&
		\$(composer global config bin-dir --absolute --quiet)/phpcs -p -s"
}

# Every message has documentation for translators and no translation has a key English lacks.
messages() {
	local dir ok=0
	for dir in "$ROOT"/i18n/*/; do
		local en=$dir/en.json
		if ! jq -e -n --slurpfile en "$en" --slurpfile qqq "$dir/qqq.json" \
			'($en[0] | keys - ["@metadata"]) == ($qqq[0] | keys - ["@metadata"])' > /dev/null; then
			echo "${dir#"$ROOT"/}: en.json and qqq.json have different keys"
			ok=1
		fi
		local translation
		for translation in "$dir"*.json; do
			if ! jq -e -n --slurpfile en "$en" --slurpfile other "$translation" \
				'($other[0] | keys) - ($en[0] | keys) == []' > /dev/null; then
				echo "${translation#"$ROOT"/}: keys that en.json does not have"
				ok=1
			fi
		done
	done
	return "$ok"
}

shell_scripts() {
	docker run --rm -v "$ROOT:/mnt:ro" -w /mnt "$SHELLCHECK_IMAGE" scripts/lint.sh tests/e2e/run.sh
}

check "php -l (PHP 8.1)" php_syntax
check "composer validate" composer_validate
check "extension.json (MediaWiki 1.43 schema)" registration
check "phpcs (MediaWiki standard)" codesniffer
check "message documentation" messages
check "shellcheck" shell_scripts

if [ "$status" = 0 ]; then echo "all lint checks passed"; else echo "some lint checks failed"; fi
exit "$status"
