<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Schema;

/**
 * Finds the pages one of whose names is the query itself, compared the way Enter compares
 * them: by folded key, so case, character width, spaces and punctuation do not count.
 *
 * Searches put these pages first. Meilisearch ranks a match in an earlier attribute higher, so
 * without this a title that merely starts with the query ranks above the page with a redirect
 * of exactly that name, such as "USA Today" above "United States" for "USA".
 */
final class ExactNames {
	/** Pages after these keep their usual rank. More pages that share a folded name are rare. */
	public const LIMIT = 3;

	private Client $client;
	private string $index;

	public function __construct( Client $client, string $index ) {
		$this->client = $client;
		$this->index = $index;
	}

	/**
	 * @param array $query The caller's search parameters: q, filter, fields to retrieve and
	 *  highlight, locales. Paging parameters are ignored
	 * @param string[] $keys The folded key of the query text, and optionally its loose key
	 *  (LanguageProfile::looseKey()). None to find nothing
	 * @param float $timeout
	 * @return array[] At most LIMIT hits: pages with the key, then pages with the loose key,
	 *  each group ranked among itself by name
	 * @throws MeiliSearchException
	 */
	public function find( array $query, array $keys, float $timeout ): array {
		$queries = $this->queries( $query, $keys );
		return $queries ? $this->merge( $this->search( $queries, $timeout ) ) : [];
	}

	/**
	 * The first page of a search in one request: the pages named like the query, then the other
	 * matches. The main search returns LIMIT more matches than the page holds, so the page stays
	 * full once the named pages are taken out of them.
	 *
	 * @param array $query The main search's parameters, without paging
	 * @param string[] $keys See find()
	 * @param int $limit Results on the page
	 * @param float $timeout
	 * @return array{hits: array[], response: array, exact: int} The page's hits, the main
	 *  search's response, and how many of the hits are named like the query
	 * @throws MeiliSearchException
	 */
	public function firstPage( array $query, array $keys, int $limit, float $timeout ): array {
		$main = [ 'indexUid' => $this->index, 'page' => 1, 'hitsPerPage' => $limit + self::LIMIT ] + $query;
		$results = $this->search( array_merge( $this->queries( $query, $keys ), [ $main ] ), $timeout );
		$response = array_pop( $results );
		$exactHits = $this->merge( $results );
		$exactIds = array_flip( array_map( 'intval', array_column( $exactHits, 'id' ) ) );
		$others = array_filter( $response['hits'], static fn ( array $hit ) => !isset( $exactIds[(int)$hit['id']] ) );
		return [
			'hits' => array_slice( array_merge( $exactHits, array_values( $others ) ), 0, $limit ),
			'response' => $response,
			'exact' => min( count( $exactHits ), $limit ),
		];
	}

	/**
	 * @return array[] Multi-search queries for the pages with the key, then the loose key
	 */
	private function queries( array $query, array $keys ): array {
		[ $key, $looseKey ] = array_values( $keys ) + [ '', '' ];
		if ( $key === '' ) {
			return [];
		}
		unset( $query['page'], $query['hitsPerPage'], $query['offset'], $query['showRankingScoreDetails'] );
		$query['attributesToSearchOn'] = Schema::NAME_ATTRIBUTES;
		$query['limit'] = self::LIMIT;
		$queries = [ $this->filtered( $query, Filter::equals( 'name_keys', $key ) ) ];
		if ( $looseKey !== '' ) {
			$queries[] = $this->filtered( $query, Filter::equals( 'name_loose_keys', $looseKey ) );
		}
		return $queries;
	}

	/**
	 * @param array[] $queries From queries(), optionally followed by more queries
	 * @param float $timeout
	 * @return array[] The results, in the order of the queries
	 * @throws MeiliSearchException
	 */
	private function search( array $queries, float $timeout ): array {
		try {
			return $this->client->multiSearch( [ 'queries' => $queries ], $timeout )['results'];
		} catch ( MeiliSearchException $e ) {
			// An index built before name_loose_keys existed rejects that filter until Sync has
			// rebuilt it, so after an upgrade the exact key alone must do.
			$looseAt = self::looseQueryAt( $queries );
			if ( $looseAt === null || !str_starts_with( (string)$e->getMeiliCode(), 'invalid_' ) ) {
				throw $e;
			}
			array_splice( $queries, $looseAt, 1 );
			$results = $this->client->multiSearch( [ 'queries' => $queries ], $timeout )['results'];
			array_splice( $results, $looseAt, 0, [ [ 'hits' => [] ] ] );
			return $results;
		}
	}

	private static function looseQueryAt( array $queries ): ?int {
		foreach ( $queries as $i => $query ) {
			foreach ( (array)( $query['filter'] ?? [] ) as $filter ) {
				if ( str_starts_with( (string)$filter, 'name_loose_keys' ) ) {
					return $i;
				}
			}
		}
		return null;
	}

	/**
	 * @param array[] $results Results of queries(), the key's first
	 * @return array[] At most LIMIT distinct hits, in order
	 */
	private function merge( array $results ): array {
		$hits = [];
		foreach ( $results as $result ) {
			foreach ( $result['hits'] as $hit ) {
				$hits[(int)$hit['id']] ??= $hit;
			}
		}
		return array_slice( array_values( $hits ), 0, self::LIMIT );
	}

	private function filtered( array $query, string $filter ): array {
		return [
			'indexUid' => $this->index,
			'filter' => array_merge( (array)( $query['filter'] ?? [] ), [ $filter ] ),
		] + $query;
	}

	/**
	 * @param array $query The caller's search parameters
	 * @param array[] $exactHits What find() returned
	 * @return array The parameters changed to leave out the exact matches
	 */
	public static function exclude( array $query, array $exactHits ): array {
		if ( $exactHits ) {
			$ids = array_map( 'intval', array_column( $exactHits, 'id' ) );
			$query['filter'] = array_merge( (array)( $query['filter'] ?? [] ), [ 'NOT ' . Filter::in( 'id', $ids ) ] );
		}
		return $query;
	}
}
