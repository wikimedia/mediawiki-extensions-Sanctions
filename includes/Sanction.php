<?php

namespace MediaWiki\Extension\Sanctions;

use Flow\Model\UUID;
use MediaWiki\Block\AbstractBlock;
use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWiki\MediaWikiServices;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\Notification\Types\WikiNotification;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use stdClass;
use Wikimedia\LightweightObjectStore\ExpirationAwareness;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IDBAccessObject;

class Sanction {
	/** The namespace of Flow topics, which does not need Flow to be installed. */
	public const FLOW_TOPIC_NAMESPACE = 2600;

	public ?int $mId = null;
	protected User $mAuthor;

	/** @var string|null The binary UUID of the Flow topic of a sanction discussed on Flow */
	protected ?string $mTopic = null;

	/** @var int|null The page of a sanction discussed with DiscussionTools */
	protected ?int $mPageId = null;

	protected User $mTarget;
	protected string $mTargetOriginalName = '';
	protected string $mExpiry;
	protected bool $mIsHandled = false;
	protected bool $mIsEmergency = false;
	protected ?array $mVotes = null;

	/** @var bool $mIsPassed, $mVoteNumber and $mAgreeVote are valid when $mCounted is true. */
	protected bool $mCounted = false;
	protected bool $mIsPassed;
	protected int $mVoteNumber;
	protected int $mAgreeVote;

	/** @var string TS_MW timestamp from the DB */
	public ?string $mTouched = null;

	/**
	 * Create a new sanction and write it to database
	 *
	 * @param User $author Who impose the sanction
	 * @param User $target
	 * @param bool $forInsultingName
	 * @param string $content Description of the sanction(written in wikitext)
	 * @return Sanction|bool
	 */
	public static function write( User $author, User $target, bool $forInsultingName, string $content ) {
		$targetId = $target->getId();
		$targetName = $target->getName();

		// Exit if ID of target does not exist that means they are anonymous user.
		if ( $targetId === 0 ) {
			return false;
		}

		$discussionPageName = wfMessage( 'sanctions-discussion-page-name' )->inContentLanguage()->text();
		$discussionPage = Title::newFromText( $discussionPageName );
		$topic = wfMessage( 'sanctions-topic-title', [
			'[[Special:redirect/user/' . $targetId . '|' . $targetName . ']]',
			wfMessage( $forInsultingName ? 'sanctions-type-insulting-name' : 'sanctions-type-block' )
				->inContentLanguage()->text()
		] )->inContentLanguage()->text();

		$votingPeriod = (float)Utils::getConfig()->get( 'SanctionsVotingPeriod' );
		$expiry = wfTimestamp( TS_MW, time() + ( ExpirationAwareness::TTL_DAY * $votingPeriod ) );

		$data = (object)[
			'st_author' => $author->getId(),
			'st_target' => $targetId,
			'st_expiry' => $expiry,
			'st_original_name' => $forInsultingName ? $targetName : '',
			'st_last_update_timestamp' => wfTimestamp( TS_MW )
		];

		if ( Utils::usesDiscussionTools() ) {
			$sanction = self::writeWithDiscussionTools( $data, $discussionPage, $author, $topic, $content );
			if ( !$sanction ) {
				return false;
			}
		} else {
			// Create a Flow topic
			$uuid = FlowUtil::createTopic( $discussionPage, $author, $topic, $content );
			if ( !$uuid ) {
				return false;
			}
			$data->st_topic = $uuid->getBinary();

			$sanction = self::newFromRow( $data );
			$id = $sanction->insert();
			if ( $id === null ) {
				return false;
			}
			$sanction->updateTopicSummary();
		}

		MediaWikiServices::getInstance()->getNotificationService()->notify(
			new WikiNotification( 'sanctions-proposed', $sanction->getDiscussionPage(), $author, [
				'is-for-insulting-name' => $forInsultingName,
			] ),
			new RecipientSet( $target )
		);

		SanctionExpireJob::schedule( $sanction );

		return $sanction;
	}

