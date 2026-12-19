<?php
/**
 * CLI self-test for WPSCB_AM_Verifier. Run: php addons/wpscb-addon-manager/tests/verifier-test.php
 *
 * Uses a throwaway Ed25519 key pair; needs no WordPress (minimal stubs below).
 *
 * @package WPSCB_Addon_Manager
 */

// phpcs:disable -- Standalone CLI test with WordPress stubs.

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
}
function __( $text, $domain = 'default' ) {
	return $text;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

require dirname( __DIR__ ) . '/includes/class-wpscb-am-verifier.php';

if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	fwrite( STDERR, "SKIP: ext-sodium is not available.\n" );
	exit( 0 );
}

$kp      = sodium_crypto_sign_keypair();
$secret  = sodium_crypto_sign_secretkey( $kp );
$public  = base64_encode( sodium_crypto_sign_publickey( $kp ) );
$other   = base64_encode( sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) );
$tmp     = tempnam( sys_get_temp_dir(), 'wpscb-am-test' );
file_put_contents( $tmp, 'PK fake zip content ' . random_bytes( 32 ) );
$sha     = hash_file( 'sha256', $tmp );
$slug    = 'wpscb-telegram';
$version = '1.0.0';
$sig     = base64_encode( sodium_crypto_sign_detached( "$slug|$version|$sha", $secret ) );
$entry   = array(
	'slug'      => $slug,
	'version'   => $version,
	'sha256'    => $sha,
	'signature' => $sig,
);

$failures = 0;
$count    = 0;

/**
 * Asserts a verifier result.
 *
 * @param string      $name     Test name.
 * @param mixed       $result   true or WP_Error.
 * @param string|true $expected true or the expected error code.
 */
function wpscb_am_check( $name, $result, $expected ) {
	global $failures, $count;
	++$count;
	$got = true === $result ? true : ( $result instanceof WP_Error ? $result->get_error_code() : var_export( $result, true ) );
	if ( $got === $expected ) {
		echo "ok   - $name\n";
		return;
	}
	++$failures;
	echo "FAIL - $name: expected " . var_export( $expected, true ) . ', got ' . var_export( $got, true ) . "\n";
}

// Good package.
wpscb_am_check( 'good signature and hash', WPSCB_AM_Verifier::verify_package( $tmp, $entry, $public ), true );
wpscb_am_check( 'signature alone verifies', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, $sig, $public ), true );

// Bad signatures.
$bad_sig = base64_encode( sodium_crypto_sign_detached( "$slug|9.9.9|$sha", $secret ) );
wpscb_am_check( 'signature over another version', WPSCB_AM_Verifier::verify_package( $tmp, array_merge( $entry, array( 'signature' => $bad_sig ) ), $public ), 'wpscb_am_signature_mismatch' );
wpscb_am_check( 'signature checked with another key', WPSCB_AM_Verifier::verify_package( $tmp, $entry, $other ), 'wpscb_am_signature_mismatch' );
$raw      = base64_decode( $sig );
$raw[0]   = chr( ord( $raw[0] ) ^ 1 );
wpscb_am_check( 'flipped signature bit', WPSCB_AM_Verifier::verify_package( $tmp, array_merge( $entry, array( 'signature' => base64_encode( $raw ) ) ), $public ), 'wpscb_am_signature_mismatch' );
wpscb_am_check( 'other slug', WPSCB_AM_Verifier::verify_package( $tmp, array_merge( $entry, array( 'slug' => 'wpscb-evil' ) ), $public ), 'wpscb_am_signature_mismatch' );

// Wrong hash.
$wrong_sha = hash( 'sha256', 'something else' );
$wrong_sig = base64_encode( sodium_crypto_sign_detached( "$slug|$version|$wrong_sha", $secret ) );
wpscb_am_check( 'file does not match a validly signed hash', WPSCB_AM_Verifier::verify_package( $tmp, array_merge( $entry, array( 'sha256' => $wrong_sha, 'signature' => $wrong_sig ) ), $public ), 'wpscb_am_hash_mismatch' );
wpscb_am_check( 'hash changed without re-signing', WPSCB_AM_Verifier::verify_package( $tmp, array_merge( $entry, array( 'sha256' => $wrong_sha ) ), $public ), 'wpscb_am_signature_mismatch' );
wpscb_am_check( 'upper-case hash rejected', WPSCB_AM_Verifier::verify_hash( $tmp, strtoupper( $sha ) ), 'wpscb_am_bad_hash' );
wpscb_am_check( 'short hash rejected', WPSCB_AM_Verifier::verify_hash( $tmp, substr( $sha, 0, 63 ) ), 'wpscb_am_bad_hash' );
wpscb_am_check( 'missing file', WPSCB_AM_Verifier::verify_hash( $tmp . '.missing', $sha ), 'wpscb_am_no_file' );
file_put_contents( $tmp, 'tampered', FILE_APPEND );
wpscb_am_check( 'tampered file', WPSCB_AM_Verifier::verify_package( $tmp, $entry, $public ), 'wpscb_am_hash_mismatch' );

// Malformed base64.
wpscb_am_check( 'signature with invalid characters', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, '!!' . substr( $sig, 2 ), $public ), 'wpscb_am_bad_signature' );
wpscb_am_check( 'signature with whitespace', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, ' ' . $sig, $public ), 'wpscb_am_bad_signature' );
wpscb_am_check( 'signature without padding', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, rtrim( $sig, '=' ), $public ), 'wpscb_am_bad_signature' );
wpscb_am_check( 'truncated signature', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, base64_encode( substr( base64_decode( $sig ), 0, 63 ) ), $public ), 'wpscb_am_bad_signature' );
wpscb_am_check( 'empty signature', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, '', $public ), 'wpscb_am_bad_signature' );
wpscb_am_check( 'malformed public key', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, $sig, 'not*base64' ), 'wpscb_am_bad_key' );
wpscb_am_check( 'public key of wrong length', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, $sig, base64_encode( 'short' ) ), 'wpscb_am_bad_key' );
wpscb_am_check( 'decode_base64 strict', null === WPSCB_AM_Verifier::decode_base64( "QUJD\nREVG" ) ? true : 'decoded', true );

// Baked-in key fallback: no constant defined yet means "no valid key".
wpscb_am_check( 'no public key configured', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, $sig ), 'wpscb_am_bad_key' );
define( 'WPSCB_AM_PUBLIC_KEY', $public );
wpscb_am_check( 'constant public key used by default', WPSCB_AM_Verifier::verify_signature( $slug, $version, $sha, $sig ), true );

@unlink( $tmp );

echo "\n" . ( $count - $failures ) . "/$count passed\n";
exit( $failures > 0 ? 1 : 0 );
