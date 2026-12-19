<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- file name fixed by docs/addons-distribution.md.
/**
 * Catalog of the optional add-ons that are distributed outside WordPress.org.
 *
 * @package SocialChatButtons
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Static catalog of remote add-ons (docs/addons-distribution.md, "Core changes").
 *
 * Core never downloads or installs code: it only links to the zip files on the add-on registry
 * and activates plugins the site owner already installed. When the optional Add-on Manager is
 * active it extends the catalog through the `wpscb_addons_catalog` filter and reports itself
 * through `wpscb_addon_installer_available`. No HTTP request is made from this class.
 */
class WPSCB_Addons_Catalog {

	/**
	 * Registry base URL with a trailing slash (constant WPSCB_ADDONS_URL, filter wpscb_addons_url).
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'WPSCB_ADDONS_URL' ) ? (string) WPSCB_ADDONS_URL : 'https://addons.whitestudio.team/v1/';
		$url = (string) apply_filters( 'wpscb_addons_url', $url );
		return trailingslashit( esc_url_raw( $url ) );
	}

	/**
	 * Static list of remote add-ons, keyed by module key, passed through `wpscb_addons_catalog`.
	 *
	 * @return array<string,array>
	 */
	public static function catalog() {
		$base    = self::base_url();
		$catalog = array(
			'telegram' => array(
				'slug'         => 'wpscb-telegram',
				'plugin'       => 'wpscb-telegram/wpscb-telegram.php',
				'name'         => __( 'Telegram', 'social-chat-buttons' ),
				'description'  => __( 'Receive and answer site chats in a Telegram group (one topic per visitor) or in a private chat with your bot. Free.', 'social-chat-buttons' ),
				'module'       => 'telegram',
				'download_url' => $base . 'download/wpscb-telegram/latest.zip',
				'details_url'  => $base . 'addons/wpscb-telegram',
			),
		);

		$catalog = apply_filters( 'wpscb_addons_catalog', $catalog );
		return is_array( $catalog ) ? $catalog : array();
	}

	/**
	 * Whether a one-click installer (the Add-on Manager) is active.
	 *
	 * @return bool
	 */
	public static function installer_available() {
		return (bool) apply_filters( 'wpscb_addon_installer_available', false );
	}

	/**
	 * URL of the Add-on Manager zip on the registry.
	 *
	 * @return string
	 */
	public static function manager_download_url() {
		return self::base_url() . 'download/wpscb-addon-manager/latest.zip';
	}

	/**
	 * Top-level `installer` object of GET admin/modules.
	 *
	 * @return array
	 */
	public static function installer() {
		$available = self::installer_available();
		return array(
			'available'            => $available,
			'rest_namespace'       => $available ? 'wpscb-am/v1' : null,
			'manager_download_url' => self::manager_download_url(),
		);
	}

	/**
	 * Catalog entries with their computed install state.
	 *
	 * Each entry gets `installed`, `active`, `version`, `latest_version` and `update_available`.
	 * Entries with a malformed key or plugin path (e.g. from a faulty filter) are skipped.
	 *
	 * @return array<string,array>
	 */
	public static function entries() {
		self::load_plugin_api();
		$plugins = function_exists( 'get_plugins' ) ? get_plugins() : array();
		$out     = array();

		foreach ( self::catalog() as $key => $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{2,64}$/', $key ) ) {
				continue;
			}
			$plugin = isset( $entry['plugin'] ) ? (string) $entry['plugin'] : '';
			if ( ! self::valid_plugin_path( $plugin ) ) {
				continue;
			}
			$installed = file_exists( WP_PLUGIN_DIR . '/' . $plugin );
			$active    = $installed && function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin );
			$version   = ( $installed && isset( $plugins[ $plugin ]['Version'] ) && '' !== $plugins[ $plugin ]['Version'] ) ? (string) $plugins[ $plugin ]['Version'] : null;
			$latest    = isset( $entry['latest_version'] ) && '' !== (string) $entry['latest_version'] ? (string) $entry['latest_version'] : null;

			$update = false;
			if ( isset( $entry['update_available'] ) ) {
				$update = (bool) $entry['update_available'];
			} elseif ( $installed && null !== $version && null !== $latest ) {
				$update = version_compare( $latest, $version, '>' );
			}

