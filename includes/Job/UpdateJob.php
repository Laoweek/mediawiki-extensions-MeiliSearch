<?php

namespace MediaWiki\Extension\MeiliSearch\Job;

use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\MediaWikiServices;

/**
 * Renders one page and writes its documents, or removes them when the page is gone or a redirect.
 * Used when the documents cannot be built from an output that is already rendered.
 */
class UpdateJob extends Job implements GenericParameterJob {
	public function __construct( array $params ) {
		parent::__construct( 'meiliSearchUpdate', $params );
		$this->removeDuplicates = true;
	}

	public static function newSpec( int $pageId ): self {
		return new self( [ 'pageId' => $pageId ] );
	}

	public function run() {
		$pageId = (int)$this->params['pageId'];
		$indexer = MediaWikiServices::getInstance()->get( 'MeiliSearch.Indexer' );
		if ( $indexer->index( [ $pageId ] ) ) {
			$this->setLastError( "Could not build the search documents of page $pageId" );
			return false;
		}
		return true;
	}
}
