<?php

namespace MediaWiki\Extension\Sanctions;

use MediaWiki\Block\AbstractBlock;
use MediaWiki\Block\BlockTargetFactory;
use MediaWiki\Block\CompositeBlock;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\Config\Config;
use MediaWiki\Extension\Sanctions\Hooks\SanctionsHookRunner;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\Page\MovePageFactory;
use MediaWiki\Renameuser\RenameuserSQL;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserIdentity;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

/**
 * Checks who may vote, and blocks and renames users as sanctions decide.
 */
class SanctionManager {

	/**
	 * @param Config $votingRules Configuration with the voting rules, which are set on the wiki
	 *   where CommunityConfiguration is installed.
	 * @param UserFactory $userFactory
	 * @param IConnectionProvider $connectionProvider
	 * @param SanctionsHookRunner $hookRunner
	 * @param DatabaseBlockStore $blockStore
	 * @param BlockTargetFactory $blockTargetFactory
	 * @param MovePageFactory $movePageFactory
	 * @param UserGroupManager $userGroupManager
	 */
	public function __construct(
		private readonly Config $votingRules,
		private readonly UserFactory $userFactory,
		private readonly IConnectionProvider $connectionProvider,
		private readonly SanctionsHookRunner $hookRunner,
		private readonly DatabaseBlockStore $blockStore,
		private readonly BlockTargetFactory $blockTargetFactory,
		private readonly MovePageFactory $movePageFactory,
		private readonly UserGroupManager $userGroupManager,
	) {
	}

	/**
	 * @param UserIdentity $user
	 * @param string[]|bool &$reasons An array of reasons why can't participate.
	 * @param bool $contentLang
	 * @return bool
	 */
	public function hasVoteRight( UserIdentity $user, &$reasons = false, bool $contentLang = false ): bool {
		$user = $this->userFactory->newFromUserIdentity( $user );

		// If the user is not logged in
		if ( $user->isAnon() ) {
			if ( $reasons !== false ) {
				$this->addReason( wfMessage( 'sanctions-reason-not-logged-in' ), $reasons, $contentLang );
			}
			return false;
		}

		$reg = $user->getRegistration();
		if ( !$reg ) {
			if ( $reasons !== false ) {
				$this->addReason( wfMessage( 'sanctions-reason-failed-to-load-registration' ), $reasons,
					$contentLang );
			} else {
				return false;
			}
		}

		// If the user has not allowed to edit
		if ( !$user->isAllowed( 'edit' ) ) {
			if ( $reasons !== false ) {
				$this->addReason( wfMessage( 'sanctions-reason-no-edit-permission' ), $reasons, $contentLang );
			} else {
				return false;
			}
		}

		$verificationPeriod = (float)$this->votingRules->get( 'SanctionsVotingRightVerificationPeriod' );
		$verificationEdits = (int)$this->votingRules->get( 'SanctionsVotingRightVerificationEdits' );

		$twentyDaysAgo = time() - ( 60 * 60 * 24 * $verificationPeriod );
		$twentyDaysAgo = wfTimestamp( TS_MW, $twentyDaysAgo );

		// If account has not been created more than 20 days
		if ( $twentyDaysAgo < $reg ) {
			if ( $reasons !== false ) {
				$this->addReason( wfMessage( 'sanctions-reason-unsatisfying-verification-period', [
					(string)$verificationPeriod,
					MWTimestamp::getLocalInstance( (string)$reg )->getTimestamp( TS_ISO_8601 )
				] ), $reasons, $contentLang );
			} else {
				return false;
			}
		}

		$db = $this->connectionProvider->getReplicaDatabase();

		// There have been more than three contribution histories within the last 20 days (currently
		// active)
		$count = $db->newSelectQueryBuilder()
			->select( 'user_id' )
			->from( 'revision' )
			->leftJoin( 'actor', null, 'rev_actor = actor_id' )
			->leftJoin( 'user', null, 'actor_user = user_id' )
			->where( [
				'user_id' => $user->getId(),
				$db->expr( 'rev_timestamp', '>', $db->timestamp( $twentyDaysAgo ) ),
			] )
			->caller( __METHOD__ )
			->fetchRowCount();
		if ( $count < $verificationEdits ) {
			if ( $reasons !== false ) {
				$this->addReason( wfMessage( 'sanctions-reason-unsatisfying-verification-edits', [
					(string)$verificationPeriod,
					(string)$count,
					(string)$verificationEdits
				] ), $reasons, $contentLang );
			} else {
				return false;
			}
		}

		$block = $user->getBlock();
		if ( $block ) {
			$blockExpiry = $block->getExpiry();
			if ( $blockExpiry && wfTimestampNow() < $blockExpiry ) {
				if ( $reasons !== false ) {
					$this->addReason( wfMessage( 'sanctions-reason-blocked' ), $reasons, $contentLang );
				} else {
					return false;
				}
			} elseif ( $twentyDaysAgo < $blockExpiry && $reasons !== false ) {
				// No blocking history within the last 20 days (no recent negative activity)
				// Note that both CompositeBlock and Block have getExpiry()
				$this->addReason( wfMessage( 'sanctions-reason-recently-blocked', [
					MWTimestamp::getLocalInstance( $blockExpiry )->getTimestamp( TS_ISO_8601 ),
					(string)$verificationPeriod,
				] ), $reasons, $contentLang );
			} else {
				return false;
			}
		}

		if ( is_array( $reasons ) ) {
			return count( $reasons ) === 0;
		}
		return true;
	}

