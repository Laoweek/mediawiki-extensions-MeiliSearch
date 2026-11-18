<?php

namespace MediaWiki\Extension\MeiliSearch\Maintenance;

use Exception;
use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\Document\IncomingLinks;
use MediaWiki\Extension\MeiliSearch\Document\TextExtractor;
use MediaWiki\Extension\MeiliSearch\Indexer;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Misses\MissRecorder;
use MediaWiki\Extension\MeiliSearch\Schema;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Timestamp\ConvertibleTimestamp;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Does whatever the indexes need, within a time and memory budget, so it can run from cron
 * every few minutes: starts a full build when there are no indexes or their schema is outdated,
 * continues a running build, swaps finished builds in, and reconciles the index with the wiki.
 *
 * A full build fills <index>_next copies while live edits go to both copies, then swaps both
 * pairs in one task. Every step saves its progress, so a run killed at any point is resumed
 * by the next one.
 */
class Sync extends Maintenance {
	private const BATCH_SIZE = 50;
	/**
	 * Pages whose documents go to Meilisearch in one task during a build. Each task costs time
	 * that grows with the size of the index, so a build sends few large tasks.
	 */
	private const WRITE_BATCH_SIZE = 500;
	/**
	 * Memory that the documents of a write batch may take before they are sent anyway, so long
	 * pages cannot exhaust the memory of the process.
	 */
	private const WRITE_BATCH_BYTES = 16 * 1024 * 1024;
	private const MEMORY_LIMIT_MB = 512;
	private const RECONCILE_INTERVAL = 3600;
	private const MISSES_MAX_AGE_DAYS = 90;
	private const TASK_TIMEOUT = 120.0;
	private const ID_PAGE_SIZE = 10000;
	private const DELETE_BATCH_SIZE = 500;
	private const LINK_COUNT_BATCH_SIZE = 1000;
	/** Seconds between saves of a build's progress. A killed run redoes at most this much work. */
	private const PROGRESS_SAVE_INTERVAL = 10;
	/** A build may fail this many pages, or 2% of them when that is more, and still be swapped in. */
	private const MAX_FAILED_PAGES = 10;

	private Client $client;
	private IndexNames $indexNames;
	private IndexState $indexState;
	private Schema $schema;
	private Indexer $indexer;
	private IncomingLinks $incomingLinks;
	private MissRecorder $missRecorder;

