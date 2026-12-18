<?php
/**
 * Plugin Name: Social Chat Buttons
 * Plugin URI:  https://whitestudio.team/plugins/social-chat-buttons/
 * Description: Add a beautiful floating chat widget to connect with visitors through WhatsApp, Telegram, Instagram, and 15+ social networks — plus free in-site live chat answered from your WordPress dashboard (or from Telegram with the free add-on), with agent schedules.
 * Version:     2.0.0
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Author:      whitestudio
 * Author URI:  https://whitestudio.team/plugins/social-chat-buttons/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: social-chat-buttons
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// Keep this in sync with the "Version" header above and "Stable tag" in readme.txt
// (the deploy workflow refuses to release when they differ).
define( 'WPSCB_VERSION', '2.0.0' );
define( 'WPSCB_PLUGIN_FILE', __FILE__ );
define( 'WPSCB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSCB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WPSCB_OPTION_CONTACTS', 'wpscb_contacts' );
define( 'WPSCB_OPTION_SETTINGS', 'wpscb_settings' );
define( 'WPSCB_OPTION_VERSION', 'wpscb_installed_version' );

// Add-on registry (Cloudflare). Core only links to it and never downloads from it; a site owner
// may override it in wp-config.php (e.g. for local testing). The Add-on Manager uses the same default.
if ( ! defined( 'WPSCB_ADDONS_URL' ) ) {
	define( 'WPSCB_ADDONS_URL', 'https://addons.whitestudio.team/v1/' );
}

// Autoload core classes.
require_once WPSCB_PLUGIN_DIR . 'includes/class-wpscb.php';
require_once WPSCB_PLUGIN_DIR . 'includes/chat/class-wpscb-chat.php';

// Initialize core singleton.
WPSCB::instance();
WPSCB_Chat::instance();

function wpscb_activate() {
	if ( get_option( WPSCB_OPTION_SETTINGS ) === false ) {
		update_option(
			WPSCB_OPTION_SETTINGS,
			array(
				'enabled'  => 1,
				'position' => 'right',
			)
		);
	}
	if ( get_option( WPSCB_OPTION_CONTACTS ) === false ) {
		update_option( WPSCB_OPTION_CONTACTS, array() );
	}
	wpscb_maybe_upgrade();
}
register_activation_hook( __FILE__, 'wpscb_activate' );

function wpscb_deactivate() {
	// Options and chat data are retained; only scheduled jobs are removed.
	wp_clear_scheduled_hook( 'wpscb_chat_minutely' );
	wp_clear_scheduled_hook( 'wpscb_chat_daily' );
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( 'wpscb_tg_retry' );
	}
}
register_deactivation_hook( __FILE__, 'wpscb_deactivate' );

/**
 * Run one-time migrations when the stored version differs from the code version.
 * Also runs on plugins_loaded so updates via the WordPress.org updater are covered
 * (activation hooks do not fire on update).
 */
function wpscb_maybe_upgrade() {
	$installed = get_option( WPSCB_OPTION_VERSION, '' );
	if ( WPSCB_VERSION === $installed ) {
		return;
	}

	// 2.0.0: the public credit link / schema must be opt-in (WordPress.org guideline 10).
	// Hide it for everyone once; site owners can turn it back on in Settings → Advanced.
	if ( ( '' === $installed || version_compare( $installed, '2.0.0', '<' ) ) && ! get_option( 'wpscb_credit_optin_migrated' ) ) {
		update_option( 'wpscb_credit_optin_migrated', 1 );
		$adv                   = get_option( 'wpscb_advanced_settings', array() );
		$adv                   = is_array( $adv ) ? $adv : array();
		$adv['hide_copyright'] = 1;
		update_option( 'wpscb_advanced_settings', $adv );
	}

	WPSCB_Chat_DB::install();
	WPSCB_Chat::add_capabilities();

	// If the tables could not be created (e.g. missing CREATE privilege) try again next load.
	if ( WPSCB_Chat_DB::tables_exist() ) {
		update_option( WPSCB_OPTION_VERSION, WPSCB_VERSION );
	}
}
add_action( 'plugins_loaded', 'wpscb_maybe_upgrade', 5 );
