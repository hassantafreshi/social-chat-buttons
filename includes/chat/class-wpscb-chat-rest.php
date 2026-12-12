<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * REST API, namespace wpscb/v1. See docs/live-chat-architecture.md for the contract.
 */
class WPSCB_Chat_REST {

    const NS = 'wpscb/v1';

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        // Never let page caches keep chat responses.
        add_filter( 'rest_post_dispatch', array( $this, 'no_cache_headers' ), 10, 3 );
    }

    public function no_cache_headers( $response, $server, $request ) {
        if ( 0 === strpos( $request->get_route(), '/' . self::NS . '/' ) && $response instanceof WP_REST_Response ) {
            $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
            $response->header( 'X-Robots-Tag', 'noindex' );
        }
        return $response;
    }

    public function register_routes() {
        $public = '__return_true'; // Visitor routes authenticate with the X-WPSCB-Visitor token instead of cookies.

        register_rest_route( self::NS, '/chat/status', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'chat_status' ),
            'permission_callback' => $public,
        ) );
        register_rest_route( self::NS, '/chat/conversation', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'chat_conversation' ),
            'permission_callback' => $public,
        ) );
        register_rest_route( self::NS, '/chat/messages', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'chat_messages' ),
                'permission_callback' => $public,
                'args'                => array( 'after' => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ) ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'chat_send' ),
                'permission_callback' => $public,
            ),
        ) );
        register_rest_route( self::NS, '/chat/close', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'chat_close' ),
            'permission_callback' => $public,
        ) );
        register_rest_route( self::NS, '/chat/contact', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'chat_contact' ),
            'permission_callback' => $public,
        ) );
        register_rest_route( self::NS, '/chat/transcript', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'chat_transcript' ),
            'permission_callback' => $public,
        ) );

        $can_answer = function () {
            return current_user_can( 'wpscb_answer_chats' ) || current_user_can( 'manage_options' );
        };
        $can_manage = function () {
            return current_user_can( 'manage_options' );
        };

        register_rest_route( self::NS, '/admin/conversations', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'admin_conversations' ),
            'permission_callback' => $can_answer,
            'args'                => array(
                'status' => array( 'type' => 'string', 'default' => 'open' ),
                'search' => array( 'type' => 'string', 'default' => '' ),
                'page'   => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
            ),
        ) );
        register_rest_route( self::NS, '/admin/conversations/(?P<id>\d+)', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'admin_conversation' ),
                'permission_callback' => $can_answer,
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'admin_update_conversation' ),
                'permission_callback' => $can_answer,
            ),
        ) );
        register_rest_route( self::NS, '/admin/conversations/(?P<id>\d+)/messages', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'admin_messages' ),
            'permission_callback' => $can_answer,
            'args'                => array( 'after' => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ) ),
        ) );
        register_rest_route( self::NS, '/admin/conversations/(?P<id>\d+)/reply', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'admin_reply' ),
            'permission_callback' => $can_answer,
        ) );
        register_rest_route( self::NS, '/admin/agents', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'admin_agents' ),
                'permission_callback' => $can_manage,
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'admin_create_agent' ),
                'permission_callback' => $can_manage,
            ),
        ) );
        register_rest_route( self::NS, '/admin/agents/(?P<id>\d+)', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'admin_update_agent' ),
                'permission_callback' => $can_manage,
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array( $this, 'admin_delete_agent' ),
                'permission_callback' => $can_manage,
            ),
        ) );
        register_rest_route( self::NS, '/admin/presence', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'admin_presence' ),
            'permission_callback' => $can_manage,
        ) );
        register_rest_route( self::NS, '/admin/modules', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( $this, 'admin_modules' ),
            'permission_callback' => $can_manage,
        ) );
        register_rest_route( self::NS, '/admin/modules/(?P<key>[a-z_]+)', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'admin_toggle_module' ),
            'permission_callback' => $can_manage,
        ) );
        register_rest_route( self::NS, '/admin/settings/chat', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'admin_get_settings' ),
                'permission_callback' => $can_manage,
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'admin_save_settings' ),
                'permission_callback' => $can_manage,
            ),
        ) );
        register_rest_route( self::NS, '/admin/channels/email/test', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'admin_email_test' ),
            'permission_callback' => $can_manage,
        ) );
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    private function ensure_enabled() {
        if ( ! WPSCB_Chat::instance()->is_live_chat_enabled() ) {
            return new WP_Error( 'chat_disabled', __( 'Live chat is not available right now.', 'social-chat-buttons' ), array( 'status' => 403 ) );
        }
        return true;
    }

    /** @return string|WP_Error visitor hash */
    private function visitor_hash( WP_REST_Request $request ) {
        $token = (string) $request->get_header( 'x_wpscb_visitor' );
        if ( ! WPSCB_Chat_Crypto::is_valid_visitor_token( $token ) ) {
            return new WP_Error( 'invalid_token', __( 'Your chat session is invalid. Please reload the page.', 'social-chat-buttons' ), array( 'status' => 401 ) );
        }
        return WPSCB_Chat_Crypto::hash_visitor_token( $token );
    }

    private function client_ip() {
        return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
    }

    private function rate_limited() {
        return new WP_Error( 'rate_limited', __( 'You are sending messages too quickly. Please wait a moment.', 'social-chat-buttons' ), array( 'status' => 429 ) );
    }

    private function admin_conv_or_error( $id ) {
        $conv = WPSCB_Chat_Service::get_conversation( (int) $id );
        if ( ! $conv ) {
            return new WP_Error( 'not_found', __( 'Conversation not found.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        return $conv;
    }

    /* ------------------------------------------------------------------ */
    /* Visitor routes                                                       */
    /* ------------------------------------------------------------------ */

    public function chat_status() {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $p = WPSCB_Chat_Service::presence();
        $s = WPSCB_Chat_Settings::get();
        return rest_ensure_response( array(
            'online'          => $p['online'],
            'agents'          => $p['agents'],
            'next_online'     => $p['next_online'],
            'reply_time_text' => $s['reply_time_text'],
        ) );
    }

    public function chat_conversation( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        $conv = WPSCB_Chat_Service::visitor_conversation( $hash );
        return rest_ensure_response( array(
            'conversation' => WPSCB_Chat_Service::conv_to_visitor_api( $conv ),
            'messages'     => $conv ? array_map( array( 'WPSCB_Chat_Service', 'message_to_api' ), WPSCB_Chat_Service::messages( $conv['id'] ) ) : array(),
        ) );
    }

    public function chat_messages( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        if ( ! WPSCB_Chat_Service::rate_limit( 'poll|' . $hash, 120, MINUTE_IN_SECONDS ) ) {
            return $this->rate_limited();
        }
        // Lets polling-mode channels (Telegram getUpdates) fetch replies without waiting for cron.
        do_action( 'wpscb_chat_visitor_poll' );

        $conv = WPSCB_Chat_Service::visitor_conversation( $hash );
        if ( ! $conv ) {
            return new WP_Error( 'no_conversation', __( 'This conversation has ended.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        // The visitor is watching: agent replies reach them in the widget, so skip reply emails.
        set_transient( 'wpscb_seen_' . (int) $conv['id'], 1, 2 * MINUTE_IN_SECONDS );
        $after = (int) $request->get_param( 'after' );
        return rest_ensure_response( array(
            'messages'     => array_map( array( 'WPSCB_Chat_Service', 'message_to_api' ), WPSCB_Chat_Service::messages( $conv['id'], $after ) ),
            'conversation' => WPSCB_Chat_Service::conv_to_visitor_api( $conv ),
        ) );
    }

    public function chat_send( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        $ip      = $this->client_ip();
        $ip_hash = WPSCB_Chat_Crypto::hash_ip( $ip );
        if ( ! WPSCB_Chat_Service::rate_limit( 'burst|' . $hash, 5, 10 )
            || ! WPSCB_Chat_Service::rate_limit( 'hour|' . $hash, 30, HOUR_IN_SECONDS )
            || ! WPSCB_Chat_Service::rate_limit( 'ip|' . $ip_hash, 60, HOUR_IN_SECONDS ) ) {
            return $this->rate_limited();
        }

        $spam_error = new WP_Error( 'spam', __( 'Your message could not be sent.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        if ( '' !== trim( (string) $request->get_param( 'hp' ) ) ) {
            return $spam_error;
        }

        $text = WPSCB_Chat_Service::validate_text( $request->get_param( 'text' ) );
        if ( is_wp_error( $text ) ) {
            return $text;
        }

        $settings = WPSCB_Chat_Settings::get();
        $name     = mb_substr( sanitize_text_field( (string) $request->get_param( 'name' ) ), 0, 120 );
        $email    = trim( (string) $request->get_param( 'email' ) );
        if ( '' !== $email ) {
            $email = sanitize_email( $email );
            if ( ! is_email( $email ) ) {
                return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
        }

        if ( WPSCB_Chat_Service::looks_like_spam( $text, $name, $email, $ip ) ) {
            return $spam_error;
        }

        $conv = WPSCB_Chat_Service::visitor_conversation( $hash, false );
        if ( ! $conv ) {
            if ( WPSCB_Chat_Service::is_blocked_visitor( $hash, $ip_hash ) ) {
                return $spam_error;
            }
            $t = $request->get_param( 't' );
            if ( null !== $t && '' !== $t && (int) $t < 1500 ) {
                return $spam_error; // Filled in faster than a human can type.
            }
            $online = WPSCB_Chat_Service::presence()['online'];
            if ( '' === $email && ( 'required' === $settings['prechat_form'] || ( ! $online && $settings['require_email_offline'] ) ) ) {
                return new WP_Error( 'email_required', __( 'Please enter your email so we can reply.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            if ( 'required' === $settings['prechat_form'] && '' === $name ) {
                return new WP_Error( 'name_required', __( 'Please enter your name.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $consent = rest_sanitize_boolean( $request->get_param( 'consent' ) );
            if ( '' !== trim( $settings['consent_text'] ) && ! $consent ) {
                return new WP_Error( 'consent_required', __( 'Please accept the privacy terms to start the chat.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $page_url = esc_url_raw( (string) $request->get_param( 'page_url' ) );
            if ( $page_url && wp_parse_url( $page_url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
                $page_url = ''; // Only record pages of this site.
            }
            $locale = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $request->get_param( 'locale' ) );
            $conv   = WPSCB_Chat_Service::create_conversation( $hash, array(
                'name'     => $name,
                'email'    => $email,
                'consent'  => $consent,
                'page_url' => mb_substr( $page_url, 0, 2048 ),
                'locale'   => mb_substr( $locale, 0, 20 ),
                'ip_hash'  => $ip_hash,
            ) );
        } else {
            $update = array();
            if ( '' !== $email && '' === $conv['visitor_email'] ) {
                $update['visitor_email'] = $email; // Email captured later (e.g. from the timeout card).
            }
            if ( '' !== $name && '' === $conv['visitor_name'] ) {
                $update['visitor_name'] = $name;
            }
            if ( $update ) {
                $conv = WPSCB_Chat_Service::update_conversation( $conv['id'], $update );
            }
        }

        $msg  = WPSCB_Chat_Service::add_message( $conv, 'visitor', $text, array( 'channel' => 'web' ) );
        $conv = WPSCB_Chat_Service::get_conversation( $conv['id'] );
        return rest_ensure_response( array(
            'conversation' => WPSCB_Chat_Service::conv_to_visitor_api( $conv ),
            'message'      => WPSCB_Chat_Service::message_to_api( $msg ),
        ) );
    }

    public function chat_close( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        $conv = WPSCB_Chat_Service::visitor_conversation( $hash, false );
        if ( $conv ) {
            WPSCB_Chat_Service::set_status( $conv, 'closed', __( 'the visitor', 'social-chat-buttons' ) );
        }
        return rest_ensure_response( array( 'ok' => true ) );
    }

    /** Visitor leaves (or corrects) an email address during a conversation, e.g. from the no-reply card. */
    public function chat_contact( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        if ( ! WPSCB_Chat_Service::rate_limit( 'contact|' . $hash, 5, HOUR_IN_SECONDS )
            || ! WPSCB_Chat_Service::rate_limit( 'contact-ip|' . WPSCB_Chat_Crypto::hash_ip( $this->client_ip() ), 10, HOUR_IN_SECONDS ) ) {
            return $this->rate_limited();
        }
        $conv = WPSCB_Chat_Service::visitor_conversation( $hash, false );
        if ( ! $conv ) {
            return new WP_Error( 'no_conversation', __( 'There is no conversation to send yet.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        $email = sanitize_email( (string) $request->get_param( 'email' ) );
        if ( ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        if ( strtolower( $conv['visitor_email'] ) !== strtolower( $email ) ) {
            $conv = WPSCB_Chat_Service::update_conversation( $conv['id'], array( 'visitor_email' => $email ) );
            /* translators: %s: email address */
            WPSCB_Chat_Service::add_message( $conv, 'system', sprintf( __( 'The visitor left an email address: %s', 'social-chat-buttons' ), $email ) );
        }
        return rest_ensure_response( array( 'ok' => true ) );
    }

    public function chat_transcript( WP_REST_Request $request ) {
        $ok = $this->ensure_enabled();
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        $hash = $this->visitor_hash( $request );
        if ( is_wp_error( $hash ) ) {
            return $hash;
        }
        if ( ! WPSCB_Chat_Service::rate_limit( 'transcript|' . $hash, 3, HOUR_IN_SECONDS )
            || ! WPSCB_Chat_Service::rate_limit( 'transcript-ip|' . WPSCB_Chat_Crypto::hash_ip( $this->client_ip() ), 5, HOUR_IN_SECONDS ) ) {
            return $this->rate_limited();
        }
        $conv = WPSCB_Chat_Service::visitor_conversation( $hash );
        // Requiring a team reply keeps this endpoint from being used to mail arbitrary text.
        if ( ! $conv || 'spam' === $conv['status'] || empty( $conv['last_agent_at'] ) ) {
            return new WP_Error( 'no_conversation', __( 'There is no conversation to send yet.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        $email = sanitize_email( (string) $request->get_param( 'email' ) );
        if ( '' === $email ) {
            $email = $conv['visitor_email'];
        }
        if ( ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        // Only remember the address if the conversation had none, so a transcript cannot be redirected later.
        if ( '' === $conv['visitor_email'] ) {
            $conv = WPSCB_Chat_Service::update_conversation( $conv['id'], array( 'visitor_email' => $email ) );
        } elseif ( strtolower( $conv['visitor_email'] ) !== strtolower( $email ) ) {
            return new WP_Error( 'invalid_email', __( 'Please use the email address you gave at the start of this conversation.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        $sent = WPSCB_Channel_Email::send_transcript( $conv, $email );
        if ( ! $sent ) {
            return new WP_Error( 'mail_failed', __( 'The email could not be sent. Please try again later.', 'social-chat-buttons' ), array( 'status' => 500 ) );
        }
        return rest_ensure_response( array( 'ok' => true ) );
    }

    /* ------------------------------------------------------------------ */
    /* Admin routes                                                         */
    /* ------------------------------------------------------------------ */

    public function admin_conversations( WP_REST_Request $request ) {
        do_action( 'wpscb_chat_visitor_poll' );
        return rest_ensure_response( WPSCB_Chat_Service::query_conversations(
            sanitize_key( $request->get_param( 'status' ) ),
            sanitize_text_field( (string) $request->get_param( 'search' ) ),
            max( 1, (int) $request->get_param( 'page' ) )
        ) );
    }

    public function admin_conversation( WP_REST_Request $request ) {
        $conv = $this->admin_conv_or_error( $request['id'] );
        if ( is_wp_error( $conv ) ) {
            return $conv;
        }
        if ( (int) $conv['unread_admin'] > 0 ) {
            global $wpdb;
            $wpdb->update( WPSCB_Chat_DB::table( 'conversations' ), array( 'unread_admin' => 0 ), array( 'id' => (int) $conv['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $conv['unread_admin'] = 0;
        }
        return rest_ensure_response( array(
            'conversation' => WPSCB_Chat_Service::conv_to_admin_api( $conv, true ),
            'messages'     => array_map( array( 'WPSCB_Chat_Service', 'message_to_api' ), WPSCB_Chat_Service::messages( $conv['id'], 0, 1000 ) ),
        ) );
    }

    public function admin_messages( WP_REST_Request $request ) {
        do_action( 'wpscb_chat_visitor_poll' );
        $conv = $this->admin_conv_or_error( $request['id'] );
        if ( is_wp_error( $conv ) ) {
            return $conv;
        }
        $messages = WPSCB_Chat_Service::messages( $conv['id'], (int) $request->get_param( 'after' ) );
        if ( $messages && (int) $conv['unread_admin'] > 0 ) {
            global $wpdb;
            $wpdb->update( WPSCB_Chat_DB::table( 'conversations' ), array( 'unread_admin' => 0 ), array( 'id' => (int) $conv['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
        return rest_ensure_response( array(
            'messages' => array_map( array( 'WPSCB_Chat_Service', 'message_to_api' ), $messages ),
        ) );
    }

    public function admin_reply( WP_REST_Request $request ) {
        $conv = $this->admin_conv_or_error( $request['id'] );
        if ( is_wp_error( $conv ) ) {
            return $conv;
        }
        $text = WPSCB_Chat_Service::validate_text( $request->get_param( 'text' ) );
        if ( is_wp_error( $text ) ) {
            return $text;
        }
        if ( 'open' !== $conv['status'] ) {
            $newer = WPSCB_Chat_Service::newer_open_conversation( $conv );
            if ( $newer ) {
                return new WP_Error(
                    'newer_conversation',
                    /* translators: %d: conversation number */
                    sprintf( __( 'This visitor has started a newer conversation (#%d). Please answer there.', 'social-chat-buttons' ), $newer['id'] ),
                    array( 'status' => 409, 'conversation_id' => (int) $newer['id'] )
                );
            }
            $conv = WPSCB_Chat_Service::set_status( $conv, 'open' );
        }
        $user  = wp_get_current_user();
        $agent = WPSCB_Chat_Agents::find_by_wp_user( $user->ID );
        $msg   = WPSCB_Chat_Service::add_message( $conv, 'agent', $text, array(
            'agent_id' => $agent ? $agent['id'] : 0,
            'author'   => $agent ? $agent['name'] : $user->display_name,
            'channel'  => 'admin',
        ) );
        return rest_ensure_response( array( 'message' => WPSCB_Chat_Service::message_to_api( $msg ) ) );
    }

    public function admin_update_conversation( WP_REST_Request $request ) {
        $conv = $this->admin_conv_or_error( $request['id'] );
        if ( is_wp_error( $conv ) ) {
            return $conv;
        }
        $user = wp_get_current_user();
        if ( null !== $request->get_param( 'assigned_agent_id' ) ) {
            $conv = WPSCB_Chat_Service::assign( $conv, absint( $request->get_param( 'assigned_agent_id' ) ) );
            if ( is_wp_error( $conv ) ) {
                return $conv;
            }
        }
        $status = $request->get_param( 'status' );
        if ( null !== $status ) {
            $status = sanitize_key( $status );
            if ( ! in_array( $status, array( 'open', 'closed', 'spam' ), true ) ) {
                return new WP_Error( 'invalid_status', __( 'Invalid status.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $conv = WPSCB_Chat_Service::set_status( $conv, $status, $user->display_name );
        }
        return rest_ensure_response( array( 'conversation' => WPSCB_Chat_Service::conv_to_admin_api( $conv, true ) ) );
    }

    public function admin_agents() {
        return rest_ensure_response( array( 'items' => array_map( array( 'WPSCB_Chat_Agents', 'to_api' ), WPSCB_Chat_Agents::all() ) ) );
    }

    public function admin_create_agent( WP_REST_Request $request ) {
        $agent = WPSCB_Chat_Agents::create( $request->get_json_params() ? $request->get_json_params() : $request->get_params() );
        if ( is_wp_error( $agent ) ) {
            return $agent;
        }
        return rest_ensure_response( array( 'agent' => WPSCB_Chat_Agents::to_api( $agent ) ) );
    }

    public function admin_update_agent( WP_REST_Request $request ) {
        $params = $request->get_json_params() ? $request->get_json_params() : $request->get_params();
        unset( $params['id'] );
        $agent = WPSCB_Chat_Agents::update( (int) $request['id'], $params );
        if ( is_wp_error( $agent ) ) {
            return $agent;
        }
        return rest_ensure_response( array( 'agent' => WPSCB_Chat_Agents::to_api( $agent ) ) );
    }

    public function admin_delete_agent( WP_REST_Request $request ) {
        if ( ! WPSCB_Chat_Agents::get( (int) $request['id'] ) ) {
            return new WP_Error( 'not_found', __( 'Agent not found.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        WPSCB_Chat_Agents::delete( (int) $request['id'] );
        return rest_ensure_response( array( 'deleted' => true ) );
    }

    public function admin_presence() {
        $online  = array();
        $offline = array();
        foreach ( WPSCB_Chat_Agents::all( true ) as $a ) {
            $api = WPSCB_Chat_Agents::to_api( $a );
            if ( $api['online_now'] ) {
                $online[] = array( 'id' => $a['id'], 'name' => $a['name'], 'until' => $api['next_change'] );
            } else {
                $offline[] = array( 'id' => $a['id'], 'name' => $a['name'], 'next_online' => $a['paused'] ? null : $api['next_change'] );
            }
        }
        return rest_ensure_response( array( 'online' => $online, 'offline' => $offline ) );
    }

    public function admin_modules() {
        return rest_ensure_response( array( 'items' => WPSCB_Chat_Modules::all() ) );
    }

    public function admin_toggle_module( WP_REST_Request $request ) {
        $res = WPSCB_Chat_Modules::set_enabled( sanitize_key( $request['key'] ), rest_sanitize_boolean( $request->get_param( 'enabled' ) ) );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        return rest_ensure_response( array( 'module' => $res ) );
    }

    public function admin_get_settings() {
        return rest_ensure_response( WPSCB_Chat_Settings::get() );
    }

    public function admin_save_settings( WP_REST_Request $request ) {
        $params = $request->get_json_params() ? $request->get_json_params() : $request->get_params();
        return rest_ensure_response( WPSCB_Chat_Settings::save( $params ) );
    }

    public function admin_email_test() {
        $settings = WPSCB_Chat_Settings::get();
        $to       = $settings['notify_email'] ? $settings['notify_email'] : get_option( 'admin_email' );
        $ok       = WPSCB_Channel_Email::send_test( $to );
        return rest_ensure_response( array(
            'ok'      => $ok,
            /* translators: %s: email address */
            'message' => $ok ? sprintf( __( 'Test email sent to %s.', 'social-chat-buttons' ), $to ) : __( 'WordPress could not send the email. Check your site mail (SMTP) setup.', 'social-chat-buttons' ),
        ) );
    }
}
