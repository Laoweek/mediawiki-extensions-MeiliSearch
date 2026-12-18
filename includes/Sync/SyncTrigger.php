<?php

namespace MediaWiki\Extension\MeiliSearch\Sync;

use MediaWiki\Config\Config;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\Job\SyncJob;
use MediaWiki\Extension\MeiliSearch\Schema;
use MediaWiki\JobQueue\JobQueueGroup;
use Psr\Log\LoggerInterface;
use Throwable;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Queues a Sync job when Sync has work, so a wiki needs no cron entry for it. Searches, edits and
 * the status report call it. Each server checks at most once every CHECK_INTERVAL seconds, after
 * the response is sent, so a check never slows a request, and a failed check is only logged.
 */
class SyncTrigger {
	private const CHECK_INTERVAL = 10;
	/**
	 * Longer than the cron interval the README recommends, so a wiki with cron does not queue
	 * jobs just because time passed.
	 */
	public const SYNC_INTERVAL = 600;
	/** After a Sync error, each server queues a job at most this often */
	private const RETRY_INTERVAL = 300;

	private Config $config;
	private IndexState $indexState;
	private Schema $schema;
	private IndexNames $indexNames;
	private JobQueueGroup $jobQueueGroup;
	private BagOStuff $cache;
	private LoggerInterface $logger;
	/** Without APCu, as in maintenance scripts, the server cache keeps nothing, so this throttles */
	private float $nextCheck = 0.0;

	public function __construct(
		Config $mainConfig,
		IndexState $indexState,
		Schema $schema,
		IndexNames $indexNames,
		JobQueueGroup $jobQueueGroup,
		BagOStuff $localServerCache,
		LoggerInterface $logger
	) {
		$this->config = $mainConfig;
		$this->indexState = $indexState;
		$this->schema = $schema;
		$this->indexNames = $indexNames;
		$this->jobQueueGroup = $jobQueueGroup;
		$this->cache = $localServerCache;
		$this->logger = $logger;
	}

	public function queueIfDue(): void {
		if ( !$this->config->get( 'MeiliSearchSyncJobs' ) || microtime( true ) < $this->nextCheck ) {
			return;
		}
		$this->nextCheck = microtime( true ) + self::CHECK_INTERVAL;
		if ( !$this->cache->add( $this->key( 'check' ), 1, self::CHECK_INTERVAL ) ) {
			return;
		}
		DeferredUpdates::addCallableUpdate( function () {
			try {
				$this->checkNow();
			} catch ( Throwable $e ) {
				$this->logger->warning( 'Could not check whether Sync has work: {message}', [
					'message' => $e->getMessage(),
					'exception' => $e,
				] );
			}
		} );
	}

	private function checkNow(): void {
		if ( $this->dueReason( $this->indexState->get() ) === null ) {
			return;
		}
		// The cached state can be older than the last Sync run, which may have done the work.
		$this->indexState->invalidate();
		$state = $this->indexState->get();
		$reason = $this->dueReason( $state );
		if ( $reason === null ) {
			return;
		}
		if ( $state['lastError'] !== null && !$this->cache->add( $this->key( 'retry' ), 1, self::RETRY_INTERVAL ) ) {
			return;
		}
		$this->jobQueueGroup->push( SyncJob::newSpec() );
		$this->logger->info( 'Queued a Sync job: {reason}', [ 'reason' => $reason ] );
	}

	/**
	 * Mirrors what Sync would do. A step that waits for the servers' caches is due once the
	 * wait is over, so no job runs only to find it must wait.
	 *
	 * @return string|null Why Sync has work, or null when it has none
	 */
	private function dueReason( array $state ): ?string {
		$now = ConvertibleTimestamp::time();
		if ( $state['building'] ) {
			return $now >= Syncer::cachesExpireAt( $state['building']['started'] ) ? 'a build is running' : null;
		}
		if ( $state['swappedAt'] !== null && $now >= Syncer::cachesExpireAt( $state['swappedAt'] ) ) {
			return 'the old indexes of the last swap are left';
		}
		if ( $state['lastSync'] === null ) {
			return 'Sync has never run';
		}
		if ( $now - $state['lastSync'] >= self::SYNC_INTERVAL ) {
			return 'the last Sync run was ' . ( $now - $state['lastSync'] ) . ' seconds ago';
		}
		$hash = $this->schema->hash();
		if ( $state['failedSchema'] === $hash ) {
			return null;
		}
		if ( !$state['ready'] ) {
			return 'there are no complete indexes yet';
		}
		return $state['schema'] !== $hash ? "the schema changed to $hash" : null;
	}

	private function key( string $purpose ): string {
		return $this->cache->makeKey( 'meilisearch-sync', $purpose, $this->indexNames->prefix() );
	}
}
