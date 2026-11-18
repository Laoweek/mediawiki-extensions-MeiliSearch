<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * A full text query split into the text Meilisearch searches for and the keywords that
 * restrict where it searches.
 */
class ParsedQuery {
	/**
	 * @param string $text Query text for Meilisearch, with phrases and `-word` exclusions kept
	 * @param bool $inTitle Whether `intitle:` restricts the search to page names
	 * @param array[] $filters Filter keywords in the order typed, each an array with `keyword`
	 *  in lower case, such as `incategory`, `value` as typed without quotes, and `negated`
	 * @param string|null $prefix Title prefix from a trailing `prefix:`, as typed
	 * @param string[] $filterKeywords The filter keywords and `prefix:` as typed, prefix last
	 * @param bool $hasSyntax Whether the query used keywords, phrases or exclusions
	 */
	public function __construct(
		public readonly string $text,
		public readonly bool $inTitle,
		public readonly array $filters,
		public readonly ?string $prefix,
		public readonly array $filterKeywords,
		public readonly bool $hasSyntax
	) {
	}
}
