<?php
/**
 * Availability engine tests (includes/chat/class-wpscb-chat-schedule.php).
 *
 * @package SocialChatButtons\Tests
 */

require_once WPSCB_PLUGIN_DIR . 'includes/chat/class-wpscb-chat-schedule.php';
require_once WPSCB_PLUGIN_DIR . 'includes/chat/class-wpscb-chat-crypto.php';

class WPSCB_ScheduleTest extends WPSCB_TestCase {

	private function utc( $s ) {
		return new DateTimeImmutable( $s, new DateTimeZone( 'UTC' ) );
	}

	private function weekdays( $start = '09:00', $end = '17:00' ) {
		$out = array();
		foreach ( WPSCB_Chat_Schedule::DAYS as $d ) {
			$out[ $d ] = in_array( $d, array( 'sat', 'sun' ), true ) ? array() : array( array( 'start' => $start, 'end' => $end ) );
		}
		return $out;
	}

	private function iso( $dt ) {
		return $dt ? $dt->format( 'Y-m-d H:i' ) : null;
	}

	public function test_fixture_dates_are_what_we_think() {
		$this->assertSame( 'Mon', $this->utc( '2026-12-14 10:00' )->format( 'D' ) );
		$this->assertSame( 'Sat', $this->utc( '2026-12-19 10:00' )->format( 'D' ) );
	}

