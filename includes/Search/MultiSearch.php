<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;

/**
 * One multi-search request in which some queries are optional.
 *
 * Optional queries use fields that a newer extension version added to the documents. Right
 * after an upgrade, until Sync has rebuilt the index, Meilisearch rejects them, and the other
 * queries must still answer.
 */
final class MultiSearch {
	private Client $client;

	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * @param array[] $queries Multi-search queries
	 * @param int[] $optional Positions in $queries of the optional ones
	 * @param float $timeout
	 * @return array[] One result per query, in their order. An optional query the index rejected
	 *  has no hits
	 * @throws MeiliSearchException
	 */
	public function run( array $queries, array $optional, float $timeout ): array {
		try {
			return $this->client->multiSearch( [ 'queries' => $queries ], $timeout )['results'];
		} catch ( MeiliSearchException $e ) {
			if ( !$optional || !str_starts_with( (string)$e->getMeiliCode(), 'invalid_' ) ) {
				throw $e;
			}
		}
		$required = array_diff_key( $queries, array_flip( $optional ) );
		$results = $this->client->multiSearch( [ 'queries' => array_values( $required ) ], $timeout )['results'];
		$all = array_fill_keys( array_keys( $queries ), [ 'hits' => [] ] );
		return array_replace( $all, array_combine( array_keys( $required ), $results ) );
	}
}
