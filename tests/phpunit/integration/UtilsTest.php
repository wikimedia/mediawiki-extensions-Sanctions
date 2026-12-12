<?php

namespace MediaWiki\Extension\Sanctions\Tests\Integration;

use MediaWiki\Extension\Sanctions\Utils;
use MediaWikiIntegrationTestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \MediaWiki\Extension\Sanctions\Utils
 */
class UtilsTest extends MediaWikiIntegrationTestCase {

	/**
	 * @covers \MediaWiki\Extension\Sanctions\Utils::getLogger()
	 */
	public function testGetLogger() {
		$logger = Utils::getLogger();
		$this->assertInstanceOf( LoggerInterface::class, $logger );
	}
}
