<?php

namespace MediaWiki\Extension\MeiliSearch\Document;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use MediaWiki\Parser\Sanitizer;
use Wikimedia\Parsoid\Core\TOCData;

/**
 * Extracts searchable text from parser HTML by the rules of core's WikiTextStructure,
 * plus the wiki's own excluded selectors, and splits it into sections at the headings
 * listed in the table of contents data.
 */
class TextExtractor {
	/** Never searchable. Core's list, plus section edit links of the newer heading markup. */
	private const EXCLUDED_SELECTORS = [
		'audio', 'video', 'style', 'sup.reference', '.mw-cite-backlink',
		'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
		'.autocollapse', '.navigation-not-searchable', '.wbmi-entityview-emptyCaption',
		'.mw-editsection',
	];

	/** Searchable, but ranked below the article text. */
	private const AUXILIARY_SELECTORS = [
		'.thumbcaption', 'figcaption', 'table', '.rellink', '.dablink', '.searchaux',
	];

	private const SECTION_TEXT_LIMIT = 5000;

	/**
	 * Elements whose start and end separate words, the list of core's RemexStripTagHandler, so
	 * the text equals what Sanitizer::stripAllTags() makes of the same HTML.
	 */
	private const BLOCK_ELEMENTS = [
		'address', 'article', 'aside', 'blockquote', 'br', 'canvas', 'dd', 'div', 'dl', 'dt', 'fieldset',
		'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr',
		'li', 'main', 'nav', 'noscript', 'ol', 'output', 'p', 'pre', 'section', 'table', 'td', 'tfoot', 'th',
		'tr', 'ul', 'video',
	];

	/** Placed before each section heading, survives tag stripping, and cannot occur in page text. */
	private const MARKER = "\u{E000}meilisearch-section-%d\u{E000}";
	private const MARKER_PATTERN = '/\s*\x{E000}meilisearch-section-(\d+)\x{E000}\s*/u';

	/** @var string[] */
	private array $excludedQueries;
	/** @var string[] */
	private array $auxiliaryQueries;
	/** @var string[] */
	private array $ignoredHeadings;

	/**
	 * @param string[] $extraExcludedSelectors Simple selectors: tag, .class, #id, combinations
	 *  like div.navbox, and descendants separated by spaces
	 * @param string[] $ignoredHeadings Headings left out of the heading field
	 */
	public function __construct( array $extraExcludedSelectors, array $ignoredHeadings ) {
		$this->excludedQueries = array_map(
			[ self::class, 'toXPath' ],
			array_merge( self::EXCLUDED_SELECTORS, $extraExcludedSelectors )
		);
		$this->auxiliaryQueries = array_map( [ self::class, 'toXPath' ], self::AUXILIARY_SELECTORS );
		$this->ignoredHeadings = $ignoredHeadings;
	}

