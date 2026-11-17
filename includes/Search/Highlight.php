<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * Meilisearch highlight markers and the decisions made from them.
 *
 * Private-use characters mark matches so that the text can be HTML-escaped first and the
 * markers turned into markup afterwards.
 */
final class Highlight {
	public const START = "\u{E000}";
	public const END = "\u{E001}";

	public const PARAMETERS = [
		'highlightPreTag' => self::START,
		'highlightPostTag' => self::END,
	];

	/**
	 * Escaped HTML with matches wrapped the way Special:Search styles them.
	 */
	public static function html( string $formatted ): string {
		$collapsed = trim( preg_replace( '/\s+/u', ' ', $formatted ) );
		return strtr( htmlspecialchars( $collapsed ), [
			self::START => '<span class="searchmatch">',
			self::END => '</span>',
		] );
	}

	public static function strip( string $formatted ): string {
		return strtr( $formatted, [ self::START => '', self::END => '' ] );
	}

	/**
	 * Number of characters inside match markers.
	 */
	public static function matchedLength( string $formatted ): int {
		preg_match_all( '/\x{E000}(.*?)\x{E001}/su', $formatted, $matches );
		return mb_strlen( implode( '', $matches[1] ) );
	}

	/**
	 * The highlighted redirect that matched more of the query than the page's own title and
	 * display title, or null when the page's own names matched at least as well.
	 *
	 * @param array $formatted `_formatted` of a pages index hit
	 * @return string|null The redirect with its match markers
	 */
	public static function bestRedirect( array $formatted ): ?string {
		$bestLength = max(
			self::matchedLength( (string)( $formatted['title'] ?? '' ) ),
			self::matchedLength( (string)( $formatted['display_title'] ?? '' ) )
		);
		$best = null;
		foreach ( $formatted['redirects'] ?? [] as $redirect ) {
			$length = self::matchedLength( (string)$redirect );
			if ( $length > $bestLength ) {
				$best = (string)$redirect;
				$bestLength = $length;
			}
		}
		return $best;
	}
}
