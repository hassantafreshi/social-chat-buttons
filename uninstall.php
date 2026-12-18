<?php
// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Local clean-up only: this file makes no remote requests. The Telegram add-on's own
// uninstall.php removes its webhook; here we only delete leftover local data
// (the wpscb_telegram option below and the wpscb_tg_retry cron event at the end).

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
