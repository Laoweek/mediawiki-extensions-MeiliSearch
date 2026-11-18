<?php

namespace MediaWiki\Extension\MeiliSearch;

use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Search\Breaker;
use MediaWiki\Extension\MeiliSearch\Sync\SyncTrigger;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Whether search works and why not, for Special:SearchStatus and meta=meilisearchstatus.
 *
 * Each web server collects the report at most once every CACHE_SECONDS, because the special page
 * and the API are public and a report counts the wiki's pages and queries Meilisearch several times.
 * The report holds no secrets: error texts lose the API key and URL credentials.
 */
class StatusReport {
	/** A trivial search slower than this also makes completion requests time out */
	public const SLOW_MS = Client::COMPLETION_TIMEOUT * 1000;
	/**
	 * Sync runs every few minutes from cron, or from the job queue at least every
	 * SyncTrigger::SYNC_INTERVAL seconds while the wiki gets requests, so an hour without a run
	 * means it stopped
	 */
	public const SYNC_STALE_SECONDS = 3600;
	public const CACHE_SECONDS = 30;

	public function __construct(
		private readonly Client $client,
		private readonly IndexNames $indexNames,
		private readonly IndexState $indexState,
		private readonly Schema $schema,
		private readonly Config $config,
		private readonly IConnectionProvider $connectionProvider,
		private readonly Breaker $breaker,
		private readonly BagOStuff $cache,
		private readonly SyncTrigger $syncTrigger
	) {
	}

	/**
	 * @param bool $detailed Also list document counts per namespace and every index of this wiki
	 * @return array With `generated` (when the report was collected), `healthy`, `backend` (who
	 *  answers searches now: `meilisearch`, `database` or `none`), `problems` (codes, empty when
	 *  healthy), `server`, `breakeropen`, `fallback`, `index`, `documents`, and when detailed
	 *  `namespaces` and `indexes`. Times are ISO 8601.
	 */
	public function collect( bool $detailed ): array {
		// A wiki without cron syncs while it gets requests, and monitoring that polls this report
		// is one, so a quiet wiki does not report sync-stale while its job queue works.
		$this->syncTrigger->queueIfDue();
		$key = $this->cache->makeKey(
			'meilisearch-status', $this->indexNames->prefix(), $detailed ? 'detailed' : 'summary' );
		return $this->cache->getWithSetCallback(
			$key,
			self::CACHE_SECONDS,
			fn () => $this->collectNow( $detailed )
		);
	}

	private function collectNow( bool $detailed ): array {
		$generated = self::isoTime( ConvertibleTimestamp::time() );
		$server = $this->probeServer();
		$state = $this->readState();
		$indexStats = $server['reachable'] ? $this->indexStats() : [];
		$wikiPages = $this->wikiPageCounts();
		$breakerOpen = $this->breaker->isOpen();
		$fallback = (bool)$this->config->get( 'MeiliSearchFallback' );

		$pageDocuments = $indexStats[$this->indexNames->pages()]['numberOfDocuments'] ?? null;
		$totalWikiPages = array_sum( $wikiPages );
		$documents = [
			'wikipages' => $totalWikiPages,
			'pages' => $pageDocuments,
			'drift' => $pageDocuments === null ? null : $pageDocuments - $totalWikiPages,
			'sections' => $indexStats[$this->indexNames->sections()]['numberOfDocuments'] ?? null,
			'misses' => $indexStats[$this->indexNames->misses()]['numberOfDocuments'] ?? null,
		];
		$index = $this->describeIndex( $state );

		$lastSync = isset( $state['lastSync'] ) ? (int)$state['lastSync'] : null;
		$problems = $this->findProblems( $server, $index, $documents, $breakerOpen, $lastSync );
		$answersFromMeilisearch = $server['reachable'] && $index['ready'] && !$breakerOpen;
		$report = [
			'generated' => $generated,
			'healthy' => $problems === [],
			'backend' => $answersFromMeilisearch ? 'meilisearch' : ( $fallback ? 'database' : 'none' ),
			'problems' => $problems,
			'server' => $server,
			'breakeropen' => $breakerOpen,
			'fallback' => $fallback,
			'index' => $index,
			'documents' => $documents,
		];
		if ( $detailed ) {
			$report['namespaces'] = $this->namespaceCounts(
				$wikiPages, $server['reachable'] && $pageDocuments !== null );
			$report['indexes'] = $this->describeIndexes( $indexStats );
		}
		return $report;
	}

