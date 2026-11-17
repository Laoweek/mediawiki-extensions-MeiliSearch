<?php

namespace MediaWiki\Extension\MeiliSearch\Document;

/**
 * Searchable text of one page, split the way the pages and sections indexes need it.
 */
class ExtractedText {
	/**
	 * @param string $openingText Text before the first heading, '' when the page has no headings
	 * @param string $text All text except auxiliary text
	 * @param string[] $auxiliaryText Tables, captions and other text marked as auxiliary
	 * @param string[] $headings Section headings
	 * @param array[] $sections The lead (n = 0) and each section: n, heading, anchor, text
	 */
	public function __construct(
		public readonly string $openingText,
		public readonly string $text,
		public readonly array $auxiliaryText,
		public readonly array $headings,
		public readonly array $sections
	) {
	}

	/**
	 * For content that is not wikitext: all of it is one lead section.
	 */
	public static function fromPlainText( string $text ): self {
		return new self( '', $text, [], [], [ [ 'n' => 0, 'heading' => '', 'anchor' => '', 'text' => $text ] ] );
	}
}
