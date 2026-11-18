<?php
// Settings of wiki-en-cirrus: the database and renders of wiki-en, searched with CirrusSearch instead
// of the MeiliSearch extension. See "CirrusSearch" in dev/README.md.

// As in the LocalSettings.php that dev/corpus/load.sh installs for wiki-en.
$wgSitename = 'Dev simplewiki';
$wgMetaNamespace = 'Dev_simplewiki';
$wgServer = 'http://127.0.0.1:8092';
$wgScriptPath = '';
$wgResourceBasePath = $wgScriptPath;
$wgDBtype = 'mysql';
$wgDBserver = 'db';
$wgDBname = 'wiki_en';
$wgDBuser = 'root';
$wgDBpassword = getenv( 'DEV_DB_ROOT_PASSWORD' );
$wgDBprefix = '';
$wgDBTableOptions = 'ENGINE=InnoDB, DEFAULT CHARSET=binary';
$wgSharedTables[] = 'actor';
$wgMainCacheType = CACHE_ACCEL;
$wgLanguageCode = 'en';
$wgLocaltimezone = 'UTC';
$wgEnableUploads = false;
$wgPingback = false;
$wgDefaultSkin = 'vector-2022';
wfLoadSkins( [ 'MinervaNeue', 'MonoBook', 'Timeless', 'Vector' ] );
$wgSecretKey = 'dev-cirrus-secret-key-not-a-secret';

// The rendering settings of dev/mediawiki/LocalSettings.dev.php, so that indexing reads the renders
// wiki-en cached and renders a page the same way when the cache has none.
wfLoadExtensions( [
	'CategoryTree',
	'Cite',
	'Disambiguator',
	'ImageMap',
	'InputBox',
	'Math',
	'ParserFunctions',
	'Poem',
	'Scribunto',
	'SyntaxHighlight_GeSHi',
	'TemplateData',
	'TemplateStyles',
] );
$wgScribuntoDefaultEngine = 'luasandbox';
$wgMathValidModes = [ 'source' ];
$wgDefaultUserOptions['math'] = 'source';
$wgUseInstantCommons = false;
$wgParserCacheType = CACHE_DB;
$wgParserCacheExpireTime = 90 * 86400;
// Otherwise every render older than this file would count as expired.
$wgInvalidateCacheOnLocalSettingsChange = false;
$wgJobRunRate = 0;

// The two wikis load different extensions, so a shared localisation cache, which wiki-en keeps in
// the database, would be rebuilt on every request of the other wiki.
$wgCacheDirectory = '/var/cache/mediawiki';

// wiki-en's job table holds wiki-en's jobs. This wiki never adds to it or takes from it: CirrusSearch
// writes to Elasticsearch in the process that changes a page, and any job this wiki creates lives
// only in that process.
$wgJobTypeConf['default'] = [ 'class' => JobQueueMemory::class, 'order' => 'fifo' ];

wfLoadExtensions( [ 'Elastica', 'CirrusSearch' ] );
$wgSearchType = 'CirrusSearch';
// An empty proxy keeps Elastica's curl from using a proxy that the Docker runtime may set in
// http_proxy, as kiri does.
$wgCirrusSearchClusters = [
	'default' => [ [ 'host' => 'elasticsearch', 'port' => 9200, 'proxy' => '' ] ],
];
$wgCirrusSearchIndexBaseName = 'wiki_en_cirrus';
$wgCirrusSearchReplicas = '0-0';
$wgCirrusSearchWriteIsolateClusters = [];
$wgCirrusSearchUseCompletionSuggester = 'yes';
// The features of Wikimedia's extra plugin that Wikipedia uses.
$wgCirrusSearchWikimediaExtraPlugin = [
	'regex' => [ 'build', 'use', 'max_inspect' => 10000 ],
	'super_detect_noop' => true,
	'documentVersion' => true,
	'token_count_router' => true,
	'term_freq' => true,
];

if ( MW_ENTRY_POINT !== 'cli' ) {
	header( 'X-Search-Backend: cirrus' );
}

$wgShowExceptionDetails = true;
$wgDebugLogGroups = [
	'CirrusSearch' => '/var/log/mediawiki/cirrussearch.log',
	'exception' => '/var/log/mediawiki/exception.log',
	'error' => '/var/log/mediawiki/error.log',
	'fatal' => '/var/log/mediawiki/fatal.log',
];
