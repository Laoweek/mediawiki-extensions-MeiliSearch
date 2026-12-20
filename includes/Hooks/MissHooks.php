<?php

namespace MediaWiki\Extension\MeiliSearch\Hooks;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MeiliSearch\Misses\MissRecorder;
use MediaWiki\Search\ISearchResultSet;
use MediaWiki\Specials\Hook\SpecialSearchNogomatchHook;
use MediaWiki\Specials\Hook\SpecialSearchResultsHook;

/**
 * Records readers' searches on Special:Search that found nothing.
 */
class MissHooks implements SpecialSearchNogomatchHook, SpecialSearchResultsHook {
	/** User agents of search engine crawlers, which follow links to search results */
	private const CRAWLER_AGENT = '/bot|crawl|spider|slurp/i';

	public function __construct(
		private readonly MissRecorder $missRecorder
	) {
	}

	/** @inheritDoc */
	public function onSpecialSearchNogomatch( &$title ) {
		if ( $this->isReader() ) {
			$this->missRecorder->record( $title->getFullText(), MissRecorder::KIND_GO );
		}
	}

	/** @inheritDoc */
	public function onSpecialSearchResults( $term, &$titleMatches, &$textMatches ) {
		// No text result set means the search failed, which is not a gap in the content
		if ( !$textMatches || ( $titleMatches && $titleMatches->numRows() > 0 ) ) {
			return;
		}
		if ( $this->foundNothing( $textMatches ) && $this->isReader() ) {
			$this->missRecorder->record( $term, MissRecorder::KIND_ZERO );
		}
	}

	private function foundNothing( ISearchResultSet $textMatches ): bool {
		// A rewritten query shows the results of a suggestion: the reader's own text found nothing
		if ( $textMatches->hasRewrittenQuery() ) {
			return true;
		}
		// The total also covers pages past the end of the results, which are not misses
		return ( $textMatches->getTotalHits() ?? $textMatches->numRows() ) === 0;
	}

	/**
	 * Bot accounts and crawlers are not readers.
	 */
	private function isReader(): bool {
		$context = RequestContext::getMain();
		if ( $context->getUser()->isBot() ) {
			return false;
		}
		$agent = $context->getRequest()->getHeader( 'User-Agent' );
		return !is_string( $agent ) || !preg_match( self::CRAWLER_AGENT, $agent );
	}
}
