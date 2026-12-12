<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registry of bundled add-ons ("modules"). Every module ships inside the plugin and is only
 * switched on/off here — nothing is downloaded from external servers (WordPress.org guideline 8).
 */
class WPSCB_Chat_Modules {

    const OPTION = 'wpscb_modules';

    public static function definitions() {
        $defs = array(
            'live_chat'        => array(
                'name'         => __( 'Live Chat', 'social-chat-buttons' ),
                'description'  => __( 'Let visitors chat with your team inside your site. Includes the Inbox, agents and schedules.', 'social-chat-buttons' ),
                'requires'     => array(),
                'settings_tab' => 'live_chat',
                'default'      => false,
            ),
            'telegram'         => array(
                'name'         => __( 'Telegram', 'social-chat-buttons' ),
                'description'  => __( 'Receive and answer site chats in a Telegram group (one topic per visitor) or in a private chat with your bot. Free.', 'social-chat-buttons' ),
                'requires'     => array( 'live_chat' ),
                'settings_tab' => 'telegram',
                'default'      => false,
            ),
            'email'            => array(
                'name'         => __( 'Email', 'social-chat-buttons' ),
                'description'  => __( 'Email notifications for new chats, offline messages and conversation transcripts, sent with your site mail.', 'social-chat-buttons' ),
                'requires'     => array( 'live_chat' ),
                'settings_tab' => 'email',
                'default'      => true,
            ),
            'whatsapp_handoff' => array(
                'name'         => __( 'WhatsApp hand-off', 'social-chat-buttons' ),
                'description'  => __( 'When nobody answers in time, offer the visitor a one-tap button to continue the conversation on WhatsApp, with a reference number. Free.', 'social-chat-buttons' ),
                'requires'     => array( 'live_chat' ),
                'settings_tab' => 'live_chat',
                'default'      => false,
            ),
        );
        return apply_filters( 'wpscb_modules', $defs );
    }

    private static function stored() {
        $v = get_option( self::OPTION, array() );
        return is_array( $v ) ? $v : array();
    }

    public static function is_enabled( $key ) {
        $defs = self::definitions();
        if ( ! isset( $defs[ $key ] ) ) {
            return false;
        }
        $stored = self::stored();
        $on     = isset( $stored[ $key ] ) ? (bool) $stored[ $key ] : (bool) $defs[ $key ]['default'];
        if ( ! $on ) {
            return false;
        }
        foreach ( $defs[ $key ]['requires'] as $req ) {
            if ( ! self::is_enabled( $req ) ) {
                return false;
            }
        }
        return true;
    }

    public static function set_enabled( $key, $enabled ) {
        $defs = self::definitions();
        if ( ! isset( $defs[ $key ] ) ) {
            return new WP_Error( 'unknown_module', __( 'Unknown add-on.', 'social-chat-buttons' ), array( 'status' => 404 ) );
        }
        if ( $enabled ) {
            foreach ( $defs[ $key ]['requires'] as $req ) {
                if ( ! self::is_enabled( $req ) ) {
                    return new WP_Error(
                        'module_requires',
                        /* translators: %s: name of the required add-on, e.g. "Live Chat" */
                        sprintf( __( 'Turn on "%s" first.', 'social-chat-buttons' ), $defs[ $req ]['name'] ),
                        array( 'status' => 400 )
                    );
                }
            }
        }
        $stored         = self::stored();
        $stored[ $key ] = $enabled ? 1 : 0;
        update_option( self::OPTION, $stored );
        do_action( 'wpscb_module_toggled', $key, (bool) $enabled );
        return self::describe( $key );
    }

    public static function describe( $key ) {
        $defs = self::definitions();
        $d    = $defs[ $key ];
        $stored  = self::stored();
        $enabled = isset( $stored[ $key ] ) ? (bool) $stored[ $key ] : (bool) $d['default'];
        $status  = apply_filters(
            'wpscb_module_status',
            array( 'configured' => true, 'status' => 'ok', 'status_text' => __( 'Ready', 'social-chat-buttons' ) ),
            $key
        );
        if ( ! self::is_enabled( $key ) ) {
            $status['status']      = 'disabled';
            $status['status_text'] = $enabled ? __( 'Waiting for a required add-on', 'social-chat-buttons' ) : __( 'Off', 'social-chat-buttons' );
        }
        return array(
            'key'          => $key,
            'name'         => $d['name'],
            'description'  => $d['description'],
            'enabled'      => $enabled,
            'configured'   => (bool) $status['configured'],
            'status'       => $status['status'],
            'status_text'  => $status['status_text'],
            'requires'     => array_values( $d['requires'] ),
            'settings_tab' => $d['settings_tab'],
        );
    }

    public static function all() {
        $out = array();
        foreach ( array_keys( self::definitions() ) as $key ) {
            $out[] = self::describe( $key );
        }
        return $out;
    }
}
