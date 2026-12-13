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
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserNameUtils;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use StatusValue;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager
 */
class WeChatLoginAccountManagerTest extends MediaWikiUnitTestCase {

	private function makeManager(
		string $mode = 'hash',
		string $prefix = 'Wx',
		?UserNameUtils $userNameUtils = null,
		?WeChatLoginStore $store = null,
		?UserIdentityLookup $userIdentityLookup = null
	): WeChatLoginAccountManager {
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

		if ( $userNameUtils === null ) {
			$userNameUtils = $this->createMock( UserNameUtils::class );
			$userNameUtils->method( 'isUsable' )->willReturn( true );
			$userNameUtils->method( 'isCreatable' )->willReturn( true );
			$userNameUtils->method( 'getCanonical' )
				->willReturnCallback( static function ( $name ) {
					return $name;
				} );
		}

		return new WeChatLoginAccountManager(
			$config,
			$store ?? $this->createMock( WeChatLoginStore::class ),
			$this->createMock( UserFactory::class ),
			$userIdentityLookup ?? $this->createMock( UserIdentityLookup::class ),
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

	private function errorKey( StatusValue $status ): string {
		return $status->getMessages()[0]->getKey();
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

	public function testSuggestUsernameSanitisesNickname(): void {
		$manager = $this->makeManager( 'manual' );

		$identity = new WeChatLoginIdentity( 'wx123', 'openid-1', 'union-1', '<b>Alice</b>' );
		$this->assertSame( 'Alice', $manager->suggestUsername( $identity ) );
	}

	public function testSuggestUsernameRejectsInvalidNickname(): void {
		$manager = $this->makeManager( 'manual' );

		$identity = new WeChatLoginIdentity( 'wx123', 'openid-1', 'union-1', '###' );
		$this->assertSame( '', $manager->suggestUsername( $identity ) );
	}

	public function testValidateChosenUsernameRejectsEmpty(): void {
		$manager = $this->makeManager( 'manual' );

		$status = $manager->validateChosenUsername( '   ' );
		$this->assertFalse( $status->isOK() );
		$this->assertSame( 'wechatlogin-error-username-invalid', $this->errorKey( $status ) );
	}

	public function testValidateChosenUsernameCanonicalises(): void {
		$userNameUtils = $this->createMock( UserNameUtils::class );
		$userNameUtils->method( 'isUsable' )->willReturn( true );
		$userNameUtils->method( 'isCreatable' )->willReturn( true );
		$userNameUtils->method( 'getCanonical' )
			->willReturnCallback( static function ( $name ) {
				return ucfirst( $name );
			} );

		$manager = $this->makeManager( 'manual', 'Wx', $userNameUtils );

		$status = $manager->validateChosenUsername( 'alice' );
		$this->assertTrue( $status->isOK() );
		$this->assertSame( 'Alice', $status->getValue() );
	}

	public function testValidateChosenUsernameRejectsUnusable(): void {
		$userNameUtils = $this->createMock( UserNameUtils::class );
		$userNameUtils->method( 'getCanonical' )->willReturn( false );

		$manager = $this->makeManager( 'manual', 'Wx', $userNameUtils );

		$status = $manager->validateChosenUsername( 'Sysop' );
		$this->assertFalse( $status->isOK() );
		$this->assertSame( 'wechatlogin-error-username-invalid', $this->errorKey( $status ) );
	}

	public function testValidateChosenUsernameRejectsUncreatable(): void {
		$userNameUtils = $this->createMock( UserNameUtils::class );
		$userNameUtils->method( 'getCanonical' )
			->willReturnCallback( static function ( $name ) {
				return $name;
			} );
		$userNameUtils->method( 'isCreatable' )->willReturn( false );

		$manager = $this->makeManager( 'manual', 'Wx', $userNameUtils );

		$status = $manager->validateChosenUsername( 'Alice@example' );
		$this->assertFalse( $status->isOK() );
		$this->assertSame( 'wechatlogin-error-username-invalid', $this->errorKey( $status ) );
	}

	public function testPrepareNewAccountWithUsernameRejectsTakenName(): void {
		$existing = $this->createMock( UserIdentity::class );
		$existing->method( 'isRegistered' )->willReturn( true );

		$userIdentityLookup = $this->createMock( UserIdentityLookup::class );
		$userIdentityLookup->method( 'getUserIdentityByName' )->willReturn( $existing );

		$manager = $this->makeManager( 'manual', 'Wx', null, null, $userIdentityLookup );

		$status = $manager->prepareNewAccountWithUsername( $this->identity(), 'Alice' );
		$this->assertFalse( $status->isOK() );
		$this->assertSame( 'wechatlogin-error-username-taken-manual', $this->errorKey( $status ) );
	}

	public function testPrepareNewAccountWithUsernameReservesName(): void {
		$store = $this->createMock( WeChatLoginStore::class );
		$store->method( 'reserveIdentity' )->willReturn( StatusValue::newGood( [
			'identityId' => 7,
			'existing' => false,
			'record' => null,
		] ) );

		$manager = $this->makeManager( 'manual', 'Wx', null, $store );

		$status = $manager->prepareNewAccountWithUsername( $this->identity(), 'Alice' );
		$this->assertTrue( $status->isOK() );
		$this->assertSame( [
			'username' => 'Alice',
			'identityId' => 7,
			'isNew' => true,
		], $status->getValue() );
	}

}
