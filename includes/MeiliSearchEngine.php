<?php

namespace MediaWiki\Extension\MeiliSearch;

use MediaWiki\Cache\LinkBatchFactory;
use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\Search\Backend;
use MediaWiki\Extension\MeiliSearch\Search\Breaker;
use MediaWiki\Extension\MeiliSearch\Search\Correction;
use MediaWiki\Extension\MeiliSearch\Search\ExactNames;
use MediaWiki\Extension\MeiliSearch\Search\Filter;
use MediaWiki\Extension\MeiliSearch\Search\FullTextSearcher;
use MediaWiki\Extension\MeiliSearch\Search\Highlight;
use MediaWiki\Extension\MeiliSearch\Search\ParsedQuery;
use MediaWiki\Extension\MeiliSearch\Search\QueryParser;
use MediaWiki\Extension\MeiliSearch\Search\SearchResult;
use MediaWiki\Extension\MeiliSearch\Search\SearchResultSet;
use MediaWiki\Extension\MeiliSearch\Sync\SyncTrigger;
use MediaWiki\Language\Language;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use PaginatingSearchEngine;
use Psr\Log\LoggerInterface;
use SearchDatabase;
use SearchEngine;
use SearchEngineFactory;
use SearchSuggestion;
use SearchSuggestionSet;
use Wikimedia\ObjectFactory\ObjectFactory;

/**
 * Answers Special:Search, the search APIs, REST search and completion from Meilisearch.
 *
 * While Meilisearch fails, its circuit breaker is open or its index is still being built,
 * searches go to the database search engine MediaWiki would use without this extension,
 * when MeiliSearchFallback allows it. That engine's index is kept current through
 * SearchUpdate, which this class forwards to it.
 */
class MeiliSearchEngine extends SearchEngine implements PaginatingSearchEngine {
	/** Sort name => [ document field, descending ] */
	/** Results whose matched words may correct a misspelled query. */
	private const CORRECTION_HITS = 3;

	private const SORTS = [
		'last_edit_desc' => [ 'touched', true ],
		'last_edit_asc' => [ 'touched', false ],
		'create_timestamp_desc' => [ 'created', true ],
		'create_timestamp_asc' => [ 'created', false ],
	];

	private Client $client;
	private IndexNames $indexNames;
	private IndexState $indexState;
	private LanguageProfile $languageProfile;
	private Breaker $breaker;
	private SyncTrigger $syncTrigger;
	private Schema $schema;
	private Config $config;
	private Language $contentLanguage;
	private LinkBatchFactory $linkBatchFactory;
	private LoggerInterface $logger;
	private ?SearchEngine $databaseEngine = null;
	/** @var array<string,true> */
	private array $loggedFallbacks = [];

	/**
	 * SearchEngineFactory constructs engines without arguments.
	 */
	public function __construct() {
		$services = MediaWikiServices::getInstance();
		$this->client = $services->getService( 'MeiliSearch.Client' );
		$this->indexNames = $services->getService( 'MeiliSearch.IndexNames' );
		$this->indexState = $services->getService( 'MeiliSearch.IndexState' );
		$this->languageProfile = $services->getService( 'MeiliSearch.LanguageProfile' );
		$this->schema = $services->getService( 'MeiliSearch.Schema' );
		$this->breaker = $services->getService( 'MeiliSearch.Breaker' );
		$this->syncTrigger = $services->getService( 'MeiliSearch.SyncTrigger' );
		$this->config = $services->getMainConfig();
		$this->contentLanguage = $services->getContentLanguage();
		$this->linkBatchFactory = $services->getLinkBatchFactory();
		$this->logger = LoggerFactory::getInstance( 'MeiliSearch' );
	}

	public function supports( $feature ) {
		if ( $feature === 'search-update' ) {
			return (bool)$this->config->get( 'MeiliSearchFallback' );
		}
		return parent::supports( $feature );
	}

	public function getValidSorts() {
		return array_merge( [ self::DEFAULT_SORT ], array_keys( self::SORTS ) );
	}

