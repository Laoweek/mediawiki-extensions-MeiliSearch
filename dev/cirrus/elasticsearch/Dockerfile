# Elasticsearch for the local CirrusSearch, with the plugins CirrusSearch uses for English on
# Wikimedia's wikis. CirrusSearch REL1_43 supports only Elasticsearch 7.10 and finds Wikimedia's
# plugins by their Elasticsearch names, so this is the OSS build of 7.10.2, not OpenSearch.
FROM docker.elastic.co/elasticsearch/elasticsearch-oss:7.10.2

# Wikimedia's plugins are built for one exact Elasticsearch version and come from Maven Central.
RUN bin/elasticsearch-plugin install --batch analysis-icu \
	&& for artifact in extra extra-analysis-textify extra-analysis-homoglyph; do \
		bin/elasticsearch-plugin install --batch "org.wikimedia.search:$artifact:7.10.2-wmf12" || exit 1; \
	done \
	&& bin/elasticsearch-plugin list
