<?php

namespace MediaWiki\Extension\MeiliSearch\Document;

use MediaWiki\Config\Config;
use MediaWiki\Content\WikitextContentHandler;
use MediaWiki\Content\WikiTextStructure;
use MediaWiki\Extension\MeiliSearch\Language\LanguageProfile;
use MediaWiki\Extension\MeiliSearch\Search\StemmedNames;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Title\Title;
use Psr\Log\LoggerInterface;
use RepoGroup;
use SearchEngine;
use SearchEngineFactory;
use stdClass;
use Throwable;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Builds the pages index document and the sections index documents of pages.
 */
class DocumentBuilder {
	/** Raise when documents change shape or content, so Sync rebuilds the indexes. */
	public const VERSION = 5;

	/** Meilisearch indexes at most 65,535 words of a field, and long file text slows every build. */
	private const FILE_TEXT_LIMIT = 50000;
	private const NAME_FIELDS = [ 'name_variants', 'name_chars', 'name_latin', 'name_initials' ];

	private Config $config;
	private LanguageProfile $languageProfile;
	private WikiPageFactory $wikiPageFactory;
	private RepoGroup $repoGroup;
	private SearchEngineFactory $searchEngineFactory;
	private IncomingLinks $incomingLinks;
	private LoggerInterface $logger;
	private ?TextExtractor $textExtractor = null;
	private ?SearchEngine $searchEngine = null;

	public function __construct(
		Config $mainConfig,
		LanguageProfile $languageProfile,
		WikiPageFactory $wikiPageFactory,
		RepoGroup $repoGroup,
		SearchEngineFactory $searchEngineFactory,
		IncomingLinks $incomingLinks,
		LoggerInterface $logger
	) {
		$this->config = $mainConfig;
		$this->languageProfile = $languageProfile;
		$this->wikiPageFactory = $wikiPageFactory;
		$this->repoGroup = $repoGroup;
		$this->searchEngineFactory = $searchEngineFactory;
		$this->incomingLinks = $incomingLinks;
		$this->logger = $logger;
	}

	/**
	 * @param int[] $pageIds
	 * @param ParserOutput[] $parserOutputs Outputs already rendered, by page ID. Other pages are rendered.
	 * @param IReadableDatabase $db Where to read page rows, the primary right after an edit
	 * @return array{documents: array, absent: int[], failed: int[]} Documents by page ID, each
	 *  an array with page and sections, pages that must not be in the index (missing or
	 *  redirects), and pages whose documents could not be built
	 */
	public function build( array $pageIds, array $parserOutputs, IReadableDatabase $db ): array {
		$rows = $this->loadPages( $pageIds, $db );
		$result = [
			'documents' => [],
			'absent' => array_values( array_diff( $pageIds, array_keys( $rows ) ) ),
			'failed' => [],
		];
		if ( !$rows ) {
			return $result;
		}

		$redirects = $this->loadRedirects( $rows, $db );
		$created = $this->loadCreationTimes( array_keys( $rows ), $db );
		$links = $this->incomingLinks->count( array_map(
			static fn ( stdClass $row ) => [ (int)$row->page_namespace, (string)$row->page_title ],
			$rows
		), $db );
		foreach ( $rows as $pageId => $row ) {
			try {
				$documents = $this->buildPage(
					$row,
					$parserOutputs[$pageId] ?? null,
					$redirects[$pageId] ?? [],
					// Missing only when the page was deleted after its row was read.
					$created[$pageId] ?? $row->rev_timestamp,
					$links[$pageId] ?? 0
				);
			} catch ( Throwable $e ) {
				$this->logger->error( 'Could not build the search documents of page {pageId}', [
					'pageId' => $pageId,
					'exception' => $e,
				] );
				$documents = null;
			}
			if ( $documents === null ) {
				$result['failed'][] = $pageId;
			} else {
				$result['documents'][$pageId] = $documents;
			}
		}
		return $result;
	}

