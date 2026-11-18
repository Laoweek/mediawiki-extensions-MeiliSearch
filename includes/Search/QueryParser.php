<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * Parses the search keywords this extension supports, in the CirrusSearch syntax: `intitle:x`,
 * the repeatable filters `incategory:x`, `hastemplate:x`, `linksto:x`, `subpageof:x`,
 * `inlanguage:x` and `contentmodel:x`, and a trailing `prefix:x`. Values may be quoted, and a
 * `-` negates the filters other than `subpageof:`. Phrases in quotes and other `-word`
 * exclusions are Meilisearch syntax and stay in the text.
 */
class QueryParser {
	private const PREFIX = '/(?<!\S)prefix:(.*)$/isu';
	private const KEYWORD =
		'/(?<!\S)(-?)(intitle|incategory|hastemplate|linksto|subpageof|inlanguage|contentmodel):("[^"]*"|\S+)/iu';
	private const NEGATABLE = [ 'incategory', 'hastemplate', 'linksto', 'inlanguage', 'contentmodel' ];
	public const PHRASE_OR_EXCLUSION = '/"|(?<!\S)-\S/u';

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
		$filters = [];
		$filterKeywords = [];
		$text = preg_replace_callback(
			self::KEYWORD,
			static function ( array $match ) use ( &$inTitle, &$filters, &$filterKeywords ): string {
				[ $typed, $minus, $keyword, $value ] = $match;
				$keyword = strtolower( $keyword );
				$negated = $minus === '-';
				if ( $negated && !in_array( $keyword, self::NEGATABLE, true ) ) {
					return $typed;
				}
				if ( $keyword === 'intitle' ) {
					$inTitle = true;
					return $value;
				}
				$value = trim( $value, '"' );
				if ( $value !== '' ) {
					$filters[] = [ 'keyword' => $keyword, 'value' => $value, 'negated' => $negated ];
					$filterKeywords[] = $typed;
				}
				return '';
			},
			$query
		);
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );

		$hasSyntax = $prefix !== null || $inTitle || $filters
			|| preg_match( self::PHRASE_OR_EXCLUSION, $text ) === 1;

		return new ParsedQuery(
			$text,
			$inTitle,
			$filters,
			$prefix,
			array_merge( $filterKeywords, $prefixKeyword ),
			$hasSyntax
		);
	}
}
