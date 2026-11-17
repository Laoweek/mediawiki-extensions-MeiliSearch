<?php

namespace MediaWiki\Extension\MeiliSearch;

use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Document\DocumentBuilder;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;

/**
 * Settings of the pages and sections indexes, and the hash that tells Sync when
 * the indexes must be rebuilt.
 */
class Schema {
	/** The fields completion searches: names only, never body text. */
	public const NAME_ATTRIBUTES = [
		'title', 'display_title', 'redirects', 'name_variants', 'name_chars', 'name_latin', 'name_initials',
	];

	private const EQUALITY_FILTER = [
		'facetSearch' => false,
		'filter' => [ 'equality' => true, 'comparison' => false ],
	];

	private Config $config;
	private LanguageProfile $languageProfile;

	public function __construct( Config $mainConfig, LanguageProfile $languageProfile ) {
		$this->config = $mainConfig;
		$this->languageProfile = $languageProfile;
	}

	public function pageSettings(): array {
		$settings = [
			// Names first: a match in an earlier attribute ranks higher (attributeRank).
			'searchableAttributes' => array_merge( self::NAME_ATTRIBUTES, [
				'defaultsort', 'heading', 'opening_text', 'category', 'text', 'auxiliary_text', 'file_text',
			] ),
			'displayedAttributes' => [
				'id', 'namespace', 'title', 'display_title', 'redirects', 'touched', 'created', 'bytes', 'words',
				'category',
			],
			'rankingRules' => [
				'words', 'proximity', 'attributeRank', 'typo', 'sort', 'wordPosition', 'rank:desc', 'exactness',
			],
			'typoTolerance' => [ 'disableOnNumbers' => true ],
			'filterableAttributes' => [ [
				// title_key also serves STARTS WITH, which needs only equality.
				'attributePatterns' => [ 'id', 'namespace', 'category', 'name_keys', 'title_key' ],
				'features' => self::EQUALITY_FILTER,
			] ],
			'sortableAttributes' => [ 'touched', 'created' ],
			'pagination' => [ 'maxTotalHits' => 1000 ],
		] + $this->localizedAttributes();
		return array_replace( $settings, $this->config->get( 'MeiliSearchSettings' ) );
	}

	public function sectionSettings(): array {
		return [
			'searchableAttributes' => [ 'heading', 'text' ],
			'displayedAttributes' => [ 'id', 'page_id', 'n', 'heading', 'anchor', 'text' ],
			'filterableAttributes' => [ [
				'attributePatterns' => [ 'page_id', 'namespace', 'n', 'heading_keys' ],
				'features' => self::EQUALITY_FILTER,
			] ],
			'proximityPrecision' => 'byAttribute',
		] + $this->localizedAttributes();
	}

	/**
	 * @return string Changes whenever documents or settings built today differ from those
	 *  of an index built with another configuration or extension version
	 */
	public function hash(): string {
		$inputs = [
			$this->pageSettings(),
			$this->sectionSettings(),
			DocumentBuilder::VERSION,
			$this->config->get( 'MeiliSearchExcludeSelectors' ),
			$this->config->get( 'MeiliSearchCategoryRanks' ),
			$this->config->get( 'LanguageCode' ),
		];
		return substr( sha1( json_encode( $inputs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ), 0, 12 );
	}

	private function localizedAttributes(): array {
		$locale = $this->languageProfile->locale();
		if ( $locale === null ) {
			return [];
		}
		return [ 'localizedAttributes' => [ [ 'attributePatterns' => [ '*' ], 'locales' => [ $locale ] ] ] ];
	}
}