	protected function doSearchText( $term ) {
		$term = $this->languageProfile->normalizeQuery( $term );
		$reason = $this->unavailableReason();
		if ( $reason === null ) {
			try {
				$results = $this->searchMeili( $term, $this->showSuggestion );
				Backend::announce( Backend::MEILISEARCH );
				return $results;
			} catch ( MeiliSearchException $e ) {
				$reason = $this->failed( $e );
			}
		}

		$this->logFallback( 'full text', $reason );
		if ( !$this->config->get( 'MeiliSearchFallback' ) ) {
			return Status::newFatal( 'meilisearch-search-unavailable' );
		}
		Backend::announce( Backend::DATABASE );
		return $this->databaseEngineForSearch()->searchText( $term );
	}

	/**
	 * Full text results already rank title matches, so Special:Search shows one list.
	 *
	 * @param string $term
	 * @return null
	 */
	protected function doSearchTitle( $term ) {
		return null;
	}

	public function completionSearchWithVariants( $search ) {
		if ( $this->unavailableReason() !== null ) {
			return parent::completionSearchWithVariants( $search );
		}
		// The index holds the names in every language variant, so one search covers them all.
		return $this->completionSearch( $search );
	}

	protected function completionSearchBackend( $search ) {
		$search = trim( $this->languageProfile->normalizeQuery( $search ) );
		if ( $search === '' || in_array( NS_SPECIAL, $this->namespaces ?? [] ) ) {
			Backend::announce( Backend::DATABASE );
			return parent::completionSearchBackend( $search );
		}

		$reason = $this->unavailableReason();
		if ( $reason === null ) {
			try {
				$suggestions = $this->completeFromMeili( $search );
				Backend::announce( Backend::MEILISEARCH );
				return $suggestions;
			} catch ( MeiliSearchException $e ) {
				$reason = $this->failed( $e );
			}
		}

		// Core's title prefix search reads the page table, so it works without the fallback index.
		$this->logFallback( 'completion', $reason );
		Backend::announce( Backend::DATABASE );
		return parent::completionSearchBackend( $search );
	}

	public function normalizeText( $string ) {
		return $this->databaseEngine()->normalizeText( $string );
	}

	public function legalSearchChars( $type = self::CHARS_ALL ) {
		return $this->databaseEngine()->legalSearchChars( $type );
	}

	public function update( $id, $title, $text ) {
		$this->databaseEngine()->update( $id, $title, $text );
	}

	public function updateTitle( $id, $title ) {
		$this->databaseEngine()->updateTitle( $id, $title );
	}

	public function delete( $id, $title ) {
		$this->databaseEngine()->delete( $id, $title );
	}

	/**
	 * @throws MeiliSearchException
	 */
	private function searchMeili( string $term, bool $suggest ): SearchResultSet {
		$query = $term;
		$namespaces = $this->namespaces;
		$namespacePrefix = '';
		$queryAndNamespaces = self::parseNamespacePrefixes( $term );
		if ( $queryAndNamespaces !== false ) {
			[ $query, $namespaces ] = $queryAndNamespaces;
			$namespacePrefix = substr( $term, 0, strlen( $term ) - strlen( $query ) );
		}

		$parsed = ( new QueryParser() )->parse( $query );
		$filters = $this->filters( $parsed, $namespaces );
		$searcher = new FullTextSearcher( $this->client, $this->indexNames, $this->languageProfile->locale(),
			$this->schema->defaultSearchOn() );
		$found = $this->find( $searcher, $parsed, $filters );

		$resultSet = new SearchResultSet(
			$this->usableResults( $found['hits'], $found['snippets'] ),
			$found['total'],
			$this->offset + count( $found['hits'] ) < $found['total'],
			$parsed->hasSyntax,
			$found['approximate']
		);
		if ( !$suggest ) {
			return $resultSet;
		}
		if ( $found['total'] > 0 ) {
			if ( $found['typos'] > 0 && $this->offset === 0 ) {
				$this->addCorrection( $resultSet, $parsed, $found, $namespacePrefix );
			}
			return $resultSet;
		}
		return $this->addSuggestion( $resultSet, $searcher, $parsed, $filters, $namespacePrefix );
	}

