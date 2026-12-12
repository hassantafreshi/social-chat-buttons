<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Email channel: notifies the team (new / unanswered / offline chats) and sends transcripts and
 * late replies to visitors. Uses wp_mail, so whatever SMTP plugin the site uses applies.
 */
class WPSCB_Channel_Email {

    public function __construct() {
        add_action( 'wpscb_chat_conversation_created', array( $this, 'on_conversation_created' ) );
        add_action( 'wpscb_chat_message_created', array( $this, 'on_message' ), 20, 2 );
        add_action( 'wpscb_chat_unanswered', array( $this, 'on_unanswered' ) );
    }

    private static function enabled() {
        return WPSCB_Chat_Modules::is_enabled( 'email' );
    }

    private static function team_address() {
        $s = WPSCB_Chat_Settings::get();
        return $s['notify_email'] ? $s['notify_email'] : get_option( 'admin_email' );
    }

    private static function inbox_url( $conv ) {
        return admin_url( 'admin.php?page=wpscb_inbox#c' . (int) $conv['id'] );
    }

    private static function site_name() {
        return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
    }

    private static function visitor_label( $conv ) {
        if ( $conv['visitor_name'] ) {
            return $conv['visitor_name'];
        }
        /* translators: %d: conversation number */
        return sprintf( __( 'Visitor #%d', 'social-chat-buttons' ), $conv['id'] );
    }

    /** Team gets an email for a new chat when nobody is on duty (offline message). */
    public function on_conversation_created( $conv ) {
        if ( ! self::enabled() ) {
            return;
        }
        $presence = WPSCB_Chat_Service::presence();
        if ( $presence['online'] && ! apply_filters( 'wpscb_email_notify_every_new_chat', false ) ) {
            return; // Agents on duty get it via Telegram / Inbox; the unanswered timer covers the rest.
        }
        // The first message has not been stored yet — send after this request finishes.
        $id = (int) $conv['id'];
        add_action( 'shutdown', function () use ( $id ) {
            $c = WPSCB_Chat_Service::get_conversation( $id );
            if ( $c ) {
                WPSCB_Channel_Email::notify_team( $c, 'offline' );
            }
        } );
    }

    /** Agent replies reach visitors by email when they left an address and are not watching. */
    public function on_message( $message, $conv ) {
        if ( ! self::enabled() || 'agent' !== $message['sender'] || empty( $conv['visitor_email'] ) ) {
            return;
        }
        // Visitor seen polling in the last 2 minutes? Then the widget shows it; no email needed.
        if ( get_transient( 'wpscb_seen_' . $conv['id'] ) ) {
            return;
        }
        $subject = sprintf(
            /* translators: %s: site name */
            __( 'New reply from %s', 'social-chat-buttons' ),
            self::site_name()
        );
        $body = sprintf(
            /* translators: 1: agent name, 2: message text */
            __( "%1\$s replied to your message:\n\n%2\$s\n\nReply on our website to continue the conversation.", 'social-chat-buttons' ),
            $message['author'] ? $message['author'] : __( 'Support', 'social-chat-buttons' ),
            $message['body']
        );
        $page = $conv['page_url'] ? $conv['page_url'] : home_url( '/' );
        wp_mail( $conv['visitor_email'], $subject, $body . "\n" . $page );
    }

    public function on_unanswered( $conv ) {
        if ( self::enabled() ) {
            self::notify_team( $conv, 'unanswered' );
        }
    }

    public static function notify_team( $conv, $reason ) {
        $to = self::team_address();
        if ( ! is_email( $to ) ) {
            return false;
        }
        $visitor = self::visitor_label( $conv );
        if ( 'unanswered' === $reason ) {
            /* translators: 1: site name, 2: visitor name */
            $subject = sprintf( __( '[%1$s] %2$s is waiting for an answer', 'social-chat-buttons' ), self::site_name(), $visitor );
        } else {
            /* translators: 1: site name, 2: visitor name */
            $subject = sprintf( __( '[%1$s] New offline message from %2$s', 'social-chat-buttons' ), self::site_name(), $visitor );
        }
        $lines   = array();
        $lines[] = WPSCB_Chat_Service::transcript_text( $conv );
        $lines[] = '';
        if ( $conv['visitor_email'] ) {
            /* translators: %s: visitor email */
            $lines[] = sprintf( __( 'Visitor email: %s', 'social-chat-buttons' ), $conv['visitor_email'] );
        }
        if ( $conv['page_url'] ) {
            /* translators: %s: page URL */
            $lines[] = sprintf( __( 'Page: %s', 'social-chat-buttons' ), $conv['page_url'] );
        }
        /* translators: %s: link to the conversation in the dashboard inbox */
        $lines[] = sprintf( __( 'Answer in the Inbox: %s', 'social-chat-buttons' ), self::inbox_url( $conv ) );
        $headers = array();
        if ( $conv['visitor_email'] && is_email( $conv['visitor_email'] ) ) {
            $headers[] = 'Reply-To: ' . $conv['visitor_email'];
        }
        return wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
    }

    public static function send_transcript( $conv, $email ) {
        /* translators: %s: site name */
        $subject = sprintf( __( 'Your conversation with %s', 'social-chat-buttons' ), self::site_name() );
        return wp_mail( $email, $subject, WPSCB_Chat_Service::transcript_text( $conv ) );
    }

    public static function send_test( $to ) {
        if ( ! is_email( $to ) ) {
            return false;
        }
        return wp_mail(
            $to,
            /* translators: %s: site name */
            sprintf( __( '[%s] Live chat test email', 'social-chat-buttons' ), self::site_name() ),
            __( 'Email notifications for Social Chat Buttons live chat are working.', 'social-chat-buttons' )
        );
    }
}
