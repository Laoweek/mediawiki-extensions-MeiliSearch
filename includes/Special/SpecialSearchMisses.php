<?php

namespace MediaWiki\Extension\MeiliSearch\Special;

use MediaWiki\Cache\LinkBatchFactory;
use MediaWiki\Extension\MeiliSearch\MeiliSearchException;
use MediaWiki\Extension\MeiliSearch\Misses\MissRecorder;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/**
 * Special:SearchMisses lists the searches readers made most often that found nothing, with
 * links to fix each one.
 */
class SpecialSearchMisses extends SpecialPage {
	private const PERIODS = [ 7, 30, 90 ];
	private const MIN_COUNTS = [ 1, 2, 3, 5, 10 ];
	private const LIMITS = [ 50, 100, 250, 500 ];
	private const TOKEN_SALT = 'meilisearch-dismiss-misses';
	private const RESTRICTION = 'meilisearch-misses';
	private const REDIRECT_PRELOAD = 'MediaWiki:Meilisearch-misses-redirect-preload';

	public function __construct(
		private readonly MissRecorder $missRecorder,
		private readonly LinkBatchFactory $linkBatchFactory
	) {
		// MediaWiki 1.47 throws when the constructor gets a restriction, and before 1.46
		// userCanExecute() and isRestricted() read only the restriction the constructor sets.
		if ( version_compare( MW_VERSION, '1.46', '<' ) ) {
			parent::__construct( 'SearchMisses', self::RESTRICTION );
		} else {
			parent::__construct( 'SearchMisses' );
		}
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return self::RESTRICTION;
	}

	/** @inheritDoc */
	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$this->outputHeader( 'meilisearch-searchmisses-summary' );
		$out = $this->getOutput();
		$request = $this->getRequest();

		$filters = [
			'days' => $this->chooseOption( 'days', self::PERIODS, 30 ),
			'mincount' => $this->chooseOption( 'mincount', self::MIN_COUNTS, 2 ),
			'limit' => $this->chooseOption( 'limit', self::LIMITS, 100 ),
		];
		if ( $request->wasPosted() && $request->getCheck( 'dismiss' ) && $this->dismiss( $filters ) ) {
			return;
		}

		if ( !$this->getConfig()->get( 'MeiliSearchRecordMisses' ) ) {
			$out->addHTML( Html::warningBox( $this->msg( 'meilisearch-misses-recording-off' )->parse() ) );
		}
		$this->showFilterForm( $filters );

		try {
			$entries = $this->missRecorder->top( $filters['days'], $filters['mincount'], $filters['limit'] );
		} catch ( MeiliSearchException ) {
			$out->addHTML( Html::errorBox( $this->msg( 'meilisearch-misses-unavailable' )->parse() ) );
			return;
		}
		$titles = $this->titlesOf( $entries );
		$shown = array_filter( $entries, static fn ( $i ) => !$titles[$i]?->isKnown(), ARRAY_FILTER_USE_KEY );

