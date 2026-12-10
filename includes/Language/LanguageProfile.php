<?php

namespace MediaWiki\Extension\MeiliSearch\Language;

use IntlBreakIterator;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Language\ILanguageConverter;
use MediaWiki\Language\Language;
use MediaWiki\Languages\LanguageConverterFactory;
use Normalizer;
use Overtrue\Pinyin\Pinyin;
use Transliterator;
use Wamania\Snowball\NotFoundException;
use Wamania\Snowball\Stemmer\Stemmer;
use Wamania\Snowball\StemmerFactory;

/**
 * Everything that depends on the wiki's language: the Meilisearch locale, the extra name
 * forms that let people find a page by a variant, a single character or pinyin,
 * the folded keys for exact name lookups, word stems and word counts.
 */
class LanguageProfile {
	/** MediaWiki base language code to the ISO 639-3 code Meilisearch takes. */
	private const LOCALES = [
		'af' => 'afr', 'ak' => 'aka', 'am' => 'amh', 'ar' => 'ara', 'az' => 'aze', 'be' => 'bel',
		'bg' => 'bul', 'bn' => 'ben', 'ca' => 'cat', 'cs' => 'ces', 'cy' => 'cym', 'da' => 'dan',
		'de' => 'deu', 'el' => 'ell', 'en' => 'eng', 'eo' => 'epo', 'es' => 'spa', 'et' => 'est',
		'fa' => 'pes', 'fi' => 'fin', 'fr' => 'fra', 'gu' => 'guj', 'he' => 'heb', 'hi' => 'hin',
		'hr' => 'hrv', 'hu' => 'hun', 'hy' => 'hye', 'id' => 'ind', 'it' => 'ita', 'ja' => 'jpn',
		'jv' => 'jav', 'ka' => 'kat', 'km' => 'khm', 'kn' => 'kan', 'ko' => 'kor', 'la' => 'lat',
		'lt' => 'lit', 'lv' => 'lav', 'mk' => 'mkd', 'ml' => 'mal', 'mr' => 'mar', 'my' => 'mya',
		'nb' => 'nob', 'ne' => 'nep', 'nl' => 'nld', 'no' => 'nob', 'or' => 'ori', 'pa' => 'pan',
		'pl' => 'pol', 'pt' => 'por', 'ro' => 'ron', 'ru' => 'rus', 'si' => 'sin', 'sk' => 'slk',
		'sl' => 'slv', 'sn' => 'sna', 'sr' => 'srp', 'sv' => 'swe', 'ta' => 'tam', 'te' => 'tel',
		'th' => 'tha', 'tk' => 'tuk', 'tl' => 'tgl', 'tr' => 'tur', 'uk' => 'ukr', 'ur' => 'urd',
		'uz' => 'uzb', 'vi' => 'vie', 'yi' => 'yid', 'zh' => 'cmn', 'zu' => 'zul',
	];

	private const CJK = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';

	/** MediaWiki base language codes that the Snowball stemmers know by another code. */
	private const STEMMER_CODES = [ 'nb' => 'no', 'nn' => 'no' ];

	private Language $contentLanguage;
	/** The content language, or its parent when only the parent converts between variants (zh-cn to zh) */
	private Language $variantLanguage;
	private LanguageConverterFactory $converterFactory;
	private HookContainer $hookContainer;
	private ?ILanguageConverter $converter = null;
	private static ?Transliterator $latinAscii = null;
	private ?Stemmer $stemmer;

	/**
	 * @param Language $contentLanguage
	 * @param Language $variantLanguage
	 * @param LanguageConverterFactory $converterFactory
	 * @param HookContainer $hookContainer
	 * @param bool $stemming Whether page names get stems ($wgMeiliSearchStemming)
	 */
	public function __construct(
		Language $contentLanguage,
		Language $variantLanguage,
		LanguageConverterFactory $converterFactory,
		HookContainer $hookContainer,
		bool $stemming
	) {
		$this->contentLanguage = $contentLanguage;
		$this->variantLanguage = $variantLanguage;
		$this->converterFactory = $converterFactory;
		$this->hookContainer = $hookContainer;
		$this->stemmer = $stemming ? $this->stemmerFor( $contentLanguage->getCode() ) : null;
	}

	private function stemmerFor( string $languageCode ): ?Stemmer {
		// A wiki updated without `composer update` lacks the library. Without stems it still works.
		if ( !class_exists( StemmerFactory::class ) ) {
			return null;
		}
		$base = strtolower( explode( '-', $languageCode )[0] );
		try {
			return StemmerFactory::create( self::STEMMER_CODES[$base] ?? $base );
		} catch ( NotFoundException ) {
			return null;
		}
	}

	/**
	 * Whether page names get Snowball stems: $wgMeiliSearchStemming is on and a stemmer covers
	 * the content language.
	 */
	public function stemsNames(): bool {
		return $this->stemmer !== null;
	}

	/**
	 * @return string[] The words of the text in lower case, without punctuation
	 */
	public function words( string $text ): array {
		preg_match_all( '/[\p{L}\p{M}\p{N}]+/u', mb_strtolower( $text ), $matches );
		return $matches[0];
	}

	/**
	 * @param string[] $words From words()
	 * @return string[] The stem of each word, so "overdosing" and "overdose" both give "overdos".
	 *  Only call it when stemsNames() is true
	 */
	public function stems( array $words ): array {
		return array_map( fn ( string $word ) => $this->stemmer->stem( $word ), $words );
	}

	/**
	 * @return string|null Meilisearch locale of the content language, null when Meilisearch has none
	 */
	public function locale(): ?string {
		$base = strtolower( explode( '-', $this->contentLanguage->getCode() )[0] );
		return self::LOCALES[$base] ?? null;
	}

