<?php
/**
 * Plugin Name:       Social Chat Buttons – Telegram
 * Plugin URI:        https://whitestudio.team/plugins/social-chat-buttons/
 * Description:       Telegram add-on for Social Chat Buttons: receive and answer website live chats in a Telegram group (one topic per visitor) or in a private chat with your bot.
 * Version:           1.0.3
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Requires Plugins:  social-chat-buttons
 * Requires Core:     2.0.0
 * Module:            telegram
 * Author:            whitestudio
 * Author URI:        https://whitestudio.team/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpscb-telegram
 * Domain Path:       /languages
 * Update URI:        https://addons.whitestudio.team/v1/
 *
 * @package WPSCB_Telegram
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPSCB_TG_VERSION', '1.0.3' );
define( 'WPSCB_TG_FILE', __FILE__ );
define( 'WPSCB_TG_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSCB_TG_URL', plugin_dir_url( __FILE__ ) );

/** Minimum core (Social Chat Buttons) version, same as the "Requires Core" header. */
define( 'WPSCB_TG_REQUIRES_CORE', '2.0.0' );

/**
 * Whether a compatible Social Chat Buttons core with live chat is loaded.
 *
 * @return bool
 */
function wpscb_tg_core_ready() {
	if ( ! class_exists( 'WPSCB_Chat' ) || ! class_exists( 'WPSCB_Chat_Modules' ) || ! defined( 'WPSCB_VERSION' ) ) {
		return false;
	}
	return version_compare( WPSCB_VERSION, WPSCB_TG_REQUIRES_CORE, '>=' );
}

/**
 * Bootstrap: runs after core (which loads on plugin include) has set itself up.
 */
function wpscb_tg_bootstrap() {
	add_action( 'init', 'wpscb_tg_load_textdomain' );

	if ( ! wpscb_tg_core_ready() ) {
		add_action( 'admin_notices', 'wpscb_tg_core_missing_notice' );
		return;
	}

	require_once WPSCB_TG_DIR . 'includes/class-wpscb-channel-telegram.php';
	new WPSCB_Channel_Telegram();

	add_filter( 'wpscb_modules', 'wpscb_tg_register_module' );
	add_filter( 'wpscb_chat_admin_config', 'wpscb_tg_admin_config' );
	add_action( 'admin_enqueue_scripts', 'wpscb_tg_admin_assets', 5 );
}
add_action( 'plugins_loaded', 'wpscb_tg_bootstrap', 20 );

/**
 * Loads translations from the add-on's languages folder.
 */
function wpscb_tg_load_textdomain() {
	load_plugin_textdomain( 'wpscb-telegram', false, dirname( plugin_basename( WPSCB_TG_FILE ) ) . '/languages' );
}

/**
 * Admin notice shown when Social Chat Buttons 2.0+ is missing or inactive.
 */
function wpscb_tg_core_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html(
		sprintf(
			/* translators: %s: minimum version number of Social Chat Buttons, e.g. 2.0.0. */
			__( 'Social Chat Buttons – Telegram needs Social Chat Buttons %s or later (with live chat). Install and activate it, or update it.', 'wpscb-telegram' ),
			WPSCB_TG_REQUIRES_CORE
		)
	);
	echo '</p></div>';
}

/**
 * Registers the "telegram" module with core's module registry (same definition core 2.0 used).
 *
 * @param array $defs Module definitions keyed by module key.
 * @return array
 */
function wpscb_tg_register_module( $defs ) {
	if ( ! is_array( $defs ) ) {
		$defs = array();
	}
	$defs['telegram'] = array(
		'name'         => __( 'Telegram', 'wpscb-telegram' ),
		'description'  => __( 'Receive and answer site chats in a Telegram group (one topic per visitor) or in a private chat with your bot. Free.', 'wpscb-telegram' ),
		'requires'     => array( 'live_chat' ),
		'settings_tab' => 'telegram',
		'default'      => false,
	);
	return $defs;
}

/**
 * Tells core's admin screens that Telegram is available (shows the agents' Telegram fields).
 *
 * @param array $config The WPSCB_CHAT_ADMIN config.
 * @return array
 */
function wpscb_tg_admin_config( $config ) {
	if ( ! is_array( $config ) ) {
		$config = array();
	}
	$config['telegramAvailable'] = true;
	return $config;
}

/**
 * Enqueues the Telegram tab on core's Add-ons screen. Runs at priority 5 so it is registered
 * before core's admin-chat.js reads window.WPSCB_CHAT_ADMIN_TABS.
 */
function wpscb_tg_admin_assets() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which screen we are on.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'wpscb_addons' !== $page || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$file = WPSCB_TG_DIR . 'assets/admin-telegram.js';
	wp_enqueue_script(
		'wpscb-telegram-admin',
		WPSCB_TG_URL . 'assets/admin-telegram.js',
		array( 'wp-i18n' ),
		WPSCB_TG_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' ),
		false
	);
	wp_set_script_translations( 'wpscb-telegram-admin', 'wpscb-telegram', WPSCB_TG_DIR . 'languages' );
}

/**
 * Activation: keeps any stored wpscb_telegram option (backwards compatible with core 2.0 data).
 */
function wpscb_tg_activate() {
	delete_transient( 'wpscb_tg_poll_lock' );
}
register_activation_hook( __FILE__, 'wpscb_tg_activate' );

/**
 * Deactivation: stops pending work but keeps all data so reactivating restores the connection.
 */
function wpscb_tg_deactivate() {
	wp_unschedule_hook( 'wpscb_tg_retry' );
	delete_transient( 'wpscb_tg_poll_lock' );
}
register_deactivation_hook( __FILE__, 'wpscb_tg_deactivate' );
