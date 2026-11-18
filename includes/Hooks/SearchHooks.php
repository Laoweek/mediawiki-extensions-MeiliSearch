<?php

namespace MediaWiki\Extension\MeiliSearch\Hooks;

use MediaWiki\Config\Config;
use MediaWiki\Extension\MeiliSearch\Client;
use MediaWiki\Extension\MeiliSearch\IndexNames;
use MediaWiki\Extension\MeiliSearch\IndexState;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Search\Backend;
use MediaWiki\Extension\MeiliSearch\Search\Breaker;
use MediaWiki\Extension\MeiliSearch\Search\Filter;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\PageProps;
use MediaWiki\Rest\Hook\SearchResultProvideDescriptionHook;
use MediaWiki\Search\Hook\SearchGetNearMatchHook;
use MediaWiki\Title\Title;
use Psr\Log\LoggerInterface;

class SearchHooks implements SearchGetNearMatchHook, SearchResultProvideDescriptionHook {
	private Client $client;
	private IndexNames $indexNames;
	private IndexState $indexState;
	private LanguageProfile $languageProfile;
	private Breaker $breaker;
	private Config $config;
	private PageProps $pageProps;
	private LoggerInterface $logger;
	/** @var array<string,true> Name lookups already made in this request */
	private array $lookedUp = [];
	/** @var array<string,true> */
	private array $loggedReasons = [];

	public function __construct(
		Client $client,
		IndexNames $indexNames,
		IndexState $indexState,
		LanguageProfile $languageProfile,
		Breaker $breaker,
		Config $config,
		PageProps $pageProps
	) {
		$this->client = $client;
		$this->indexNames = $indexNames;
		$this->indexState = $indexState;
		$this->languageProfile = $languageProfile;
		$this->breaker = $breaker;
		$this->config = $config;
		$this->pageProps = $pageProps;
		$this->logger = LoggerFactory::getInstance( 'MeiliSearch' );
	}

	/**
	 * Called for Enter in the search box after core found no page by exact title or simple
	 * case changes. Goes to the page whose folded name (case, width, spacing, punctuation,
	 * language variant, romanisation) equals the folded term, when exactly one page has it.
	 * Core calls this once per language variant of the term.
	 *
	 * @param string $term
	 * @param Title|null &$title
	 * @return bool
	 */
	public function onSearchGetNearMatch( $term, &$title ) {
		$target = Title::newFromText( $term );
		if ( !$target ) {
			return true;
		}
		$namespace = $target->getNamespace() === NS_MEDIA ? NS_FILE : $target->getNamespace();
		if ( $namespace < 0 ) {
			return true;
		}

		$text = $namespace === NS_MAIN ? $term : $target->getText();
		$key = $this->languageProfile->foldKey( $text );
		$namespaces = $namespace === NS_MAIN
			? $this->config->get( MainConfigNames::ContentNamespaces )
			: [ $namespace ];
		$lookup = implode( ',', $namespaces ) . '|' . $key;
		if ( $key === '' || isset( $this->lookedUp[$lookup] ) ) {
			return true;
		}
		$this->lookedUp[$lookup] = true;

		// The loose key can equal the key, as for text typed without accents, but the pages' loose
		// keys differ from their keys.
		$found = $this->findUniqueName( $key, $namespaces )
			?? $this->findUniqueName( $this->languageProfile->looseKey( $text ), $namespaces, 'name_loose_keys' )
			?? $this->findUniqueSection( $key, $this->languageProfile->codeKey( $text ), $namespaces );
		if ( $found === null ) {
			return true;
		}
		Backend::announce( Backend::MEILISEARCH );
		$title = $found;
		return false;
	}

	/**
	 * Fills descriptions other extensions left empty from the configured page property.
	 *
	 * @param array $pageIdentities Page ID => page
	 * @param array &$descriptions Page ID => description or null
	 */
	public function onSearchResultProvideDescription( array $pageIdentities, &$descriptions ) {
		$property = $this->config->get( 'MeiliSearchDescriptionProperty' );
		if ( $property === null || $property === '' ) {
			return;
		}
		$missing = [];
		foreach ( $pageIdentities as $pageId => $page ) {
			if ( ( $descriptions[$pageId] ?? null ) === null ) {
				$missing[$pageId] = $page;
			}
		}
		if ( !$missing ) {
			return;
		}
		foreach ( $this->pageProps->getProperties( $missing, $property ) as $pageId => $value ) {
			if ( is_string( $value ) && $value !== '' ) {
				$descriptions[$pageId] = $value;
			}
		}
	}

