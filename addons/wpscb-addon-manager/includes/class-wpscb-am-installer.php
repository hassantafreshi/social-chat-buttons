<?php
/**
 * One-click install and update of add-ons from the registry.
 *
 * Every package is downloaded to a temporary file and checked (Ed25519 signature over
 * "<slug>|<version>|<sha256>" plus the file's SHA-256) before WordPress' Plugin_Upgrader touches it.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and updates add-ons.
 */
class WPSCB_AM_Installer {

	/** Site transient used as a lock so two installs never run at the same time. */
	const LOCK = 'wpscb_am_lock';

	/** Largest package accepted (bytes). */
	const MAX_BYTES = 52428800;

	/**
	 * Installs an add-on and activates it.
	 *
	 * @param string $slug Add-on slug.
	 * @return array|WP_Error { ok, slug, version, activated }
	 */
	public static function install( $slug ) {
		return self::run( $slug, 'install' );
	}

	/**
	 * Updates an installed add-on to the registry's version.
	 *
	 * @param string $slug Add-on slug.
	 * @return array|WP_Error { ok, slug, version, activated }
	 */
	public static function update( $slug ) {
		return self::run( $slug, 'update' );
	}

	/**
	 * Whether WordPress can write plugin files directly (no FTP/SSH credentials needed).
	 *
	 * @return bool
	 */
	public static function filesystem_is_direct() {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return 'direct' === get_filesystem_method( array(), WP_PLUGIN_DIR, true );
	}