	private float $startTime;
	private int $maxSeconds;
	private int $minFreeMb;
	private float $slowestBatch = 0.0;
	private ?array $state = null;

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'MeiliSearch' );
		$this->addDescription( 'Build, swap and reconcile the Meilisearch indexes as needed. ' .
			'Run it from cron every few minutes.' );
		$this->addOption( 'rebuild', 'Start a new full build even when the schema has not changed' );
		$this->addOption( 'status', 'Print the state of the indexes and exit' );
		$this->addOption( 'max-seconds', 'Start no new work after this many seconds (default 240)', false, true );
		$this->addOption( 'min-free-mb',
			'Stop when the host has less memory available than this many MB (default 400)', false, true );
	}

	public function execute() {
		$services = $this->getServiceContainer();
		$this->client = $services->get( 'MeiliSearch.Client' );
		$this->indexNames = $services->get( 'MeiliSearch.IndexNames' );
		$this->indexState = $services->get( 'MeiliSearch.IndexState' );
		$this->schema = $services->get( 'MeiliSearch.Schema' );
		$this->indexer = $services->get( 'MeiliSearch.Indexer' );
		$this->incomingLinks = $services->get( 'MeiliSearch.IncomingLinks' );
		$this->missRecorder = $services->get( 'MeiliSearch.MissRecorder' );
		$this->startTime = microtime( true );
		$this->maxSeconds = (int)$this->getOption( 'max-seconds', 240 );
		$this->minFreeMb = (int)$this->getOption( 'min-free-mb', 400 );

		if ( $this->hasOption( 'status' ) ) {
			$this->printStatus();
			return;
		}

		$dbw = $this->getPrimaryDB();
		$lockName = 'meilisearch-sync-' . $this->indexNames->prefix();
		if ( !$dbw->lock( $lockName, __METHOD__, 0 ) ) {
			$this->output( "Another sync of this wiki is running, so this one exits.\n" );
			return;
		}
		$error = null;
		try {
			$this->sync();
		} catch ( Exception $e ) {
			$error = $e->getMessage();
			$this->recordError( $error );
		} finally {
			$dbw->unlock( $lockName, __METHOD__ );
		}
		if ( $error !== null ) {
			$this->fatalError( "Sync failed: $error" );
		}
	}

	private function sync(): void {
		$this->ensureIndex( $this->indexNames->meta(), null );
		$this->missRecorder->ensureIndex();
		$this->indexState->invalidate();
		$this->state = $this->indexState->get();
		// Every page would fail to build, so no build starts.
		TextExtractor::checkSelectors( $this->getConfig()->get( 'MeiliSearchExcludeSelectors' ) );
		$hash = $this->schema->hash();

		if ( $this->state['ready'] && !$this->activeIndexesExist() ) {
			$this->output( "The active indexes are missing, so they are rebuilt.\n" );
			$this->state['ready'] = false;
			$this->state['schema'] = null;
		}

		$building = $this->state['building'];
		if ( $building && $building['schema'] !== $hash ) {
			$this->output( "The schema changed to $hash during the build, so the build starts over.\n" );
			$this->startBuild( $hash );
		} elseif ( $building && $this->hasOption( 'rebuild' ) ) {
			$this->output( "The running build starts over, as --rebuild asks.\n" );
			$this->startBuild( $hash );
		} elseif ( !$building ) {
			$reason = $this->buildReason( $hash );
			if ( $reason !== null ) {
				$this->output( "$reason, so a full build starts.\n" );
				$this->startBuild( $hash );
			} else {
				$this->cleanUp();
			}
		}

		if ( $this->state['building'] ) {
			if ( !$this->build() ) {
				$this->saveRun();
				return;
			}
			if ( $this->buildFailed() ) {
				$this->abandonBuild();
				$this->saveRun();
				return;
			}
			$this->finishBuild();
		}
		$this->reconcile();
		$this->missRecorder->prune( self::MISSES_MAX_AGE_DAYS );
		$this->saveRun();
	}

	private function buildReason( string $hash ): ?string {
		if ( $this->hasOption( 'rebuild' ) ) {
			return '--rebuild was given';
		}
		if ( $this->state['failedSchema'] === $hash ) {
			$this->output( "The last build with schema $hash failed, see the last error. " .
				"Fix the cause, then run with --rebuild.\n" );
			return null;
		}
		if ( !$this->state['ready'] ) {
			return 'There are no complete indexes yet';
		}
		if ( $this->state['schema'] !== $hash ) {
			return "The schema changed from {$this->state['schema']} to $hash";
		}
		return null;
	}

	/**
	 * Creates empty _next indexes and records the build. The active indexes must exist too,
	 * because live edits go to both and the swap needs both.
	 */
	private function startBuild( string $hash ): void {
		foreach ( $this->settingsByIndex() as $index => $settings ) {
			$this->ensureIndex( $index, $settings );
			$this->resetIndex( $this->indexNames->next( $index ), $settings );
		}
		$nextPages = $this->client->getIndex( $this->indexNames->next( $this->indexNames->pages() ) );

		$total = (int)$this->getReplicaDB()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'page' )
			->where( [ 'page_is_redirect' => 0 ] )
			->caller( __METHOD__ )
			->fetchField();
		$this->state['building'] = [
			'schema' => $hash,
			'cursor' => 0,
			'total' => $total,
			'done' => 0,
			'started' => time(),
			// Tells finishBuild() whether a killed run already swapped.
			'createdAt' => $nextPages['createdAt'],
			'failed' => 0,
		];
		$this->state['failedSchema'] = null;
		$this->indexState->save( $this->state );
		$this->output( "Started a full build of $total pages with schema $hash.\n" );
	}

	/**
	 * Renders pages in small batches and sends their documents in large ones, rendering the
	 * next pages while Meilisearch indexes the last ones it was sent. Progress counts pages
	 * only once Meilisearch has processed them, and is saved every few seconds.
	 *
	 * @return bool Whether every page has been indexed
	 */
	private function build(): bool {
		$this->waitForCaches( $this->state['building']['started'],
			'so every server also writes edits to the new indexes' );
		$targets = [
			'pages' => [ $this->indexNames->next( $this->indexNames->pages() ) ],
			'sections' => [ $this->indexNames->next( $this->indexNames->sections() ) ],
		];
		$cursor = $this->state['building']['cursor'];
		$unsent = null;
		$pending = null;
		$savedAt = microtime( true );
		$memoryAfterSend = memory_get_usage();
		$dbr = $this->getReplicaDB();
		while ( true ) {
			$stopReason = $this->stopReason();
			if ( $stopReason !== null ) {
				$this->settleBatch( $pending, false );
				$this->settleBatch( $this->sendBatch( $unsent, $targets ), true );
				$this->output( "The build pauses after page {$this->state['building']['cursor']}: $stopReason. " .
					"The next run continues it.\n" );
				return false;
			}
			$pageIds = array_map( 'intval', $dbr->newSelectQueryBuilder()
				->select( 'page_id' )
				->from( 'page' )
				->where( [ 'page_is_redirect' => 0 ] )
				->andWhere( $dbr->expr( 'page_id', '>', $cursor ) )
				->orderBy( 'page_id' )
				->limit( self::BATCH_SIZE )
				->caller( __METHOD__ )
				->fetchFieldValues() );
			if ( !$pageIds ) {
				$this->settleBatch( $pending, false );
				$this->settleBatch( $this->sendBatch( $unsent, $targets ), true );
				return true;
			}

			$batchStart = microtime( true );
			$unsent = self::mergeBatches( $unsent, $this->indexer->prepare( $pageIds ) + [ 'pageIds' => $pageIds ] );
			$cursor = end( $pageIds );
			if ( count( $unsent['pageIds'] ) >= self::WRITE_BATCH_SIZE
				|| memory_get_usage() - $memoryAfterSend >= self::WRITE_BATCH_BYTES
			) {
				// The last batch first, so its progress is saved before Meilisearch has the next
				// batch to index, which would delay the save.
				$save = microtime( true ) - $savedAt >= self::PROGRESS_SAVE_INTERVAL;
				$this->settleBatch( $pending, $save );
				$savedAt = $save ? microtime( true ) : $savedAt;
				$pending = $this->sendBatch( $unsent, $targets );
				$unsent = null;
				$memoryAfterSend = memory_get_usage();
			}
			$this->slowestBatch = max( $this->slowestBatch, microtime( true ) - $batchStart );
		}
	}

	/**
	 * @param array|null $batch Documents and page IDs of prepared pages
	 * @param array{pages: string[], sections: string[]} $targets
	 * @return array|null The batch's tasks, failed pages and page IDs, null for no batch
	 */
	private function sendBatch( ?array $batch, array $targets ): ?array {
		if ( $batch === null ) {
			return null;
		}
		return [
			'tasks' => $this->indexer->send( $batch, $targets ),
			'failed' => $batch['failed'],
			'pageIds' => $batch['pageIds'],
		];
	}

	private static function mergeBatches( ?array $batch, array $more ): array {
		if ( $batch === null ) {
			return $more;
		}
		return [
			'documents' => $batch['documents'] + $more['documents'],
			'absent' => array_merge( $batch['absent'], $more['absent'] ),
			'failed' => array_merge( $batch['failed'], $more['failed'] ),
			'pageIds' => array_merge( $batch['pageIds'], $more['pageIds'] ),
		];
	}

	/**
	 * Waits for a batch's tasks, then counts the batch as done.
	 *
	 * @param array|null $batch Tasks, failed pages and page IDs of the batch, null for none
	 * @param bool $save Whether to save the progress
	 */
	private function settleBatch( ?array $batch, bool $save ): void {
		if ( $batch !== null ) {
			$this->indexer->settle( $batch['tasks'], self::TASK_TIMEOUT );
			$building = $this->state['building'];
			$building['cursor'] = end( $batch['pageIds'] );
			$building['done'] += count( $batch['pageIds'] );
			$building['failed'] = ( $building['failed'] ?? 0 ) + count( $batch['failed'] );
			$this->state['building'] = $building;
			$this->output( sprintf( "Indexed pages %d to %d, %d of about %d done (%d%%).%s\n",
				$batch['pageIds'][0], $building['cursor'], $building['done'], $building['total'],
				min( 100, intdiv( 100 * $building['done'], max( 1, $building['total'] ) ) ),
				$batch['failed']
					? ' Could not index pages ' . implode( ', ', $batch['failed'] ) . ', see the MeiliSearch log.'
					: ''
			) );
		}
		if ( $save ) {
			$this->indexState->save( $this->state );
		}
	}

	/**
	 * A build that could not index more than a few pages would replace a good index with a worse
	 * one, for example when a setting breaks text extraction for every page.
	 */
	private function buildFailed(): bool {
		$building = $this->state['building'];
		$failed = $building['failed'] ?? 0;
		return $failed > max( self::MAX_FAILED_PAGES, intdiv( $building['done'], 50 ) );
	}

	private function abandonBuild(): void {
		$building = $this->state['building'];
		foreach ( array_keys( $this->settingsByIndex() ) as $index ) {
			$next = $this->indexNames->next( $index );
			if ( $this->client->indexExists( $next ) ) {
				$this->wait( $this->client->deleteIndex( $next ) );
			}
		}
		$error = "The build with schema {$building['schema']} could not index {$building['failed']} of " .
			"{$building['done']} pages, so it was not swapped in. The MeiliSearch log names the pages " .
			"and the cause. Fix it, then run Sync with --rebuild.";
		$this->state['building'] = null;
		$this->state['failedSchema'] = $building['schema'];
		$this->state['lastError'] = $error;
		$this->indexState->save( $this->state );
		$this->output( "$error\n" );
	}

	private function finishBuild(): void {
		$pairs = [];
		foreach ( $this->settingsByIndex() as $index => $settings ) {
			$pairs[] = [ $index, $this->indexNames->next( $index ) ];
		}
		$activePages = $this->client->getIndex( $this->indexNames->pages() );
		if ( $activePages && $activePages['createdAt'] === $this->state['building']['createdAt'] ) {
			$this->output( "An earlier run already swapped in the new indexes.\n" );
		} else {
			foreach ( $this->settingsByIndex() as $index => $settings ) {
				$this->ensureIndex( $index, $settings );
			}
			$this->wait( $this->client->swapIndexes( $pairs ) );
		}

		$schema = $this->state['building']['schema'];
		$this->state['schema'] = $schema;
		$this->state['ready'] = true;
		$this->state['building'] = null;
		// Edits that raced with the build are caught by comparing revision timestamps.
		$this->state['lastReconcile'] = null;
		$this->indexState->save( $this->state );
		$this->output( "Swapped in the new indexes with schema $schema.\n" );

		$this->waitForCaches( time(), 'so no server writes to the old indexes any more' );
		foreach ( $pairs as [ $active, $next ] ) {
			$this->wait( $this->client->deleteIndex( $next ) );
			$this->output( "Deleted the old index, now named $next.\n" );
			$this->client->compact( $active );
			$this->output( "Queued the compaction of $active.\n" );
		}
	}

	/**
	 * Deletes indexes left by a run that was killed, or written to by a server that had not yet
	 * seen the end of a build.
	 */
	private function cleanUp(): void {
		foreach ( [ $this->indexNames->pages(), $this->indexNames->sections() ] as $index ) {
			$next = $this->indexNames->next( $index );
			if ( $this->client->indexExists( $next ) ) {
				$this->wait( $this->client->deleteIndex( $next ) );
				$this->output( "Deleted the leftover index $next.\n" );
			}
		}
	}

	/**
	 * Compares the pages of the wiki with the pages index at most once an hour: indexes pages
	 * that are missing or older than their latest revision, removes pages that are gone, and
	 * updates link counts, which change without an edit of the page.
	 */
	private function reconcile(): void {
		if ( !$this->state['ready'] || $this->state['building'] ) {
			return;
		}
		$last = $this->state['lastReconcile'];
		if ( $last !== null && time() - $last < self::RECONCILE_INTERVAL ) {
			return;
		}
		$stopReason = $this->stopReason();
		if ( $stopReason !== null ) {
			$this->output( "The reconcile waits for the next run: $stopReason.\n" );
			return;
		}

		[ $touched, $linkCounts ] = $this->indexedFields();
		$missing = [];
		$outdated = [];
		$relinked = [];
		$dbr = $this->getReplicaDB();
		$afterId = 0;
		do {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title', 'rev_timestamp' ] )
				->from( 'page' )
				->join( 'revision', null, 'rev_id = page_latest' )
				->where( [ 'page_is_redirect' => 0 ] )
				->andWhere( $dbr->expr( 'page_id', '>', $afterId ) )
				->orderBy( 'page_id' )
				->limit( self::ID_PAGE_SIZE )
				->caller( __METHOD__ )
				->fetchResultSet();
			$current = [];
			foreach ( $rows as $row ) {
				$afterId = (int)$row->page_id;
				$revisionTime = (int)ConvertibleTimestamp::convert( TS_UNIX, $row->rev_timestamp );
				if ( !isset( $touched[$afterId] ) ) {
					$missing[] = $afterId;
				} elseif ( $touched[$afterId] < $revisionTime ) {
					$outdated[] = $afterId;
				} else {
					$current[$afterId] = [ (int)$row->page_namespace, (string)$row->page_title ];
				}
				unset( $touched[$afterId] );
			}
			$relinked = array_merge( $relinked, $this->changedLinkCounts( $current, $linkCounts ) );
		} while ( $rows->numRows() === self::ID_PAGE_SIZE );
		$extra = array_keys( $touched );
		unset( $touched, $linkCounts );
		foreach ( array_chunk( $relinked, self::LINK_COUNT_BATCH_SIZE ) as $chunk ) {
			$this->wait( $this->client->updateDocuments( $this->indexNames->pages(), $chunk ) );
		}

		$targets = [ 'pages' => [ $this->indexNames->pages() ], 'sections' => [ $this->indexNames->sections() ] ];
		foreach ( array_chunk( $extra, self::DELETE_BATCH_SIZE ) as $chunk ) {
			$this->indexer->deleteFrom( $chunk, $targets, self::TASK_TIMEOUT );
		}
		if ( $extra ) {
			$this->output( 'Removed the documents of ' . count( $extra ) . " pages that are gone or redirects.\n" );
		}

		$stale = array_merge( $missing, $outdated );
		$done = 0;
		foreach ( array_chunk( $stale, self::BATCH_SIZE ) as $chunk ) {
			$stopReason = $this->stopReason();
			if ( $stopReason !== null ) {
				$this->output( "The reconcile pauses after $done of " . count( $stale ) . " pages: $stopReason. " .
					"The next run continues it.\n" );
				return;
			}
			$batchStart = microtime( true );
			$failed = $this->indexer->indexInto( $chunk, $targets, self::TASK_TIMEOUT );
			$this->slowestBatch = max( $this->slowestBatch, microtime( true ) - $batchStart );
			$done += count( $chunk );
			$this->output( "Indexed $done of " . count( $stale ) . ' missing or outdated pages.' .
				( $failed ? ' Could not index pages ' . implode( ', ', $failed ) . ', see the MeiliSearch log.' : '' ) .
				"\n" );
		}

		$this->state['lastReconcile'] = time();
		$this->output( sprintf(
			"Reconciled the index with the wiki: %d missing, %d outdated, %d removed, %d new link counts.\n",
			count( $missing ), count( $outdated ), count( $extra ), count( $relinked ) ) );
	}

	/**
	 * @param array<int,array{0:int,1:string}> $pages Namespace and DB key of up-to-date pages, by page ID
	 * @param array<int,int> $linkCounts Link counts the pages index holds, by page ID
	 * @return array[] Partial updates of the documents whose link count changed
	 */
	private function changedLinkCounts( array $pages, array $linkCounts ): array {
		$changed = [];
		$dbr = $this->getReplicaDB();
		foreach ( array_chunk( $pages, self::LINK_COUNT_BATCH_SIZE, true ) as $chunk ) {
			foreach ( $this->incomingLinks->count( $chunk, $dbr ) as $pageId => $links ) {
				if ( ( $linkCounts[$pageId] ?? null ) !== $links ) {
					$changed[] = IncomingLinks::linkFields( $pageId, $links );
				}
			}
		}
		return $changed;
	}

	/**
	 * Reads two fields of every document. Plain integer maps, because a large wiki has a document
	 * per page and an array per document would take many times the memory.
	 *
	 * @return array{0:array<int,int>,1:array<int,int>} Revision time and link count stored in each
	 *  document of the pages index, by page ID. Documents without a link count have none in the second
	 */
	private function indexedFields(): array {
		$touched = [];
		$linkCounts = [];
		$offset = 0;
		do {
			$response = $this->client->getDocuments( $this->indexNames->pages(), [
				'fields' => [ 'id', 'touched', 'links' ],
				'limit' => self::ID_PAGE_SIZE,
				'offset' => $offset,
			] );
			foreach ( $response['results'] as $document ) {
				$touched[(int)$document['id']] = (int)( $document['touched'] ?? 0 );
				if ( isset( $document['links'] ) ) {
					$linkCounts[(int)$document['id']] = (int)$document['links'];
				}
			}
			$offset += count( $response['results'] );
		} while ( count( $response['results'] ) === self::ID_PAGE_SIZE );
		return [ $touched, $linkCounts ];
	}

	/**
	 * @return array<string,array> Settings of the active pages and sections indexes, by name
	 */
	private function settingsByIndex(): array {
		return [
			$this->indexNames->pages() => $this->schema->pageSettings(),
			$this->indexNames->sections() => $this->schema->sectionSettings(),
		];
	}

	private function activeIndexesExist(): bool {
		return $this->client->indexExists( $this->indexNames->pages() )
			&& $this->client->indexExists( $this->indexNames->sections() );
	}

	/**
	 * Replaces an index with an empty one with these settings. A live write that lands between the
	 * delete and the create makes Meilisearch create the index without settings, so the settings
	 * are applied whether or not the create succeeds.
	 */
	private function resetIndex( string $uid, array $settings ): void {
		if ( $this->client->indexExists( $uid ) ) {
			$this->wait( $this->client->deleteIndex( $uid ) );
		}
		try {
			$this->wait( $this->client->createIndex( $uid, 'id' ) );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() !== 'index_already_exists' ) {
				throw $e;
			}
		}
		$this->wait( $this->client->updateSettings( $uid, $settings ) );
		$this->output( "Created the empty index $uid.\n" );
	}

	/**
	 * Creates an index with its settings unless it exists.
	 */
	private function ensureIndex( string $uid, ?array $settings ): void {
		if ( $this->client->indexExists( $uid ) ) {
			return;
		}
		$this->wait( $this->client->createIndex( $uid, 'id' ) );
		if ( $settings !== null ) {
			$this->wait( $this->client->updateSettings( $uid, $settings ) );
		}
		$this->output( "Created the index $uid.\n" );
	}

	/**
	 * Servers cache the state for IndexState::CACHE_TTL seconds, so they see a change only after that.
	 */
	private function waitForCaches( int $changedAt, string $why ): void {
		$seconds = $changedAt + IndexState::CACHE_TTL + 1 - time();
		if ( $seconds > 0 ) {
			$this->output( "Waiting $seconds seconds $why.\n" );
			sleep( $seconds );
		}
	}

	/**
	 * @return string|null Why no new batch should start, or null to go on
	 */
	private function stopReason(): ?string {
		$elapsed = microtime( true ) - $this->startTime;
		if ( $elapsed + $this->slowestBatch > $this->maxSeconds ) {
			return sprintf( 'the run has used %d of its %d seconds', $elapsed, $this->maxSeconds );
		}
		$usedMb = intdiv( memory_get_usage( true ), 1024 * 1024 );
		if ( $usedMb > self::MEMORY_LIMIT_MB ) {
			return "this process uses $usedMb MB of memory";
		}
		$availableMb = $this->availableMemoryMb();
		if ( $availableMb !== null && $availableMb < $this->minFreeMb ) {
			return "the host has only $availableMb MB of memory available";
		}
		return null;
	}

	/**
	 * @return int|null MemAvailable of the host, plus the memory a virtual machine's balloon
	 *  hands back when the guest runs short. Null where /proc/meminfo does not exist
	 */
	private function availableMemoryMb(): ?int {
		$meminfo = is_readable( '/proc/meminfo' ) ? file_get_contents( '/proc/meminfo' ) : false;
		if ( $meminfo === false || !preg_match( '/^MemAvailable:\s+(\d+) kB/m', $meminfo, $match ) ) {
			return null;
		}
		$availableKb = (int)$match[1];
		if ( preg_match( '/^Balloon:\s+(\d+) kB/m', $meminfo, $balloon ) && self::balloonDeflatesOnOom() ) {
			$availableKb += (int)$balloon[1];
		}
		return intdiv( $availableKb, 1024 );
	}

	/**
	 * Some hypervisors keep most of a VM's memory in the balloon and return it on demand, so
	 * MemAvailable stays near zero although the memory is there.
	 */
	private static function balloonDeflatesOnOom(): bool {
		$featureFiles = glob( '/sys/bus/virtio/drivers/virtio_balloon/virtio*/features' ) ?: [];
		foreach ( $featureFiles as $file ) {
			$features = file_get_contents( $file );
			// One character per feature bit. Bit 2 is VIRTIO_BALLOON_F_DEFLATE_ON_OOM.
			if ( is_string( $features ) && substr( $features, 2, 1 ) === '1' ) {
				return true;
			}
		}
		return false;
	}

	private function wait( array $task ): void {
		$this->client->waitForTask( $task, self::TASK_TIMEOUT );
	}

	private function saveRun(): void {
		$this->state['lastSync'] = time();
		if ( $this->state['failedSchema'] === null ) {
			$this->state['lastError'] = null;
		}
		$this->indexState->save( $this->state );
	}

	private function recordError( string $error ): void {
		try {
			$state = $this->state ?? $this->indexState->get();
			$state['lastError'] = $error;
			$this->indexState->save( $state );
		} catch ( Exception $e ) {
			// Meilisearch is often the cause; the error is printed either way.
		}
	}

	private function printStatus(): void {
		$this->indexState->invalidate();
		$state = $this->indexState->get();
		$building = $state['building'];
		$lines = [
			'Index prefix: ' . $this->indexNames->prefix(),
			'Ready: ' . ( $state['ready'] ? 'yes' : 'no' ),
			'Active schema: ' . ( $state['schema'] ?? 'none' ) . ', expected ' . $this->schema->hash(),
			'Build: ' . ( $building
				? sprintf( '%d of about %d pages (schema %s, cursor %d, started %s)', $building['done'],
					$building['total'], $building['schema'], $building['cursor'],
					self::formatTime( $building['started'] ) )
				: 'none' ),
			'Last sync: ' . self::formatTime( $state['lastSync'] ),
			'Last reconcile: ' . self::formatTime( $state['lastReconcile'] ),
			'Last error: ' . ( $state['lastError'] ?? 'none' ),
		];
		$this->output( implode( "\n", $lines ) . "\n" );
	}

	private static function formatTime( ?int $timestamp ): string {
		return $timestamp === null ? 'never' : gmdate( 'Y-m-d H:i:s', $timestamp ) . ' UTC';
	}
}

// @codeCoverageIgnoreStart
$maintClass = Sync::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
