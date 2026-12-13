<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginPrimaryAuthenticationProvider;
use MediaWikiUnitTestCase;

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

}