	public function extract( string $html, ?TOCData $tocData ): ExtractedText {
		$sectionInfo = [];
		$anchorToSection = [];
		$headings = [];
		foreach ( $tocData ? $tocData->getSections() : [] as $i => $tocSection ) {
			$n = $i + 1;
			$heading = self::headingText( $tocSection->line );
			$sectionInfo[$n] = [ 'heading' => $heading, 'anchor' => $tocSection->anchor ];
			$anchorToSection[$tocSection->anchor] ??= $n;
			if ( $heading !== '' && !in_array( $heading, $this->ignoredHeadings, true ) ) {
				$headings[] = $heading;
			}
		}

		$document = self::parse( $html );
		$xpath = new DOMXPath( $document );
		self::separateBlocks( $document, $xpath );
		$this->markSections( $document, $xpath, $anchorToSection );
		self::removeAll( $xpath, $this->excludedQueries );
		$auxiliaryElements = self::removeAll( $xpath, $this->auxiliaryQueries );

		$auxiliaryText = [];
		foreach ( $auxiliaryElements as $element ) {
			$text = trim( preg_replace( self::MARKER_PATTERN, ' ', self::textOf( $element ) ) );
			if ( $text !== '' ) {
				$auxiliaryText[] = $text;
			}
		}

		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		$parts = preg_split( self::MARKER_PATTERN, self::textOf( $body ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$sections = [ [ 'n' => 0, 'heading' => '', 'anchor' => '', 'text' => trim( $parts[0] ) ] ];
		for ( $i = 1; $i < count( $parts ); $i += 2 ) {
			$n = (int)$parts[$i];
			$sections[] = [ 'n' => $n, 'text' => trim( $parts[$i + 1] ) ] + $sectionInfo[$n];
		}

		$text = implode( ' ', array_filter( array_column( $sections, 'text' ), 'strlen' ) );
		foreach ( $sections as &$section ) {
			$section['text'] = mb_substr( $section['text'], 0, self::SECTION_TEXT_LIMIT );
		}
		unset( $section );

		// Like core, there is no opening text when the page has no headings.
		$openingText = count( $sections ) > 1 ? $sections[0]['text'] : '';
		return new ExtractedText( $openingText, $text, $auxiliaryText, $headings, $sections );
	}

	/**
	 * Inserts a marker before each heading that starts a section of the table of contents.
	 * The heading markup depends on the parser and its version: <hN data-mw-anchor="…"> in the
	 * cached parser output, <div class="mw-heading"><hN id="…"> or <hN><span class="mw-headline"
	 * id="…"> after the output transforms.
	 *
	 * @param DOMDocument $document
	 * @param DOMXPath $xpath
	 * @param array<string,int> $anchorToSection
	 */
	private function markSections( DOMDocument $document, DOMXPath $xpath, array $anchorToSection ): void {
		if ( !$anchorToSection ) {
			return;
		}
		foreach ( $xpath->query( '//h1|//h2|//h3|//h4|//h5|//h6' ) as $heading ) {
			$anchor = self::anchorOf( $xpath, $heading );
			if ( $anchor === null || !isset( $anchorToSection[$anchor] ) ) {
				continue;
			}
			$n = $anchorToSection[$anchor];
			unset( $anchorToSection[$anchor] );

			$block = $heading;
			$parent = $heading->parentNode;
			if ( $parent instanceof DOMElement && $parent->tagName === 'div'
				&& in_array( 'mw-heading', preg_split( '/\s+/', $parent->getAttribute( 'class' ) ), true )
			) {
				$block = $parent;
			}
			$block->parentNode->insertBefore(
				$document->createTextNode( ' ' . sprintf( self::MARKER, $n ) . ' ' ),
				$block
			);
		}
	}

	private static function anchorOf( DOMXPath $xpath, DOMElement $heading ): ?string {
		foreach ( [ 'data-mw-anchor', 'id' ] as $attribute ) {
			if ( $heading->hasAttribute( $attribute ) ) {
				return $heading->getAttribute( $attribute );
			}
		}
		$headline = $xpath->query(
			'.//span[@id][contains(concat(" ", normalize-space(@class), " "), " mw-headline ")]',
			$heading
		)->item( 0 );
		return $headline instanceof DOMElement ? $headline->getAttribute( 'id' ) : null;
	}

	/**
	 * Section heading as plain text, cleaned like WikiTextStructure::headings() does.
	 */
	private static function headingText( string $line ): string {
		$line = preg_replace( '/<\/?span>/', '', $line );
		$line = str_replace( [ '&#91;', '&#93;' ], [ '[', ']' ], $line );
		$line = preg_replace( '/<sup>\s*\[\s*\d+\s*\]\s*<\/sup>/i', '', $line );
		return trim( Sanitizer::stripAllTags( $line ) );
	}

	/**
	 * @param DOMXPath $xpath
	 * @param string[] $queries
	 * @return DOMNode[] The removed nodes
	 */
	private static function removeAll( DOMXPath $xpath, array $queries ): array {
		$removed = [];
		foreach ( $queries as $query ) {
			foreach ( iterator_to_array( $xpath->query( $query ) ) as $node ) {
				$node->parentNode?->removeChild( $node );
				$removed[] = $node;
			}
		}
		return $removed;
	}

	private static function parse( string $html ): DOMDocument {
		// libxml drops a lone space between two tags, which glues words together (T55086).
		$html = str_replace( '> <', '>&#32;<', $html );
		$document = new DOMDocument();
		$document->loadHTML(
			'<!DOCTYPE html><html><head><meta charset="UTF-8"/></head><body>' . $html . '</body></html>',
			LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_PARSEHUGE
		);
		return $document;
	}

	/**
	 * Removes scripts and puts a space at the start and end of each block element, so that the
	 * text content of any element separates words the way the page shows them.
	 */
	private static function separateBlocks( DOMDocument $document, DOMXPath $xpath ): void {
		foreach ( iterator_to_array( $xpath->query( '//script' ) ) as $script ) {
			$script->parentNode->removeChild( $script );
		}
		$blocks = $xpath->query( implode( '|', array_map(
			static fn ( string $tag ) => "//$tag",
			self::BLOCK_ELEMENTS
		) ) );
		foreach ( $blocks as $block ) {
			$block->insertBefore( $document->createTextNode( ' ' ), $block->firstChild );
			$block->appendChild( $document->createTextNode( ' ' ) );
		}
	}

	/**
	 * Text of a node after separateBlocks(), with runs of whitespace collapsed as
	 * Sanitizer::stripAllTags() collapses them. Reading the DOM is many times faster than
	 * serializing the node and tokenizing it again.
	 */
	private static function textOf( DOMNode $node ): string {
		return trim( preg_replace( '/[ \r\n\t]+/', ' ', $node->textContent ) );
	}

	/**
	 * @param string[] $selectors
	 * @throws InvalidArgumentException Naming the first selector with syntax this class does not support
	 */
	public static function checkSelectors( array $selectors ): void {
		array_map( [ self::class, 'toXPath' ], $selectors );
	}

	/**
	 * Converts a simple CSS selector to an XPath query.
	 *
	 * @throws InvalidArgumentException For selectors with other syntax
	 */
	private static function toXPath( string $selector ): string {
		$query = '';
		foreach ( preg_split( '/\s+/', trim( $selector ) ) as $compound ) {
			if ( !preg_match( '/^([a-z][a-z0-9]*)?((?:[.#][\w-]+)*)$/iu', $compound, $match ) || $compound === '' ) {
				throw new InvalidArgumentException( "Unsupported selector \"$selector\" in " .
					'$wgMeiliSearchExcludeSelectors. Use tag names, .class, #id, combinations like ' .
					'div.navbox, and spaces between ancestor and descendant.' );
			}
			$query .= '//' . ( $match[1] === '' ? '*' : strtolower( $match[1] ) );
			preg_match_all( '/([.#])([\w-]+)/u', $match[2], $parts, PREG_SET_ORDER );
			foreach ( $parts as [ , $kind, $name ] ) {
				$query .= $kind === '.'
					? "[contains(concat(' ', normalize-space(@class), ' '), ' $name ')]"
					: "[@id='$name']";
			}
		}
		return $query;
	}
}
