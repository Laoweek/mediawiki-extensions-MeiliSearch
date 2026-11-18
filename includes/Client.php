<?php

namespace MediaWiki\Extension\MeiliSearch;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;

/**
 * The Meilisearch HTTP API calls this extension makes.
 * It uses Guzzle directly because MediaWiki's HTTP request classes send a body
 * only with POST, and Meilisearch takes settings by PATCH and partial updates by PUT.
 */
class Client {
	public const COMPLETION_TIMEOUT = 0.5;
	public const SEARCH_TIMEOUT = 2.0;
	public const WRITE_TIMEOUT = 10.0;
	public const CONNECT_TIMEOUT = 0.5;

	private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
		JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

	private HttpClient $http;

	public function __construct( string $url, ?string $apiKey ) {
		$headers = [ 'Content-Type' => 'application/json' ];
		if ( $apiKey !== null ) {
			$headers['Authorization'] = "Bearer $apiKey";
		}
		$this->http = new HttpClient( [
			'base_uri' => rtrim( $url, '/' ) . '/',
			'headers' => $headers,
			'connect_timeout' => self::CONNECT_TIMEOUT,
			'http_errors' => false,
			// The server is next to the wiki, never behind an outbound proxy.
			'proxy' => '',
		] );
	}

	public function search( string $index, array $query, float $timeout ): array {
		return $this->request( 'POST', $this->indexPath( $index, 'search' ), $query, $timeout );
	}

	/**
	 * @param array $body The whole /multi-search request, so federation works too
	 */
	public function multiSearch( array $body, float $timeout ): array {
		return $this->request( 'POST', 'multi-search', $body, $timeout );
	}