	/**
	 * @param Message $msg
	 * @param array &$reasons
	 * @param bool $contentLang
	 */
	private function addReason( Message $msg, array &$reasons, bool $contentLang ): void {
		if ( $contentLang ) {
			$msg = $msg->inContentLanguage();
		}
		$reasons[] = $msg->text();
	}

	/**
	 * Rename the given User.
	 * This function includes some code that originally are in SpecialRenameuser.php
	 *
	 * @param string $oldName
	 * @param string $newName
	 * @param User $target
	 * @param User $renamer
	 * @param string $reason
	 * @return bool
	 */
	public function doRename(
		string $oldName,
		string $newName,
		User $target,
		User $renamer,
		string $reason
	): bool {
		$bot = $this->getBot();
		$targetId = $target->idForName();
		$newUser = $this->userFactory->newFromName( $newName );
		$oldUserPageTitle = Title::makeTitle( NS_USER, $oldName );
		$newUserPageTitle = Title::makeTitle( NS_USER, $newName );

		if ( $targetId === 0 || $newUser->idForName() !== 0 ) {
			return false;
		}

		// Give other affected extensions a chance to validate or abort
		if ( $this->hookRunner->onRenameUserAbort( $targetId, $oldName, $newName ) ) {
			return false;
		}

		// Do the heavy lifting...
		$rename = new RenameuserSQL(
			$oldName,
			$newName,
			$targetId,
			$renamer,
			[ 'reason' => $reason ]
		);
		if ( !$rename->rename() ) {
			return false;
		}

		// If this user is renaming his/herself, make sure that Title::moveTo()
		// doesn't make a bunch of null move edits under the old name!
		if ( $renamer->getId() === $targetId ) {
			$renamer->setName( $newName );
		}

		// Move any user pages
		if ( $bot->isAllowed( 'move' ) ) {
			$dbr = $this->connectionProvider->getReplicaDatabase();
			$pages = $dbr->newSelectQueryBuilder()
				->select( [ 'page_namespace', 'page_title' ] )
				->from( 'page' )
				->where( [
					'page_namespace' => [ NS_USER, NS_USER_TALK ],
					$dbr->expr(
						'page_title',
						IExpression::LIKE,
						new LikeValue( $oldUserPageTitle->getDBkey() . '/', $dbr->anyString() )
					)->or( 'page_title', '=', $oldUserPageTitle->getDBkey() ),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $pages as $row ) {
				$oldPage = Title::makeTitleSafe( $row->page_namespace, $row->page_title );
				$newPage = Title::makeTitleSafe(
					$row->page_namespace,
					preg_replace( '!^[^/]+!', $newUserPageTitle->getDBkey(), $row->page_title )
				);

				$movePage = $this->movePageFactory->newMovePage( $oldPage, $newPage );

				if ( !$movePage->isValidMove() ) {
					return false;
				} else {
					$success = $movePage->move(
						$bot,
						wfMessage(
							'renameuser-move-log',
							$oldUserPageTitle->getText(),
							$newUserPageTitle->getText()
						)->inContentLanguage()->text(),
						true
					);

					if ( !$success->isGood() ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * @param User $target
	 * @param string $expiry
	 * @param string $reason
	 * @param bool $preventEditOwnUserTalk
	 * @param User|null $user
	 *
	 * @return bool
	 */
	public function doBlock(
		User $target,
		string $expiry,
		string $reason,
		bool $preventEditOwnUserTalk = true,
		?User $user = null
	): bool {
		$bot = $this->getBot();

		$block = new DatabaseBlock();
		$block->setTarget( $this->blockTargetFactory->newFromUser( $target ) );
		$block->setBlocker( $bot );
		$block->setReason( $reason );
		$block->isHardblock( true );
		$block->isAutoblocking( boolval( wfMessage( 'sanctions-autoblock' )->text() ) );
		$block->isCreateAccountBlocked( true );
		$block->isUsertalkEditAllowed( $preventEditOwnUserTalk );
		$block->setExpiry( $expiry );

		$success = $this->blockStore->insertBlock( $block );

		if ( !$success ) {
			return false;
		}

		$logParams = [];
		$time = MWTimestamp::getInstance( $expiry );
		// Even if done as below, it comes out in local time.
		$logParams['5::duration'] = $time->getTimestamp( TS_ISO_8601 );
		$flags = [ 'nocreate' ];
		if ( !$block->isAutoblocking() && !IPUtils::isIPAddress( $target->getName() ) ) {
			// Conditionally added same as SpecialBlock
			$flags[] = 'noautoblock';
		}
		$logParams['6::flags'] = implode( ',', $flags );

		$logEntry = new ManualLogEntry( 'block', 'block' );
		$logEntry->setTarget( Title::makeTitle( NS_USER, $target->getName() ) );
		$logEntry->setComment( $reason );
		$logEntry->setPerformer( $user ?? $bot );
		$logEntry->setParameters( $logParams );
		$blockIds = array_merge( [ $success['id'] ], $success['autoIds'] );
		$logEntry->setRelations( [ 'ipb_id' => $blockIds ] );
		$logId = $logEntry->insert();
		$logEntry->publish( $logId );

		return true;
	}

	/**
	 * @param User $target
	 * @param bool $withLog
	 * @param string|null $reason
	 * @param User|null $user
	 * @param AbstractBlock|null $block The block to remove. The block of the target is used when
	 *   it is not given.
	 * @return bool
	 */
	public function unblock(
		User $target,
		bool $withLog = false,
		?string $reason = null,
		?User $user = null,
		?AbstractBlock $block = null
	): bool {
		$block ??= $this->blockStore->newFromTarget( $target );
		if ( $block instanceof CompositeBlock ) {
			$originalBlocks = array_filter(
				$block->getOriginalBlocks(),
				static fn ( $originalBlock ) => $originalBlock instanceof DatabaseBlock
			);
			$block = reset( $originalBlocks );
		}
		if ( !$block instanceof DatabaseBlock || !$this->blockStore->deleteBlock( $block ) ) {
			return false;
		}

		if ( $withLog ) {
			$logEntry = new ManualLogEntry( 'block', 'unblock' );
			$logEntry->setTarget( Title::makeTitle( NS_USER, $target->getName() ) );
			$logEntry->setComment( $reason );
			$logEntry->setPerformer( $user ?? $this->getBot() );
			$logId = $logEntry->insert();
			$logEntry->publish( $logId );
		}
		return true;
	}

	/**
	 * The system user that blocks, renames and writes on behalf of Sanctions.
	 */
	public function getBot(): User {
		$botName = wfMessage( 'sanctions-bot-name' )->inContentLanguage()->text();
		$bot = User::newSystemUser( $botName, [ 'steal' => true ] );

		$groups = $this->userGroupManager->getUserGroups( $bot );
		foreach ( [ 'bot', 'flow-bot' ] as $group ) {
			if ( !in_array( $group, $groups ) ) {
				$this->userGroupManager->addUserToGroup( $bot, $group );
			}
		}
		return $bot;
	}
}
