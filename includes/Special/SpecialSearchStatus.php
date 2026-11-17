<?php

namespace MediaWiki\Extension\MeiliSearch\Special;

use MediaWiki\Extension\MeiliSearch\StatusReport;
use MediaWiki\Html\Html;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;

/**
 * Special:SearchStatus shows whether search works and why not. Public, holds no secrets.
 */
class SpecialSearchStatus extends SpecialPage {
	public function __construct(
		private readonly StatusReport $statusReport
	) {
		parent::__construct( 'SearchStatus' );
	}

	/** @inheritDoc */
	public function execute( $subPage ) {
		$this->setHeaders();
		$this->outputHeader( 'meilisearch-searchstatus-summary' );
		$report = $this->statusReport->collect( true );

		$this->getOutput()->addHTML(
			$this->verdict( $report ) .
			$this->section( 'meilisearch-status-server', $this->serverRows( $report ) ) .
			$this->section( 'meilisearch-status-index', $this->indexRows( $report['index'] ) ) .
			$this->section( 'meilisearch-status-documents', $this->documentRows( $report['documents'] ) ) .
			$this->namespaceTable( $report['namespaces'] ) .
			$this->indexTable( $report['indexes'] )
		);
	}

	private function verdict( array $report ): string {
		if ( $report['healthy'] ) {
			return Html::successBox( $this->msg( 'meilisearch-status-verdict-healthy' )->parse() );
		}
		$items = '';
		foreach ( $report['problems'] as $problem ) {
			$items .= Html::rawElement( 'li', [], $this->problemMessage( $problem, $report )->parse() );
		}
		// meilisearch-status-verdict-degraded, -database, -none
		$verdict = $report['backend'] === 'meilisearch' ? 'degraded' : $report['backend'];
		$html = $this->msg( "meilisearch-status-verdict-$verdict" )->parse() . Html::rawElement( 'ul', [], $items );
		return $verdict === 'none' ? Html::errorBox( $html ) : Html::warningBox( $html );
	}

	private function problemMessage( string $problem, array $report ): Message {
		// Messages used here:
		// * meilisearch-status-problem-unreachable
		// * meilisearch-status-problem-search-failed
		// * meilisearch-status-problem-slow
		// * meilisearch-status-problem-not-ready
		// * meilisearch-status-problem-breaker-open
		// * meilisearch-status-problem-schema-outdated
		// * meilisearch-status-problem-drift
		// * meilisearch-status-problem-sync-stale
		// * meilisearch-status-problem-sync-error
		$message = $this->msg( "meilisearch-status-problem-$problem" );
		return match ( $problem ) {
			'slow' => $message->numParams( $report['server']['latencyms'], StatusReport::SLOW_MS ),
			'drift' => $message->numParams( abs( $report['documents']['drift'] ) ),
			default => $message,
		};
	}

	/**
	 * @param string $headingKey
	 * @param array<string,string> $rows HTML of each value by label message key
	 * @return string
	 */
	private function section( string $headingKey, array $rows ): string {
		$body = '';
		foreach ( $rows as $labelKey => $valueHtml ) {
			$body .= Html::rawElement( 'tr', [],
				Html::element( 'th', [], $this->msg( $labelKey )->text() ) .
				Html::rawElement( 'td', [], $valueHtml )
			);
		}
		return Html::element( 'h2', [], $this->msg( $headingKey )->text() ) .
			Html::rawElement( 'table', [ 'class' => 'wikitable mw-meilisearch-status' ], $body );
	}

	private function serverRows( array $report ): array {
		$server = $report['server'];
		$rows = [
			// meilisearch-status-backend-meilisearch, -database, -none
			'meilisearch-status-backend' => $this->msg( 'meilisearch-status-backend-' . $report['backend'] )->escaped(),
			'meilisearch-status-generated' => $this->time( $report['generated'] ),
			'meilisearch-status-reachable' => $this->yesNo( $server['reachable'] ),
			'meilisearch-status-version' => $this->text( $server['version'] ),
			'meilisearch-status-latency' => $server['latencyms'] === null
				? $this->unknown()
				: $this->msg( 'meilisearch-status-milliseconds' )->numParams( $server['latencyms'] )->escaped(),
			'meilisearch-status-breaker' => $this->msg(
				$report['breakeropen'] ? 'meilisearch-status-breaker-open' : 'meilisearch-status-breaker-closed'
			)->escaped(),
			'meilisearch-status-fallback' => $this->msg(
				$report['fallback'] ? 'meilisearch-status-on' : 'meilisearch-status-off'
			)->escaped(),
		];
		if ( $server['error'] !== null ) {
			$rows['meilisearch-status-server-error'] = Html::element( 'code', [], $server['error'] );
		}
		return $rows;
	}

