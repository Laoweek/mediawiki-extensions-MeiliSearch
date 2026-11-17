<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use HtmlArmor;
use SearchResultSet as CoreSearchResultSet;

/**
 * Full text results with Meilisearch's total, and the "Did you mean" suggestion or the
 * rewritten query when the original query found nothing.
 */
class SearchResultSet extends CoreSearchResultSet {
	private int $totalHits;
	private bool $approximateTotal;
	private ?string $suggestion = null;
	private ?string $rewrittenQuery = null;

	/**
	 * @param SearchResult[] $results
	 * @param int $totalHits
	 * @param bool $hasMoreResults
	 * @param bool $containedSyntax
	 * @param bool $approximateTotal Whether the total is Meilisearch's estimate
	 */
	public function __construct(
		array $results, int $totalHits, bool $hasMoreResults, bool $containedSyntax, bool $approximateTotal
	) {
		parent::__construct( $containedSyntax, $hasMoreResults );
		$this->results = $results;
		$this->totalHits = $totalHits;
		$this->approximateTotal = $approximateTotal;
		foreach ( $results as $result ) {
			$this->augmentResult( $result );
		}
	}

	public function getTotalHits() {
		return $this->totalHits;
	}

	/**
	 * Read by MediaWiki 1.44 and later.
	 */
	public function isApproximateTotalHits(): bool {
		return $this->approximateTotal;
	}

	public function setSuggestion( string $query ): void {
		$this->suggestion = $query;
	}

	public function hasSuggestion() {
		return $this->suggestion !== null;
	}

	public function getSuggestionQuery() {
		return $this->suggestion;
	}

	public function getSuggestionSnippet() {
		return $this->suggestion === null ? '' : new HtmlArmor( htmlspecialchars( $this->suggestion ) );
	}

	public function setRewrittenQuery( string $query ): void {
		$this->rewrittenQuery = $query;
	}

	public function hasRewrittenQuery() {
		return $this->rewrittenQuery !== null;
	}

	public function getQueryAfterRewrite() {
		return $this->rewrittenQuery;
	}

	public function getQueryAfterRewriteSnippet() {
		return $this->rewrittenQuery === null ? null : new HtmlArmor( htmlspecialchars( $this->rewrittenQuery ) );
	}
}
