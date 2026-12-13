<?php
/**
 * Service wiring for WeChatLogin.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;

return [
	'WeChatLogin.Logger' => static function ( MediaWikiServices $services ): LoggerInterface {
		return LoggerFactory::getInstance( 'WeChatLogin' );
	},

	'WeChatLogin.Config' => static function ( MediaWikiServices $services ): WeChatLoginConfig {
		return new WeChatLoginConfig(
			$services->getMainConfig(),
			$services->getExtensionRegistry()->isLoaded( 'CentralAuth' ),
			$services->get( 'WeChatLogin.Logger' )
		);
	},

	'WeChatLogin.Client' => static function ( MediaWikiServices $services ): WeChatLoginClient {
		return new WeChatLoginClient(
			$services->getHttpRequestFactory(),
			$services->get( 'WeChatLogin.Config' ),
			$services->get( 'WeChatLogin.Logger' )
		);
	},

	'WeChatLogin.StateManager' => static function ( MediaWikiServices $services ): WeChatLoginStateManager {
		return new WeChatLoginStateManager(
			$services->get( 'WeChatLogin.Config' )
		);
	},

	'WeChatLogin.Store' => static function ( MediaWikiServices $services ): WeChatLoginStore {
		return new WeChatLoginStore(
			$services->get( 'WeChatLogin.Config' ),
			$services->getDBLoadBalancerFactory(),
			$services->getConnectionProvider(),
			$services->get( 'WeChatLogin.Logger' )
		);
	},

	'WeChatLogin.AccountManager' => static function ( MediaWikiServices $services ): WeChatLoginAccountManager {
		return new WeChatLoginAccountManager(
			$services->get( 'WeChatLogin.Config' ),
			$services->get( 'WeChatLogin.Store' ),
			$services->getUserFactory(),
			$services->getUserIdentityLookup(),
			$services->getUserNameUtils(),
			$services->get( 'WeChatLogin.Logger' )
		);
	},
];
