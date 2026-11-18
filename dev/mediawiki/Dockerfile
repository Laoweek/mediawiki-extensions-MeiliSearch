# MediaWiki 1.43 for the dev wikis: the official image plus the extensions that Wikipedia renders
# articles with and the image does not bundle.
FROM mediawiki:1.43

# Scribunto uses the luasandbox PHP extension the image already has. lua5.1 is the interpreter for
# Scribunto's luastandalone engine, whose bundled Linux binary is x86-only.
RUN apt-get update \
	&& apt-get install -y --no-install-recommends lua5.1 \
	&& rm -rf /var/lib/apt/lists/*

# The dev wikis keep the localisation cache in $wgCacheDirectory, not in the database.
RUN mkdir -p /var/cache/mediawiki && chown www-data:www-data /var/cache/mediawiki

# The CSS sanitizer TemplateStyles needs is already in MediaWiki's vendor directory.
RUN for extension in Disambiguator TemplateStyles; do \
		git clone --depth 1 --branch REL1_43 \
			"https://gerrit.wikimedia.org/r/mediawiki/extensions/$extension" \
			"/var/www/html/extensions/$extension" || exit 1; \
	done
