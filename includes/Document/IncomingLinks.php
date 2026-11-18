<?php

namespace MediaWiki\Extension\MeiliSearch\Document;

use MediaWiki\Linker\LinksMigration;
use MediaWiki\Page\PageReference;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Counts the links that point to pages, the popularity signal that breaks ties between
 * equally good matches. A link to one of a page's redirects counts for the page.
 */
class IncomingLinks {
	/** Titles per query, so the IN list stays short. */
	private const TITLES_PER_QUERY = 500;

	private LinksMigration $linksMigration;

	public function __construct( LinksMigration $linksMigration ) {
		$this->linksMigration = $linksMigration;
	}

	/**
	 * @param int $links A link count
	 * @return int The ranking bucket of the count: pages whose counts differ by less than a factor
	 *  of two mostly tie, so other rules decide between them
	 */
	public static function popularity( int $links ): int {
		return (int)floor( log( $links + 1, 2 ) );
	}

	/**
	 * @return array{id: int, links: int, popularity: int} A partial update of a page's document
	 */
	public static function linkFields( int $pageId, int $links ): array {
		return [ 'id' => $pageId, 'links' => $links, 'popularity' => self::popularity( $links ) ];
	}

	/**
	 * Link counts of the pages that link targets name. A target that is a redirect stands for
	 * the page it redirects to, and targets that do not exist are left out.
	 *
	 * @param PageReference[] $targets
	 * @param IReadableDatabase $db
	 * @return array<int,int> Number of links to each page and its redirects, by page ID
	 */
	public function countTargets( array $targets, IReadableDatabase $db ): array {
		$titles = [];
		foreach ( $targets as $target ) {
			$titles[$target->getNamespace()][] = $target->getDBkey();
		}
		$pages = [];
		$redirectIds = [];
		foreach ( $titles as $namespace => $dbKeys ) {
			$rows = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title', 'page_is_redirect' ] )
				->from( 'page' )
				->where( [
					'page_namespace' => $namespace,
					'page_title' => array_values( array_unique( $dbKeys ) ),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				if ( $row->page_is_redirect ) {
					$redirectIds[] = (int)$row->page_id;
				} else {
					$pages[(int)$row->page_id] = [ (int)$row->page_namespace, (string)$row->page_title ];
				}
			}
		}
		if ( $redirectIds ) {
			$rows = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title' ] )
				->from( 'redirect' )
				->join( 'page', null, [ 'page_namespace = rd_namespace', 'page_title = rd_title' ] )
				->where( [ 'rd_from' => $redirectIds, 'rd_interwiki' => '', 'page_is_redirect' => 0 ] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$pages[(int)$row->page_id] = [ (int)$row->page_namespace, (string)$row->page_title ];
			}
		}
		return $pages ? $this->count( $pages, $db ) : [];
	}

	/**
	 * @param array<int,array{0:int,1:string}> $pages Namespace and DB key of each page, by page ID
	 * @param IReadableDatabase $db
	 * @return array<int,int> Number of links to each page and its redirects, by page ID
	 */
	public function count( array $pages, IReadableDatabase $db ): array {
		$counts = array_fill_keys( array_keys( $pages ), 0 );
		$targets = [];
		foreach ( $pages as $pageId => [ $namespace, $dbKey ] ) {
			$targets[$namespace][$dbKey] = $pageId;
		}
		foreach ( $this->redirects( $targets, $db ) as [ $namespace, $dbKey, $pageId ] ) {
			$targets[$namespace][$dbKey] ??= $pageId;
		}

		$queryInfo = $this->linksMigration->getQueryInfo( 'pagelinks' );
		[ $namespaceField, $titleField ] = $this->linksMigration->getTitleFields( 'pagelinks' );
		foreach ( $targets as $namespace => $titles ) {
			foreach ( array_chunk( array_map( 'strval', array_keys( $titles ) ), self::TITLES_PER_QUERY ) as $chunk ) {
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'title' => $titleField, 'links' => 'COUNT(*)' ] )
					->tables( $queryInfo['tables'] )
					->joinConds( $queryInfo['joins'] )
					->where( [ $namespaceField => $namespace, $titleField => $chunk ] )
					->groupBy( $titleField )
					->caller( __METHOD__ )
					->fetchResultSet();
				foreach ( $rows as $row ) {
					$counts[$titles[$row->title]] += (int)$row->links;
				}
			}
		}
		return $counts;
	}

	/**
	 * @param array<int,array<string,int>> $targets Page IDs by namespace and DB key
	 * @param IReadableDatabase $db
	 * @return array[] Namespace, DB key and target page ID of each redirect to the pages
	 */
	private function redirects( array $targets, IReadableDatabase $db ): array {
		$redirects = [];
		foreach ( $targets as $namespace => $titles ) {
			foreach ( array_chunk( array_map( 'strval', array_keys( $titles ) ), self::TITLES_PER_QUERY ) as $chunk ) {
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'rd_title', 'page_namespace', 'page_title' ] )
					->from( 'redirect' )
					->join( 'page', null, 'page_id = rd_from' )
					->where( [ 'rd_namespace' => $namespace, 'rd_title' => $chunk, 'rd_interwiki' => '' ] )
					->caller( __METHOD__ )
					->fetchResultSet();
				foreach ( $rows as $row ) {
					$redirects[] = [ (int)$row->page_namespace, (string)$row->page_title, $titles[$row->rd_title] ];
				}
			}
		}
		return $redirects;
	}
}