	/**
	 * Insert the sanction and create its own discussion page in one transaction, as the page
	 * title holds the ID of the sanction.
	 *
	 * @param stdClass $data
	 * @param Title $discussionPage
	 * @param User $author
	 * @param string $topic
	 * @param string $content wikitext.
	 * @return Sanction|null
	 */
	private static function writeWithDiscussionTools(
		stdClass $data, Title $discussionPage, User $author, string $topic, string $content
	) {
		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$dbw->startAtomic( __METHOD__, $dbw::ATOMIC_CANCELABLE );

		$sanction = self::newFromRow( $data );
		$id = $sanction->insert();
		if ( $id === null ) {
			$dbw->cancelAtomic( __METHOD__ );
			return null;
		}

		$page = DiscussionToolsUtil::createPage(
			$discussionPage->getSubpage( (string)$id ),
			$author,
			$topic,
			$content
		);
		if ( !$page ) {
			$dbw->cancelAtomic( __METHOD__ );
			return null;
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'sanctions' )
			->set( [ 'st_page' => $page->getId() ] )
			->where( [ 'st_id' => $id ] )
			->caller( __METHOD__ )
			->execute();
		$dbw->endAtomic( __METHOD__ );
		$sanction->mPageId = $page->getId();

		return $sanction;
	}

	/**
	 * @param User|null $user
	 * @return bool
	 */
	public function toggleEmergency( ?User $user = null ): bool {
		// Prevent expired sanctions changes
		if ( $this->isExpired() ) {
			return false;
		}

		$emergency = $this->mIsEmergency;
		$toEmergency = !$emergency;

		if ( $toEmergency ) {
			$this->takeTemporaryMeasure( $user );
		} else {
			$reason = wfMessage(
					'sanctions-log-remove-temporary-measure-page',
					$this->getDiscussionPage()->getPrefixedText()
				)->inContentLanguage()->text();

			$this->removeTemporaryMeasure(
				$reason,
				$user,
				MediaWikiServices::getInstance()->getDatabaseBlockStore()->newFromTarget( $this->mTarget )
			);
		}

		$emergency = !$emergency;
		$this->mIsEmergency = $emergency;

		// Update DB
		$id = $this->mId;
		$db = MediaWikiServices::getInstance()
			->getConnectionProvider()
			->getPrimaryDatabase();
		$now = wfTimestamp( TS_MW );
		$db->newUpdateQueryBuilder()
			->update( 'sanctions' )
			->set( [
				'st_emergency' => $emergency ? 1 : 0,
				'st_last_update_timestamp' => $now
			] )
			->where( [ 'st_id' => $id ] )
			->caller( __METHOD__ )
			->execute();

		return true;
	}

	/**
	 * Block the user or rename the username by result of the sanction.
	 * @param AbstractBlock|null $oldBlock
	 * @return bool true when success.
	 */
	public function justTakeMeasure( ?AbstractBlock $oldBlock = null ): bool {
		$target = $this->mTarget;
		$isForInsultingName = $this->isForInsultingName();
		$reason = wfMessage(
			'sanctions-log-take-measure-page',
			$this->getDiscussionPage()->getPrefixedText()
		)->inContentLanguage()->text();

		if ( $isForInsultingName ) {
			$targetName = $target->getName();
			$originalName = $this->mTargetOriginalName;

			if ( $targetName !== $originalName ) {
				return true;
			}

			$renameIsDone = self::getSanctionManager()->doRename(
				$targetName,
				wfMessage( 'sanctions-temporary-username', wfTimestamp( TS_MW ) )
					->inContentLanguage()->text(),
				$target,
				self::getSanctionManager()->getBot(),
				$reason
			);
			if ( !$renameIsDone ) {
				return false;
			}
			return true;
		} else {
			$period = $this->getPeriod();
			$blockExpiry = wfTimestamp( TS_MW, time() + ( ExpirationAwareness::TTL_DAY * $period ) );

			// If the expiry of the block determined by this sanction is later than the existing expiry,
			// remove it.
			if ( $oldBlock ) {
				if ( $oldBlock->getExpiry() < $blockExpiry ) {
					self::getSanctionManager()->unblock( $target, false, null, null, $oldBlock );
				} else {
					return true;
				}
			}

			self::getSanctionManager()->doBlock( $target, $blockExpiry, $reason, true );
			return true;
		}
	}

