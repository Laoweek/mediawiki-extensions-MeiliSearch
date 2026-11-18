<?php

use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\Document\DocumentBuilder;
use MediaWiki\Extension\MeiliSearch\Document\IncomingLinks;
use MediaWiki\Extension\MeiliSearch\Indexer;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\Misses\MissRecorder;
use MediaWiki\Extension\MeiliSearch\Schema;
use MediaWiki\Extension\MeiliSearch\Search\Breaker;
use MediaWiki\Extension\MeiliSearch\StatusReport;
use MediaWiki\Extension\MeiliSearch\Sync\Syncer;
use MediaWiki\Extension\MeiliSearch\Sync\SyncTrigger;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

/** @phpcs-require-sorted-array */
return [
	'MeiliSearch.Breaker' => static function ( MediaWikiServices $services ): Breaker {
		return new Breaker(
			$services->getLocalServerObjectCache(),
			$services->get( 'MeiliSearch.IndexNames' )
		);
	},

	'MeiliSearch.Client' => static function ( MediaWikiServices $services ): Client {
		$config = $services->getMainConfig();
		return new Client( $config->get( 'MeiliSearchUrl' ), $config->get( 'MeiliSearchApiKey' ) );
	},

	'MeiliSearch.DocumentBuilder' => static function ( MediaWikiServices $services ): DocumentBuilder {
		return new DocumentBuilder(
			$services->getMainConfig(),
			$services->get( 'MeiliSearch.LanguageProfile' ),
			$services->getWikiPageFactory(),
			$services->getRepoGroup(),
			$services->getSearchEngineFactory(),
			$services->get( 'MeiliSearch.IncomingLinks' ),
			LoggerFactory::getInstance( 'MeiliSearch' )
		);
	},

	'MeiliSearch.IncomingLinks' => static function ( MediaWikiServices $services ): IncomingLinks {
		return new IncomingLinks( $services->getLinksMigration() );
	},

	'MeiliSearch.Indexer' => static function ( MediaWikiServices $services ): Indexer {
		return new Indexer(
			$services->get( 'MeiliSearch.Client' ),
			$services->get( 'MeiliSearch.IndexState' ),
			$services->get( 'MeiliSearch.DocumentBuilder' ),
			$services->get( 'MeiliSearch.IncomingLinks' ),
			$services->getConnectionProvider(),
			$services->getJobQueueGroup(),
			LoggerFactory::getInstance( 'MeiliSearch' )
		);
	},

	'MeiliSearch.IndexNames' => static function ( MediaWikiServices $services ): IndexNames {
		$config = $services->getMainConfig();
		$prefix = $config->get( 'MeiliSearchIndexPrefix' );
		if ( $prefix === null ) {
			$prefix = $config->get( 'DBname' );
			if ( $config->get( 'DBprefix' ) !== '' ) {
				$prefix .= '_' . $config->get( 'DBprefix' );
			}
		}
		return new IndexNames( $prefix );
	},

	'MeiliSearch.IndexState' => static function ( MediaWikiServices $services ): IndexState {
		return new IndexState(
			$services->get( 'MeiliSearch.Client' ),
			$services->get( 'MeiliSearch.IndexNames' ),
			$services->getLocalServerObjectCache()
		);
	},

	'MeiliSearch.LanguageProfile' => static function ( MediaWikiServices $services ): LanguageProfile {
		$contentLanguage = $services->getContentLanguage();
		// zh-cn has no converter of its own, but readers may still type in another zh variant.
		$parentLanguage = $services->getLanguageFactory()->getParentLanguage( $contentLanguage->getCode() );
		$converterFactory = $services->getLanguageConverterFactory();
		$hasOwnVariants = $converterFactory->getLanguageConverter( $contentLanguage )->hasVariants();
		return new LanguageProfile(
			$contentLanguage,
			$hasOwnVariants || !$parentLanguage ? $contentLanguage : $parentLanguage,
			$converterFactory,
			$services->getHookContainer(),
			$services->getMainConfig()->get( 'MeiliSearchStemming' )
		);
	},

	'MeiliSearch.MissRecorder' => static function ( MediaWikiServices $services ): MissRecorder {
		return new MissRecorder(
			$services->get( 'MeiliSearch.Client' ),
			$services->get( 'MeiliSearch.IndexNames' ),
			$services->get( 'MeiliSearch.LanguageProfile' ),
			$services->getMainConfig()
		);
	},

	'MeiliSearch.Schema' => static function ( MediaWikiServices $services ): Schema {
		return new Schema(
			$services->getMainConfig(),
			$services->get( 'MeiliSearch.LanguageProfile' ),
			$services->getHookContainer()
		);
	},

	'MeiliSearch.StatusReport' => static function ( MediaWikiServices $services ): StatusReport {
		return new StatusReport(
			$services->get( 'MeiliSearch.Client' ),
			$services->get( 'MeiliSearch.IndexNames' ),
			$services->get( 'MeiliSearch.IndexState' ),
			$services->get( 'MeiliSearch.Schema' ),
			$services->getMainConfig(),
			$services->getConnectionProvider(),
			$services->get( 'MeiliSearch.Breaker' ),
			$services->getLocalServerObjectCache(),
			$services->get( 'MeiliSearch.SyncTrigger' )
		);
	},

	'MeiliSearch.Syncer' => static function ( MediaWikiServices $services ): Syncer {
		return new Syncer(
			$services->get( 'MeiliSearch.Client' ),
			$services->get( 'MeiliSearch.IndexNames' ),
			$services->get( 'MeiliSearch.IndexState' ),
			$services->get( 'MeiliSearch.Schema' ),
			$services->get( 'MeiliSearch.Indexer' ),
			$services->get( 'MeiliSearch.IncomingLinks' ),
			$services->get( 'MeiliSearch.MissRecorder' ),
			$services->getConnectionProvider(),
			$services->getMainConfig()
		);
	},

	'MeiliSearch.SyncTrigger' => static function ( MediaWikiServices $services ): SyncTrigger {
		return new SyncTrigger(
			$services->getMainConfig(),
			$services->get( 'MeiliSearch.IndexState' ),
			$services->get( 'MeiliSearch.Schema' ),
			$services->get( 'MeiliSearch.IndexNames' ),
			$services->getJobQueueGroup(),
			$services->getLocalServerObjectCache(),
			LoggerFactory::getInstance( 'MeiliSearch' )
		);
	},
];
