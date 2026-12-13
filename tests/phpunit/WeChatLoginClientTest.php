<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStatus;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWikiUnitTestCase;
use Psr\Log\NullLogger;
use StatusValue;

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

	/**
	 * Client whose HTTP layer returns canned JSON per endpoint.
	 *
	 * @param array<string,array<int,array>> $responses endpoint substring
	 *   ('access_token' / 'userinfo') => queue of
	 *   [ 'httpStatus' => int, 'body' => array|string ]
	 */
	private function makeExchangeClient(
		array $responses,
		array $app = [],
		string $unionIdPolicy = 'prefer'
	): WeChatLoginClient {
		$config = new WeChatLoginConfig( new HashConfig( [
			'WeChatLoginStore' => 'local',
			'WeChatLoginApps' => [ 'site' => $app + [
				'appid' => 'wx123',
				'secret' => 'secret',
				'type' => 'oauth2',
			] ],
			'WeChatLoginLanguage' => 'zh_CN',
			'WeChatLoginRedirectUri' => 'https://example.org/wiki/Special:WeChatLogin/callback',
			'WeChatLoginStateTtl' => 600,
			'WeChatLoginHttpTimeout' => 10,
			'WeChatLoginUnionIdPolicy' => $unionIdPolicy,
			'SecretKey' => 'test-secret',
		] ), false );

		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback(
			function ( $url ) use ( &$responses ) {
				foreach ( $responses as $endpoint => $queue ) {
					if ( str_contains( $url, $endpoint ) && $queue !== [] ) {
						$response = array_shift( $responses[$endpoint] );
						$httpStatus = $response['httpStatus'] ?? 200;
						$body = $response['body'] ?? [];
						$request = $this->createMock( MWHttpRequest::class );
						$request->method( 'execute' )->willReturn(
							$httpStatus >= 200 && $httpStatus < 300
								? StatusValue::newGood()
								: StatusValue::newFatal( 'http-error' )
						);
						$request->method( 'getStatus' )->willReturn( $httpStatus );
						$request->method( 'getContent' )->willReturn(
							is_string( $body ) ? $body : json_encode( $body )
						);
						return $request;
					}
				}
				$this->fail( "Unexpected HTTP request in test: $url" );
			}
		);

		return new WeChatLoginClient( $factory, $config, new NullLogger() );
	}

	private function errorKey( StatusValue $status ): string {
		$this->assertFalse( $status->isOK(), 'expected a fatal status' );
		return WeChatLoginStatus::message( $status )->getKey();
	}

	private function tokenResponse( array $extra = [] ): array {
		return [ 'body' => $extra + [
			'access_token' => 'token-1',
			'openid' => 'openid-1',
		] ];
	}

	public function testExchangeCodeHappyPath(): void {
		$client = $this->makeExchangeClient( [
			'access_token' => [ $this->tokenResponse() ],
			'userinfo' => [ [ 'body' => [
				'openid' => 'openid-1',
				'nickname' => 'Alice',
				'unionid' => 'union-1',
				'headimgurl' => 'https://example.org/avatar.png',
			] ] ],
		] );

		$status = $client->exchangeCode( 'site', 'code-1' );
		$this->assertTrue( $status->isOK() );
		$identity = $status->getValue();
		$this->assertInstanceOf( WeChatLoginIdentity::class, $identity );
		$this->assertSame( 'wx123', $identity->appId );
		$this->assertSame( 'openid-1', $identity->openId );
		$this->assertSame( 'union-1', $identity->unionId );
		$this->assertSame( 'Alice', $identity->nickname );
		// Avatar URLs are deliberately not carried.
		$this->assertSame( '', $identity->avatarUrl );
		$this->assertFalse( $identity->unionIdMayBeMissing );
	}

	public function testExchangeCodeBaseScopeSkipsUserInfo(): void {
		$client = $this->makeExchangeClient(
			[ 'access_token' => [ $this->tokenResponse( [ 'unionid' => 'union-1' ] ) ] ],
			[ 'scope' => 'snsapi_base' ]
		);
		// No userinfo response queued: a userinfo call would fail the test.
		$status = $client->exchangeCode( 'site', 'code-1' );
		$this->assertTrue( $status->isOK() );
		$this->assertSame( 'union-1', $status->getValue()->unionId );
		$this->assertSame( '', $status->getValue()->nickname );
	}

	public function testExchangeCodeErrcodeSplit(): void {
		// Configuration-class errors: retrying cannot help.
		foreach ( [ 40013, 40125, 40164, 48001, 50001 ] as $errcode ) {
			$client = $this->makeExchangeClient( [
				'access_token' => [ [ 'body' => [
					'errcode' => $errcode, 'errmsg' => 'config problem',
				] ] ],
			] );
			$this->assertSame(
				'wechatlogin-error-wechat-config',
				$this->errorKey( $client->exchangeCode( 'site', 'code-1' ) ),
				"errcode $errcode"
			);
		}
		// Expired/used code and other errors: generic retry message.
		foreach ( [ 40029, 40163, -1 ] as $errcode ) {
			$client = $this->makeExchangeClient( [
				'access_token' => [ [ 'body' => [
					'errcode' => $errcode, 'errmsg' => 'try again',
				] ] ],
			] );
			$this->assertSame(
				'wechatlogin-error-wechat-api',
				$this->errorKey( $client->exchangeCode( 'site', 'code-1' ) ),
				"errcode $errcode"
			);
		}
	}

	public function testExchangeCodeUserInfoFailurePrefer(): void {
		$client = $this->makeExchangeClient( [
			'access_token' => [ $this->tokenResponse() ],
			'userinfo' => [ [ 'httpStatus' => 500, 'body' => '' ] ],
		] );
		$status = $client->exchangeCode( 'site', 'code-1' );
		$this->assertTrue( $status->isOK() );
		$identity = $status->getValue();
		$this->assertNull( $identity->unionId );
		$this->assertSame( '', $identity->nickname );
		// The unionid may exist but be temporarily unknown: creation/linking
		// must fail closed downstream.
		$this->assertTrue( $identity->unionIdMayBeMissing );
	}

	public function testExchangeCodeUserInfoFailureRequire(): void {
		$client = $this->makeExchangeClient(
			[
				'access_token' => [ $this->tokenResponse() ],
				'userinfo' => [ [ 'body' => [
					'errcode' => 48001, 'errmsg' => 'api unauthorized',
				] ] ],
			],
			[],
			'require'
		);
		$this->assertSame(
			'wechatlogin-error-unionid-required',
			$this->errorKey( $client->exchangeCode( 'site', 'code-1' ) )
		);
	}

	public function testExchangeCodeUserInfoOpenIdMismatch(): void {
		$client = $this->makeExchangeClient( [
			'access_token' => [ $this->tokenResponse( [ 'unionid' => 'union-token' ] ) ],
			'userinfo' => [ [ 'body' => [
				'openid' => 'openid-other',
				'nickname' => 'Mallory',
				'unionid' => 'union-other',
			] ] ],
		] );
		$status = $client->exchangeCode( 'site', 'code-1' );
		$this->assertTrue( $status->isOK() );
		$identity = $status->getValue();
		// Neither the nickname nor the unionid of the mismatched profile is
		// trusted; the token identity stands.
		$this->assertSame( '', $identity->nickname );
		$this->assertSame( 'union-token', $identity->unionId );
		$this->assertFalse( $identity->unionIdMayBeMissing );
	}

	public function testExchangeCodeUnionIdPolicies(): void {
		$responses = [
			'access_token' => [ $this->tokenResponse( [ 'unionid' => 'union-1' ] ) ],
			'userinfo' => [ [ 'body' => [
				'openid' => 'openid-1', 'nickname' => 'Alice', 'unionid' => 'union-1',
			] ] ],
		];

		$ignore = $this->makeExchangeClient( $responses, [], 'ignore' );
		$this->assertNull( $ignore->exchangeCode( 'site', 'c' )->getValue()->unionId );

		$require = $this->makeExchangeClient( $responses, [], 'require' );
		$this->assertSame(
			'union-1', $require->exchangeCode( 'site', 'c' )->getValue()->unionId );

		$requireMissing = $this->makeExchangeClient( [
			'access_token' => [ $this->tokenResponse() ],
			'userinfo' => [ [ 'body' => [
				'openid' => 'openid-1', 'nickname' => 'Alice',
			] ] ],
		], [], 'require' );
		$this->assertSame(
			'wechatlogin-error-unionid-required',
			$this->errorKey( $requireMissing->exchangeCode( 'site', 'c' ) )
		);
	}

	public function testExchangeCodeInvalidResponses(): void {
		$missing = $this->makeExchangeClient( [
			'access_token' => [ [ 'body' => [ 'access_token' => 'token-1' ] ] ],
		] );
		$this->assertSame(
			'wechatlogin-error-invalid-response',
			$this->errorKey( $missing->exchangeCode( 'site', 'c' ) )
		);

		$overlong = $this->makeExchangeClient( [
			'access_token' => [ $this->tokenResponse( [
				'openid' => str_repeat( 'o', 129 ),
			] ) ],
		] );
		$this->assertSame(
			'wechatlogin-error-invalid-response',
			$this->errorKey( $overlong->exchangeCode( 'site', 'c' ) )
		);

		$notJson = $this->makeExchangeClient( [
			'access_token' => [ [ 'body' => '<html>oops</html>' ] ],
		] );
		$this->assertSame(
			'wechatlogin-error-invalid-response',
			$this->errorKey( $notJson->exchangeCode( 'site', 'c' ) )
		);

		$httpError = $this->makeExchangeClient( [
			'access_token' => [ [ 'httpStatus' => 502, 'body' => '' ] ],
		] );
		$this->assertSame(
			'wechatlogin-error-network',
			$this->errorKey( $httpError->exchangeCode( 'site', 'c' ) )
		);
	}

	public function testExchangeCodeUnknownApp(): void {
		$client = $this->makeExchangeClient( [] );
		$this->assertSame(
			'wechatlogin-error-invalid-config',
			$this->errorKey( $client->exchangeCode( 'nope', 'c' ) )
		);
	}

}
