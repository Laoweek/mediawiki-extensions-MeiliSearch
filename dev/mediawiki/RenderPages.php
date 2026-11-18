<?php
// Renders the pages of a dev wiki: updates their link tables, as refreshLinks.php does, and saves
// the render in the parser cache, which refreshLinks.php does not. MeiliSearch:Sync reads renders
// from the parser cache but never saves them, so after this it renders almost nothing.
//
// Link updates make renders stale: a category page is touched when it gains members, and the
// members of a hidden category are touched when the category's page is rendered. So
// dev/corpus/load.sh renders category pages first, while they have no members yet, then the
// other pages, then whatever became stale. It runs one process per shard in parallel.

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' ) ?: '/var/www/html';
require_once "$IP/maintenance/Maintenance.php";

class RenderPages extends Maintenance {
	private const PHASES = [ 'categories', 'others', 'stale' ];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Update the link tables and the parser cache of the pages in a shard' );
		$this->addOption( 'phase', 'categories: category pages, others: all other pages, ' .
			'stale: pages whose render is not in the parser cache or is outdated', true, true );
		$this->addOption( 'shards', 'Number of shards the pages are split into by page ID', true, true );
		$this->addOption( 'shard', 'This shard, from 0 to shards - 1', true, true );
	}

	public function execute() {
		$phase = $this->getOption( 'phase' );
		if ( !in_array( $phase, self::PHASES, true ) ) {
			$this->fatalError( '--phase must be one of ' . implode( ', ', self::PHASES ) );
		}
		$shards = (int)$this->getOption( 'shards' );
		$shard = (int)$this->getOption( 'shard' );
		$services = $this->getServiceContainer();
		$wikiPageFactory = $services->getWikiPageFactory();
		$parserOutputAccess = $services->getParserOutputAccess();

		$dbr = $this->getReplicaDB();
		$query = $dbr->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( "page_id % $shards = $shard" )
			->orderBy( 'page_id' )
			->caller( __METHOD__ );
		if ( $phase === 'categories' ) {
			$query->andWhere( [ 'page_namespace' => NS_CATEGORY ] );
		} elseif ( $phase === 'others' ) {
			$query->andWhere( $dbr->expr( 'page_namespace', '!=', NS_CATEGORY ) );
		} else {
			// The parser cache never holds redirects, which Sync does not index, and in these wikis
			// it holds almost no module pages, so rendering them again would not help Sync.
			$query->andWhere( [ 'page_is_redirect' => 0 ] );
			$query->andWhere( $dbr->expr( 'page_namespace', '!=', NS_MODULE ) );
		}
		$pageIds = $query->fetchFieldValues();

		$started = microtime( true );
		$rendered = 0;
		foreach ( $pageIds as $done => $pageId ) {
			$page = $wikiPageFactory->newFromID( (int)$pageId );
			if ( !$page ) {
				continue;
			}
			$options = $page->makeParserOptions( 'canonical' );
			if ( $phase === 'stale' && $parserOutputAccess->getCachedParserOutput( $page, $options ) ) {
				continue;
			}
			$status = $parserOutputAccess->getParserOutput( $page, $options );
			if ( !$status->isOK() ) {
				$this->error( "Could not render page $pageId: $status" );
				continue;
			}
			$page->doSecondaryDataUpdates( [
				'known-revision-output' => $status->getValue(),
				'recursive' => false,
				'defer' => DeferredUpdates::POSTSEND,
				'causeAction' => 'dev-render-pages',
			] );
			DeferredUpdates::doUpdates();
			$rendered++;
			$checked = $done + 1;
			if ( $checked % 500 === 0 ) {
				$this->output( sprintf( "Shard %d: %d of %d pages checked, %d rendered, %.1f pages/s\n",
					$shard, $checked, count( $pageIds ), $rendered, $checked / ( microtime( true ) - $started ) ) );
			}
		}
		$this->output( "Rendered $rendered pages\n" );
	}
}

$maintClass = RenderPages::class;
require_once RUN_MAINTENANCE_IF_MAIN;
