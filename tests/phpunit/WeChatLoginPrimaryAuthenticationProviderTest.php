<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Config\Config;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginPrimaryAuthenticationProvider;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginUsernameRequest;
use MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStore;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Request\WebRequest;
use MediaWiki\User\UserNameUtils;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use StatusValue;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginPrimaryAuthenticationProvider
 */
class WeChatLoginPrimaryAuthenticationProviderTest extends MediaWikiUnitTestCase {

	private function managerWithSessionData( array $values ): AuthManager {
		$manager = $this->createMock( AuthManager::class );
		$manager->method( 'getAuthenticationSessionData' )
			->willReturnCallback( static function ( $key, $default = null ) use ( $values ) {
				return array_key_exists( $key, $values ) ? $values[$key] : $default;
			} );
		return $manager;
	}

	private function usernameStageProvider( AuthManager $authManager ): WeChatLoginPrimaryAuthenticationProvider {
		$config = $this->createMock( WeChatLoginConfig::class );
		$config->method( 'isCentralStore' )->willReturn( false );

		$client = $this->createMock( WeChatLoginClient::class );

		$store = $this->createMock( WeChatLoginStore::class );
		$store->method( 'findIdentity' )->willReturn( null );

		$accounts = $this->createMock( WeChatLoginAccountManager::class );
		$accounts->method( 'prepareNewAccountWithUsername' )
			->willReturn( StatusValue::newFatal( 'wechatlogin-error-username-invalid' ) );

		$stateManager = $this->createMock( WeChatLoginStateManager::class );
		$stateManager->method( 'takeCallback' )->willReturn( null );

		$provider = new WeChatLoginPrimaryAuthenticationProvider(
			$config,
			$client,
			$store,
			$accounts,
			$stateManager
		);
		$provider->init(
			new NullLogger(),
			$authManager,
			$this->createMock( HookContainer::class ),
			$this->createMock( Config::class ),
			$this->createMock( UserNameUtils::class )
		);
		return $provider;
	}

	public function testUnexpectedExistingAccountForNewLogin(): void {
		$manager = $this->managerWithSessionData( [
			WeChatLoginPrimaryAuthenticationProvider::SESSION_IS_NEW => true,
		] );
		$this->assertTrue(
			WeChatLoginPrimaryAuthenticationProvider::isUnexpectedExistingAccount( $manager )
		);
	}

	public function testAutoCreatedAccountIsExpected(): void {
		$manager = $this->managerWithSessionData( [
			WeChatLoginPrimaryAuthenticationProvider::SESSION_IS_NEW => true,
			WeChatLoginPrimaryAuthenticationProvider::SESSION_AUTO_CREATED => true,
		] );
		$this->assertFalse(
			WeChatLoginPrimaryAuthenticationProvider::isUnexpectedExistingAccount( $manager )
		);
	}

	public function testExistingAccountLoginIsNotChecked(): void {
		$manager = $this->managerWithSessionData( [
			WeChatLoginPrimaryAuthenticationProvider::SESSION_IS_NEW => false,
		] );
		$this->assertFalse(
			WeChatLoginPrimaryAuthenticationProvider::isUnexpectedExistingAccount( $manager )
		);
	}

	public function testInvalidUsernameKeepsTheStageForAnotherAttempt(): void {
		$authManager = $this->createMock( AuthManager::class );
		$authManager->method( 'getRequest' )->willReturn( $this->createMock( WebRequest::class ) );
		$authManager->method( 'getAuthenticationSessionData' )
			->willReturnCallback( static function ( $key, $default = null ) {
				if ( $key === WeChatLoginPrimaryAuthenticationProvider::SESSION_IS_NEW ) {
					return true;
				}
				if ( $key === 'WeChatLogin:usernameStage' ) {
					return true;
				}
				if ( $key === 'WeChatLogin:identity' ) {
					return [
						'appId' => 'wx1',
						'openId' => 'openid-1',
						'unionId' => null,
						'nickname' => '',
						'avatarUrl' => '',
						'language' => 'zh_CN',
					];
				}
				return $default;
			} );
		// The marker must survive recoverable UI responses; only a terminal
		// PASS/FAIL (or postAuthentication) may remove it.
		$authManager->expects( $this->never() )->method( 'removeAuthenticationSessionData' );

		$provider = $this->usernameStageProvider( $authManager );

		$first = new WeChatLoginUsernameRequest();
		$first->username = 'bad name';
		$firstResponse = $provider->continuePrimaryAuthentication( [ $first ] );
		$this->assertSame( AuthenticationResponse::UI, $firstResponse->status );

		$second = new WeChatLoginUsernameRequest();
		$second->username = 'still bad';
		$secondResponse = $provider->continuePrimaryAuthentication( [ $second ] );
		$this->assertSame( AuthenticationResponse::UI, $secondResponse->status );
	}

}
