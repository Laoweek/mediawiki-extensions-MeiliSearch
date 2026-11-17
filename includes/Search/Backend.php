<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Context\RequestContext;

/**
 * Tells clients and logs which backend answered a search, through a response header.
 */
final class Backend {
	public const HEADER = 'X-Search-Backend';
	public const MEILISEARCH = 'meilisearch';
	public const DATABASE = 'database';

	private static ?string $last = null;

	public static function announce( string $backend ): void {
		self::$last = $backend;
		RequestContext::getMain()->getRequest()->response()->header( self::HEADER . ': ' . $backend );
	}

	/**
	 * The backend that answered the latest search in this process, for command-line tools,
	 * which have no response headers.
	 */
	public static function last(): ?string {
		return self::$last;
	}
}
