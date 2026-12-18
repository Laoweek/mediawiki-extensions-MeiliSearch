<?php

namespace MediaWiki\Extension\MeiliSearch\Job;

use Exception;
use MediaWiki\Extension\MeiliSearch\Sync\Syncer;
use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

/**
 * Runs one short slice of Sync, so a wiki needs no cron entry for it. SyncTrigger queues it when
 * work is due. A slice never sleeps: when a step must wait for the servers' caches, the slice
 * ends and SyncTrigger queues the next one once the wait is over. A slice that used up its time
 * with work left queues the next one itself.
 */
class SyncJob extends Job implements GenericParameterJob {
	/** Short enough for a job runner in a web request */
	private const MAX_SECONDS = 20;
	private const MIN_FREE_MB = 400;

	public function __construct( array $params ) {
		parent::__construct( 'meiliSearchSync', $params );
		// Without parameters every Sync job is a duplicate of the others, so at most one waits.
		$this->removeDuplicates = true;
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	public static function newSpec(): self {
		return new self( [] );
	}

	/**
	 * A failed slice is not retried: SyncTrigger queues a new one while work is due.
	 *
	 * @return bool
	 */
	public function allowRetries() {
		return false;
	}

	public function run() {
		$services = MediaWikiServices::getInstance();
		if ( !$services->getMainConfig()->get( 'MeiliSearchSyncJobs' ) ) {
			return true;
		}
		$logger = LoggerFactory::getInstance( 'MeiliSearch' );
		/** @var Syncer $syncer */
		$syncer = $services->get( 'MeiliSearch.Syncer' );
		try {
			$continue = $syncer->run( false, self::MAX_SECONDS, self::MIN_FREE_MB, false,
				static function ( string $text ) use ( $logger ) {
					$logger->info( 'Sync job: {progress}', [ 'progress' => rtrim( $text ) ] );
				}
			);
		} catch ( Exception $e ) {
			$this->setLastError( 'Sync failed: ' . $e->getMessage() );
			return false;
		}
		if ( $continue ) {
			$services->getJobQueueGroup()->push( self::newSpec() );
		}
		return true;
	}
}