			$out[ $key ] = array(
				'key'              => $key,
				'slug'             => isset( $entry['slug'] ) ? sanitize_key( $entry['slug'] ) : dirname( $plugin ),
				'plugin'           => $plugin,
				'name'             => isset( $entry['name'] ) ? (string) $entry['name'] : $key,
				'description'      => isset( $entry['description'] ) ? (string) $entry['description'] : '',
				'module'           => isset( $entry['module'] ) ? (string) $entry['module'] : $key,
				'download_url'     => isset( $entry['download_url'] ) ? esc_url_raw( (string) $entry['download_url'] ) : null,
				'details_url'      => isset( $entry['details_url'] ) ? esc_url_raw( (string) $entry['details_url'] ) : null,
				'installed'        => $installed,
				'active'           => $active,
				'version'          => $version,
				'latest_version'   => $latest,
				'update_available' => $installed && $update,
			);
		}
		return $out;
	}

	/**
	 * One catalog entry with install state, or null.
	 *
	 * @param string $key Module key.
	 * @return array|null
	 */
	public static function entry( $key ) {
		$entries = self::entries();
		return isset( $entries[ $key ] ) ? $entries[ $key ] : null;
	}

	/**
	 * Every module for GET admin/modules: bundled modules plus the remote add-ons.
	 *
	 * @return array[]
	 */
	public static function module_items() {
		$items   = array();
		$entries = self::entries();
		$by_mod  = array();
		foreach ( $entries as $key => $entry ) {
			$by_mod[ $entry['module'] ] = $key;
		}

		foreach ( WPSCB_Chat_Modules::all() as $item ) {
			if ( isset( $by_mod[ $item['key'] ] ) ) {
				$entry = $entries[ $by_mod[ $item['key'] ] ];
				unset( $entries[ $by_mod[ $item['key'] ] ] );
				$items[] = self::with_remote_fields( $item, $entry, true );
				continue;
			}
			$items[] = array_merge(
				$item,
				array(
					'source'           => 'bundled',
					'registered'       => true,
					'installed'        => true,
					'active'           => true,
					'plugin'           => null,
					'version'          => null,
					'latest_version'   => null,
					'update_available' => false,
					'download_url'     => null,
				)
			);
		}

		// Remote add-ons that did not register a module (not installed, inactive or not loaded yet).
		foreach ( $entries as $entry ) {
			$items[] = self::remote_placeholder( $entry );
		}
		return $items;
	}

	/**
	 * The module item for one key (as returned by GET admin/modules), or null.
	 *
	 * @param string $key Module key.
	 * @return array|null
	 */
	public static function module_item( $key ) {
		foreach ( self::module_items() as $item ) {
			if ( $item['key'] === $key ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Activate an installed remote add-on. Core never installs code.
	 *
	 * @param string $key Module key from the catalog.
	 * @return array|WP_Error The module item.
	 */
	public static function activate( $key ) {
		$entry = self::entry( $key );
		if ( null === $entry ) {
			return new WP_Error( 'unknown_addon', __( 'Unknown add-on.', 'social-chat-buttons' ), array( 'status' => 404 ) );
		}
		if ( ! $entry['installed'] ) {
			return new WP_Error(
				'addon_not_installed',
				/* translators: %s: add-on name, e.g. "Telegram". */
				sprintf( __( 'The %s add-on is not installed. Download it and upload it in Plugins → Add New → Upload Plugin first.', 'social-chat-buttons' ), $entry['name'] ),
				array( 'status' => 400 )
			);
		}
		if ( ! $entry['active'] ) {
			self::load_plugin_api();
			$valid = validate_plugin( $entry['plugin'] );
			if ( is_wp_error( $valid ) ) {
				return new WP_Error( 'addon_invalid', $valid->get_error_message(), array( 'status' => 400 ) );
			}
			$result = activate_plugin( $entry['plugin'] );
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'addon_activation_failed', $result->get_error_message(), array( 'status' => 500 ) );
			}
		}
		$item = self::module_item( $key );
		if ( null === $item ) {
			return new WP_Error( 'unknown_addon', __( 'Unknown add-on.', 'social-chat-buttons' ), array( 'status' => 404 ) );
		}
		return $item;
	}

	/**
	 * Add the remote fields to a module item the add-on registered through `wpscb_modules`.
	 *
	 * @param array $item       Module item from WPSCB_Chat_Modules::describe().
	 * @param array $entry      Catalog entry with install state.
	 * @param bool  $registered Whether the add-on registered its module (it can be switched on/off).
	 * @return array
	 */
	private static function with_remote_fields( array $item, array $entry, $registered ) {
		return array_merge(
			$item,
			array(
				'source'           => 'remote',
				'registered'       => (bool) $registered,
				'installed'        => $entry['installed'],
				'active'           => $entry['active'],
				'plugin'           => $entry['plugin'],
				'version'          => $entry['version'],
				'latest_version'   => $entry['latest_version'],
				'update_available' => $entry['update_available'],
				'download_url'     => $entry['download_url'],
				'details_url'      => $entry['details_url'],
				'slug'             => $entry['slug'],
			)
		);
	}

	/**
	 * Module item for a remote add-on whose module is not registered.
	 *
	 * @param array $entry Catalog entry with install state.
	 * @return array
	 */
	private static function remote_placeholder( array $entry ) {
		if ( ! $entry['installed'] ) {
			$status      = 'not_installed';
			$status_text = __( 'Not installed', 'social-chat-buttons' );
		} elseif ( ! $entry['active'] ) {
			$status      = 'inactive';
			$status_text = __( 'Installed, not active', 'social-chat-buttons' );
		} else {
			// Active, but its module is not registered yet (e.g. activated during this request).
			$status      = 'disabled';
			$status_text = __( 'Active', 'social-chat-buttons' );
		}
		return self::with_remote_fields(
			array(
				'key'          => $entry['key'],
				'name'         => $entry['name'],
				'description'  => $entry['description'],
				'enabled'      => false,
				'configured'   => false,
				'status'       => $status,
				'status_text'  => $status_text,
				'requires'     => array(),
				'settings_tab' => '',
			),
			$entry,
			false
		);
	}

	/**
	 * A plugin path like "folder/file.php" without traversal.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private static function valid_plugin_path( $plugin ) {
		return (bool) preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\.php$#', $plugin ) && false === strpos( $plugin, '..' );
	}

	/** Load wp-admin/includes/plugin.php (get_plugins, is_plugin_active, activate_plugin) when needed. */
	private static function load_plugin_api() {
		if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}
}