	public function test_empty_schedule_is_always_available() {
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( array(), array(), 'UTC', $this->utc( '2026-12-14 03:00' ) ) );
		$this->assertNull( WPSCB_Chat_Schedule::next_change( array(), array(), 'UTC', $this->utc( '2026-12-14 03:00' ) ) );
	}

	public function test_weekday_hours_with_exclusive_end() {
		$s = $this->weekdays();
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 09:00' ) ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 16:59' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 17:00' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 08:59' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-19 10:00' ) ) );
	}

	public function test_next_change_from_inside_and_outside_hours() {
		$s = $this->weekdays();
		$this->assertSame( '2026-12-14 17:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, array(), 'UTC', $this->utc( '2026-12-14 10:00' ) ) ) );
		// Saturday → back Monday 09:00.
		$this->assertSame( '2026-12-21 09:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, array(), 'UTC', $this->utc( '2026-12-19 10:00' ) ) ) );
	}

	public function test_agent_timezone_is_respected() {
		$s = $this->weekdays();
		// Asia/Tehran is UTC+03:30 all year: 09:00 local = 05:30 UTC.
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'Asia/Tehran', $this->utc( '2026-12-14 05:30' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'Asia/Tehran', $this->utc( '2026-12-14 05:29' ) ) );
		$this->assertSame( '2026-12-14 13:30', $this->iso( WPSCB_Chat_Schedule::next_change( $s, array(), 'Asia/Tehran', $this->utc( '2026-12-14 06:00' ) ) ) );
	}

	public function test_numeric_offset_timezone() {
		$s = $this->weekdays();
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), '+03:30', $this->utc( '2026-12-14 05:30' ) ) );
	}

	public function test_daylight_saving_time() {
		$s = $this->weekdays();
		// New York switched to EDT (UTC-4) on 2026-03-08; Monday 09:00 EDT = 13:00 UTC.
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'America/New_York', $this->utc( '2026-03-09 13:00' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'America/New_York', $this->utc( '2026-03-09 12:59' ) ) );
		// Before the switch (EST, UTC-5): Monday 09:00 = 14:00 UTC.
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'America/New_York', $this->utc( '2026-03-02 13:30' ) ) );
	}

	public function test_overnight_slot() {
		$s        = array_fill_keys( WPSCB_Chat_Schedule::DAYS, array() );
		$s['mon'] = array( array( 'start' => '22:00', 'end' => '02:00' ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 21:59' ) ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 23:00' ) ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-15 01:59' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-15 02:00' ) ) );
		$this->assertSame( '2026-12-14 22:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, array(), 'UTC', $this->utc( '2026-12-14 21:00' ) ) ) );
		$this->assertSame( '2026-12-15 02:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, array(), 'UTC', $this->utc( '2026-12-14 23:00' ) ) ) );
	}

	public function test_full_day_slots_never_change() {
		$s = WPSCB_Chat_Schedule::preset( '24_7' );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-14 23:59' ) ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, array(), 'UTC', $this->utc( '2026-12-15 00:00' ) ) );
		$this->assertNull( WPSCB_Chat_Schedule::next_change( $s, array(), 'UTC', $this->utc( '2026-12-14 12:00' ) ) );
	}

	public function test_exception_day_off_and_custom_hours() {
		$s  = WPSCB_Chat_Schedule::preset( '24_7' );
		$ex = WPSCB_Chat_Schedule::normalize_exceptions( array(
			array( 'from' => '2026-12-25', 'to' => '2026-12-25', 'slots' => array() ),
			array( 'from' => '2026-12-31', 'slots' => array( array( 'start' => '09:00', 'end' => '12:00' ) ) ),
		) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, $ex, 'UTC', $this->utc( '2026-12-24 12:00' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, $ex, 'UTC', $this->utc( '2026-12-25 12:00' ) ) );
		$this->assertSame( '2026-12-25 00:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, $ex, 'UTC', $this->utc( '2026-12-24 12:00' ) ) ) );
		$this->assertSame( '2026-12-26 00:00', $this->iso( WPSCB_Chat_Schedule::next_change( $s, $ex, 'UTC', $this->utc( '2026-12-25 12:00' ) ) ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_available( $s, $ex, 'UTC', $this->utc( '2026-12-31 10:00' ) ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_available( $s, $ex, 'UTC', $this->utc( '2026-12-31 13:00' ) ) );
	}

	public function test_normalization_drops_bad_input() {
		$n = WPSCB_Chat_Schedule::normalize_slots( array(
			array( 'start' => '9:5', 'end' => '17:00' ),
			array( 'start' => '25:00', 'end' => '26:00' ),
			array( 'start' => '10:00', 'end' => '10:00' ),
			array( 'start' => '9:00', 'end' => '24:00' ),
			'garbage',
		) );
		$this->assertCount( 1, $n );
		$this->assertSame( '09:00', $n[0]['start'] );
		$this->assertSame( '24:00', $n[0]['end'] );

		$ex = WPSCB_Chat_Schedule::normalize_exceptions( array(
			array( 'from' => '2026-12-31', 'to' => '2026-12-24' ),
			array( 'from' => '2026-02-30' ),
		) );
		$this->assertCount( 1, $ex );
		$this->assertSame( '2026-12-24', $ex[0]['from'] );
		$this->assertSame( '2026-12-31', $ex[0]['to'] );
	}

	public function test_timezone_validation() {
		$this->assertTrue( WPSCB_Chat_Schedule::is_valid_timezone( 'Asia/Tehran' ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_valid_timezone( 'UTC' ) );
		$this->assertTrue( WPSCB_Chat_Schedule::is_valid_timezone( '-05:00' ) );
		$this->assertFalse( WPSCB_Chat_Schedule::is_valid_timezone( 'Mars/Olympus' ) );
	}

	public function test_visitor_token_and_uuid_helpers() {
		$this->assertTrue( WPSCB_Chat_Crypto::is_valid_visitor_token( str_repeat( 'a1', 32 ) ) );
		$this->assertFalse( WPSCB_Chat_Crypto::is_valid_visitor_token( str_repeat( 'A1', 32 ) ) );
		$this->assertFalse( WPSCB_Chat_Crypto::is_valid_visitor_token( 'short' ) );
		$this->assertSame( 64, strlen( WPSCB_Chat_Crypto::hash_visitor_token( str_repeat( 'a1', 32 ) ) ) );
		$this->assertTrue( 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', WPSCB_Chat_Crypto::uuid() ) );
		$this->assertSame( 8, strlen( WPSCB_Chat_Crypto::random_code( 8 ) ) );
	}
}
