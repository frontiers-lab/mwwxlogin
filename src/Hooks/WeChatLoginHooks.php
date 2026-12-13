<?php
/**
 * Hook handlers: login form styling, schema updates, read whitelist and the
 * personal-tools link to the manage page.
 *
 * These are static handlers registered in extension.json, so there is no
 * constructor to inject services (config, logger) into; they fetch the
 * config service / logger the same way onLoadExtensionSchemaUpdates always
 * has. Migrating to HookHandlers would let extension.json inject both, but
 * that registration change is outside this file.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Hooks;

use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatBeginAuthenticationRequest;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginPrimaryAuthenticationProvider;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginUsernameRequest;
use MediaWiki\Html\Html;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserIdentity;

class WeChatLoginHooks {

	public static function onAuthChangeFormFields(
		array $requests,
		array $fieldInfo,
		array &$formDescriptor,
		$action
	): void {
		if ( $action === AuthManager::ACTION_LOGIN_CONTINUE ) {
			foreach ( $requests as $request ) {
				if ( !$request instanceof WeChatLoginUsernameRequest ) {
					continue;
				}
				if ( isset( $formDescriptor['username'] ) ) {
					// This hook runs after LoginSignupSpecialPage merged the
					// default login fields, so assign directly: the default
					// field otherwise keeps the core label/placeholder.
					unset(
						$formDescriptor['username']['label'],
						$formDescriptor['username']['label-raw']
					);
					$formDescriptor['username']['label-message'] = 'wechatlogin-username-label';
					$formDescriptor['username']['placeholder-message'] = 'wechatlogin-username-placeholder';
					$formDescriptor['username']['help-message'] = 'wechatlogin-username-help';
					$formDescriptor['username']['autofocus'] = true;
					$formDescriptor['username']['maxlength'] = 235;
					$formDescriptor['username']['cssclass'] = 'mw-wechatlogin-username';
				}
				break;
			}
			return;
		}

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

	/**
	 * Last line of defence for manual username selection.
	 *
	 * If this login was supposed to create a new account but AuthManager found
	 * an existing account with the chosen name (a concurrent registration won
	 * the race), abort before the session is switched to that account.
	 */
	public static function onAuthManagerVerifyAuthentication(
		?UserIdentity $user,
		AuthenticationResponse &$response,
		AuthManager $authManager,
		array $info
	): bool {
		if ( ( $info['action'] ?? '' ) !== AuthManager::ACTION_LOGIN
			|| ( $info['primaryId'] ?? '' ) !== WeChatLoginPrimaryAuthenticationProvider::ID
		) {
			return true;
		}

		if ( !WeChatLoginPrimaryAuthenticationProvider::isUnexpectedExistingAccount( $authManager ) ) {
			return true;
		}

		LoggerFactory::getInstance( 'WeChatLogin' )->warning(
			'WeChatLogin: chosen username was taken between validation and account creation'
		);
		$response = AuthenticationResponse::newFail(
			Message::newFromKey( 'wechatlogin-error-username-race' )
		);
		return false;
	}

	public static function onBeforePageDisplay( $out, $skin ): void {
		$title = $out->getTitle();
		if ( $title === null || $title->getNamespace() !== NS_SPECIAL ) {
			return;
		}

		$name = strtolower( $title->getDBkey() );
		foreach ( [ 'userlogin', 'createaccount', 'centrallogin', 'wechatlogin' ] as $special ) {
			if ( $name === $special || str_starts_with( $name, $special . '/' ) ) {
				$out->addModuleStyles( 'ext.wechatlogin.styles' );
				break;
			}
		}

		// Special:WeChatLogin redirects here with this flag when AuthManager
		// asks for a RESTART, so the bounce back to the login form carries
		// an explanation instead of looking like nothing happened. The flag
		// only ever shows this fixed notice text.
		if ( $name === 'userlogin'
			&& $out->getRequest()->getText( 'wechatlogin-notice', '' ) === 'restart'
		) {
			$out->prependHTML( Html::rawElement(
				'div',
				[ 'class' => 'warningbox mw-wechatlogin-notice', 'role' => 'status' ],
				Message::newFromKey( 'wechatlogin-error-restart' )->parse()
			) );
		}
	}

	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$services = MediaWikiServices::getInstance();
		/** @var \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig $config */
		$config = $services->get( 'WeChatLogin.Config' );

		$dbType = $updater->getDB()->getType();
		// Throws on an unknown database type instead of silently feeding
		// MySQL SQL to another backend.
		$localPath = self::schemaPath( $dbType );

		if ( !$config->isCentralStore() ) {
			self::addLocalTables( $updater, $localPath );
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
			self::addLocalTables( $updater, $localPath );
			return;
		}

		try {
			$centralType = $services->getDBLoadBalancerFactory()
				->getPrimaryDatabase( 'virtual-centralauth' )
				->getType();
			$centralPath = self::schemaPath( $centralType );
		} catch ( \Throwable $e ) {
			// Never guess the central database type: applying the local
			// backend's SQL to a different central backend would fail or,
			// worse, half-apply. Skip and let the administrator fix the
			// connection, then re-run update.php.
			LoggerFactory::getInstance( 'WeChatLogin' )->warning(
				'WeChatLogin could not determine the CentralAuth database type; '
				. 'skipping central schema updates instead of guessing.',
				[ 'exceptionClass' => get_class( $e ) ]
			);
			return;
		}

		// One registration per table on purpose: the updater checks each
		// table's existence separately, so a partially-created schema (one
		// table dropped or a previous run interrupted) is repaired. The SQL
		// file itself is idempotent (CREATE TABLE IF NOT EXISTS).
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

	private static function addLocalTables(
		DatabaseUpdater $updater,
		string $path
	): void {
		// See the central branch: per-table registration repairs partial
		// schemas, and re-running the file is harmless.
		$updater->addExtensionTable( 'wechatlogin_identity', $path );
		$updater->addExtensionTable( 'wechatlogin_app', $path );
	}

	public static function onTitleReadWhitelist( $title, $user, &$whitelisted ): void {
		if ( $title->getNamespace() !== NS_SPECIAL ) {
			return;
		}
		// Exact page (and its subpages) only: a prefix match would also
		// whitelist unrelated special pages that merely start with the same
		// letters. The handlers themselves still check login, block and
		// read rights before showing or changing anything.
		$name = strtolower( $title->getDBkey() );
		if ( $name === 'wechatlogin' || str_starts_with( $name, 'wechatlogin/' ) ) {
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
			'wechatlogin-error-wechat-config',
			'wechatlogin-error-unionid-required',
			'wechatlogin-error-no-account',
			'wechatlogin-error-account-not-found',
			'wechatlogin-error-account-locked',
			'wechatlogin-error-already-linked',
			'wechatlogin-error-username-taken',
			'wechatlogin-error-username-taken-manual',
			'wechatlogin-error-username-invalid',
			'wechatlogin-error-username-empty',
			'wechatlogin-error-username-race',
			'wechatlogin-error-create-failed',
			'wechatlogin-error-attach-failed',
			'wechatlogin-error-centralauth-missing',
			'wechatlogin-error-account-conflict',
			'wechatlogin-error-account-merge-required',
			'wechatlogin-error-in-progress',
			'wechatlogin-error-database',
			'wechatlogin-error-blocked',
			'wechatlogin-error-restart',
		] );
	}

	public static function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
		$user = $sktemplate->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return;
		}

		// Hide the entry when it could only lead to an error page: no app
		// configured, or linking disabled. The config service is fetched
		// directly because this is a static handler (see file header).
		try {
			/** @var \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig $config */
			$config = MediaWikiServices::getInstance()->get( 'WeChatLogin.Config' );
		} catch ( \Throwable $e ) {
			LoggerFactory::getInstance( 'WeChatLogin' )->warning(
				'WeChatLogin could not load its config for the personal menu; '
				. 'hiding the menu entry.',
				[ 'exceptionClass' => get_class( $e ) ]
			);
			return;
		}
		if ( $config->getApps() === [] || !$config->allowLink() ) {
			return;
		}

		$links['user-menu']['wechatlogin'] = [
			'text' => Message::newFromKey( 'wechatlogin-menu-label' )->text(),
			'href' => SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )->getLocalURL(),
		];
	}

	/**
	 * Schema file for a database type. Unknown types are an explicit error:
	 * silently substituting the MySQL file would feed wrong SQL to another
	 * backend during update.php.
	 */
	private static function schemaPath( string $dbType ): string {
		$path = dirname( __DIR__, 2 ) . '/sql/' . $dbType . '/wechatlogin.sql';
		if ( !is_file( $path ) ) {
			throw new \InvalidArgumentException(
				"WeChatLogin has no schema file for database type '$dbType' "
				. "(looked for $path). Supported types are mysql, postgres "
				. 'and sqlite.'
			);
		}
		return $path;
	}

}
