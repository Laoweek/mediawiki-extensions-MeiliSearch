<?php

namespace MediaWiki\Extension\MeiliSearch\Job;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Sync\Syncer;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Logger\LoggerFactory;

/**
 * Runs one short slice of Sync, so a wiki needs no cron entry for it. SyncTrigger queues it when
 * work is due. A slice never sleeps: when a step must wait for the servers' caches, the slice
 * ends and SyncTrigger queues the next one once the wait is over. A slice that used up its time
 * with work left queues the next one itself.
 */
class SyncJob extends Job {
	private const TYPE = 'meiliSearchSync';
	/** Short enough for a job runner in a web request */
	private const MAX_SECONDS = 20;
	private const MIN_FREE_MB = 400;

	public function __construct(
		array $params,
		private readonly Config $config,
		private readonly Syncer $syncer,
		private readonly JobQueueGroup $jobQueueGroup
	) {
		parent::__construct( self::TYPE, $params );
		$this->removeDuplicates = true;
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	public static function newSpec(): JobSpecification {
		// Without parameters every Sync job is a duplicate of the others, so at most one waits.
		return new JobSpecification( self::TYPE, [], [ 'removeDuplicates' => true ] );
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
		if ( !$this->config->get( 'MeiliSearchSyncJobs' ) ) {
			return true;
		}
		$logger = LoggerFactory::getInstance( 'MeiliSearch' );
		try {
			$continue = $this->syncer->run( false, self::MAX_SECONDS, self::MIN_FREE_MB, false,
				static function ( string $text ) use ( $logger ) {
					$logger->info( 'Sync job: {progress}', [ 'progress' => rtrim( $text ) ] );
				}
			);
		} catch ( Exception $e ) {
			$this->setLastError( 'Sync failed: ' . $e->getMessage() );
			return false;
		}
		if ( $continue ) {
			$this->jobQueueGroup->push( self::newSpec() );
		}
		return true;
	}
}
