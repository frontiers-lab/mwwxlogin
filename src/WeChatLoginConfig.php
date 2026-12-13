<?php
/**
 * Configuration facade for the WeChatLogin extension.
 *
 * Normalises and validates $wgWeChatLogin* settings once, so the rest of the
 * code never has to deal with malformed administrator input.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;
use MediaWiki\SpecialPage\SpecialPage;

class WeChatLoginConfig {

	public const STORE_AUTO = 'auto';
	public const STORE_LOCAL = 'local';
	public const STORE_CENTRAL = 'central';

	public const TYPE_QR = 'qrconnect';
	public const TYPE_OAUTH = 'oauth2';

	public const USERNAME_MANUAL = 'manual';
	public const USERNAME_HASH = 'hash';
	public const USERNAME_NICKNAME = 'nickname';

	public const UNIONID_PREFER = 'prefer';
	public const UNIONID_REQUIRE = 'require';
	public const UNIONID_IGNORE = 'ignore';

	private Config $mainConfig;

	/** @var array<string,array> */
	private array $apps = [];

	private string $storeMode;

	private bool $centralAuthLoaded;

	public function __construct( Config $config, bool $centralAuthLoaded ) {
		$this->mainConfig = $config;
		$this->centralAuthLoaded = $centralAuthLoaded;

		$requestedMode = (string)$config->get( 'WeChatLoginStore' );
		if ( !in_array( $requestedMode, [ self::STORE_AUTO, self::STORE_LOCAL, self::STORE_CENTRAL ], true ) ) {
			$requestedMode = self::STORE_AUTO;
		}
		if ( $requestedMode === self::STORE_AUTO ) {
			$this->storeMode = $centralAuthLoaded ? self::STORE_CENTRAL : self::STORE_LOCAL;
		} else {
			$this->storeMode = $requestedMode;
		}

		$rawApps = $config->get( 'WeChatLoginApps' );
		if ( !is_array( $rawApps ) ) {
			$rawApps = [];
		}

		$index = 0;
		foreach ( $rawApps as $rawKey => $spec ) {
			$index++;
			if ( !is_array( $spec ) ) {
				continue;
			}

			$appId = trim( (string)( $spec['appid'] ?? '' ) );
			$secret = (string)( $spec['secret'] ?? '' );
			if ( $appId === '' || $secret === '' ) {
				// An app without credentials cannot be used. Skip it instead of
				// rendering a button that can only fail.
				continue;
			}

			$type = strtolower( trim( (string)( $spec['type'] ?? self::TYPE_QR ) ) );
			if ( in_array( $type, [ 'qr', 'web', 'website', 'pc' ], true ) ) {
				$type = self::TYPE_QR;
			} elseif ( in_array( $type, [ 'oauth', 'mp', 'official', 'mobile' ], true ) ) {
				$type = self::TYPE_OAUTH;
			}
			if ( !in_array( $type, [ self::TYPE_QR, self::TYPE_OAUTH ], true ) ) {
				continue;
			}

			$scope = trim( (string)( $spec['scope'] ?? '' ) );
			if ( $type === self::TYPE_QR ) {
				$scope = 'snsapi_login';
			} elseif ( !in_array( $scope, [ 'snsapi_userinfo', 'snsapi_base' ], true ) ) {
				$scope = 'snsapi_userinfo';
			}

			$key = (string)$rawKey;
			if ( $key === '' || ctype_digit( $key ) ) {
				$key = 'app' . $index;
			}
			$key = preg_replace( '/[^A-Za-z0-9_-]/', '', $key ) ?? '';
			if ( $key === '' ) {
				$key = 'app' . $index;
			}

			$baseKey = $key;
			$suffix = 2;
			while ( isset( $this->apps[$key] ) ) {
				$key = $baseKey . '_' . $suffix++;
			}

			$this->apps[$key] = [
				'key' => $key,
				'appid' => $appId,
				'secret' => $secret,
				'type' => $type,
				'scope' => $scope,
				'label' => trim( (string)( $spec['label'] ?? '' ) ),
				'redirect_uri' => trim( (string)( $spec['redirect_uri'] ?? '' ) ),
				'lang' => trim( (string)( $spec['lang'] ?? $config->get( 'WeChatLoginLanguage' ) ) ),
			];
		}
	}

	/**
	 * @return array<string,array> app key => normalised app definition
	 */
	public function getApps(): array {
		return $this->apps;
	}

	public function getApp( string $key ): ?array {
		return $this->apps[$key] ?? null;
	}

	public function getDefaultAppKey(): ?string {
		$key = array_key_first( $this->apps );
		return $key === null ? null : (string)$key;
	}

	public function getAppLabelKey( array $app ): string {
		$label = (string)( $app['label'] ?? '' );
		return $label !== '' ? $label : 'wechatlogin-button-label';
	}

	public function getRedirectUri( string $key ): string {
		$app = $this->getApp( $key );
		if ( $app !== null && $app['redirect_uri'] !== '' ) {
			return $app['redirect_uri'];
		}

		$global = trim( (string)$this->mainConfig->get( 'WeChatLoginRedirectUri' ) );
		if ( $global !== '' ) {
			return $global;
		}

		return SpecialPage::getTitleFor( 'WeChatLogin', 'callback' )
			->getFullURL( [], false, PROTO_CURRENT );
	}

	public function isCentralStore(): bool {
		return $this->storeMode === self::STORE_CENTRAL;
	}

	public function getStoreMode(): string {
		return $this->storeMode;
	}

	public function isCentralAuthLoaded(): bool {
		return $this->centralAuthLoaded;
	}

	public function autoCreate(): bool {
		return (bool)$this->mainConfig->get( 'WeChatLoginAutoCreate' );
	}

	public function getUsernameMode(): string {
		$mode = strtolower( trim( (string)$this->mainConfig->get( 'WeChatLoginUsernameMode' ) ) );
		if ( in_array( $mode, [ self::USERNAME_HASH, self::USERNAME_NICKNAME ], true ) ) {
			return $mode;
		}
		// Manual choice is the default and the safe fallback for unknown values:
		// it never invents a name the user did not ask for.
		return self::USERNAME_MANUAL;
	}

	public function getUsernamePrefix(): string {
		return trim( (string)$this->mainConfig->get( 'WeChatLoginUsernamePrefix' ) );
	}

	public function getUnionIdPolicy(): string {
		$policy = (string)$this->mainConfig->get( 'WeChatLoginUnionIdPolicy' );
		return in_array( $policy, [ self::UNIONID_PREFER, self::UNIONID_REQUIRE, self::UNIONID_IGNORE ], true )
			? $policy
			: self::UNIONID_PREFER;
	}

	public function allowLink(): bool {
		return (bool)$this->mainConfig->get( 'WeChatLoginAllowLink' );
	}

	public function allowUnlink(): bool {
		return (bool)$this->mainConfig->get( 'WeChatLoginAllowUnlink' );
	}

	public function useNicknameAsRealName(): bool {
		return (bool)$this->mainConfig->get( 'WeChatLoginUseNicknameAsRealName' );
	}

	public function getStateTtl(): int {
		$ttl = (int)$this->mainConfig->get( 'WeChatLoginStateTtl' );
		return max( 60, min( 3600, $ttl ) );
	}

	public function getHttpTimeout(): int {
		$timeout = (int)$this->mainConfig->get( 'WeChatLoginHttpTimeout' );
		return max( 1, min( 60, $timeout ) );
	}

	public function getLanguage(): string {
		$lang = trim( (string)$this->mainConfig->get( 'WeChatLoginLanguage' ) );
		return $lang !== '' ? $lang : 'zh_CN';
	}

	public function getSecretKey(): string {
		$key = (string)$this->mainConfig->get( MainConfigNames::SecretKey );
		return $key !== '' ? $key : 'wechatlogin-insecure-default-secret';
	}

}