		$summary = $shown
			? $this->msg( 'meilisearch-misses-shown' )->numParams( count( $shown ), $filters['days'] )->parse()
			: $this->msg( 'meilisearch-misses-none' )->numParams( $filters['days'], $filters['mincount'] )->parse();
		$hiddenCount = count( $entries ) - count( $shown );
		if ( $hiddenCount > 0 ) {
			$summary .= ' ' . $this->msg( 'meilisearch-misses-hidden' )->numParams( $hiddenCount )->parse();
		}
		$out->addHTML( Html::rawElement( 'p', [], $summary ) );
		if ( $shown ) {
			$this->showTable( $shown, $titles, $filters );
		}
	}

	/**
	 * @return bool Whether the response is complete (a redirect after a successful dismissal)
	 */
	private function dismiss( array $filters ): bool {
		$out = $this->getOutput();
		if ( !$this->getAuthority()->isAllowed( 'meilisearch-dismiss-misses' ) ) {
			$out->addHTML( Html::errorBox( $this->msg( 'badaccess-group0' )->parse() ) );
			return false;
		}
		if ( !$this->getContext()->getCsrfTokenSet()->matchTokenField( 'wpEditToken', self::TOKEN_SALT ) ) {
			$out->addHTML( Html::errorBox( $this->msg( 'sessionfailure' )->parse() ) );
			return false;
		}
		try {
			$this->missRecorder->dismiss( $this->getRequest()->getText( 'dismiss' ) );
		} catch ( MeiliSearchException ) {
			$out->addHTML( Html::errorBox( $this->msg( 'meilisearch-misses-unavailable' )->parse() ) );
			return false;
		}
		$out->redirect( $this->getPageTitle()->getFullURL( $filters ) );
		return true;
	}

	private function chooseOption( string $name, array $allowed, int $default ): int {
		$value = $this->getRequest()->getInt( $name, $default );
		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	private function showFilterForm( array $filters ): void {
		$options = function ( string $message, array $values ): array {
			$labels = [];
			foreach ( $values as $value ) {
				$labels[$this->msg( $message )->numParams( $value )->text()] = $value;
			}
			return $labels;
		};
		$fields = [
			'days' => [
				'type' => 'select',
				'name' => 'days',
				'label-message' => 'meilisearch-misses-days',
				'options' => $options( 'meilisearch-misses-days-option', self::PERIODS ),
				'default' => $filters['days'],
			],
			'mincount' => [
				'type' => 'select',
				'name' => 'mincount',
				'label-message' => 'meilisearch-misses-mincount',
				'options' => $options( 'meilisearch-misses-mincount-option', self::MIN_COUNTS ),
				'default' => $filters['mincount'],
			],
			'limit' => [
				'type' => 'select',
				'name' => 'limit',
				'label-message' => 'meilisearch-misses-limit',
				'options' => $options( 'meilisearch-misses-limit-option', self::LIMITS ),
				'default' => $filters['limit'],
			],
		];
		HTMLForm::factory( 'ooui', $fields, $this->getContext() )
			->setMethod( 'get' )
			->setTitle( $this->getPageTitle() )
			->setWrapperLegendMsg( 'meilisearch-misses-legend' )
			->setSubmitTextMsg( 'meilisearch-misses-submit' )
			->prepareForm()
			->displayForm( false );
	}

	/**
	 * @param array[] $entries
	 * @return array<int,?Title> The title each query would create, by entry, after loading
	 *  whether they exist in one query
	 */
	private function titlesOf( array $entries ): array {
		$titles = [];
		foreach ( $entries as $i => $entry ) {
			$title = Title::newFromText( $entry['query'] );
			$titles[$i] = $title && $title->getDBkey() !== '' ? $title : null;
		}
		$existable = array_filter( $titles, static fn ( ?Title $title ) => $title?->canExist() );
		$this->linkBatchFactory->newLinkBatch( $existable )
			->setCaller( __METHOD__ )
			->execute();
		return $titles;
	}

	/**
	 * @param array[] $entries
	 * @param array<int,?Title> $titles
	 * @param array $filters
	 */
	private function showTable( array $entries, array $titles, array $filters ): void {
		$out = $this->getOutput();
		$out->addModules( 'jquery.tablesorter' );
		$out->addModuleStyles( 'jquery.tablesorter.styles' );
		$canDismiss = $this->getAuthority()->isAllowed( 'meilisearch-dismiss-misses' );
		$language = $this->getLanguage();

		$headings = '';
		// Messages used here:
		// * meilisearch-misses-heading-query
		// * meilisearch-misses-heading-count
		// * meilisearch-misses-heading-go
		// * meilisearch-misses-heading-zero
		// * meilisearch-misses-heading-last
		// * meilisearch-misses-heading-actions
		foreach ( [ 'query', 'count', 'go', 'zero', 'last', 'actions' ] as $column ) {
			$attributes = $column === 'actions' ? [ 'class' => 'unsortable' ] : [];
			$headings .= Html::element( 'th', $attributes, $this->msg( "meilisearch-misses-heading-$column" )->text() );
		}
		$rows = '';
		foreach ( $entries as $i => $entry ) {
			$cells = Html::element( 'td', [], $entry['query'] );
			foreach ( [ 'count', 'go', 'zero' ] as $number ) {
				$cells .= Html::element( 'td', [ 'data-sort-value' => (string)$entry[$number] ],
					$language->formatNum( $entry[$number] ) );
			}
			$cells .= Html::element( 'td', [ 'data-sort-value' => (string)$entry['last'] ],
				$entry['last'] === null ? '' : $language->userTimeAndDate( $entry['last'], $this->getUser() ) );
			$cells .= Html::rawElement( 'td', [], $this->actionLinks( $entry, $titles[$i], $canDismiss ) );
			$rows .= Html::rawElement( 'tr', [], $cells );
		}
		$table = Html::rawElement( 'table', [ 'class' => 'wikitable sortable mw-meilisearch-misses' ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $headings ) ) .
			Html::rawElement( 'tbody', [], $rows )
		);

		if ( !$canDismiss ) {
			$out->addHTML( $table );
			return;
		}
		$out->addHTML( Html::rawElement( 'form', [
			'method' => 'post',
			'action' => $this->getPageTitle()->getLocalURL( $filters ),
		],
			Html::hidden( 'wpEditToken',
				$this->getContext()->getCsrfTokenSet()->getToken( self::TOKEN_SALT )->toString() ) .
			$table
		) );
	}

	private function actionLinks( array $entry, ?Title $title, bool $canDismiss ): string {
		$linkRenderer = $this->getLinkRenderer();
		$links = [
			$linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'Search' ),
				$this->msg( 'meilisearch-misses-results' )->text(),
				[],
				[ 'search' => $entry['query'], 'fulltext' => '1' ]
			),
		];
		if ( $title && $title->canExist() ) {
			$links[] = $linkRenderer->makeKnownLink(
				$title,
				$this->msg( 'meilisearch-misses-create' )->text(),
				[ 'class' => 'new' ],
				[ 'action' => 'edit' ]
			);
			$links[] = $linkRenderer->makeKnownLink(
				$title,
				$this->msg( 'meilisearch-misses-redirect' )->text(),
				[ 'class' => 'new' ],
				[ 'action' => 'edit', 'preload' => self::REDIRECT_PRELOAD ]
			);
		}
		$html = $this->getLanguage()->pipeList( $links );
		if ( $canDismiss ) {
			$html .= ' ' . Html::element( 'button', [
				'type' => 'submit',
				'name' => 'dismiss',
				'value' => $entry['key'],
			], $this->msg( 'meilisearch-misses-dismiss' )->text() );
		}
		return $html;
	}

	/** @inheritDoc */
	public function getDescription() {
		return $this->msg( 'meilisearch-searchmisses' );
	}

	/** @inheritDoc */
	public function doesWrites() {
		return true;
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'maintenance';
	}
}
