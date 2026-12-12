<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Small crypto helpers: secrets at rest (bot tokens) and visitor tokens.
 */
class WPSCB_Chat_Crypto {

    const PREFIX = 'sbx1:';

    /**
     * 32-byte key derived from a per-site random secret and the WordPress salts, so a
     * database dump alone is not enough to read stored channel tokens.
     */
    private static function key() {
        $secret = get_option( 'wpscb_secret_key', '' );
        if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
            $secret = bin2hex( random_bytes( 32 ) );
            update_option( 'wpscb_secret_key', $secret, false );
        }
        $salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : '';
        return hash( 'sha256', $secret . '|' . $salt, true );
    }

    public static function encrypt( $plain ) {
        $plain = (string) $plain;
        if ( '' === $plain ) {
            return '';
        }
        if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
            return $plain; // WordPress ships sodium_compat since 5.2; this is a last resort.
        }
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $box   = sodium_crypto_secretbox( $plain, $nonce, self::key() );
        return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }

    public static function decrypt( $stored ) {
        $stored = (string) $stored;
        if ( 0 !== strpos( $stored, self::PREFIX ) ) {
            return $stored;
        }
        if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
            return '';
        }
        $raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
            return '';
        }
        $nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $plain = sodium_crypto_secretbox_open( $box, $nonce, self::key() );
        return false === $plain ? '' : $plain;
    }

    /** Visitor tokens are 64 lowercase hex chars generated in the browser. */
    public static function is_valid_visitor_token( $token ) {
        return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token );
    }

    public static function hash_visitor_token( $token ) {
        return hash( 'sha256', 'wpscb-visitor|' . $token );
    }

    /** Salted hash so IPs can be rate-limited / spam-blocked without being stored. */
    public static function hash_ip( $ip ) {
        $salt = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'wpscb';
        return substr( hash( 'sha256', $salt . '|' . $ip ), 0, 40 );
    }

    public static function random_code( $length = 8 ) {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out      = '';
        for ( $i = 0; $i < $length; $i++ ) {
            $out .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
        }
        return $out;
    }

    public static function uuid() {
        $b    = random_bytes( 16 );
        $b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
        $b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
        return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
    }
}
