<?php

namespace MediaWiki\Extension\MeiliSearch\Search;

use MediaWiki\Search\SearchResult as CoreSearchResult;
use MediaWiki\Title\Title;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * One full text hit. Every getter is answered from the Meilisearch hit and its snippet
 * section, so showing a result loads no revision and no page text. The core class is abstract,
 * so this one implements every getter.
 */
class SearchResult extends CoreSearchResult {
	private readonly int $pageId;
	private string $titleSnippet = '';
	private ?Title $redirectTitle = null;
	private string $redirectSnippet = '';
	private ?Title $sectionTitle = null;
	private string $sectionSnippet = '';
	private string $textSnippet = '';
	private string $categorySnippet = '';
	private readonly string $timestamp;
	private readonly int $byteSize;
	private readonly int $wordCount;

	/**
	 * @param Title $title The page
	 * @param array $hit Pages index hit with `_formatted`
	 * @param array|null $section Snippet section from FullTextSearcher, or null
	 */
	public function __construct( private readonly Title $title, array $hit, ?array $section ) {
		$this->pageId = (int)$hit['id'];
		$formatted = $hit['_formatted'] ?? [];

		$titleFormatted = (string)( $formatted['title'] ?? '' );
		if ( Highlight::matchedLength( $titleFormatted ) > 0 ) {
			$namespacePrefix = $title->getNamespace() === NS_MAIN ? '' : strtr( $title->getNsText(), '_', ' ' ) . ':';
			$this->titleSnippet = htmlspecialchars( $namespacePrefix ) . Highlight::html( $titleFormatted );
		}

		$redirect = Highlight::bestRedirect( $formatted );
		if ( $redirect !== null ) {
			$this->redirectTitle = Title::makeTitleSafe( $title->getNamespace(), Highlight::strip( $redirect ) );
			$this->redirectSnippet = $this->redirectTitle ? Highlight::html( $redirect ) : '';
		}

		foreach ( $formatted['category'] ?? [] as $category ) {
			if ( Highlight::matchedLength( (string)$category ) > 0 ) {
				$this->categorySnippet = Highlight::html( (string)$category );
				break;
			}
		}

		if ( $section !== null ) {
			$this->textSnippet = Highlight::html( $section['text'] );
			if ( $section['n'] > 0 && $section['anchor'] !== '' && Highlight::strip( $section['heading'] ) !== '' ) {
				$this->sectionTitle = $title->createFragmentTarget( $section['anchor'] );
				$this->sectionSnippet = Highlight::html( $section['heading'] );
			}
		}

		$this->timestamp = isset( $hit['touched'] )
			? ConvertibleTimestamp::convert( TS::MW, (int)$hit['touched'] )
			: '';
		$this->byteSize = (int)( $hit['bytes'] ?? 0 );
		$this->wordCount = (int)( $hit['words'] ?? 0 );
	}

	/**
	 * @return int The page ID the index holds for this page
	 */
	public function getPageId(): int {
		return $this->pageId;
	}

	public function isBrokenTitle() {
		return false;
	}

	public function isMissingRevision() {
		return false;
	}

	public function getTitle() {
		return $this->title;
	}

	public function getFile() {
		return null;
	}

	public function getTitleSnippet() {
		return $this->titleSnippet;
	}

	public function getRedirectTitle() {
		return $this->redirectTitle;
	}

	public function getRedirectSnippet() {
		return $this->redirectSnippet;
	}

	public function getSectionTitle() {
		return $this->sectionTitle;
	}

	public function getSectionSnippet() {
		return $this->sectionSnippet;
	}

	public function getTextSnippet( $terms = [] ) {
		return $this->textSnippet;
	}

	public function getCategorySnippet() {
		return $this->categorySnippet;
	}

	public function getTimestamp() {
		return $this->timestamp;
	}

	public function getByteSize() {
		return $this->byteSize;
	}

	public function getWordCount() {
		return $this->wordCount;
	}

	public function getInterwikiPrefix() {
		return '';
	}

	public function getInterwikiNamespaceText() {
		return '';
	}

	public function isFileMatch() {
		return false;
	}
}
