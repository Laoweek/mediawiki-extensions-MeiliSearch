<?php

namespace MediaWiki\Extension\MeiliSearch\Misses;

use InvalidArgumentException;
use MediaWiki\Config\Config;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Search\Filter;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use Psr\Log\LoggerInterface;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Records searches that found nothing and reports the most frequent ones.
 *
 * Each miss is one document in the misses index, so counting is a facet distribution and
 * pruning is a delete by filter. Misses are grouped by LanguageProfile::foldKey(), the same
 * key SearchGetNearMatch looks up, so a group stops being reported as soon as a page in a
 * content namespace carries that key in `name_keys`, or its loose key in `name_loose_keys`.
 */
class MissRecorder {
	public const KIND_GO = 'go';
	public const KIND_ZERO = 'zero';
	public const MAX_QUERY_LENGTH = 100;

	private const SETTINGS = [
		'searchableAttributes' => [],
		'displayedAttributes' => [ 'key', 'query', 'time' ],
		'filterableAttributes' => [
			[
				'attributePatterns' => [ 'key', 'go', 'zero' ],
				'features' => [
					'facetSearch' => false,
					'filter' => [ 'equality' => true, 'comparison' => false ],
				],
			],
			[
				'attributePatterns' => [ 'time' ],
				'features' => [
					'facetSearch' => false,
					'filter' => [ 'equality' => false, 'comparison' => true ],
				],
			],
		],
		'sortableAttributes' => [ 'time' ],
		// Counting needs the largest groups, not the first ones in key order
		'faceting' => [ 'maxValuesPerFacet' => 1000, 'sortFacetValuesBy' => [ '*' => 'count' ] ],
	];

	private readonly LoggerInterface $logger;

	/** @var array<string,array> Misses of this request by key, written after the response is sent */
	private array $pending = [];

	public function __construct(
		private readonly Client $client,
		private readonly IndexNames $indexNames,
		private readonly LanguageProfile $languageProfile,
		private readonly Config $config
	) {
		$this->logger = LoggerFactory::getInstance( 'MeiliSearch' );
	}

	/**
	 * Remember a search that found nothing. A Go failure and an empty result list of the
	 * same request are written as one miss with both flags.
	 *
	 * @param string $query
	 * @param string $kind self::KIND_GO when Enter found no page, self::KIND_ZERO when the
	 *  search showed no results
	 */
	public function record( string $query, string $kind ): void {
		if ( $kind !== self::KIND_GO && $kind !== self::KIND_ZERO ) {
			throw new InvalidArgumentException( "Unknown kind of search miss '$kind'" );
		}
		if ( !$this->config->get( 'MeiliSearchRecordMisses' ) ) {
			return;
		}
		$query = trim( preg_replace( '/\s+/u', ' ', $query ) );
		if ( $query === '' || mb_strlen( $query ) > self::MAX_QUERY_LENGTH ) {
			return;
		}
		$key = $this->languageProfile->foldKey( $query );
		if ( $key === '' ) {
			return;
		}

		if ( !$this->pending ) {
			DeferredUpdates::addCallableUpdate( fn () => $this->flush(), DeferredUpdates::POSTSEND );
		}
		$this->pending[$key] ??= [ 'key' => $key, self::KIND_GO => false, self::KIND_ZERO => false ];
		$this->pending[$key]['query'] = $query;
		$this->pending[$key][$kind] = true;
	}

	/**
	 * The most frequent misses, leaving out keys that are now a name of a page in a content
	 * namespace (those searches go to that page or find it now).
	 *
	 * @param int $days Only count misses of this many last days
	 * @param int $minCount Leave out keys missed fewer times
	 * @param int $limit
	 * @return array[] Most frequent first, each with `key` (the argument for dismiss()), `query`
	 *  (the latest spelling), `count`, `go` and `zero` (number of misses of each kind) and
	 *  `last` (Unix time of the latest miss)
	 * @throws MeiliSearchException
	 */
	public function top( int $days, int $minCount, int $limit ): array {
		$since = 'time >= ' . ( ConvertibleTimestamp::time() - $days * 86400 );
		try {
			$result = $this->client->search( $this->indexNames->misses(), [
				'q' => '',
				'limit' => 0,
				'filter' => $since,
				'facets' => [ 'key' ],
			], Client::SEARCH_TIMEOUT );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() === 'index_not_found' ) {
				// Nothing was recorded yet and Sync has not created the index
				return [];
			}
			throw $e;
		}

		$candidates = [];
		foreach ( $result['facetDistribution']['key'] ?? [] as $key => $count ) {
			if ( $count >= $minCount ) {
				// JSON object keys that look like integers arrive as integers
				$candidates[] = [ 'key' => (string)$key, 'count' => $count ];
			}
		}
		usort( $candidates, static fn ( $a, $b ) => $b['count'] <=> $a['count'] );

