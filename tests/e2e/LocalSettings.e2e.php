<?php
// Appended to the LocalSettings.php that run.sh installs in the CI test wiki. Never loaded elsewhere.

wfLoadExtension( 'Cite' );
wfLoadExtension( 'ParserFunctions' );
wfLoadExtension( 'MeiliSearch' );

$wgSearchType = MediaWiki\Extension\MeiliSearch\MeiliSearchEngine::class;
// The throwaway Meilisearch container that run.sh starts. run.sh appends this setting with the
// container's actual name, and $wgMeiliSearchApiKey.
$wgMeiliSearchUrl = 'http://e2e-meili:7700';
$wgMeiliSearchCategoryRanks = [ 'Featured articles' => 5, '优良条目' => 5 ];
$wgMeiliSearchSettings = [ 'synonyms' => [ 'athenaeum' => [ 'library' ] ] ];

// Lets a fixture page show a display title unrelated to its title.
$wgRestrictDisplayTitle = false;

$wgShowExceptionDetails = true;
$wgDebugLogGroups = [
	'MeiliSearch' => '/var/www/data/log/meilisearch.log',
	'exception' => '/var/www/data/log/exception.log',
	'error' => '/var/www/data/log/error.log',
	'fatal' => '/var/www/data/log/fatal.log',
];
