<?php
/**
 * Sanity checks for the test runner, the WordPress stubs and the plugin header.
 *
 * @package SocialChatButtons\Tests
 */

class WPSCB_SmokeTest extends WPSCB_TestCase {

	public function test_assertions_work() {
		$this->assertTrue( true );
		$this->assertFalse( false );
		$this->assertSame( 3, 1 + 2 );
		$this->assertCount( 2, array( 'a', 'b' ) );
		$this->assertNull( null );
	}

	public function test_failed_assertion_throws() {
		try {
			$this->assertSame( '1', 1 );
		} catch ( WPSCB_AssertionFailed $e ) {
			$this->assertTrue( false !== strpos( $e->getMessage(), 'identical' ) );
			return;
		}
		$this->fail( 'assertSame() did not throw on a type mismatch.' );
	}

	public function test_wordpress_stubs() {
		$this->assertTrue( defined( 'ABSPATH' ) );
		$this->assertSame( 'Hello world', sanitize_text_field( "  <b>Hello</b>\n world " ) );
		$this->assertSame( '{"a":1}', wp_json_encode( array( 'a' => 1 ) ) );
		$this->assertSame( 5, absint( '-5' ) );
		$this->assertSame( 'Text', __( 'Text', 'social-chat-buttons' ) );
		$this->assertSame( 'Text', esc_html__( 'Text', 'social-chat-buttons' ) );
		$this->assertSame( 'v', apply_filters( 'wpscb_anything', 'v', 'extra' ) );
		$this->assertSame( 'UTC', wp_timezone_string() );
	}

	public function test_clock_override() {
		$GLOBALS['wpscb_test_now'] = gmmktime( 10, 0, 0, 12, 14, 2026 );
		$this->assertSame( '2026-12-14 10:00:00', current_time( 'mysql', true ) );
		$this->assertSame( 'Mon', current_time( 'D' ) );
		$this->assertSame( gmmktime( 10, 0, 0, 12, 14, 2026 ), current_time( 'timestamp' ) );
	}

	public function test_plugin_header() {
		$main = file_get_contents( WPSCB_PLUGIN_DIR . 'wpscb.php' );
		$this->assertTrue( false !== $main, 'wpscb.php is readable' );
		$this->assertSame( 1, preg_match( '/^\s*\*\s*Text Domain:\s*social-chat-buttons\s*$/m', $main ) );
		$this->assertSame( 1, preg_match( '/^\s*\*\s*Version:\s*\S+/m', $main ) );
	}
}
