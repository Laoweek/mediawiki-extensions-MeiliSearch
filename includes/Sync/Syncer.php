<?php

namespace MediaWiki\Extension\MeiliSearch\Sync;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\Document\IncomingLinks;
use MediaWiki\Extension\MeiliSearch\Document\TextExtractor;
use MediaWiki\Extension\MeiliSearch\Indexer;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Misses\MissRecorder;
use MediaWiki\Extension\MeiliSearch\Schema;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Does whatever the indexes need, within a time and memory budget: starts a full build when there
 * are no indexes or their schema is outdated, continues a running build, swaps finished builds in,
 * deletes the old indexes and reconciles the index with the wiki. maintenance/Sync.php runs it
 * from cron, and SyncJob from the job queue.
 *
 * A full build fills <index>_next copies while live edits go to both copies, then swaps both
 * pairs in one task. Every step saves its progress, so a run killed at any point is resumed
 * by the next one. Runs for the same index prefix exclude each other with a named lock.
 */
class Syncer {
	private const BATCH_SIZE = 50;
	/**
	 * Pages whose documents go to Meilisearch in one task during a build. Each task costs time
	 * that grows with the size of the index, so a build sends few large tasks.
	 */
	private const WRITE_BATCH_SIZE = 500;
	/**
	 * Memory that the documents of a write batch may take before they are sent anyway, so long
	 * pages do not exhaust a job runner's memory limit, which can be as low as 128 MB.
	 */
	private const WRITE_BATCH_BYTES = 16 * 1024 * 1024;
	private const MEMORY_LIMIT_MB = 512;
	private const RECONCILE_INTERVAL = 3600;
	private const MISSES_MAX_AGE_DAYS = 90;
	private const TASK_TIMEOUT = 120.0;
	private const ID_PAGE_SIZE = 10000;
	private const DELETE_BATCH_SIZE = 500;
	private const LINK_COUNT_BATCH_SIZE = 1000;
	/** Least seconds between saves of a build's progress, which is saved before a write batch is sent. */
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
	private IConnectionProvider $connectionProvider;
	private Config $config;

	/** @var callable(string):void */
	private $output;
	private bool $rebuild;
	private int $maxSeconds;
	private int $minFreeMb;
	private bool $maySleep;
	private float $startTime;
	private float $slowestBatch;
	private int $processLimitMb;
	private bool $shortOfMemory;
	private ?array $state;

	public function __construct(
		Client $client,
		IndexNames $indexNames,
		IndexState $indexState,
		Schema $schema,
		Indexer $indexer,
		IncomingLinks $incomingLinks,
		MissRecorder $missRecorder,
		IConnectionProvider $connectionProvider,
		Config $mainConfig
	) {
		$this->client = $client;
		$this->indexNames = $indexNames;
		$this->indexState = $indexState;
		$this->schema = $schema;
		$this->indexer = $indexer;
		$this->incomingLinks = $incomingLinks;
		$this->missRecorder = $missRecorder;
		$this->connectionProvider = $connectionProvider;
		$this->config = $mainConfig;
	}

	/**
	 * When servers see a state saved at a given time: they cache it for IndexState::CACHE_TTL seconds.
	 */
	public static function cachesExpireAt( int $changedAt ): int {
		return $changedAt + IndexState::CACHE_TTL + 1;
	}

	/**
	 * @param bool $rebuild Start a new full build even when the schema has not changed
	 * @param int $maxSeconds Start no new batch after this many seconds
	 * @param int $minFreeMb Start no new batch while the host has less memory available than this
	 * @param bool $maySleep Sleep until the servers' caches expire when a step needs that. Otherwise
	 *  the run stops before that step and a run after that time continues
	 * @param callable(string):void $output Receives the progress, one line with its newline at a time
	 * @return bool Whether work is left that a new run can continue right away. False when the run
	 *  finished, waits for server caches or memory, or found another run holding the lock
	 * @throws Exception When a step fails, after the error is stored as the last error
	 */
	public function run( bool $rebuild, int $maxSeconds, int $minFreeMb, bool $maySleep, callable $output ): bool {
		$this->rebuild = $rebuild;
		$this->maxSeconds = $maxSeconds;
		$this->minFreeMb = $minFreeMb;
		$this->maySleep = $maySleep;
		$this->output = $output;
		$this->startTime = microtime( true );
		$this->slowestBatch = 0.0;
		$this->processLimitMb = self::processLimitMb();
		$this->shortOfMemory = false;
		$this->state = null;

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$lockName = 'meilisearch-sync-' . $this->indexNames->prefix();
		if ( !$dbw->lock( $lockName, __METHOD__, 0 ) ) {
			$this->output( "Another sync of this wiki is running, so this one exits.\n" );
			return false;
		}
		try {
			return $this->sync();
		} catch ( Exception $e ) {
			$this->recordError( $e->getMessage() );
			throw $e;
		} finally {
			$dbw->unlock( $lockName, __METHOD__ );
		}
	}

