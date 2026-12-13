<?php
/**
 * Standalone smoke test for the parts of WeChatLogin that do not need a
 * MediaWiki installation: config normalisation, authorize URL construction and
 * username generation.
 *
 * Run with: php tests/manual/smoke.php
 *
 * Positioning: this is a no-MediaWiki smoke check for environments without a
 * wiki checkout (it stubs the handful of MediaWiki classes the tested code
 * touches). The PHPUnit tests in tests/phpunit are the authoritative suite
 * and cover the same behaviour plus database/client/state flows; the overlap
 * here is deliberate but kept minimal, so when behaviour changes, update
 * PHPUnit first and only mirror the change here if the smoke path breaks.
 * This file is not autoloaded by MediaWiki.
 */

namespace MediaWiki\Config {
	interface Config {
		public function get( $name );
		public function has( $name );
	}
}

namespace MediaWiki\SpecialPage {
	class SpecialPage {
		public static function getTitleFor( $name, $subpage = false, $fragment = '' ) {
			return new class {
				public function getFullURL( $query = [], $str = false, $protocol = null ) {
					return 'https://example.org/wiki/Special:WeChatLogin/callback';
				}
			};
		}
	}
}

namespace MediaWiki\Message {
	class Message {
		private string $key;
		private array $params;

		public function __construct( $key, array $params = [] ) {
			$this->key = is_object( $key ) ? (string)$key : (string)$key;
			$this->params = $params;
		}

		public function text() {
			return $this->key;
		}

		public function getKey() {
			return $this->key;
		}

		public static function newFromKey( $key, ...$params ) {
			return new self( $key, $params );
		}

		public function exists() {
			// Approximation of the real message-cache lookup: only
			// well-formed wechatlogin-* keys count as existing.
			return preg_match( '/^wechatlogin-[a-z0-9-]+$/', $this->key ) === 1;
		}
	}
}

namespace Psr\Log {
	interface LoggerInterface {
		public function warning( $message, array $context = [] );
		public function error( $message, array $context = [] );
		public function info( $message, array $context = [] );
	}

	class NullLogger implements LoggerInterface {
		public function warning( $message, array $context = [] ) {
		}
		public function error( $message, array $context = [] ) {
		}
		public function info( $message, array $context = [] ) {
		}
	}
}

namespace MediaWiki\Http {
	class HttpRequestFactory {
	}
}

namespace MediaWiki\User {
	class User {
	}
	class UserFactory {
	}
	class UserIdentityLookup {
		public function getUserIdentityByName( $name, $flags = 0 ) {
			return null;
		}
	}
	class UserNameUtils {
		public const RIGOR_USABLE = 'usable';

		public function isUsable( string $name ): bool {
			return $name !== '';
		}

		public function isCreatable( string $name ): bool {
			return $name !== '' && strpos( $name, '@' ) === false;
		}

		public function getCanonical( string $name, string $validate = self::RIGOR_USABLE ) {
			return ucfirst( $name );
		}
	}
}

namespace MediaWiki\Parser {
	class Sanitizer {
		public static function stripAllTags( string $html ): string {
			return strip_tags( $html );
		}
	}
}

namespace MediaWiki\WikiMap {
	class WikiMap {
		public static function getCurrentWikiId() {
			return 'testwiki';
		}
	}
}

namespace Wikimedia\Rdbms {
	class IDBAccessObject {
		public const READ_LATEST = 1;
	}
	class IConnectionProvider {
	}
	class IDatabase {
	}
	class IReadableDatabase {
	}
	class LBFactory {
	}
}

namespace MediaWiki {
	class MainConfigNames {
		public const SecretKey = 'SecretKey';
	}
	class MediaWikiServices {
	}
}

namespace MediaWiki\Extension\WeChatLogin {
	class WeChatLoginStore {
	}
}

namespace {
	define( 'PROTO_CURRENT', '' );

