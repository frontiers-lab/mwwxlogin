<?php
/**
 * i18n consistency checks (no MediaWiki installation needed):
 *
 *  1. Every i18n/*.json file (auto-discovered) has the same message keys as
 *     en.json and no empty values.
 *  2. Parameter placeholders ($1, $2, ...) match en.json in every language
 *     (qqq.json is translator documentation and is exempt).
 *  3. Every message key referenced from src/ or extension.json exists in
 *     en.json, so a typo'd key fails here instead of rendering ⧼key⧽.
 *  4. Every key in en.json is referenced somewhere, so dead keys are caught
 *     (with a small allowlist for keys used by MediaWiki itself).
 *
 * Run with: php tests/lint/check-i18n.php
 *
 * @license GPL-2.0-or-later
 */

$root = dirname( __DIR__, 2 );
$dir = $root . '/i18n';
$errors = [];

// Keys that look like message keys in src/ but are not messages.
$nonMessageLiterals = [
	// Edit-token salts for the link/unlink forms (SpecialWeChatLogin).
	'wechatlogin-unlink',
	'wechatlogin-link',
	// Query parameter flagging the restart notice (Hooks/Special).
	'wechatlogin-notice',
	// Sentinel for the removed hard-coded HMAC fallback
	// (WeChatLoginAccountManager::hasUsableSecretKey()).
	'wechatlogin-insecure-default-secret',
];

// en.json keys that are legitimately not referenced from src/.
// wechatlogin-name / wechatlogin-desc are picked up from extension.json
// (namemsg/descriptionmsg) below; list further keys here with a reason if
// MediaWiki or administrator configuration references them by name.
$unreferencedAllowlist = [
	// Default label an administrator may set explicitly in $wgWeChatLoginApps;
	// also the generic fallback in WeChatLoginConfig.
	'wechatlogin-button-label',
	'wechatlogin-button-official',
];

$files = glob( $dir . '/*.json' ) ?: [];
sort( $files );
if ( $files === [] ) {
	fwrite( STDERR, "no i18n files found in $dir\n" );
	exit( 1 );
}

$sets = [];
foreach ( $files as $path ) {
	$file = basename( $path );
	$raw = file_get_contents( $path );
	if ( $raw === false ) {
		fwrite( STDERR, "cannot read $file\n" );
		exit( 1 );
	}
	$data = json_decode( $raw, true );
	if ( !is_array( $data ) ) {
		fwrite( STDERR, "$file: invalid JSON\n" );
		exit( 1 );
	}
	unset( $data['@metadata'] );
	$sets[$file] = $data;

	foreach ( $data as $key => $value ) {
		if ( !is_string( $value ) || trim( $value ) === '' ) {
			$errors[] = "$file: empty value for $key";
		}
	}
}

if ( !isset( $sets['en.json'] ) ) {
	fwrite( STDERR, "en.json is missing; it is the reference language\n" );
	exit( 1 );
}
$reference = $sets['en.json'];

// 1. Key parity with en.json.
foreach ( $sets as $file => $data ) {
	if ( $file === 'en.json' ) {
		continue;
	}
	foreach ( array_keys( $reference ) as $key ) {
		if ( !array_key_exists( $key, $data ) ) {
			$errors[] = "$file: missing $key";
		}
	}
	foreach ( array_keys( $data ) as $key ) {
		if ( !array_key_exists( $key, $reference ) ) {
			$errors[] = "$file: key $key is not in en.json";
		}
	}
}

// 2. Placeholder consistency ($1..$9), qqq exempt (documentation prose).
$placeholders = static function ( string $value ): array {
	preg_match_all( '/\$[1-9]/', $value, $matches );
	$found = array_values( array_unique( $matches[0] ) );
	sort( $found );
	return $found;
};
foreach ( $sets as $file => $data ) {
	if ( $file === 'en.json' || $file === 'qqq.json' ) {
		continue;
	}
	foreach ( $reference as $key => $enValue ) {
		if ( !isset( $data[$key] ) || !is_string( $data[$key] ) ) {
			continue;
		}
		$expected = $placeholders( $enValue );
		$actual = $placeholders( $data[$key] );
		if ( $expected !== $actual ) {
			$errors[] = "$file: placeholders for $key are ["
				. implode( ', ', $actual ) . '], en.json has ['
				. implode( ', ', $expected ) . ']';
		}
	}
}

// 3+4. Referenced keys from src/ and extension.json.
$referenced = [];
$scan = static function ( string $path ) use ( &$referenced ): void {
	$content = file_get_contents( $path );
	if ( $content === false ) {
		return;
	}
	if ( preg_match_all( "/'(wechatlogin-[a-z0-9-]+)'/", $content, $matches ) ) {
		foreach ( $matches[1] as $key ) {
			$referenced[$key] = true;
		}
	}
	if ( preg_match_all( '/"(wechatlogin-[a-z0-9-]+)"/', $content, $matches ) ) {
		foreach ( $matches[1] as $key ) {
			$referenced[$key] = true;
		}
	}
};

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS )
);
foreach ( $iterator as $fileInfo ) {
	if ( $fileInfo->isFile() && $fileInfo->getExtension() === 'php' ) {
		$scan( $fileInfo->getPathname() );
	}
}
// extension.json: namemsg/descriptionmsg and any message keys named in
// config descriptions count as references.
$scan( $root . '/extension.json' );

foreach ( array_keys( $referenced ) as $key ) {
	if ( in_array( $key, $nonMessageLiterals, true ) ) {
		continue;
	}
	if ( !array_key_exists( $key, $reference ) ) {
		$errors[] = "src/ or extension.json references missing message key $key";
	}
}

foreach ( array_keys( $reference ) as $key ) {
	if ( !isset( $referenced[$key] )
		&& !in_array( $key, $unreferencedAllowlist, true )
	) {
		$errors[] = "en.json key $key is not referenced from src/ or "
			. 'extension.json (dead key? add it to the allowlist in '
			. 'check-i18n.php with a reason if it is used by name elsewhere)';
	}
}

if ( $errors ) {
	fwrite( STDERR, implode( "\n", $errors ) . "\n" );
	exit( 1 );
}

echo 'i18n checks ok (' . count( $reference ) . ' keys, '
	. count( $sets ) . " languages)\n";
