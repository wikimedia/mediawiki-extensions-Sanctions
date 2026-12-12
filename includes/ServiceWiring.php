<?php

use MediaWiki\Extension\Sanctions\Hooks\SanctionsHookRunner;
use MediaWiki\Extension\Sanctions\SanctionManager;
use MediaWiki\Extension\Sanctions\SanctionStore;
use MediaWiki\Extension\Sanctions\VoteStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;

// @codeCoverageIgnoreStart

return [
	'SanctionsHookRunner' => static function ( MediaWikiServices $services ): SanctionsHookRunner {
		return new SanctionsHookRunner( $services->getHookContainer() );
	},
	'VoteStore' => static function ( MediaWikiServices $services ): VoteStore {
		return new VoteStore( $services->getConnectionProvider() );
	},
	'SanctionManager' => static function ( MediaWikiServices $services ): SanctionManager {
		return new SanctionManager(
			ExtensionRegistry::getInstance()->isLoaded( 'CommunityConfiguration' )
				? $services->getService( 'CommunityConfiguration.MediaWikiConfigRouter' )
				: $services->getMainConfig(),
			$services->getUserFactory(),
			$services->getConnectionProvider(),
			$services->getService( 'SanctionsHookRunner' ),
			$services->getDatabaseBlockStore(),
			$services->getBlockTargetFactory(),
			$services->getMovePageFactory(),
			$services->getUserGroupManager()
		);
	},
	'SanctionStore' => static function ( MediaWikiServices $services ): SanctionStore {
		return new SanctionStore( $services->getConnectionProvider() );
	},
];

// @codeCoverageIgnoreEnd
