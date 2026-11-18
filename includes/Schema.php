<?php

namespace MediaWiki\Extension\MeiliSearch;

use Composer\InstalledVersions;
use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Document\DocumentBuilder;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\Search\StemmedNames;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\MainConfigNames;

/**
 * Settings of the pages and sections indexes, and the hash that tells Sync when
 * the indexes must be rebuilt.
 */
class Schema {
	/**
	 * The fields completion searches: names only, never body text. Pinyin initials come before
	 * full pinyin, so typed initials beat a typo in the start of another name's pinyin.
	 */
	public const NAME_ATTRIBUTES = [
		'title', 'display_title', 'redirects', 'name_variants', 'name_chars', 'name_initials', 'name_latin',
	];

	/**
	 * Digits must match exactly. Words of 4 letters allow one typo, one less than Meilisearch's
	 * default, because short names and words such as "Forh" for "Forth" were found by nothing.
	 */
	public const TYPO_TOLERANCE = [
		'disableOnNumbers' => true,
		'minWordSizeForTypos' => [ 'oneTypo' => 4, 'twoTypos' => 9 ],
	];

	private const EQUALITY_FILTER = [
		'facetSearch' => false,
		'filter' => [ 'equality' => true, 'comparison' => false ],
	];

	private Config $config;
	private LanguageProfile $languageProfile;
	private HookContainer $hookContainer;

	public function __construct( Config $mainConfig, LanguageProfile $languageProfile, HookContainer $hookContainer ) {
		$this->config = $mainConfig;
		$this->languageProfile = $languageProfile;
		$this->hookContainer = $hookContainer;
	}

	public function pageSettings(): array {
		$settings = [
			// Names first: a match in an earlier attribute ranks higher (attributeRank). Stems come
			// before them, so a stemmed match scores like a title match, and only the stemmed
			// query searches them (defaultSearchOn()).
			'searchableAttributes' => array_merge(
				$this->languageProfile->stemsNames() ? [ StemmedNames::ATTRIBUTE ] : [],
				self::NAME_ATTRIBUTES,
				[ 'defaultsort', 'heading', 'opening_text', 'category', 'text', 'auxiliary_text', 'file_text' ]
			),
			'displayedAttributes' => [
				'id', 'namespace', 'title', 'display_title', 'redirects', 'touched', 'created', 'bytes', 'words',
				'category', 'links',
			],
			'rankingRules' => [
				'words', 'proximity', 'attributeRank', 'typo', 'sort', 'wordPosition', 'rank:desc', 'exactness',
				// Among matches that are equally good by every other rule, the most linked page first.
				'links:desc',
			],
			// Initials are abbreviations, so a typo in them stands for some other name. A typo in a
			// stem would stand for some other word.
			'typoTolerance' => self::TYPO_TOLERANCE + [ 'disableOnAttributes' => array_merge(
				[ 'name_initials' ],
				$this->languageProfile->stemsNames() ? [ StemmedNames::ATTRIBUTE ] : []
			) ],
			'filterableAttributes' => [ [
				// title_key also serves STARTS WITH, which needs only equality.
				'attributePatterns' => [
					'id', 'namespace', 'category', 'templates', 'outgoing_links', 'language', 'content_model',
					'name_keys', 'name_loose_keys', 'title_key',
				],
				'features' => self::EQUALITY_FILTER,
			] ],
			'sortableAttributes' => [ 'touched', 'created' ],
			'pagination' => [ 'maxTotalHits' => 1000 ],
		] + $this->localizedAttributes();
		return array_replace( $settings, $this->config->get( 'MeiliSearchSettings' ) );
	}

	/**
	 * @return string[] The attributes a search of the pages index covers when it names none:
	 *  every searchable one but the stems. Also without stemming, because an index built with
	 *  stems keeps them first until Sync has swapped in its rebuild.
	 */
	public function defaultSearchOn(): array {
		$searchable = $this->pageSettings()['searchableAttributes'];
		return array_values( array_diff( $searchable, [ StemmedNames::ATTRIBUTE ] ) );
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
			// The same as the pages index, so a snippet highlights the words a page matched.
			'typoTolerance' => self::TYPO_TOLERANCE,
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
			// What else shapes the documents: name variants, ignored headings and the parser
			$this->config->get( MainConfigNames::DisableLangConversion ),
			$this->config->get( MainConfigNames::DisableTitleConversion ),
			$this->hookContainer->getHandlerDescriptions( 'MeiliSearchNameVariants' ),
			$this->ignoredHeadings(),
			implode( '.', array_slice( explode( '.', MW_VERSION ), 0, 2 ) ),
			$this->pinyinVersion(),
			$this->languageProfile->stemsNames() ? InstalledVersions::getVersion( 'wamania/php-stemmer' ) : null,
		];
		return substr( sha1( json_encode( $inputs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ), 0, 12 );
	}

	private function ignoredHeadings(): ?string {
		$message = wfMessage( 'search-ignored-headings' )->inContentLanguage();
		return $message->isDisabled() ? null : $message->plain();
	}

	/**
	 * @return string|null The version of the library that romanizes names, on Chinese wikis
	 */
	private function pinyinVersion(): ?string {
		$language = explode( '-', $this->config->get( MainConfigNames::LanguageCode ) )[0];
		if ( $language !== 'zh' || !InstalledVersions::isInstalled( 'overtrue/pinyin' ) ) {
			return null;
		}
		return InstalledVersions::getVersion( 'overtrue/pinyin' );
	}

	private function localizedAttributes(): array {
		$locale = $this->languageProfile->locale();
		if ( $locale === null ) {
			return [];
		}
		return [ 'localizedAttributes' => [ [ 'attributePatterns' => [ '*' ], 'locales' => [ $locale ] ] ] ];
	}
}
