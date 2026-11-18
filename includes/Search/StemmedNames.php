<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

/**
 * Pages whose names hold the query's words in another form, such as "Overdose" for
 * "overdosing", found by a second query on the Snowball stems of the names. That query needs
 * every stem, without typos (Schema) and without completing the last one, because a short stem
 * such as "gild" is one typo from "gold" and the start of many other words.
 *
 * Both queries rank by the index's rules. Their lists are merged without reordering either:
 * the next stemmed match goes before the next main match when its ranking score, times WEIGHT,
 * is higher. So a word as written beats another form of it, and a title in another form beats
 * a page that has the query's words only in its text.
 */
final class StemmedNames {
	/** The searchable attribute that holds the stems of the title, display title and redirects. */
	public const ATTRIBUTE = 'name_stems';

	/** Chosen on the benchmark: lower weights add fewer matches, higher ones displace good ones. */
	public const WEIGHT = 0.7;

	/**
	 * @param array $query The main search's parameters, without paging
	 * @param string[] $stems The stems of the query's words
	 * @param int $limit
	 * @return array The parameters of the stemmed search
	 */
	public static function query( array $query, array $stems, int $limit ): array {
		unset( $query['page'], $query['hitsPerPage'], $query['offset'], $query['showRankingScoreDetails'] );
		return [
			// The trailing space ends the last word, so Meilisearch does not match it as a prefix.
			'q' => implode( ' ', $stems ) . ' ',
			'matchingStrategy' => 'all',
			'attributesToSearchOn' => [ self::ATTRIBUTE ],
			'limit' => $limit,
			'showRankingScore' => true,
		] + $query;
	}

	/**
	 * @param array[] $hits The main search's hits, with _rankingScore
	 * @param array[] $stemmedHits The stemmed search's hits, with _rankingScore
	 * @param int $count How many hits to return at most
	 * @return array[] Both lists merged, each page once. A page in both lists is the main hit,
	 *  whose highlights show the words as written. A page found only by its stems has `stemmed`
	 */
	public static function merge( array $hits, array $stemmedHits, int $count ): array {
		$mainHits = array_column( $hits, null, 'id' );
		$merged = [];
		$i = 0;
		$j = 0;
		while ( count( $merged ) < $count && ( isset( $hits[$i] ) || isset( $stemmedHits[$j] ) ) ) {
			$takeStemmed = isset( $stemmedHits[$j] ) && ( !isset( $hits[$i] )
				|| $stemmedHits[$j]['_rankingScore'] * self::WEIGHT > $hits[$i]['_rankingScore'] );
			$hit = $takeStemmed ? $stemmedHits[$j++] : $hits[$i++];
			$merged[(int)$hit['id']] ??= $mainHits[$hit['id']] ?? $hit + [ 'stemmed' => true ];
		}
		return array_values( $merged );
	}
}