	/**
	 * Shared install / update flow.
	 *
	 * @param string $slug Add-on slug.
	 * @param string $mode install|update.
	 * @return array|WP_Error
	 */
	private static function run( $slug, $mode ) {
		$slug = is_string( $slug ) ? $slug : '';
		if ( 1 !== preg_match( WPSCB_AM_Registry::SLUG_RE, $slug ) ) {
			return new WP_Error( 'wpscb_am_invalid_slug', __( 'Invalid add-on name.', 'wpscb-addon-manager' ), array( 'status' => 400 ) );
		}
		if ( ! wp_is_file_mod_allowed( 'wpscb_addon_manager' ) ) {
			return new WP_Error( 'wpscb_am_file_mods_disabled', __( 'Installing and updating plugins is turned off on this site (DISALLOW_FILE_MODS).', 'wpscb-addon-manager' ), array( 'status' => 403 ) );
		}

		// 1. Find the manifest entry (re-fetch once when it is not in the cached copy).
		$entry = WPSCB_AM_Registry::find( $slug );
		if ( null === $entry ) {
			$entry = WPSCB_AM_Registry::find( $slug, true );
		}
		if ( null === $entry ) {
			$state = WPSCB_AM_Registry::get();
			if ( empty( $state['addons'] ) && ! empty( $state['error'] ) ) {
				return new WP_Error( 'wpscb_am_registry_unavailable', $state['error'], array( 'status' => 502 ) );
			}
			return new WP_Error( 'wpscb_am_unknown_addon', __( 'This add-on is not available in the add-on registry.', 'wpscb-addon-manager' ), array( 'status' => 400 ) );
		}

		$installed = WPSCB_AM_Registry::installed( $entry['plugin'] );
		if ( 'install' === $mode ) {
			if ( null !== $installed || file_exists( WP_PLUGIN_DIR . '/' . $entry['slug'] ) ) {
				return new WP_Error(
					'wpscb_am_already_installed',
					sprintf(
						/* translators: %s: add-on name. */
						__( '%s is already installed. Activate it or update it instead.', 'wpscb-addon-manager' ),
						$entry['name']
					),
					array( 'status' => 409 )
				);
			}
		} else {
			if ( null === $installed ) {
				return new WP_Error(
					'wpscb_am_not_installed',
					sprintf(
						/* translators: %s: add-on name. */
						__( '%s is not installed, so it cannot be updated.', 'wpscb-addon-manager' ),
						$entry['name']
					),
					array( 'status' => 409 )
				);
			}
			if ( ! WPSCB_AM_Registry::is_our_update_uri( $installed['update_uri'] ) ) {
				return new WP_Error( 'wpscb_am_foreign_plugin', __( 'The installed plugin with this name does not come from the add-on registry, so it was not replaced.', 'wpscb-addon-manager' ), array( 'status' => 409 ) );
			}
			// Downgrade protection.
			if ( '' !== $installed['version'] && version_compare( $entry['version'], $installed['version'], '<=' ) ) {
				return new WP_Error(
					'wpscb_am_up_to_date',
					sprintf(
						/* translators: 1: add-on name, 2: installed version. */
						__( '%1$s %2$s is already the latest version.', 'wpscb-addon-manager' ),
						$entry['name'],
						$installed['version']
					),
					array( 'status' => 409 )
				);
			}
		}

		// Rollback protection for installs and updates: never below the highest version accepted.
		$floor_error = self::floor_error( $entry );
		if ( is_wp_error( $floor_error ) ) {
			return $floor_error;
		}

		// 2. Requirements.
		$req = WPSCB_AM_Registry::check_requirements( $entry );
		if ( is_wp_error( $req ) ) {
			return $req;
		}

		if ( ! self::filesystem_is_direct() ) {
			return new WP_Error(
				'wpscb_am_filesystem_not_direct',
				__( 'WordPress cannot write plugin files on this server without FTP or SSH credentials, so one-click install is not possible here. Download the add-on (.zip) and upload it in Plugins → Add New → Upload Plugin, or use one-click install on a site where WordPress can write its own files.', 'wpscb-addon-manager' ),
				array( 'status' => 403 )
			);
		}

		if ( get_site_transient( self::LOCK ) ) {
			return new WP_Error( 'wpscb_am_busy', __( 'Another add-on is being installed. Please wait a moment and try again.', 'wpscb-addon-manager' ), array( 'status' => 409 ) );
		}
		set_site_transient( self::LOCK, time(), 5 * MINUTE_IN_SECONDS );

		// 3 – 5. Download and verify.
		$tmp = self::download_verified( $entry );
		if ( is_wp_error( $tmp ) ) {
			delete_site_transient( self::LOCK );
			return $tmp;
		}

		// 6. Install with WordPress' own upgrader.
		$result = self::upgrader_install( $tmp, 'update' === $mode );

		// 8. Delete the temporary file.
		wp_delete_file( $tmp );
		delete_site_transient( self::LOCK );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		wp_clean_plugins_cache( true );
		$plugin = $entry['plugin'];
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) && is_string( $result ) && '' !== $result ) {
			$plugin = $result;
		}

		// 7. Activate a fresh install (an update keeps the current activation state).
		$activated = false;
		if ( 'install' === $mode ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				$activation = activate_plugin( $plugin );
				$activated  = ! is_wp_error( $activation );
			}
		} else {
			self::forget_update( $plugin );
			$activated = is_plugin_active( $plugin );
		}

		// 9. Result.
		$now = WPSCB_AM_Registry::installed( $plugin );
		return array(
			'ok'        => true,
			'slug'      => $entry['slug'],
			'version'   => null !== $now && '' !== $now['version'] ? $now['version'] : $entry['version'],
			'activated' => (bool) $activated,
		);
	}

	/**
	 * Refuses a manifest entry whose version is below the per-slug version floor (the highest
	 * version this site ever accepted from the registry) or below the installed version.
	 *
	 * @param array $entry Manifest entry.
	 * @return true|WP_Error
	 */
	public static function floor_error( array $entry ) {
		$min = WPSCB_AM_Registry::floor_for( $entry['slug'] );
		if ( '' !== $min && version_compare( $entry['version'], $min, '<' ) ) {
			return new WP_Error(
				'wpscb_am_below_floor',
				sprintf(
					/* translators: 1: add-on name, 2: version offered by the registry, 3: lowest allowed version. */
					__( 'The add-on registry offers %1$s %2$s, but this site already accepted version %3$s. Installing an older release was refused.', 'wpscb-addon-manager' ),
					$entry['name'],
					$entry['version'],
					$min
				),
				array( 'status' => 409 )
			);
		}
		$installed = WPSCB_AM_Registry::installed( $entry['plugin'] );
		if ( null !== $installed && '' !== $installed['version'] && version_compare( $entry['version'], $installed['version'], '<' ) ) {
			return new WP_Error(
				'wpscb_am_downgrade',
				__( 'The add-on registry offers an older version than the one installed. The downgrade was refused.', 'wpscb-addon-manager' ),
				array( 'status' => 409 )
			);
		}
		return true;
	}

	/**
	 * Downloads a package to a temporary file and verifies it.
	 *
	 * Uses WPSCB_AM_Registry::http_get() instead of download_url() so a development registry on a
	 * private host (host.docker.internal) works; the production registry still goes through
	 * wp_safe_remote_get().
	 *
	 * @param array $entry Manifest entry.
	 * @return string|WP_Error Path of the verified temporary file.
	 */
	public static function download_verified( array $entry ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( $entry['slug'] . '-' . $entry['version'] . '.zip' );
		if ( ! $tmp ) {
			return new WP_Error( 'wpscb_am_no_temp', __( 'Could not create a temporary file for the download.', 'wpscb-addon-manager' ), array( 'status' => 500 ) );
		}
		$response = WPSCB_AM_Registry::http_get(
			$entry['download_url'],
			array(
				'timeout'             => 300,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => 'application/zip' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'wpscb_am_download_failed',
				sprintf(
					/* translators: %s: technical error message from the HTTP request. */
					__( 'The add-on could not be downloaded: %s', 'wpscb-addon-manager' ),
					$response->get_error_message()
				),
				array( 'status' => 502 )
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'wpscb_am_download_failed',
				sprintf(
					/* translators: %d: HTTP status code, e.g. 404. */
					__( 'The add-on could not be downloaded (HTTP status %d).', 'wpscb-addon-manager' ),
					$code
				),
				array( 'status' => 502 )
			);
		}

		$check = WPSCB_AM_Verifier::verify_package( $tmp, $entry );
		if ( is_wp_error( $check ) ) {
			wp_delete_file( $tmp );
			$check->add_data( array( 'status' => 'wpscb_am_bad_key' === $check->get_error_code() || 'wpscb_am_no_sodium' === $check->get_error_code() ? 500 : 502 ) );
			return $check;
		}
		return $tmp;
	}

	/**
	 * Runs Plugin_Upgrader on a verified local package.
	 *
	 * @param string $package   Local zip.
	 * @param bool   $overwrite Replace the existing plugin folder (update).
	 * @return string|WP_Error Installed plugin basename (may be empty when unknown).
	 */
	private static function upgrader_install( $package, $overwrite ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$args     = $overwrite ? array( 'overwrite_package' => true ) : array();
		$result   = $upgrader->install( $package, $args );

		if ( is_wp_error( $result ) ) {
			return self::upgrader_error( $result );
		}
		$errors = $skin->get_errors();
		if ( is_wp_error( $errors ) && $errors->has_errors() ) {
			return self::upgrader_error( $errors );
		}
		if ( true !== $result ) {
			return new WP_Error( 'wpscb_am_install_failed', __( 'WordPress could not install the add-on. Check that the plugins folder is writable.', 'wpscb-addon-manager' ), array( 'status' => 500 ) );
		}
		$plugin = $upgrader->plugin_info();
		return is_string( $plugin ) ? $plugin : '';
	}

	/**
	 * Wraps an upgrader error with a readable message and a status code.
	 *
	 * @param WP_Error $error Upgrader error.
	 * @return WP_Error
	 */
	private static function upgrader_error( WP_Error $error ) {
		$code = $error->get_error_code();
		if ( 'folder_exists' === $code ) {
			return new WP_Error( 'wpscb_am_already_installed', __( 'The add-on folder already exists. Update the add-on instead.', 'wpscb-addon-manager' ), array( 'status' => 409 ) );
		}
		return new WP_Error(
			'wpscb_am_install_failed',
			sprintf(
				/* translators: %s: error message from the WordPress upgrader. */
				__( 'WordPress could not install the add-on: %s', 'wpscb-addon-manager' ),
				wp_strip_all_tags( $error->get_error_message() )
			),
			array( 'status' => 500 )
		);
	}

	/**
	 * Removes a plugin from the pending updates after it has been updated.
	 *
	 * @param string $plugin Plugin basename.
	 */
	private static function forget_update( $plugin ) {
		$updates = get_site_transient( 'update_plugins' );
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $plugin ] ) ) {
			unset( $updates->response[ $plugin ] );
			set_site_transient( 'update_plugins', $updates );
		}
	}
}
