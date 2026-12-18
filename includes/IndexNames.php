<?php

namespace MediaWiki\Extension\MeiliSearch;

/**
 * Names of this wiki's indexes. A per-wiki prefix lets several wikis share one server.
 */
class IndexNames {
	private readonly string $prefix;

	public function __construct( string $prefix ) {
		$this->prefix = preg_replace( '/[^A-Za-z0-9_-]/', '_', $prefix );
	}

	public function prefix(): string {
		return $this->prefix;
	}

	public function pages(): string {
		return "{$this->prefix}_pages";
	}

	public function sections(): string {
		return "{$this->prefix}_sections";
	}

	public function meta(): string {
		return "{$this->prefix}_meta";
	}

	public function misses(): string {
		return "{$this->prefix}_misses";
	}

	/**
	 * @return string The index a full build writes into before it is swapped with $index
	 */
	public function next( string $index ): string {
		return "{$index}_next";
	}
}
