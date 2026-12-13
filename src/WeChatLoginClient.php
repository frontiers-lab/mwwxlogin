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
			// qrconnect's lang parameter takes different values from the
			// userinfo lang and is not part of the documented login URL;
			// do not send the userinfo language here.
			$base = self::AUTHORIZE_QR;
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
		if ( strlen( $openId ) > 128 || strlen( $app['appid'] ) > 64 ) {
			// Longer than the mapping columns; storing it would truncate on
			// some databases and could collide identities.
			$this->logger->warning( 'WeChat token response has overlong identifiers', [
				'appid' => $app['appid'],
			] );
			return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
		}

		$unionId = isset( $json['unionid'] ) && $json['unionid'] !== ''
			? (string)$json['unionid']
			: null;
		if ( $unionId !== null && strlen( $unionId ) > 128 ) {
			return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
		}

		$nickname = '';
		$unionIdMayBeMissing = false;
		if ( $app['scope'] !== 'snsapi_base' ) {
			$profile = $this->fetchUserInfo( $appKey, $accessToken, $openId );
			if ( $profile->isOK() ) {
				$data = $profile->getValue();
				if ( (string)( $data['openid'] ?? '' ) !== $openId ) {
					// Profile for a different openid than the token proved:
					// trust neither its nickname nor its unionid.
					$this->logger->warning( 'WeChat userinfo openid mismatch; ignoring profile', [
						'appid' => $app['appid'],
					] );
					$unionIdMayBeMissing = $unionId === null;
				} else {
					$nickname = (string)( $data['nickname'] ?? '' );
					$profileUnionId = isset( $data['unionid'] ) && $data['unionid'] !== ''
						? (string)$data['unionid']
						: null;
					if ( $profileUnionId !== null && strlen( $profileUnionId ) <= 128 ) {
						if ( $unionId === null ) {
							$unionId = $profileUnionId;
						} elseif ( $unionId !== $profileUnionId ) {
							$this->logger->warning(
								'WeChat token/userinfo unionid mismatch; keeping token unionid',
								[ 'appid' => $app['appid'] ]
							);
						}
					}
				}
			} else {
				// A profile failure should not block logging into an account
				// already found by openid, but the unionid may exist and be
				// temporarily unknown. Flag it so account creation/linking
				// fails closed instead of splitting the identity.
				$unionIdMayBeMissing = $unionId === null;
				$this->logger->warning( 'WeChat userinfo request failed; continuing with token identity', [
					'appid' => $app['appid'],
					'error' => WeChatLoginStatus::message( $profile )->getKey(),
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
			// Avatar URLs are not stored or displayed; do not carry them.
			'',
			$app['lang'],
			$unionIdMayBeMissing
		) );
	}

	/**
	 * @return StatusValue value is an array shaped like WeChat's userinfo API
	 */
	private function fetchUserInfo( string $appKey, string $accessToken, string $openId ): StatusValue {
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
			'/([?&](?:secret|code|access_token|refresh_token|openid|unionid)=)[^&\s]*/i',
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
		// errmsg is remote-controlled text headed for the log: strip
		// control characters and cap the length.
		$message = substr( preg_replace( '/[\x00-\x1F\x7F]/', ' ', $message ) ?? '', 0, 200 );
		$this->logger->warning( 'WeChat API returned an error', $context + [
			'errcode' => $code,
			'errmsg' => $message,
		] );

		// Configuration-class errors will never succeed on retry; do not
		// tell the user to try again. 40013 invalid appid, 40125 invalid
		// secret, 40164 IP not whitelisted, 48001 scope not authorised,
		// 50001 user not authorised for the API.
		if ( in_array( $code, [ 40013, 40125, 40164, 48001, 50001 ], true ) ) {
			return StatusValue::newFatal(
				new Message( 'wechatlogin-error-wechat-config', [ $code ] )
			);
		}

		return StatusValue::newFatal(
			new Message( 'wechatlogin-error-wechat-api', [ $code ] )
		);
	}

}