	/**
	 * @return array{locales?: string[]} The search parameter for locale(), none when it is null
	 */
	public function localesParameter(): array {
		$locale = $this->locale();
		return $locale === null ? [] : [ 'locales' => [ $locale ] ];
	}

	/**
	 * Extra forms of one page name, for the name_* fields.
	 *
	 * @return array<string,string[]> The fields name_variants, name_chars, name_latin and
	 *  name_initials
	 */
	public function nameVariants( string $name ): array {
		$variants = $this->variantsOf( $name );
		$widthFolded = $this->normalizeQuery( $name );
		if ( $widthFolded !== $name ) {
			$variants[] = $widthFolded;
		}
		$chars = [];
		foreach ( array_merge( [ $name ], $variants ) as $form ) {
			$split = $this->splitCharacters( $form );
			if ( $split !== null ) {
				$chars[] = $split;
			}
		}
		$fields = [
			'name_variants' => $variants,
			'name_chars' => array_values( array_unique( $chars ) ),
			'name_latin' => [],
			'name_initials' => [],
		];
		if ( $this->isChinese() ) {
			$han = implode( '', preg_match_all( '/\p{Han}+/u', $name, $matches ) ? $matches[0] : [] );
			if ( $han !== '' ) {
				// Run together as one word, so "xingguang" and the initials "xg" both find 星光.
				$fields['name_latin'][] = Pinyin::sentence( $han, 'none' )->join( '' );
				$fields['name_initials'][] = Pinyin::abbr( $han )->join( '' );
			}
		}
		$this->hookContainer->run( 'MeiliSearchNameVariants', [ $name, &$fields ] );
		return $fields;
	}

	/**
	 * Query text with full-width letters, digits and punctuation folded to their usual forms
	 * (NFKC), which Meilisearch does not do itself. Typing with a CJK input method often
	 * produces them.
	 */
	public function normalizeQuery( string $text ): string {
		$normalized = Normalizer::normalize( $text, Normalizer::FORM_KC );
		return is_string( $normalized ) ? $normalized : $text;
	}

	/**
	 * Key for a code such as "7-4" or "B-12" that keeps its separators, so "74" does not match "7-4".
	 *
	 * @return string|null Null unless the text is one word of two or more characters with a digit
	 */
	public function codeKey( string $text ): ?string {
		$code = mb_strtolower( trim( $this->normalizeQuery( $text ) ) );
		if ( mb_strlen( $code ) < 2 || preg_match( '/\s/u', $code ) || !preg_match( '/\d/u', $code ) ) {
			return null;
		}
		return "code:$code";
	}

	/**
	 * Key for exact name lookups that ignores case, width, spacing and punctuation.
	 */
	public function foldKey( string $text ): string {
		$text = Normalizer::normalize( $text, Normalizer::FORM_KC );
		if ( $text === false ) {
			return '';
		}
		return preg_replace( '/[\s\p{P}\p{S}\p{Z}\p{C}]+/u', '', mb_strtolower( $text ) ) ?? '';
	}

	/**
	 * The key of foldKey() without the marks on Latin letters and after ICU's Latin-ASCII
	 * transliteration, so "miguel bose" or "soren" finds a name written "Miguel Bosé" or "Søren".
	 * Only Latin letters change: in other scripts, such as kana, a mark makes another letter.
	 */
	public function looseKey( string $text ): string {
		// Latin-ASCII alone keeps a second mark that has no precomposed letter, as in "ẹ́".
		self::$latinAscii ??= Transliterator::createFromRules(
			':: NFD; [:Latin:] { [:Mn:]+ > ; :: NFC; :: [:Latin:] Latin-ASCII;'
		);
		$ascii = self::$latinAscii ? self::$latinAscii->transliterate( $text ) : false;
		return $this->foldKey( $ascii === false ? $text : $ascii );
	}

	/**
	 * Number of words by ICU word boundaries, so text without spaces between words is counted right.
	 */
	public function wordCount( string $text ): int {
		if ( $text === '' ) {
			return 0;
		}
		$iterator = IntlBreakIterator::createWordInstance( $this->contentLanguage->getHtmlCode() );
		$iterator->setText( $text );
		$count = 0;
		while ( $iterator->next() !== IntlBreakIterator::DONE ) {
			// Statuses below WORD_NONE_LIMIT are spaces and punctuation.
			if ( $iterator->getRuleStatus() >= IntlBreakIterator::WORD_NONE_LIMIT ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * @return string[] Every language variant of the name that differs from it
	 */
	private function variantsOf( string $name ): array {
		if ( $this->converterFactory->isConversionDisabled() ) {
			return [];
		}
		$this->converter ??= $this->converterFactory->getLanguageConverter( $this->variantLanguage );
		if ( !$this->converter->hasVariants() ) {
			return [];
		}
		$variants = array_unique( $this->converter->autoConvertToAllVariants( $name ) );
		return array_values( array_diff( $variants, [ $name ] ) );
	}

	/**
	 * Han, kana and Hangul characters of a name as separate words, Latin letter and digit runs whole,
	 * so 图书馆 finds 星光图书馆 and B12号站 becomes "B12 号 站".
	 */
	private function splitCharacters( string $name ): ?string {
		if ( !preg_match( '/[' . self::CJK . ']/u', $name ) ) {
			return null;
		}
		preg_match_all(
			'/[' . self::CJK . ']|(?:(?![' . self::CJK . '])[\p{L}\p{N}])+/u',
			$name,
			$matches
		);
		return implode( ' ', $matches[0] );
	}

	private function isChinese(): bool {
		return explode( '-', $this->contentLanguage->getCode() )[0] === 'zh';
	}
}
