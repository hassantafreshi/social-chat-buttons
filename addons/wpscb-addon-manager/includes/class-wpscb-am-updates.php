<?php
/**
 * WordPress update integration: update offers for plugins whose "Update URI" is the registry,
 * verification of every package downloaded from the registry, and the "View details" modal.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Update hooks.
 */
class WPSCB_AM_Updates {

	/**
	 * Hooks everything.
	 */
	public static function init() {
		if ( self::has_hostname_filter() ) {
			foreach ( WPSCB_AM_Registry::update_uris() as $uri ) {
				$host = wp_parse_url( $uri, PHP_URL_HOST );
				if ( is_string( $host ) && '' !== $host ) {
					add_filter( 'update_plugins_' . strtolower( $host ), array( __CLASS__, 'filter_hostname_update' ), 10, 3 );
				}
			}
		} else {
			add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'filter_update_transient' ) );
		}
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'filter_pre_download' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'filter_plugins_api' ), 10, 3 );
	}

	/**
	 * Whether WordPress offers the update_plugins_{$hostname} filter (WordPress 5.8+).
	 *
	 * @return bool
	 */
	public static function has_hostname_filter() {
		return version_compare( get_bloginfo( 'version' ), '5.8', '>=' );
	}

	/**
	 * Builds the update object WordPress expects for a plugin.
	 *
	 * @param array  $entry  Manifest entry.
	 * @param string $plugin Plugin basename.
	 * @param string $uri    The plugin's Update URI.
	 * @return array
	 */
	private static function update_object( array $entry, $plugin, $uri ) {
		return array(
			'id'           => $uri,
			'slug'         => $entry['slug'],
			'plugin'       => $plugin,
			'version'      => $entry['version'],
			'new_version'  => $entry['version'],
			'url'          => WPSCB_AM_Registry::base_url() . 'addons/' . $entry['slug'],
			'package'      => $entry['download_url'],
			'tested'       => $entry['tested'],
			'requires'     => $entry['requires_wp'],
			'requires_php' => $entry['requires_php'],
			'icons'        => array(),
			'banners'      => array(),
			'banners_rtl'  => array(),
		);
	}

	/**
	 * The manifest entry for an installed plugin, when it may be offered as an update.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array|null
	 */
	private static function offer_entry( $plugin ) {
		$entry = WPSCB_AM_Registry::find_by_plugin( $plugin );
		if ( null === $entry ) {
			return null;
		}
		// Do not offer an add-on that needs a newer core; the update would break it.
		if ( 'addon' === $entry['kind'] && '' !== $entry['requires_core'] && version_compare( defined( 'WPSCB_VERSION' ) ? WPSCB_VERSION : '0', $entry['requires_core'], '<' ) ) {
			return null;
		}
		return $entry;
	}

	/**
	 * Filter update_plugins_{$hostname} (WordPress 5.8+). WordPress itself compares versions and
	 * puts the result in "response" (newer) or "no_update", so older versions are never offered.
	 *
	 * @param array|false $update      Update data or false.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename.
	 * @return array|false
	 */
	public static function filter_hostname_update( $update, $plugin_data, $plugin_file ) {
		if ( $update || ! is_array( $plugin_data ) || ! isset( $plugin_data['UpdateURI'] ) ) {
			return $update;
		}
		if ( ! WPSCB_AM_Registry::is_our_update_uri( $plugin_data['UpdateURI'] ) ) {
			return $update;
		}
		$entry = self::offer_entry( (string) $plugin_file );
		if ( null === $entry ) {
			return $update;
		}
		return self::update_object( $entry, (string) $plugin_file, (string) $plugin_data['UpdateURI'] );
	}

	/**
	 * Fallback for WordPress < 5.8: adds the registry's updates to the update_plugins transient.
	 *
	 * @param mixed $transient The transient value about to be saved.
	 * @return mixed
	 */
	public static function filter_update_transient( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $plugin ) {
			$installed = WPSCB_AM_Registry::installed( $plugin );
			if ( null === $installed || ! WPSCB_AM_Registry::is_our_update_uri( $installed['update_uri'] ) ) {
				continue;
			}
			$entry = self::offer_entry( $plugin );
			if ( null === $entry ) {
				continue;
			}
			$object = (object) self::update_object( $entry, $plugin, $installed['update_uri'] );
			if ( '' !== $installed['version'] && version_compare( $entry['version'], $installed['version'], '>' ) ) {
				if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
					$transient->response = array();
				}
				$transient->response[ $plugin ] = $object;
				if ( isset( $transient->no_update ) && is_array( $transient->no_update ) ) {
					unset( $transient->no_update[ $plugin ] );
				}
			} else {
				// Never let WordPress.org (or anyone else) offer a different package for it.
				if ( isset( $transient->response ) && is_array( $transient->response ) ) {
					unset( $transient->response[ $plugin ] );
				}
				if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
					$transient->no_update = array();
				}
				$transient->no_update[ $plugin ] = $object;
			}
		}
		return $transient;
	}

	/**
	 * Filter upgrader_pre_download: packages from the registry are downloaded and verified here.
	 *
	 * @param false|string|WP_Error $reply      Short-circuit value.
	 * @param string                $package    Package URL.
	 * @param WP_Upgrader           $upgrader   Upgrader.
	 * @param array                 $hook_extra Extra arguments (plugin basename for updates).
	 * @return false|string|WP_Error
	 */
	public static function filter_pre_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_string( $package ) || ! WPSCB_AM_Registry::is_registry_url( $package ) ) {
			return $reply;
		}

		$entry = null;
		$state = WPSCB_AM_Registry::get();
		foreach ( $state['addons'] as $candidate ) {
			if ( $candidate['download_url'] === $package ) {
				$entry = $candidate;
				break;
			}
		}
		if ( null === $entry ) {
			return new WP_Error( 'wpscb_am_unknown_package', __( 'This package is not listed in the add-on registry, so it cannot be verified and was not installed.', 'wpscb-addon-manager' ) );
		}

		// Identity check for updates.
		$plugin = is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) ? (string) $hook_extra['plugin'] : '';
		if ( '' !== $plugin && $plugin !== $entry['plugin'] ) {
			return new WP_Error( 'wpscb_am_package_mismatch', __( 'The package from the add-on registry belongs to a different plugin, so it was not installed.', 'wpscb-addon-manager' ) );
		}

		// Rollback protection for every download (update or fresh install, with or without
		// hook_extra['plugin']): never below the version floor or the installed version.
		$floor_error = WPSCB_AM_Installer::floor_error( $entry );
		if ( is_wp_error( $floor_error ) ) {
			return new WP_Error( $floor_error->get_error_code(), $floor_error->get_error_message() );
		}

		if ( is_object( $upgrader ) && isset( $upgrader->skin ) && is_object( $upgrader->skin ) && isset( $upgrader->strings['downloading_package'] ) ) {
			$upgrader->skin->feedback( 'downloading_package', esc_html( $package ) );
		}

		$tmp = WPSCB_AM_Installer::download_verified( $entry );
		if ( is_wp_error( $tmp ) ) {
			return new WP_Error( $tmp->get_error_code(), $tmp->get_error_message() );
		}
		return $tmp;
	}

	/**
	 * Filter plugins_api: the "View details" modal for registry add-ons.
	 *
	 * @param false|object|array $result Result.
	 * @param string             $action API action.
	 * @param object             $args   Arguments (slug).
	 * @return false|object|array
	 */
	public static function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) || ! is_string( $args->slug ) ) {
			return $result;
		}
		if ( 1 !== preg_match( WPSCB_AM_Registry::SLUG_RE, $args->slug ) ) {
			return $result;
		}
		$entry = WPSCB_AM_Registry::find( $args->slug );
		if ( null === $entry ) {
			return $result;
		}
		// Only answer for our own plugins: either not installed, or installed from this registry.
		$installed = WPSCB_AM_Registry::installed( $entry['plugin'] );
		if ( null !== $installed && ! WPSCB_AM_Registry::is_our_update_uri( $installed['update_uri'] ) ) {
			return $result;
		}

		$description = '' !== $entry['description'] ? '<p>' . esc_html( $entry['description'] ) . '</p>' : '';
		$sections    = array( 'description' => $description );
		if ( '' !== $entry['changelog'] ) {
			$sections['changelog'] = $entry['changelog'];
		}

		return (object) array(
			'name'          => $entry['name'],
			'slug'          => $entry['slug'],
			'version'       => $entry['version'],
			'author'        => '<a href="https://whitestudio.team/">whitestudio</a>',
			'homepage'      => 'https://whitestudio.team/plugins/social-chat-buttons/',
			'requires'      => $entry['requires_wp'],
			'requires_php'  => $entry['requires_php'],
			'tested'        => $entry['tested'],
			'last_updated'  => $entry['released'],
			'download_link' => $entry['download_url'],
			'sections'      => $sections,
			'banners'       => array(),
			'icons'         => array(),
			'external'      => true,
		);
	}
}
