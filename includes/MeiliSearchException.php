<?php

namespace MediaWiki\Extension\MeiliSearch;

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
}
