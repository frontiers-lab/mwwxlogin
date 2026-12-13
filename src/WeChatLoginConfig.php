<?php
/**
 * Configuration facade for the WeChatLogin extension.
 *
 * Normalises and validates $wgWeChatLogin* settings once, so the rest of the
 * code never has to deal with malformed administrator input.
 *
 * Every silent fallback (a skipped app, a corrected enum value, a clamped
 * number, ...) is logged as a warning with the configured value, so a typo
 * shows up in the WeChatLogin log channel instead of just making a button
 * disappear. The app secret is never logged.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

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

	/**
	 * Default button label message keys, per app type. The QR key is defined
	 * in i18n as wechatlogin-button-qr ("log in by scanning"); the official
	 * account key wechatlogin-button-official means "log in inside WeChat".
	 */
	private const LABEL_KEY_QR = 'wechatlogin-button-qr';
	private const LABEL_KEY_OAUTH = 'wechatlogin-button-official';
	private const LABEL_KEY_GENERIC = 'wechatlogin-button-label';

	/** Languages accepted by the WeChat userinfo endpoint. */
	private const LANG_ALIASES = [
		'zh_cn' => 'zh_CN',
		'zh-cn' => 'zh_CN',
		'zh_hans' => 'zh_CN',
		'zh-hans' => 'zh_CN',
		'zh' => 'zh_CN',
		'cn' => 'zh_CN',
		'zh_tw' => 'zh_TW',
		'zh-tw' => 'zh_TW',
		'zh_hant' => 'zh_TW',
		'zh-hant' => 'zh_TW',
		'zh_hk' => 'zh_TW',
		'zh-hk' => 'zh_TW',
		'tw' => 'zh_TW',
		'hk' => 'zh_TW',
		'en' => 'en',
		'en_us' => 'en',
		'en-us' => 'en',
	];

	private Config $mainConfig;
	private LoggerInterface $logger;

	/** @var array<string,array> */
	private array $apps = [];

	private string $storeMode;
	private bool $centralAuthLoaded;
	private string $usernameMode;
	private string $unionIdPolicy;
	private bool $autoCreate;
	private bool $allowLink;
	private bool $allowUnlink;
	private bool $useNicknameAsRealName;
	private int $stateTtl;
	private int $httpTimeout;
	private string $globalRedirectUri;
	private string $language;

	/** @var array<string,string> memoised getAppLabelKey() results */
	private array $labelKeyCache = [];

	/**
	 * @param Config $config
	 * @param bool $centralAuthLoaded
	 * @param LoggerInterface|null $logger Optional so existing callers and
	 *   unit tests that construct the config directly keep working; service
	 *   wiring always passes the WeChatLogin logger.
	 */
	public function __construct(
		Config $config,
		bool $centralAuthLoaded,
		?LoggerInterface $logger = null
	) {
		$this->mainConfig = $config;
		$this->centralAuthLoaded = $centralAuthLoaded;
		$this->logger = $logger ?? new NullLogger();

		$requestedMode = $this->normaliseEnum(
			$this->cfgGet( $config, 'WeChatLoginStore' ),
			[ self::STORE_AUTO, self::STORE_LOCAL, self::STORE_CENTRAL ],
			self::STORE_AUTO,
			'WeChatLoginStore'
		);
		if ( $requestedMode === self::STORE_AUTO ) {
			$this->storeMode = $centralAuthLoaded ? self::STORE_CENTRAL : self::STORE_LOCAL;
		} else {
			$this->storeMode = $requestedMode;
		}
		if ( $this->storeMode === self::STORE_CENTRAL && !$centralAuthLoaded ) {
			$this->warn(
				'WeChatLoginStore is "central" but CentralAuth is not loaded; '
				. 'WeChat login will fail until CentralAuth is installed or the '
				. 'store is changed to "local"'
			);
		}

		$this->usernameMode = $this->normaliseEnum(
			$this->cfgGet( $config, 'WeChatLoginUsernameMode' ),
			[ self::USERNAME_MANUAL, self::USERNAME_HASH, self::USERNAME_NICKNAME ],
			// Manual choice is the default and the safe fallback for unknown
			// values: it never invents a name the user did not ask for.
			self::USERNAME_MANUAL,
			'WeChatLoginUsernameMode'
		);
		$this->unionIdPolicy = $this->normaliseEnum(
			$this->cfgGet( $config, 'WeChatLoginUnionIdPolicy' ),
			[ self::UNIONID_PREFER, self::UNIONID_REQUIRE, self::UNIONID_IGNORE ],
			self::UNIONID_PREFER,
			'WeChatLoginUnionIdPolicy'
		);
		$this->autoCreate = $this->parseBool(
			$this->cfgGet( $config, 'WeChatLoginAutoCreate' ), 'WeChatLoginAutoCreate' );
		$this->allowLink = $this->parseBool(
			$this->cfgGet( $config, 'WeChatLoginAllowLink' ), 'WeChatLoginAllowLink' );
		$this->allowUnlink = $this->parseBool(
			$this->cfgGet( $config, 'WeChatLoginAllowUnlink' ), 'WeChatLoginAllowUnlink' );
		$this->useNicknameAsRealName = $this->parseBool(
			$this->cfgGet( $config, 'WeChatLoginUseNicknameAsRealName' ),
			'WeChatLoginUseNicknameAsRealName'
		);
		$this->stateTtl = $this->clampInt(
			$this->cfgGet( $config, 'WeChatLoginStateTtl' ), 60, 3600, 600, 'WeChatLoginStateTtl' );
		$this->httpTimeout = $this->clampInt(
			$this->cfgGet( $config, 'WeChatLoginHttpTimeout' ), 1, 60, 10, 'WeChatLoginHttpTimeout' );
		$this->language = $this->normaliseLang(
			$this->cfgGet( $config, 'WeChatLoginLanguage' ), 'WeChatLoginLanguage' );
		$this->globalRedirectUri = $this->validateRedirectUri(
			(string)( $this->cfgGet( $config, 'WeChatLoginRedirectUri' ) ?? '' ),
			'WeChatLoginRedirectUri'
		);

		$rawApps = $this->cfgGet( $config, 'WeChatLoginApps' );
		if ( $rawApps !== null && !is_array( $rawApps ) ) {
			$this->warn( 'WeChatLoginApps is not an array; no WeChat apps are configured', [
				'configuredType' => gettype( $rawApps ),
			] );
			$rawApps = [];
		}
		$rawApps = is_array( $rawApps ) ? $rawApps : [];

		$seenAppIds = [];
		$index = 0;
		foreach ( $rawApps as $rawKey => $spec ) {
			$index++;
			$rawKeyString = (string)$rawKey;
			if ( !is_array( $spec ) ) {
				$this->warn( 'Skipping WeChat app: definition is not an array', [
					'appKey' => $rawKeyString,
					'configuredType' => gettype( $spec ),
				] );
				continue;
			}

			$appId = trim( (string)( $spec['appid'] ?? '' ) );
			$rawSecret = (string)( $spec['secret'] ?? '' );
			$secret = trim( $rawSecret );
			if ( $appId === '' || $secret === '' ) {
				// An app without credentials cannot be used. Skip it instead of
				// rendering a button that can only fail. Never log the secret.
				$this->warn( 'Skipping WeChat app without credentials', [
					'appKey' => $rawKeyString,
					'missing' => $appId === '' ? 'appid' : 'secret',
				] );
				continue;
			}
			if ( $secret !== $rawSecret ) {
				$this->warn( 'WeChat app secret had surrounding whitespace; trimmed it', [
					'appKey' => $rawKeyString,
					'appid' => $appId,
				] );
			}
			if ( strlen( $appId ) > 64 ) {
				$this->warn( 'WeChat appid is longer than the 64-byte database column', [
					'appKey' => $rawKeyString,
					'appidLength' => strlen( $appId ),
				] );
			}

			$rawType = (string)( $spec['type'] ?? self::TYPE_QR );
			$type = strtolower( trim( $rawType ) );
			if ( in_array( $type, [ 'qr', 'web', 'website', 'pc' ], true ) ) {
				$type = self::TYPE_QR;
			} elseif ( in_array( $type, [ 'oauth', 'mp', 'official', 'mobile' ], true ) ) {
				$type = self::TYPE_OAUTH;
			}
			if ( !in_array( $type, [ self::TYPE_QR, self::TYPE_OAUTH ], true ) ) {
				$this->warn( 'Skipping WeChat app with unknown type', [
					'appKey' => $rawKeyString,
					'appid' => $appId,
					'configuredType' => $rawType,
				] );
				continue;
			}

			$rawScope = trim( (string)( $spec['scope'] ?? '' ) );
			$scope = strtolower( $rawScope );
			if ( $type === self::TYPE_QR ) {
				if ( $scope !== '' && $scope !== 'snsapi_login' ) {
					$this->warn( 'QR-connect WeChat app scope is forced to snsapi_login', [
						'appKey' => $rawKeyString,
						'appid' => $appId,
						'configuredScope' => $rawScope,
					] );
				}
				$scope = 'snsapi_login';
			} elseif ( $scope === '' ) {
				$scope = 'snsapi_userinfo';
			} elseif ( !in_array( $scope, [ 'snsapi_userinfo', 'snsapi_base' ], true ) ) {
				$this->warn(
					'Unknown WeChat app scope; falling back to snsapi_userinfo '
					. '(which requests more profile data than snsapi_base)',
					[
						'appKey' => $rawKeyString,
						'appid' => $appId,
						'configuredScope' => $rawScope,
					]
				);
				$scope = 'snsapi_userinfo';
			}

			$key = $rawKeyString;
			if ( $key === '' || ctype_digit( $key ) ) {
				$key = 'app' . $index;
			}
			$sanitisedKey = preg_replace( '/[^A-Za-z0-9_-]/', '', $key ) ?? '';
			if ( $sanitisedKey !== $key ) {
				$this->warn( 'WeChat app key contained unsupported characters; sanitised it', [
					'appKey' => $rawKeyString,
					'sanitisedKey' => $sanitisedKey,
				] );
				$key = $sanitisedKey;
			}
			if ( $key === '' ) {
				$key = 'app' . $index;
			}

			$baseKey = $key;
			$suffix = 2;
			while ( isset( $this->apps[$key] ) ) {
				$key = $baseKey . '_' . $suffix++;
			}
			if ( $key !== $baseKey ) {
				$this->warn( 'Duplicate WeChat app key after sanitising; renamed it', [
					'appKey' => $rawKeyString,
					'renamedKey' => $key,
				] );
			}

			if ( isset( $seenAppIds[$appId] ) ) {
				// Two keys for one appid render two buttons sharing the same
				// (appid, openid) mapping rows; the manage page can only show
				// one of them. Keep both (removing one could break existing
				// links) but make the conflict visible.
				$this->warn(
					'Duplicate WeChat appid configured under multiple app keys; '
					. 'the apps will share identity mappings',
					[
						'appKey' => $key,
						'firstAppKey' => $seenAppIds[$appId],
						'appid' => $appId,
					]
				);
			} else {
				$seenAppIds[$appId] = $key;
			}

			$appLang = array_key_exists( 'lang', $spec ) && trim( (string)$spec['lang'] ) !== ''
				? $this->normaliseLang( $spec['lang'], 'lang of WeChat app ' . $key )
				: $this->language;

			$this->apps[$key] = [
				'key' => $key,
				'appid' => $appId,
				'secret' => $secret,
				'type' => $type,
				'scope' => $scope,
				'label' => trim( (string)( $spec['label'] ?? '' ) ),
				'redirect_uri' => $this->validateRedirectUri(
					(string)( $spec['redirect_uri'] ?? '' ),
					'redirect_uri of WeChat app ' . $key
				),
				'lang' => $appLang,
			];
		}

		if ( count( $this->apps ) > 1 && $this->unionIdPolicy === self::UNIONID_PREFER ) {
			// With several apps, "prefer" can silently create a second account
			// when one app does not return a unionid. "require" fails closed.
			$this->warn(
				'Multiple WeChat apps are configured with unionIdPolicy "prefer"; '
				. 'consider "require" so a missing unionid cannot create a '
				. 'duplicate account'
			);
		}

		if ( $this->usernameMode !== self::USERNAME_MANUAL && !$this->hasSecretKey() ) {
			$this->warn(
				'$wgSecretKey is empty but the hash/nickname username mode needs '
				. 'it to derive unpredictable usernames; generated-name logins '
				. 'will fail until it is set'
			);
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

	/**
	 * First configured app key, if any. Currently only used by tests; the
	 * special page picks a single app itself. Kept as a small public helper
	 * rather than duplicating array_key_first() in callers.
	 */
	public function getDefaultAppKey(): ?string {
		$key = array_key_first( $this->apps );
		return $key === null ? null : (string)$key;
	}

	/**
	 * Button label message key for an app: the configured label when it is an
	 * existing message key, otherwise a per-type default (QR scan vs. inside
	 * WeChat) so multiple apps are distinguishable without configuration.
	 */
	public function getAppLabelKey( array $app ): string {
		$type = (string)( $app['type'] ?? '' );
		if ( $type === self::TYPE_QR ) {
			$default = self::LABEL_KEY_QR;
		} elseif ( $type === self::TYPE_OAUTH ) {
			$default = self::LABEL_KEY_OAUTH;
		} else {
			$default = self::LABEL_KEY_GENERIC;
		}

		$label = trim( (string)( $app['label'] ?? '' ) );
		if ( $label === '' ) {
			return $default;
		}

		$cacheKey = $type . "\0" . $label;
		if ( isset( $this->labelKeyCache[$cacheKey] ) ) {
			return $this->labelKeyCache[$cacheKey];
		}

		$exists = true;
		try {
			$exists = ( new Message( $label ) )->exists();
		} catch ( \Throwable $e ) {
			// A broken message cache must not break the login form; keep the
			// configured label and let the missing-message marker show.
			$this->warn( 'Could not check whether the WeChat app label message exists', [
				'appKey' => (string)( $app['key'] ?? '' ),
				'label' => $label,
				'exceptionClass' => get_class( $e ),
			] );
		}

		if ( !$exists ) {
			$this->warn(
				'WeChat app label is not an existing message key; using the '
				. 'default label for the app type',
				[
					'appKey' => (string)( $app['key'] ?? '' ),
					'label' => $label,
					'fallbackLabel' => $default,
				]
			);
			$label = $default;
		}

		$this->labelKeyCache[$cacheKey] = $label;
		return $label;
	}

	public function getRedirectUri( string $key ): string {
		$app = $this->getApp( $key );
		if ( $app !== null && $app['redirect_uri'] !== '' ) {
			return $app['redirect_uri'];
		}

		if ( $this->globalRedirectUri !== '' ) {
			return $this->globalRedirectUri;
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
		return $this->autoCreate;
	}

	public function getUsernameMode(): string {
		return $this->usernameMode;
	}

	public function getUsernamePrefix(): string {
		return trim( (string)( $this->cfgGet( $this->mainConfig, 'WeChatLoginUsernamePrefix' ) ?? '' ) );
	}

	public function getUnionIdPolicy(): string {
		return $this->unionIdPolicy;
	}

	public function allowLink(): bool {
		return $this->allowLink;
	}

	public function allowUnlink(): bool {
		return $this->allowUnlink;
	}

	public function useNicknameAsRealName(): bool {
		return $this->useNicknameAsRealName;
	}

	public function getStateTtl(): int {
		return $this->stateTtl;
	}

	public function getHttpTimeout(): int {
		return $this->httpTimeout;
	}

	public function hasSecretKey(): bool {
		return trim( (string)( $this->cfgGet( $this->mainConfig, MainConfigNames::SecretKey ) ?? '' ) ) !== '';
	}

	/**
	 * Key for the HMAC that makes generated (hash/nickname mode) usernames
	 * unpredictable.
	 *
	 * Returns '' when $wgSecretKey is empty instead of falling back to a
	 * known constant (which would make generated names pre-registerable).
	 * Callers must fail closed on '' / hasSecretKey() === false and must
	 * never use '' as an HMAC key; WeChatLoginAccountManager::prepareNewAccount()
	 * does exactly that, returning wechatlogin-error-invalid-config. This is
	 * only consulted on the generated-name path, so manual mode (the default)
	 * is unaffected by a missing secret key.
	 */
	public function getSecretKey(): string {
		$key = (string)( $this->cfgGet( $this->mainConfig, MainConfigNames::SecretKey ) ?? '' );
		if ( trim( $key ) === '' ) {
			$this->logger->error(
				'WeChatLogin: $wgSecretKey is empty; generated usernames '
				. 'cannot be derived safely'
			);
			return '';
		}
		return $key;
	}

	/**
	 * Read a config value, returning null when the key is absent.
	 * HashConfig::get() throws for missing keys, and tests (and only tests)
	 * construct this class with partial configs; production always has the
	 * extension.json defaults.
	 */
	private function cfgGet( Config $config, string $name ) {
		return $config->has( $name ) ? $config->get( $name ) : null;
	}

	private function warn( string $message, array $context = [] ): void {
		$this->logger->warning( 'WeChatLogin config: ' . $message, $context );
	}

	/**
	 * Trim + lowercase an enum setting; unknown values warn and fall back.
	 * A null value (key absent, e.g. a partial test config) uses the default
	 * silently, since extension.json supplies defaults in production.
	 */
	private function normaliseEnum( $value, array $allowed, string $default, string $name ): string {
		if ( $value === null ) {
			return $default;
		}
		$normalised = strtolower( trim( (string)$value ) );
		if ( in_array( $normalised, $allowed, true ) ) {
			return $normalised;
		}
		$this->warn( 'Unknown value; falling back to the default', [
			'setting' => $name,
			'configuredValue' => (string)$value,
			'fallbackValue' => $default,
			'allowedValues' => implode( ', ', $allowed ),
		] );
		return $default;
	}

	/**
	 * Parse a boolean setting. Strings such as "false", "0" and "no" are
	 * false (a plain (bool) cast would make them true); unrecognised strings
	 * warn and are treated as false so a typo fails closed.
	 */
	private function parseBool( $value, string $name ): bool {
		if ( $value === null || is_bool( $value ) ) {
			return (bool)$value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value != 0;
		}
		$normalised = strtolower( trim( (string)$value ) );
		if ( in_array( $normalised, [ '1', 'true', 'yes', 'on' ], true ) ) {
			return true;
		}
		if ( in_array( $normalised, [ '0', 'false', 'no', 'off', '' ], true ) ) {
			return false;
		}
		$this->warn( 'Unrecognised boolean value; treating it as false', [
			'setting' => $name,
			'configuredValue' => (string)$value,
		] );
		return false;
	}

	private function clampInt( $value, int $min, int $max, int $default, string $name ): int {
		if ( $value === null ) {
			return $default;
		}
		if ( !is_numeric( $value ) ) {
			$this->warn( 'Non-numeric value; using the default', [
				'setting' => $name,
				'configuredValue' => (string)$value,
				'fallbackValue' => $default,
			] );
			return $default;
		}
		$intValue = (int)$value;
		$clamped = max( $min, min( $max, $intValue ) );
		if ( $clamped !== $intValue ) {
			$this->warn( 'Value out of range; clamped it', [
				'setting' => $name,
				'configuredValue' => $intValue,
				'clampedValue' => $clamped,
				'allowedRange' => $min . '-' . $max,
			] );
		}
		return $clamped;
	}

	/**
	 * Normalise a WeChat language code (zh_CN, zh_TW or en). Unknown values
	 * warn and fall back to zh_CN; empty means unset and also gives zh_CN.
	 */
	private function normaliseLang( $value, string $name ): string {
		if ( $value === null || trim( (string)$value ) === '' ) {
			return 'zh_CN';
		}
		$normalised = strtolower( trim( (string)$value ) );
		if ( isset( self::LANG_ALIASES[$normalised] ) ) {
			return self::LANG_ALIASES[$normalised];
		}
		$this->warn( 'Unknown WeChat language; falling back to zh_CN', [
			'setting' => $name,
			'configuredValue' => (string)$value,
			'allowedValues' => 'zh_CN, zh_TW, en',
		] );
		return 'zh_CN';
	}

	/**
	 * Validate a configured redirect URI. Returns '' (meaning: use the next
	 * fallback) for anything that is not an absolute http(s) URL, and warns
	 * about plain http, which would expose the authorization code in transit.
	 */
	private function validateRedirectUri( string $uri, string $name ): string {
		$uri = trim( $uri );
		if ( $uri === '' ) {
			return '';
		}
		$parts = parse_url( $uri );
		$scheme = is_array( $parts ) ? strtolower( (string)( $parts['scheme'] ?? '' ) ) : '';
		$host = is_array( $parts ) ? (string)( $parts['host'] ?? '' ) : '';
		if ( !in_array( $scheme, [ 'https', 'http' ], true )
			|| $host === ''
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['fragment'] )
			|| preg_match( '/\s/', $uri ) === 1
		) {
			$this->warn( 'Invalid redirect URI; ignoring it and using the default callback', [
				'setting' => $name,
				'configuredValue' => $uri,
			] );
			return '';
		}
		if ( $scheme === 'http' ) {
			$this->warn(
				'Redirect URI uses plain http; the authorization code will be '
				. 'sent unencrypted. Use https in production',
				[
					'setting' => $name,
					'configuredValue' => $uri,
				]
			);
		}
		return $uri;
	}

}
