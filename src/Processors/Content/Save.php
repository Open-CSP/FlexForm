<?php

namespace FlexForm\Processors\Content;

use CommentStoreComment;
use ContentHandler;
use Exception;
use ExtensionRegistry;
use FlexForm\Core\Core;
use FlexForm\Core\DebugTimer;
use FlexForm\Processors\Content\Jobs\FlexFormJobLogger;
use FlexForm\Processors\Definitions;
use FlexForm\Processors\Utilities\General;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MWContentSerializationException;
use RequestContext;
use SMW\Maintenance\DataRebuilder;
use SMW\Services\ServicesFactory;
use Title;
use User;
use WikiPage;
use FlexForm\Core\Config;
use FlexForm\Core\Debug;
use FlexForm\FlexFormException;
use SMW\Options;
use SMW\Store;
use SMW\StoreFactory;

class Save {

	/**
	 * @var bool
	 */
	private bool $needRebuildData = false;

	/**
	 * @param string $content
	 *
	 * @return array|string|string[]
	 */
	private function removeCarriageReturnFromContent( string $content ) {
		return str_replace(
			"\r",
			'',
			$content
		);
	}

	/**
	 * This function will save a page to the Wiki and all slots in one go.
	 *
	 * @param User $user The user that performs the edit
	 * @param WikiPage $wikipage_object The page to edit
	 * @param array $text $key is slotname and value is the text to insert
	 * @param string $summary The summary to use
	 *
	 * @return true|array True on success, and an error message with an error code otherwise
	 *
	 * @throws MWContentSerializationException Should not happen
	 * @throws Exception Should not happen
	 */
	private function editSlots(
		User $user,
		WikiPage $wikipage_object,
		array $text,
		string $summary
	) {
		$status              = true;
		$errors              = [];
		$title_object        = $wikipage_object->getTitle();
		$page_updater        = $wikipage_object->newPageUpdater( $user );
		$old_revision_record = $wikipage_object->getRevisionRecord();
		$slot_role_registry  = MediaWikiServices::getInstance()->getSlotRoleRegistry();
		$mainContentText     = '';

		if ( Config::isDebug() ) {
			$timer = new DebugTimer();
		}

		// loop through all slots we need to edit/create
		foreach ( $text as $slot_name => $content ) {
			if ( Config::isDebug() ) {
				$debugTitle = '<b>' . __CLASS__ . '<br>Function: ' . __FUNCTION__ . '<br></b>';
				Debug::addToDebug(
					$debugTitle . 'edit slot slot name',
					$slot_name
				);
				Debug::addToDebug(
					$debugTitle . 'edit slot slot content',
					$content
				);
			}
			$content = $this->removeCarriageReturnFromContent( $content );
			// Make sure the slot we are editing is defined in MW else skip this slot
			if ( !$slot_role_registry->isDefinedRole( $slot_name ) ) {
				$status   = false;
				$errors[] = wfMessage(
					"flexform-unkown-slot",
					$slot_name
				);
				unset( $text[$slot_name] );
				continue;
			}
			if ( $content === "" && $slot_name !== SlotRecord::MAIN ) {
				// Remove the slot if $content is empty and the slot name is not MAIN
				$page_updater->removeSlot( $slot_name );
			} else {
				// Set the content for the slot we want to edit

				// If the page exists and has this slot
				if ( $old_revision_record !== null && $old_revision_record->hasSlot( $slot_name ) ) {
					$model_id = $old_revision_record->getSlot( $slot_name )->getContent()->getContentHandler()
													->getModelID();
				} else {
					$model_id = $slot_role_registry->getRoleHandler( $slot_name )->getDefaultModel( $title_object );
				}
				if ( $slot_name === SlotRecord::MAIN ) {
					$mainContentText = $content;
				}

				$slot_content = ContentHandler::makeContent(
					$content,
					$title_object,
					$model_id
				);
				$page_updater->setContent(
					$slot_name,
					$slot_content
				);
				/*
				if ( $slot_name !== SlotRecord::MAIN ) {
					$page_updater->addTag( 'wsslots-slot-edit' ); // TODO: Update message name and if tags are needed
				}
				*/
			}
		}

		if ( Config::isDebug() ) {
			Debug::addToDebug(
				$debugTitle . 'Setting up slots duration',
				[],
				$timer->getDuration()
			);
		}

		// Are we creating a new page while filling a slot other than main?
		if ( $old_revision_record === null && !isset( $text[SlotRecord::MAIN] ) ) {
			if ( Config::isDebug() ) {
				$timer = new DebugTimer();
			}
			// The 'main' content slot MUST be set when creating a new page
			if ( Config::isDebug() ) {
				Debug::addToDebug(
					$debugTitle . 'We only have a slot to write, we need to create main as well! -- ',
					$slot_name
				);
			}
			$mainContentText = '';
			$main_content = ContentHandler::makeContent(
				"",
				$title_object
			);
			$page_updater->setContent(
				SlotRecord::MAIN,
				$main_content
			);
			if ( Config::isDebug() ) {
				Debug::addToDebug(
					$debugTitle . 'Creating missing main slot duration',
					[],
					$timer->getDuration()
				);
			}
		}
		if ( Config::isDebug() ) {
			$timer = new DebugTimer();
		}
		$comment = CommentStoreComment::newUnsavedComment( $summary );
		$result = $page_updater->saveRevision(
			$comment,
			EDIT_INTERNAL
		);

		if ( Config::isDebug() ) {
			$res = "true";
			if ( $result === false ) {
				$res = "false";
			}
			Debug::addToDebug(
				$debugTitle . 'SaveRevision result -- ',
				[ 'true or false' => $res ],
				$timer->getDuration()
			);
		}

		if ( !$page_updater->getStatus()->isOK() ) {
			// If the update failed, reflect this in the status
			$status = false;
			$errors[] = $page_updater->getStatus()->getMessage()->toString( "text" );
		}

		if ( Config::isDebug() ) {
			if ( !$page_updater->wasRevisionCreated() ) {
				Debug::addToDebug(
					$debugTitle . 'EDIT SLOTS PAGE SAVED IS UNCHANGED ',
					$page_updater->wasRevisionCreated()
				);
			} else {
				Debug::addToDebug(
					$debugTitle . 'EDIT SLOTS PAGE SAVED IS CHANGED ',
					$page_updater->wasRevisionCreated()
				);
			}
		}

		if ( $page_updater->wasRevisionCreated() ) {
			if ( Config::isDebug() ) {
				Debug::addToDebug(
					$debugTitle . 'Page has changed, lets do a null edit! ',
					"no further info"
				);
			}
			$title = $wikipage_object->getTitle();

			if ( Config::isDebug() ) {
				$timerSMW = new DebugTimer();
			}
			// Refresh SMW properties if applicable. Removed in 2.1.17
			$this->refreshSMWProperties( $title );
			if ( Config::isDebug() ) {
				$timerNull = new DebugTimer();
			}
			// Perform an additional null-edit to make sure all page properties are up-to-date
			$this->doNullEdit( $user, $wikipage_object );
			// Perform an additional rebuild data for this page if needed ( set by form permissions ).
			$this->forceRebuildDataForTitle( $wikipage_object->getTitle()->getFullText() );
			if ( Config::isDebug() ) {
				Debug::addToDebug(
					$debugTitle . 'SMW Props refresh / Null edit duration',
					[],
					$timerSMW->getDuration() . ' / ' . $timerNull->getDuration()
				);
			}
		}

		if ( $status === true ) {
			return true;
		} else {
			return $errors;
		}
	}

