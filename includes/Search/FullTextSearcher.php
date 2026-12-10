<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Schema;

/**
 * The Meilisearch requests behind a full text search.
 *
 * Pages are ranked in the pages index without cropping any text. The snippet of each page on
 * the result page then comes from the sections index in one more request: the best matching
 * section of each page, or the lead section when no section matches.
 */
class FullTextSearcher {
	/** Strict date sorts order at most this many matches; it equals the index's maxTotalHits. */
	public const MAX_SORTED_HITS = 1000;

	private const SNIPPET_WORDS = 30;

	private const PAGE_FIELDS = [
		'id', 'namespace', 'title', 'display_title', 'redirects',
		'touched', 'created', 'bytes', 'words', 'category',
	];
	private const PAGE_HIGHLIGHTS = [ 'title', 'display_title', 'redirects', 'category' ];
	private const SECTION_FIELDS = [ 'page_id', 'n', 'heading', 'anchor' ];

	private Client $client;
	private IndexNames $indexNames;
	/** @var array{locales?: string[]} */
	private array $locales;
	/** @var string[]|null Null to name no attributes */
	private ?array $defaultSearchOn;

	/**
	 * @param Client $client
	 * @param IndexNames $indexNames
	 * @param array{locales?: string[]} $locales LanguageProfile::localesParameter()
	 * @param string[] $defaultSearchOn Schema::defaultSearchOn()
	 */
	public function __construct( Client $client, IndexNames $indexNames, array $locales, array $defaultSearchOn ) {
		$this->client = $client;
		$this->indexNames = $indexNames;
		$this->locales = $locales;
		$this->defaultSearchOn = $defaultSearchOn;
	}

	/**
	 * Pages ranked by relevance, or by `$sort` when there is no query text, with snippets.
	 *
	 * @param string $text Query text
	 * @param string[] $filters Filter expressions, all of which must match
	 * @param string[]|null $searchOn Attributes to search, or null for the default ones
	 * @param int $offset
	 * @param int $limit
	 * @param string[] $sort Meilisearch sort, strict only without query text
	 * @param string[] $nameKeys Folded keys of the query text: pages with a name of one of these
	 *  keys come first. None to rank all pages by relevance alone
	 * @param string[] $stems Stems of the query's words, to also find names with other forms of
	 *  them (StemmedNames). None to search the words as written only
	 * @return array{hits: array[], snippets: array<int,array>, total: int, approximate: bool, typos: int}
	 *  Typos is the number of typos the best match needed, 0 when a name matched exactly
	 * @throws MeiliSearchException
	 */
	public function search(
		string $text, array $filters, ?array $searchOn, int $offset, int $limit, array $sort = [],
		array $nameKeys = [], array $stems = []
	): array {
		return $this->withDefaultSearchOn( fn () => $this->rankedSearch(
			$text, $filters, $searchOn, $offset, $limit, $sort, $nameKeys, $stems ) );
	}

	/**
	 * Runs a search with the default attributes, and again without naming any when the index
	 * rejects them: until Sync has swapped in its rebuild, an index may lack an attribute that
	 * the settings now make searchable.
	 *
	 * @param callable(): array $search
	 * @return array What $search returns
	 * @throws MeiliSearchException
	 */
	private function withDefaultSearchOn( callable $search ): array {
		try {
			return $search();
		} catch ( MeiliSearchException $e ) {
			if ( $this->defaultSearchOn === null || $e->getMeiliCode() !== 'invalid_search_attributes_to_search_on' ) {
				throw $e;
			}
		}
		$this->defaultSearchOn = null;
		return $search();
	}

