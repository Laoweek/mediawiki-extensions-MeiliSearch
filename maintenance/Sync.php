<?php

namespace MediaWiki\Extension\MeiliSearch\Maintenance;

use Exception;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\Schema;
use MediaWiki\Extension\MeiliSearch\Sync\Syncer;
use MediaWiki\Maintenance\Maintenance;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Runs Sync\Syncer once with a budget of a few minutes, so it can run from cron every few
 * minutes. Unlike the Sync job, it sleeps through the waits for server caches.
 */
class Sync extends Maintenance {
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
		if ( $this->hasOption( 'status' ) ) {
			$this->printStatus(
				$services->get( 'MeiliSearch.IndexNames' ),
				$services->get( 'MeiliSearch.IndexState' ),
				$services->get( 'MeiliSearch.Schema' )
			);
			return;
		}

		/** @var Syncer $syncer */
		$syncer = $services->get( 'MeiliSearch.Syncer' );
		try {
			$syncer->run(
				$this->hasOption( 'rebuild' ),
				(int)$this->getOption( 'max-seconds', 240 ),
				(int)$this->getOption( 'min-free-mb', 400 ),
				true,
				function ( string $text ) {
					$this->output( $text );
				}
			);
		} catch ( Exception $e ) {
			$this->fatalError( 'Sync failed: ' . $e->getMessage() );
		}
	}

	private function printStatus( IndexNames $indexNames, IndexState $indexState, Schema $schema ): void {
		$indexState->invalidate();
		$state = $indexState->get();
		$building = $state['building'];
		$lines = [
			'Index prefix: ' . $indexNames->prefix(),
			'Ready: ' . ( $state['ready'] ? 'yes' : 'no' ),
			'Active schema: ' . ( $state['schema'] ?? 'none' ) . ', expected ' . $schema->hash(),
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
