<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * Circuit breaker kept in the local server cache: after a backend failure, searches on this
 * server go to the database for 30 seconds instead of waiting for Meilisearch timeouts.
 */
class Breaker {
	private const OPEN_SECONDS = 30;

	private BagOStuff $cache;
	private IndexNames $indexNames;

	public function __construct( BagOStuff $localServerCache, IndexNames $indexNames ) {
		$this->cache = $localServerCache;
		$this->indexNames = $indexNames;
	}

	public function isOpen(): bool {
		return $this->cache->get( $this->key() ) !== false;
	}

	public function trip( string $reason ): void {
		$this->cache->set( $this->key(), $reason, self::OPEN_SECONDS );
	}

	public function reset(): void {
		$this->cache->delete( $this->key() );
	}

	/**
	 * Trips the breaker when the failure means the backend is unusable. Rejected requests
	 * (`invalid_*` codes) do not trip it, so one malformed query cannot switch every search
	 * on this server to the database.
	 */
	public function recordFailure( MeiliSearchException $e ): void {
		$code = $e->getMeiliCode();
		if ( $code !== null && str_starts_with( $code, 'invalid_' ) ) {
			return;
		}
		$this->trip( $e->getMessage() );
	}

	private function key(): string {
		return $this->cache->makeKey( 'meilisearch-breaker', $this->indexNames->prefix() );
	}
}
