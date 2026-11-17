<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * Parses the search keywords this extension supports: `intitle:x`, `incategory:x`
 * (repeatable) and a trailing `prefix:x`, in the CirrusSearch syntax. Values may be quoted.
 * Phrases in quotes and `-word` exclusions are Meilisearch syntax and stay in the text.
 */
class QueryParser {
	private const PREFIX = '/(?<!\S)prefix:(.*)$/isu';
	private const KEYWORD = '/(?<!\S)(intitle|incategory):("[^"]*"|\S+)/iu';
	private const PHRASE_OR_EXCLUSION = '/"|(?<!\S)-\S/u';

	public function parse( string $query ): ParsedQuery {
		$prefix = null;
		$prefixKeyword = [];
		if ( preg_match( self::PREFIX, $query, $match, PREG_OFFSET_CAPTURE ) ) {
			$value = trim( $match[1][0] );
			if ( $value !== '' ) {
				$prefix = $value;
				$prefixKeyword[] = trim( $match[0][0] );
				$query = substr( $query, 0, $match[0][1] );
			}
		}

		$inTitle = false;
		$categories = [];
		$categoryKeywords = [];
		$text = preg_replace_callback(
			self::KEYWORD,
			static function ( array $match ) use ( &$inTitle, &$categories, &$categoryKeywords ): string {
				if ( strtolower( $match[1] ) === 'intitle' ) {
					$inTitle = true;
					return $match[2];
				}
				$category = trim( $match[2], '"' );
				if ( $category !== '' ) {
					$categories[] = $category;
					$categoryKeywords[] = $match[0];
				}
				return '';
			},
			$query
		);
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );

		$hasSyntax = $prefix !== null || $inTitle || $categories
			|| preg_match( self::PHRASE_OR_EXCLUSION, $text ) === 1;

		return new ParsedQuery(
			$text,
			$inTitle,
			$categories,
			$prefix,
			array_merge( $categoryKeywords, $prefixKeyword ),
			$hasSyntax
		);
	}
}