	/**
	 * @return array `reachable`, `version`, `latencyms` of a trivial search on the pages index,
	 *  and `error` of the first failed call
	 */
	private function probeServer(): array {
		try {
			$version = $this->client->version();
		} catch ( MeiliSearchException $e ) {
			return [ 'reachable' => false, 'version' => null, 'latencyms' => null, 'error' => $this->redact( $e ) ];
		}

		$server = [
			'reachable' => true,
			'version' => $version['pkgVersion'] ?? null,
			'latencyms' => null,
			'error' => null,
		];
		try {
			$started = hrtime( true );
			$this->client->search(
				$this->indexNames->pages(),
				[ 'q' => '', 'limit' => 1, 'attributesToRetrieve' => [ 'id' ] ],
				Client::SEARCH_TIMEOUT
			);
			$server['latencyms'] = round( ( hrtime( true ) - $started ) / 1e6, 1 );
		} catch ( MeiliSearchException $e ) {
			$server['error'] = $this->redact( $e );
		}
		return $server;
	}

	private function readState(): ?array {
		try {
			return $this->indexState->get() + [ 'searchable' => $this->indexState->isReady() ];
		} catch ( MeiliSearchException ) {
			return null;
		}
	}

	/**
	 * @return array<string,array> Meilisearch statistics of this wiki's indexes by name
	 */
	private function indexStats(): array {
		try {
			$indexes = $this->client->stats()['indexes'] ?? [];
		} catch ( MeiliSearchException ) {
			return [];
		}
		return array_intersect_key( $indexes, array_flip( $this->ownIndexNames() ) );
	}

	/**
	 * @return string[]
	 */
	private function ownIndexNames(): array {
		return [
			$this->indexNames->pages(),
			$this->indexNames->sections(),
			$this->indexNames->next( $this->indexNames->pages() ),
			$this->indexNames->next( $this->indexNames->sections() ),
			$this->indexNames->meta(),
			$this->indexNames->misses(),
		];
	}

	private function describeIndex( ?array $state ): array {
		$building = $state['building'] ?? null;
		$build = null;
		if ( $building ) {
			$build = [
				'schema' => $building['schema'],
				'done' => $building['done'],
				'total' => $building['total'],
				'percent' => $building['total'] > 0
					? min( 100.0, round( 100 * $building['done'] / $building['total'], 1 ) )
					: 0.0,
				'started' => self::isoTime( $building['started'] ?? null ),
			];
		}
		return [
			'ready' => $state['searchable'] ?? false,
			'expectedschema' => $this->schema->hash(),
			'activeschema' => $state['schema'] ?? null,
			'build' => $build,
			'lastsync' => self::isoTime( $state['lastSync'] ?? null ),
			'lastreconcile' => self::isoTime( $state['lastReconcile'] ?? null ),
			'lasterror' => isset( $state['lastError'] ) ? $this->redact( $state['lastError'] ) : null,
		];
	}