	/**
	 * Replace the temporary measure that is created by the emergency process.
	 *
	 * @param AbstractBlock|null $oldBlock
	 * @return bool Return true when success
	 */
	public function replaceTemporaryMeasure( ?AbstractBlock $oldBlock ): bool {
		$target = $this->mTarget;
		$isForInsultingName = $this->isForInsultingName();
		$reason = wfMessage( 'sanctions-log-take-measure-page', $this->getDiscussionPage()->getPrefixedText() )
			->inContentLanguage()->text();

		if ( $isForInsultingName ) {
			return true;
		} else {
			$blockExpiry = wfTimestamp( TS_MW, time() + ( ExpirationAwareness::TTL_DAY * $this->getPeriod() ) );
			if ( $oldBlock ) {
				// If the expiry of the block determined by this sanction is later than the existing expiry,
				// remove it.
				if ( $oldBlock->getExpiry() < $blockExpiry ) {
					self::getSanctionManager()->unblock( $target, false );
				} else {
					return true;
				}
			}

			self::getSanctionManager()->doBlock( $target, $blockExpiry, $reason, true );
			return true;
		}
	}

	/**
	 * @param User|null $user
	 * @return bool
	 */
	public function takeTemporaryMeasure( ?User $user = null ): bool {
		$target = $this->mTarget;
		$insultingName = $this->isForInsultingName();
		$reason = wfMessage(
			'sanctions-log-take-temporary-measure-page',
			$this->getDiscussionPage()->getPrefixedText()
		)->inContentLanguage()->text();

		if ( $insultingName ) {
			$originalName = $this->mTargetOriginalName;

			if ( $target->getName() === $originalName ) {
				self::getSanctionManager()->doRename(
					$target->getName(),
					wfMessage( 'sanctions-temporary-username', wfTimestamp( TS_MW ) )
						->inContentLanguage()->text(),
					$target,
					$user,
					$reason
				);
			}
		} else {
			$expiry = $this->getExpiry();
			// Block until voting expires.
			// If already blocked, compare the ranges and extend it if the expiry for this sanction is
			// after the unblock time.
			if ( $target->getBlock() !== null && $target->getBlock()->getExpiry() < $expiry ) {
				self::getSanctionManager()->unblock( $target, false );
			}

			$blockExpiry = $expiry;
			self::getSanctionManager()->doBlock( $target, $blockExpiry, $reason, false, $user );
		}
		return true;
	}

	/**
	 * @param string $reason
	 * @param User|null $user
	 * @param AbstractBlock|null $block
	 *
	 * @return bool
	 */
	public function removeTemporaryMeasure( string $reason, ?User $user = null, ?AbstractBlock $block = null ): bool {
		$target = $this->mTarget;
		$isForInsultingName = $this->isForInsultingName();

		if ( $isForInsultingName ) {
			$targetName = $target->getName();
			$originalName = $this->mTargetOriginalName;

			if ( $targetName === $originalName ) {
				return true;
			} else {
				$renamed = self::getSanctionManager()->doRename(
					$targetName, $originalName, $target, $user, $reason
				);
				if ( !$renamed ) {
					return false;
				}
				return true;
			}
		} else {
			// If the current block is due to this sanction, unblock it.
			// @todo If an emergency procedure overwrote another short block, recover the short block. In
			// other words, look at the block record and if there is a block record that is not related to
			// this sanction, compare the time periods and reduce the block period if the expiry
			// of this sanction is later than the unblock time.
			if ( $block && $block->getExpiry() === $this->mExpiry ) {
				$sanctionManager = self::getSanctionManager();
				$sanctionManager->unblock( $target, true, $reason, $user ?? $sanctionManager->getBot(), $block );
			}
			return true;
		}
	}

	/**
	 * Called when there is a vote for the sanction, or when an existing voter changes opinion.
	 */
	public function onVotesChanged(): void {
		$this->countVotes( true );
		if ( $this->isNeededToImmediateRejection() ) {
			$this->execute( true );
		} else {
			$this->updateTopicSummary();
		}
	}