	private function sync(): bool {
		$this->ensureIndex( $this->indexNames->meta(), null );
		$this->missRecorder->ensureIndex();
		$this->indexState->invalidate();
		$this->state = $this->indexState->get();
		// Every page would fail to build, so no build starts.
		TextExtractor::checkSelectors( $this->config->get( 'MeiliSearchExcludeSelectors' ) );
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
		} elseif ( $building && $this->rebuild ) {
			$this->output( "The running build starts over, as --rebuild asks.\n" );
			$this->startBuild( $hash );
		} elseif ( !$building ) {
			$reason = $this->buildReason( $hash );
			if ( $reason !== null ) {
				$this->output( "$reason, so a full build starts.\n" );
				$this->startBuild( $hash );
			} elseif ( $this->state['swappedAt'] === null ) {
				$this->cleanUp();
			}
		}

		if ( $this->state['building'] ) {
			if ( !$this->waitForCaches( $this->state['building']['started'],
				'so every server also writes edits to the new indexes' )
			) {
				$this->saveRun();
				return false;
			}
			if ( !$this->build() ) {
				$this->saveRun();
				return !$this->shortOfMemory;
			}
			if ( $this->buildFailed() ) {
				$this->abandonBuild();
				$this->saveRun();
				return false;
			}
			$this->finishBuild();
		}
		$this->deleteOldIndexes();
		$reconciled = $this->reconcile();
		$this->missRecorder->prune( self::MISSES_MAX_AGE_DAYS );
		$this->saveRun();
		return !$reconciled && !$this->shortOfMemory;
	}

	private function buildReason( string $hash ): ?string {
		if ( $this->rebuild ) {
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
	 * because live edits go to both and the swap needs both. Old indexes that a swap left under
	 * the _next names are replaced.
	 */
	private function startBuild( string $hash ): void {
		foreach ( $this->settingsByIndex() as $index => $settings ) {
			$this->ensureIndex( $index, $settings );
			$this->resetIndex( $this->indexNames->next( $index ), $settings );
		}
		$nextPages = $this->client->getIndex( $this->indexNames->next( $this->indexNames->pages() ) );

		$total = (int)$this->connectionProvider->getReplicaDatabase()->newSelectQueryBuilder()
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
		$this->state['swappedAt'] = null;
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
		$targets = [
			'pages' => [ $this->indexNames->next( $this->indexNames->pages() ) ],
			'sections' => [ $this->indexNames->next( $this->indexNames->sections() ) ],
		];
		$cursor = $this->state['building']['cursor'];
		$unsent = null;
		$pending = null;
		$savedAt = microtime( true );
		$memoryAfterSend = memory_get_usage();
		$dbr = $this->connectionProvider->getReplicaDatabase();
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

	/**
	 * Swaps the built indexes in. The old indexes keep the _next names until deleteOldIndexes().
	 */
	private function finishBuild(): void {
		$pairs = [];
		foreach ( array_keys( $this->settingsByIndex() ) as $index ) {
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
		$this->state['swappedAt'] = time();
		// Edits that raced with the build are caught by comparing revision timestamps.
		$this->state['lastReconcile'] = null;
		$this->state['reconcileCursor'] = null;
		$this->indexState->save( $this->state );
		$this->output( "Swapped in the new indexes with schema $schema.\n" );
	}

	/**
	 * Deletes the indexes that the last swap replaced, once no server writes to them any more,
	 * and queues the compaction of the active ones.
	 */
	private function deleteOldIndexes(): void {
		$swappedAt = $this->state['swappedAt'];
		if ( $swappedAt === null
			|| !$this->waitForCaches( $swappedAt, 'so no server writes to the old indexes any more' )
		) {
			return;
		}
		foreach ( array_keys( $this->settingsByIndex() ) as $active ) {
			$next = $this->indexNames->next( $active );
			if ( $this->client->indexExists( $next ) ) {
				$this->wait( $this->client->deleteIndex( $next ) );
				$this->output( "Deleted the old index, now named $next.\n" );
			}
			$this->client->compact( $active );
			$this->output( "Queued the compaction of $active.\n" );
		}
		$this->state['swappedAt'] = null;
		$this->indexState->save( $this->state );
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
	 *
	 * @return bool False when the budget left part of the reconcile to the next run
	 */
	private function reconcile(): bool {
		if ( !$this->state['ready'] || $this->state['building'] ) {
			return true;
		}
		$last = $this->state['lastReconcile'];
		if ( $last !== null && time() - $last < self::RECONCILE_INTERVAL ) {
			return true;
		}
		$stopReason = $this->stopReason();
		if ( $stopReason !== null ) {
			$this->output( "The reconcile waits for the next run: $stopReason.\n" );
			return false;
		}

		[ $touched, $linkCounts ] = $this->indexedFields();
		$missing = [];
		$outdated = [];
		$relinked = [];
		$dbr = $this->connectionProvider->getReplicaDatabase();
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

		// A pass that a run paused goes on after the last page that run got to, so pages that
		// fail every time cannot keep it from finishing.
		$cursor = $this->state['reconcileCursor'] ?? 0;
		$stale = array_merge( $missing, $outdated );
		sort( $stale );
		$stale = array_values( array_filter( $stale, static fn ( int $pageId ) => $pageId > $cursor ) );
		$done = 0;
		foreach ( array_chunk( $stale, self::BATCH_SIZE ) as $chunk ) {
			// The first batch ignores the time budget, so a run whose comparison used up the
			// budget still makes progress instead of repeating the comparison every run.
			$stopReason = $done === 0 ? $this->memoryStopReason() : $this->stopReason();
			if ( $stopReason !== null ) {
				$this->state['reconcileCursor'] = $cursor ?: null;
				$this->output( "The reconcile pauses after $done of " . count( $stale ) . " pages: $stopReason. " .
					"The next run continues it.\n" );
				return false;
			}
			$batchStart = microtime( true );
			$failed = $this->indexer->indexInto( $chunk, $targets, self::TASK_TIMEOUT );
			$this->slowestBatch = max( $this->slowestBatch, microtime( true ) - $batchStart );
			$done += count( $chunk );
			$cursor = end( $chunk );
			$this->output( "Indexed $done of " . count( $stale ) . ' missing or outdated pages.' .
				( $failed ? ' Could not index pages ' . implode( ', ', $failed ) . ', see the MeiliSearch log.' : '' ) .
				"\n" );
		}

		$this->state['lastReconcile'] = time();
		$this->state['reconcileCursor'] = null;
		$this->output( sprintf(
			"Reconciled the index with the wiki: %d missing, %d outdated, %d removed, %d new link counts.\n",
			count( $missing ), count( $outdated ), count( $extra ), count( $relinked ) ) );
		return true;
	}

	/**
	 * @param array<int,array{0:int,1:string}> $pages Namespace and DB key of up-to-date pages, by page ID
	 * @param array<int,int> $linkCounts Link counts the pages index holds, by page ID
	 * @return array[] Partial updates of the documents whose link count changed
	 */
	private function changedLinkCounts( array $pages, array $linkCounts ): array {
		$changed = [];
		$dbr = $this->connectionProvider->getReplicaDatabase();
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
	 * Waits until every server has seen a state change, unless this run may not sleep.
	 *
	 * @return bool Whether the step that needs the wait can go on in this run
	 */
	private function waitForCaches( int $changedAt, string $why ): bool {
		$seconds = self::cachesExpireAt( $changedAt ) - time();
		if ( $seconds <= 0 ) {
			return true;
		}
		if ( !$this->maySleep ) {
			$this->output( "The next step waits $seconds seconds $why. A later run continues.\n" );
			return false;
		}
		$this->output( "Waiting $seconds seconds $why.\n" );
		sleep( $seconds );
		return true;
	}

	/**
	 * @return string|null Why no new batch should start, or null to go on
	 */
	private function stopReason(): ?string {
		$elapsed = microtime( true ) - $this->startTime;
		if ( $elapsed + $this->slowestBatch > $this->maxSeconds ) {
			return sprintf( 'the run has used %d of its %d seconds', $elapsed, $this->maxSeconds );
		}
		return $this->memoryStopReason();
	}

	private function memoryStopReason(): ?string {
		$usedMb = intdiv( memory_get_usage( true ), 1024 * 1024 );
		if ( $usedMb > $this->processLimitMb ) {
			$this->shortOfMemory = true;
			return "this process uses $usedMb MB of memory";
		}
		$availableMb = $this->availableMemoryMb();
		if ( $availableMb !== null && $availableMb < $this->minFreeMb ) {
			$this->shortOfMemory = true;
			return "the host has only $availableMb MB of memory available";
		}
		return null;
	}

	/**
	 * @return int Memory this process may use before it starts no new batch: 512 MB, or three
	 *  quarters of PHP's memory_limit when that is lower, as in web requests that run jobs
	 */
	private static function processLimitMb(): int {
		$phpLimit = wfShorthandToInteger( ini_get( 'memory_limit' ) );
		if ( $phpLimit <= 0 ) {
			return self::MEMORY_LIMIT_MB;
		}
		return min( self::MEMORY_LIMIT_MB, intdiv( $phpLimit, 4 * 1024 * 1024 ) * 3 );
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

	private function output( string $text ): void {
		( $this->output )( $text );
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
			// Meilisearch is often the cause; the caller reports the error either way.
		}
	}
}
