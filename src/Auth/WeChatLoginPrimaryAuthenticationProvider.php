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
	public const SESSION_IS_NEW = 'WeChatLogin:isNew';
	public const SESSION_AUTO_CREATED = 'WeChatLogin:autoCreated';
	private const SESSION_RETURN_TO = 'WeChatLogin:returnTo';
	private const SESSION_USERNAME_STAGE = 'WeChatLogin:usernameStage';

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
			$webRequest = $this->manager->getRequest();
			$state = $this->stateManager->create( $webRequest, [
				'app' => $appKey,
				'mode' => 'login',
				'returnTo' => (string)( $request->returnToUrl ?? '' ),
				'returnToTitle' => (string)$webRequest->getText( 'returnto', '' ),
				'returnToQuery' => (string)$webRequest->getText( 'returntoquery', '' ),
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
			// The OAuth callback was consumed in the first continuation step.
			// A second step without a callback is only valid while the user is
			// choosing a username for a new account.
			return $this->continueUsernameSelection( $reqs );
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

		if ( $this->weChatConfig->getUsernameMode() === WeChatLoginConfig::USERNAME_MANUAL ) {
			return $this->beginUsernameSelection( $identity, $pending );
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

	/**
	 * First step of manual username selection: remember the identity and ask
	 * the login page to render a username form.
	 */
	private function beginUsernameSelection( WeChatLoginIdentity $identity, array $pending ): AuthenticationResponse {
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY, $this->identityData( $identity ) );
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY_ID, 0 );
		$this->manager->setAuthenticationSessionData( self::SESSION_EXPECTED_USER, '' );
		$this->manager->setAuthenticationSessionData( self::SESSION_IS_NEW, true );
		$this->manager->setAuthenticationSessionData(
			self::SESSION_RETURN_TO,
			(string)( $pending['returnTo'] ?? '' )
		);
		$this->manager->setAuthenticationSessionData( self::SESSION_USERNAME_STAGE, true );

		$this->logIdentity( 'WeChat login requires a username', $identity );

		return $this->usernameForm(
			$this->accounts->suggestUsername( $identity ),
			new Message( 'wechatlogin-username-prompt' ),
			'warning'
		);
	}

	/**
	 * Second step: validate the chosen username and finish the login.
	 */
	private function continueUsernameSelection( array $reqs ): AuthenticationResponse {
		if ( $this->weChatConfig->isCentralStore() && !$this->weChatConfig->isCentralAuthLoaded() ) {
			return $this->fail( 'wechatlogin-error-centralauth-missing' );
		}

		if ( !$this->manager->getAuthenticationSessionData( self::SESSION_USERNAME_STAGE, false ) ) {
			return $this->fail( 'wechatlogin-error-workflow' );
		}

		$identity = $this->identityFromSession();
		if ( $identity === null ) {
			return $this->fail( 'wechatlogin-error-workflow' );
		}

		// The identity may have been linked by another tab while the form was
		// open. Log into the existing account instead of creating a second one.
		$record = $this->store->findIdentity( $identity->appId, $identity->openId, $identity->unionId );
		if ( $record !== null && $record->isLinked() ) {
			$account = $this->accounts->findAccount( $record );
			if ( !$account->isOK() ) {
				$this->logIdentity( 'WeChat login rejected', $identity, [
					'reason' => WeChatLoginStatus::message( $account )->getKey(),
				] );
				return AuthenticationResponse::newFail( WeChatLoginStatus::message( $account ) );
			}

			$username = (string)$account->getValue();
			$this->storePendingLogin( $identity, $record->identityId, $username, false, [] );
			$this->clearUsernameStage();
			$this->logIdentity( 'WeChat login accepted', $identity, [
				'user' => $username,
				'new' => false,
			] );
			return AuthenticationResponse::newPass( $username );
		}

		$request = null;
		foreach ( $reqs as $req ) {
			if ( $req instanceof WeChatLoginUsernameRequest ) {
				$request = $req;
				break;
			}
		}
		if ( $request === null ) {
			return $this->fail( 'wechatlogin-error-workflow' );
		}

		$raw = is_string( $request->username ) ? trim( $request->username ) : '';
		$prepared = $this->accounts->prepareNewAccountWithUsername( $identity, $raw );
		if ( !$prepared->isOK() ) {
			$key = WeChatLoginStatus::message( $prepared )->getKey();
			if ( in_array( $key, [
				'wechatlogin-error-username-invalid',
				'wechatlogin-error-username-taken-manual',
			], true ) ) {
				// Recoverable: keep the user on the form with their input.
				return $this->usernameForm( $raw, WeChatLoginStatus::message( $prepared ), 'warning' );
			}

			$this->logIdentity( 'WeChat account creation failed', $identity, [ 'reason' => $key ] );
			return AuthenticationResponse::newFail( WeChatLoginStatus::message( $prepared ) );
		}

		$value = $prepared->getValue();
		if ( !is_array( $value ) || !isset( $value['username'], $value['identityId'] ) ) {
			return $this->fail( 'wechatlogin-error-database' );
		}
		$username = (string)$value['username'];
		$identityId = (int)$value['identityId'];
		$isNew = (bool)( $value['isNew'] ?? true );

		$this->storePendingLogin( $identity, $identityId, $username, $isNew, [] );
		$this->clearUsernameStage();
		$this->logIdentity( 'WeChat login accepted', $identity, [
			'user' => $username,
			'new' => $isNew,
		] );

		return AuthenticationResponse::newPass( $username );
	}

	private function usernameForm( string $prefill, Message $message, string $type ): AuthenticationResponse {
		return AuthenticationResponse::newUI(
			[ new WeChatLoginUsernameRequest( $prefill ) ],
			$message,
			$type
		);
	}

	private function identityData( WeChatLoginIdentity $identity ): array {
		return [
			'appId' => $identity->appId,
			'openId' => $identity->openId,
			'unionId' => $identity->unionId,
			'nickname' => $identity->nickname,
			'avatarUrl' => $identity->avatarUrl,
			'language' => $identity->language,
		];
	}

	private function identityFromSession(): ?WeChatLoginIdentity {
		$data = $this->manager->getAuthenticationSessionData( self::SESSION_IDENTITY );
		if ( !is_array( $data ) || empty( $data['appId'] ) || empty( $data['openId'] ) ) {
			return null;
		}

		$unionId = isset( $data['unionId'] ) && $data['unionId'] !== ''
			? (string)$data['unionId']
			: null;

		return new WeChatLoginIdentity(
			(string)$data['appId'],
			(string)$data['openId'],
			$unionId,
			(string)( $data['nickname'] ?? '' ),
			(string)( $data['avatarUrl'] ?? '' ),
			(string)( $data['language'] ?? 'zh_CN' )
		);
	}

	private function clearUsernameStage(): void {
		$this->manager->removeAuthenticationSessionData( self::SESSION_USERNAME_STAGE );
	}

	private function storePendingLogin(
		WeChatLoginIdentity $identity,
		int $identityId,
		string $username,
		bool $isNew,
		array $pending
	): void {
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY, $this->identityData( $identity ) );
		$this->manager->setAuthenticationSessionData( self::SESSION_IDENTITY_ID, $identityId );
		$this->manager->setAuthenticationSessionData( self::SESSION_EXPECTED_USER, $username );
		$this->manager->setAuthenticationSessionData( self::SESSION_IS_NEW, $isNew );

		$returnTo = (string)( $pending['returnTo']
			?? $this->manager->getAuthenticationSessionData( self::SESSION_RETURN_TO, '' ) );
		$this->manager->setAuthenticationSessionData( self::SESSION_RETURN_TO, $returnTo );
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
		$this->manager->removeAuthenticationSessionData( self::SESSION_USERNAME_STAGE );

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

	/**
	 * Whether this login was supposed to create a new account, but the account
	 * AuthManager found already existed.
	 *
	 * Used by the AuthManagerVerifyAuthentication hook as a last line of
	 * defence against a concurrent account using the name the user just chose:
	 * without this check AuthManager would silently log the WeChat user into
	 * that other account.
	 */
	public static function isUnexpectedExistingAccount( AuthManager $authManager ): bool {
		return (bool)$authManager->getAuthenticationSessionData( self::SESSION_IS_NEW, false )
			&& !(bool)$authManager->getAuthenticationSessionData( self::SESSION_AUTO_CREATED, false );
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
