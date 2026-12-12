<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Live chat settings (option wpscb_chat_settings).
 */
class WPSCB_Chat_Settings {

    const OPTION = 'wpscb_chat_settings';

    public static function defaults() {
        return array(
            'header_title'          => __( 'Support', 'social-chat-buttons' ),
            'greeting'              => __( 'Hi! How can we help you today?', 'social-chat-buttons' ),
            'away_text'             => __( 'We are away right now. Leave a message and we will get back to you.', 'social-chat-buttons' ),
            'offline_text'          => __( 'Our team is offline. Leave your message and email, and we will reply by email.', 'social-chat-buttons' ),
            'reply_time_text'       => __( 'Typically replies in a few minutes', 'social-chat-buttons' ),
            'timeout_minutes'       => 3,
            'prechat_form'          => 'off',
            'require_email_offline' => true,
            'consent_text'          => '',
            'privacy_url'           => function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '',
            'retention_days'        => 180,
            'routing'               => 'broadcast',
            'fallback_channel'      => 'none',
            'fallback_whatsapp'     => '',
            'notify_email'          => get_option( 'admin_email' ),
        );
    }

    public static function get() {
        $saved = get_option( self::OPTION, array() );
        $s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
        return apply_filters( 'wpscb_chat_settings', $s );
    }

    /**
     * Validate + save. Returns the saved settings or WP_Error.
     */
    public static function save( $input ) {
        $s = self::get();
        if ( ! is_array( $input ) ) {
            $input = array();
        }
        foreach ( array( 'header_title', 'reply_time_text' ) as $k ) {
            if ( isset( $input[ $k ] ) ) {
                $s[ $k ] = mb_substr( sanitize_text_field( $input[ $k ] ), 0, 120 );
            }
        }
        foreach ( array( 'greeting', 'away_text', 'offline_text', 'consent_text' ) as $k ) {
            if ( isset( $input[ $k ] ) ) {
                $s[ $k ] = mb_substr( sanitize_textarea_field( $input[ $k ] ), 0, 500 );
            }
        }
        if ( isset( $input['timeout_minutes'] ) ) {
            $s['timeout_minutes'] = max( 0, min( 120, absint( $input['timeout_minutes'] ) ) );
        }
        if ( isset( $input['prechat_form'] ) ) {
            $s['prechat_form'] = in_array( $input['prechat_form'], array( 'off', 'optional', 'required' ), true ) ? $input['prechat_form'] : 'off';
        }
        if ( isset( $input['require_email_offline'] ) ) {
            $s['require_email_offline'] = (bool) rest_sanitize_boolean( $input['require_email_offline'] );
        }
        if ( isset( $input['privacy_url'] ) ) {
            $s['privacy_url'] = esc_url_raw( $input['privacy_url'] );
        }
        if ( isset( $input['retention_days'] ) ) {
            $s['retention_days'] = max( 0, min( 3650, absint( $input['retention_days'] ) ) );
        }
        if ( isset( $input['routing'] ) ) {
            $s['routing'] = in_array( $input['routing'], array( 'broadcast', 'round_robin' ), true ) ? $input['routing'] : 'broadcast';
        }
        if ( isset( $input['fallback_channel'] ) ) {
            $s['fallback_channel'] = in_array( $input['fallback_channel'], array( 'none', 'whatsapp', 'email' ), true ) ? $input['fallback_channel'] : 'none';
        }
        if ( isset( $input['fallback_whatsapp'] ) ) {
            $s['fallback_whatsapp'] = preg_replace( '/[^0-9]/', '', (string) $input['fallback_whatsapp'] );
        }
        if ( isset( $input['notify_email'] ) ) {
            $email = sanitize_email( $input['notify_email'] );
            if ( '' !== trim( (string) $input['notify_email'] ) && ! is_email( $email ) ) {
                return new WP_Error( 'invalid_email', __( 'The notification email address is not valid.', 'social-chat-buttons' ), array( 'status' => 400 ) );
            }
            $s['notify_email'] = $email;
        }
        if ( 'whatsapp' === $s['fallback_channel'] && strlen( $s['fallback_whatsapp'] ) < 6 ) {
            return new WP_Error( 'invalid_whatsapp', __( 'Enter the WhatsApp number (with country code, digits only) for the fallback button.', 'social-chat-buttons' ), array( 'status' => 400 ) );
        }
        update_option( self::OPTION, $s );
        return self::get();
    }
}
