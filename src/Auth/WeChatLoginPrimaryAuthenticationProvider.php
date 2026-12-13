<?php
/**
 * AuthManager primary provider for WeChat.
 *
 * Login is a two-step redirect flow:
 *   1. beginPrimaryAuthentication() stores state and redirects to WeChat.
 *   2. Special:WeChatLogin/callback stores the returned code and calls
 *      AuthManager::continueAuthentication(), which lands here.
 *
 * The provider never handles a username/password form; it only reacts to its
 * own button request, so it can coexist with local passwords and CentralAuth.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Auth;

use MediaWiki\Auth\AbstractPrimaryAuthenticationProvider;
use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStatus;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStore;
use MediaWiki\Message\Message;
use MediaWiki\User\User;
use StatusValue;
use Wikimedia\Rdbms\IDBAccessObject;

class WeChatLoginPrimaryAuthenticationProvider extends AbstractPrimaryAuthenticationProvider {

	public const ID = 'WeChatLoginPrimaryAuthenticationProvider';

	private const SESSION_IDENTITY = 'WeChatLogin:identity';
	private const SESSION_IDENTITY_ID = 'WeChatLogin:identityId';
	private const SESSION_EXPECTED_USER = 'WeChatLogin:expectedUser';
	private const SESSION_IS_NEW = 'WeChatLogin:isNew';
	private const SESSION_AUTO_CREATED = 'WeChatLogin:autoCreated';
	private const SESSION_RETURN_TO = 'WeChatLogin:returnTo';

	private WeChatLoginConfig $weChatConfig;
	private WeChatLoginClient $client;
	private WeChatLoginStore $store;
	private WeChatLoginAccountManager $accounts;
	private WeChatLoginStateManager $stateManager;

	public function __construct(
		WeChatLoginConfig $weChatConfig,
		WeChatLoginClient $client,
		WeChatLoginStore $store,
		WeChatLoginAccountManager $accounts,
		WeChatLoginStateManager $stateManager
	) {
		$this->weChatConfig = $weChatConfig;
		$this->client = $client;
		$this->store = $store;
		$this->accounts = $accounts;
		$this->stateManager = $stateManager;
	}

	public function getUniqueId() {
		return self::ID;
	}

	/**
	 * One button per configured WeChat app.
	 */
	public function getAuthenticationRequests( $action, array $options ) {
		if ( $action !== AuthManager::ACTION_LOGIN ) {
			return [];
		}

		$requests = [];
		foreach ( $this->weChatConfig->getApps() as $app ) {
			$labelKey = $this->weChatConfig->getAppLabelKey( $app );
			$requests[] = new WeChatBeginAuthenticationRequest(
				$app['key'],
				new Message( $labelKey ),
				new Message( 'wechatlogin-button-help' )
			);
		}
		return $requests;
	}

	public function beginPrimaryAuthentication( array $reqs ) {
		$request = null;
		foreach ( $reqs as $req ) {
			if ( $req instanceof WeChatBeginAuthenticationRequest ) {
				$request = $req;
				break;
			}
		}
		if ( $request === null ) {
			return AuthenticationResponse::newAbstain();
		}

		if ( $this->weChatConfig->isCentralStore() && !$this->weChatConfig->isCentralAuthLoaded() ) {
			return $this->fail( 'wechatlogin-error-centralauth-missing' );
		}

		$appKey = $request->getAppKey();
		$app = $this->weChatConfig->getApp( $appKey );
		if ( $app === null ) {
			return $this->fail( 'wechatlogin-error-invalid-config' );
		}

		try {
			$state = $this->stateManager->create( $this->manager->getRequest(), [
				'app' => $appKey,
				'mode' => 'login',
				'returnTo' => (string)( $request->returnToUrl ?? '' ),
				'user' => 0,
			] );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not create OAuth state', [
				'exception' => $e,
			] );
			return $this->fail( 'wechatlogin-error-no-session' );
		}

		try {
			$url = $this->client->getAuthorizeUrl( $appKey, $state );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not build authorize URL', [
				'appid' => $app['appid'],
				'exception' => $e,
			] );
			return $this->fail( 'wechatlogin-error-invalid-config' );
		}

		return AuthenticationResponse::newRedirect(
			[ new WeChatContinueAuthenticationRequest() ],
			$url
		);
	}

	public function continuePrimaryAuthentication( array $reqs ) {
		try {
			return $this->doContinueAuthentication( $reqs );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: login continuation failed', [
				'exception' => $e,
			] );
			return $this->fail( 'wechatlogin-error-database' );
		}
	}

	private function doContinueAuthentication( array $reqs ): AuthenticationResponse {
		if ( $this->weChatConfig->isCentralStore() && !$this->weChatConfig->isCentralAuthLoaded() ) {
			return $this->fail( 'wechatlogin-error-centralauth-missing' );
		}

		$request = $this->manager->getRequest();
		$callback = $this->stateManager->takeCallback( $request );
		if ( $callback === null ) {
			return $this->fail( 'wechatlogin-error-workflow' );
		}

		$state = (string)( $callback['state'] ?? '' );
		$pending = $this->stateManager->consume( $request, $state );
		if ( $pending === null || ( $pending['mode'] ?? '' ) !== 'login' ) {
			return $this->fail( 'wechatlogin-error-invalid-state' );
		}

		$appKey = (string)( $pending['app'] ?? '' );
		$app = $this->weChatConfig->getApp( $appKey );
		if ( $app === null ) {
			return $this->fail( 'wechatlogin-error-invalid-config' );
		}

		$error = (string)( $callback['error'] ?? '' );
		$code = (string)( $callback['code'] ?? '' );
		if ( $code === '' ) {
			return $this->fail(
				$error !== '' ? 'wechatlogin-error-denied' : 'wechatlogin-error-missing-code'
			);
		}
		if ( strlen( $code ) > 512 ) {
			return $this->fail( 'wechatlogin-error-invalid-response' );
		}

		$result = $this->client->exchangeCode( $appKey, $code );
		if ( !$result->isOK() ) {
			return AuthenticationResponse::newFail( WeChatLoginStatus::message( $result ) );
		}

		$identity = $result->getValue();
		if ( !$identity instanceof WeChatLoginIdentity ) {
			return $this->fail( 'wechatlogin-error-invalid-response' );
		}

		$record = $this->store->findIdentity( $identity->appId, $identity->openId, $identity->unionId );
		if ( $record !== null && $record->isLinked() ) {
			$account = $this->accounts->findAccount( $record );
			if ( !$account->isOK() ) {
				$this->logIdentity( 'WeChat login rejected', $identity, [
					'reason' => WeChatLoginStatus::message( $account )->getKey(),
				] );
				return AuthenticationResponse::newFail( WeChatLoginStatus::message( $account ) );
			}

			$remember = $this->store->rememberApp( $record->identityId, $identity );
			if ( !$remember->isOK() ) {
				$rememberKey = WeChatLoginStatus::message( $remember )->getKey();
				if ( $rememberKey === 'wechatlogin-error-already-linked' ) {
					// The openid is attached to a different identity. That is a
					// data conflict, not a transient write failure.
					return AuthenticationResponse::newFail(
						WeChatLoginStatus::message( $remember )
					);
				}
				// The mapping already exists; failing to refresh the nickname
				// or app row must not block an otherwise valid login.
				$this->logger->warning( 'WeChatLogin: could not refresh app mapping', [
					'identityId' => $record->identityId,
					'reason' => $rememberKey,
				] );
			}

			$username = (string)$account->getValue();
			$this->storePendingLogin( $identity, $record->identityId, $username, false, $pending );
			$this->logIdentity( 'WeChat login accepted', $identity, [
				'user' => $username,
				'new' => false,
			] );
			return AuthenticationResponse::newPass( $username );
		}

		if ( !$this->weChatConfig->autoCreate() ) {
			$this->logIdentity( 'WeChat login rejected: no linked account', $identity );
			return $this->fail( 'wechatlogin-error-no-account' );
		}

		$prepared = $this->accounts->prepareNewAccount( $identity );
		if ( !$prepared->isOK() ) {
			$this->logIdentity( 'WeChat account creation failed', $identity, [
				'reason' => WeChatLoginStatus::message( $prepared )->getKey(),
			] );
			return AuthenticationResponse::newFail( WeChatLoginStatus::message( $prepared ) );
		}

		$value = $prepared->getValue();
		if ( !is_array( $value ) || !isset( $value['username'], $value['identityId'] ) ) {
			return $this->fail( 'wechatlogin-error-database' );
		}
		$username = (string)$value['username'];
		$identityId = (int)$value['identityId'];
		$isNew = (bool)( $value['isNew'] ?? true );

		$this->storePendingLogin( $identity, $identityId, $username, $isNew, $pending );
		$this->logIdentity( 'WeChat login accepted', $identity, [
			'user' => $username,
			'new' => $isNew,
		] );

		return AuthenticationResponse::newPass( $username );
	}

	private function storePendingLogin(
		WeChatLoginIdentity $identity,
		int $identityId,
		string $username,
		bool $isNew,
		array $pending
	): void {
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY, [
			'appId' => $identity->appId,
			'openId' => $identity->openId,
			'unionId' => $identity->unionId,
			'nickname' => $identity->nickname,
			'avatarUrl' => $identity->avatarUrl,
			'language' => $identity->language,
		] );
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY_ID, $identityId );
		$this->manager->setAuthenticationSessionData( self::SESSION_EXPECTED_USER, $username );
		$this->manager->setAuthenticationSessionData( self::SESSION_IS_NEW, $isNew );
		$this->manager->setAuthenticationSessionData( self::SESSION_RETURN_TO, (string)( $pending['returnTo'] ?? '' ) );
	}

	public function postAuthentication( $user, AuthenticationResponse $response ) {
		$identityId = (int)$this->manager->getAuthenticationSessionData( self::SESSION_IDENTITY_ID, 0 );
		$identity = $this->manager->getAuthenticationSessionData( self::SESSION_IDENTITY );
		$expected = (string)$this->manager->getAuthenticationSessionData( self::SESSION_EXPECTED_USER, '' );

		$ourPass = $response->status === AuthenticationResponse::PASS
			&& $user instanceof User
			&& $user->isRegistered()
			&& !$user->isTemp()
			&& $expected !== ''
			&& $user->getName() === $expected;

		if ( $ourPass ) {
			$autoCreated = (bool)$this->manager->getAuthenticationSessionData( self::SESSION_AUTO_CREATED, false );
			if ( $identityId > 0 && is_array( $identity ) ) {
				$attach = $this->accounts->attachCreatedUser( $user, $identityId, $autoCreated );
				if ( !$attach->isOK() ) {
					$this->logger->error( 'WeChatLogin: could not attach identity to user', [
						'user' => $user->getName(),
						'identityId' => $identityId,
						'reason' => WeChatLoginStatus::message( $attach )->getKey(),
					] );
				}

				if ( $this->weChatConfig->useNicknameAsRealName()
					&& $user->getRealName() === ''
					&& !empty( $identity['nickname'] )
				) {
					try {
						$user->setRealName( (string)$identity['nickname'] );
						$user->saveSettings();
					} catch ( \Throwable $e ) {
						$this->logger->warning( 'WeChatLogin: could not save real name', [
							'user' => $user->getName(),
							'exception' => $e,
						] );
					}
				}
			}

			if ( $this->weChatConfig->isCentralStore() ) {
				$this->accounts->ensureLocalAttached( $user );
			}
		} elseif ( $identityId > 0 ) {
			// The login failed after the identity was reserved.
			$this->store->deleteReservation( $identityId );
		}

		$this->manager->removeAuthenticationSessionData( self::SESSION_IDENTITY );
		$this->manager->removeAuthenticationSessionData( self::SESSION_IDENTITY_ID );
		$this->manager->removeAuthenticationSessionData( self::SESSION_EXPECTED_USER );
		$this->manager->removeAuthenticationSessionData( self::SESSION_IS_NEW );
		$this->manager->removeAuthenticationSessionData( self::SESSION_AUTO_CREATED );
		$this->manager->removeAuthenticationSessionData( self::SESSION_RETURN_TO );

		if ( !$ourPass ) {
			try {
				$this->stateManager->clearCallback( $this->manager->getRequest() );
			} catch ( \Throwable $e ) {
				$this->logger->warning( 'WeChatLogin: could not clear callback state', [
					'exception' => $e,
				] );
			}
		}
	}

	public function autoCreatedAccount( $user, $source ): void {
		if ( !$user instanceof User || !$user->isRegistered() || $user->isTemp() ) {
			return;
		}
		if ( $source !== self::ID && $source !== static::class ) {
			return;
		}

		$identityId = (int)$this->manager->getAuthenticationSessionData( self::SESSION_IDENTITY_ID, 0 );
		$expected = (string)$this->manager->getAuthenticationSessionData( self::SESSION_EXPECTED_USER, '' );
		if ( $identityId <= 0 || $expected === '' || $expected !== $user->getName() ) {
			return;
		}

		// Remember that this local account was actually auto-created by this
		// login attempt. postAuthentication may then safely create/attach the
		// CentralAuth global account; it must not do that for a pre-existing
		// local account.
		$this->manager->setAuthenticationSessionData( self::SESSION_AUTO_CREATED, true );

		$attach = $this->accounts->attachCreatedUser( $user, $identityId, true );
		if ( !$attach->isOK() ) {
			$this->logger->error( 'WeChatLogin: could not attach newly created user', [
				'user' => $user->getName(),
				'identityId' => $identityId,
				'reason' => WeChatLoginStatus::message( $attach )->getKey(),
			] );
		}

		$identity = $this->manager->getAuthenticationSessionData( self::SESSION_IDENTITY );
		if ( $this->weChatConfig->useNicknameAsRealName()
			&& is_array( $identity )
			&& $user->getRealName() === ''
			&& !empty( $identity['nickname'] )
		) {
			try {
				$user->setRealName( (string)$identity['nickname'] );
				$user->saveSettings();
			} catch ( \Throwable $e ) {
				$this->logger->warning( 'WeChatLogin: could not save real name', [
					'user' => $user->getName(),
					'exception' => $e,
				] );
			}
		}
	}

	public function testUserExists( $username, $flags = IDBAccessObject::READ_NORMAL ) {
		return false;
	}

	public function testUserCanAuthenticate( $username ) {
		return false;
	}

	public function providerNormalizeUsername( $username ) {
		return null;
	}

	public function providerAllowsAuthenticationDataChange(
		AuthenticationRequest $req,
		$checkData = true
	) {
		return StatusValue::newGood( 'ignored' );
	}

	public function providerChangeAuthenticationData( AuthenticationRequest $req ) {
	}

	public function accountCreationType() {
		return self::TYPE_NONE;
	}

	public function beginPrimaryAccountCreation( $user, $creator, array $reqs ) {
		return AuthenticationResponse::newAbstain();
	}

	public function continuePrimaryAccountCreation( $user, $creator, array $reqs ) {
		return AuthenticationResponse::newAbstain();
	}

	public function beginPrimaryAccountLink( $user, array $reqs ) {
		return AuthenticationResponse::newAbstain();
	}

	public function continuePrimaryAccountLink( $user, array $reqs ) {
		return AuthenticationResponse::newAbstain();
	}

	private function fail( string $key, array $params = [] ): AuthenticationResponse {
		return AuthenticationResponse::newFail( new Message( $key, $params ) );
	}

	private function logIdentity( string $event, WeChatLoginIdentity $identity, array $extra = [] ): void {
		$this->logger->info( $event, $extra + [
			'appid' => $identity->appId,
			'fingerprint' => $identity->getLogFingerprint(),
		] );
	}

}
