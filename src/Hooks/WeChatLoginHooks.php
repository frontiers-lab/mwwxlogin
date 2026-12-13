<?php
/**
 * Hook handlers: login form styling, schema updates, read whitelist and the
 * personal-tools link to the manage page.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Hooks;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatBeginAuthenticationRequest;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;

class WeChatLoginHooks {

	public static function onAuthChangeFormFields(
		array $requests,
		array $fieldInfo,
		array &$formDescriptor,
		$action
	): void {
		if ( $action !== AuthManager::ACTION_LOGIN ) {
			return;
		}

		foreach ( $requests as $request ) {
			if ( !$request instanceof WeChatBeginAuthenticationRequest ) {
				continue;
			}
			$name = $request->getName();
			if ( isset( $formDescriptor[$name] ) ) {
				$formDescriptor[$name]['cssclass'] = 'mw-wechatlogin-button';
				// Place it after the normal login submit button. Putting it
				// first makes pressing Enter in the password field start a
				// WeChat redirect instead of a password login.
				$formDescriptor[$name]['weight'] = 110;
			}
		}
	}

	public static function onBeforePageDisplay( $out, $skin ): void {
		$title = $out->getTitle();
		if ( $title === null || $title->getNamespace() !== NS_SPECIAL ) {
			return;
		}

		$name = strtolower( $title->getDBkey() );
		foreach ( [ 'userlogin', 'createaccount', 'centrallogin', 'wechatlogin' ] as $special ) {
			if ( str_starts_with( $name, $special ) ) {
				$out->addModuleStyles( 'ext.wechatlogin.styles' );
				return;
			}
		}
	}

	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$services = MediaWikiServices::getInstance();
		/** @var \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig $config */
		$config = $services->get( 'WeChatLogin.Config' );

		$dbType = $updater->getDB()->getType();
		$localPath = self::schemaPath( $dbType );

		if ( !$config->isCentralStore() ) {
			$updater->addExtensionTable( 'wechatlogin_identity', $localPath );
			$updater->addExtensionTable( 'wechatlogin_app', $localPath );
			return;
		}

		if ( !ExtensionRegistry::getInstance()->isLoaded( 'CentralAuth' ) ) {
			// CentralAuth was explicitly requested but is not installed. Create
			// the local tables anyway so update.php does not fail; runtime login
			// will report the configuration error.
			LoggerFactory::getInstance( 'WeChatLogin' )->warning(
				'WeChatLogin store is set to central, but CentralAuth is not installed; '
				. 'creating local tables instead.'
			);
			$updater->addExtensionTable( 'wechatlogin_identity', $localPath );
			$updater->addExtensionTable( 'wechatlogin_app', $localPath );
			return;
		}

		$centralType = $dbType;
		try {
			$centralType = $services->getDBLoadBalancerFactory()
				->getPrimaryDatabase( 'virtual-centralauth' )
				->getType();
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'WeChatLogin' )->warning(
				'WeChatLogin could not determine the CentralAuth database type; '
				. 'falling back to the local database type.',
				[ 'exception' => $e ]
			);
		}

		$centralPath = self::schemaPath( $centralType );
		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-centralauth',
			'addTable',
			'wechatlogin_identity',
			$centralPath,
			true,
		] );
		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-centralauth',
			'addTable',
			'wechatlogin_app',
			$centralPath,
			true,
		] );
	}

	public static function onTitleReadWhitelist( $title, $user, &$whitelisted ): void {
		if ( $title->getNamespace() === NS_SPECIAL
			&& str_starts_with( strtolower( $title->getDBkey() ), 'wechatlogin' )
		) {
			$whitelisted = true;
		}
	}

	public static function onLoginFormValidErrorMessages( array &$messages ): void {
		$messages = array_merge( $messages, [
			'wechatlogin-error-invalid-config',
			'wechatlogin-error-no-session',
			'wechatlogin-error-missing-code',
			'wechatlogin-error-denied',
			'wechatlogin-error-invalid-state',
			'wechatlogin-error-expired-state',
			'wechatlogin-error-workflow',
			'wechatlogin-error-network',
			'wechatlogin-error-invalid-response',
			'wechatlogin-error-wechat-api',
			'wechatlogin-error-unionid-required',
			'wechatlogin-error-no-account',
			'wechatlogin-error-account-not-found',
			'wechatlogin-error-account-locked',
			'wechatlogin-error-already-linked',
			'wechatlogin-error-username-taken',
			'wechatlogin-error-create-failed',
			'wechatlogin-error-username',
			'wechatlogin-error-centralauth-missing',
			'wechatlogin-error-account-conflict',
			'wechatlogin-error-in-progress',
			'wechatlogin-error-database',
		] );
	}

	public static function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
		$user = $sktemplate->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return;
		}

		$links['user-menu']['wechatlogin'] = [
			'text' => Message::newFromKey( 'wechatlogin-menu-label' )->text(),
			'href' => SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )->getLocalURL(),
		];
	}

	private static function schemaPath( string $dbType ): string {
		$base = dirname( __DIR__, 2 ) . '/sql/' . $dbType . '/wechatlogin.sql';
		if ( is_file( $base ) ) {
			return $base;
		}

		return dirname( __DIR__, 2 ) . '/sql/mysql/wechatlogin.sql';
	}

}
