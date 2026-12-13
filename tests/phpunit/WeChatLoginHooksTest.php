<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginPrimaryAuthenticationProvider;
use MediaWiki\Extension\WeChatLogin\Hooks\WeChatLoginHooks;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\Hooks\WeChatLoginHooks
 */
class WeChatLoginHooksTest extends MediaWikiUnitTestCase {

	private function makeAuthManager( bool $isNew, bool $autoCreated ): AuthManager {
		$sessionData = [
			WeChatLoginPrimaryAuthenticationProvider::SESSION_IS_NEW => $isNew,
			WeChatLoginPrimaryAuthenticationProvider::SESSION_AUTO_CREATED => $autoCreated,
		];
		$authManager = $this->createMock( AuthManager::class );
		$authManager->method( 'getAuthenticationSessionData' )->willReturnCallback(
			static function ( $key, $default = null ) use ( $sessionData ) {
				return $sessionData[$key] ?? $default;
			}
		);
		return $authManager;
	}

	private function verify(
		AuthManager $authManager,
		array $info,
		?AuthenticationResponse &$response = null
	): bool {
		$response = AuthenticationResponse::newPass( 'Alice' );
		return WeChatLoginHooks::onAuthManagerVerifyAuthentication(
			null, $response, $authManager, $info
		);
	}

	private function weChatLoginInfo(): array {
		return [
			'action' => AuthManager::ACTION_LOGIN,
			'primaryId' => WeChatLoginPrimaryAuthenticationProvider::ID,
		];
	}

	public function testVerifyAllowsAutoCreatedAccount(): void {
		// The account really was created by this login: proceed.
		$this->assertTrue( $this->verify(
			$this->makeAuthManager( true, true ), $this->weChatLoginInfo(), $response ) );
		$this->assertSame( AuthenticationResponse::PASS, $response->status );
	}

	public function testVerifyAllowsExistingLinkedAccount(): void {
		// Not a new-account login at all: nothing to check.
		$this->assertTrue( $this->verify(
			$this->makeAuthManager( false, false ), $this->weChatLoginInfo(), $response ) );
		$this->assertSame( AuthenticationResponse::PASS, $response->status );
	}

	public function testVerifyBlocksConcurrentRegistrationRace(): void {
		// Supposed to create a new account, but AuthManager found an existing
		// one with the chosen name (concurrent registration won): abort
		// instead of logging into that account.
		$this->assertFalse( $this->verify(
			$this->makeAuthManager( true, false ), $this->weChatLoginInfo(), $response ) );
		$this->assertSame( AuthenticationResponse::FAIL, $response->status );
		$this->assertSame(
			'wechatlogin-error-username-race', $response->message->getKey() );
	}

	public function testVerifyIgnoresOtherProvidersAndActions(): void {
		$race = $this->makeAuthManager( true, false );

		$this->assertTrue( $this->verify( $race, [
			'action' => AuthManager::ACTION_LOGIN,
			'primaryId' => 'SomeOtherProvider',
		], $response ) );
		$this->assertSame( AuthenticationResponse::PASS, $response->status );

		$this->assertTrue( $this->verify( $race, [
			'action' => AuthManager::ACTION_LINK,
			'primaryId' => WeChatLoginPrimaryAuthenticationProvider::ID,
		], $response ) );
		$this->assertSame( AuthenticationResponse::PASS, $response->status );

		$this->assertTrue( $this->verify( $race, [], $response ) );
	}

	public function testLoginFormValidErrorMessages(): void {
		$messages = [ 'existing-core-message' ];
		WeChatLoginHooks::onLoginFormValidErrorMessages( $messages );
		$this->assertContains( 'existing-core-message', $messages );
		$this->assertContains( 'wechatlogin-error-username-race', $messages );
		$this->assertContains( 'wechatlogin-error-already-linked', $messages );
	}

}
