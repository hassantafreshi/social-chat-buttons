<?php
/**
 * Uninstall: disconnect the bot from this site and remove the Telegram add-on's data.
 *
 * Conversations, messages and agents belong to the core plugin and are kept.
 *
 * @package WPSCB_Telegram
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Tell Telegram to stop sending updates to this site. The core plugin no longer does this, so the
// add-on must. If the core plugin was deleted first, its WPSCB_Chat_Crypto class (and the key it
// derives) is gone and an encrypted token ("sbx1:...") cannot be decrypted: the deleteWebhook call
// is then skipped. That is acceptable: the webhook URL simply 404s afterwards, and the site owner
// can revoke the token in @BotFather. Nothing here depends on the core plugin being loaded.
$wpscb_tg_state = get_option( 'wpscb_telegram', array() );
if ( is_array( $wpscb_tg_state ) && ! empty( $wpscb_tg_state['token'] ) ) {
	if ( ! class_exists( 'WPSCB_Chat_Crypto' ) ) {
		$wpscb_tg_crypto = WP_PLUGIN_DIR . '/social-chat-buttons/includes/chat/class-wpscb-chat-crypto.php';
		if ( file_exists( $wpscb_tg_crypto ) ) {
			require_once $wpscb_tg_crypto;
		}
	}
	$wpscb_tg_token = (string) $wpscb_tg_state['token'];
	if ( class_exists( 'WPSCB_Chat_Crypto' ) ) {
		$wpscb_tg_token = WPSCB_Chat_Crypto::decrypt( $wpscb_tg_token );
	} elseif ( 0 === strpos( $wpscb_tg_token, 'sbx1:' ) ) {
		$wpscb_tg_token = ''; // Encrypted and the core plugin is gone: cannot be decrypted.
	}
	$wpscb_tg_base = ! empty( $wpscb_tg_state['api_base'] ) ? untrailingslashit( (string) $wpscb_tg_state['api_base'] ) : 'https://api.telegram.org';
	if ( '' !== $wpscb_tg_token && 0 === strpos( $wpscb_tg_base, 'https://' ) ) {
		wp_remote_post( $wpscb_tg_base . '/bot' . $wpscb_tg_token . '/deleteWebhook', array( 'timeout' => 5 ) );
	}
}

delete_option( 'wpscb_telegram' );

// Pending rate-limit retries.
wp_unschedule_hook( 'wpscb_tg_retry' );

// Transients: wpscb_tg_poll_lock, wpscb_tg_link_poll_lock and the per-conversation wpscb_tg_thread_<id> locks.
delete_transient( 'wpscb_tg_poll_lock' );
delete_transient( 'wpscb_tg_link_poll_lock' );
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of our own transients on uninstall.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_wpscb_tg_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wpscb_tg_' ) . '%'
	)
);