	/**
	 * Make the discussion page show the current status to every viewer, including the
	 * cached views of logged-out readers.
	 */
	public function purgeDiscussionPage() {
		$title = $this->getDiscussionPage();
		$title->invalidateCache();
		MediaWikiServices::getInstance()->getHtmlCacheUpdater()->purgeTitleUrls(
			$title,
			HTMLCacheUpdater::PURGE_INTENT_TXROUND_REFLECTED
		);
	}

	/**
	 * Examine opposition of three or more negative terms.
	 * @return bool
	 */
	public function isNeededToImmediateRejection(): bool {
		$agree = $this->mAgreeVote;
		$count = $this->mVoteNumber;

		Utils::getLogger()->debug( "agree: $agree, count: $count" );

		if ( $count - $agree >= 3 ||
			( $agree === 0 && array_key_exists( $this->mAuthor->getId(), $this->mVotes )
				&& $this->mVotes[$this->mAuthor->getId()] == 0 ) ) {
			return true;
		}
		return false;
	}

	/**
	 * @todo Return false on failure
	 * @param bool $force Execute anyway even if not expired.
	 * @param AbstractBlock|null $oldBlock
	 * @return bool
	 */
	public function execute( bool $force = false, ?AbstractBlock $oldBlock = null ): bool {
		if ( !$force && ( !$this->isExpired() || $this->mIsHandled ) ) {
			return false;
		}

		$id = $this->mId;
		$dbw = MediaWikiServices::getInstance()
			->getConnectionProvider()
			->getPrimaryDatabase();
		// Claim the sanction so that concurrent views do not handle it twice.
		$dbw->newUpdateQueryBuilder()
			->update( 'sanctions' )
			->set( [
				'st_handled' => 1,
				'st_last_update_timestamp' => wfTimestamp( TS_MW )
			] )
			->where( [ 'st_id' => $id, 'st_handled' => 0 ] )
			->caller( __METHOD__ )
			->execute();
		if ( $dbw->affectedRows() === 0 ) {
			return false;
		}
		$this->mIsHandled = true;
		$emergency = $this->mIsEmergency;
		$passed = $this->isPassed();

		if ( $passed && !$emergency ) {
			$this->justTakeMeasure( $oldBlock );
		} elseif ( !$passed && $emergency ) {
			$reason = wfMessage(
					'sanctions-log-immediate-rejection-page',
					$this->getDiscussionPage()->getPrefixedText()
				)->inContentLanguage()->text();
			$this->removeTemporaryMeasure( $reason, self::getSanctionManager()->getBot(), $oldBlock );
		} elseif ( $passed && $emergency ) {
			$this->replaceTemporaryMeasure( $oldBlock );
		}

		if ( $this->mPageId !== null ) {
			// Leave the result on the page, as the votes are deleted below.
			DiscussionToolsUtil::appendAsBot(
				$this->getDiscussionPage(),
				rtrim( $this->getStatusWikitext( true ) ) . ' ~~~~'
			);
		} else {
			// Update the topic summary
			$this->updateTopicSummary( $force );
		}

		/** @var VoteStore $voteStore */
		$voteStore = MediaWikiServices::getInstance()->getService( 'VoteStore' );
		if ( !$voteStore->deleteOn( $this ) ) {
			Utils::getLogger()->warning( "Deleting votes on {$this->getId()} failed" );
		}

		return true;
	}

	/**
	 * @param bool $done if it is true, the sanction would be considered to be done and check for
	 *   expiration would not be done.
	 * @return bool
	 */
	public function updateTopicSummary( bool $done = false ): bool {
		if ( $this->mPageId !== null ) {
			// The status on the page is rendered from the database. See Hooks\DiscussionTools.
			$this->purgeDiscussionPage();
			return true;
		}
		if ( !Utils::isFlowLoaded() ) {
			return false;
		}
		$workflowId = $this->getWorkflowId();
		if ( !$workflowId ) {
			return false;
		}

		return FlowUtil::updateSummary(
			$this->getDiscussionPage(),
			$workflowId,
			self::getSanctionManager()->getBot(),
			$this->getStatusWikitext( $done )
		);
	}

