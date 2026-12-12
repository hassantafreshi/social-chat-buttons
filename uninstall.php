<?php
// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Tell Telegram to stop sending updates to this site.
$wpscb_tg = get_option( 'wpscb_telegram', array() );
if ( is_array( $wpscb_tg ) && ! empty( $wpscb_tg['token'] ) ) {
    require_once __DIR__ . '/includes/chat/class-wpscb-chat-crypto.php';
    $wpscb_token = WPSCB_Chat_Crypto::decrypt( $wpscb_tg['token'] );
    $wpscb_base  = ! empty( $wpscb_tg['api_base'] ) ? untrailingslashit( $wpscb_tg['api_base'] ) : 'https://api.telegram.org';
    if ( '' !== $wpscb_token ) {
        wp_remote_post( $wpscb_base . '/bot' . $wpscb_token . '/deleteWebhook', array( 'timeout' => 5 ) );
    }
}

$wpscb_options = array(
    'wpscb_contacts',
    'wpscb_settings',
    'wpscb_advanced_settings',
    'wpscb_installed_version',
    'wpscb_db_version',
    'wpscb_chat_settings',
    'wpscb_modules',
    'wpscb_telegram',
    'wpscb_secret_key',
    'wpscb_credit_optin_migrated',
);
foreach ( $wpscb_options as $wpscb_option ) {
    delete_option( $wpscb_option );
}

// Chat data (conversations, messages, agents).
foreach ( array( 'wpscb_messages', 'wpscb_conversations', 'wpscb_agents' ) as $wpscb_table ) {
    $wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . $wpscb_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
}

// Capability added by the live chat feature.
foreach ( wp_roles()->role_objects as $wpscb_role ) {
    $wpscb_role->remove_cap( 'wpscb_answer_chats' );
}

wp_clear_scheduled_hook( 'wpscb_chat_minutely' );
wp_clear_scheduled_hook( 'wpscb_chat_daily' );
if ( function_exists( 'wp_unschedule_hook' ) ) {
    wp_unschedule_hook( 'wpscb_tg_retry' );
}