	/**
	 * @return string[] Problem codes, see the meilisearch-status-problem-* messages
	 */
	private function findProblems(
		array $server, array $index, array $documents, bool $breakerOpen, ?int $lastSync
	): array {
		$problems = [];
		if ( !$server['reachable'] ) {
			$problems[] = 'unreachable';
		} elseif ( $index['ready'] && $server['latencyms'] === null ) {
			$problems[] = 'search-failed';
		} elseif ( $server['latencyms'] > self::SLOW_MS ) {
			$problems[] = 'slow';
		}
		if ( $server['reachable'] && !$index['ready'] ) {
			$problems[] = 'not-ready';
		}
		if ( $breakerOpen ) {
			$problems[] = 'breaker-open';
		}
		if ( $index['activeschema'] !== null && $index['activeschema'] !== $index['expectedschema']
			&& $index['build'] === null
		) {
			$problems[] = 'schema-outdated';
		}
		if ( $documents['drift'] !== null
			&& abs( $documents['drift'] ) > self::driftTolerance( $documents['wikipages'] )
		) {
			$problems[] = 'drift';
		}
		$syncAge = $lastSync === null ? null : ConvertibleTimestamp::time() - $lastSync;
		if ( $index['ready'] && ( $syncAge === null || $syncAge > self::SYNC_STALE_SECONDS ) ) {
			$problems[] = 'sync-stale';
		}
		if ( $index['lasterror'] !== null ) {
			$problems[] = 'sync-error';
		}
		return $problems;
	}

	/**
	 * Edits reach the index a few seconds after they are saved and Sync reconciles hourly, so a
	 * small difference is normal. A larger one means updates are being lost.
	 */
	private static function driftTolerance( int $wikiPages ): int {
		return max( 5, intdiv( $wikiPages, 1000 ) );
	}

	/**
	 * @return array<int,int> Non-redirect pages by namespace
	 */
	private function wikiPageCounts(): array {
		$rows = $this->connectionProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'pages' => 'COUNT(*)' ] )
			->from( 'page' )
			->where( [ 'page_is_redirect' => 0 ] )
			->groupBy( 'page_namespace' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$counts = [];
		foreach ( $rows as $row ) {
			$counts[(int)$row->page_namespace] = (int)$row->pages;
		}
		return $counts;
	}

	/**
	 * @param array<int,int> $wikiPages
	 * @param bool $indexAvailable
	 * @return array[] Each with `namespace`, `wikipages` and `documents` (null when unknown)
	 */
	private function namespaceCounts( array $wikiPages, bool $indexAvailable ): array {
		$documents = [];
		if ( $indexAvailable ) {
			try {
				$result = $this->client->search(
					$this->indexNames->pages(),
					[ 'q' => '', 'limit' => 0, 'facets' => [ 'namespace' ] ],
					Client::SEARCH_TIMEOUT
				);
				$documents = $result['facetDistribution']['namespace'] ?? [];
			} catch ( MeiliSearchException ) {
				$indexAvailable = false;
			}
		}

		$namespaces = array_keys( $wikiPages + $documents );
		sort( $namespaces );
		$counts = [];
		foreach ( $namespaces as $namespace ) {
			$counts[] = [
				'namespace' => (int)$namespace,
				'wikipages' => $wikiPages[$namespace] ?? 0,
				'documents' => $indexAvailable ? ( $documents[$namespace] ?? 0 ) : null,
			];
		}
		return $counts;
	}

	/**
	 * @param array<string,array> $indexStats
	 * @return array[] Each with `uid`, `documents`, `bytes` and `indexing`
	 */
	private function describeIndexes( array $indexStats ): array {
		$indexes = [];
		foreach ( $indexStats as $uid => $stats ) {
			$indexes[] = [
				'uid' => (string)$uid,
				'documents' => $stats['numberOfDocuments'],
				'bytes' => $stats['indexSize'] ?? null,
				'indexing' => $stats['isIndexing'],
			];
		}
		return $indexes;
	}

	/**
	 * @param MeiliSearchException|string $error
	 * @return string The text without the API key and without credentials in URLs
	 */
	private function redact( MeiliSearchException|string $error ): string {
		$text = is_string( $error ) ? $error : $error->getMessage();
		$key = $this->config->get( 'MeiliSearchApiKey' );
		if ( $key !== null && $key !== '' ) {
			$text = str_replace( $key, '[key]', $text );
		}
		return preg_replace( '#(\w+://)[^/\s@]+@#', '$1', $text );
	}

	private static function isoTime( int|float|null $unixTime ): ?string {
		return $unixTime === null ? null : ConvertibleTimestamp::convert( TS_ISO_8601, (int)$unixTime );
	}
}
