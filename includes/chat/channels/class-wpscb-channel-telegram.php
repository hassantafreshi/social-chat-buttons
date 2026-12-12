<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Telegram channel (Bot API, free).
 *
 * Team mode:  a supergroup with Topics enabled; the bot (admin with "Manage topics") opens one
 *             topic per conversation and agents simply write inside it.
 * Solo mode:  a private chat with the bot. Uses private-chat topics when the bot has them
 *             (Bot API 9.4+), otherwise agents answer with Telegram's "Reply" on the visitor message.
 *
 * Updates arrive by webhook (needs public HTTPS) or by polling getUpdates (WP-Cron + piggybacking
 * on visitor polls). The API base URL is configurable so a self-deployed relay can be used where
 * api.telegram.org is blocked.
 */
class WPSCB_Channel_Telegram {

    const OPTION = 'wpscb_telegram';
    const NS     = 'wpscb/v1';

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
        add_action( 'wpscb_chat_message_created', array( $this, 'on_message' ), 10, 2 );
        add_action( 'wpscb_chat_conversation_status', array( $this, 'on_status' ), 10, 3 );
        add_action( 'wpscb_chat_conversation_assigned', array( $this, 'on_assigned' ), 10, 2 );
        add_action( 'wpscb_chat_unanswered', array( $this, 'on_unanswered' ) );
        add_action( 'wpscb_chat_visitor_poll', array( $this, 'maybe_poll_visitor' ) );
        add_action( 'wpscb_chat_minutely', array( $this, 'maybe_poll' ) );
        add_action( 'wpscb_tg_retry', array( $this, 'retry' ), 10, 3 );
        add_filter( 'wpscb_module_status', array( $this, 'module_status' ), 10, 2 );
    }

    /* ------------------------------------------------------------------ */
    /* State                                                                */
    /* ------------------------------------------------------------------ */

    public static function state() {
        $defaults = array(
            'token'          => '',
            'bot_id'         => 0,
            'bot_username'   => '',
            'mode'           => 'group',
            'chat_id'        => 0,
            'chat_title'     => '',
            'link_code'      => '',
            'update_mode'    => 'webhook',
            'api_base'       => 'https://api.telegram.org',
            'webhook_secret' => '',
            'webhook_ok'     => false,
            'topics'         => null,
            'offset'         => 0,
            'last_error'     => '',
        );
        $s = get_option( self::OPTION, array() );
        return wp_parse_args( is_array( $s ) ? $s : array(), $defaults );
    }

    private static function save_state( $state ) {
        update_option( self::OPTION, $state, false );
    }

    private static function patch( $fields ) {
        $s = array_merge( self::state(), $fields );
        self::save_state( $s );
        return $s;
    }

    private static function token() {
        return WPSCB_Chat_Crypto::decrypt( self::state()['token'] );
    }

    public static function is_ready() {
        $s = self::state();
        return WPSCB_Chat_Modules::is_enabled( 'telegram' ) && '' !== $s['token'] && ! empty( $s['chat_id'] );
    }

    public static function webhook_url() {
        return rest_url( self::NS . '/telegram/webhook' );
    }

    /** Public shape (the token is write-only). */
    public static function to_api() {
        $s = self::state();
        return array(
            'configured'   => '' !== $s['token'],
            'bot_username' => $s['bot_username'],
            'mode'         => $s['mode'],
            'chat_id'      => (int) $s['chat_id'],
            'chat_title'   => $s['chat_title'],
            'linked'       => ! empty( $s['chat_id'] ),
            'link_code'    => $s['link_code'],
            'update_mode'  => $s['update_mode'],
            'api_base'     => $s['api_base'],
            'webhook_url'  => self::webhook_url(),
            'webhook_ok'   => (bool) $s['webhook_ok'],
            'topics'       => $s['topics'],
            'last_error'   => $s['last_error'],
        );
    }

    public function module_status( $status, $key ) {
        if ( 'telegram' !== $key ) {
            return $status;
        }
        $s = self::state();
        if ( '' === $s['token'] ) {
            return array( 'configured' => false, 'status' => 'not_configured', 'status_text' => __( 'Connect your bot', 'social-chat-buttons' ) );
        }
        if ( empty( $s['chat_id'] ) ) {
            return array( 'configured' => false, 'status' => 'not_configured', 'status_text' => __( 'Waiting for /link in Telegram', 'social-chat-buttons' ) );
        }
        if ( '' !== $s['last_error'] ) {
            return array( 'configured' => true, 'status' => 'error', 'status_text' => $s['last_error'] );
        }
        /* translators: %s: Telegram chat title */
        return array( 'configured' => true, 'status' => 'ok', 'status_text' => sprintf( __( 'Connected to %s', 'social-chat-buttons' ), $s['chat_title'] ) );
    }

    /* ------------------------------------------------------------------ */
    /* Bot API client                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * @return array|WP_Error decoded "result"
     */
    public static function api( $method, $params = array(), $token = null, $timeout = 10 ) {
        $s     = self::state();
        $token = null === $token ? self::token() : $token;
        if ( '' === $token ) {
            return new WP_Error( 'tg_not_configured', __( 'Telegram is not connected.', 'social-chat-buttons' ) );
        }
        $base = untrailingslashit( $s['api_base'] ? $s['api_base'] : 'https://api.telegram.org' );
        $res  = wp_remote_post( $base . '/bot' . $token . '/' . $method, array(
            'timeout' => $timeout,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => wp_json_encode( (object) $params ),
        ) );
        if ( is_wp_error( $res ) ) {
            return new WP_Error( 'tg_http', sprintf(
                /* translators: %s: technical error message */
                __( 'Could not reach Telegram (%s). If your host blocks Telegram, use a relay in Advanced settings.', 'social-chat-buttons' ),
                $res->get_error_message()
            ) );
        }
        $body = json_decode( wp_remote_retrieve_body( $res ), true );
        if ( ! is_array( $body ) ) {
            return new WP_Error( 'tg_bad_response', __( 'Unexpected response from Telegram.', 'social-chat-buttons' ) );
        }
        if ( empty( $body['ok'] ) ) {
            // A basic group was upgraded to a supergroup (e.g. Topics enabled): follow the new id.
            if ( ! empty( $body['parameters']['migrate_to_chat_id'] ) && isset( $params['chat_id'] ) && (int) $params['chat_id'] === (int) $s['chat_id'] ) {
                self::patch( array( 'chat_id' => (int) $body['parameters']['migrate_to_chat_id'], 'topics' => null ) );
            }
            $retry = isset( $body['parameters']['retry_after'] ) ? (int) $body['parameters']['retry_after'] : 0;
            return new WP_Error( 'tg_api', isset( $body['description'] ) ? (string) $body['description'] : 'Telegram error', array(
                'code'        => isset( $body['error_code'] ) ? (int) $body['error_code'] : 0,
                'retry_after' => $retry,
            ) );
        }
        return isset( $body['result'] ) ? $body['result'] : true;
    }

    /** Send with one automatic retry (via cron) when Telegram rate-limits us. */
    private static function send( $method, $params, $message_id = 0 ) {
        $r = self::api( $method, $params );
        if ( is_wp_error( $r ) ) {
            $data = $r->get_error_data();
            if ( is_array( $data ) && ! empty( $data['retry_after'] ) ) {
                wp_schedule_single_event( time() + (int) $data['retry_after'] + 1, 'wpscb_tg_retry', array( $method, $params, (int) $message_id ) );
            } else {
                self::patch( array( 'last_error' => $r->get_error_message() ) );
            }
            return $r;
        }
        if ( '' !== self::state()['last_error'] ) {
            self::patch( array( 'last_error' => '' ) );
        }
        if ( $message_id && is_array( $r ) && isset( $r['message_id'] ) ) {
            WPSCB_Chat_Service::set_external_id( $message_id, $r['message_id'] );
        }
        return $r;
    }

    public function retry( $method, $params, $message_id ) {
        $r = self::api( $method, $params );
        if ( ! is_wp_error( $r ) && $message_id && is_array( $r ) && isset( $r['message_id'] ) ) {
            WPSCB_Chat_Service::set_external_id( $message_id, $r['message_id'] );
        }
    }

    private static function h( $text ) {
        return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }

    private static function mention( $agent ) {
        if ( ! empty( $agent['telegram_username'] ) ) {
            return '@' . self::h( $agent['telegram_username'] );
        }
        if ( ! empty( $agent['telegram_user_id'] ) ) {
            return '<a href="tg://user?id=' . (int) $agent['telegram_user_id'] . '">' . self::h( $agent['name'] ) . '</a>';
        }
        return self::h( $agent['name'] );
    }

    private static function visitor_label( $conv ) {
        if ( $conv['visitor_name'] ) {
            return $conv['visitor_name'];
        }
        /* translators: %d: conversation number */
        return sprintf( __( 'Visitor #%d', 'social-chat-buttons' ), $conv['id'] );
    }

    private static function base_params( $conv ) {
        $s = self::state();
        $p = array( 'chat_id' => (int) $s['chat_id'], 'parse_mode' => 'HTML', 'link_preview_options' => array( 'is_disabled' => true ) );
        if ( ! empty( $conv['tg_thread_id'] ) ) {
            $p['message_thread_id'] = (int) $conv['tg_thread_id'];
        }
        return $p;
    }

    private static function prefix( $conv ) {
        // Without a topic every line needs the reference so agents know which chat it is.
        return empty( $conv['tg_thread_id'] ) ? '<b>#' . (int) $conv['id'] . '</b> ' : '';
    }

    /* ------------------------------------------------------------------ */
    /* Outgoing                                                             */
    /* ------------------------------------------------------------------ */

    /** Create the topic + header card for a conversation the first time it needs one. */
    private static function ensure_thread( $conv ) {
        if ( ! empty( $conv['tg_root_message_id'] ) ) {
            return $conv;
        }
        $s = self::state();
        // One request at a time per conversation, so two quick messages don't open two topics.
        $lock = 'wpscb_tg_thread_' . $conv['id'];
        if ( get_transient( $lock ) ) {
            return WPSCB_Chat_Service::get_conversation( $conv['id'] );
        }
        set_transient( $lock, 1, 30 );

        if ( false !== $s['topics'] ) {
            $topic = self::api( 'createForumTopic', array(
                'chat_id'    => (int) $s['chat_id'],
                'name'       => mb_substr( '#' . $conv['id'] . ' · ' . self::visitor_label( $conv ), 0, 128 ),
                'icon_color' => 7322096,
            ) );
            if ( ! is_wp_error( $topic ) && isset( $topic['message_thread_id'] ) ) {
                $conv = WPSCB_Chat_Service::update_conversation( $conv['id'], array( 'tg_thread_id' => (int) $topic['message_thread_id'] ) );
                if ( true !== $s['topics'] ) {
                    self::patch( array( 'topics' => true ) );
                }
            } elseif ( is_wp_error( $topic ) ) {
                $data = $topic->get_error_data();
                // 400 = topics not enabled / not a forum / not allowed in this private chat → stop trying.
                if ( is_array( $data ) && 400 === (int) $data['code'] ) {
                    self::patch( array( 'topics' => false ) );
                }
            }
        }

        $lines   = array();
        $lines[] = '💬 <b>' . self::h( self::visitor_label( $conv ) ) . '</b> · #' . (int) $conv['id'];
        if ( $conv['visitor_email'] ) {
            $lines[] = '✉️ ' . self::h( $conv['visitor_email'] );
        }
        if ( $conv['page_url'] ) {
            $lines[] = '🔗 ' . self::h( $conv['page_url'] );
        }
        if ( $conv['locale'] ) {
            $lines[] = '🌐 ' . self::h( $conv['locale'] );
        }
        $notify = WPSCB_Chat_Service::agents_to_notify( $conv );
        if ( $notify ) {
            $lines[] = '👥 ' . implode( ' ', array_map( array( __CLASS__, 'mention' ), $notify ) );
        }
        $lines[] = empty( $conv['tg_thread_id'] )
            ? '<i>' . self::h( __( 'Reply to a visitor message (swipe → Reply) to answer.', 'social-chat-buttons' ) ) . '</i>'
            : '<i>' . self::h( __( 'Write in this topic to answer the visitor.', 'social-chat-buttons' ) ) . '</i>';

        $params                 = self::base_params( $conv );
        $params['text']         = implode( "\n", $lines );
        $params['reply_markup'] = self::keyboard( $conv );
        $r                      = self::api( 'sendMessage', $params );
        if ( ! is_wp_error( $r ) && isset( $r['message_id'] ) ) {
            $conv = WPSCB_Chat_Service::update_conversation( $conv['id'], array( 'tg_root_message_id' => (int) $r['message_id'] ) );
        } elseif ( is_wp_error( $r ) ) {
            self::patch( array( 'last_error' => $r->get_error_message() ) );
        }
        delete_transient( $lock );
        return $conv;
    }

    private static function keyboard( $conv ) {
        $buttons = array();
        if ( 'open' === $conv['status'] && empty( $conv['assigned_agent_id'] ) ) {
            $buttons[] = array( 'text' => '✋ ' . __( 'Claim', 'social-chat-buttons' ), 'callback_data' => 'claim:' . (int) $conv['id'] );
        }
        if ( 'open' === $conv['status'] ) {
            $buttons[] = array( 'text' => '✅ ' . __( 'Close', 'social-chat-buttons' ), 'callback_data' => 'close:' . (int) $conv['id'] );
        }
        return array( 'inline_keyboard' => $buttons ? array( $buttons ) : array() );
    }

    private static function refresh_keyboard( $conv ) {
        if ( empty( $conv['tg_root_message_id'] ) ) {
            return;
        }
        self::api( 'editMessageReplyMarkup', array(
            'chat_id'      => (int) self::state()['chat_id'],
            'message_id'   => (int) $conv['tg_root_message_id'],
            'reply_markup' => self::keyboard( $conv ),
        ) );
    }

    public function on_message( $message, $conv ) {
        if ( ! self::is_ready() || 'telegram' === $message['channel'] ) {
            return; // Messages that came from Telegram are not echoed back.
        }
        if ( 'visitor' === $message['sender'] ) {
            $conv            = self::ensure_thread( $conv );
            $params          = self::base_params( $conv );
            $params['text']  = self::prefix( $conv ) . '👤 ' . self::h( $message['body'] );
            self::send( 'sendMessage', $params, $message['id'] );
        } elseif ( 'system' === $message['sender'] ) {
            if ( empty( $conv['tg_root_message_id'] ) ) {
                return;
            }
            $params         = self::base_params( $conv );
            $params['text'] = self::prefix( $conv ) . 'ℹ️ <i>' . self::h( $message['body'] ) . '</i>';
            self::send( 'sendMessage', $params );
        } elseif ( 'agent' === $message['sender'] && 'admin' === $message['channel'] ) {
            if ( empty( $conv['tg_root_message_id'] ) ) {
                return;
            }
            $params         = self::base_params( $conv );
            $params['text'] = self::prefix( $conv ) . '🖥 <b>' . self::h( $message['author'] ) . '</b>: ' . self::h( $message['body'] );
            self::send( 'sendMessage', $params, $message['id'] );
        }
    }

    public function on_status( $conv, $old, $actor ) {
        if ( ! self::is_ready() || empty( $conv['tg_root_message_id'] ) ) {
            return;
        }
        $params = self::base_params( $conv );
        if ( 'telegram' === $actor ) {
            // An agent wrote in a closed topic: just reopen it, no extra notice needed.
            if ( 'open' === $conv['status'] && ! empty( $conv['tg_thread_id'] ) ) {
                self::api( 'reopenForumTopic', array( 'chat_id' => (int) self::state()['chat_id'], 'message_thread_id' => (int) $conv['tg_thread_id'] ) );
            }
            self::refresh_keyboard( $conv );
            return;
        }
        if ( 'closed' === $conv['status'] || 'spam' === $conv['status'] ) {
            /* translators: %s: who closed the conversation */
            $params['text'] = self::prefix( $conv ) . '🔒 ' . self::h( $actor ? sprintf( __( 'Closed by %s', 'social-chat-buttons' ), $actor ) : __( 'Conversation closed', 'social-chat-buttons' ) );
            self::send( 'sendMessage', $params );
            if ( ! empty( $conv['tg_thread_id'] ) ) {
                self::api( 'closeForumTopic', array( 'chat_id' => (int) self::state()['chat_id'], 'message_thread_id' => (int) $conv['tg_thread_id'] ) );
            }
        } elseif ( 'open' === $conv['status'] ) {
            if ( ! empty( $conv['tg_thread_id'] ) ) {
                self::api( 'reopenForumTopic', array( 'chat_id' => (int) self::state()['chat_id'], 'message_thread_id' => (int) $conv['tg_thread_id'] ) );
            }
            $params['text'] = self::prefix( $conv ) . '🔓 ' . self::h( __( 'Conversation reopened', 'social-chat-buttons' ) );
            self::send( 'sendMessage', $params );
        }
        self::refresh_keyboard( $conv );
    }

    public function on_assigned( $conv, $agent ) {
        if ( ! self::is_ready() || empty( $conv['tg_root_message_id'] ) ) {
            return;
        }
        $params         = self::base_params( $conv );
        /* translators: %s: agent name or @mention */
        $params['text'] = self::prefix( $conv ) . '✋ ' . sprintf( self::h( __( 'Claimed by %s', 'social-chat-buttons' ) ), self::mention( $agent ) );
        self::send( 'sendMessage', $params );
        if ( ! empty( $conv['tg_thread_id'] ) ) {
            self::api( 'editForumTopic', array(
                'chat_id'           => (int) self::state()['chat_id'],
                'message_thread_id' => (int) $conv['tg_thread_id'],
                'name'              => mb_substr( '✅ ' . $agent['name'] . ' · #' . $conv['id'] . ' ' . self::visitor_label( $conv ), 0, 128 ),
            ) );
        }
        self::refresh_keyboard( $conv );
    }

    public function on_unanswered( $conv ) {
        if ( ! self::is_ready() || empty( $conv['tg_root_message_id'] ) ) {
            return;
        }
        $mentions = array_map( array( __CLASS__, 'mention' ), WPSCB_Chat_Service::agents_to_notify( $conv ) );
        $params   = self::base_params( $conv );
        $params['text'] = self::prefix( $conv ) . '⏰ ' . self::h( __( 'The visitor is still waiting for an answer.', 'social-chat-buttons' ) ) . ( $mentions ? ' ' . implode( ' ', $mentions ) : '' );
        self::send( 'sendMessage', $params );
    }

    /* ------------------------------------------------------------------ */
    /* Incoming                                                             */
    /* ------------------------------------------------------------------ */

    public static function process_update( $update ) {
        if ( ! is_array( $update ) ) {
            return;
        }
        if ( isset( $update['callback_query'] ) ) {
            self::process_callback( $update['callback_query'] );
            return;
        }
        $msg = isset( $update['message'] ) ? $update['message'] : null;
        if ( ! is_array( $msg ) || empty( $msg['chat']['id'] ) ) {
            return;
        }
        $from = isset( $msg['from'] ) ? $msg['from'] : array();
        if ( ! empty( $from['is_bot'] ) ) {
            return;
        }
        $s       = self::state();
        $chat_id = (int) $msg['chat']['id'];
        $text    = isset( $msg['text'] ) ? (string) $msg['text'] : ( isset( $msg['caption'] ) ? (string) $msg['caption'] : '' );

        // Group -> supergroup migration: Telegram announces it in both chats.
        if ( ! empty( $msg['migrate_to_chat_id'] ) && (int) $s['chat_id'] === $chat_id ) {
            self::patch( array( 'chat_id' => (int) $msg['migrate_to_chat_id'], 'topics' => null ) );
            return;
        }
        if ( ! empty( $msg['migrate_from_chat_id'] ) && (int) $s['chat_id'] === (int) $msg['migrate_from_chat_id'] ) {
            self::patch( array( 'chat_id' => $chat_id, 'topics' => null ) );
            return;
        }

        // Linking: "/link CODE" (also "/link@botname CODE").
        if ( preg_match( '#^/link(?:@\w+)?\s+([A-Z0-9]{6,12})\s*$#i', trim( $text ), $m ) ) {
            if ( '' !== $s['link_code'] && hash_equals( strtoupper( $s['link_code'] ), strtoupper( $m[1] ) ) ) {
                $type  = isset( $msg['chat']['type'] ) ? $msg['chat']['type'] : 'private';
                $title = 'private' === $type
                    ? trim( ( isset( $msg['chat']['first_name'] ) ? $msg['chat']['first_name'] : '' ) . ' ' . ( isset( $msg['chat']['last_name'] ) ? $msg['chat']['last_name'] : '' ) )
                    : ( isset( $msg['chat']['title'] ) ? $msg['chat']['title'] : '' );
                self::patch( array(
                    'chat_id'    => $chat_id,
                    'chat_title' => $title,
                    'mode'       => 'private' === $type ? 'private' : 'group',
                    'link_code'  => '',
                    'topics'     => 'private' === $type ? null : ( ! empty( $msg['chat']['is_forum'] ) ? null : false ),
                    'last_error' => '',
                ) );
                self::api( 'sendMessage', array(
                    'chat_id' => $chat_id,
                    'text'    => '✅ ' . __( 'Connected! New chats from your website will appear here.', 'social-chat-buttons' ),
                ) );
            }
            return;
        }

        if ( empty( $s['chat_id'] ) || (int) $s['chat_id'] !== $chat_id ) {
            return; // Not our support chat.
        }
        if ( ! WPSCB_Chat_Modules::is_enabled( 'telegram' ) ) {
            return; // Add-on switched off: only /link (above) is handled.
        }

        $conv = null;
        if ( ! empty( $msg['message_thread_id'] ) && ( ! empty( $msg['is_topic_message'] ) || 'private' === ( isset( $msg['chat']['type'] ) ? $msg['chat']['type'] : '' ) ) ) {
            $conv = WPSCB_Chat_Service::find_by_thread( (int) $msg['message_thread_id'] );
        }
        if ( ! $conv && ! empty( $msg['reply_to_message']['message_id'] ) ) {
            $conv = WPSCB_Chat_Service::find_by_external_message( (string) $msg['reply_to_message']['message_id'] );
        }
        if ( ! $conv ) {
            if ( 'private' === $s['mode'] && '' !== $text && 0 !== strpos( $text, '/' ) ) {
                self::api( 'sendMessage', array(
                    'chat_id' => $chat_id,
                    'text'    => __( 'To answer a visitor, reply to their message (swipe left → Reply).', 'social-chat-buttons' ),
                ) );
            }
            return;
        }

        $agent  = WPSCB_Chat_Agents::find_by_telegram( isset( $from['id'] ) ? (int) $from['id'] : 0, isset( $from['username'] ) ? $from['username'] : '' );
        $author = $agent ? $agent['name'] : trim( ( isset( $from['first_name'] ) ? $from['first_name'] : '' ) . ' ' . ( isset( $from['last_name'] ) ? $from['last_name'] : '' ) );

        if ( preg_match( '#^/close(?:@\w+)?\s*$#i', trim( $text ) ) ) {
            WPSCB_Chat_Service::set_status( $conv, 'closed', $author );
            return;
        }
        if ( '' === trim( $text ) ) {
            self::api( 'sendMessage', array_merge( self::base_params( $conv ), array(
                'text' => self::h( __( 'Only text messages are delivered to the website for now.', 'social-chat-buttons' ) ),
            ) ) );
            return;
        }
        if ( 'open' !== $conv['status'] ) {
            $newer = WPSCB_Chat_Service::newer_open_conversation( $conv );
            if ( $newer ) {
                self::api( 'sendMessage', array_merge( self::base_params( $conv ), array(
                    /* translators: %d: conversation number */
                    'text' => self::h( sprintf( __( 'Not delivered: this visitor has started a newer conversation (#%d). Please answer there.', 'social-chat-buttons' ), $newer['id'] ) ),
                ) ) );
                return;
            }
            $conv = WPSCB_Chat_Service::set_status( $conv, 'open', 'telegram' );
        }
        $text = mb_substr( sanitize_textarea_field( $text ), 0, WPSCB_Chat_Service::MAX_LEN );
        WPSCB_Chat_Service::add_message( $conv, 'agent', $text, array(
            'agent_id'    => $agent ? $agent['id'] : 0,
            'author'      => $author ? $author : __( 'Support', 'social-chat-buttons' ),
            'channel'     => 'telegram',
            'external_id' => isset( $msg['message_id'] ) ? (string) $msg['message_id'] : '',
        ) );
    }

    private static function process_callback( $cq ) {
        $s    = self::state();
        $data = isset( $cq['data'] ) ? (string) $cq['data'] : '';
        $from = isset( $cq['from'] ) ? $cq['from'] : array();
        $chat = isset( $cq['message']['chat']['id'] ) ? (int) $cq['message']['chat']['id'] : 0;
        $answer = function ( $text ) use ( $cq ) {
            WPSCB_Channel_Telegram::api( 'answerCallbackQuery', array( 'callback_query_id' => $cq['id'], 'text' => $text ) );
        };
        if ( ! $chat || (int) $s['chat_id'] !== $chat || ! preg_match( '/^(claim|close):(\d+)$/', $data, $m ) ) {
            $answer( '' );
            return;
        }
        $conv = WPSCB_Chat_Service::get_conversation( (int) $m[2] );
        if ( ! $conv ) {
            $answer( __( 'Conversation not found.', 'social-chat-buttons' ) );
            return;
        }
        $agent = WPSCB_Chat_Agents::find_by_telegram( isset( $from['id'] ) ? (int) $from['id'] : 0, isset( $from['username'] ) ? $from['username'] : '' );
        $name  = $agent ? $agent['name'] : ( isset( $from['first_name'] ) ? $from['first_name'] : '' );

        if ( 'close' === $m[1] ) {
            WPSCB_Chat_Service::set_status( $conv, 'closed', $name );
            $answer( __( 'Closed.', 'social-chat-buttons' ) );
            return;
        }
        if ( ! $agent ) {
            $answer( __( 'Add yourself on the Agents page in WordPress (with your Telegram username) to claim chats.', 'social-chat-buttons' ) );
            return;
        }
        if ( ! empty( $conv['assigned_agent_id'] ) && (int) $conv['assigned_agent_id'] !== (int) $agent['id'] ) {
            $owner = WPSCB_Chat_Agents::get( $conv['assigned_agent_id'] );
            /* translators: %s: agent name */
            $answer( sprintf( __( 'Already claimed by %s.', 'social-chat-buttons' ), $owner ? $owner['name'] : '?' ) );
            return;
        }
        WPSCB_Chat_Service::assign( $conv, $agent['id'] );
        $answer( __( 'This chat is yours.', 'social-chat-buttons' ) );
    }

    /** Polling mode (cron / admin screens): fetch updates at most every 4 seconds. */
    public function maybe_poll() {
        $s = self::state();
        if ( 'polling' !== $s['update_mode'] || '' === $s['token'] ) {
            return;
        }
        $linking = empty( $s['chat_id'] ) && '' !== $s['link_code'];
        if ( ! $linking && ! WPSCB_Chat_Modules::is_enabled( 'telegram' ) ) {
            return;
        }
        if ( get_transient( 'wpscb_tg_poll_lock' ) ) {
            return;
        }
        set_transient( 'wpscb_tg_poll_lock', 1, 4 );
        self::poll_once();
    }

    /**
     * Piggyback on visitor polls with a short timeout, so replies arrive quickly without
     * slowing visitors down when Telegram is unreachable (cron keeps trying meanwhile).
     */
    public function maybe_poll_visitor() {
        $s = self::state();
        if ( '' !== $s['last_error'] ) {
            return;
        }
        if ( 'polling' !== $s['update_mode'] || '' === $s['token'] || ! WPSCB_Chat_Modules::is_enabled( 'telegram' ) ) {
            return;
        }
        if ( get_transient( 'wpscb_tg_poll_lock' ) ) {
            return;
        }
        set_transient( 'wpscb_tg_poll_lock', 1, 4 );
        self::poll_once( 3 );
    }

    public static function poll_once( $timeout = 8 ) {
        $s       = self::state();
        $updates = self::api( 'getUpdates', array(
            'offset'          => (int) $s['offset'],
            'timeout'         => 0,
            'limit'           => 50,
            'allowed_updates' => array( 'message', 'callback_query' ),
        ), null, $timeout );
        if ( is_wp_error( $updates ) ) {
            self::patch( array( 'last_error' => $updates->get_error_message() ) );
            return 0;
        }
        if ( '' !== $s['last_error'] ) {
            self::patch( array( 'last_error' => '' ) );
        }
        $offset = (int) $s['offset'];
        foreach ( (array) $updates as $u ) {
            $offset = max( $offset, (int) $u['update_id'] + 1 );
            self::patch( array( 'offset' => $offset ) ); // Persist before processing: never handle an update twice.
            self::process_update( $u );
        }
        return count( (array) $updates );
    }

    /* ------------------------------------------------------------------ */
    /* REST                                                                 */
    /* ------------------------------------------------------------------ */

    public function register_routes() {
        $can_manage = function () {
            return current_user_can( 'manage_options' );
        };
        register_rest_route( self::NS, '/telegram/webhook', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'webhook' ),
            'permission_callback' => '__return_true', // Authenticated by the secret_token header below.
        ) );
        register_rest_route( self::NS, '/admin/channels/telegram', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => function () {
                    return rest_ensure_response( WPSCB_Channel_Telegram::to_api() );
                },
                'permission_callback' => $can_manage,
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'admin_save' ),
                'permission_callback' => $can_manage,
            ),
        ) );
        register_rest_route( self::NS, '/admin/channels/telegram/test', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'admin_test' ),
            'permission_callback' => $can_manage,
        ) );
        register_rest_route( self::NS, '/admin/channels/telegram/disconnect', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'admin_disconnect' ),
            'permission_callback' => $can_manage,
        ) );
    }

    public function webhook( WP_REST_Request $request ) {
        $s      = self::state();
        $secret = (string) $request->get_header( 'x_telegram_bot_api_secret_token' );
        if ( '' === $s['webhook_secret'] || ! hash_equals( $s['webhook_secret'], $secret ) ) {
            return new WP_Error( 'forbidden', 'Forbidden', array( 'status' => 403 ) );
        }
        self::process_update( $request->get_json_params() );
        return rest_ensure_response( array( 'ok' => true ) );
    }

    public function admin_save( WP_REST_Request $request ) {
        $p = $request->get_json_params() ? $request->get_json_params() : $request->get_params();
        $s = self::state();

        if ( isset( $p['api_base'] ) ) {
            $base = esc_url_raw( trim( (string) $p['api_base'] ) );
            if ( '' === $base ) {
                $base = 'https://api.telegram.org';
            }
            if ( 0 !== strpos( $base, 'https://' ) ) {
                return new WP_Error( 'invalid_api_base', __( 'The API base must start with https://', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $s = self::patch( array( 'api_base' => untrailingslashit( $base ) ) );
        }
        if ( isset( $p['mode'] ) && in_array( $p['mode'], array( 'group', 'private' ), true ) ) {
            $s = self::patch( array( 'mode' => $p['mode'] ) );
        }

        if ( isset( $p['token'] ) && '' !== trim( (string) $p['token'] ) ) {
            $token = trim( (string) $p['token'] );
            if ( ! preg_match( '/^\d{5,15}:[A-Za-z0-9_-]{30,64}$/', $token ) ) {
                return new WP_Error( 'invalid_token', __( 'That does not look like a bot token from @BotFather (e.g. 123456:ABC-DEF…).', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $me = self::api( 'getMe', array(), $token );
            if ( is_wp_error( $me ) ) {
                return new WP_Error( 'tg_error', $me->get_error_message(), array( 'status' => 400 ) );
            }
            $s = self::patch( array(
                'token'          => WPSCB_Chat_Crypto::encrypt( $token ),
                'bot_id'         => isset( $me['id'] ) ? (int) $me['id'] : 0,
                'bot_username'   => isset( $me['username'] ) ? $me['username'] : '',
                'chat_id'        => 0,
                'chat_title'     => '',
                'link_code'      => WPSCB_Chat_Crypto::random_code( 8 ),
                'webhook_secret' => wp_generate_password( 48, false, false ),
                'offset'         => 0,
                'topics'         => null,
                'last_error'     => '',
            ) );
            if ( ! isset( $p['update_mode'] ) ) {
                $p['update_mode'] = $s['update_mode'];
            }
        }

        if ( isset( $p['update_mode'] ) && in_array( $p['update_mode'], array( 'webhook', 'polling' ), true ) && '' !== $s['token'] ) {
            $this->apply_update_mode( $p['update_mode'] );
        }
        if ( isset( $p['regenerate_code'] ) && rest_sanitize_boolean( $p['regenerate_code'] ) ) {
            self::patch( array( 'link_code' => WPSCB_Chat_Crypto::random_code( 8 ) ) );
        }
        return rest_ensure_response( self::to_api() );
    }

    /** Switch between webhook and polling; falls back to polling if the webhook cannot be set. */
    private function apply_update_mode( $mode ) {
        $s = self::state();
        if ( 'webhook' === $mode ) {
            $url = self::webhook_url();
            if ( 0 !== strpos( $url, 'https://' ) ) {
                self::api( 'deleteWebhook', array() );
                self::patch( array( 'update_mode' => 'polling', 'webhook_ok' => false, 'last_error' => __( 'Your site is not served over HTTPS, so polling mode is used instead of a webhook.', 'social-chat-buttons' ) ) );
                return;
            }
            $r = self::api( 'setWebhook', array(
                'url'                  => $url,
                'secret_token'         => $s['webhook_secret'],
                'allowed_updates'      => array( 'message', 'callback_query' ),
                'drop_pending_updates' => false,
                'max_connections'      => 10,
            ) );
            if ( is_wp_error( $r ) ) {
                self::patch( array( 'update_mode' => 'polling', 'webhook_ok' => false, 'last_error' => $r->get_error_message() ) );
                return;
            }
            self::patch( array( 'update_mode' => 'webhook', 'webhook_ok' => true ) );
        } else {
            self::api( 'deleteWebhook', array() );
            self::patch( array( 'update_mode' => 'polling', 'webhook_ok' => false ) );
        }
    }

    public function admin_test() {
        $s = self::state();
        if ( '' === $s['token'] || empty( $s['chat_id'] ) ) {
            return rest_ensure_response( array( 'ok' => false, 'message' => __( 'Connect the bot and link a chat first.', 'social-chat-buttons' ) ) );
        }
        if ( 'polling' === $s['update_mode'] ) {
            self::poll_once();
        }
        $r = self::api( 'sendMessage', array(
            'chat_id' => (int) $s['chat_id'],
            'text'    => '🧪 ' . __( 'Test message from your website. Live chat is connected.', 'social-chat-buttons' ),
        ) );
        if ( is_wp_error( $r ) ) {
            self::patch( array( 'last_error' => $r->get_error_message() ) );
            return rest_ensure_response( array( 'ok' => false, 'message' => $r->get_error_message() ) );
        }
        // Re-check topic support on the next conversation.
        self::patch( array( 'last_error' => '', 'topics' => null ) );
        return rest_ensure_response( array( 'ok' => true, 'message' => __( 'Test message sent. Check Telegram.', 'social-chat-buttons' ) ) );
    }

    public function admin_disconnect() {
        if ( '' !== self::state()['token'] ) {
            self::api( 'deleteWebhook', array() );
        }
        delete_option( self::OPTION );
        return rest_ensure_response( self::to_api() );
    }
}
