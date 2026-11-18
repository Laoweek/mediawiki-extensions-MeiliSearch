<?php
// Settings of the local dev wikis, required at the end of the LocalSettings.php that
// dev/corpus/load.sh writes for each wiki. Never loaded elsewhere.

// What Wikipedia renders article text with, as far as MediaWiki 1.43 bundles it or the image adds it.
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
// Renders formulas as their TeX source, so a formula's text is the formula as written.
$wgMathValidModes = [ 'source' ];
$wgDefaultUserOptions['math'] = 'source';
// No files are imported, and fetching them from Commons would make every render call out.
$wgUseInstantCommons = false;

// Sync reads renders from the parser cache. In the database they are shared by web requests and
// maintenance scripts and survive restarts, so dev/mediawiki/RenderPages.php can fill the cache.
$wgParserCacheType = CACHE_DB;
$wgParserCacheExpireTime = 90 * 86400;
// Web requests never run jobs, so they do not slow down measured searches. load.sh runs them.
$wgJobRunRate = 0;

// The search engine of this request. A request with searchengine=database gets MediaWiki's own
// database search, as on a wiki without this extension, so the engines can be compared on the same
// pages. Maintenance scripts have no request, so they always load the extension, which Sync needs.
$devSearchEngine = filter_input( INPUT_GET, 'searchengine' ) ?? filter_input( INPUT_POST, 'searchengine' );
switch ( $devSearchEngine ) {
	case 'database':
		$wgSearchType = null;
		// The extension is not loaded, so nothing else names the backend.
		header( 'X-Search-Backend: database' );
		// Its messages are, as when it is loaded. The localisation cache depends on them, so
		// otherwise every request that switches engines would rebuild that cache.
		$devExtensionDir = "$IP/extensions/MeiliSearch";
		$devExtension = json_decode( file_get_contents( "$devExtensionDir/extension.json" ), true );
		foreach ( $devExtension['MessagesDirs'] as $name => $dirs ) {
			foreach ( (array)$dirs as $dir ) {
				$wgMessagesDirs[$name][] = "$devExtensionDir/$dir";
			}
		}
		foreach ( $devExtension['ExtensionMessagesFiles'] as $name => $file ) {
			$wgExtensionMessagesFiles[$name] = "$devExtensionDir/$file";
		}
		break;
	// CirrusSearch goes here: load Elastica and CirrusSearch, set $wgSearchType = 'CirrusSearch'
	// and send X-Search-Backend: cirrus.
	default:
		wfLoadExtension( 'MeiliSearch' );
		$wgSearchType = MediaWiki\Extension\MeiliSearch\MeiliSearchEngine::class;
}

// Text a real Wikipedia page does not show: files are not imported, so each file renders its name
// or alt text, and modules that read Wikidata fail with "Script error", because there is no Wikibase.
$wgMeiliSearchExcludeSelectors = [ '.mw-broken-media', '.scribunto-error' ];

$wgShowExceptionDetails = true;
$wgDebugLogGroups = [
	'MeiliSearch' => '/var/www/data/log/meilisearch.log',
	'exception' => '/var/www/data/log/exception.log',
	'error' => '/var/www/data/log/error.log',
	'fatal' => '/var/www/data/log/fatal.log',
];