	if ( !class_exists( 'StatusValue' ) ) {
		class StatusValue {
			private array $errors = [];
			private $value = null;

			public static function newFatal( $key, array $params = [] ): self {
				$status = new self();
				$status->errors[] = (string)$key;
				return $status;
			}

			public static function newGood( $value = null ): self {
				$status = new self();
				$status->value = $value;
				return $status;
			}

			public function isOK(): bool {
				return $this->errors === [];
			}

			public function getValue() {
				return $this->value;
			}
		}
	}

	$base = dirname( __DIR__, 2 ) . '/src/';
	require_once $base . 'WeChatLoginConfig.php';
	require_once $base . 'WeChatLoginIdentity.php';
	require_once $base . 'WeChatLoginClient.php';
	require_once $base . 'WeChatLoginAccountManager.php';

	class FakeConfig implements \MediaWiki\Config\Config {
		private array $values;
		public function __construct( array $values ) {
			$this->values = $values;
		}
		public function get( $name ) {
			return $this->values[$name] ?? null;
		}
		public function has( $name ) {
			return array_key_exists( $name, $this->values );
		}
	}

	function check( bool $condition, string $label ): void {
		if ( !$condition ) {
			fwrite( STDERR, "FAIL: $label\n" );
			exit( 1 );
		}
		echo "ok: $label\n";
	}

	$configValues = [
		'WeChatLoginStore' => 'local',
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
		'WeChatLoginAutoCreate' => true,
		'WeChatLoginUsernameMode' => 'hash',
		'WeChatLoginUsernamePrefix' => 'Wx',
		'WeChatLoginUnionIdPolicy' => 'prefer',
		'WeChatLoginAllowLink' => true,
		'WeChatLoginAllowUnlink' => true,
		'WeChatLoginUseNicknameAsRealName' => false,
		'WeChatLoginRedirectUri' => 'https://example.org/wiki/Special:WeChatLogin/callback',
		'WeChatLoginStateTtl' => 600,
		'WeChatLoginHttpTimeout' => 10,
		'WeChatLoginLanguage' => 'zh_CN',
		'SecretKey' => 'test-secret',
	];

	$config = new \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig(
		new FakeConfig( $configValues ), false
	);
	$web = $config->getApp( 'web' );
	$mp = $config->getApp( 'mp' );
	check( $web !== null && $web['type'] === 'qrconnect', 'website app normalised to qrconnect' );
	check( $web['scope'] === 'snsapi_login', 'website scope is snsapi_login' );
	check( $mp !== null && $mp['type'] === 'oauth2', 'mp app normalised to oauth2' );
	check( $mp['scope'] === 'snsapi_userinfo', 'mp default scope is userinfo' );

	$client = new \MediaWiki\Extension\WeChatLogin\WeChatLoginClient(
		new \MediaWiki\Http\HttpRequestFactory(),
		$config,
		new \Psr\Log\NullLogger()
	);
	$url = $client->getAuthorizeUrl( 'web', 'abc123' );
	check( str_contains( $url, 'connect/qrconnect' ), 'qrconnect endpoint' );
	check( str_contains( $url, 'appid=wx-web' ), 'qrconnect appid' );
	check( str_contains( $url, 'state=abc123' ), 'qrconnect state' );
	check( str_ends_with( $url, '#wechat_redirect' ), 'qrconnect fragment' );

	$manager = new \MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager(
		$config,
		new \MediaWiki\Extension\WeChatLogin\WeChatLoginStore(),
		new \MediaWiki\User\UserFactory(),
		new \MediaWiki\User\UserIdentityLookup(),
		new \MediaWiki\User\UserNameUtils(),
		new \Psr\Log\NullLogger()
	);

