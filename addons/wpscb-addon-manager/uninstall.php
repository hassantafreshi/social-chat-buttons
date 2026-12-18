<?php
/**
 * Uninstall: removes the cached manifest and the manager's own options (including the version
 * floor). Installed add-ons are left untouched (they are separate plugins).
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_site_transient( 'wpscb_am_manifest' );
delete_site_transient( 'wpscb_am_lock' );
delete_site_option( 'wpscb_am_last_manifest' );
delete_site_option( 'wpscb_am_version_floor' );
