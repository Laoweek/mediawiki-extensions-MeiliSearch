<?php

namespace MediaWiki\Extension\MeiliSearch;

use JobQueueGroup;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\MeiliSearch\Document\DocumentBuilder;
use MediaWiki\Extension\MeiliSearch\Document\IncomingLinks;
use MediaWiki\Extension\MeiliSearch\Job\UpdateJob;
use MediaWiki\Page\PageReference;
use MediaWiki\Parser\ParserOutput;
use Psr\Log\LoggerInterface;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Writes page documents to the indexes: live updates after edits, and batches for Sync.
 */
class Indexer {
	private Client $client;
	private IndexState $indexState;
	private DocumentBuilder $documentBuilder;
	private IncomingLinks $incomingLinks;
	private IConnectionProvider $connectionProvider;
	private JobQueueGroup $jobQueueGroup;
	private LoggerInterface $logger;

	public function __construct(
		Client $client,
		IndexState $indexState,
		DocumentBuilder $documentBuilder,
		IncomingLinks $incomingLinks,
		IConnectionProvider $connectionProvider,
		JobQueueGroup $jobQueueGroup,
		LoggerInterface $logger
	) {
		$this->client = $client;
		$this->indexState = $indexState;
		$this->documentBuilder = $documentBuilder;
		$this->incomingLinks = $incomingLinks;
		$this->connectionProvider = $connectionProvider;
		$this->jobQueueGroup = $jobQueueGroup;
		$this->logger = $logger;
	}

	/**
	 * After the response is sent, indexes the page from the output the caller already rendered.
	 * Falls back to a job when there is no HTML or anything fails.
	 */
	public function indexAfterSend( int $pageId, ParserOutput $parserOutput ): void {
		if ( !$parserOutput->hasText() ) {
			$this->queue( $pageId );
			return;
		}
		DeferredUpdates::addCallableUpdate( function () use ( $pageId, $parserOutput ) {
			$this->runOrQueue( $pageId, fn () => $this->index( [ $pageId ], [ $pageId => $parserOutput ] ) );
		} );
	}

	/**
	 * After the response is sent, removes the page's documents. Falls back to a job on failure.
	 */
	public function deleteAfterSend( int $pageId ): void {
		DeferredUpdates::addCallableUpdate( function () use ( $pageId ) {
			$this->runOrQueue( $pageId, function () use ( $pageId ) {
				$this->delete( [ $pageId ] );
				return [];
			} );
		} );
	}

	/**
	 * After the response is sent, updates the link counts of the pages that an edit added links
	 * to or removed links from. A failure is only logged: Sync's reconcile repairs the counts.
	 *
	 * @param PageReference[] $targets Link targets whose number of incoming links changed
	 */
	public function updateLinkCountsAfterSend( array $targets ): void {
		DeferredUpdates::addCallableUpdate( function () use ( $targets ) {
			$indexes = $this->indexState->writeTargets()['pages'];
			if ( !$indexes ) {
				return;
			}
			try {
				$counts = $this->incomingLinks->countTargets(
					$targets, $this->connectionProvider->getPrimaryDatabase() );
				$documents = [];
				foreach ( $counts as $pageId => $links ) {
					$documents[] = IncomingLinks::linkFields( $pageId, $links );
				}
				foreach ( $documents ? $indexes : [] as $index ) {
					$this->client->updateDocuments( $index, $documents );
				}
			} catch ( Throwable $e ) {
				$this->logger->warning( 'Could not update link counts, the next reconcile repairs them', [
					'exception' => $e,
				] );
			}
		} );
	}

	public function queue( int $pageId ): void {
		$this->jobQueueGroup->lazyPush( UpdateJob::newSpec( $pageId ) );
	}

	/**
	 * Writes the documents of pages to every write target without waiting for Meilisearch.
	 * Pages that are gone or are redirects lose their documents. Does nothing before the first
	 * build starts, because that build indexes everything.
	 *
	 * @param int[] $pageIds
	 * @param ParserOutput[] $parserOutputs Outputs already rendered, by page ID
	 * @return int[] Pages whose documents could not be built
	 */
	public function index( array $pageIds, array $parserOutputs = [] ): array {
		$targets = $this->indexState->writeTargets();
		if ( !$targets['pages'] ) {
			return [];
		}
		$built = $this->documentBuilder->build(
			$pageIds, $parserOutputs, $this->connectionProvider->getPrimaryDatabase() );
		$this->write( $built, $targets );
		return $built['failed'];
	}