	/**
	 * Offers the query with its misspelled words corrected, when the best results matched only
	 * through typo tolerance. The corrections are the words the best results matched.
	 *
	 * @param SearchResultSet $resultSet
	 * @param ParsedQuery $parsed
	 * @param array{hits: array[], snippets: array<int,array>} $found
	 * @param string $namespacePrefix
	 */
	private function addCorrection(
		SearchResultSet $resultSet, ParsedQuery $parsed, array $found, string $namespacePrefix
	): void {
		$formatted = [];
		// A page found only by its stems highlights the stems, not the words as typed.
		$typedMatches = array_filter( $found['hits'], static fn ( array $hit ) => empty( $hit['stemmed'] ) );
		foreach ( array_slice( $typedMatches, 0, self::CORRECTION_HITS ) as $hit ) {
			foreach ( [ 'title', 'display_title', 'redirects', 'category' ] as $field ) {
				$formatted = array_merge( $formatted, (array)( $hit['_formatted'][$field] ?? [] ) );
			}
			$snippet = $found['snippets'][(int)$hit['id']] ?? null;
			if ( $snippet ) {
				$formatted[] = $snippet['heading'];
				$formatted[] = $snippet['text'];
			}
		}
		$corrected = Correction::correct( $parsed->text, $formatted );
		if ( $corrected !== null ) {
			$resultSet->setSuggestion(
				$namespacePrefix . implode( ' ', array_merge( [ $corrected ], $parsed->filterKeywords ) ) );
		}
	}

	/**
	 * @return array{hits: array[], snippets: array<int,array>, total: int, approximate: bool}
	 * @throws MeiliSearchException
	 */
	private function find( FullTextSearcher $searcher, ParsedQuery $parsed, array $filters ): array {
		$searchOn = $parsed->inTitle ? Schema::NAME_ATTRIBUTES : null;
		$sort = self::SORTS[$this->getSort()] ?? null;
		if ( $sort === null ) {
			return $searcher->search( $parsed->text, $filters, $searchOn, $this->offset, $this->limit, [],
				$this->nameKeys( $parsed->text ), $searchOn === null ? $this->stems( $parsed->text ) : [] );
		}

		[ $field, $descending ] = $sort;
		if ( $parsed->text === '' ) {
			$order = $field . ( $descending ? ':desc' : ':asc' );
			return $searcher->search( '', $filters, $searchOn, $this->offset, $this->limit, [ $order ] );
		}
		return $searcher->searchSorted(
			$parsed->text, $filters, $searchOn, $field, $descending, $this->offset, $this->limit );
	}

	/**
	 * @param ParsedQuery $parsed
	 * @param int[]|null $namespaces Null or empty for all namespaces
	 * @return string[]
	 */
	private function filters( ParsedQuery $parsed, ?array $namespaces ): array {
		$filters = [];
		$prefixes = array_filter(
			[ $parsed->prefix, $this->prefix ],
			static fn ( ?string $prefix ) => $prefix !== null && trim( $prefix ) !== ''
		);
		$titleKeyPrefixes = array_map( fn ( string $prefix ) => $this->titleKeyPrefix( $prefix ), $prefixes );
		foreach ( $parsed->filters as [ 'keyword' => $keyword, 'value' => $value, 'negated' => $negated ] ) {
			if ( $keyword === 'subpageof' ) {
				[ $titleKey, $namespace ] = $this->titleKeyPrefix( rtrim( $value, '/' ) );
				$titleKeyPrefixes[] = [ $titleKey . '/', $namespace ];
				continue;
			}
			$filter = $this->keywordFilter( $keyword, $value );
			$filters[] = $negated ? 'NOT ' . $filter : $filter;
		}

		foreach ( $titleKeyPrefixes as [ $titleKey, $prefixNamespace ] ) {
			$filters[] = Filter::startsWith( 'title_key', $titleKey );
			if ( $prefixNamespace !== null ) {
				$namespaces = [ $prefixNamespace ];
			}
		}

		$namespaceFilter = $this->namespaceFilter( $namespaces );
		if ( $namespaceFilter !== null ) {
			$filters[] = $namespaceFilter;
		}
		return $filters;
	}