	/**
	 * @param string $index
	 * @param string $id
	 * @param string[] $fields Fields to return, all displayed fields when empty
	 * @return array|null Null when the document does not exist
	 */
	public function getDocument( string $index, string $id, array $fields = [] ): ?array {
		$path = $this->indexPath( $index, 'documents/' . rawurlencode( $id ) );
		if ( $fields ) {
			$path .= '?fields=' . rawurlencode( implode( ',', $fields ) );
		}
		try {
			return $this->request( 'GET', $path, null, self::SEARCH_TIMEOUT );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() === 'document_not_found' ) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * @param string $index
	 * @param array $params Body of POST /documents/fetch: fields, filter, ids, limit, offset
	 * @return array With results, offset, limit and total
	 */
	public function getDocuments( string $index, array $params ): array {
		return $this->request( 'POST', $this->indexPath( $index, 'documents/fetch' ), $params,
			self::WRITE_TIMEOUT );
	}

	public function addDocuments( string $index, array $documents ): array {
		return $this->request( 'POST', $this->indexPath( $index, 'documents' ), $documents,
			self::WRITE_TIMEOUT );
	}

	/**
	 * Changes fields of documents that exist and leaves the other fields. Never creates documents,
	 * so an update that races with a deletion or reaches a build before the page cannot leave a
	 * document with only these fields.
	 */
	public function updateDocuments( string $index, array $documents ): array {
		return $this->request( 'PUT', $this->indexPath( $index, 'documents?skipCreation=true' ), $documents,
			self::WRITE_TIMEOUT );
	}

	public function deleteDocument( string $index, string $id ): array {
		return $this->request( 'DELETE', $this->indexPath( $index, 'documents/' . rawurlencode( $id ) ),
			null, self::WRITE_TIMEOUT );
	}

	public function deleteByFilter( string $index, string $filter ): array {
		return $this->request( 'POST', $this->indexPath( $index, 'documents/delete' ),
			[ 'filter' => $filter ], self::WRITE_TIMEOUT );
	}

	public function createIndex( string $uid, string $primaryKey ): array {
		return $this->request( 'POST', 'indexes', [ 'uid' => $uid, 'primaryKey' => $primaryKey ],
			self::WRITE_TIMEOUT );
	}

	public function deleteIndex( string $uid ): array {
		return $this->request( 'DELETE', $this->indexPath( $uid ), null, self::WRITE_TIMEOUT );
	}

	public function indexExists( string $uid ): bool {
		return $this->getIndex( $uid ) !== null;
	}

	/**
	 * @return array|null The index's uid, primaryKey, createdAt and updatedAt, null when it does not
	 *  exist. A swap exchanges createdAt along with the documents.
	 */
	public function getIndex( string $uid ): ?array {
		try {
			return $this->request( 'GET', $this->indexPath( $uid ), null, self::SEARCH_TIMEOUT );
		} catch ( MeiliSearchException $e ) {
			if ( $e->getMeiliCode() === 'index_not_found' ) {
				return null;
			}
			throw $e;
		}
	}

	public function updateSettings( string $index, array $settings ): array {
		return $this->request( 'PATCH', $this->indexPath( $index, 'settings' ), $settings,
			self::WRITE_TIMEOUT );
	}

	/**
	 * @param array[] $pairs List of [ index, index ] pairs, swapped in one task
	 */
	public function swapIndexes( array $pairs ): array {
		$body = [];
		foreach ( $pairs as $pair ) {
			$body[] = [ 'indexes' => array_values( $pair ) ];
		}
		return $this->request( 'POST', 'swap-indexes', $body, self::WRITE_TIMEOUT );
	}

	/**
	 * Rewrites the index files without the free pages that many small writes leave behind.
	 */
	public function compact( string $index ): array {
		return $this->request( 'POST', $this->indexPath( $index, 'compact' ), null, self::WRITE_TIMEOUT );
	}

	public function stats( ?string $index = null ): array {
		$path = $index === null ? 'stats' : $this->indexPath( $index, 'stats' );
		return $this->request( 'GET', $path, null, self::SEARCH_TIMEOUT );
	}

	public function version(): array {
		return $this->request( 'GET', 'version', null, self::SEARCH_TIMEOUT );
	}

	/**
	 * @return bool Whether the server answered and reported itself available
	 */
	public function health(): bool {
		try {
			$health = $this->request( 'GET', 'health', null, self::SEARCH_TIMEOUT );
		} catch ( MeiliSearchException $e ) {
			return false;
		}
		return ( $health['status'] ?? null ) === 'available';
	}

	/**
	 * Waits until an enqueued task has finished.
	 *
	 * @param array $enqueued The response of the call that enqueued the task
	 * @param float $timeout Seconds to wait
	 * @return array The finished task
	 * @throws MeiliSearchException When the task failed, was canceled or is still running at the deadline
	 */
	public function waitForTask( array $enqueued, float $timeout ): array {
		$uid = $enqueued['taskUid'];
		$deadline = microtime( true ) + $timeout;
		$pause = 0.01;
		while ( true ) {
			$task = $this->request( 'GET', "tasks/$uid", null, self::SEARCH_TIMEOUT );
			if ( $task['status'] === 'succeeded' ) {
				return $task;
			}
			if ( $task['status'] === 'failed' || $task['status'] === 'canceled' ) {
				$error = $task['error'] ?? [];
				throw new MeiliSearchException(
					"Meilisearch task $uid ({$task['type']}) {$task['status']}: " .
						( $error['message'] ?? 'no message' ),
					$error['code'] ?? null
				);
			}
			if ( microtime( true ) + $pause > $deadline ) {
				throw new MeiliSearchException(
					"Meilisearch task $uid ({$task['type']}) still {$task['status']} after $timeout s" );
			}
			usleep( (int)( $pause * 1e6 ) );
			$pause = min( $pause * 2, 0.5 );
		}
	}

	private function indexPath( string $index, string $rest = '' ): string {
		$path = 'indexes/' . rawurlencode( $index );
		return $rest === '' ? $path : "$path/$rest";
	}

	private function request( string $method, string $path, ?array $body, float $timeout ): array {
		$options = [ 'timeout' => $timeout ];
		if ( $body !== null ) {
			$options['body'] = json_encode( $body, self::JSON_FLAGS );
		}
		try {
			$response = $this->http->request( $method, $path, $options );
		} catch ( GuzzleException $e ) {
			throw new MeiliSearchException(
				"Meilisearch $method $path failed: " . substr( $e->getMessage(), 0, 300 ), null, $e );
		}

		$content = (string)$response->getBody();
		try {
			$data = $content === '' ? [] : json_decode( $content, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			throw new MeiliSearchException(
				"Meilisearch $method $path returned invalid JSON (HTTP {$response->getStatusCode()})", null, $e );
		}

		$status = $response->getStatusCode();
		if ( $status >= 400 ) {
			throw new MeiliSearchException(
				"Meilisearch $method $path: HTTP $status: " . ( $data['message'] ?? substr( $content, 0, 300 ) ),
				$data['code'] ?? null
			);
		}
		return is_array( $data ) ? $data : [];
	}
}
