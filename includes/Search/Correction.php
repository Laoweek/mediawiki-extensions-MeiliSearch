<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\Schema;

/**
 * Corrects the misspelled words of a query with the words Meilisearch matched them to, for
 * "Did you mean" when the results were found only through typo tolerance.
 */
final class Correction {

	/**
	 * @param string $text Query text without keywords
	 * @param string[] $formatted Highlighted texts of the best results, with Highlight markers
	 * @return string|null The text with each misspelled word replaced by the closest matched word,
	 *  or null when no word needed a correction
	 */
	public static function correct( string $text, array $formatted ): ?string {
		if ( preg_match( QueryParser::PHRASE_OR_EXCLUSION, $text ) ) {
			return null;
		}
		$matched = self::matchedWords( $formatted );
		$changed = false;
		$parts = preg_split( '/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $word ) {
			$lower = mb_strtolower( $word );
			// Whitespace, words that matched as typed, and words with digits or punctuation stay.
			if ( isset( $matched[$lower] ) || !preg_match( '/^\p{L}+$/u', $word ) ) {
				continue;
			}
			$correction = self::closest( $lower, array_keys( $matched ) );
			if ( $correction !== null ) {
				$parts[$i] = $word === $lower ? $correction : $matched[$correction];
				$changed = true;
			}
		}
		return $changed ? implode( '', $parts ) : null;
	}

	/**
	 * Meilisearch marks only the typed part of a word that the last query word matched as a
	 * prefix, so a mark that ends inside a word stands for the whole word.
	 *
	 * @param string[] $formatted
	 * @return array<string,string> Each word with a match mark, in lower case, to its form in the text
	 */
	private static function matchedWords( array $formatted ): array {
		$matched = [];
		foreach ( $formatted as $string ) {
			preg_match_all( '/\x{E000}(.*?)\x{E001}([\p{L}\p{N}]*)/su', $string, $matches, PREG_SET_ORDER );
			foreach ( $matches as [ , $fragment, $restOfWord ] ) {
				$words = preg_split( '/[^\p{L}\p{N}]+/u', $fragment . $restOfWord, -1, PREG_SPLIT_NO_EMPTY );
				foreach ( $words as $word ) {
					$matched[mb_strtolower( $word )] ??= $word;
				}
			}
		}
		return $matched;
	}

	/**
	 * @param string $word A query word in lower case that matched nothing as typed
	 * @param array<int|string> $candidates Matched words in lower case
	 * @return string|null The candidate within the typos Meilisearch allows for the word, null when
	 *  there is none or the word is the start of a candidate, which Meilisearch matches as a prefix
	 */
	private static function closest( string $word, array $candidates ): ?string {
		// Allows the typos the indexes allow.
		$lengths = Schema::TYPO_TOLERANCE['minWordSizeForTypos'];
		$length = mb_strlen( $word );
		$allowed = $length >= $lengths['twoTypos'] ? 2 : ( $length >= $lengths['oneTypo'] ? 1 : 0 );
		$best = null;
		$bestDistance = $allowed + 1;
		foreach ( $candidates as $candidate ) {
			$candidate = (string)$candidate;
			if ( str_starts_with( $candidate, $word ) ) {
				return null;
			}
			$distance = self::distance( $word, $candidate );
			if ( $distance < $bestDistance ) {
				$best = $candidate;
				$bestDistance = $distance;
			}
		}
		return $best;
	}

	/**
	 * Edit distance in characters, where swapping two neighbours counts as one edit, as in
	 * Meilisearch's typo tolerance.
	 */
	private static function distance( string $a, string $b ): int {
		$a = mb_str_split( $a );
		$b = mb_str_split( $b );
		$rows = [];
		for ( $i = 0; $i <= count( $a ); $i++ ) {
			$rows[$i][0] = $i;
		}
		for ( $j = 0; $j <= count( $b ); $j++ ) {
			$rows[0][$j] = $j;
		}
		for ( $i = 1; $i <= count( $a ); $i++ ) {
			for ( $j = 1; $j <= count( $b ); $j++ ) {
				$cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
				$rows[$i][$j] = min( $rows[$i - 1][$j] + 1, $rows[$i][$j - 1] + 1, $rows[$i - 1][$j - 1] + $cost );
				if ( $i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1] ) {
					$rows[$i][$j] = min( $rows[$i][$j], $rows[$i - 2][$j - 2] + 1 );
				}
			}
		}
		return $rows[count( $a )][count( $b )];
	}
}