	private function indexRows( array $index ): array {
		$build = $index['build'];
		return [
			'meilisearch-status-ready' => $this->yesNo( $index['ready'] ),
			'meilisearch-status-expected-schema' => Html::element( 'code', [], $index['expectedschema'] ),
			'meilisearch-status-active-schema' => $index['activeschema'] === null
				? $this->msg( 'meilisearch-status-none' )->escaped()
				: Html::element( 'code', [], $index['activeschema'] ),
			'meilisearch-status-build' => $build === null
				? $this->msg( 'meilisearch-status-build-none' )->escaped()
				: $this->msg( 'meilisearch-status-build-progress' )
					->numParams( $build['percent'], $build['done'], $build['total'] )
					->params( $this->getLanguage()->userTimeAndDate( $build['started'], $this->getUser() ) )
					->escaped(),
			'meilisearch-status-last-sync' => $this->time( $index['lastsync'] ),
			'meilisearch-status-last-reconcile' => $this->time( $index['lastreconcile'] ),
			'meilisearch-status-last-error' => $index['lasterror'] === null
				? $this->msg( 'meilisearch-status-none' )->escaped()
				: Html::element( 'code', [], $index['lasterror'] ),
		];
	}

	private function documentRows( array $documents ): array {
		return [
			'meilisearch-status-wiki-pages' => $this->number( $documents['wikipages'] ),
			'meilisearch-status-page-documents' => $this->number( $documents['pages'] ),
			'meilisearch-status-drift' => $this->signedNumber( $documents['drift'] ),
			'meilisearch-status-section-documents' => $this->number( $documents['sections'] ),
			'meilisearch-status-miss-documents' => $this->number( $documents['misses'] ),
		];
	}

	private function namespaceTable( array $namespaces ): string {
		$language = $this->getLanguage();
		$rows = [];
		foreach ( $namespaces as $namespace ) {
			$name = $namespace['namespace'] === NS_MAIN
				? $this->msg( 'blanknamespace' )->text()
				// Pages can remain in the namespace of an extension that was removed
				: ( $language->getFormattedNsText( $namespace['namespace'] ) ?: (string)$namespace['namespace'] );
			$rows[] = [
				htmlspecialchars( $name ),
				$this->number( $namespace['wikipages'] ),
				$this->number( $namespace['documents'] ),
				$this->signedNumber(
					$namespace['documents'] === null ? null : $namespace['documents'] - $namespace['wikipages']
				),
			];
		}
		return $this->table( 'meilisearch-status-namespaces', [
			'meilisearch-status-heading-namespace',
			'meilisearch-status-heading-wiki-pages',
			'meilisearch-status-heading-documents',
			'meilisearch-status-heading-difference',
		], $rows );
	}

	private function indexTable( array $indexes ): string {
		$rows = [];
		foreach ( $indexes as $index ) {
			$rows[] = [
				Html::element( 'code', [], $index['uid'] ),
				$this->number( $index['documents'] ),
				$index['bytes'] === null
					? $this->unknown()
					: htmlspecialchars( $this->getLanguage()->formatSize( $index['bytes'] ) ),
				$this->yesNo( $index['indexing'] ),
			];
		}
		return $this->table( 'meilisearch-status-indexes', [
			'meilisearch-status-heading-index',
			'meilisearch-status-heading-documents',
			'meilisearch-status-heading-size',
			'meilisearch-status-heading-indexing',
		], $rows );
	}

	/**
	 * @param string $headingKey
	 * @param string[] $columnKeys
	 * @param string[][] $rows HTML of each cell
	 * @return string
	 */
	private function table( string $headingKey, array $columnKeys, array $rows ): string {
		$head = '';
		foreach ( $columnKeys as $columnKey ) {
			$head .= Html::element( 'th', [], $this->msg( $columnKey )->text() );
		}
		$body = '';
		foreach ( $rows as $cells ) {
			$body .= Html::rawElement( 'tr', [], implode( '', array_map(
				static fn ( $cell ) => Html::rawElement( 'td', [], $cell ),
				$cells
			) ) );
		}
		return Html::element( 'h2', [], $this->msg( $headingKey )->text() ) .
			Html::rawElement( 'table', [ 'class' => 'wikitable mw-meilisearch-status' ],
				Html::rawElement( 'tr', [], $head ) . $body
			);
	}

	private function yesNo( bool $value ): string {
		return $this->msg( $value ? 'meilisearch-status-yes' : 'meilisearch-status-no' )->escaped();
	}

	private function number( ?int $value ): string {
		return $value === null ? $this->unknown() : htmlspecialchars( $this->getLanguage()->formatNum( $value ) );
	}

	private function signedNumber( ?int $value ): string {
		if ( $value === null ) {
			return $this->unknown();
		}
		return ( $value > 0 ? '+' : '' ) . htmlspecialchars( $this->getLanguage()->formatNum( $value ) );
	}

	private function text( ?string $value ): string {
		return $value === null ? $this->unknown() : htmlspecialchars( $value );
	}

	private function time( ?string $isoTime ): string {
		if ( $isoTime === null ) {
			return $this->msg( 'meilisearch-status-never' )->escaped();
		}
		return htmlspecialchars( $this->getLanguage()->userTimeAndDate( $isoTime, $this->getUser() ) );
	}

	private function unknown(): string {
		return $this->msg( 'meilisearch-status-unknown' )->escaped();
	}

	/** @inheritDoc */
	public function getDescription() {
		return $this->msg( 'meilisearch-searchstatus' );
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'wiki';
	}
}
