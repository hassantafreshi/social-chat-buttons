<?php
/**
 * Package verification: SHA-256 of the downloaded file plus a detached Ed25519 signature over
 * "<slug>|<version>|<sha256>", checked against the baked-in (or wp-config override) public key.
 *
 * The public key in the manifest is never used.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies add-on packages.
 */
class WPSCB_AM_Verifier {

	/** Ed25519 public key length in bytes. */
	const PUBLIC_KEY_BYTES = 32;

	/** Ed25519 detached signature length in bytes. */
	const SIGNATURE_BYTES = 64;

	/**
	 * Strict base64 decoding: only the standard alphabet, correct padding, no whitespace.
	 *
	 * @param mixed $value Base64 string.
	 * @return string|null Raw bytes, or null when the value is not valid base64.
	 */
	public static function decode_base64( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		if ( 0 !== strlen( $value ) % 4 || 1 !== preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $value ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a public key / signature, not obfuscated code.
		$raw = base64_decode( $value, true );
		if ( false === $raw || '' === $raw ) {
			return null;
		}
		return $raw;
	}

	/**
	 * The public key used for verification (base64), from the WPSCB_AM_PUBLIC_KEY constant.
	 *
	 * @return string
	 */
	public static function public_key() {
		return defined( 'WPSCB_AM_PUBLIC_KEY' ) ? (string) WPSCB_AM_PUBLIC_KEY : '';
	}

	/**
	 * The signed message for a package.
	 *
	 * @param string $slug    Add-on slug.
	 * @param string $version Version.
	 * @param string $sha256  Lower-case hex SHA-256.
	 * @return string
	 */
	public static function message( $slug, $version, $sha256 ) {
		return $slug . '|' . $version . '|' . $sha256;
	}

	/**
	 * Makes sure the sodium functions are available (PHP ext or WordPress' sodium_compat).
	 *
	 * @return bool
	 */
	public static function sodium_available() {
		if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return true;
		}
		if ( defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
		}
		return function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	/**
	 * Checks the SHA-256 of a file in constant time.
	 *
	 * @param string $path     Local file.
	 * @param string $expected Expected lower-case hex digest.
	 * @return true|WP_Error
	 */
	public static function verify_hash( $path, $expected ) {
		if ( ! is_string( $expected ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $expected ) ) {
			return new WP_Error( 'wpscb_am_bad_hash', __( 'The add-on registry sent an invalid checksum for this package.', 'wpscb-addon-manager' ) );
		}
		if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'wpscb_am_no_file', __( 'The downloaded package could not be read.', 'wpscb-addon-manager' ) );
		}
		$actual = hash_file( 'sha256', $path );
		if ( ! is_string( $actual ) || ! hash_equals( $expected, strtolower( $actual ) ) ) {
			return new WP_Error( 'wpscb_am_hash_mismatch', __( 'The downloaded package does not match its checksum. It may be damaged or tampered with, so it was not installed.', 'wpscb-addon-manager' ) );
		}
		return true;
	}

	/**
	 * Checks the Ed25519 signature of a package.
	 *
	 * @param string      $slug       Add-on slug.
	 * @param string      $version    Version.
	 * @param string      $sha256     Lower-case hex SHA-256.
	 * @param string      $signature  Base64 detached signature.
	 * @param string|null $public_key Base64 public key; defaults to WPSCB_AM_PUBLIC_KEY.
	 * @return true|WP_Error
	 */
	public static function verify_signature( $slug, $version, $sha256, $signature, $public_key = null ) {
		if ( null === $public_key ) {
			$public_key = self::public_key();
		}
		$key = self::decode_base64( $public_key );
		if ( null === $key || self::PUBLIC_KEY_BYTES !== strlen( $key ) ) {
			return new WP_Error( 'wpscb_am_bad_key', __( 'The Add-on Manager has no valid signing key, so it cannot verify packages. Reinstall the Add-on Manager.', 'wpscb-addon-manager' ) );
		}
		$sig = self::decode_base64( $signature );
		if ( null === $sig || self::SIGNATURE_BYTES !== strlen( $sig ) ) {
			return new WP_Error( 'wpscb_am_bad_signature', __( 'The package signature is malformed, so it was not installed.', 'wpscb-addon-manager' ) );
		}
		if ( ! self::sodium_available() ) {
			return new WP_Error( 'wpscb_am_no_sodium', __( 'This server cannot check package signatures (the sodium library is missing). Please upload the add-on manually.', 'wpscb-addon-manager' ) );
		}
		try {
			$ok = sodium_crypto_sign_verify_detached( $sig, self::message( (string) $slug, (string) $version, (string) $sha256 ), $key );
		} catch ( Exception $e ) {
			$ok = false;
		} catch ( Error $e ) {
			$ok = false;
		}
		if ( true !== $ok ) {
			return new WP_Error( 'wpscb_am_signature_mismatch', __( 'The package signature is not valid. It was not installed because it may not come from whitestudio.', 'wpscb-addon-manager' ) );
		}
		return true;
	}

	/**
	 * Full check of a downloaded package against its manifest entry.
	 *
	 * @param string      $path       Local file.
	 * @param array       $entry      Validated manifest entry (slug, version, sha256, signature).
	 * @param string|null $public_key Base64 public key; defaults to WPSCB_AM_PUBLIC_KEY.
	 * @return true|WP_Error
	 */
	public static function verify_package( $path, array $entry, $public_key = null ) {
		$slug      = isset( $entry['slug'] ) ? (string) $entry['slug'] : '';
		$version   = isset( $entry['version'] ) ? (string) $entry['version'] : '';
		$sha256    = isset( $entry['sha256'] ) ? (string) $entry['sha256'] : '';
		$signature = isset( $entry['signature'] ) ? (string) $entry['signature'] : '';

		// Signature first: it proves the checksum itself comes from the publisher.
		$sig = self::verify_signature( $slug, $version, $sha256, $signature, $public_key );
		if ( is_wp_error( $sig ) ) {
			return $sig;
		}
		return self::verify_hash( $path, $sha256 );
	}
}