	$identity = new \MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity(
		'wx-web', 'openid-1', 'union-1', 'Alice'
	);
	$name1 = $manager->generateUsername( $identity );
	$name2 = $manager->generateUsername( $identity );
	check( $name1 === $name2, 'hash username is deterministic' );
	check( preg_match( '/^Wx[0-9a-f]{24}$/', $name1 ) === 1, 'hash username shape' );
	check( str_starts_with( $name1, 'Wx' ), 'hash username prefix' );

	$configValues['WeChatLoginUsernameMode'] = 'nickname';
	$configValues['WeChatLoginUsernamePrefix'] = '';
	$nicknameConfig = new \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig(
		new FakeConfig( $configValues ), false
	);
	$nicknameManager = new \MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager(
		$nicknameConfig,
		new \MediaWiki\Extension\WeChatLogin\WeChatLoginStore(),
		new \MediaWiki\User\UserFactory(),
		new \MediaWiki\User\UserIdentityLookup(),
		new \MediaWiki\User\UserNameUtils(),
		new \Psr\Log\NullLogger()
	);
	$nickname = $nicknameManager->generateUsername(
		new \MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity(
			'wx-web', 'openid-1', 'union-1', '<b>Alice</b>'
		)
	);
	check( preg_match( '/^Alice [0-9a-f]{16}$/', $nickname ) === 1, 'nickname username shape' );

	$manualConfig = new \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig(
		new FakeConfig( [ 'WeChatLoginUsernameMode' => 'manual' ] + $configValues ), false
	);
	$manualManager = new \MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager(
		$manualConfig,
		new \MediaWiki\Extension\WeChatLogin\WeChatLoginStore(),
		new \MediaWiki\User\UserFactory(),
		new \MediaWiki\User\UserIdentityLookup(),
		new \MediaWiki\User\UserNameUtils(),
		new \Psr\Log\NullLogger()
	);
	check( $manualConfig->getUsernameMode() === 'manual', 'manual mode is recognised' );
	$valid = $manualManager->validateChosenUsername( 'alice' );
	check( $valid->isOK() && $valid->getValue() === 'Alice', 'manual username canonicalised' );
	$invalid = $manualManager->validateChosenUsername( 'alice@example' );
	check( !$invalid->isOK(), 'manual username rejects invalid characters' );
	check(
		$manualManager->suggestUsername(
			new \MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity( 'wx-web', 'openid-1', 'union-1', '<b>Alice</b>' )
		) === 'Alice',
		'nickname suggestion is sanitised'
	);

	// Config hardening: enum case/whitespace, string booleans, per-type
	// default labels, and empty-$wgSecretKey handling.
	$hardened = new \MediaWiki\Extension\WeChatLogin\WeChatLoginConfig(
		new FakeConfig( [
			'WeChatLoginUnionIdPolicy' => ' REQUIRE ',
			'WeChatLoginAutoCreate' => 'false',
			'WeChatLoginAllowLink' => 'no',
			'SecretKey' => '',
		] + $configValues ),
		false
	);
	check( $hardened->getUnionIdPolicy() === 'require', 'unionid policy trim/lowercase' );
	check( $hardened->autoCreate() === false, 'string "false" parses as false' );
	check( $hardened->allowLink() === false, 'string "no" parses as false' );
	check( $hardened->getSecretKey() === '', 'empty SecretKey gives empty key, no constant fallback' );
	check( $hardened->hasSecretKey() === false, 'hasSecretKey reports empty SecretKey' );
	check(
		$hardened->getAppLabelKey( $hardened->getApp( 'web' ) ) === 'wechatlogin-button-qr',
		'qrconnect default label is the QR key'
	);
	check(
		$hardened->getAppLabelKey( $hardened->getApp( 'mp' ) ) === 'wechatlogin-button-official',
		'oauth2 default label is the official-account key'
	);
	check(
		$hardened->getAppLabelKey( [ 'type' => 'qrconnect', 'label' => 'not a message key' ] )
			=== 'wechatlogin-button-qr',
		'free-text label falls back to the type default'
	);

	echo "smoke test passed\n";
}
