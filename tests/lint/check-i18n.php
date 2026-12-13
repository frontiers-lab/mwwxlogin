<?php
/**
 * Check that all i18n files have the same message keys and no empty values.
 *
 * Run with: php tests/lint/check-i18n.php
 *
 * @license GPL-2.0-or-later
 */

$dir = dirname( __DIR__, 2 ) . '/i18n';
$files = [ 'en.json', 'qqq.json', 'zh-hans.json', 'zh-hant.json' ];
$sets = [];
$errors = [];

foreach ( $files as $file ) {
	$path = $dir . '/' . $file;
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

$allKeys = [];
foreach ( $sets as $data ) {
	$allKeys = array_merge( $allKeys, array_keys( $data ) );
}
$allKeys = array_unique( $allKeys );

foreach ( $allKeys as $key ) {
	foreach ( $files as $file ) {
		if ( !array_key_exists( $key, $sets[$file] ) ) {
			$errors[] = "$file: missing $key";
		}
	}
}

if ( $errors ) {
	fwrite( STDERR, implode( "\n", $errors ) . "\n" );
	exit( 1 );
}

echo "i18n parity ok (" . count( $allKeys ) . " keys)\n";
