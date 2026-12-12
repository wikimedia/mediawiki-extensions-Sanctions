<?php

namespace MediaWiki\Extension\Sanctions\Tests\Integration;

use MediaWiki\Extension\Sanctions\SanctionManager;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Sanctions\SanctionManager
 * @group Database
 */
class SanctionManagerTest extends MediaWikiIntegrationTestCase {
	use VotingRulesTrait;

	private function getSanctionManager(): SanctionManager {
		return $this->getServiceContainer()->getService( 'SanctionManager' );
	}

	public function testGetBot() {
		$bot = $this->getSanctionManager()->getBot();
		$this->assertInstanceOf( User::class, $bot );
		$this->assertTrue( $bot->isSystemUser() );
		$this->assertTrue( $bot->isBot() );
	}

	public function testAnonymousUserHasNoVoteRight() {
		$reasons = [];
		$this->assertFalse(
			$this->getSanctionManager()->hasVoteRight( UserIdentityValue::newAnonymous( '127.0.0.1' ), $reasons )
		);
		$this->assertCount( 1, $reasons );
	}

	public function testNewUserHasNoVoteRight() {
		$this->setVotingRules( [
			'SanctionsVotingRightVerificationPeriod' => 20,
			'SanctionsVotingRightVerificationEdits' => 0,
		] );
		$user = $this->getMutableTestUser()->getUser();
		$this->assertFalse( $this->getSanctionManager()->hasVoteRight( $user ) );
	}

	public function testBlockAndUnblock() {
		$sanctionManager = $this->getSanctionManager();
		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$target = $this->getMutableTestUser()->getUser();

		$this->assertTrue( $sanctionManager->doBlock( $target, wfTimestamp( TS_MW, time() + 3600 ), 'test' ) );
		$this->assertNotNull( $blockStore->newFromTarget( $target ) );

		$this->assertTrue( $sanctionManager->unblock( $target, true, 'test' ) );
		$this->assertNull( $blockStore->newFromTarget( $target ) );
	}
}
