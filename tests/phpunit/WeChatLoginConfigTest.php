<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWikiUnitTestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig
 */
class WeChatLoginConfigTest extends MediaWikiUnitTestCase {

	private function makeConfig(
		array $overrides = [],
		?LoggerInterface $logger = null
	): WeChatLoginConfig {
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
		return new WeChatLoginConfig( new HashConfig( $values ), false, $logger );
	}

	/**
	 * @return array{0:WeChatLoginConfig,1:AbstractLogger} config + recording logger
	 */
	private function makeConfigWithLogger( array $overrides = [] ): array {
		$logger = new class extends AbstractLogger {
			/** @var array<int,array{0:string,1:string,2:array}> */
			public array $records = [];

			public function log( $level, $message, array $context = [] ): void {
				$this->records[] = [ (string)$level, (string)$message, $context ];
			}
		};
		return [ $this->makeConfig( $overrides, $logger ), $logger ];
	}

	private function assertWarningLogged( $logger, string $needle ): void {
		foreach ( $logger->records as [ $level, $message, $context ] ) {
			if ( $level === 'warning'
				&& str_contains( $message . json_encode( $context ), $needle )
			) {
				$this->addToAssertionCount( 1 );
				return;
			}
		}
		$this->fail( "No warning containing '$needle' was logged; got: "
			. json_encode( $logger->records ) );
	}

