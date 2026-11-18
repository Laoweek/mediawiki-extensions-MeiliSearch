<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * Circuit breaker kept in the local server cache: when Meilisearch cannot be reached, or keeps
 * timing out, searches on this server go to the database for 30 seconds instead of waiting for
 * Meilisearch timeouts.
 */
class Breaker {
	private const OPEN_SECONDS = 30;
	/**
	 * A busy server, for example while it indexes a build, answers a few requests late. Only
	 * this many timeouts within TIMEOUT_WINDOW seconds open the breaker, so one late answer does
	 * not send every search on this server to the database.
	 */
	private const TIMEOUTS_TO_OPEN = 3;
	private const TIMEOUT_WINDOW = 30;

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
	 * Trips the breaker when the failure means the backend is unusable: at once when it cannot
	 * be reached or fails, after repeated timeouts when it is slow. Rejected requests
	 * (`invalid_*` codes) do not trip it, so one malformed query cannot switch every search
	 * on this server to the database.
	 */
	public function recordFailure( MeiliSearchException $e ): void {
		$code = $e->getMeiliCode();
		if ( $code !== null && str_starts_with( $code, 'invalid_' ) ) {
			return;
		}
		if ( $e->isTimeout() ) {
			$timeouts = $this->cache->incrWithInit( $this->key( 'timeouts' ), self::TIMEOUT_WINDOW );
			if ( $timeouts !== false && $timeouts < self::TIMEOUTS_TO_OPEN ) {
				return;
			}
		}
		$this->trip( $e->getMessage() );
	}

	private function key( string $what = 'open' ): string {
		return $this->cache->makeKey( 'meilisearch-breaker', $what, $this->indexNames->prefix() );
	}
}