	private function keywordFilter( string $keyword, string $value ): string {
		return match ( $keyword ) {
			'incategory' => Filter::equals(
				'category',
				Title::makeTitleSafe( NS_CATEGORY, $value )?->getText() ?? $value
			),
			'hastemplate' => Filter::equals( 'templates', self::prefixedTitle( $value, NS_TEMPLATE ) ),
			'linksto' => Filter::equals( 'outgoing_links', self::prefixedTitle( $value, NS_MAIN ) ),
			'inlanguage' => Filter::equals( 'language', $value ),
			'contentmodel' => Filter::equals( 'content_model', $value ),
		};
	}

	/**
	 * @return string The title as DocumentBuilder stores it in `templates` and `outgoing_links`,
	 *  or the value itself when it is not a valid title
	 */
	private static function prefixedTitle( string $value, int $defaultNamespace ): string {
		return Title::newFromText( $value, $defaultNamespace )?->getPrefixedText() ?? $value;
	}

	/**
	 * The `title_key` prefix for a title prefix such as `Help:Sea`, and the namespace it names.
	 *
	 * @param string $prefix
	 * @return array{0: string, 1: int|null}
	 */
	private function titleKeyPrefix( string $prefix ): array {
		$prefix = trim( str_replace( '_', ' ', $prefix ) );
		$colon = strpos( $prefix, ':' );
		if ( $colon !== false ) {
			$namespace = $this->contentLanguage->getNsIndex( str_replace( ' ', '_', substr( $prefix, 0, $colon ) ) );
			if ( $namespace !== false && $namespace > NS_MAIN ) {
				$rest = ltrim( substr( $prefix, $colon + 1 ) );
				$title = $rest === '' ? null : Title::makeTitleSafe( $namespace, $rest );
				$namespaceText = $this->contentLanguage->getFormattedNsText( $namespace );
				return [ mb_strtolower( $namespaceText . ':' . ( $title ? $title->getText() : $rest ) ), $namespace ];
			}
		}
		$title = Title::makeTitleSafe( NS_MAIN, $prefix );
		return [ mb_strtolower( $title ? $title->getText() : $prefix ), null ];
	}

	/**
	 * @param int[]|null $namespaces Null or empty for all namespaces
	 * @return string|null Null when no namespace filter applies
	 */
	private function namespaceFilter( ?array $namespaces ): ?string {
		if ( !$namespaces ) {
			return null;
		}
		$indexed = [];
		foreach ( $namespaces as $namespace ) {
			$namespace = (int)$namespace === NS_MEDIA ? NS_FILE : (int)$namespace;
			if ( $namespace >= 0 ) {
				$indexed[] = $namespace;
			}
		}
		return Filter::in( 'namespace', array_values( array_unique( $indexed ) ) );
	}

	/**
	 * Results for the hits, without pages that no longer exist under the indexed title or
	 * that the current user cannot read. One link batch query covers all of them.
	 *
	 * @param array[] $hits
	 * @param array<int,array> $snippets
	 * @return SearchResult[]
	 */
	private function usableResults( array $hits, array $snippets ): array {
		$results = [];
		foreach ( $hits as $hit ) {
			$title = Title::makeTitleSafe( (int)$hit['namespace'], (string)$hit['title'] );
			if ( $title ) {
				$results[] = new SearchResult( $title, $hit, $snippets[(int)$hit['id']] ?? null );
			}
		}
		if ( !$results ) {
			return [];
		}

		$batch = $this->linkBatchFactory->newLinkBatch();
		foreach ( $results as $result ) {
			$batch->addObj( $result->getTitle() );
			if ( $result->getRedirectTitle() ) {
				$batch->addObj( $result->getRedirectTitle() );
			}
		}
		$batch->setCaller( __METHOD__ );
		$batch->execute();

		$authority = RequestContext::getMain()->getAuthority();
		return array_values( array_filter(
			$results,
			static fn ( SearchResult $result ) => $result->getTitle()->getArticleID() === $result->getPageId()
				&& $authority->probablyCan( 'read', $result->getTitle() )
		) );
	}

