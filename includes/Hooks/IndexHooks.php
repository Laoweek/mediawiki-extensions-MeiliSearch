<?php

namespace MediaWiki\Extension\MeiliSearch\Hooks;

use MediaWiki\Deferred\Hook\LinksUpdateCompleteHook;
use MediaWiki\Deferred\LinksUpdate\LinksTable;
use MediaWiki\Extension\MeiliSearch\Indexer;
use MediaWiki\Extension\MeiliSearch\Sync\SyncTrigger;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\Page\Hook\PageDeleteCompleteHook;
use MediaWiki\Page\RedirectLookup;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Storage\Hook\PageSaveCompleteHook;
use MediaWiki\Title\Title;
use MediaWiki\Upload\Hook\UploadCompleteHook;

/**
 * Keeps the indexes current. LinksUpdate runs after every edit and again for each page
 * that uses an edited template, with the output it rendered, so documents are built from
 * that output instead of rendering the page a second time.
 *
 * A redirect has no documents of its own: its name is part of its target's document when both
 * are in the same namespace, so changes to a redirect update its target.
 */
class IndexHooks implements
	LinksUpdateCompleteHook,
	PageDeleteCompleteHook,
	PageMoveCompleteHook,
	PageSaveCompleteHook,
	UploadCompleteHook
{
	private Indexer $indexer;
	private RedirectLookup $redirectLookup;
	private RevisionLookup $revisionLookup;
	private SyncTrigger $syncTrigger;

	public function __construct(
		Indexer $indexer,
		RedirectLookup $redirectLookup,
		RevisionLookup $revisionLookup,
		SyncTrigger $syncTrigger
	) {
		$this->indexer = $indexer;
		$this->redirectLookup = $redirectLookup;
		$this->revisionLookup = $revisionLookup;
		$this->syncTrigger = $syncTrigger;
	}

	public function onLinksUpdateComplete( $linksUpdate, $ticket ) {
		$pageId = $linksUpdate->getPageId();
		if ( !$pageId ) {
			return;
		}
		// On a wiki without cron, edits keep Sync going, for example after a schema change.
		$this->syncTrigger->queueIfDue();
		// The document builder reads the page row and removes the documents of a redirect.
		$this->indexer->indexAfterSend( $pageId, $linksUpdate->getParserOutput() );
		$relinked = array_merge(
			$linksUpdate->getPageReferenceArray( 'pagelinks', LinksTable::INSERTED ),
			$linksUpdate->getPageReferenceArray( 'pagelinks', LinksTable::DELETED )
		);
		if ( $relinked ) {
			$this->indexer->updateLinkCountsAfterSend( $relinked );
		}
		$title = $linksUpdate->getTitle();
		$target = $this->redirectLookup->getRedirectTarget( $title );
		if ( $target ) {
			$this->queueRedirectTarget( $target, $title->getNamespace() );
		}
	}

	/**
	 * When an edit retargets a redirect or turns it into an article, the old target's document
	 * still lists the redirect's name. LinksUpdate only sees the new target.
	 *
	 * @inheritDoc
	 */
	public function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revisionRecord, $editResult ) {
		$parentId = $revisionRecord->getParentId();
		if ( !$parentId || $editResult->isNullEdit() ) {
			return;
		}
		$parent = $this->revisionLookup->getRevisionById( $parentId );
		$oldTarget = $parent?->getContent( SlotRecord::MAIN )?->getRedirectTarget();
		if ( $oldTarget ) {
			$this->queueRedirectTarget( $oldTarget, $wikiPage->getNamespace() );
		}
	}

	public function onPageDeleteComplete( $page, $deleter, $reason, $pageID, $deletedRev, $logEntry,
		$archivedRevisionCount
	) {
		$this->indexer->deleteAfterSend( $pageID );
		$target = $deletedRev->getContent( SlotRecord::MAIN )?->getRedirectTarget();
		if ( $target ) {
			$this->queueRedirectTarget( $target, $page->getNamespace() );
		}
	}

	public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		$this->indexer->queue( $pageid );
		$target = $revision->getContent( SlotRecord::MAIN )?->getRedirectTarget();
		if ( $target ) {
			$this->queueRedirectTarget( $target, $new->getNamespace() );
		}
	}

	/**
	 * A new version of a file changes its file text but not its description page.
	 *
	 * @inheritDoc
	 */
	public function onUploadComplete( $uploadBase ) {
		$pageId = $uploadBase->getLocalFile()?->getTitle()?->getArticleID();
		if ( $pageId ) {
			$this->indexer->queue( $pageId );
		}
	}

	private function queueRedirectTarget( LinkTarget $target, int $redirectNamespace ): void {
		if ( $target->isExternal() || $target->getNamespace() !== $redirectNamespace ) {
			return;
		}
		$pageId = Title::newFromLinkTarget( $target )->getArticleID();
		if ( $pageId ) {
			$this->indexer->queue( $pageId );
		}
	}
}
