<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Http\HttpRequestFactory;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginClient
 */
class WeChatLoginClientTest extends MediaWikiUnitTestCase {

	private function makeClient( array $app ): WeChatLoginClient {
		$config = new WeChatLoginConfig( new HashConfig( [
			'WeChatLoginStore' => 'local',
			'WeChatLoginApps' => [ 'site' => $app ],
			'WeChatLoginLanguage' => 'zh_CN',
			'WeChatLoginRedirectUri' => 'https://example.org/wiki/Special:WeChatLogin/callback',
			'WeChatLoginStateTtl' => 600,
			'WeChatLoginHttpTimeout' => 10,
			'SecretKey' => 'test-secret',
		] ), false );

		return new WeChatLoginClient(
			$this->createMock( HttpRequestFactory::class ),
			$config,
			new NullLogger()
		);
	}

	public function testQrConnectUrl(): void {
		$client = $this->makeClient( [
			'appid' => 'wx123',
			'secret' => 'secret',
			'type' => 'qrconnect',
		] );

		$url = $client->getAuthorizeUrl( 'site', 'abc123' );

		$this->assertStringStartsWith( 'https://open.weixin.qq.com/connect/qrconnect?', $url );
		$this->assertStringContainsString( 'appid=wx123', $url );
		$this->assertStringContainsString( 'scope=snsapi_login', $url );
		$this->assertStringContainsString( 'state=abc123', $url );
		$this->assertStringContainsString(
			'redirect_uri=https%3A%2F%2Fexample.org%2Fwiki%2FSpecial%3AWeChatLogin%2Fcallback',
			$url
		);
		$this->assertStringEndsWith( '#wechat_redirect', $url );
	}

	public function testOfficialAccountOAuthUrl(): void {
		$client = $this->makeClient( [
			'appid' => 'wxmp',
			'secret' => 'secret',
			'type' => 'oauth2',
		] );

		$url = $client->getAuthorizeUrl( 'site', 'state-value' );

		$this->assertStringStartsWith(
			'https://open.weixin.qq.com/connect/oauth2/authorize?',
			$url
		);
		$this->assertStringContainsString( 'scope=snsapi_userinfo', $url );
		$this->assertStringContainsString( 'state=state-value', $url );
	}

}
