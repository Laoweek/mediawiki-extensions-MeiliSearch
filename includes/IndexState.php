<?php

namespace MediaWiki\Extension\MeiliSearch;

use Wikimedia\ObjectCache\BagOStuff;

/**
 * Lifecycle state of this wiki's indexes, kept as one document in the meta index.
 * Only Sync\Syncer writes it. Readers see changes after at most CACHE_TTL seconds,
 * and Sync waits that long around a build so no server writes to the wrong indexes.
 *
 * Shape: schema (hash of the active indexes or null), ready (the active indexes are complete),
 * building (null or schema, cursor, total, done, started), swappedAt, lastSync, lastReconcile,
 * reconcileCursor, lastError, failedSchema.
 */
class IndexState {
	/** Seconds to wait for a saved state, as long as Sync waits for its other tasks. */
	private const SAVE_TIMEOUT = 120.0;
	public const CACHE_TTL = 30;

	private const DOCUMENT_ID = 'state';

	private const DEFAULTS = [
		'schema' => null,
		'ready' => false,
		'building' => null,
		// Time of a swap whose old indexes, now under the _next names, are not deleted yet.
		'swappedAt' => null,
		'lastSync' => null,
		'lastReconcile' => null,
		// Last page ID that a paused reconcile got to, where the next run goes on.
		'reconcileCursor' => null,
		'lastError' => null,
		// Schema of a build that failed for too many pages, which Sync does not retry by itself.
		'failedSchema' => null,
	];

	private Client $client;
	private IndexNames $indexNames;
	private BagOStuff $cache;

	public function __construct( Client $client, IndexNames $indexNames, BagOStuff $localServerCache ) {
		$this->client = $client;
		$this->indexNames = $indexNames;
		$this->cache = $localServerCache;
	}

	/**
	 * @throws MeiliSearchException When the state cannot be read
	 */
	public function get(): array {
		return $this->cache->getWithSetCallback(
			$this->cacheKey(),
			self::CACHE_TTL,
			fn () => $this->fetch()
		);
	}

	/**
	 * @return bool Whether the active indexes are complete and searchable. They stay searchable
	 *  while a build for a newer schema runs.
	 */
	public function isReady(): bool {
		return $this->get()['ready'];
	}

	/**
	 * @return array{pages: string[], sections: string[]} Indexes that live updates must write to:
	 *  the active ones once they exist, plus the ones a running build fills
	 */
	public function writeTargets(): array {
		$state = $this->get();
		$targets = [ 'pages' => [], 'sections' => [] ];
		if ( $state['ready'] || $state['building'] ) {
			$targets['pages'][] = $this->indexNames->pages();
			$targets['sections'][] = $this->indexNames->sections();
		}
		if ( $state['building'] ) {
			$targets['pages'][] = $this->indexNames->next( $this->indexNames->pages() );
			$targets['sections'][] = $this->indexNames->next( $this->indexNames->sections() );
		}
		return $targets;
	}

	/**
	 * Writes the whole state and waits until Meilisearch has stored it. Meilisearch processes
	 * tasks in order, so the wait includes tasks queued before, also those of other wikis on the
	 * same server.
	 */
	public function save( array $state ): void {
		$state = array_intersect_key( $state + self::DEFAULTS, self::DEFAULTS );
		$this->client->waitForTask(
			$this->client->addDocuments( $this->indexNames->meta(), [ [ 'id' => self::DOCUMENT_ID ] + $state ] ),
			self::SAVE_TIMEOUT
		);
		$this->cache->set( $this->cacheKey(), $state, self::CACHE_TTL );
	}

	public function invalidate(): void {
		$this->cache->delete( $this->cacheKey() );
	}

	private function fetch(): array {
		try {
			$document = $this->client->getDocument( $this->indexNames->meta(), self::DOCUMENT_ID );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() !== 'index_not_found' ) {
				throw $e;
			}
			$document = null;
		}
		return array_intersect_key( ( $document ?? [] ) + self::DEFAULTS, self::DEFAULTS );
	}

	private function cacheKey(): string {
		return $this->cache->makeKey( 'meilisearch-state', $this->indexNames->prefix() );
	}
}
