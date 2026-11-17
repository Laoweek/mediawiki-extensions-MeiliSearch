<?php

namespace MediaWiki\Extension\MeiliSearch\Api;

use MediaWiki\Api\ApiQuery;
use MediaWiki\Api\ApiQueryBase;
use MediaWiki\Api\ApiResult;
use MediaWiki\Extension\MeiliSearch\StatusReport;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * meta=meilisearchstatus: the data of Special:SearchStatus as JSON.
 */
class ApiQuerySearchStatus extends ApiQueryBase {
	public function __construct(
		ApiQuery $query,
		string $moduleName,
		private readonly StatusReport $statusReport
	) {
		parent::__construct( $query, $moduleName, 'ms' );
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$report = $this->statusReport->collect( $params['detailed'] );

		ApiResult::setIndexedTagName( $report['problems'], 'problem' );
		if ( $params['detailed'] ) {
			ApiResult::setIndexedTagName( $report['namespaces'], 'ns' );
			ApiResult::setIndexedTagName( $report['indexes'], 'index' );
		}
		self::markBooleans( $report );
		$this->getResult()->addValue( 'query', $this->getModuleName(), $report );
	}

	/**
	 * Keep false values and true as true in formatversion=1 output, which otherwise drops false
	 * and turns true into an empty string.
	 */
	private static function markBooleans( array &$data ): void {
		$booleans = [];
		foreach ( $data as $key => &$value ) {
			if ( is_bool( $value ) ) {
				$booleans[] = $key;
			} elseif ( is_array( $value ) ) {
				self::markBooleans( $value );
			}
		}
		unset( $value );
		if ( $booleans ) {
			$data[ApiResult::META_BC_BOOLS] = $booleans;
		}
	}

	/** @inheritDoc */
	public function getCacheMode( $params ) {
		return 'public';
	}

	/** @inheritDoc */
	protected function getAllowedParams() {
		return [
			'detailed' => [
				ParamValidator::PARAM_TYPE => 'boolean',
				ParamValidator::PARAM_DEFAULT => false,
			],
		];
	}

	/** @inheritDoc */
	protected function getExamplesMessages() {
		return [
			'action=query&meta=meilisearchstatus&formatversion=2'
				=> 'apihelp-query+meilisearchstatus-example-simple',
			'action=query&meta=meilisearchstatus&msdetailed=1&formatversion=2'
				=> 'apihelp-query+meilisearchstatus-example-detailed',
		];
	}
}
