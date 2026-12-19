<?php
/**
 * Plugin Name:       Social Chat Buttons – Add-on Manager
 * Plugin URI:        https://whitestudio.team/plugins/social-chat-buttons/
 * Description:       One-click install and updates for Social Chat Buttons add-ons from the whitestudio add-on registry. Every package is checked with SHA-256 and an Ed25519 signature before it is installed.
 * Version:           1.0.2
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            whitestudio
 * Author URI:        https://whitestudio.team/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpscb-addon-manager
 * Domain Path:       /languages
 * Update URI:        https://addons.whitestudio.team/v1/
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPSCB_AM_VERSION', '1.0.2' );
define( 'WPSCB_AM_FILE', __FILE__ );
define( 'WPSCB_AM_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSCB_AM_URL', plugin_dir_url( __FILE__ ) );

/** Minimum Social Chat Buttons core version. */
define( 'WPSCB_AM_REQUIRES_CORE', '2.0.0' );

/** The production registry. Plugins whose "Update URI" equals this are updated by the manager. */
define( 'WPSCB_AM_DEFAULT_ADDONS_URL', 'https://addons.whitestudio.team/v1/' );

/*
 * Registry base URL. Core defines the same default; whichever loads first wins and both agree.
 * Override in wp-config.php for local testing, e.g. http://host.docker.internal:8787/v1/.
 */
if ( ! defined( 'WPSCB_ADDONS_URL' ) ) {
	define( 'WPSCB_ADDONS_URL', WPSCB_AM_DEFAULT_ADDONS_URL );
}

/*
 * Ed25519 public key (base64) that signs every add-on package. A wp-config.php constant with the
 * same name overrides it; that is meant for development only (packages signed with a local key).
 */
if ( ! defined( 'WPSCB_AM_PUBLIC_KEY' ) ) {
	define( 'WPSCB_AM_PUBLIC_KEY', '9yUHxWGpWYNH6CUTHKoRtqzzjCvysekef+oWyvXRAvk=' );
}

require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-verifier.php';
require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-registry.php';
require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-installer.php';
require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-updates.php';
require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-rest.php';
require_once WPSCB_AM_DIR . 'includes/class-wpscb-am-admin.php';

/**
 * Whether a compatible Social Chat Buttons core is loaded.
 *
 * @return bool
 */
function wpscb_am_core_ready() {
	if ( ! defined( 'WPSCB_VERSION' ) || ! class_exists( 'WPSCB_Chat' ) ) {
		return false;
	}
	return version_compare( WPSCB_VERSION, WPSCB_AM_REQUIRES_CORE, '>=' );
}

/**
 * Bootstrap. When core is missing only a notice is shown and nothing else is hooked.
 */
function wpscb_am_bootstrap() {
	add_action( 'init', 'wpscb_am_load_textdomain' );

	if ( ! wpscb_am_core_ready() ) {
		add_action( 'admin_notices', 'wpscb_am_core_missing_notice' );
		add_action( 'network_admin_notices', 'wpscb_am_core_missing_notice' );
		return;
	}

	WPSCB_AM_Updates::init();
	WPSCB_AM_Rest::init();
	WPSCB_AM_Admin::init();

	add_filter( 'wpscb_addon_installer_available', 'wpscb_am_installer_available' );
	add_filter( 'wpscb_addons_catalog', array( 'WPSCB_AM_Registry', 'filter_catalog' ) );
}
add_action( 'plugins_loaded', 'wpscb_am_bootstrap', 20 );

/**
 * Loads translations from the plugin's languages folder.
 */
function wpscb_am_load_textdomain() {
	load_plugin_textdomain( 'wpscb-addon-manager', false, dirname( plugin_basename( WPSCB_AM_FILE ) ) . '/languages' );
}

/**
 * Tells core that one-click install is available (for users who may install plugins on a site
 * where file changes are allowed).
 *
 * @param bool $available Current value.
 * @return bool
 */
function wpscb_am_installer_available( $available ) {
	unset( $available );
	if ( ! wp_is_file_mod_allowed( 'wpscb_addon_manager' ) ) {
		return false;
	}
	return current_user_can( 'install_plugins' );
}

/**
 * Admin notice shown when Social Chat Buttons 2.0+ is missing or inactive.
 */
function wpscb_am_core_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html(
		sprintf(
			/* translators: %s: minimum version number of Social Chat Buttons, e.g. 2.0.0. */
			__( 'Social Chat Buttons – Add-on Manager needs Social Chat Buttons %s or later. Install and activate it, or update it.', 'wpscb-addon-manager' ),
			WPSCB_AM_REQUIRES_CORE
		)
	);
	echo '</p></div>';
}

/**
 * Deactivation: drops the cached manifest so a later activation starts fresh.
 */
function wpscb_am_deactivate() {
	delete_site_transient( 'wpscb_am_manifest' );
	delete_site_transient( 'wpscb_am_lock' );
}
register_deactivation_hook( __FILE__, 'wpscb_am_deactivate' );