	/**
	 * @see search()
	 */
	private function rankedSearch(
		string $text, array $filters, ?array $searchOn, int $offset, int $limit, array $sort, array $nameKeys,
		array $stems
	): array {
		$query = $this->pageQuery( $text, $filters, $searchOn );
		if ( $sort ) {
			$query['sort'] = $sort;
		}
		$query['showRankingScoreDetails'] = true;
		$exactNames = new ExactNames( $this->client, $this->indexNames->pages() );
		if ( $stems ) {
			return $this->searchWithStems( $exactNames, $text, $query, $nameKeys, $stems, $offset, $limit );
		}
		if ( $offset === 0 && $limit > 0 && ( $nameKeys[0] ?? '' ) !== '' ) {
			return $this->firstPage( $exactNames, $text, $query, $nameKeys, $limit );
		}
		$exactHits = $exactNames->find( $query, $nameKeys, Client::SEARCH_TIMEOUT );
		$query = ExactNames::exclude( $query, $exactHits );
		$shownExact = array_slice( $exactHits, $offset, $limit );
		$offset = max( 0, $offset - count( $exactHits ) );
		$limit -= count( $shownExact );

		// Page mode counts every match exactly, offset mode only estimates the total.
		if ( $limit === 0 || $offset % $limit === 0 ) {
			$query['page'] = $limit === 0 ? 1 : intdiv( $offset, $limit ) + 1;
			$query['hitsPerPage'] = $limit;
		} else {
			$query['offset'] = $offset;
			$query['limit'] = $limit;
		}
		$response = $this->client->search( $this->indexNames->pages(), $query, Client::SEARCH_TIMEOUT );
		$hits = array_merge( $shownExact, $response['hits'] );

		return [
			'hits' => $hits,
			'snippets' => $this->snippets( $text, array_column( $hits, 'id' ) ),
			'total' => count( $exactHits ) + (int)( $response['totalHits'] ?? $response['estimatedTotalHits'] ),
			'approximate' => !isset( $response['totalHits'] ),
			'typos' => $exactHits ? 0 : (int)( $response['hits'][0]['_rankingScoreDetails']['typo']['typoCount'] ?? 0 ),
		];
	}

	/**
	 * The first page in one request to the pages index, see ExactNames::firstPage().
	 *
	 * @return array{hits: array[], snippets: array<int,array>, total: int, approximate: bool, typos: int}
	 * @throws MeiliSearchException
	 */
	private function firstPage(
		ExactNames $exactNames, string $text, array $query, array $nameKeys, int $limit
	): array {
		$page = $exactNames->firstPage( $query, $nameKeys, $limit, Client::SEARCH_TIMEOUT );
		$hits = $page['hits'];
		$response = $page['response'];
		$bestMatch = $response['hits'][0] ?? [];
		return [
			'hits' => $hits,
			'snippets' => $this->snippets( $text, array_column( $hits, 'id' ) ),
			// The pages named like the query match it too, so they are among these.
			'total' => max( (int)$response['totalHits'], count( $hits ) ),
			'approximate' => false,
			'typos' => $page['exact'] ? 0 : (int)( $bestMatch['_rankingScoreDetails']['typo']['typoCount'] ?? 0 ),
		];
	}

	/**
	 * Any page of results in one request: the pages named like the query, then the main and the
	 * stemmed matches merged (StemmedNames). Both lists are read from their first match, so each
	 * page of results continues the one before it.
	 *
	 * @return array{hits: array[], snippets: array<int,array>, total: int, approximate: bool, typos: int}
	 * @throws MeiliSearchException
	 */
	private function searchWithStems(
		ExactNames $exactNames, string $text, array $query, array $nameKeys, array $stems, int $offset, int $limit
	): array {
		$index = $this->indexNames->pages();
		// The pages named like the query come first, so both lists may hold up to LIMIT of them.
		$window = $offset + $limit + ExactNames::LIMIT;
		$query['showRankingScore'] = true;
		$queries = $exactNames->queries( $query, $nameKeys );
		$queries[] = [ 'indexUid' => $index, 'page' => 1, 'hitsPerPage' => $window ] + $query;
		$queries[] = [ 'indexUid' => $index ] + StemmedNames::query( $query, $stems, $window );
		$optional = array_merge( ExactNames::optional( $queries ), [ count( $queries ) - 1 ] );
		$results = ( new MultiSearch( $this->client ) )->run( $queries, $optional, Client::SEARCH_TIMEOUT );
		$stemmed = array_pop( $results );
		$stemmedHits = $stemmed['hits'];
		$response = array_pop( $results );
		$exactHits = ExactNames::merge( $results );

		$exactIds = array_flip( array_column( $exactHits, 'id' ) );
		$notExact = static fn ( array $hit ) => !isset( $exactIds[$hit['id']] );
		$others = StemmedNames::merge(
			array_values( array_filter( $response['hits'], $notExact ) ),
			array_values( array_filter( $stemmedHits, $notExact ) ),
			$window
		);
		$hits = array_slice( array_merge( $exactHits, $others ), $offset, $limit );
		// Counted over the whole stemmed list, so the total does not grow from page to page. A
		// page that the main search finds beyond the fetched hits is counted twice.
		$mainIds = array_flip( array_column( $response['hits'], 'id' ) );
		$stemmedOnly = count( array_filter( $stemmedHits, static fn ( array $hit ) =>
			!isset( $mainIds[$hit['id']] ) && !isset( $exactIds[$hit['id']] )
		) ) + max( 0, (int)( $stemmed['estimatedTotalHits'] ?? 0 ) - count( $stemmedHits ) );
		return [
			'hits' => $hits,
			'snippets' => $this->snippets( $text, array_column( $hits, 'id' ) ),
			// The pages named like the query match it too, so the main total counts them.
			'total' => max( (int)$response['totalHits'], count( $exactHits ) ) + $stemmedOnly,
			'approximate' => $stemmedOnly > 0,
			'typos' => $exactHits ? 0 : (int)( $response['hits'][0]['_rankingScoreDetails']['typo']['typoCount'] ?? 0 ),
		];
	}

