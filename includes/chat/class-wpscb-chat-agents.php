<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Agents repository (table wpscb_agents).
 */
class WPSCB_Chat_Agents {

    private static $cache = null;

    private static function table() {
        return WPSCB_Chat_DB::table( 'agents' );
    }

    /** @return array[] raw rows decoded */
    public static function all( $only_active = false ) {
        global $wpdb;
        if ( null === self::$cache ) {
            $rows        = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY sort ASC, id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            self::$cache = array_map( array( __CLASS__, 'decode' ), $rows ? $rows : array() );
        }
        if ( ! $only_active ) {
            return self::$cache;
        }
        return array_values( array_filter( self::$cache, function ( $a ) {
            return $a['active'];
        } ) );
    }

    public static function flush() {
        self::$cache = null;
    }

    public static function get( $id ) {
        foreach ( self::all() as $a ) {
            if ( (int) $a['id'] === (int) $id ) {
                return $a;
            }
        }
        return null;
    }

    public static function find_by_telegram( $tg_user_id, $username = '' ) {
        $username = ltrim( strtolower( (string) $username ), '@' );
        foreach ( self::all() as $a ) {
            if ( $tg_user_id && (int) $a['telegram_user_id'] === (int) $tg_user_id ) {
                return $a;
            }
        }
        if ( '' !== $username ) {
            foreach ( self::all() as $a ) {
                if ( strtolower( $a['telegram_username'] ) === $username ) {
                    // Learn the numeric id so later lookups don't depend on the username.
                    if ( $tg_user_id && ! $a['telegram_user_id'] ) {
                        self::update_raw( $a['id'], array( 'telegram_user_id' => (int) $tg_user_id ) );
                        $a['telegram_user_id'] = (int) $tg_user_id;
                    }
                    return $a;
                }
            }
        }
        return null;
    }

    public static function find_by_wp_user( $user_id ) {
        foreach ( self::all() as $a ) {
            if ( $user_id && (int) $a['wp_user_id'] === (int) $user_id ) {
                return $a;
            }
        }
        return null;
    }

    private static function decode( $row ) {
        $schedule   = json_decode( (string) $row['schedule'], true );
        $exceptions = json_decode( (string) $row['exceptions'], true );
        $deps       = json_decode( (string) $row['departments'], true );
        return array(
            'id'                => (int) $row['id'],
            'name'              => (string) $row['name'],
            'email'             => (string) $row['email'],
            'photo_id'          => (int) $row['photo_id'],
            'wp_user_id'        => (int) $row['wp_user_id'],
            'telegram_user_id'  => (int) $row['telegram_user_id'],
            'telegram_username' => (string) $row['telegram_username'],
            'timezone'          => (string) $row['timezone'],
            'schedule'          => WPSCB_Chat_Schedule::normalize_schedule( is_array( $schedule ) ? $schedule : array() ),
            'exceptions'        => WPSCB_Chat_Schedule::normalize_exceptions( is_array( $exceptions ) ? $exceptions : array() ),
            'departments'       => is_array( $deps ) ? array_values( array_map( 'strval', $deps ) ) : array(),
            'active'            => (bool) $row['active'],
            'paused'            => (bool) $row['paused'],
            'sort'              => (int) $row['sort'],
            'rr_last_at'        => $row['rr_last_at'],
        );
    }

    public static function is_online( $agent, $now = null ) {
        if ( ! $agent['active'] || $agent['paused'] ) {
            return false;
        }
        return WPSCB_Chat_Schedule::is_available( $agent['schedule'], $agent['exceptions'], $agent['timezone'], $now );
    }

    /** @return array[] agents on duty right now */
    public static function online( $now = null ) {
        return array_values( array_filter( self::all( true ), function ( $a ) use ( $now ) {
            return WPSCB_Chat_Agents::is_online( $a, $now );
        } ) );
    }

    public static function photo_url( $agent ) {
        if ( empty( $agent['photo_id'] ) ) {
            return '';
        }
        $src = wp_get_attachment_image_src( (int) $agent['photo_id'], 'thumbnail' );
        return $src ? $src[0] : '';
    }

    /** Public shape used by the admin API. */
    public static function to_api( $agent ) {
        $online = self::is_online( $agent );
        $next   = null;
        if ( $agent['active'] && ! $agent['paused'] ) {
            $n    = WPSCB_Chat_Schedule::next_change( $agent['schedule'], $agent['exceptions'], $agent['timezone'] );
            $next = $n ? gmdate( 'Y-m-d\TH:i:s\Z', $n->getTimestamp() ) : null;
        }
        $out = $agent;
        unset( $out['rr_last_at'], $out['sort'] );
        $out['photo_url']   = self::photo_url( $agent );
        $out['timezone']    = $agent['timezone'] ? $agent['timezone'] : wp_timezone_string();
        $out['schedule']    = $agent['schedule'] ? $agent['schedule'] : WPSCB_Chat_Schedule::preset( '24_7' );
        $out['online_now']  = $online;
        $out['next_change'] = $next;
        return $out;
    }