	/**
	 * Adds a "Did you mean" suggestion to an empty result set, or replaces the set with the
	 * suggestion's results when the caller allows rewriting the query.
	 *
	 * @throws MeiliSearchException
	 */
	private function addSuggestion(
		SearchResultSet $resultSet,
		FullTextSearcher $searcher,
		ParsedQuery $parsed,
		array $filters,
		string $namespacePrefix
	): SearchResultSet {
		$name = $searcher->suggest( $parsed->text, $filters );
		if ( $name === null
			|| $this->languageProfile->foldKey( $name ) === $this->languageProfile->foldKey( $parsed->text )
		) {
			return $resultSet;
		}

		$suggestion = $namespacePrefix . implode( ' ', array_merge( [ $name ], $parsed->filterKeywords ) );
		if ( $this->getFeatureData( 'rewrite' ) ) {
			$rewritten = $this->searchMeili( $suggestion, false );
			if ( $rewritten->getTotalHits() > 0 ) {
				$rewritten->setRewrittenQuery( $suggestion );
				return $rewritten;
			}
		}
		$resultSet->setSuggestion( $suggestion );
		return $resultSet;
	}

	/**
	 * Searches names only. A suggestion whose matched name is a redirect is the redirect's own
	 * title, so callers such as REST search/title can show which name matched.
	 *
	 * @throws MeiliSearchException
	 */
	private function completeFromMeili( string $search ): SearchSuggestionSet {
		$query = [
			'q' => $search,
			'attributesToSearchOn' => Schema::NAME_ATTRIBUTES,
			'attributesToRetrieve' => [ 'id', 'namespace', 'title' ],
			'attributesToHighlight' => [ 'title', 'display_title', 'redirects' ],
		] + Highlight::PARAMETERS + $this->localesParameter();
		$namespaceFilter = $this->namespaceFilter( $this->namespaces );
		if ( $namespaceFilter !== null ) {
			$query['filter'] = [ $namespaceFilter ];
		}
		$exactNames = new ExactNames( $this->client, $this->indexNames->pages() );
		$nameKeys = $this->nameKeys( $search );
		if ( $this->offset === 0 && ( $nameKeys[0] ?? '' ) !== '' ) {
			$hits = $exactNames->firstPage( $query, $nameKeys, $this->limit, Client::COMPLETION_TIMEOUT )['hits'];
		} else {
			$exactHits = $exactNames->find( $query, $nameKeys, Client::COMPLETION_TIMEOUT );
			$shownExact = array_slice( $exactHits, $this->offset, $this->limit );
			$query = ExactNames::exclude( $query, $exactHits ) + [
				'offset' => max( 0, $this->offset - count( $exactHits ) ),
				'limit' => $this->limit - count( $shownExact ),
			];
			$hits = array_merge(
				$shownExact,
				$this->client->search( $this->indexNames->pages(), $query, Client::COMPLETION_TIMEOUT )['hits']
			);
		}

		$suggestions = [];
		$score = count( $hits );
		foreach ( $hits as $hit ) {
			$suggestion = $this->suggestionFor( $hit, $score-- );
			if ( $suggestion ) {
				$suggestions[] = $suggestion;
			}
		}
		return new SearchSuggestionSet( $suggestions );
	}

	private function suggestionFor( array $hit, int $score ): ?SearchSuggestion {
		$namespace = (int)$hit['namespace'];
		$redirect = Highlight::bestRedirect( $hit['_formatted'] ?? [] );
		$redirectTitle = $redirect === null ? null : Title::makeTitleSafe( $namespace, Highlight::strip( $redirect ) );
		if ( $redirectTitle ) {
			return new SearchSuggestion( $score, $redirectTitle->getPrefixedText(), $redirectTitle );
		}
		$title = Title::makeTitleSafe( $namespace, (string)$hit['title'] );
		return $title ? new SearchSuggestion( $score, $title->getPrefixedText(), $title, (int)$hit['id'] ) : null;
	}