	/**
	 * Pages matching query text, strictly ordered by a timestamp. The ranking rules of the
	 * index put `sort` after the relevance rules, so the matches are ordered here instead.
	 *
	 * @param string $text
	 * @param string[] $filters
	 * @param string[]|null $searchOn
	 * @param string $field `touched` or `created`
	 * @param bool $descending
	 * @param int $offset
	 * @param int $limit
	 * @return array{hits: array[], snippets: array<int,array>, total: int, approximate: bool}
	 * @throws MeiliSearchException
	 */
	public function searchSorted(
		string $text, array $filters, ?array $searchOn, string $field, bool $descending, int $offset, int $limit
	): array {
		return $this->withDefaultSearchOn( fn () => $this->sortedSearch(
			$text, $filters, $searchOn, $field, $descending, $offset, $limit ) );
	}

	/**
	 * @see searchSorted()
	 */
	private function sortedSearch(
		string $text, array $filters, ?array $searchOn, string $field, bool $descending, int $offset, int $limit
	): array {
		$query = [
			'q' => $text,
			'attributesToRetrieve' => [ 'id', $field ],
			'page' => 1,
			'hitsPerPage' => self::MAX_SORTED_HITS,
		] + $this->restrictions( $filters, $searchOn ) + $this->locales;
		$response = $this->client->search( $this->indexNames->pages(), $query, Client::SEARCH_TIMEOUT );

		$matches = $response['hits'];
		usort( $matches, static function ( array $a, array $b ) use ( $field, $descending ): int {
			$order = ( $a[$field] ?? 0 ) <=> ( $b[$field] ?? 0 );
			return ( $descending ? -$order : $order ) ?: $a['id'] <=> $b['id'];
		} );
		$ids = array_map( 'intval', array_column( array_slice( $matches, $offset, $limit ), 'id' ) );
		$result = [
			'hits' => [],
			'snippets' => [],
			'total' => min( (int)$response['totalHits'], self::MAX_SORTED_HITS ),
			'approximate' => false,
			'typos' => 0,
		];
		if ( !$ids ) {
			return $result;
		}

		$pageQuery = [
			'indexUid' => $this->indexNames->pages(),
			'limit' => count( $ids ),
		] + $this->pageQuery( $text, [ Filter::in( 'id', $ids ) ], $searchOn );
		$responses = $this->client->multiSearch(
			[ 'queries' => array_merge( [ $pageQuery ], $this->snippetQueries( $text, $ids ) ) ],
			Client::SEARCH_TIMEOUT
		)['results'];

		$hitsById = [];
		foreach ( $responses[0]['hits'] as $hit ) {
			$hitsById[(int)$hit['id']] = $hit;
		}
		foreach ( $ids as $id ) {
			if ( isset( $hitsById[$id] ) ) {
				$result['hits'][] = $hitsById[$id];
			}
		}
		$result['snippets'] = $this->collectSnippets( array_slice( $responses, 1 ) );
		return $result;
	}

