# The image of the dev wikis, dev/mediawiki/Dockerfile, plus CirrusSearch and Elastica.

# CirrusSearch and Elastica with their dependencies, resolved for the PHP of the MediaWiki image. The
# composer image has the unzip that composer needs.
FROM composer:2 AS extensions
RUN composer config --global platform.php 8.3 \
	&& for extension in Elastica CirrusSearch; do \
		git clone --depth 1 --branch REL1_43 \
			"https://gerrit.wikimedia.org/r/mediawiki/extensions/$extension" "/extensions/$extension" \
		&& composer install --no-dev --no-interaction --no-progress --working-dir="/extensions/$extension" \
		|| exit 1; \
	done

# The Docker builder here cannot start from the local meilisearch-dev/mediawiki image, so these are
# its steps on the same base image, pinned to the digest that image was built from.
FROM mediawiki:1.43@sha256:324da5c8abe249bf7229ca6a4e0e689fab06b028eaa9f3a3820cce375611cf83

RUN apt-get update \
	&& apt-get install -y --no-install-recommends lua5.1 \
	&& rm -rf /var/lib/apt/lists/*

RUN for extension in Disambiguator TemplateStyles; do \
		git clone --depth 1 --branch REL1_43 \
			"https://gerrit.wikimedia.org/r/mediawiki/extensions/$extension" \
			"/var/www/html/extensions/$extension" || exit 1; \
	done

COPY --from=extensions /extensions/ /var/www/html/extensions/

# The localisation cache and the logs that LocalSettings.php configures.
RUN install -d -o www-data -g www-data /var/cache/mediawiki /var/log/mediawiki
