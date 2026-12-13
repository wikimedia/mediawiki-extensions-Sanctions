<?php

namespace MediaWiki\Extension\Sanctions\Tests\Integration;

use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use SpecialPageTestBase;

/**
 * @covers \MediaWiki\Extension\Sanctions\SpecialSanctions
 * @group Database
 */
class SpecialSanctionsTest extends SpecialPageTestBase {

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialPage {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Sanctions' );
	}

	public static function provideErrorCodesWithTargetName() {
		return [
			'User does not exist' => [ 101, 'sanctions-submit-error-invaild-username' ],
			'Insulting name report exists' => [ 102, 'sanctions-submit-error-insulting-report-already-exist' ],
		];
	}

	/**
	 * @dataProvider provideErrorCodesWithTargetName
	 */
	public function testResultMessageEscapesTargetName( int $errorCode, string $messageKey ) {
		$request = new FauxRequest( [
			'showResult' => '1',
			'errorCode' => (string)$errorCode,
			'targetName' => '<b class="injected">Name</b>',
		] );

		[ $html ] = $this->executeSpecialPage( '', $request, 'qqx' );

		$this->assertStringContainsString( "($messageKey: &lt;b", $html );
		$this->assertStringNotContainsString( '<b class="injected">', $html );
	}

	public function testResultMessageWithoutTargetName() {
		$request = new FauxRequest( [
			'showResult' => '1',
			'code' => '0',
		] );

		[ $html ] = $this->executeSpecialPage( '', $request, 'qqx' );

		$this->assertStringContainsString(
			'<div class="sanction-execute-result">(sanctions-submit-massage-added-topic: )</div>',
			$html
		);
	}
}