	/**
	 * @return array{page: array, sections: array[]}|null Null when the page could not be rendered
	 */
	private function buildPage(
		stdClass $row, ?ParserOutput $output, array $redirects, string $created, int $links
	): ?array {
		$page = $this->wikiPageFactory->newFromRow( $row );
		$title = $page->getTitle();
		$handler = $page->getContentHandler();
		$output ??= $handler->getParserOutputForIndexing( $page );
		if ( !$output ) {
			$this->logger->warning( 'Could not render page {pageId} for the search index',
				[ 'pageId' => $row->page_id ] );
			return null;
		}

		if ( $handler instanceof WikitextContentHandler ) {
			$extracted = $this->textExtractor()->extract( $output->getContentHolderText(), $output->getTOCData() );
		} else {
			$data = $handler->getDataForSearchIndex( $page, $output, $this->searchEngine() );
			$extracted = ExtractedText::fromPlainText( trim( (string)( $data['text'] ?? '' ) ) );
		}

		$pageId = (int)$row->page_id;
		$namespace = $title->getNamespace();
		$displayTitle = $this->displayTitle( $output, $title );
		$names = array_merge( [ $title->getText() ], $displayTitle === null ? [] : [ $displayTitle ], $redirects );
		$categories = array_map(
			static fn ( $name ) => strtr( (string)$name, '_', ' ' ),
			$output->getCategoryNames()
		);

		$document = [
			'id' => $pageId,
			'namespace' => $namespace,
			'title' => $title->getText(),
			'title_key' => mb_strtolower( $title->getPrefixedText() ),
			'redirects' => $redirects,
		] + $this->nameFields( $names ) + $this->nameStems( $names ) + [
			'heading' => $extracted->headings,
			'opening_text' => $extracted->openingText,
			'text' => $extracted->text,
			'auxiliary_text' => $extracted->auxiliaryText,
			'category' => $categories,
			'templates' => $this->linkedTitles( $output, ParserOutputLinkTypes::TEMPLATE ),
			'outgoing_links' => $this->linkedTitles( $output, ParserOutputLinkTypes::LOCAL ),
			'rank' => $this->rank( $categories, $output ),
			'links' => $links,
			'popularity' => IncomingLinks::popularity( $links ),
			'touched' => (int)ConvertibleTimestamp::convert( TS_UNIX, $row->rev_timestamp ),
			'created' => (int)ConvertibleTimestamp::convert( TS_UNIX, $created ),
			'bytes' => (int)$row->page_len,
			'words' => $this->languageProfile->wordCount( $extracted->text ),
			'language' => $title->getPageLanguage()->getCode(),
			'content_model' => $page->getContentModel(),
		];
		if ( $displayTitle !== null ) {
			$document['display_title'] = $displayTitle;
		}
		$defaultSort = $output->getPageProperty( 'defaultsort' );
		if ( $defaultSort !== null && $defaultSort !== '' ) {
			$document['defaultsort'] = (string)$defaultSort;
		}
		if ( $namespace === NS_FILE ) {
			$fileText = $this->fileText( $title );
			if ( $fileText !== '' ) {
				$document['file_text'] = $fileText;
			}
		}

		$sections = [];
		foreach ( $extracted->sections as $section ) {
			$sections[] = [
				'id' => "{$pageId}_{$section['n']}",
				'page_id' => $pageId,
				'namespace' => $namespace,
				'n' => $section['n'],
				'heading' => $section['heading'],
				'heading_keys' => $this->headingKeys( $section['heading'] ),
				'anchor' => $section['anchor'],
				'text' => $section['text'],
			];
		}
		return [ 'page' => $document, 'sections' => $sections ];
	}

