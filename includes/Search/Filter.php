<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * Builds Meilisearch filter expressions from values that may come from user input.
 */
final class Filter {
	public static function equals( string $attribute, string $value ): string {
		return $attribute . ' = ' . self::quote( $value );
	}

	public static function startsWith( string $attribute, string $value ): string {
		return $attribute . ' STARTS WITH ' . self::quote( $value );
	}

	/**
	 * @param string $attribute
	 * @param int[] $values An empty list matches nothing
	 * @return string
	 */
	public static function in( string $attribute, array $values ): string {
		return $attribute . ' IN [' . implode( ', ', array_map( 'intval', $values ) ) . ']';
	}

	private static function quote( string $value ): string {
		return '"' . addcslashes( $value, '"\\' ) . '"';
	}
}
