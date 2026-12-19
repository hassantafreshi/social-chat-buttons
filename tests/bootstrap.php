<?php
/**
 * Bootstrap for the dependency-free test runner (php tests/run.php).
 *
 * Provides ABSPATH, a handful of WordPress function stubs that pure-logic classes need, and the
 * WPSCB_TestCase base class. Not shipped with the plugin (tests/ is in .distignore).
 *
 * @package SocialChatButtons\Tests
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

define( 'WPSCB_TESTS_DIR', __DIR__ . '/' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'WPSCB_PLUGIN_DIR' ) ) {
	define( 'WPSCB_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}

/*
 * Clock override for time-dependent tests:
 *   $GLOBALS['wpscb_test_now'] = gmmktime( 10, 0, 0, 12, 14, 2026 ); // Mon 2026-12-14 10:00 UTC
 * Unset (null) means the real time. Used by current_time() below.
 */
$GLOBALS['wpscb_test_now'] = null;

/**
 * Current UTC timestamp, honouring the test clock override.
 *
 * @return int
 */
function wpscb_test_now() {
	return null === $GLOBALS['wpscb_test_now'] ? time() : (int) $GLOBALS['wpscb_test_now'];
}

// ---------------------------------------------------------------------------
// WordPress stubs (only defined when missing).
// ---------------------------------------------------------------------------

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Simplified: strip tags, collapse whitespace/line breaks, trim.
	 *
	 * @param mixed $str Input.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		if ( is_object( $str ) || is_array( $str ) ) {
			return '';
		}
		$str = strip_tags( (string) $str );
		$str = preg_replace( '/[\r\n\t ]+/', ' ', $str );
		return trim( $str );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data    Data.
	 * @param int   $options JSON options.
	 * @param int   $depth   Depth.
	 * @return string|false
	 */
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * @param mixed $maybeint Value.
	 * @return int
	 */
	function absint( $maybeint ) {
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * @param string $hook_name Hook.
	 * @param mixed  $value     Value.
	 * @param mixed  ...$args   Extra args.
	 * @return mixed
	 */
	function apply_filters( $hook_name, $value, ...$args ) {
		return $value;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/** No-op so files that register hooks can be loaded. @return true */
	function add_action( ...$args ) {
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/** No-op so files that register hooks can be loaded. @return true */
	function add_filter( ...$args ) {
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/** No-op. @return void */
	function do_action( ...$args ) {
	}
}

if ( ! function_exists( 'wp_timezone_string' ) ) {
	/** @return string */
	function wp_timezone_string() {
		return 'UTC';
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	/** @return DateTimeZone */
	function wp_timezone() {
		return new DateTimeZone( wp_timezone_string() );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	/**
	 * Site timezone is UTC in tests, so local and GMT are identical.
	 *
	 * @param string   $type 'mysql', 'timestamp', 'U' or a date() format.
	 * @param int|bool $gmt  Ignored (always UTC).
	 * @return int|string
	 */
	function current_time( $type, $gmt = 0 ) {
		$now = wpscb_test_now();
		if ( 'timestamp' === $type || 'U' === $type ) {
			return $now;
		}
		if ( 'mysql' === $type ) {
			return gmdate( 'Y-m-d H:i:s', $now );
		}
		return gmdate( $type, $now );
	}
}

// ---------------------------------------------------------------------------
// Test case base class.
// ---------------------------------------------------------------------------

/**
 * Thrown by a failed assertion.
 */
class WPSCB_AssertionFailed extends Exception {
}

/**
 * Minimal xUnit-style base class. Public methods whose name starts with "test" are run, each on a
 * fresh instance, with setUp()/tearDown() around them.
 */
abstract class WPSCB_TestCase {

	/**
	 * Assertions made by all test cases.
	 *
	 * @var int
	 */
	public static $assertions = 0;

	/** Runs before each test method. */
	public function setUp() {
	}

	/** Runs after each test method (also when it failed). */
	public function tearDown() {
	}

	/**
	 * @param string $message Reason.
	 * @throws WPSCB_AssertionFailed Always.
	 */
	public function fail( $message ) {
		throw new WPSCB_AssertionFailed( $message );
	}

	/**
	 * @param mixed  $actual  Value.
	 * @param string $message Optional message.
	 */
	public function assertTrue( $actual, $message = '' ) {
		$this->check( true === $actual, $message, 'Failed asserting that ' . self::export( $actual ) . ' is true.' );
	}

	/**
	 * @param mixed  $actual  Value.
	 * @param string $message Optional message.
	 */
	public function assertFalse( $actual, $message = '' ) {
		$this->check( false === $actual, $message, 'Failed asserting that ' . self::export( $actual ) . ' is false.' );
	}

	/**
	 * Strict (===) comparison.
	 *
	 * @param mixed  $expected Expected.
	 * @param mixed  $actual   Actual.
	 * @param string $message  Optional message.
	 */
	public function assertSame( $expected, $actual, $message = '' ) {
		$this->check(
			$expected === $actual,
			$message,
			'Failed asserting that two values are identical.' . "\n    expected: " . self::export( $expected ) . "\n    actual:   " . self::export( $actual )
		);
	}

	/**
	 * @param int                $expected Expected count.
	 * @param array|Countable    $haystack Value.
	 * @param string             $message  Optional message.
	 */
	public function assertCount( $expected, $haystack, $message = '' ) {
		if ( ! is_array( $haystack ) && ! ( $haystack instanceof Countable ) ) {
			$this->check( false, $message, 'assertCount() expects an array or Countable, got ' . gettype( $haystack ) . '.' );
			return;
		}
		$actual = count( $haystack );
		$this->check( (int) $expected === $actual, $message, "Failed asserting that count {$actual} matches expected {$expected}." );
	}

	/**
	 * @param mixed  $actual  Value.
	 * @param string $message Optional message.
	 */
	public function assertNull( $actual, $message = '' ) {
		$this->check( null === $actual, $message, 'Failed asserting that ' . self::export( $actual ) . ' is null.' );
	}

	/**
	 * @param bool   $ok       Condition.
	 * @param string $message  User message.
	 * @param string $default  Default description.
	 * @throws WPSCB_AssertionFailed When $ok is false.
	 */
	protected function check( $ok, $message, $default ) {
		++self::$assertions;
		if ( ! $ok ) {
			throw new WPSCB_AssertionFailed( '' !== $message ? $message . "\n  " . $default : $default );
		}
	}

	/**
	 * @param mixed $value Value.
	 * @return string
	 */
	protected static function export( $value ) {
		if ( is_object( $value ) ) {
			return get_class( $value ) . ' object';
		}
		$out = var_export( $value, true );
		return strlen( $out ) > 500 ? substr( $out, 0, 500 ) . '...' : $out;
	}
}