	private function assertNoWarningLogged( $logger, string $needle ): void {
		foreach ( $logger->records as [ $level, $message, $context ] ) {
			if ( $level === 'warning' ) {
				$this->assertStringNotContainsString(
					$needle, $message . json_encode( $context ) );
			}
		}
		$this->addToAssertionCount( 1 );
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

	public function testUnionIdPolicyNormalisesCaseAndWhitespace(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginUnionIdPolicy' => ' REQUIRE ',
		] );
		// Previously "REQUIRE" silently degraded to "prefer".
		$this->assertSame( WeChatLoginConfig::UNIONID_REQUIRE, $config->getUnionIdPolicy() );
		$this->assertSame( [], $logger->records );
	}

	public function testUnknownEnumValuesWarnAndFallBack(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginStore' => 'locl',
			'WeChatLoginUsernameMode' => 'hashh',
			'WeChatLoginUnionIdPolicy' => 'requiree',
		] );
		$this->assertSame( WeChatLoginConfig::STORE_LOCAL, $config->getStoreMode() );
		$this->assertSame( WeChatLoginConfig::USERNAME_MANUAL, $config->getUsernameMode() );
		$this->assertSame( WeChatLoginConfig::UNIONID_PREFER, $config->getUnionIdPolicy() );
		$this->assertWarningLogged( $logger, 'locl' );
		$this->assertWarningLogged( $logger, 'hashh' );
		$this->assertWarningLogged( $logger, 'requiree' );
	}

	public function testStringBooleans(): void {
		$config = $this->makeConfig( [
			'WeChatLoginAutoCreate' => 'false',
			'WeChatLoginAllowLink' => '0',
			'WeChatLoginAllowUnlink' => 'no',
			'WeChatLoginUseNicknameAsRealName' => 'yes',
		] );
		$this->assertFalse( $config->autoCreate() );
		$this->assertFalse( $config->allowLink() );
		$this->assertFalse( $config->allowUnlink() );
		$this->assertTrue( $config->useNicknameAsRealName() );
	}

	public function testSkippedAppsWarnWithoutLoggingSecret(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => [
				'broken' => [ 'appid' => 'wx', 'secret' => '' ],
				'weird' => [
					'appid' => 'wx-weird',
					'secret' => 'topsecret-value',
					'type' => 'qrconnectt',
				],
			],
		] );
		$this->assertSame( [], $config->getApps() );
		$this->assertWarningLogged( $logger, 'broken' );
		$this->assertWarningLogged( $logger, 'qrconnectt' );
		$this->assertNoWarningLogged( $logger, 'topsecret-value' );
	}

	public function testDuplicateAppIdWarns(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => [
				'one' => [ 'appid' => 'wx-same', 'secret' => 's1', 'type' => 'qrconnect' ],
				'two' => [ 'appid' => 'wx-same', 'secret' => 's2', 'type' => 'oauth2' ],
			],
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		$this->assertCount( 2, $config->getApps() );
		$this->assertWarningLogged( $logger, 'Duplicate WeChat appid' );
	}

	public function testSecretIsTrimmed(): void {
		$config = $this->makeConfig( [
			'WeChatLoginApps' => [
				'web' => [ 'appid' => ' wx-web ', 'secret' => " secret-web\n" ],
			],
		] );
		$app = $config->getApp( 'web' );
		$this->assertSame( 'wx-web', $app['appid'] );
		$this->assertSame( 'secret-web', $app['secret'] );
	}

	public function testScopeNormalisation(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => [
				'mp' => [
					'appid' => 'wx-mp', 'secret' => 's', 'type' => 'oauth2',
					'scope' => 'SNSAPI_BASE',
				],
				'bad' => [
					'appid' => 'wx-bad', 'secret' => 's', 'type' => 'oauth2',
					'scope' => 'snsapi_everything',
				],
			],
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		$this->assertSame( 'snsapi_base', $config->getApp( 'mp' )['scope'] );
		$this->assertSame( 'snsapi_userinfo', $config->getApp( 'bad' )['scope'] );
		$this->assertWarningLogged( $logger, 'snsapi_everything' );
	}

	public function testLanguageNormalisation(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginLanguage' => 'zh-hans',
			'WeChatLoginApps' => [
				'web' => [ 'appid' => 'wx-web', 'secret' => 's', 'lang' => 'en-US' ],
				'mp' => [
					'appid' => 'wx-mp', 'secret' => 's', 'type' => 'oauth2',
					'lang' => 'klingon',
				],
			],
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		$this->assertSame( 'en', $config->getApp( 'web' )['lang'] );
		$this->assertSame( 'zh_CN', $config->getApp( 'mp' )['lang'] );
		$this->assertWarningLogged( $logger, 'klingon' );
	}

	public function testRedirectUriValidation(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => [
				'bad' => [
					'appid' => 'wx-bad', 'secret' => 's',
					'redirect_uri' => 'not a url',
				],
				'plain' => [
					'appid' => 'wx-plain', 'secret' => 's', 'type' => 'oauth2',
					'redirect_uri' => 'http://example.org/callback',
				],
			],
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		// Invalid per-app URI is ignored in favour of the global one.
		$this->assertSame( 'https://example.org/callback', $config->getRedirectUri( 'bad' ) );
		$this->assertWarningLogged( $logger, 'not a url' );
		// Plain http is kept (local development) but warned about.
		$this->assertSame( 'http://example.org/callback', $config->getRedirectUri( 'plain' ) );
		$this->assertWarningLogged( $logger, 'plain http' );
	}

	public function testClampingWarns(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginStateTtl' => 1,
			'WeChatLoginHttpTimeout' => 999,
		] );
		$this->assertSame( 60, $config->getStateTtl() );
		$this->assertSame( 60, $config->getHttpTimeout() );
		$this->assertWarningLogged( $logger, 'WeChatLoginStateTtl' );
		$this->assertWarningLogged( $logger, 'WeChatLoginHttpTimeout' );
	}

	public function testDefaultLabelsPerType(): void {
		$config = $this->makeConfig( [
			'WeChatLoginApps' => [
				'web' => [ 'appid' => 'wx-web', 'secret' => 's', 'type' => 'qrconnect' ],
				'mp' => [ 'appid' => 'wx-mp', 'secret' => 's', 'type' => 'oauth2' ],
			],
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		$this->assertSame(
			'wechatlogin-button-qr',
			$config->getAppLabelKey( $config->getApp( 'web' ) )
		);
		$this->assertSame(
			'wechatlogin-button-official',
			$config->getAppLabelKey( $config->getApp( 'mp' ) )
		);
	}

	public function testExplicitLabelMustBeExistingMessageKey(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger();
		$this->assertSame(
			'wechatlogin-button-label',
			$config->getAppLabelKey( [
				'key' => 'web', 'type' => 'qrconnect',
				'label' => 'wechatlogin-button-label',
			] )
		);
		$this->assertSame(
			'wechatlogin-button-qr',
			$config->getAppLabelKey( [
				'key' => 'web', 'type' => 'qrconnect',
				'label' => '使用微信登录',
			] )
		);
		$this->assertWarningLogged( $logger, 'not an existing message key' );
	}

	public function testEmptySecretKeyFailsClosed(): void {
		[ $manual, $manualLogger ] = $this->makeConfigWithLogger( [
			'WeChatLoginUsernameMode' => 'manual',
			'SecretKey' => '',
		] );
		$this->assertFalse( $manual->hasSecretKey() );
		// No known-constant fallback any more.
		$this->assertSame( '', $manual->getSecretKey() );
		// Manual mode does not need the key, so no construction warning.
		$this->assertNoWarningLogged( $manualLogger, 'wgSecretKey' );

		[ $hash, $hashLogger ] = $this->makeConfigWithLogger( [
			'WeChatLoginUsernameMode' => 'hash',
			'SecretKey' => '',
		] );
		$this->assertWarningLogged( $hashLogger, 'wgSecretKey' );
	}

	public function testMultipleAppsWithPreferPolicyWarns(): void {
		$apps = [
			'web' => [ 'appid' => 'wx-web', 'secret' => 's', 'type' => 'qrconnect' ],
			'mp' => [ 'appid' => 'wx-mp', 'secret' => 's', 'type' => 'oauth2' ],
		];
		[ , $preferLogger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => $apps,
			'WeChatLoginUnionIdPolicy' => 'prefer',
		] );
		$this->assertWarningLogged( $preferLogger, 'consider "require"' );

		[ , $requireLogger ] = $this->makeConfigWithLogger( [
			'WeChatLoginApps' => $apps,
			'WeChatLoginUnionIdPolicy' => 'require',
		] );
		$this->assertNoWarningLogged( $requireLogger, 'consider "require"' );
	}

	public function testCentralStoreWithoutCentralAuthWarns(): void {
		[ $config, $logger ] = $this->makeConfigWithLogger( [
			'WeChatLoginStore' => 'central',
		] );
		$this->assertTrue( $config->isCentralStore() );
		$this->assertWarningLogged( $logger, 'CentralAuth is not loaded' );
	}

}
