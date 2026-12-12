<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$wpscb_chat_dir = WPSCB_PLUGIN_DIR . 'includes/chat/';
require_once $wpscb_chat_dir . 'class-wpscb-chat-crypto.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-db.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-schedule.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-settings.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-modules.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-agents.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-service.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-rest.php';
require_once $wpscb_chat_dir . 'class-wpscb-chat-privacy.php';
require_once $wpscb_chat_dir . 'channels/class-wpscb-channel-email.php';
require_once $wpscb_chat_dir . 'channels/class-wpscb-channel-telegram.php';
unset( $wpscb_chat_dir );

/**
 * Live chat bootstrap: wires modules, admin pages, assets and scheduled jobs.
 */
class WPSCB_Chat {

    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        new WPSCB_Chat_REST();
        new WPSCB_Channel_Email();
        new WPSCB_Channel_Telegram();
        new WPSCB_Chat_Privacy();

        add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
        add_action( 'init', array( $this, 'schedule_jobs' ) );
        add_action( 'wpscb_chat_minutely', array( $this, 'job_unanswered' ) );
        add_action( 'wpscb_chat_daily', array( $this, 'job_purge' ) );

        if ( is_admin() ) {
            add_action( 'admin_menu', array( $this, 'admin_menu' ), 20 );
            add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
        }
    }

    public function is_live_chat_enabled() {
        return WPSCB_Chat_Modules::is_enabled( 'live_chat' );
    }

    public static function add_capabilities() {
        $role = get_role( 'administrator' );
        if ( $role && ! $role->has_cap( 'wpscb_answer_chats' ) ) {
            $role->add_cap( 'wpscb_answer_chats' );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Scheduled jobs                                                       */
    /* ------------------------------------------------------------------ */

    public function cron_schedules( $schedules ) {
        $schedules['wpscb_minute'] = array(
            'interval' => MINUTE_IN_SECONDS,
            'display'  => __( 'Every minute (Social Chat Buttons)', 'social-chat-buttons' ),
        );
        return $schedules;
    }

    public function schedule_jobs() {
        if ( ! $this->is_live_chat_enabled() ) {
            if ( wp_next_scheduled( 'wpscb_chat_minutely' ) ) {
                wp_clear_scheduled_hook( 'wpscb_chat_minutely' );
            }
            return;
        }
        if ( ! wp_next_scheduled( 'wpscb_chat_minutely' ) ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, 'wpscb_minute', 'wpscb_chat_minutely' );
        }
        if ( ! wp_next_scheduled( 'wpscb_chat_daily' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpscb_chat_daily' );
        }
    }

    /** Remind the team about chats nobody answered within the configured timeout. */
    public function job_unanswered() {
        $settings = WPSCB_Chat_Settings::get();
        $minutes  = (int) $settings['timeout_minutes'];
        if ( $minutes <= 0 ) {
            return;
        }
        foreach ( WPSCB_Chat_Service::find_unanswered( $minutes ) as $conv ) {
            WPSCB_Chat_Service::update_conversation( $conv['id'], array( 'timeout_notified' => 1 ) );
            do_action( 'wpscb_chat_unanswered', $conv );
        }
    }

    public function job_purge() {
        $settings = WPSCB_Chat_Settings::get();
        WPSCB_Chat_Service::purge_old( (int) $settings['retention_days'] );
    }

    /* ------------------------------------------------------------------ */
    /* Front end                                                            */
    /* ------------------------------------------------------------------ */

    /** Config for the lazily loaded visitor chat bundle (WPSCB_FRONT.chat). */
    public function front_config() {
        if ( ! $this->is_live_chat_enabled() ) {
            return array( 'enabled' => false );
        }
        $s        = WPSCB_Chat_Settings::get();
        $fallback = array( 'type' => 'none', 'url' => '', 'label' => '' );
        if ( 'whatsapp' === $s['fallback_channel'] && WPSCB_Chat_Modules::is_enabled( 'whatsapp_handoff' ) && $s['fallback_whatsapp'] ) {
            $fallback = array(
                'type'  => 'whatsapp',
                'url'   => 'https://wa.me/' . rawurlencode( $s['fallback_whatsapp'] ),
                'label' => __( 'Continue on WhatsApp', 'social-chat-buttons' ),
            );
        } elseif ( 'email' === $s['fallback_channel'] && WPSCB_Chat_Modules::is_enabled( 'email' ) ) {
            $fallback = array( 'type' => 'email', 'url' => '', 'label' => __( 'Get the answer by email', 'social-chat-buttons' ) );
        }
        $ver = WPSCB_VERSION;
        return array(
            'enabled'   => true,
            'restUrl'   => esc_url_raw( rest_url( 'wpscb/v1/' ) ),
            'scriptUrl' => WPSCB_PLUGIN_URL . 'assets/js/chat.js?ver=' . rawurlencode( $ver ),
            'styleUrl'  => WPSCB_PLUGIN_URL . 'assets/css/chat.css?ver=' . rawurlencode( $ver ),
            'settings'  => array(
                'header_title'          => $s['header_title'],
                'greeting'              => $s['greeting'],
                'away_text'             => $s['away_text'],
                'offline_text'          => $s['offline_text'],
                'reply_time_text'       => $s['reply_time_text'],
                'timeout_minutes'       => (int) $s['timeout_minutes'],
                'prechat_form'          => $s['prechat_form'],
                'require_email_offline' => (bool) $s['require_email_offline'],
                'consent_text'          => $s['consent_text'],
                'privacy_url'           => $s['privacy_url'],
                'fallback'              => $fallback,
            ),
            'i18n'      => $this->front_i18n(),
        );
    }

    private function front_i18n() {
        return array(
            'chatWithUs'         => __( 'Chat with us', 'social-chat-buttons' ),
            'replyTime'          => __( 'Typically replies in a few minutes', 'social-chat-buttons' ),
            'online'             => __( 'Online', 'social-chat-buttons' ),
            'away'               => __( 'Away', 'social-chat-buttons' ),
            'offline'            => __( 'Offline', 'social-chat-buttons' ),
            'weAreAway'          => __( 'We are away right now', 'social-chat-buttons' ),
            /* translators: %s: day and time the team is back, e.g. "Mon 09:00" */
            'backAt'             => __( 'Back %s', 'social-chat-buttons' ),
            'typeMessage'        => __( 'Type your message…', 'social-chat-buttons' ),
            'send'               => __( 'Send', 'social-chat-buttons' ),
            'yourName'           => __( 'Your name', 'social-chat-buttons' ),
            'yourEmail'          => __( 'Your email', 'social-chat-buttons' ),
            'emailOptional'      => __( 'Email (optional, so we can reply if you leave)', 'social-chat-buttons' ),
            'consentLabel'       => __( 'I agree to the privacy policy', 'social-chat-buttons' ),
            'startChat'          => __( 'Start chat', 'social-chat-buttons' ),
            'leaveMessage'       => __( 'Leave a message', 'social-chat-buttons' ),
            'stillWaiting'       => __( 'Still waiting? You can also reach us here:', 'social-chat-buttons' ),
            'continueOnWhatsApp' => __( 'Continue on WhatsApp', 'social-chat-buttons' ),
            'emailUs'            => __( 'Get the answer by email', 'social-chat-buttons' ),
            'emailTranscript'    => __( 'Email me this conversation', 'social-chat-buttons' ),
            'transcriptSent'     => __( 'Transcript sent. Check your inbox.', 'social-chat-buttons' ),
            'newConversation'    => __( 'Start a new conversation', 'social-chat-buttons' ),
            'endConversation'    => __( 'End conversation', 'social-chat-buttons' ),
            'conversationClosed' => __( 'This conversation has ended.', 'social-chat-buttons' ),
            'sending'            => __( 'Sending…', 'social-chat-buttons' ),
            'failed'             => __( 'Not sent', 'social-chat-buttons' ),
            'retry'              => __( 'Retry', 'social-chat-buttons' ),
            'close'              => __( 'Close', 'social-chat-buttons' ),
            'back'               => __( 'Back', 'social-chat-buttons' ),
            'you'                => __( 'You', 'social-chat-buttons' ),
            'today'              => __( 'Today', 'social-chat-buttons' ),
            'offlineThanks'      => __( 'Thanks! We received your message and will reply as soon as we are back.', 'social-chat-buttons' ),
            'requiredField'      => __( 'This field is required.', 'social-chat-buttons' ),
            'invalidEmail'       => __( 'Please enter a valid email address.', 'social-chat-buttons' ),
            'orContinueIn'       => __( 'Or continue in', 'social-chat-buttons' ),
            'errorGeneric'       => __( 'Something went wrong. Please try again.', 'social-chat-buttons' ),
            'rateLimited'        => __( 'You are sending messages too quickly. Please wait a moment.', 'social-chat-buttons' ),
            'spamBlocked'        => __( 'Your message could not be sent.', 'social-chat-buttons' ),
            'tooLong'            => __( 'Your message is too long.', 'social-chat-buttons' ),
            'consentRequired'    => __( 'Please accept the privacy policy to start the chat.', 'social-chat-buttons' ),
            'emailRequired'      => __( 'Please enter your email so we can reply.', 'social-chat-buttons' ),
            'chatDisabled'       => __( 'Live chat is not available right now.', 'social-chat-buttons' ),
            'menu'               => __( 'More options', 'social-chat-buttons' ),
            'poweredBy'          => WPSCB::wpscb_copyright_notice( 'public' ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                                */
    /* ------------------------------------------------------------------ */

    public function admin_menu() {
        if ( $this->is_live_chat_enabled() ) {
            $unread = WPSCB_Chat_Service::unread_total();
            $label  = __( 'Inbox', 'social-chat-buttons' );
            if ( $unread > 0 ) {
                $label .= ' <span class="awaiting-mod count-' . (int) $unread . '"><span class="pending-count">' . (int) $unread . '</span></span>';
            }
            add_submenu_page( 'wpscb_panel', __( 'Inbox', 'social-chat-buttons' ), $label, 'wpscb_answer_chats', 'wpscb_inbox', array( $this, 'render_inbox' ) );
            add_submenu_page( 'wpscb_panel', __( 'Agents & Schedules', 'social-chat-buttons' ), __( 'Agents & Schedules', 'social-chat-buttons' ), 'manage_options', 'wpscb_agents', array( $this, 'render_agents' ) );
        }
        add_submenu_page( 'wpscb_panel', __( 'Add-ons', 'social-chat-buttons' ), __( 'Add-ons', 'social-chat-buttons' ), 'manage_options', 'wpscb_addons', array( $this, 'render_addons' ) );
    }

    private function render_app( $title, $subtitle, $id ) {
        echo '<div class="wrap wpscb-wrap"><h1>' . esc_html( $title ) . '</h1>';
        echo '<p class="wpscb-page-subtitle">' . esc_html( $subtitle ) . '</p>';
        echo '<div id="' . esc_attr( $id ) . '"><p>' . esc_html__( 'Loading…', 'social-chat-buttons' ) . '</p></div></div>';
    }

    public function render_inbox() {
        if ( ! current_user_can( 'wpscb_answer_chats' ) && ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $this->render_app( __( 'Inbox', 'social-chat-buttons' ), __( 'Conversations from your website live chat.', 'social-chat-buttons' ), 'wpscb-inbox-app' );
    }

    public function render_agents() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $this->render_app( __( 'Agents & Schedules', 'social-chat-buttons' ), __( 'Who answers chats, and when they are available.', 'social-chat-buttons' ), 'wpscb-agents-app' );
    }

    public function render_addons() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $this->render_app( __( 'Add-ons', 'social-chat-buttons' ), __( 'Free add-ons included with the plugin. Turn on what you need.', 'social-chat-buttons' ), 'wpscb-addons-app' );
    }

    public function admin_assets( $hook ) {
        $pages = array(
            'inbox'  => 'wpscb_inbox',
            'agents' => 'wpscb_agents',
            'addons' => 'wpscb_addons',
        );
        $page = '';
        foreach ( $pages as $key => $slug ) {
            if ( false !== strpos( (string) $hook, $slug ) ) {
                $page = $key;
            }
        }
        if ( '' === $page ) {
            return;
        }
        if ( 'agents' === $page ) {
            wp_enqueue_media();
        }
        $css = WPSCB_PLUGIN_DIR . 'assets/css/admin-chat.css';
        $js  = WPSCB_PLUGIN_DIR . 'assets/js/admin-chat.js';
        wp_enqueue_style( 'wpscb-admin', WPSCB_PLUGIN_URL . 'assets/css/admin.css', array(), WPSCB_VERSION );
        wp_enqueue_style( 'wpscb-admin-chat', WPSCB_PLUGIN_URL . 'assets/css/admin-chat.css', array( 'wpscb-admin' ), WPSCB_VERSION . ( file_exists( $css ) ? '.' . filemtime( $css ) : '' ) );
        wp_enqueue_script( 'wpscb-admin-chat', WPSCB_PLUGIN_URL . 'assets/js/admin-chat.js', array( 'wp-api-fetch', 'wp-i18n' ), WPSCB_VERSION . ( file_exists( $js ) ? '.' . filemtime( $js ) : '' ), true );
        wp_set_script_translations( 'wpscb-admin-chat', 'social-chat-buttons', WPSCB_PLUGIN_DIR . 'languages' );
        wp_localize_script( 'wpscb-admin-chat', 'WPSCB_CHAT_ADMIN', array(
            'page'          => $page,
            'restPath'      => '/wpscb/v1/',
            'siteTimezone'  => wp_timezone_string(),
            'timezones'     => timezone_identifiers_list(),
            'canManage'     => current_user_can( 'manage_options' ),
            'currentUserId' => get_current_user_id(),
            'adminUrl'      => admin_url(),
            'addonsUrl'     => admin_url( 'admin.php?page=wpscb_addons' ),
            'isRtl'         => is_rtl(),
        ) );
    }
}
