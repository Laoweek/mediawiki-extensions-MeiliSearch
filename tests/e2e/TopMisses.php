<?php

namespace MediaWiki\Extension\MeiliSearch\Tests\E2E;

use MediaWiki\Maintenance\Maintenance;

/**
 * Prints the searches that found nothing in the last 7 days as JSON, for run.sh.
 * Run it with maintenance/run.php and the absolute path of this file.
 */
class TopMisses extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'MeiliSearch' );
	}

	public function execute() {
		$recorder = $this->getServiceContainer()->getService( 'MeiliSearch.MissRecorder' );
		$misses = $recorder->top( 7, 1, 100 );
		$this->output( json_encode( $misses, JSON_UNESCAPED_UNICODE ) . "\n" );
	}
}

return TopMisses::class;
