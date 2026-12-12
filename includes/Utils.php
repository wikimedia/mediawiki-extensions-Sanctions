<?php

namespace MediaWiki\Extension\Sanctions;

use MediaWiki\Config\Config;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use Psr\Log\LoggerInterface;

class Utils {
	/**
	 * Whether new sanctions are discussed on their own pages with DiscussionTools instead of
	 * Flow topics.
	 *
	 * @return bool
	 */
	public static function usesDiscussionTools(): bool {
		return !self::isFlowLoaded() || MediaWikiServices::getInstance()->getMainConfig()
			->get( 'SanctionsDiscussionBackend' ) === 'DiscussionTools';
	}

	/**
	 * Flow is optional. Without it, old sanctions discussed on Flow can still be viewed, but
	 * their topics are no longer updated.
	 *
	 * @return bool
	 */
	public static function isFlowLoaded(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'Flow' );
	}

	/**
	 * Configuration with the voting rules, which are set on the wiki where CommunityConfiguration
	 * is installed.
	 */
	public static function getConfig(): Config {
		$services = MediaWikiServices::getInstance();
		if ( ExtensionRegistry::getInstance()->isLoaded( 'CommunityConfiguration' ) ) {
			return $services->getService( 'CommunityConfiguration.MediaWikiConfigRouter' );
		}
		return $services->getMainConfig();
	}

	/**
	 * @return LoggerInterface
	 */
	public static function getLogger(): LoggerInterface {
		static $logger = null;
		if ( !$logger ) {
			$logger = LoggerFactory::getInstance( 'Sanctions' );
		}
		return $logger;
	}
}