	/**
	 * @param string $key Folded name
	 * @param int[] $namespaces
	 * @param string $field `name_keys`, or `name_loose_keys` for a key without accents
	 * @return Title|null The only existing page with this name key
	 */
	private function findUniqueName( string $key, array $namespaces, string $field = 'name_keys' ): ?Title {
		$hits = $this->lookUp( $this->indexNames->pages(), Filter::equals( $field, $key ), $namespaces,
			[ 'attributesToRetrieve' => [ 'namespace', 'title' ], 'limit' => 2 ] );
		if ( $hits === null || count( $hits ) !== 1 ) {
			return null;
		}
		$title = Title::makeTitleSafe( (int)$hits[0]['namespace'], (string)$hits[0]['title'] );
		return $title && $title->exists() ? $title : null;
	}

	/**
	 * @param string $key Folded query, matched against whole headings of two or more characters
	 * @param string|null $codeKey The query as a code, matched against codes that start headings
	 * @param int[] $namespaces
	 * @return Title|null The section, when every section with these keys is on one existing page
	 */
	private function findUniqueSection( string $key, ?string $codeKey, array $namespaces ): ?Title {
		$keys = array_filter( [ mb_strlen( $key ) > 1 ? $key : null, $codeKey ] );
		if ( !$keys ) {
			return null;
		}
		$keyFilter = '(' . implode( ' OR ', array_map(
			static fn ( string $headingKey ) => Filter::equals( 'heading_keys', $headingKey ), $keys ) ) . ')';
		// One hit per page, so a second hit means a second page.
		$hits = $this->lookUp( $this->indexNames->sections(), $keyFilter, $namespaces,
			[ 'attributesToRetrieve' => [ 'page_id', 'anchor' ], 'distinct' => 'page_id', 'limit' => 2 ] );
		if ( !$hits || count( $hits ) !== 1 ) {
			return null;
		}
		$page = Title::newFromID( (int)$hits[0]['page_id'] );
		return $page && $hits[0]['anchor'] !== '' ? $page->createFragmentTarget( (string)$hits[0]['anchor'] ) : null;
	}

	/**
	 * Documents that match a key filter.
	 *
	 * @param string $index
	 * @param string $keyFilter Meilisearch filter on a key field
	 * @param int[] $namespaces
	 * @param array $parameters Further search parameters, at least attributesToRetrieve and limit
	 * @return array[]|null Null when Meilisearch cannot be asked now
	 */
	private function lookUp( string $index, string $keyFilter, array $namespaces, array $parameters ): ?array {
		if ( $this->breaker->isOpen() ) {
			$this->logSkipped( 'circuit breaker open' );
			return null;
		}
		$locale = $this->languageProfile->locale();
		try {
			if ( !$this->indexState->isReady() ) {
				$this->logSkipped( 'index not ready' );
				return null;
			}
			return $this->client->search( $index, [
				'q' => '',
				'filter' => [ $keyFilter, Filter::in( 'namespace', $namespaces ) ],
			] + $parameters + ( $locale === null ? [] : [ 'locales' => [ $locale ] ] ),
				Client::COMPLETION_TIMEOUT )['hits'];
		} catch ( MeiliSearchException $e ) {
			$this->breaker->recordFailure( $e );
			$this->logSkipped( $e->getMessage() );
			return null;
		}
	}

	private function logSkipped( string $reason ): void {
		if ( isset( $this->loggedReasons[$reason] ) ) {
			return;
		}
		$this->loggedReasons[$reason] = true;
		$this->logger->warning( 'Meilisearch did not answer a go search: {reason}', [
			'surface' => 'go',
			'reason' => $reason,
			'fallback' => false,
		] );
	}
}
