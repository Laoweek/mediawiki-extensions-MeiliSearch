<?php

namespace MediaWiki\Extension\MeiliSearch\Maintenance;

use MediaWiki\Extension\MeiliSearch\MeiliSearchEngine;
use MediaWiki\Extension\MeiliSearch\Search\Backend;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Search\ISearchResultSet;
use MediaWiki\Search\SearchEngine;
use MediaWiki\Title\Title;
use StatusValue;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

/**
 * Measures search quality against a file of queries and the pages each should find, on the
 * three surfaces readers use: completion (type-ahead, as the REST API runs it), full text
 * (Special:Search) and go (Enter on an exact or near title match).
 */
class EvaluateSearch extends Maintenance {
	private const SURFACES = [ 'completion', 'fulltext', 'go' ];
	private const RESULT_LIMIT = 10;
	private const SHOWN_RESULTS = 3;

	/** @var array<string,string> Prefixed text of each title looked up, after following a redirect */
	private array $resolved = [];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'MeiliSearch' );
		$this->addDescription( 'Measure how often search puts an acceptable page first (top-1) or ' .
			'in the first three results (top-3), per surface: completion, fulltext and go' );
		$this->addOption( 'file', 'TSV file with a header row and the columns query and acceptable_targets ' .
			'(titles separated by |), and optionally weight (default 1). Rows without targets are skipped',
			true, true );
		$this->addOption( 'json', 'Print the results as JSON' );
		$this->addOption( 'min-top1', 'Exit with status 1 when the top-1 share of a surface is below a value ' .
			'from 0 to 1, for example fulltext:0.85. Repeatable', false, true, false, true );
	}

	public function execute() {
		$thresholds = $this->parseThresholds( $this->getOption( 'min-top1', [] ) );
		[ $rows, $skipped ] = $this->readRows( $this->getOption( 'file' ) );
		if ( !$rows ) {
			$this->fatalError( 'The file has no rows with acceptable_targets.' );
		}

		$services = $this->getServiceContainer();
		$engine = $services->getSearchEngineFactory()->create();
		if ( $engine instanceof MeiliSearchEngine && !$services->get( 'MeiliSearch.IndexState' )->isReady() ) {
			$this->fatalError( 'The Meilisearch index is not ready, so every search would come from the ' .
				'database. Run MeiliSearch:Sync until the build finishes.' );
		}

		$outcomes = [];
		$fallbacks = 0;
		foreach ( $rows as $row ) {
			foreach ( self::SURFACES as $surface ) {
				$titles = $this->resolveAll( $this->search( $surface, $row['query'] ) );
				$fallbacks += Backend::last() === Backend::DATABASE ? 1 : 0;
				$outcomes[$surface][] = $row + [
					'results' => $titles,
					'rank' => self::rankOf( $titles, $row['targets'] ),
				];
			}
		}

		$report = [
			'file' => $this->getOption( 'file' ),
			'engine' => get_class( $engine ),
			'queries' => count( $rows ),
			'skipped' => $skipped,
			'fallbacks' => $fallbacks,
			'surfaces' => [],
			'misses' => [],
		];
		foreach ( $outcomes as $surface => $surfaceOutcomes ) {
			$report['surfaces'][$surface] = self::score( $surfaceOutcomes );
			$report['misses'][$surface] = self::misses( $surfaceOutcomes );
		}

		if ( $this->hasOption( 'json' ) ) {
			$this->output( json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE |
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		} else {
			$this->printReport( $report );
		}

		$failures = [];
		foreach ( $thresholds as [ $surface, $minimum ] ) {
			$top1 = $report['surfaces'][$surface]['top1'];
			if ( $top1 < $minimum ) {
				$failures[] = sprintf( '%s top-1 %.3f is below %.3f', $surface, $top1, $minimum );
			}
		}
		if ( $failures ) {
			$this->fatalError( implode( "\n", $failures ) );
		}
	}

	/**
	 * @param string[] $values
	 * @return array[] Pairs of surface and minimum top-1 share
	 */
	private function parseThresholds( array $values ): array {
		$thresholds = [];
		foreach ( $values as $value ) {
			$parts = explode( ':', $value, 2 );
			if ( count( $parts ) !== 2 || !in_array( $parts[0], self::SURFACES, true ) ||
				!is_numeric( $parts[1] ) || $parts[1] < 0 || $parts[1] > 1
			) {
				$this->fatalError( "Bad --min-top1 '$value'. Write <surface>:<share>, where the surface is one of " .
					implode( ', ', self::SURFACES ) . ' and the share is from 0 to 1, for example fulltext:0.85.' );
			}
			$thresholds[] = [ $parts[0], (float)$parts[1] ];
		}
		return $thresholds;
	}

	/**
	 * @param string $path
	 * @return array{0:array[],1:int} Rows with `line`, `query`, `weight` and `targets` (prefixed texts
	 *  after following redirects), and the number of rows skipped because they have no targets
	 */
	private function readRows( string $path ): array {
		$lines = file( $path, FILE_IGNORE_NEW_LINES );
		if ( $lines === false || !$lines ) {
			$this->fatalError( "Cannot read $path, or it is empty." );
		}
		$header = explode( "\t", rtrim( preg_replace( '/^\xEF\xBB\xBF/', '', $lines[0] ), "\r" ) );
		$columns = array_flip( $header );
		foreach ( [ 'query', 'acceptable_targets' ] as $required ) {
			if ( !isset( $columns[$required] ) ) {
				$this->fatalError( "The header of $path has no column '$required'." );
			}
		}

		$rows = [];
		$skipped = 0;
		foreach ( array_slice( $lines, 1, null, true ) as $index => $line ) {
			$lineNumber = $index + 1;
			$line = rtrim( $line, "\r" );
			if ( trim( $line ) === '' ) {
				continue;
			}
			$fields = explode( "\t", $line );
			$query = trim( $fields[$columns['query']] ?? '' );
			$targets = $this->parseTargets( $fields[$columns['acceptable_targets']] ?? '', $lineNumber );
			if ( $query === '' || !$targets ) {
				$skipped++;
				continue;
			}
			$weight = isset( $columns['weight'] ) ? trim( $fields[$columns['weight']] ?? '' ) : '';
			if ( $weight !== '' && ( !is_numeric( $weight ) || $weight < 0 ) ) {
				$this->fatalError( "Line $lineNumber: the weight '$weight' is not a number of 0 or more." );
			}
			$rows[] = [
				'line' => $lineNumber,
				'query' => $query,
				'weight' => $weight === '' ? 1.0 : (float)$weight,
				'targets' => $targets,
			];
		}
		return [ $rows, $skipped ];
	}

	/**
	 * @return string[] Prefixed texts of the pages, after following redirects. Section links
	 *  count as their page.
	 */
	private function parseTargets( string $field, int $lineNumber ): array {
		$targets = [];
		foreach ( explode( '|', $field ) as $text ) {
			if ( trim( $text ) === '' ) {
				continue;
			}
			$title = Title::newFromText( trim( $text ) );
			if ( !$title ) {
				$this->error( "Line $lineNumber: '$text' is not a valid title, ignoring it." );
				continue;
			}
			$targets[] = $this->resolve( $title );
		}
		return array_values( array_unique( $targets ) );
	}

	/**
	 * @return Title[] Results in order, at most RESULT_LIMIT
	 */
	private function search( string $surface, string $query ): array {
		$services = $this->getServiceContainer();
		if ( $surface === 'go' ) {
			// Special:Search only tries Go for text that can be a title
			if ( Title::newFromText( $query ) === null ) {
				return [];
			}
			$title = $services->getTitleMatcher()->getNearMatch( $query );
			return $title ? [ $title ] : [];
		}

		$engine = $this->newEngine();
		if ( $surface === 'completion' ) {
			$titles = [];
			foreach ( $engine->completionSearchWithVariants( $query )->getSuggestions() as $suggestion ) {
				$titles[] = $suggestion->getSuggestedTitle();
			}
			return array_filter( $titles );
		}

		// As Special:Search runs it, which shows the results of a rewritten query when the
		// query itself finds nothing
		$engine->setFeatureData( 'rewrite', true );
		$results = $engine->searchText( $query );
		if ( $results instanceof StatusValue ) {
			$results = $results->getValue();
		}
		if ( !$results instanceof ISearchResultSet ) {
			return [];
		}
		return array_map( static fn ( $result ) => $result->getTitle(), $results->extractResults() );
	}

	private function newEngine(): SearchEngine {
		$services = $this->getServiceContainer();
		$engine = $services->getSearchEngineFactory()->create();
		$engine->setNamespaces( $services->getSearchEngineConfig()->defaultNamespaces() );
		$engine->setLimitOffset( self::RESULT_LIMIT, 0 );
		return $engine;
	}

	/**
	 * @param Title[] $titles
	 * @return string[] Prefixed texts after following redirects, without duplicates
	 */
	private function resolveAll( array $titles ): array {
		return array_values( array_unique( array_map( fn ( Title $title ) => $this->resolve( $title ), $titles ) ) );
	}

	/**
	 * Follow one redirect, as a reader opening the title does.
	 */
	private function resolve( Title $title ): string {
		$text = $title->getPrefixedText();
		if ( !isset( $this->resolved[$text] ) ) {
			$services = $this->getServiceContainer();
			$target = $title->canExist() ? $services->getRedirectLookup()->getRedirectTarget( $title ) : null;
			$this->resolved[$text] = $target ? $services->getTitleFormatter()->getPrefixedText( $target ) : $text;
		}
		return $this->resolved[$text];
	}

	/**
	 * @param string[] $results
	 * @param string[] $targets
	 * @return int|null 1-based position of the first acceptable result
	 */
	private static function rankOf( array $results, array $targets ): ?int {
		foreach ( $results as $position => $result ) {
			if ( in_array( $result, $targets, true ) ) {
				return $position + 1;
			}
		}
		return null;
	}

	/**
	 * @param array[] $outcomes
	 * @return array<string,float|int>
	 */
	private static function score( array $outcomes ): array {
		$top1 = $top3 = $weightedTop1 = $weightedTop3 = $totalWeight = 0.0;
		foreach ( $outcomes as $outcome ) {
			$isTop1 = $outcome['rank'] === 1;
			$isTop3 = $outcome['rank'] !== null && $outcome['rank'] <= 3;
			$top1 += $isTop1 ? 1 : 0;
			$top3 += $isTop3 ? 1 : 0;
			$weightedTop1 += $isTop1 ? $outcome['weight'] : 0;
			$weightedTop3 += $isTop3 ? $outcome['weight'] : 0;
			$totalWeight += $outcome['weight'];
		}
		$count = count( $outcomes );
		return [
			'top1' => round( $top1 / $count, 4 ),
			'top3' => round( $top3 / $count, 4 ),
			'weightedtop1' => $totalWeight > 0 ? round( $weightedTop1 / $totalWeight, 4 ) : null,
			'weightedtop3' => $totalWeight > 0 ? round( $weightedTop3 / $totalWeight, 4 ) : null,
			'queries' => $count,
		];
	}

	/**
	 * @param array[] $outcomes
	 * @return array[] Outcomes whose first result is not acceptable, heaviest first
	 */
	private static function misses( array $outcomes ): array {
		$misses = [];
		foreach ( $outcomes as $outcome ) {
			if ( $outcome['rank'] !== 1 ) {
				$misses[] = [
					'line' => $outcome['line'],
					'query' => $outcome['query'],
					'weight' => $outcome['weight'],
					'rank' => $outcome['rank'],
					'targets' => $outcome['targets'],
					'results' => array_slice( $outcome['results'], 0, self::SHOWN_RESULTS ),
				];
			}
		}
		usort( $misses, static fn ( $a, $b ) => $b['weight'] <=> $a['weight'] );
		return $misses;
	}

	private function printReport( array $report ): void {
		$this->output( sprintf( "%d queries from %s with %s, %d rows without targets skipped.\n",
			$report['queries'], $report['file'], $report['engine'], $report['skipped'] ) );
		if ( $report['fallbacks'] > 0 ) {
			$this->output( "{$report['fallbacks']} searches were answered by the database, not Meilisearch, " .
				"so their scores do not measure Meilisearch.\n" );
		}

		$this->output( sprintf( "\n%-12s %7s %7s %16s %16s\n",
			'surface', 'top-1', 'top-3', 'weighted top-1', 'weighted top-3' ) );
		foreach ( $report['surfaces'] as $surface => $score ) {
			$this->output( sprintf( "%-12s %7.3f %7.3f %16.3f %16.3f\n", $surface,
				$score['top1'], $score['top3'], $score['weightedtop1'] ?? 0, $score['weightedtop3'] ?? 0 ) );
		}

		foreach ( $report['misses'] as $surface => $misses ) {
			$this->output( sprintf( "\n%s: %d queries without an acceptable first result\n",
				$surface, count( $misses ) ) );
			foreach ( $misses as $miss ) {
				$this->output( sprintf( "  %s (line %d, weight %s): %s; expected %s; got %s\n",
					$miss['query'],
					$miss['line'],
					$miss['weight'],
					$miss['rank'] === null ? 'not found' : "rank {$miss['rank']}",
					implode( ' | ', $miss['targets'] ),
					$miss['results'] ? implode( ' | ', $miss['results'] ) : 'nothing'
				) );
			}
		}
	}
}

// @codeCoverageIgnoreStart
$maintClass = EvaluateSearch::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
