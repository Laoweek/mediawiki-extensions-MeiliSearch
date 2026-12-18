<?php

namespace MediaWiki\Extension\MeiliSearch\Job;

use MediaWiki\Extension\MeiliSearch\Indexer;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;

/**
 * Renders one page and writes its documents, or removes them when the page is gone or a redirect.
 * Used when the documents cannot be built from an output that is already rendered.
 */
class UpdateJob extends Job {
	private const TYPE = 'meiliSearchUpdate';

	public function __construct(
		array $params,
		private readonly Indexer $indexer
	) {
		parent::__construct( self::TYPE, $params );
		$this->removeDuplicates = true;
	}

	public static function newSpec( int $pageId ): JobSpecification {
		return new JobSpecification( self::TYPE, [ 'pageId' => $pageId ], [ 'removeDuplicates' => true ] );
	}

	public function run() {
		$pageId = (int)$this->params['pageId'];
		if ( $this->indexer->index( [ $pageId ] ) ) {
			$this->setLastError( "Could not build the search documents of page $pageId" );
			return false;
		}
		return true;
	}
}