	/**
	 * @return string[] The folded key and the loose key of the text, see ExactNames::find(). None
	 *  when the text uses phrases or exclusions and so does not name a page
	 */
	private function nameKeys( string $text ): array {
		if ( preg_match( QueryParser::PHRASE_OR_EXCLUSION, $text ) ) {
			return [];
		}
		return [ $this->languageProfile->foldKey( $text ), $this->languageProfile->looseKey( $text ) ];
	}

	/**
	 * @return string[] The stems of the query's words for StemmedNames, or none when the wiki does
	 *  not stem names, the query has phrases or exclusions, or no word has another stem
	 */
	private function stems( string $text ): array {
		if ( !$this->languageProfile->stemsNames() || preg_match( QueryParser::PHRASE_OR_EXCLUSION, $text ) ) {
			return [];
		}
		$words = $this->languageProfile->words( $text );
		$stems = $this->languageProfile->stems( $words );
		return $stems === $words ? [] : $stems;
	}

	/**
	 * @return string|null Why searches cannot go to Meilisearch now, or null when they can
	 */
	private function unavailableReason(): ?string {
		if ( $this->breaker->isOpen() ) {
			return 'circuit breaker open';
		}
		try {
			$ready = $this->indexState->isReady();
		} catch ( MeiliSearchException $e ) {
			return $this->failed( $e );
		}
		// On a wiki without cron, searches keep Sync going, also before the first build.
		$this->syncTrigger->queueIfDue();
		return $ready ? null : 'index not ready';
	}

	private function failed( MeiliSearchException $e ): string {
		$this->breaker->recordFailure( $e );
		return $e->getMessage();
	}

	private function logFallback( string $surface, string $reason ): void {
		$key = "$surface|$reason";
		if ( isset( $this->loggedFallbacks[$key] ) ) {
			return;
		}
		$this->loggedFallbacks[$key] = true;
		$this->logger->warning( 'Meilisearch did not answer a {surface} search: {reason}', [
			'surface' => $surface,
			'reason' => $reason,
			'fallback' => $surface === 'completion' || $this->config->get( 'MeiliSearchFallback' ),
		] );
	}

	private function localesParameter(): array {
		$locale = $this->languageProfile->locale();
		return $locale === null ? [] : [ 'locales' => [ $locale ] ];
	}

	/**
	 * The engine SearchEngineFactory::create() builds when no search type is configured.
	 */
	private function databaseEngine(): SearchEngine {
		if ( $this->databaseEngine === null ) {
			$services = MediaWikiServices::getInstance();
			$dbProvider = $services->getConnectionProvider();
			$class = SearchEngineFactory::getSearchEngineClass( $dbProvider );
			$spec = $services->getSearchEngineConfig()->getSearchMappings()[$class] ?? [ 'class' => $class ];
			$args = [];
			if ( isset( $spec['class'] ) && is_subclass_of( $spec['class'], SearchDatabase::class ) ) {
				$args['extraArgs'][] = $dbProvider;
			}
			$engine = ObjectFactory::getObjectFromSpec( $spec, $args );
			$engine->setHookContainer( $this->getHookContainer() );
			$this->databaseEngine = $engine;
		}
		return $this->databaseEngine;
	}

	private function databaseEngineForSearch(): SearchEngine {
		$engine = $this->databaseEngine();
		$engine->namespaces = $this->namespaces;
		$engine->prefix = $this->prefix;
		$engine->setLimitOffset( $this->limit, $this->offset );
		$engine->setShowSuggestion( $this->showSuggestion );
		foreach ( $this->features as $feature => $data ) {
			$engine->setFeatureData( $feature, $data );
		}
		if ( in_array( $this->getSort(), $engine->getValidSorts(), true ) ) {
			$engine->setSort( $this->getSort() );
		}
		return $engine;
	}
}