	/**
	 * Keys that let Enter go to a section: the whole heading unless it is a single character, such
	 * as the letter sections of a glossary, and the code its first word may be, so "7-4" finds the
	 * section "7-4 Night crossing".
	 *
	 * @return string[]
	 */
	private function headingKeys( string $heading ): array {
		$keys = [];
		$whole = $this->languageProfile->foldKey( $heading );
		if ( mb_strlen( $whole ) > 1 ) {
			$keys[] = $whole;
		}
		$words = preg_split( '/\s+/u', trim( $this->languageProfile->normalizeQuery( $heading ) ) );
		$code = count( $words ) > 1 ? $this->languageProfile->codeKey( $words[0] ) : null;
		if ( $code !== null ) {
			$keys[] = $code;
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * @param string[] $names Title, display title and redirects
	 */
	private function nameFields( array $names ): array {
		$fields = array_fill_keys( self::NAME_FIELDS, [] );
		$keyForms = [];
		foreach ( $names as $name ) {
			$variants = $this->languageProfile->nameVariants( $name );
			foreach ( self::NAME_FIELDS as $field ) {
				$fields[$field] = array_merge( $fields[$field], $variants[$field] ?? [] );
			}
			$keyForms = array_merge( $keyForms, [ $name ], $variants['name_variants'] );
			// The pinyin of a one-character name, such as "da" for 汏, matches too many unrelated inputs.
			if ( preg_match_all( '/\p{Han}/u', $name ) > 1 ) {
				$keyForms = array_merge( $keyForms, $variants['name_latin'] );
			}
		}
		$fields = array_map( static fn ( $values ) => array_values( array_unique( $values ) ), $fields );

		$keys = [];
		$looseKeys = [];
		foreach ( $keyForms as $form ) {
			$keys[] = $this->languageProfile->foldKey( $form );
			$looseKeys[] = $this->languageProfile->looseKey( $form );
		}
		// Not array keys: those turn names like "1945" into integers.
		$fields['name_keys'] = array_values( array_diff( array_unique( $keys ), [ '' ] ) );
		$fields['name_loose_keys'] = array_values( array_diff( array_unique( $looseKeys ), [ '' ] ) );
		return $fields;
	}

	/**
	 * @param string[] $names Title, display title and redirects
	 * @return array<string,string> The stems of their words, when the wiki stems names
	 */
	private function nameStems( array $names ): array {
		if ( !$this->languageProfile->stemsNames() ) {
			return [];
		}
		$words = $this->languageProfile->words( implode( ' ', $names ) );
		return [ StemmedNames::ATTRIBUTE => implode( ' ', $this->languageProfile->stems( $words ) ) ];
	}

	/**
	 * @return string|null Plain text of the display title without namespace, null when it is the title
	 */
	private function displayTitle( ParserOutput $output, Title $title ): ?string {
		$html = $output->getDisplayTitle();
		if ( $html === false ) {
			return null;
		}
		$text = trim( Sanitizer::stripAllTags( $html ) );
		$namespacePrefix = strtr( $title->getNsText(), '_', ' ' ) . ':';
		if ( $title->getNamespace() !== NS_MAIN && str_starts_with( $text, $namespacePrefix ) ) {
			$text = trim( substr( $text, strlen( $namespacePrefix ) ) );
		}
		return $text === '' || $text === $title->getText() ? null : $text;
	}

	/**
	 * @param ParserOutput $output
	 * @param string|ParserOutputLinkTypes $linkType A string constant in MediaWiki 1.43, an enum case later
	 * @return string[] Titles with namespace, the form the hastemplate: and linksto: filters use
	 */
	private function linkedTitles( ParserOutput $output, $linkType ): array {
		$titles = [];
		foreach ( $output->getLinkList( $linkType ) as $link ) {
			$titles[] = Title::newFromLinkTarget( $link['link'] )->getPrefixedText();
		}
		return $titles;
	}

	/**
	 * @param string[] $categories
	 */
	private function rank( array $categories, ParserOutput $output ): int {
		if ( $output->getPageProperty( 'disambiguation' ) !== null ) {
			return 0;
		}
		$ranks = [];
		foreach ( $this->config->get( 'MeiliSearchCategoryRanks' ) as $category => $rank ) {
			$ranks[strtr( (string)$category, '_', ' ' )] = (int)$rank;
		}
		$matched = array_intersect_key( $ranks, array_flip( $categories ) );
		return $matched ? max( $matched ) : 1;
	}

	private function fileText( Title $title ): string {
		$file = $this->repoGroup->getLocalRepo()->newFile( $title );
		if ( !$file || !$file->exists() ) {
			return '';
		}
		// getHandler() returns false when no media handler serves the file's MIME type.
		$handler = $file->getHandler();
		$text = $handler ? $handler->getEntireText( $file ) : false;
		return is_string( $text ) ? mb_substr( trim( $text ), 0, self::FILE_TEXT_LIMIT ) : '';
	}

	/**
	 * @param int[] $pageIds
	 * @return stdClass[] Rows of the pages that exist and are not redirects, by page ID,
	 *  with the fields WikiPage::newFromRow() takes and rev_timestamp of the latest revision
	 */
	private function loadPages( array $pageIds, IReadableDatabase $db ): array {
		if ( !$pageIds ) {
			return [];
		}
		$result = $db->newSelectQueryBuilder()
			->select( [
				'page_id', 'page_namespace', 'page_title', 'page_is_redirect', 'page_is_new', 'page_random',
				'page_touched', 'page_links_updated', 'page_latest', 'page_len', 'page_content_model',
				'page_lang', 'rev_timestamp',
			] )
			->from( 'page' )
			->join( 'revision', null, 'rev_id = page_latest' )
			->where( [ 'page_id' => $pageIds, 'page_is_redirect' => 0 ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$rows = [];
		foreach ( $result as $row ) {
			$rows[(int)$row->page_id] = $row;
		}
		return $rows;
	}

	/**
	 * @param stdClass[] $rows Page rows by page ID
	 * @return array<int,string[]> Names of the redirects to each page from the page's namespace
	 */
	private function loadRedirects( array $rows, IReadableDatabase $db ): array {
		$pagesByNamespace = [];
		foreach ( $rows as $pageId => $row ) {
			$pagesByNamespace[(int)$row->page_namespace][$row->page_title] = $pageId;
		}
		$redirects = [];
		foreach ( $pagesByNamespace as $namespace => $pages ) {
			$result = $db->newSelectQueryBuilder()
				->select( [ 'rd_title', 'page_title' ] )
				->from( 'redirect' )
				->join( 'page', null, 'page_id = rd_from' )
				->where( [
					'rd_namespace' => $namespace,
					'rd_title' => array_map( 'strval', array_keys( $pages ) ),
					'rd_interwiki' => '',
					'page_namespace' => $namespace,
				] )
				->orderBy( 'page_title' )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $result as $row ) {
				$redirects[$pages[$row->rd_title]][] = strtr( $row->page_title, '_', ' ' );
			}
		}
		return $redirects;
	}

	/**
	 * @param int[] $pageIds
	 * @return array<int,string> Timestamp of each page's first revision
	 */
	private function loadCreationTimes( array $pageIds, IReadableDatabase $db ): array {
		$result = $db->newSelectQueryBuilder()
			->select( [ 'rev_page', 'created' => 'MIN(rev_timestamp)' ] )
			->from( 'revision' )
			->where( [ 'rev_page' => $pageIds ] )
			->groupBy( 'rev_page' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$created = [];
		foreach ( $result as $row ) {
			$created[(int)$row->rev_page] = $row->created;
		}
		return $created;
	}

	private function textExtractor(): TextExtractor {
		if ( !$this->textExtractor ) {
			$message = wfMessage( 'search-ignored-headings' )->inContentLanguage();
			$ignoredHeadings = $message->isDisabled()
				? []
				: array_values( WikiTextStructure::parseSettingsInMessage( $message->plain() ) );
			$this->textExtractor = new TextExtractor(
				$this->config->get( 'MeiliSearchExcludeSelectors' ),
				$ignoredHeadings
			);
		}
		return $this->textExtractor;
	}

	/**
	 * Content handlers of other models take a search engine, though core's ignore it.
	 */
	private function searchEngine(): SearchEngine {
		$this->searchEngine ??= $this->searchEngineFactory->create();
		return $this->searchEngine;
	}
}