	/**
	 * @param int[] $pageIds
	 */
	public function delete( array $pageIds ): void {
		$this->write( [ 'documents' => [], 'absent' => $pageIds ], $this->indexState->writeTargets() );
	}

	/**
	 * Renders pages and builds their documents, reading from a replica.
	 *
	 * @param int[] $pageIds
	 * @return array{documents: array, absent: int[], failed: int[]} See DocumentBuilder::build()
	 */
	public function prepare( array $pageIds ): array {
		return $this->documentBuilder->build( $pageIds, [], $this->connectionProvider->getReplicaDatabase() );
	}

	/**
	 * Sends documents that prepare() built to the given indexes without waiting for Meilisearch,
	 * so the caller can render more pages while Meilisearch indexes these.
	 *
	 * @param array $built One result of prepare(), or several merged
	 * @param array{pages: string[], sections: string[]} $targets
	 * @return array[] The enqueued tasks
	 */
	public function send( array $built, array $targets ): array {
		return $this->write( $built, $targets );
	}

	/**
	 * Waits until Meilisearch has processed tasks that send() enqueued.
	 *
	 * @param array[] $tasks
	 * @param float $timeout Seconds to wait for each task
	 */
	public function settle( array $tasks, float $timeout ): void {
		$this->waitForAll( $tasks, $timeout );
	}

	/**
	 * Renders pages and writes their documents to the given indexes, then waits for Meilisearch.
	 *
	 * @param int[] $pageIds
	 * @param array{pages: string[], sections: string[]} $targets
	 * @param float $timeout Seconds to wait for each task
	 * @return int[] Pages whose documents could not be built
	 */
	public function indexInto( array $pageIds, array $targets, float $timeout ): array {
		$built = $this->documentBuilder->build( $pageIds, [], $this->connectionProvider->getReplicaDatabase() );
		$this->waitForAll( $this->write( $built, $targets ), $timeout );
		return $built['failed'];
	}

	/**
	 * Removes the documents of pages from the given indexes, then waits for Meilisearch.
	 *
	 * @param int[] $pageIds
	 * @param array{pages: string[], sections: string[]} $targets
	 */
	public function deleteFrom( array $pageIds, array $targets, float $timeout ): void {
		$this->waitForAll( $this->write( [ 'documents' => [], 'absent' => $pageIds ], $targets ), $timeout );
	}

	/**
	 * @param array $built Result of DocumentBuilder::build()
	 * @param array{pages: string[], sections: string[]} $targets
	 * @return array[] The enqueued tasks
	 */
	private function write( array $built, array $targets ): array {
		$pageDocuments = array_column( $built['documents'], 'page' );
		$sectionDocuments = array_merge( [], ...array_column( $built['documents'], 'sections' ) );
		$absent = $built['absent'];
		$replaced = array_merge( array_keys( $built['documents'] ), $absent );

		$tasks = [];
		foreach ( $targets['pages'] as $index ) {
			if ( $pageDocuments ) {
				$tasks[] = $this->client->addDocuments( $index, $pageDocuments );
			}
			if ( $absent ) {
				$tasks[] = $this->client->deleteByFilter( $index, self::inFilter( 'id', $absent ) );
			}
		}
		foreach ( $targets['sections'] as $index ) {
			// A page can have fewer sections than before, so drop all of its old ones first.
			if ( $replaced ) {
				$tasks[] = $this->client->deleteByFilter( $index, self::inFilter( 'page_id', $replaced ) );
			}
			if ( $sectionDocuments ) {
				$tasks[] = $this->client->addDocuments( $index, $sectionDocuments );
			}
		}
		return $tasks;
	}

	private function waitForAll( array $tasks, float $timeout ): void {
		foreach ( $tasks as $task ) {
			$this->client->waitForTask( $task, $timeout );
		}
	}

	/**
	 * @param int $pageId
	 * @param callable(): int[] $write Returns the pages it could not index
	 */
	private function runOrQueue( int $pageId, callable $write ): void {
		try {
			$failed = $write();
		} catch ( Throwable $e ) {
			$this->logger->warning( 'Search index update of page {pageId} failed, queued a job instead', [
				'pageId' => $pageId,
				'exception' => $e,
			] );
			$failed = [ $pageId ];
		}
		if ( $failed ) {
			$this->queue( $pageId );
		}
	}

	/**
	 * @param string $field
	 * @param int[] $ids
	 */
	private static function inFilter( string $field, array $ids ): string {
		return "$field IN [" . implode( ', ', array_map( 'intval', $ids ) ) . ']';
	}
}
