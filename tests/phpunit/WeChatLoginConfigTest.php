<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig
 */
class WeChatLoginConfigTest extends MediaWikiUnitTestCase {

	private function makeConfig( array $overrides = [] ): WeChatLoginConfig {
		$values = $overrides + [
			'WeChatLoginStore' => 'local',
			'WeChatLoginApps' => [],
			'WeChatLoginAutoCreate' => true,
			'WeChatLoginUsernameMode' => 'hash',
			'WeChatLoginUsernamePrefix' => 'Wx',
			'WeChatLoginUnionIdPolicy' => 'prefer',
			'WeChatLoginAllowLink' => true,
			'WeChatLoginAllowUnlink' => true,
			'WeChatLoginUseNicknameAsRealName' => false,
			'WeChatLoginRedirectUri' => 'https://example.org/callback',
			'WeChatLoginStateTtl' => 600,
			'WeChatLoginHttpTimeout' => 10,
			'WeChatLoginLanguage' => 'zh_CN',
			'SecretKey' => 'test-secret',
		];
		return new WeChatLoginConfig( new HashConfig( $values ), false );
	}

	public function testNormalisesAppTypesAndScopes(): void {
		$config = $this->makeConfig( [
			'WeChatLoginApps' => [
				'web' => [
					'appid' => 'wx-web',
					'secret' => 'secret-web',
					'type' => 'website',
				],
				'mp' => [
					'appid' => 'wx-mp',
					'secret' => 'secret-mp',
					'type' => 'mp',
				],
			],
		] );

		$web = $config->getApp( 'web' );
		$mp = $config->getApp( 'mp' );

		$this->assertNotNull( $web );
		$this->assertSame( WeChatLoginConfig::TYPE_QR, $web['type'] );
		$this->assertSame( 'snsapi_login', $web['scope'] );

		$this->assertNotNull( $mp );
		$this->assertSame( WeChatLoginConfig::TYPE_OAUTH, $mp['type'] );
		$this->assertSame( 'snsapi_userinfo', $mp['scope'] );
	}

	public function testSkipsAppsWithoutCredentials(): void {
		$config = $this->makeConfig( [
			'WeChatLoginApps' => [
				'broken' => [ 'appid' => 'wx', 'secret' => '' ],
				'ok' => [ 'appid' => 'wx-ok', 'secret' => 's', 'type' => 'qrconnect' ],
			],
		] );

		$this->assertNull( $config->getApp( 'broken' ) );
		$this->assertNotNull( $config->getApp( 'ok' ) );
		$this->assertSame( 'ok', $config->getDefaultAppKey() );
	}

	public function testAutoStoreFallsBackToLocalWithoutCentralAuth(): void {
		$config = $this->makeConfig( [ 'WeChatLoginStore' => 'auto' ] );
		$this->assertSame( WeChatLoginConfig::STORE_LOCAL, $config->getStoreMode() );
		$this->assertFalse( $config->isCentralStore() );
	}

	public function testExplicitCentralStoreIsKept(): void {
		$config = $this->makeConfig( [ 'WeChatLoginStore' => 'central' ] );
		$this->assertSame( WeChatLoginConfig::STORE_CENTRAL, $config->getStoreMode() );
		$this->assertTrue( $config->isCentralStore() );
	}

	public function testClampsNumericSettings(): void {
		$config = $this->makeConfig( [
			'WeChatLoginStateTtl' => 1,
			'WeChatLoginHttpTimeout' => 999,
		] );

		$this->assertSame( 60, $config->getStateTtl() );
		$this->assertSame( 60, $config->getHttpTimeout() );
	}

	public function testRedirectUriOverride(): void {
		$config = $this->makeConfig( [
			'WeChatLoginApps' => [
				'web' => [
					'appid' => 'wx-web',
					'secret' => 's',
					'redirect_uri' => 'https://example.org/custom',
				],
			],
		] );

		$this->assertSame( 'https://example.org/custom', $config->getRedirectUri( 'web' ) );
	}

	public function testUsernameModeDefaultsToManual(): void {
		$config = $this->makeConfig( [ 'WeChatLoginUsernameMode' => 'manual' ] );
		$this->assertSame( WeChatLoginConfig::USERNAME_MANUAL, $config->getUsernameMode() );
	}

	public function testUsernameModeNormalisesUnknownValues(): void {
		$config = $this->makeConfig( [ 'WeChatLoginUsernameMode' => 'something-else' ] );
		$this->assertSame( WeChatLoginConfig::USERNAME_MANUAL, $config->getUsernameMode() );
	}

	public function testLegacyUsernameModesAreKept(): void {
		$this->assertSame(
			WeChatLoginConfig::USERNAME_HASH,
			$this->makeConfig( [ 'WeChatLoginUsernameMode' => 'HASH' ] )->getUsernameMode()
		);
		$this->assertSame(
			WeChatLoginConfig::USERNAME_NICKNAME,
			$this->makeConfig( [ 'WeChatLoginUsernameMode' => 'nickname' ] )->getUsernameMode()
		);
	}

}