    /**
     * Validate API input into DB columns.
     *
     * @return array|WP_Error
     */
    public static function sanitize( $input, $existing = null ) {
        $in  = is_array( $input ) ? $input : array();
        $row = array();
        if ( null === $existing || isset( $in['name'] ) ) {
            $name = isset( $in['name'] ) ? mb_substr( sanitize_text_field( $in['name'] ), 0, 120 ) : '';
            if ( '' === $name ) {
                return new WP_Error( 'name_required', __( 'Agent name is required.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $row['name'] = $name;
        }
        if ( isset( $in['email'] ) ) {
            $email = sanitize_email( $in['email'] );
            if ( '' !== trim( (string) $in['email'] ) && ! is_email( $email ) ) {
                return new WP_Error( 'invalid_email', __( 'The agent email address is not valid.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $row['email'] = $email;
        }
        foreach ( array( 'photo_id', 'wp_user_id' ) as $k ) {
            if ( isset( $in[ $k ] ) ) {
                $row[ $k ] = absint( $in[ $k ] );
            }
        }
        if ( isset( $in['telegram_user_id'] ) ) {
            $row['telegram_user_id'] = (int) preg_replace( '/[^0-9]/', '', (string) $in['telegram_user_id'] );
        }
        if ( isset( $in['telegram_username'] ) ) {
            $u = ltrim( trim( (string) $in['telegram_username'] ), '@' );
            if ( '' !== $u && ! preg_match( '/^[A-Za-z0-9_]{4,32}$/', $u ) ) {
                return new WP_Error( 'invalid_username', __( 'Telegram usernames contain 4–32 letters, digits or underscores.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $row['telegram_username'] = $u;
        }
        if ( isset( $in['timezone'] ) ) {
            $tz = (string) $in['timezone'];
            if ( '' !== $tz && ! WPSCB_Chat_Schedule::is_valid_timezone( $tz ) ) {
                return new WP_Error( 'invalid_timezone', __( 'Unknown timezone.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $row['timezone'] = $tz;
        }
        if ( isset( $in['schedule'] ) ) {
            $row['schedule'] = wp_json_encode( WPSCB_Chat_Schedule::normalize_schedule( $in['schedule'] ) );
        } elseif ( null === $existing ) {
            $row['schedule'] = wp_json_encode( WPSCB_Chat_Schedule::preset( '24_7' ) );
        }
        if ( isset( $in['exceptions'] ) ) {
            $row['exceptions'] = wp_json_encode( WPSCB_Chat_Schedule::normalize_exceptions( $in['exceptions'] ) );
        }
        if ( isset( $in['departments'] ) ) {
            $deps = is_array( $in['departments'] ) ? $in['departments'] : explode( ',', (string) $in['departments'] );
            $deps = array_values( array_unique( array_filter( array_map( function ( $d ) {
                return mb_substr( sanitize_text_field( $d ), 0, 40 );
            }, $deps ) ) ) );
            $row['departments'] = wp_json_encode( array_slice( $deps, 0, 20 ) );
        }
        foreach ( array( 'active', 'paused' ) as $k ) {
            if ( isset( $in[ $k ] ) ) {
                $row[ $k ] = rest_sanitize_boolean( $in[ $k ] ) ? 1 : 0;
            }
        }
        return $row;
    }

    public static function create( $input ) {
        global $wpdb;
        $row = self::sanitize( $input );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        $row['created_at'] = WPSCB_Chat_DB::now();
        $row['updated_at'] = $row['created_at'];
        $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        self::flush();
        return self::get( $wpdb->insert_id );
    }

    public static function update( $id, $input ) {
        $existing = self::get( $id );
        if ( ! $existing ) {
            return new WP_Error( 'not_found', __( 'Agent not found.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        $row = self::sanitize( $input, $existing );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        self::update_raw( $id, $row );
        return self::get( $id );
    }

    public static function update_raw( $id, $row ) {
        global $wpdb;
        $row['updated_at'] = WPSCB_Chat_DB::now();
        $wpdb->update( self::table(), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        self::flush();
    }

    public static function delete( $id ) {
        global $wpdb;
        $wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->update( WPSCB_Chat_DB::table( 'conversations' ), array( 'assigned_agent_id' => 0 ), array( 'assigned_agent_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        self::flush();
        return true;
    }
}