		$entries = [];
		foreach ( array_chunk( $candidates, $limit ) as $chunk ) {
			array_push( $entries, ...$this->withoutNames( $chunk ) );
			if ( count( $entries ) >= $limit ) {
				break;
			}
		}
		$entries = array_slice( $entries, 0, $limit );
		return $entries ? $this->withDetails( $entries, $since ) : [];
	}

	/**
	 * Forget every recorded miss of a key, so it only comes back when readers miss it again.
	 *
	 * @param string $id The `key` of an entry returned by top()
	 * @throws MeiliSearchException
	 */
	public function dismiss( string $id ): void {
		$task = $this->client->deleteByFilter( $this->indexNames->misses(), Filter::equals( 'key', $id ) );
		// Wait so that the list shown after the dismissal no longer has the entry
		$this->client->waitForTask( $task, Client::WRITE_TIMEOUT );
	}

	/**
	 * @param int $olderThanDays
	 * @throws MeiliSearchException
	 */
	public function prune( int $olderThanDays ): void {
		$this->client->deleteByFilter(
			$this->indexNames->misses(),
			'time < ' . ( ConvertibleTimestamp::time() - $olderThanDays * 86400 )
		);
	}

	/**
	 * Create the misses index when missing and apply its settings. Settings are applied every
	 * time, because recording may have created the index without them.
	 *
	 * @throws MeiliSearchException
	 */
	public function ensureIndex(): void {
		$index = $this->indexNames->misses();
		if ( !$this->client->indexExists( $index ) ) {
			$this->client->createIndex( $index, 'id' );
		}
		$this->client->updateSettings( $index, self::SETTINGS );
	}

	private function flush(): void {
		$time = ConvertibleTimestamp::time();
		$documents = [];
		foreach ( $this->pending as $miss ) {
			$documents[] = [ 'id' => bin2hex( random_bytes( 8 ) ), 'time' => $time ] + $miss;
		}
		$this->pending = [];
		try {
			$this->client->addDocuments( $this->indexNames->misses(), $documents );
		} catch ( MeiliSearchException $e ) {
			$this->logger->warning( 'Could not record a search that found nothing: {message}', [
				'message' => $e->getMessage(),
			] );
		}
	}

	/**
	 * @param array[] $candidates
	 * @return array[] The candidates whose key is no name of a page in a content namespace
	 */
	private function withoutNames( array $candidates ): array {
		try {
			$response = $this->searchNames( $candidates, true );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() === 'index_not_found' ) {
				// No build has finished yet, so no page has a name in the index
				return $candidates;
			}
			// An index built before name_loose_keys existed rejects that filter until Sync has
			// rebuilt it, so after an upgrade the keys alone must do.
			if ( !str_starts_with( (string)$e->getMeiliCode(), 'invalid_' ) ) {
				throw $e;
			}
			$response = $this->searchNames( $candidates, false );
		}

		$unresolved = [];
		foreach ( $response['results'] as $i => $result ) {
			if ( $result['estimatedTotalHits'] === 0 ) {
				$unresolved[] = $candidates[$i];
			}
		}
		return $unresolved;
	}

	/**
	 * @param array[] $candidates
	 * @param bool $looseKeys Whether a page with the loose key as a name counts too
	 * @return array The multi-search response, one result per candidate
	 * @throws MeiliSearchException
	 */
	private function searchNames( array $candidates, bool $looseKeys ): array {
		$inContentNamespaces = Filter::in( 'namespace', $this->config->get( MainConfigNames::ContentNamespaces ) );
		$queries = [];
		foreach ( $candidates as $candidate ) {
			$names = [ Filter::equals( 'name_keys', $candidate['key'] ) ];
			if ( $looseKeys ) {
				$names[] = Filter::equals( 'name_loose_keys', $this->languageProfile->looseKey( $candidate['key'] ) );
			}
			$queries[] = [
				'indexUid' => $this->indexNames->pages(),
				'q' => '',
				'limit' => 0,
				'filter' => [ $names, $inContentNamespaces ],
			];
		}
		return $this->client->multiSearch( [ 'queries' => $queries ], Client::SEARCH_TIMEOUT );
	}

	/**
	 * @param array[] $entries
	 * @param string $since Time filter
	 * @return array[]
	 */
	private function withDetails( array $entries, string $since ): array {
		$anyKey = array_map( static fn ( $entry ) => Filter::equals( 'key', $entry['key'] ), $entries );
		$index = $this->indexNames->misses();
		$response = $this->client->multiSearch( [ 'queries' => [
			[
				'indexUid' => $index,
				'q' => '',
				'limit' => 0,
				'filter' => [ $since, $anyKey, 'go = true' ],
				'facets' => [ 'key' ],
			],
			[
				'indexUid' => $index,
				'q' => '',
				'limit' => 0,
				'filter' => [ $since, $anyKey, 'zero = true' ],
				'facets' => [ 'key' ],
			],
			[
				'indexUid' => $index,
				'q' => '',
				'limit' => count( $entries ),
				'filter' => [ $since, $anyKey ],
				'sort' => [ 'time:desc' ],
				'distinct' => 'key',
				'attributesToRetrieve' => [ 'key', 'query', 'time' ],
			],
		] ], Client::SEARCH_TIMEOUT );
		[ $goResult, $zeroResult, $latestResult ] = $response['results'];

		$go = $goResult['facetDistribution']['key'] ?? [];
		$zero = $zeroResult['facetDistribution']['key'] ?? [];
		$latest = [];
		foreach ( $latestResult['hits'] as $hit ) {
			$latest[$hit['key']] = $hit;
		}

		$details = [];
		foreach ( $entries as $entry ) {
			$key = $entry['key'];
			$details[] = [
				'key' => $key,
				'query' => $latest[$key]['query'] ?? $key,
				'count' => $entry['count'],
				'go' => $go[$key] ?? 0,
				'zero' => $zero[$key] ?? 0,
				'last' => $latest[$key]['time'] ?? null,
			];
		}
		return $details;
	}
}
