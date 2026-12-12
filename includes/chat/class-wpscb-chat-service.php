<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Conversations, messages, routing and presence.
 *
 * Channels hook into:
 *   do_action( 'wpscb_chat_conversation_created', $conv )
 *   do_action( 'wpscb_chat_message_created', $message_row, $conv )
 *   do_action( 'wpscb_chat_conversation_status', $conv, $old_status, $actor_label )
 *   do_action( 'wpscb_chat_conversation_assigned', $conv, $agent )
 */
class WPSCB_Chat_Service {

    const MAX_LEN   = 2000;
    const MAX_LINKS = 5;

    private static function conv_table() {
        return WPSCB_Chat_DB::table( 'conversations' );
    }

    private static function msg_table() {
        return WPSCB_Chat_DB::table( 'messages' );
    }

    /* ------------------------------------------------------------------ */
    /* Conversations                                                        */
    /* ------------------------------------------------------------------ */

    public static function get_conversation( $id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    public static function find_by_thread( $thread_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . ' WHERE tg_thread_id = %d ORDER BY id DESC LIMIT 1', $thread_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    /** Conversation of a Telegram message we sent earlier (reply-to routing). */
    public static function find_by_external_message( $external_id ) {
        global $wpdb;
        $conv_id = $wpdb->get_var( $wpdb->prepare( 'SELECT conversation_id FROM ' . self::msg_table() . ' WHERE external_id = %s ORDER BY id DESC LIMIT 1', (string) $external_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        if ( ! $conv_id ) {
            $conv_id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::conv_table() . ' WHERE tg_root_message_id = %d ORDER BY id DESC LIMIT 1', (int) $external_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        }
        return $conv_id ? self::get_conversation( $conv_id ) : null;
    }

    /**
     * The visitor's current conversation: the open one, or one closed in the last 24 hours so the
     * widget can show "conversation closed" instead of silently starting over.
     */
    public static function visitor_conversation( $visitor_hash, $include_recent_closed = true ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . " WHERE visitor_hash = %s AND status = 'open' ORDER BY id DESC LIMIT 1", $visitor_hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        if ( $row || ! $include_recent_closed ) {
            return $row;
        }
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . " WHERE visitor_hash = %s AND status IN ('closed','spam') AND updated_at > %s ORDER BY id DESC LIMIT 1", $visitor_hash, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    /** Whether this visitor (token or IP) was marked as spam before. */
    public static function is_blocked_visitor( $visitor_hash, $ip_hash ) {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::conv_table() . " WHERE status = 'spam' AND (visitor_hash = %s OR (ip_hash <> '' AND ip_hash = %s)) LIMIT 1", $visitor_hash, $ip_hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    /** A newer open conversation of the same visitor, if any (they started over in the meantime). */
    public static function newer_open_conversation( $conv ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . " WHERE visitor_hash = %s AND status = 'open' AND id > %d ORDER BY id DESC LIMIT 1", $conv['visitor_hash'], $conv['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    public static function create_conversation( $visitor_hash, $data ) {
        global $wpdb;
        $now = WPSCB_Chat_DB::now();
        $row = array(
            'uuid'            => WPSCB_Chat_Crypto::uuid(),
            'visitor_hash'    => $visitor_hash,
            'visitor_name'    => isset( $data['name'] ) ? $data['name'] : '',
            'visitor_email'   => isset( $data['email'] ) ? $data['email'] : '',
            'status'          => 'open',
            'page_url'        => isset( $data['page_url'] ) ? $data['page_url'] : '',
            'locale'          => isset( $data['locale'] ) ? $data['locale'] : '',
            'consent_at'      => ! empty( $data['consent'] ) ? $now : null,
            'ip_hash'         => isset( $data['ip_hash'] ) ? $data['ip_hash'] : '',
            'created_at'      => $now,
            'updated_at'      => $now,
        );
        $wpdb->insert( self::conv_table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $conv = self::get_conversation( $wpdb->insert_id );
        self::route_new_conversation( $conv );
        $conv = self::get_conversation( $conv['id'] );
        do_action( 'wpscb_chat_conversation_created', $conv );
        return self::get_conversation( $conv['id'] );
    }

    public static function update_conversation( $id, $fields ) {
        global $wpdb;
        $fields['updated_at'] = WPSCB_Chat_DB::now();
        $wpdb->update( self::conv_table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return self::get_conversation( $id );
    }

    public static function set_status( $conv, $status, $actor_label = '' ) {
        if ( ! in_array( $status, array( 'open', 'closed', 'spam' ), true ) || $conv['status'] === $status ) {
            return $conv;
        }
        $old  = $conv['status'];
        $conv = self::update_conversation( $conv['id'], array( 'status' => $status ) );
        if ( 'closed' === $status ) {
            self::add_message( $conv, 'system', __( 'Conversation closed.', 'social-chat-buttons' ), array( 'channel' => 'web', 'silent' => true ) );
        } elseif ( 'open' === $status && 'closed' === $old ) {
            self::add_message( $conv, 'system', __( 'Conversation reopened.', 'social-chat-buttons' ), array( 'channel' => 'web', 'silent' => true ) );
        }
        do_action( 'wpscb_chat_conversation_status', $conv, $old, $actor_label );
        return self::get_conversation( $conv['id'] );
    }

    public static function assign( $conv, $agent_id ) {
        $agent = $agent_id ? WPSCB_Chat_Agents::get( $agent_id ) : null;
        if ( $agent_id && ! $agent ) {
            return new WP_Error( 'not_found', __( 'Agent not found.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        if ( (int) $conv['assigned_agent_id'] === (int) $agent_id ) {
            return $conv;
        }
        $conv = self::update_conversation( $conv['id'], array( 'assigned_agent_id' => (int) $agent_id ) );
        if ( $agent ) {
            /* translators: %s: agent name */
            self::add_message( $conv, 'system', sprintf( __( '%s joined the conversation.', 'social-chat-buttons' ), $agent['name'] ), array( 'silent' => true ) );
            do_action( 'wpscb_chat_conversation_assigned', $conv, $agent );
        }
        return self::get_conversation( $conv['id'] );
    }

    /* ------------------------------------------------------------------ */
    /* Routing & presence                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Agents that should be notified about a new conversation.
     * broadcast   → every agent on duty (first to answer/claim gets it)
     * round_robin → the on-duty agent who was picked least recently (auto-assigned)
     */
    public static function route_new_conversation( $conv ) {
        $online = WPSCB_Chat_Agents::online();
        if ( empty( $online ) ) {
            return array();
        }
        $settings = WPSCB_Chat_Settings::get();
        if ( 'round_robin' !== $settings['routing'] ) {
            return $online;
        }
        usort( $online, function ( $a, $b ) {
            return strcmp( (string) $a['rr_last_at'], (string) $b['rr_last_at'] ) ?: ( $a['id'] - $b['id'] );
        } );
        $pick = $online[0];
        WPSCB_Chat_Agents::update_raw( $pick['id'], array( 'rr_last_at' => WPSCB_Chat_DB::now() ) );
        self::update_conversation( $conv['id'], array( 'assigned_agent_id' => $pick['id'] ) );
        return array( $pick );
    }

    /** Agents to mention for a conversation (assigned agent, or everyone on duty). */
    public static function agents_to_notify( $conv ) {
        if ( ! empty( $conv['assigned_agent_id'] ) ) {
            $a = WPSCB_Chat_Agents::get( $conv['assigned_agent_id'] );
            if ( $a ) {
                return array( $a );
            }
        }
        return WPSCB_Chat_Agents::online();
    }

    /**
     * Team presence for the widget. With no agents configured the team counts as online
     * (the site owner answers from the Inbox / Telegram).
     */
    public static function presence() {
        $active = WPSCB_Chat_Agents::all( true );
        if ( empty( $active ) ) {
            return array( 'online' => true, 'agents' => array(), 'next_online' => null );
        }
        $online = WPSCB_Chat_Agents::online();
        $next   = null;
        if ( empty( $online ) ) {
            foreach ( $active as $a ) {
                if ( $a['paused'] ) {
                    continue;
                }
                $n = WPSCB_Chat_Schedule::next_change( $a['schedule'], $a['exceptions'], $a['timezone'] );
                if ( $n && ( null === $next || $n < $next ) ) {
                    $next = $n;
                }
            }
        }
        $agents = array();
        foreach ( array_slice( $online, 0, 5 ) as $a ) {
            $agents[] = array( 'name' => $a['name'], 'photo' => WPSCB_Chat_Agents::photo_url( $a ) );
        }
        return array(
            'online'      => ! empty( $online ),
            'agents'      => $agents,
            'next_online' => $next ? gmdate( 'Y-m-d\TH:i:s\Z', $next->getTimestamp() ) : null,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Messages                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @param array  $conv
     * @param string $sender visitor|agent|system
     * @param string $text
     * @param array  $extra  agent_id, author, channel, external_id, silent (skip channel fan-out)
     * @return array message row
     */
    public static function add_message( $conv, $sender, $text, $extra = array() ) {
        global $wpdb;
        if ( 'agent' === $sender && empty( $conv['assigned_agent_id'] ) && ! empty( $extra['agent_id'] ) ) {
            // First to answer claims the chat (fires wpscb_chat_conversation_assigned for channels).
            $assigned = self::assign( $conv, (int) $extra['agent_id'] );
            if ( ! is_wp_error( $assigned ) ) {
                $conv = $assigned;
            }
        }
        $now = WPSCB_Chat_DB::now();
        $row = array(
            'conversation_id' => (int) $conv['id'],
            'sender'          => $sender,
            'agent_id'        => isset( $extra['agent_id'] ) ? (int) $extra['agent_id'] : 0,
            'author'          => isset( $extra['author'] ) ? mb_substr( (string) $extra['author'], 0, 120 ) : '',
            'body'            => mb_substr( (string) $text, 0, self::MAX_LEN * 2 ),
            'channel'         => isset( $extra['channel'] ) ? $extra['channel'] : 'web',
            'external_id'     => isset( $extra['external_id'] ) ? (string) $extra['external_id'] : '',
            'created_at'      => $now,
        );
        $wpdb->insert( self::msg_table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $row['id'] = (int) $wpdb->insert_id;

        $update = array();
        if ( 'visitor' === $sender ) {
            $update['last_visitor_at']  = $now;
            $update['timeout_notified'] = 0;
            $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::conv_table() . ' SET unread_admin = unread_admin + 1 WHERE id = %d', $conv['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        } elseif ( 'agent' === $sender ) {
            $update['last_agent_at'] = $now;
        }
        self::update_conversation( $conv['id'], $update );

        if ( empty( $extra['silent'] ) ) {
            do_action( 'wpscb_chat_message_created', $row, self::get_conversation( $conv['id'] ) );
        }
        return $row;
    }

    public static function set_external_id( $message_id, $external_id ) {
        global $wpdb;
        $wpdb->update( self::msg_table(), array( 'external_id' => (string) $external_id ), array( 'id' => (int) $message_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    public static function messages( $conv_id, $after = 0, $limit = 200 ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::msg_table() . ' WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT %d', $conv_id, $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        return $rows ? $rows : array();
    }

    public static function last_message( $conv_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::msg_table() . ' WHERE conversation_id = %d ORDER BY id DESC LIMIT 1', $conv_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    /* ------------------------------------------------------------------ */
    /* Validation                                                           */
    /* ------------------------------------------------------------------ */

    /** @return string|WP_Error cleaned text */
    public static function validate_text( $text ) {
        $text = trim( sanitize_textarea_field( (string) $text ) );
        if ( '' === $text ) {
            return new WP_Error( 'empty_message', __( 'Please type a message.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        if ( mb_strlen( $text ) > self::MAX_LEN ) {
            return new WP_Error( 'too_long', __( 'Your message is too long.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        return $text;
    }

    public static function looks_like_spam( $text, $name, $email, $ip ) {
        if ( preg_match_all( '#https?://#i', $text ) > self::MAX_LINKS ) {
            return true;
        }
        $agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( function_exists( 'wp_check_comment_disallowed_list' ) ) {
            return wp_check_comment_disallowed_list( $name, $email, '', $text, $ip, $agent );
        }
        return false;
    }

    /**
     * Fixed-window rate limiter backed by transients.
     *
     * @return bool true when the action is allowed
     */
    public static function rate_limit( $key, $max, $window ) {
        $tkey = 'wpscb_rl_' . md5( $key . '|' . $window );
        $now  = time();
        $data = get_transient( $tkey );
        // The window starts at the first hit and is NOT extended by later hits.
        if ( ! is_array( $data ) || empty( $data['reset'] ) || (int) $data['reset'] <= $now ) {
            $data = array( 'n' => 0, 'reset' => $now + (int) $window );
        }
        if ( (int) $data['n'] >= $max ) {
            return false;
        }
        $data['n']++;
        set_transient( $tkey, $data, max( 1, (int) $data['reset'] - $now ) );
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* API shapes                                                           */
    /* ------------------------------------------------------------------ */

    public static function message_to_api( $m ) {
        return array(
            'id'         => (int) $m['id'],
            'sender'     => $m['sender'],
            'author'     => 'visitor' === $m['sender'] ? null : ( '' !== $m['author'] ? $m['author'] : null ),
            'text'       => $m['body'],
            'created_at' => WPSCB_Chat_DB::iso( $m['created_at'] ),
        );
    }

    public static function conv_to_visitor_api( $conv ) {
        if ( ! $conv ) {
            return null;
        }
        $agent = null;
        if ( ! empty( $conv['assigned_agent_id'] ) ) {
            $a = WPSCB_Chat_Agents::get( $conv['assigned_agent_id'] );
            if ( $a ) {
                $agent = array( 'name' => $a['name'], 'photo' => WPSCB_Chat_Agents::photo_url( $a ) );
            }
        }
        $presence = self::presence();
        return array(
            'id'         => $conv['uuid'],
            'status'     => 'spam' === $conv['status'] ? 'closed' : $conv['status'],
            'agent'      => $agent,
            'online'     => $presence['online'],
            'created_at' => WPSCB_Chat_DB::iso( $conv['created_at'] ),
        );
    }

    public static function conv_to_admin_api( $conv, $full = false ) {
        $agent = null;
        if ( ! empty( $conv['assigned_agent_id'] ) ) {
            $a = WPSCB_Chat_Agents::get( $conv['assigned_agent_id'] );
            if ( $a ) {
                $agent = array( 'id' => $a['id'], 'name' => $a['name'] );
            }
        }
        $last = self::last_message( $conv['id'] );
        $out  = array(
            'id'             => (int) $conv['id'],
            'uuid'           => $conv['uuid'],
            'status'         => $conv['status'],
            'visitor_name'   => $conv['visitor_name'],
            'visitor_email'  => $conv['visitor_email'],
            'assigned_agent' => $agent,
            'last_message'   => $last ? array(
                'text'       => mb_substr( $last['body'], 0, 140 ),
                'sender'     => $last['sender'],
                'created_at' => WPSCB_Chat_DB::iso( $last['created_at'] ),
            ) : null,
            'unread'         => (int) $conv['unread_admin'],
            'page_url'       => $conv['page_url'],
            'updated_at'     => WPSCB_Chat_DB::iso( $conv['updated_at'] ),
            'created_at'     => WPSCB_Chat_DB::iso( $conv['created_at'] ),
        );
        if ( $full ) {
            $out['locale']          = $conv['locale'];
            $out['consent_at']      = WPSCB_Chat_DB::iso( $conv['consent_at'] );
            $out['last_visitor_at'] = WPSCB_Chat_DB::iso( $conv['last_visitor_at'] );
            $out['last_agent_at']   = WPSCB_Chat_DB::iso( $conv['last_agent_at'] );
            $out['tg_linked']       = ! empty( $conv['tg_thread_id'] ) || ! empty( $conv['tg_root_message_id'] );
        }
        return $out;
    }

    /** Admin list with filters. */
    public static function query_conversations( $status, $search, $page, $per_page = 20 ) {
        global $wpdb;
        $where = array( '1=1' );
        $args  = array();
        if ( in_array( $status, array( 'open', 'closed', 'spam' ), true ) ) {
            $where[] = 'status = %s';
            $args[]  = $status;
        } else {
            $where[] = "status <> 'spam'";
        }
        if ( '' !== $search ) {
            $like    = '%' . $wpdb->esc_like( $search ) . '%';
            $where[] = '(visitor_name LIKE %s OR visitor_email LIKE %s OR uuid LIKE %s OR id IN (SELECT conversation_id FROM ' . self::msg_table() . ' WHERE body LIKE %s))';
            array_push( $args, $like, $like, $like, $like );
        }
        $sql_where = implode( ' AND ', $where );
        $total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::conv_table() . " WHERE {$sql_where}", $args ) : 'SELECT COUNT(*) FROM ' . self::conv_table() . " WHERE {$sql_where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $offset    = max( 0, ( $page - 1 ) * $per_page );
        $rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . " WHERE {$sql_where} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return array(
            'items' => array_map( array( __CLASS__, 'conv_to_admin_api' ), $rows ? $rows : array() ),
            'total' => $total,
            'pages' => (int) max( 1, ceil( $total / $per_page ) ),
        );
    }

    public static function unread_total() {
        global $wpdb;
        return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(unread_admin),0) FROM ' . self::conv_table() . " WHERE status = 'open'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
    }

    /* ------------------------------------------------------------------ */
    /* Cron jobs                                                            */
    /* ------------------------------------------------------------------ */

    /** Open conversations whose visitor has been waiting longer than the timeout. */
    public static function find_unanswered( $minutes ) {
        global $wpdb;
        $cut = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $minutes ) * MINUTE_IN_SECONDS );
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::conv_table() . " WHERE status = 'open' AND timeout_notified = 0 AND last_visitor_at IS NOT NULL AND last_visitor_at < %s AND (last_agent_at IS NULL OR last_agent_at < last_visitor_at) LIMIT 50", $cut ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        return $rows ? $rows : array();
    }

    /** Delete conversations older than the retention period (0 = keep forever). */
    public static function purge_old( $days ) {
        global $wpdb;
        $days = (int) $days;
        if ( $days <= 0 ) {
            return 0;
        }
        $cut = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::conv_table() . ' WHERE updated_at < %s LIMIT 500', $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        foreach ( $ids as $id ) {
            self::delete_conversation( $id );
        }
        return count( $ids );
    }

    public static function delete_conversation( $id ) {
        global $wpdb;
        $wpdb->delete( self::msg_table(), array( 'conversation_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete( self::conv_table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /** Plain-text transcript for emails. */
    public static function transcript_text( $conv ) {
        $lines = array();
        foreach ( self::messages( $conv['id'], 0, 1000 ) as $m ) {
            $who = 'visitor' === $m['sender'] ? ( $conv['visitor_name'] ? $conv['visitor_name'] : __( 'You', 'social-chat-buttons' ) ) : ( $m['author'] ? $m['author'] : __( 'Support', 'social-chat-buttons' ) );
            if ( 'system' === $m['sender'] ) {
                $who = '—';
            }
            $lines[] = '[' . get_date_from_gmt( $m['created_at'], 'Y-m-d H:i' ) . '] ' . $who . ': ' . $m['body'];
        }
        return implode( "\n", $lines );
    }
}
