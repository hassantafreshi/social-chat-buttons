<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Availability engine (pure logic, no database access, unit-tested in tests/ScheduleTest.php).
 *
 * Schedule shape:   array( 'mon' => array( array( 'start' => '09:00', 'end' => '17:00' ) ), ..., 'sun' => array() )
 * Exceptions shape: array( array( 'from' => '2026-12-24', 'to' => '2026-12-26', 'slots' => array() ) )   // empty slots = day off
 *
 * Rules:
 * - Times are local to the agent's timezone (IANA name or "+03:30" style offset).
 * - A slot whose end is earlier than its start runs past midnight into the next day.
 * - An end of "23:59" (or "24:00") means "until midnight".
 * - An exception covering a local date replaces that day's weekly slots.
 * - A schedule with no days configured at all (empty array) means "always available".
 */
class WPSCB_Chat_Schedule {

    const DAYS = array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' );

    public static function normalize_time( $t ) {
        $t = trim( (string) $t );
        if ( '24:00' === $t ) {
            return '24:00';
        }
        if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $t, $m ) ) {
            return null;
        }
        return sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
    }

    public static function normalize_slots( $slots ) {
        $out = array();
        if ( ! is_array( $slots ) ) {
            return $out;
        }
        foreach ( $slots as $slot ) {
            if ( ! is_array( $slot ) ) {
                continue;
            }
            $start = self::normalize_time( isset( $slot['start'] ) ? $slot['start'] : '' );
            $end   = self::normalize_time( isset( $slot['end'] ) ? $slot['end'] : '' );
            if ( null === $start || null === $end || $start === $end || '24:00' === $start ) {
                continue;
            }
            $out[] = array( 'start' => $start, 'end' => $end );
        }
        return array_slice( $out, 0, 12 );
    }

    public static function normalize_schedule( $schedule ) {
        if ( ! is_array( $schedule ) || empty( $schedule ) ) {
            return array();
        }
        $out = array();
        foreach ( self::DAYS as $d ) {
            $out[ $d ] = self::normalize_slots( isset( $schedule[ $d ] ) ? $schedule[ $d ] : array() );
        }
        return $out;
    }

    public static function normalize_exceptions( $exceptions ) {
        $out = array();
        if ( ! is_array( $exceptions ) ) {
            return $out;
        }
        foreach ( $exceptions as $ex ) {
            if ( ! is_array( $ex ) ) {
                continue;
            }
            $from = isset( $ex['from'] ) ? (string) $ex['from'] : '';
            $to   = isset( $ex['to'] ) && '' !== $ex['to'] ? (string) $ex['to'] : $from;
            if ( ! self::is_date( $from ) || ! self::is_date( $to ) ) {
                continue;
            }
            if ( $to < $from ) {
                list( $from, $to ) = array( $to, $from );
            }
            $out[] = array(
                'from'  => $from,
                'to'    => $to,
                'slots' => self::normalize_slots( isset( $ex['slots'] ) ? $ex['slots'] : array() ),
            );
        }
        return array_slice( $out, 0, 100 );
    }

    private static function is_date( $d ) {
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m ) ) {
            return false;
        }
        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
    }

    /** @return DateTimeZone */
    public static function timezone( $tz ) {
        $tz = trim( (string) $tz );
        if ( '' !== $tz ) {
            if ( preg_match( '/^[+-]\d{1,2}(:?\d{2})?$/', $tz ) ) {
                try {
                    return new DateTimeZone( $tz );
                } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
                }
            } elseif ( in_array( $tz, timezone_identifiers_list(), true ) || 'UTC' === $tz ) {
                return new DateTimeZone( $tz );
            }
        }
        $site = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
        try {
            return new DateTimeZone( $site ? $site : 'UTC' );
        } catch ( Exception $e ) {
            return new DateTimeZone( 'UTC' );
        }
    }

    public static function is_valid_timezone( $tz ) {
        $tz = (string) $tz;
        return 'UTC' === $tz || in_array( $tz, timezone_identifiers_list(), true ) || 1 === preg_match( '/^[+-]\d{1,2}(:?\d{2})?$/', $tz );
    }

    private static function minutes( $hhmm, $is_end = false ) {
        if ( '24:00' === $hhmm || ( $is_end && '23:59' === $hhmm ) ) {
            return 1440;
        }
        list( $h, $m ) = array_map( 'intval', explode( ':', $hhmm ) );
        return $h * 60 + $m;
    }

    /** Slots that apply on a local calendar date (Y-m-d), honouring exceptions. */
    public static function slots_for_date( $schedule, $exceptions, DateTimeImmutable $local_date ) {
        $ymd = $local_date->format( 'Y-m-d' );
        foreach ( (array) $exceptions as $ex ) {
            if ( $ymd >= $ex['from'] && $ymd <= $ex['to'] ) {
                return $ex['slots'];
            }
        }
        if ( empty( $schedule ) ) {
            // No weekly hours configured means "always", also when exceptions exist.
            return array( array( 'start' => '00:00', 'end' => '23:59' ) );
        }
        $day = strtolower( $local_date->format( 'D' ) );
        return isset( $schedule[ $day ] ) ? $schedule[ $day ] : array();
    }

    /**
     * @param array                  $schedule   Normalized weekly schedule.
     * @param array                  $exceptions Normalized exceptions.
     * @param string                 $tz         Timezone of the schedule.
     * @param DateTimeInterface|null $now        Defaults to the current time.
     */
    public static function is_available( $schedule, $exceptions, $tz, $now = null ) {
        if ( empty( $schedule ) && empty( $exceptions ) ) {
            return true;
        }
        $zone  = self::timezone( $tz );
        $now   = $now ? $now : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
        $local = ( new DateTimeImmutable( '@' . $now->getTimestamp() ) )->setTimezone( $zone );
        $cur   = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );

        foreach ( self::slots_for_date( $schedule, $exceptions, $local ) as $slot ) {
            $s = self::minutes( $slot['start'] );
            $e = self::minutes( $slot['end'], true );
            if ( $s < $e ) {
                if ( $cur >= $s && $cur < $e ) {
                    return true;
                }
            } elseif ( $cur >= $s ) { // Overnight slot, evening part.
                return true;
            }
        }
        // Overnight slots that started yesterday.
        foreach ( self::slots_for_date( $schedule, $exceptions, $local->modify( '-1 day' ) ) as $slot ) {
            $s = self::minutes( $slot['start'] );
            $e = self::minutes( $slot['end'], true );
            if ( $s > $e && $cur < $e ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Next moment (UTC DateTimeImmutable) at which availability flips, or null when it never
     * changes within the next 14 days (e.g. 24/7 or no slots at all).
     */
    public static function next_change( $schedule, $exceptions, $tz, $now = null ) {
        if ( empty( $schedule ) && empty( $exceptions ) ) {
            return null;
        }
        $zone    = self::timezone( $tz );
        $now     = $now ? $now : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
        $now_ts  = $now->getTimestamp();
        $current = self::is_available( $schedule, $exceptions, $tz, $now );
        $local   = ( new DateTimeImmutable( '@' . $now_ts ) )->setTimezone( $zone )->setTime( 0, 0 );

        $candidates = array();
        for ( $i = -1; $i <= 14; $i++ ) {
            $day = $local->modify( ( $i >= 0 ? '+' : '' ) . $i . ' day' );
            foreach ( self::slots_for_date( $schedule, $exceptions, $day ) as $slot ) {
                foreach ( array( 'start', 'end' ) as $edge ) {
                    $m  = self::minutes( $slot[ $edge ], 'end' === $edge );
                    $at = $day;
                    if ( 'end' === $edge && self::minutes( $slot['start'] ) > self::minutes( $slot['end'], true ) ) {
                        $at = $day->modify( '+1 day' ); // Overnight slot ends tomorrow.
                    }
                    $at = $at->setTime( intdiv( $m, 60 ) % 24, $m % 60 );
                    if ( 1440 === $m ) {
                        $at = $at->modify( '+1 day' )->setTime( 0, 0 );
                    }
                    if ( $at->getTimestamp() > $now_ts ) {
                        $candidates[] = $at->getTimestamp();
                    }
                }
            }
            // Midnight boundaries matter when an exception starts/ends.
            $midnight = $day->modify( '+1 day' )->setTime( 0, 0 )->getTimestamp();
            if ( $midnight > $now_ts ) {
                $candidates[] = $midnight;
            }
        }
        $candidates = array_unique( $candidates );
        sort( $candidates );
        foreach ( $candidates as $ts ) {
            $at = new DateTimeImmutable( '@' . $ts );
            if ( self::is_available( $schedule, $exceptions, $tz, $at ) !== $current ) {
                return $at;
            }
        }
        return null;
    }

    public static function preset( $name ) {
        $mk = function ( $days, $start, $end ) {
            $out = array();
            foreach ( self::DAYS as $d ) {
                $out[ $d ] = in_array( $d, $days, true ) ? array( array( 'start' => $start, 'end' => $end ) ) : array();
            }
            return $out;
        };
        switch ( $name ) {
            case 'weekdays':
                return $mk( array( 'mon', 'tue', 'wed', 'thu', 'fri' ), '09:00', '17:00' );
            case '24_7':
            default:
                return $mk( self::DAYS, '00:00', '23:59' );
        }
    }
}
