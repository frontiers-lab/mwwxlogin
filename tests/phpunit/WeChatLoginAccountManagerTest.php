<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStore;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserNameUtils;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager
 */
class WeChatLoginAccountManagerTest extends MediaWikiUnitTestCase {

	private function makeManager( string $mode = 'hash', string $prefix = 'Wx' ): WeChatLoginAccountManager {
		$config = new WeChatLoginConfig( new HashConfig( [
			'WeChatLoginStore' => 'local',
			'WeChatLoginApps' => [],
			'WeChatLoginUsernameMode' => $mode,
			'WeChatLoginUsernamePrefix' => $prefix,
			'WeChatLoginUnionIdPolicy' => 'prefer',
			'WeChatLoginLanguage' => 'zh_CN',
			'WeChatLoginRedirectUri' => 'https://example.org/callback',
			'WeChatLoginStateTtl' => 600,
			'WeChatLoginHttpTimeout' => 10,
			'SecretKey' => 'test-secret',
		] ), false );

		$userNameUtils = $this->createMock( UserNameUtils::class );
		$userNameUtils->method( 'isUsable' )->willReturn( true );
		$userNameUtils->method( 'getCanonical' )
			->willReturnCallback( static function ( $name ) {
				return $name;
			} );

		return new WeChatLoginAccountManager(
			$config,
			$this->createMock( WeChatLoginStore::class ),
			$this->createMock( UserFactory::class ),
			$this->createMock( UserIdentityLookup::class ),
			$userNameUtils,
			new NullLogger()
		);
	}

	private function identity( string $openId = 'openid-1', ?string $unionId = 'union-1' ): WeChatLoginIdentity {
		return new WeChatLoginIdentity(
			'wx123',
			$openId,
			$unionId,
			'Alice'
		);
	}

	public function testHashUsernameIsDeterministic(): void {
		$manager = $this->makeManager();

		$first = $manager->generateUsername( $this->identity() );
		$second = $manager->generateUsername( $this->identity() );

		$this->assertSame( $first, $second );
		$this->assertMatchesRegularExpression( '/^Wx[0-9a-f]{24}$/', $first );
	}

	public function testHashUsernameDependsOnIdentity(): void {
		$manager = $this->makeManager();

		$first = $manager->generateUsername( $this->identity( 'openid-1', 'union-1' ) );
		$second = $manager->generateUsername( $this->identity( 'openid-2', 'union-2' ) );

		$this->assertNotSame( $first, $second );
	}

	public function testNicknameUsernameUsesSanitisedNickname(): void {
		$manager = $this->makeManager( 'nickname', '' );

		$identity = new WeChatLoginIdentity(
			'wx123',
			'openid-1',
			'union-1',
			'<b>Alice</b>'
		);
		$name = $manager->generateUsername( $identity );

		$this->assertStringStartsWith( 'Alice ', $name );
		$this->assertMatchesRegularExpression( '/^Alice [0-9a-f]{16}$/', $name );
	}

	public function testNicknameWithOnlyInvalidCharactersFallsBackToHash(): void {
		$manager = $this->makeManager( 'nickname', 'Wx' );

		$identity = new WeChatLoginIdentity(
			'wx123',
			'openid-1',
			'union-1',
			'###'
		);
		$name = $manager->generateUsername( $identity );

		$this->assertMatchesRegularExpression( '/^Wx[0-9a-f]{24}$/', $name );
	}

}
