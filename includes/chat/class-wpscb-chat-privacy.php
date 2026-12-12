<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GDPR helpers: personal data exporter/eraser (by visitor email) and privacy policy text.
 */
class WPSCB_Chat_Privacy {

    public function __construct() {
        add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
        add_action( 'admin_init', array( $this, 'policy_content' ) );
    }

    public function register_exporter( $exporters ) {
        $exporters['social-chat-buttons'] = array(
            'exporter_friendly_name' => __( 'Social Chat Buttons live chat', 'social-chat-buttons' ),
            'callback'               => array( $this, 'export' ),
        );
        return $exporters;
    }

    public function register_eraser( $erasers ) {
        $erasers['social-chat-buttons'] = array(
            'eraser_friendly_name' => __( 'Social Chat Buttons live chat', 'social-chat-buttons' ),
            'callback'             => array( $this, 'erase' ),
        );
        return $erasers;
    }

    private function conversations_for( $email ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . WPSCB_Chat_DB::table( 'conversations' ) . ' WHERE visitor_email = %s ORDER BY id ASC LIMIT 200', $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        return $rows ? $rows : array();
    }

    public function export( $email, $page = 1 ) {
        $items = array();
        foreach ( $this->conversations_for( $email ) as $conv ) {
            $items[] = array(
                'group_id'    => 'wpscb-chat',
                'group_label' => __( 'Live chat conversations', 'social-chat-buttons' ),
                'item_id'     => 'wpscb-chat-' . $conv['id'],
                'data'        => array(
                    array( 'name' => __( 'Name', 'social-chat-buttons' ), 'value' => $conv['visitor_name'] ),
                    array( 'name' => __( 'Email', 'social-chat-buttons' ), 'value' => $conv['visitor_email'] ),
                    array( 'name' => __( 'Started', 'social-chat-buttons' ), 'value' => $conv['created_at'] . ' UTC' ),
                    array( 'name' => __( 'Page', 'social-chat-buttons' ), 'value' => $conv['page_url'] ),
                    array( 'name' => __( 'Transcript', 'social-chat-buttons' ), 'value' => WPSCB_Chat_Service::transcript_text( $conv ) ),
                ),
            );
        }
        return array( 'data' => $items, 'done' => true );
    }

    public function erase( $email, $page = 1 ) {
        $count = 0;
        foreach ( $this->conversations_for( $email ) as $conv ) {
            WPSCB_Chat_Service::delete_conversation( $conv['id'] );
            $count++;
        }
        return array(
            'items_removed'  => $count,
            'items_retained' => false,
            'messages'       => array(),
            'done'           => true,
        );
    }

    public function policy_content() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        $text  = '<p>' . esc_html__( 'When you use the live chat on this site, we store the messages you send, the name and email address you provide (optional), the page you started the chat from, your browser language and a one-way hash of your IP address used to prevent abuse. A random identifier is stored in your browser (localStorage) so you can continue the conversation.', 'social-chat-buttons' ) . '</p>';
        $text .= '<p>' . esc_html__( 'If the site owner connected Telegram, your messages are forwarded to the support team through the Telegram Bot API (Telegram Messenger, https://telegram.org/privacy), possibly through a relay server operated by the site owner. Conversations are deleted automatically after the retention period set by the site owner.', 'social-chat-buttons' ) . '</p>';
        wp_add_privacy_policy_content( __( 'Social Chat Buttons live chat', 'social-chat-buttons' ), wp_kses_post( $text ) );
    }
}