	/**
	 * @param User $user
	 * @param WikiPage $wikiPageObject
	 *
	 * @return void
	 * @throws Exception
	 */
	private function doNullEdit( User $user, WikiPage $wikiPageObject ) {
		if ( Config::getConfigVariable( 'forceNullEdit' ) === false ) {
			return;
		}
		$title = $wikiPageObject->getTitle()->getFullText();
		$titleObject = Title::newFromText( $title );
		$wikiPageObject = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $titleObject );
		$comment = CommentStoreComment::newUnsavedComment( "" );
		$wikiPageObject->doPurge();
		$page_updater = $wikiPageObject->newPageUpdater( $user );

		$result = $page_updater->saveRevision(
			$comment,
			EDIT_SUPPRESS_RC | EDIT_AUTOSUMMARY
		);
		if ( Config::isDebug() ) {
			$res = "success";
			if ( $result === false ) {
				$res = "error";
			}
			Debug::addToDebug(
				'Null edit result -- ',
				$res
			);
		}
	}

	/**
	 * @param string $title
	 *
	 * @return void
	 */
	private function forceRebuildDataForTitle( string $title ): void {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
			return;
		}
		if ( $this->needRebuildData ) {
			global $IP;
			$script = escapeshellarg( $IP . '/maintenance/run.php' ) . ' ' . 'SemanticMediaWiki:rebuildData';
			$cmd = 'php ' . $script . ' --page=' . escapeshellarg( $title ) . ' > /dev/null 2>&1 &';
			shell_exec( $cmd );
		}
	}

	/**
	 * @param Title $title
	 *
	 * @return void
	 * @throws FlexFormException
	 */
	private function refreshSMWProperties( Title $title ): void {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
			return;
		}

		try {
			$store = StoreFactory::getStore();
			$store->setOption( Store::OPT_CREATE_UPDATE_JOB,
				false );

			$rebuilder = ServicesFactory::getInstance()->newMaintenanceFactory()->newDataRebuilder( $store );

			// Tell SMW to only rebuild the current page
			$rebuilder->setOptions(
				new Options( [ 'page' => $title->getFullText() ] ) );

			$rebuilder->rebuild();
		} catch ( \Exception $e ) {
			throw new FlexFormException(
				'SWM Refresh error for title' . $title->getFullText() . ". Message: " .
				$e->getMessage(), 0, $e	);
		}
	}

	/**
	 * @return void
	 */
	private function saveFieldsToCookie() {
		$toSaveArray = [];
		foreach ( $_POST as $k=>$v ) {
			if ( !Definitions::isFlexFormSystemField( $k ) ) {
				$toSaveArray[$k] = $v;
			}
		}
		$wR = new \WebResponse();
		$wR->setCookie(
			'ffSaveFields',
			base64_encode( json_encode( $toSaveArray ) ),
			0,
			[
				'path' => '/',
				'prefix' => ''
			]
		);
	}

	/**
	 * Check whether the user has permission to create and edit the target title,
	 * taking form-level permissions (`mwformpermissions`) and wiki config into account.
	 *
	 * @param Title $titleObject
	 * @param User $user
	 *
	 * @return void
	 * @throws FlexFormException
	 */
	public function checkUserPermissions( Title $titleObject, User $user ): void {
		$debugTitle = Config::isDebug()
			? '<b>' . __CLASS__ . '<br>Function: ' . __FUNCTION__ . '<br></b>'
			: '';
		$permissionManager = MediaWikiServices::getInstance()->getPermissionManager();
		$canEdit = $permissionManager->userCan( 'edit', $user, $titleObject );
		$canCreate = $permissionManager->userCan( 'create', $user, $titleObject );
		$fields = ContentCore::getFields();
		$formPermissions = $fields['formpermissions'] ?? General::getPostString( 'mwformpermissions' );
		if ( is_string( $formPermissions ) && $formPermissions !== '' ) {
			if ( Config::isDebug() ) {
				Debug::addToDebug(
					$debugTitle . 'Form permissions override: ',
					[
						'fields' => $fields,
						'formpermissions' => $formPermissions,
						'can edit' => Core::isAllowedToOverideEdit( $formPermissions ),
						'can create' => Core::isAllowedToOverideCreate( $formPermissions )
					]
				);
			}
			if ( Core::isAllowedToOverideCreate( $formPermissions ) === true ) {
				$canCreate = true;
				if ( Config::isDebug() ) {
					Debug::addToDebug(
						$debugTitle . 'Form Permissions found to always allow create: ',
						[]
					);
				}
			}
			if ( Core::isAllowedToOverideEdit( $formPermissions ) === true ) {
				$canEdit = true;
				if ( Config::isDebug() ) {
					Debug::addToDebug(
						$debugTitle . 'Form Permissions found to always allow edit: ',
						[]
					);
				}
			}
			$this->needRebuildData = true;
		}
		$editAllPagesConfig = Config::getConfigVariable( 'userscaneditallpages' );
		if ( $editAllPagesConfig === false && ( $canCreate === false || $canEdit === false ) ) {
			throw new FlexFormException(
				wfMessage( 'flexform-user-rights-not', $titleObject->getFullText(), $user->getName() )->text()
			);
		}
	}

	/**
	 * @param string $title
	 * @param array $contentArray
	 * @param string $summary
	 * @param bool $overWrite
	 *
	 * @return void
	 * @throws Exception
	 * @throws FlexFormException
	 * @throws MWContentSerializationException
	 */
	public function saveToWiki( string $title, array $contentArray, string $summary, bool $overWrite = true ) {
		if ( ContentCore::$isJob ) {
			$user = MediaWikiServices::getInstance()->getUserFactory()->newFromName( ContentCore::$jobUser );
			FlexFormJobLogger::logInfo( 'JOB: Save.php: Getting user from Job' );
		} else {
			$user = RequestContext::getMain()->getUser();
		}

		if ( Config::isDebug() ) {
			$debugTitle = '<b>' . __CLASS__ . '<br>Function: ' . __FUNCTION__ . '<br></b>';
			Debug::addToDebug(
				$debugTitle . $title,
				[]
			);
		}
		$titleObject = Title::newFromText( $title );
		if ( $titleObject === null ) {
			throw new FlexFormException(
				wfMessage( 'flexform-error-could-not-create-page',
						   $title,
						   "Title is null" ),
				0,
				null
			);
		}
		if ( Config::isDebug() ) {
			$timer = new DebugTimer();
		}
		if ( Config::isDebug() ) {
			Debug::addToDebug(
				$debugTitle . ' title from Title Object: ' . $titleObject->getFullText(),
				[],
				$timer->getDuration()
			);
		}
		$this->checkUserPermissions( $titleObject, $user );
		if ( !$titleObject || $titleObject->hasFragment() ) {
			throw new FlexFormException( wfMessage( 'flexform-savetowiki-title-invalid', $title )->text() );
		}
		if ( !$overWrite && $titleObject->exists() ) {
			$this->saveFieldsToCookie();
			throw new FlexFormException( wfMessage( 'flexform-mwcreate-page-exists', $title )->text() );
		}
		// $slot is now an array as of v0.8.0.9.8.8
		try {
			$wikiPageObject = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $titleObject );
		} catch ( Exception $e ) {
			throw new FlexFormException(
				wfMessage( 'flexform-error-could-not-create-page',
					$titleObject->getText(),
					$e->getMessage() )->text(),
				0,
				$e
			);
		}
		if ( Config::isDebug() ) {
			Debug::addToDebug(
				$debugTitle . 'sending to edit slots $contentArray',
				$contentArray
			);
		}
		if ( Config::isDebug() ) {
			$timer = new DebugTimer();
		}
		$saveResult = $this->editSlots(
			$user,
			$wikiPageObject,
			$contentArray,
			$summary
		);
		if ( ContentCore::$isJob ) {
			FlexFormJobLogger::logInfo( 'JOB: Save.php: EditSlotResult is : ' .
				print_r( $saveResult, true ),
				[ 'saveresult' => print_r( $saveResult, true ) ] );
		}
		if ( Config::isDebug() ) {
			Debug::addToDebug(
				$debugTitle . 'Save result',
				$saveResult,
				$timer->getDuration()
			);
		}
		if ( $saveResult !== true ) {
			throw new FlexFormException(
				wfMessage( 'flexform-error-general-save-result-error', print_r( $saveResult, true ) )->text()
			);
		}
	}
}
