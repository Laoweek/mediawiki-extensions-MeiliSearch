<?php

namespace MediaWiki\Extension\MeiliSearch;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use RuntimeException;
use Throwable;

/**
 * A failed Meilisearch call: no connection, an HTTP error, invalid JSON or a failed task.
 */
class MeiliSearchException extends RuntimeException {
	private ?string $meiliCode;

	public function __construct( string $message, ?string $meiliCode = null, ?Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->meiliCode = $meiliCode;
	}

	/**
	 * @return string|null The error code Meilisearch returned, for example `index_not_found`
	 */
	public function getMeiliCode(): ?string {
		return $this->meiliCode;
	}

	/**
	 * Whether the call ran out of time, which a busy server causes now and then, as opposed to
	 * a server that cannot be reached or rejects the call.
	 */
	public function isTimeout(): bool {
		$previous = $this->getPrevious();
		$context = $previous instanceof ConnectException || $previous instanceof RequestException
			? $previous->getHandlerContext()
			: [];
		// cURL error 28 (CURLE_OPERATION_TIMEDOUT, a constant only ext-curl defines). Its message says
		// "Connection timed out" or "Resolving timed out" when the connect timeout ended, so the
		// server cannot be reached, and "Operation timed out" when the whole call ran out of time,
		// also while a busy server had not yet accepted the connection. Suggestions have equal
		// connect and overall timeouts, so their connect time says nothing about which it was.
		$error = (string)( $context['error'] ?? '' );
		return ( $context['errno'] ?? null ) === 28
			&& !str_starts_with( $error, 'Connection timed out' )
			&& !str_starts_with( $error, 'Resolving timed out' );
	}
}