	/**
	 * @param bool $done if it is true, the sanction would be considered to be done and check for
	 *   expiration would not be done.
	 * @return string wikitext list of the status, the reason and the deadline.
	 */
	public function getStatusWikitext( bool $done = false ): string {
		$this->countVotes();

		$agree = $this->mAgreeVote;
		$count = $this->mVoteNumber;
		$done = $done || $this->isExpired();

		if ( $count === 0 ) {
			$statusText = wfMessage( 'sanctions-topic-summary-status-rejected' );
			$reasonText = wfMessage( 'sanctions-topic-summary-reason-no-participants' );
		} elseif ( $count < 3 ) {
			if ( $agree === 0 && array_key_exists( $this->mAuthor->getId(), $this->mVotes )
				&& $this->mVotes[$this->mAuthor->getId()] == 0 ) {
				$statusText = wfMessage( 'sanctions-topic-summary-status-rejected' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-canceled-by-author' );
			} elseif ( $agree === $count ) {
				$statusText = wfMessage( 'sanctions-topic-summary-status-passed' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-less-than-three-and-all-agreed' );
			} else {
				$statusText = wfMessage( 'sanctions-topic-summary-status-rejected' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-less-than-three-and-not-all-agreed' );
			}
		} else {
			if ( $count === 3 && $agree === 0 ) {
				$statusText = wfMessage( 'sanctions-topic-summary-status-immediate-rejection' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-immediate-rejection' );

			} elseif ( $agree >= $count * 2 / 3 ) {
				$statusText = wfMessage( 'sanctions-topic-summary-status-passed' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-more-than-three-and-agreed',
					(string)$agree );
			} else {
				$statusText = wfMessage( 'sanctions-topic-summary-status-rejected' );
				$reasonText = wfMessage( 'sanctions-topic-summary-reason-more-than-three-and-not-agreed',
					(string)$agree );
			}
		}

		$statusText = $statusText->inContentLanguage()->text();
		$reasonText = $reasonText->inContentLanguage()->text();
		if ( $reasonText ) {
			$reasonText = " ($reasonText)";
		}

		if ( !$this->isForInsultingName() ) {
			$period = $this->getPeriod();
			if ( $period > 0 ) {
				$statusText = wfMessage(
					'sanctions-topic-summary-result-prediction',
					$statusText,
					(string)$period
				)->inContentLanguage()->text();
			}
		}

		$lines = [];
		if ( $done ) {
			$lines[] = wfMessage( 'sanctions-topic-summary-status-label', $statusText )
					->inContentLanguage()->text() . $reasonText;
		} else {
			$lines[] = wfMessage(
				'sanctions-topic-summary-result-prediction-format',
				wfMessage( 'sanctions-topic-summary-status-label', $statusText )
					->inContentLanguage()->text()
			)->inContentLanguage()->text() . $reasonText;
			if ( !( $count === 3 && $agree === 0 ) ) {
				$lines[] .= wfMessage(
					'sanctions-topic-summary-deadline',
					MediaWikiServices::getInstance()->getContentLanguage()->formatExpiry( $this->mExpiry )
				)->inContentLanguage()->text();
			}
		}

		$summary = '';
		foreach ( $lines as $line ) {
			$summary .= "* $line\n";
		}

		return $summary;
	}

	/**
	 * @todo Do not renew $value with a value of $row
	 * @param string $name
	 * @param string $value
	 * @return bool
	 *
	 * @deprecated Use self::loadFromRow() instead
	 */
	public function loadFrom( string $name, string $value ): bool {
		$store = MediaWikiServices::getInstance()->getService( 'SanctionStore' );
		'@phan-var SanctionStore $store';
		$row = $store->newSelectQueryBuilder()
			->where( [ $name => $value ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( $row === false ) {
			return false;
		}

		return $this->loadFromRow( $row );
	}

	/**
	 * @param stdClass $row
	 * @return Sanction
	 */
	public static function newFromRow( stdClass $row ): self {
		$sanction = new Sanction();
		$sanction->loadFromRow( $row );
		return $sanction;
	}

	/**
	 * @param stdClass $row
	 * @return bool
	 */
	protected function loadFromRow( stdClass $row ): bool {
		$userFactory = MediaWikiServices::getInstance()->getUserFactory();

		if ( isset( $row->st_id ) ) {
			$this->mId = (int)$row->st_id;
		}
		if ( isset( $row->st_author ) ) {
			$this->mAuthor = $userFactory->newFromId( (int)$row->st_author );
		}
		if ( isset( $row->st_topic ) ) {
			$this->mTopic = (string)$row->st_topic;
		}
		if ( isset( $row->st_page ) ) {
			$this->mPageId = (int)$row->st_page;
		}
		if ( isset( $row->st_target ) ) {
			$this->mTarget = $userFactory->newFromId( (int)$row->st_target );
		}
		if ( isset( $row->st_original_name ) ) {
			$this->mTargetOriginalName = $row->st_original_name;
		}
		if ( isset( $row->st_expiry ) ) {
			$this->mExpiry = $row->st_expiry;
		}
		if ( isset( $row->st_handled ) ) {
			$this->mIsHandled = $row->st_handled;
		}
		if ( isset( $row->st_emergency ) ) {
			$this->mIsEmergency = $row->st_emergency;
		}

		return true;
	}

	/**
	 * @return int|null ID of the sanction
	 */
	public function insert(): ?int {
		$dbw = MediaWikiServices::getInstance()
			->getConnectionProvider()
			->getPrimaryDatabase();

		$data = [
			'st_author' => $this->mAuthor->getId(),
			'st_target' => $this->mTarget->getId(),
			'st_topic' => $this->mTopic,
			'st_page' => $this->mPageId,
			'st_expiry' => $this->mExpiry,
			'st_original_name' => $this->mTargetOriginalName,
			'st_last_update_timestamp' => $dbw->timestamp( $this->mTouched ),
		];

		try {
			$dbw->newInsertQueryBuilder()
				->insertInto( 'sanctions' )
				->row( $data )
				->caller( __METHOD__ )
				->execute();
		} catch ( DBError $e ) {
			Utils::getLogger()->warning( $e->getMessage() );
			return null;
		}
		$this->mId = $dbw->insertId();
		return $this->mId;
	}

	/**
	 * @param bool $getAnyway If true, return only the average sanction period, regardless of whether
	 * it is approved or rejected.
	 * @return int
	 */
	public function getPeriod( bool $getAnyway = false ): int {
		$votes = $this->getVotes();
		$count = count( $votes );

		// If there is no vote, it is 0 days.
		if ( $count === 0 ) {
			return 0;
		}

		$sumPeriod = 0;
		$agree = 0;
		$maxBlockPeriod = (int)Utils::getConfig()->get( 'SanctionsMaxBlockPeriod' );
		foreach ( $votes as $userId => $period ) {
			$sumPeriod += $period > $maxBlockPeriod ? $maxBlockPeriod : $period;
			if ( $period > 0 ) {
				$agree++;
			}
		}

		if ( $getAnyway ) {
			return ceil( $sumPeriod / $count );
		}

		// Determine whether passed or not. The voting conditions are as follows:
		// - If three or more people give their opinions and two-thirds or more agree to them
		// - If at least one person and less than three people express their opinions and have no
		// objections
		$passed = ( $count >= 3 && $agree >= $count * 2 / 3 )
		|| ( $count < 3 && $agree === $count );

		if ( $passed ) {
			return ceil( $sumPeriod / $count );
		}
		return 0;
	}

	/**
	 * @param bool $reset
	 */
	protected function countVotes( bool $reset = false ): void {
		if ( $this->mCounted && !$reset ) {
			return;
		}
		$this->mCounted = true;

		$votes = $this->getVotes();
		$count = count( $votes );

		if ( $count === 0 ) {
			$this->mIsPassed = false;
			$this->mAgreeVote = 0;
			$this->mVoteNumber = 0;

			return;
		}

		$agree = 0;
		foreach ( $votes as $userId => $period ) {
			if ( $period > 0 ) {
				$agree++;
			}
		}

		$this->mIsPassed =
			( $count >= 3 && $agree >= $count * 2 / 3 ) ||
			( $count < 3 && $agree === $count );
		$this->mAgreeVote = $agree;
		$this->mVoteNumber = $count;
	}

	public function isPassed(): bool {
		$this->countVotes();

		$agree = $this->mAgreeVote;
		$count = $this->mVoteNumber;

		return ( $count >= 3 && $agree >= $count * 2 / 3 )
		|| ( $count > 0 && $count < 3 && $agree === $count );
	}

	public function isExpired(): bool {
		// return false;
		return $this->mExpiry <= wfTimestamp( TS_MW );
	}

	public function isHandled(): bool {
		return $this->mIsHandled;
	}

	public function isEmergency(): bool {
		return $this->mIsEmergency;
	}

	public function getId(): ?int {
		return $this->mId;
	}

	public function setId( int $id ): void {
		$this->mId = $id;
	}

	public function getAuthor(): User {
		return $this->mAuthor;
	}

	public function setAuthor( User $user ): void {
		$this->mAuthor = $user;
	}

	public function getExpiry(): string {
		return $this->mExpiry;
	}

	public function setExpiry( string $expiry ): void {
		$this->mExpiry = $expiry;
	}

	public function getTarget(): User {
		return $this->mTarget;
	}

	public function setTarget( User $user ): void {
		$this->mTarget = $user;
	}

	public function getVotes(): array {
		if ( $this->mVotes === null ) {
			$this->mVotes = [];

			$voteStore = MediaWikiServices::getInstance()->getService( 'VoteStore' );
			'@phan-var VoteStore $voteStore';
			$res = $voteStore->newSelectQueryBuilder()
				->where( [ 'stv_sanction' => $this->mId ] )
				->caller( __METHOD__ )
				->fetchResultSet();
			// Convert the wrapped result to an array
			foreach ( $res as $row ) {
				$this->mVotes[$row->stv_user] = $row->stv_period;
			}
		}

		return $this->mVotes;
	}

	public function isForInsultingName(): bool {
		return $this->mTargetOriginalName !== '';
	}

	public function getTargetOriginalName(): string {
		return $this->mTargetOriginalName;
	}

	public function setTargetOriginalName( string $name ): void {
		$this->mTargetOriginalName = $name;
	}

	/**
	 * @return Title The page of the discussion, either a Flow topic or a page for DiscussionTools.
	 */
	public function getDiscussionPage(): Title {
		if ( $this->mPageId !== null ) {
			// The page may be too new for the replica.
			$title = Title::newFromID( $this->mPageId ) ??
				Title::newFromID( $this->mPageId, IDBAccessObject::READ_LATEST );
			if ( $title ) {
				return $title;
			}
			// The page has been deleted. Its name is the ID of the sanction under the discussion page.
			$discussionPage = Title::newFromTextThrow(
				wfMessage( 'sanctions-discussion-page-name' )->inContentLanguage()->text()
			);
			return Title::makeTitle(
				$discussionPage->getNamespace(),
				$discussionPage->getDBkey() . '/' . $this->mId
			);
		}
		return Title::makeTitle( self::FLOW_TOPIC_NAMESPACE, self::getFlowTopicName( $this->mTopic ) );
	}

	/**
	 * Get the name of a Flow topic from its binary UUID, the same way as
	 * Flow\Model\UUID::getAlphadecimal(), so that it works without Flow.
	 *
	 * @param string $binary
	 * @return string
	 */
	public static function getFlowTopicName( string $binary ): string {
		$hex = str_pad( bin2hex( $binary ), 22, '0', STR_PAD_LEFT );
		$alphadecimal = str_pad( \Wikimedia\base_convert( $hex, 16, 36 ), 16, '0', STR_PAD_LEFT );
		return ucfirst( $alphadecimal );
	}

	public function getPageId(): ?int {
		return $this->mPageId;
	}

	public function setPageId( int $pageId ): void {
		$this->mPageId = $pageId;
	}

	/**
	 * Needs Flow.
	 *
	 * @return UUID|null
	 */
	public function getWorkflowId(): ?UUID {
		return $this->mTopic === null ? null : UUID::create( $this->mTopic );
	}

	public function setWorkflowId( UUID $uuid ): void {
		$this->mTopic = (string)$uuid->getBinary();
	}

	/** @return string|null The binary UUID of the Flow topic */
	public function getTopic(): ?string {
		return $this->mTopic;
	}

	private static function getSanctionManager(): SanctionManager {
		return MediaWikiServices::getInstance()->getService( 'SanctionManager' );
	}
}
