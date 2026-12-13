<?php
/**
 * Small WeChat OAuth2 client.
 *
 * Only the endpoints needed for login (QR connect, official-account OAuth,
 * access token exchange and user info) are implemented. All requests are
 * server-side; the app secret never reaches the browser.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use InvalidArgumentException;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Message\Message;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use StatusValue;

class WeChatLoginClient {

	private const AUTHORIZE_QR = 'https://open.weixin.qq.com/connect/qrconnect';
	private const AUTHORIZE_OAUTH = 'https://open.weixin.qq.com/connect/oauth2/authorize';
	private const TOKEN_URL = 'https://api.weixin.qq.com/sns/oauth2/access_token';
	private const USERINFO_URL = 'https://api.weixin.qq.com/sns/userinfo';

	private HttpRequestFactory $http;
	private WeChatLoginConfig $config;
	private LoggerInterface $logger;

	public function __construct(
		HttpRequestFactory $http,
		WeChatLoginConfig $config,
		LoggerInterface $logger
	) {
		$this->http = $http;
		$this->config = $config;
		$this->logger = $logger;
	}

	/**
	 * Build the URL the browser should be sent to.
	 *
	 * @throws InvalidArgumentException when the app key is unknown
	 */
	public function getAuthorizeUrl( string $appKey, string $state ): string {
		$app = $this->config->getApp( $appKey );
		if ( $app === null ) {
			throw new InvalidArgumentException( "Unknown WeChat app key: $appKey" );
		}

		$params = [
			'appid' => $app['appid'],
			'redirect_uri' => $this->config->getRedirectUri( $appKey ),
			'response_type' => 'code',
			'scope' => $app['scope'],
			'state' => $state,
		];

		if ( $app['type'] === WeChatLoginConfig::TYPE_QR ) {
			$base = self::AUTHORIZE_QR;
			if ( $app['lang'] !== '' ) {
				$params['lang'] = $app['lang'];
			}
		} else {
			$base = self::AUTHORIZE_OAUTH;
		}

		return $base . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 )
			. '#wechat_redirect';
	}

	/**
	 * Exchange an authorization code for an identity.
	 *
	 * @return StatusValue value is a WeChatLoginIdentity
	 */
	public function exchangeCode( string $appKey, string $code ): StatusValue {
		$app = $this->config->getApp( $appKey );
		if ( $app === null ) {
			return StatusValue::newFatal( 'wechatlogin-error-invalid-config' );
		}

		$url = self::TOKEN_URL . '?' . http_build_query( [
			'appid' => $app['appid'],
			'secret' => $app['secret'],
			'code' => $code,
			'grant_type' => 'authorization_code',
		], '', '&', PHP_QUERY_RFC3986 );

		$result = $this->requestJson( $url, [
			'appid' => $app['appid'],
			'endpoint' => 'access_token',
		] );
		if ( !$result->isOK() ) {
			return $result;
		}

		$json = $result->getValue();
		$error = $this->checkApiError( $json, [
			'appid' => $app['appid'],
			'endpoint' => 'access_token',
		] );
		if ( $error !== null ) {
			return $error;
		}

		$openId = (string)( $json['openid'] ?? '' );
		$accessToken = (string)( $json['access_token'] ?? '' );
		if ( $openId === '' || $accessToken === '' ) {
			$this->logger->warning( 'WeChat token response missing openid or access_token', [
				'appid' => $app['appid'],
			] );
			return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
		}

		$unionId = isset( $json['unionid'] ) && $json['unionid'] !== ''
			? (string)$json['unionid']
			: null;

		$nickname = '';
		$avatarUrl = '';
		if ( $app['scope'] !== 'snsapi_base' ) {
			$profile = $this->fetchUserInfo( $appKey, $accessToken, $openId );
			if ( $profile->isOK() ) {
				$data = $profile->getValue();
				$nickname = (string)( $data['nickname'] ?? '' );
				$avatarUrl = (string)( $data['headimgurl'] ?? '' );
				if ( $unionId === null && isset( $data['unionid'] ) && $data['unionid'] !== '' ) {
					$unionId = (string)$data['unionid'];
				}
			} else {
				// A profile failure should not make a valid OAuth login fail:
				// the authorization already proved control of the account.
				$this->logger->warning( 'WeChat userinfo request failed; continuing with token identity', [
					'appid' => $app['appid'],
					'error' => WeChatLoginStatus::message( $profile )->text(),
				] );
			}
		}

		$policy = $this->config->getUnionIdPolicy();
		if ( $policy === WeChatLoginConfig::UNIONID_IGNORE ) {
			$unionId = null;
		} elseif ( $policy === WeChatLoginConfig::UNIONID_REQUIRE && $unionId === null ) {
			return StatusValue::newFatal( 'wechatlogin-error-unionid-required' );
		}

		return StatusValue::newGood( new WeChatLoginIdentity(
			$app['appid'],
			$openId,
			$unionId,
			$nickname,
			$avatarUrl,
			$app['lang']
		) );
	}

	/**
	 * @return StatusValue value is an array shaped like WeChat's userinfo API
	 */
	public function fetchUserInfo( string $appKey, string $accessToken, string $openId ): StatusValue {
		$app = $this->config->getApp( $appKey );
		if ( $app === null ) {
			return StatusValue::newFatal( 'wechatlogin-error-invalid-config' );
		}

		$url = self::USERINFO_URL . '?' . http_build_query( [
			'access_token' => $accessToken,
			'openid' => $openId,
			'lang' => $app['lang'] !== '' ? $app['lang'] : 'zh_CN',
		], '', '&', PHP_QUERY_RFC3986 );

		$result = $this->requestJson( $url, [
			'appid' => $app['appid'],
			'endpoint' => 'userinfo',
		] );
		if ( !$result->isOK() ) {
			return $result;
		}

		$json = $result->getValue();
		$error = $this->checkApiError( $json, [
			'appid' => $app['appid'],
			'endpoint' => 'userinfo',
		] );
		if ( $error !== null ) {
			return $error;
		}

		return StatusValue::newGood( $json );
	}

	/**
	 * @return StatusValue value is the decoded JSON object
	 */
	private function requestJson( string $url, array $context ): StatusValue {
		$timeout = $this->config->getHttpTimeout();
		try {
			// Use create()+execute() instead of get(): HttpRequestFactory::get()
			// logs the full URL at debug level, and the token URL contains the
			// app secret. create() does not log it.
			$request = $this->http->create( $url, [
				'method' => 'GET',
				'timeout' => $timeout,
				'connectTimeout' => min( 5, $timeout ),
				// The token URL contains the app secret; keep the HTTP layer
				// from logging request details.
				'logger' => new NullLogger(),
			], __METHOD__ );
			$status = $request->execute();
			if ( !$status->isOK() ) {
				$this->logger->warning( 'WeChat API HTTP request failed', $context + [
					'httpStatus' => $request->getStatus(),
				] );
				return StatusValue::newFatal( 'wechatlogin-error-network' );
			}

			$content = (string)$request->getContent();
			$json = json_decode( $content, true );
			if ( !is_array( $json ) ) {
				$this->logger->warning( 'WeChat API returned invalid JSON', $context + [
					'bodyLength' => strlen( $content ),
				] );
				return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
			}

			return StatusValue::newGood( $json );
		} catch ( \Throwable $e ) {
			// Do not pass the exception object: its message can contain the
			// request URL, which includes the app secret for the token call.
			$this->logger->error( 'WeChat API request threw an exception', $context + [
				'exceptionClass' => get_class( $e ),
				'exceptionMessage' => $this->redactSecrets( $e->getMessage() ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-network' );
		}
	}

	private function redactSecrets( string $message ): string {
		$message = preg_replace(
			'/([?&](?:secret|code|access_token|refresh_token)=)[^&\s]*/i',
			'$1***',
			$message
		);
		return $message ?? '';
	}

	/**
	 * WeChat returns {"errcode": N, "errmsg": "..."} for API errors.
	 */
	private function checkApiError( array $json, array $context ): ?StatusValue {
		if ( !isset( $json['errcode'] ) || (int)$json['errcode'] === 0 ) {
			return null;
		}

		$code = (int)$json['errcode'];
		$message = (string)( $json['errmsg'] ?? '' );
		$this->logger->warning( 'WeChat API returned an error', $context + [
			'errcode' => $code,
			'errmsg' => $message,
		] );

		return StatusValue::newFatal(
			new Message( 'wechatlogin-error-wechat-api', [ $code ] )
		);
	}

}