	/**
	 * A page name close to the query, for "Did you mean". Searches names only, tolerates
	 * typos and drops the rarest words that match nothing.
	 *
	 * @param string $text
	 * @param string[] $filters
	 * @return string|null
	 * @throws MeiliSearchException
	 */
	public function suggest( string $text, array $filters ): ?string {
		if ( $text === '' ) {
			return null;
		}
		$query = [
			'q' => $text,
			'attributesToRetrieve' => [ 'title' ],
			'attributesToHighlight' => [ 'title', 'display_title', 'redirects' ],
			'matchingStrategy' => 'frequency',
			'limit' => 1,
		] + Highlight::PARAMETERS + $this->restrictions( $filters, Schema::NAME_ATTRIBUTES ) + $this->locales;
		$hits = $this->client->search( $this->indexNames->pages(), $query, Client::SEARCH_TIMEOUT )['hits'];
		if ( !$hits ) {
			return null;
		}
		$redirect = Highlight::bestRedirect( $hits[0]['_formatted'] ?? [] );
		return $redirect === null ? (string)$hits[0]['title'] : Highlight::strip( $redirect );
	}

	private function pageQuery( string $text, array $filters, ?array $searchOn ): array {
		return [
			'q' => $text,
			'attributesToRetrieve' => self::PAGE_FIELDS,
			'attributesToHighlight' => self::PAGE_HIGHLIGHTS,
		] + Highlight::PARAMETERS + $this->restrictions( $filters, $searchOn ) + $this->locales;
	}

	private function restrictions( array $filters, ?array $searchOn ): array {
		$restrictions = [];
		if ( $filters ) {
			$restrictions['filter'] = $filters;
		}
		$searchOn ??= $this->defaultSearchOn;
		if ( $searchOn !== null ) {
			$restrictions['attributesToSearchOn'] = $searchOn;
		}
		return $restrictions;
	}

	/**
	 * @param string $text
	 * @param array $pageIds
	 * @return array<int,array> See collectSnippets()
	 */
	private function snippets( string $text, array $pageIds ): array {
		if ( !$pageIds ) {
			return [];
		}
		$responses = $this->client->multiSearch(
			[ 'queries' => $this->snippetQueries( $text, $pageIds ) ],
			Client::SEARCH_TIMEOUT
		)['results'];
		return $this->collectSnippets( $responses );
	}

	/**
	 * The best matching section of each page, then the lead section of each page as the
	 * snippet for pages where no section matches (they matched by name or category).
	 */
	private function snippetQueries( string $text, array $pageIds ): array {
		$pageFilter = Filter::in( 'page_id', $pageIds );
		$common = [
			'indexUid' => $this->indexNames->sections(),
			'limit' => count( $pageIds ),
			'attributesToRetrieve' => self::SECTION_FIELDS,
			'attributesToCrop' => [ 'text' ],
			'cropLength' => self::SNIPPET_WORDS,
			// Special:Search appends its own ellipsis.
			'cropMarker' => '',
		] + $this->locales;

		$queries = [];
		if ( $text !== '' ) {
			$queries[] = [
				'q' => $text,
				'filter' => $pageFilter,
				'distinct' => 'page_id',
				'attributesToHighlight' => [ 'text', 'heading' ],
			] + Highlight::PARAMETERS + $common;
		}
		$queries[] = [
			'q' => '',
			'filter' => $pageFilter . ' AND n = 0',
		] + $common;
		return $queries;
	}

	/**
	 * @param array[] $responses Section search responses, best first
	 * @return array<int,array{n: int, heading: string, anchor: string, text: string}> By page ID,
	 *  heading and text with match markers
	 */
	private function collectSnippets( array $responses ): array {
		$snippets = [];
		foreach ( $responses as $response ) {
			foreach ( $response['hits'] as $hit ) {
				$snippets[(int)$hit['page_id']] ??= [
					'n' => (int)$hit['n'],
					'heading' => (string)( $hit['_formatted']['heading'] ?? $hit['heading'] ?? '' ),
					'anchor' => (string)( $hit['anchor'] ?? '' ),
					'text' => (string)( $hit['_formatted']['text'] ?? '' ),
				];
			}
		}
		return $snippets;
	}
}
