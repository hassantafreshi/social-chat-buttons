<?php
/**
 * Manifest fetch, cache and validation for the Cloudflare add-on registry.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The add-on registry client.
 */
class WPSCB_AM_Registry {

	/** Site transient holding the manifest (or the last error). */
	const TRANSIENT = 'wpscb_am_manifest';

	/** Site option holding the last valid manifest, used while the registry is unreachable. */
	const LAST_GOOD_OPTION = 'wpscb_am_last_manifest';

	/**
	 * Site option (never autoloaded) with the highest version ever accepted per slug:
	 * { slug: version }. A manifest entry below it is ignored and such a package is never
	 * installed, so an old (validly signed, possibly vulnerable) release cannot be pushed again.
	 */
	const FLOOR_OPTION = 'wpscb_am_version_floor';

	/** Cache lifetime of a good manifest (6 hours). */
	const TTL = 21600;

	/** Cache lifetime of a failed fetch (10 minutes). */
	const ERROR_TTL = 600;

	/** Slug pattern (same as the Worker). */
	const SLUG_RE = '/^[a-z0-9-]{3,64}$/';

	/** Version pattern (same as the Worker). */
	const VERSION_RE = '/^\d+\.\d+\.\d+([-.][0-9A-Za-z.-]+)?$/';

	/**
	 * Request-level cache of the manifest state.
	 *
	 * @var array|null
	 */
	private static $state = null;

	/**
	 * Registry base URL with a trailing slash (WPSCB_ADDONS_URL through the wpscb_addons_url filter).
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = (string) apply_filters( 'wpscb_addons_url', WPSCB_ADDONS_URL );
		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			$url = WPSCB_AM_DEFAULT_ADDONS_URL;
		}
		return trailingslashit( $url );
	}

	/**
	 * Whether the site uses the production registry (no wp-config / filter override).
	 *
	 * @return bool
	 */
	public static function is_default_base() {
		return self::base_url() === WPSCB_AM_DEFAULT_ADDONS_URL;
	}

	/**
	 * The "Update URI" values the manager answers for: the production registry and, when it is
	 * overridden for development, the configured base as well.
	 *
	 * @return string[]
	 */
	public static function update_uris() {
		return array_values( array_unique( array( WPSCB_AM_DEFAULT_ADDONS_URL, self::base_url() ) ) );
	}

	/**
	 * Whether an "Update URI" header value belongs to this registry.
	 *
	 * @param string $uri Header value.
	 * @return bool
	 */
	public static function is_our_update_uri( $uri ) {
		$uri = trim( (string) $uri );
		if ( '' === $uri ) {
			return false;
		}
		return in_array( trailingslashit( $uri ), self::update_uris(), true );
	}

	/**
	 * Whether a URL points into the registry.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_registry_url( $url ) {
		return is_string( $url ) && '' !== $url && 0 === strpos( $url, self::base_url() );
	}

	/**
	 * Request arguments: a user agent without the site URL (privacy).
	 *
	 * @param array $args Extra arguments.
	 * @return array
	 */
	public static function http_args( array $args = array() ) {
		return array_merge(
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'user-agent'  => 'WPSCB-Addon-Manager/' . WPSCB_AM_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
				'headers'     => array( 'Accept' => 'application/json' ),
			),
			$args
		);
	}

	/**
	 * GET a registry URL. wp_safe_remote_get() is used for the production registry; when the
	 * administrator points WPSCB_ADDONS_URL to another host (e.g. host.docker.internal for local
	 * testing, a private IP that wp_safe_remote_get() rejects) wp_remote_get() is used for URLs on
	 * exactly that host.
	 *
	 * @param string $url  URL inside the registry.
	 * @param array  $args Request arguments.
	 * @return array|WP_Error
	 */
	public static function http_get( $url, array $args = array() ) {
		if ( ! self::is_registry_url( $url ) ) {
			return new WP_Error( 'wpscb_am_foreign_url', __( 'The download address is not part of the add-on registry.', 'wpscb-addon-manager' ), array( 'status' => 502 ) );
		}
		$args = self::http_args( $args );
		if ( self::is_default_base() ) {
			return wp_safe_remote_get( $url, $args );
		}
		$base_host = wp_parse_url( self::base_url(), PHP_URL_HOST );
		$url_host  = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $base_host ) && is_string( $url_host ) && strtolower( $base_host ) === strtolower( $url_host ) ) {
			return wp_remote_get( $url, $args );
		}
		return wp_safe_remote_get( $url, $args );
	}

	/**
	 * The manifest state: { addons: entry[], fetched_at: int|null, error: string|null, generated }.
	 *
	 * @param bool $force Re-fetch instead of using the cache.
	 * @return array
	 */
	public static function get( $force = false ) {
		if ( ! $force && null !== self::$state ) {
			return self::$state;
		}
		$cached = $force ? false : get_site_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['addons'] ) && is_array( $cached['addons'] ) && ( ! isset( $cached['base'] ) || self::base_url() === $cached['base'] ) ) {
			// Cached copies are filtered again: the floor may have risen since they were stored.
			$cached['addons'] = self::filter_by_floor( $cached['addons'] );
			self::$state      = $cached;
			return self::$state;
		}
		self::$state = self::fetch();
		return self::$state;
	}

	/**
	 * The stored version floor: { slug: version } with only valid slugs and versions.
	 *
	 * @return array<string,string>
	 */
	public static function version_floor() {
		return self::sanitize_floor( get_site_option( self::FLOOR_OPTION, array() ) );
	}

	/**
	 * Cleans a stored floor value.
	 *
	 * @param mixed $raw Stored value.
	 * @return array<string,string>
	 */
	public static function sanitize_floor( $raw ) {
		$floor = array();
		if ( ! is_array( $raw ) ) {
			return $floor;
		}
		foreach ( $raw as $slug => $version ) {
			if ( is_string( $slug ) && is_string( $version ) && 1 === preg_match( self::SLUG_RE, $slug ) && 1 === preg_match( self::VERSION_RE, $version ) ) {
				$floor[ $slug ] = $version;
			}
		}
		return $floor;
	}

	/**
	 * The lowest version that may be installed for a slug ('' when none is recorded).
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function floor_for( $slug ) {
		$floor = self::version_floor();
		return isset( $floor[ $slug ] ) ? $floor[ $slug ] : '';
	}

	/**
	 * Whether a version is below the recorded floor for its slug.
	 *
	 * @param string $slug    Slug.
	 * @param string $version Version.
	 * @return bool
	 */
	public static function is_below_floor( $slug, $version ) {
		$min = self::floor_for( (string) $slug );
		return '' !== $min && version_compare( (string) $version, $min, '<' );
	}

	/**
	 * Pure floor logic: drops entries below the floor and raises the floor to every version kept.
	 *
	 * @param array                $addons Validated manifest entries.
	 * @param array<string,string> $floor  Current floor.
	 * @return array { addons: entry[], floor: array<string,string>, dropped: array[] { slug, version, floor } }
	 */
	public static function apply_floor( array $addons, array $floor ) {
		$kept    = array();
		$dropped = array();
		foreach ( $addons as $entry ) {
			$slug = $entry['slug'];
			if ( isset( $floor[ $slug ] ) && version_compare( $entry['version'], $floor[ $slug ], '<' ) ) {
				$dropped[] = array(
					'slug'    => $slug,
					'version' => $entry['version'],
					'floor'   => $floor[ $slug ],
				);
				continue;
			}
			if ( ! isset( $floor[ $slug ] ) || version_compare( $entry['version'], $floor[ $slug ], '>' ) ) {
				$floor[ $slug ] = $entry['version'];
			}
			$kept[] = $entry;
		}
		return array(
			'addons'  => $kept,
			'floor'   => $floor,
			'dropped' => $dropped,
		);
	}

	/**
	 * Applies the floor to a freshly accepted manifest and stores the raised floor.
	 *
	 * @param array $addons Validated manifest entries.
	 * @return array { addons: entry[], error: string|null } error explains ignored entries.
	 */
	public static function enforce_floor( array $addons ) {
		$floor  = self::version_floor();
		$result = self::apply_floor( $addons, $floor );
		if ( $result['floor'] !== $floor ) {
			// Site options are not autoloaded; update_site_option() on a single site stores autoload "no".
			update_site_option( self::FLOOR_OPTION, $result['floor'] );
		}
		$messages = array();
		foreach ( $result['dropped'] as $d ) {
			$messages[] = sprintf(
				/* translators: 1: add-on slug, 2: version offered by the registry, 3: lowest allowed version. */
				__( 'The add-on registry offers %1$s %2$s, which is older than version %3$s that this site already accepted. The entry was ignored to block a downgrade to an old release.', 'wpscb-addon-manager' ),
				$d['slug'],
				$d['version'],
				$d['floor']
			);
		}
		return array(
			'addons' => $result['addons'],
			'error'  => $messages ? implode( ' ', $messages ) : null,
		);
	}

	/**
	 * Drops entries below the stored floor (read-only; used for cached copies).
	 *
	 * @param array $addons Manifest entries.
	 * @return array
	 */
	public static function filter_by_floor( array $addons ) {
		$floor = self::version_floor();
		if ( empty( $floor ) ) {
			return $addons;
		}
		$out = array();
		foreach ( $addons as $entry ) {
			if ( is_array( $entry ) && isset( $entry['slug'], $entry['version'] ) && isset( $floor[ $entry['slug'] ] ) && version_compare( $entry['version'], $floor[ $entry['slug'] ], '<' ) ) {
				continue;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Drops every cached copy of the manifest.
	 */
	public static function flush() {
		self::$state = null;
		delete_site_transient( self::TRANSIENT );
	}

	/**
	 * Fetches, validates and caches the manifest.
	 *
	 * @return array
	 */
	private static function fetch() {
		$now      = time();
		$base     = self::base_url();
		$response = self::http_get( $base . 'manifest.json', array( 'limit_response_size' => MB_IN_BYTES ) );
		$error    = null;
		$addons   = array();
		$gen      = null;

		if ( is_wp_error( $response ) ) {
			$error = sprintf(
				/* translators: %s: technical error message from the HTTP request. */
				__( 'The add-on registry could not be reached: %s', 'wpscb-addon-manager' ),
				$response->get_error_message()
			);
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				$error = sprintf(
					/* translators: %d: HTTP status code, e.g. 404. */
					__( 'The add-on registry answered with HTTP status %d.', 'wpscb-addon-manager' ),
					$code
				);
			} else {
				$parsed = self::parse( wp_remote_retrieve_body( $response ) );
				if ( is_wp_error( $parsed ) ) {
					$error = $parsed->get_error_message();
				} else {
					$addons = $parsed['addons'];
					$gen    = $parsed['generated'];
				}
			}
		}

		if ( null === $error ) {
			// Accepted manifest: enforce and raise the per-slug version floor.
			$floored = self::enforce_floor( $addons );
			$state   = array(
				'addons'     => $floored['addons'],
				'fetched_at' => $now,
				'generated'  => $gen,
				'error'      => $floored['error'],
				'base'       => $base,
			);
			set_site_transient( self::TRANSIENT, $state, self::TTL );
			update_site_option( self::LAST_GOOD_OPTION, $state );
			return $state;
		}

		// Keep serving the last good (signed) manifest while the registry is unreachable.
		$last  = get_site_option( self::LAST_GOOD_OPTION );
		$state = array(
			'addons'     => ( is_array( $last ) && isset( $last['addons'], $last['base'] ) && is_array( $last['addons'] ) && $base === $last['base'] ) ? self::filter_by_floor( $last['addons'] ) : array(),
			'fetched_at' => ( is_array( $last ) && isset( $last['fetched_at'] ) ) ? (int) $last['fetched_at'] : null,
			'generated'  => ( is_array( $last ) && isset( $last['generated'] ) ) ? $last['generated'] : null,
			'error'      => $error,
			'base'       => $base,
			'failed_at'  => $now,
		);
		set_site_transient( self::TRANSIENT, $state, self::ERROR_TTL );
		return $state;
	}

	/**
	 * Parses and validates a manifest body. Invalid entries are dropped.
	 *
	 * @param string $body JSON text.
	 * @return array|WP_Error { addons: entry[], generated: string|null }
	 */
	public static function parse( $body ) {
		$data = json_decode( (string) $body, true );
		if ( ! is_array( $data ) || ! isset( $data['schema'], $data['addons'] ) || ! is_array( $data['addons'] ) ) {
			return new WP_Error( 'wpscb_am_bad_manifest', __( 'The add-on registry sent an invalid manifest.', 'wpscb-addon-manager' ) );
		}
		if ( 1 !== (int) $data['schema'] ) {
			return new WP_Error( 'wpscb_am_bad_schema', __( 'The add-on registry uses a newer manifest format. Update the Add-on Manager.', 'wpscb-addon-manager' ) );
		}
		$addons = array();
		foreach ( $data['addons'] as $raw ) {
			$entry = self::validate_entry( $raw );
			if ( null !== $entry && ! isset( $addons[ $entry['slug'] ] ) ) {
				$addons[ $entry['slug'] ] = $entry;
			}
		}
		return array(
			'addons'    => array_values( $addons ),
			'generated' => isset( $data['generated'] ) && is_string( $data['generated'] ) ? sanitize_text_field( $data['generated'] ) : null,
		);
	}

	/**
	 * Validates one manifest entry.
	 *
	 * @param mixed $raw Decoded entry.
	 * @return array|null The clean entry, or null when it is not acceptable.
	 */
	public static function validate_entry( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		foreach ( array( 'slug', 'version', 'plugin', 'download_url', 'sha256', 'signature' ) as $field ) {
			if ( ! isset( $raw[ $field ] ) || ! is_string( $raw[ $field ] ) ) {
				return null;
			}
		}
		$slug = $raw['slug'];
		if ( 1 !== preg_match( self::SLUG_RE, $slug ) || 1 !== preg_match( self::VERSION_RE, $raw['version'] ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $raw['sha256'] ) || null === WPSCB_AM_Verifier::decode_base64( $raw['signature'] ) ) {
			return null;
		}
		// The main file must live in the slug's own folder.
		if ( 1 !== preg_match( '#^([a-z0-9-]{3,64})/[A-Za-z0-9_.-]+\.php$#', $raw['plugin'], $m ) || $m[1] !== $slug || false !== strpos( $raw['plugin'], '..' ) ) {
			return null;
		}
		$kind = isset( $raw['kind'] ) && 'manager' === $raw['kind'] ? 'manager' : 'addon';
		if ( isset( $raw['kind'] ) && ! in_array( $raw['kind'], array( 'addon', 'manager' ), true ) ) {
			return null;
		}

		$base = self::base_url();
		$url  = str_replace( '{{BASE}}', $base, $raw['download_url'] );
		if ( 0 !== strpos( $url, $base ) || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url ) {
			return null;
		}

		$version_field = function ( $key ) use ( $raw ) {
			if ( isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) && 1 === preg_match( '/^\d+(\.\d+){0,3}$/', $raw[ $key ] ) ) {
				return $raw[ $key ];
			}
			return '';
		};

		$module = isset( $raw['module'] ) && is_string( $raw['module'] ) ? sanitize_key( $raw['module'] ) : '';

		return array(
			'slug'          => $slug,
			'kind'          => $kind,
			'module'        => $module,
			'plugin'        => $raw['plugin'],
			'name'          => isset( $raw['name'] ) && is_string( $raw['name'] ) && '' !== trim( $raw['name'] ) ? sanitize_text_field( $raw['name'] ) : $slug,
			'description'   => isset( $raw['description'] ) && is_string( $raw['description'] ) ? sanitize_text_field( $raw['description'] ) : '',
			'version'       => $raw['version'],
			'requires_core' => $version_field( 'requires_core' ),
			'requires_wp'   => $version_field( 'requires_wp' ),
			'requires_php'  => $version_field( 'requires_php' ),
			'tested'        => $version_field( 'tested' ),
			'released'      => isset( $raw['released'] ) && is_string( $raw['released'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $raw['released'] ) ? substr( $raw['released'], 0, 10 ) : '',
			'changelog'     => isset( $raw['changelog'] ) && is_string( $raw['changelog'] ) ? wp_kses_post( $raw['changelog'] ) : '',
			'download_url'  => $url,
			'sha256'        => $raw['sha256'],
			'signature'     => $raw['signature'],
			'size'          => isset( $raw['size'] ) && is_numeric( $raw['size'] ) ? max( 0, (int) $raw['size'] ) : 0,
		);
	}

	/**
	 * Finds a manifest entry by slug.
	 *
	 * @param string $slug  Slug.
	 * @param bool   $force Re-fetch first.
	 * @return array|null
	 */
	public static function find( $slug, $force = false ) {
		$state = self::get( $force );
		foreach ( $state['addons'] as $entry ) {
			if ( $entry['slug'] === $slug ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Finds a manifest entry by plugin basename.
	 *
	 * @param string $plugin Plugin basename, e.g. wpscb-telegram/wpscb-telegram.php.
	 * @return array|null
	 */
	public static function find_by_plugin( $plugin ) {
		$state = self::get();
		foreach ( $state['addons'] as $entry ) {
			if ( $entry['plugin'] === $plugin ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Installed plugin data (Version and Update URI) for a plugin basename.
	 *
	 * @param string $plugin Plugin basename.
	 * @return array|null { version, update_uri, active }
	 */
	public static function installed( $plugin ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file = WP_PLUGIN_DIR . '/' . $plugin;
		if ( validate_file( $plugin ) !== 0 || ! file_exists( $file ) ) {
			return null;
		}
		$plugins = get_plugins();
		$version = isset( $plugins[ $plugin ]['Version'] ) ? (string) $plugins[ $plugin ]['Version'] : '';
		$headers = get_file_data( $file, array( 'UpdateURI' => 'Update URI' ), 'plugin' );
		return array(
			'version'    => $version,
			'update_uri' => isset( $headers['UpdateURI'] ) ? (string) $headers['UpdateURI'] : '',
			'active'     => is_plugin_active( $plugin ) || ( is_multisite() && is_plugin_active_for_network( $plugin ) ),
		);
	}

	/**
	 * Whether the site meets an entry's requirements.
	 *
	 * @param array $entry Manifest entry.
	 * @return true|WP_Error
	 */
	public static function check_requirements( array $entry ) {
		if ( 'addon' === $entry['kind'] && '' !== $entry['requires_core'] ) {
			$core = defined( 'WPSCB_VERSION' ) ? WPSCB_VERSION : '0';
			if ( version_compare( $core, $entry['requires_core'], '<' ) ) {
				return new WP_Error(
					'wpscb_am_requires_core',
					sprintf(
						/* translators: 1: add-on name, 2: required Social Chat Buttons version, 3: installed version. */
						__( '%1$s needs Social Chat Buttons %2$s or later (you have %3$s). Update Social Chat Buttons first.', 'wpscb-addon-manager' ),
						$entry['name'],
						$entry['requires_core'],
						$core
					),
					array( 'status' => 422 )
				);
			}
		}
		if ( '' !== $entry['requires_wp'] && version_compare( get_bloginfo( 'version' ), $entry['requires_wp'], '<' ) ) {
			return new WP_Error(
				'wpscb_am_requires_wp',
				sprintf(
					/* translators: 1: add-on name, 2: required WordPress version. */
					__( '%1$s needs WordPress %2$s or later. Update WordPress first.', 'wpscb-addon-manager' ),
					$entry['name'],
					$entry['requires_wp']
				),
				array( 'status' => 422 )
			);
		}
		if ( '' !== $entry['requires_php'] && version_compare( PHP_VERSION, $entry['requires_php'], '<' ) ) {
			return new WP_Error(
				'wpscb_am_requires_php',
				sprintf(
					/* translators: 1: add-on name, 2: required PHP version, 3: the server's PHP version. */
					__( '%1$s needs PHP %2$s or later (this server runs %3$s). Ask your host to update PHP.', 'wpscb-addon-manager' ),
					$entry['name'],
					$entry['requires_php'],
					PHP_VERSION
				),
				array( 'status' => 422 )
			);
		}
		return true;
	}

	/**
	 * A manifest entry plus the local install state, for the REST catalog.
	 *
	 * @param array $entry Manifest entry.
	 * @return array
	 */
	public static function with_state( array $entry ) {
		$installed = self::installed( $entry['plugin'] );
		$out       = $entry;
		unset( $out['signature'] );
		$out['installed']         = null !== $installed;
		$out['active']            = null !== $installed && $installed['active'];
		$out['installed_version'] = null !== $installed ? $installed['version'] : null;
		$out['update_available']  = null !== $installed && '' !== $installed['version'] && version_compare( $entry['version'], $installed['version'], '>' );
		$out['requirements_met']  = true === self::check_requirements( $entry );
		return $out;
	}

	/**
	 * Filter wpscb_addons_catalog: adds latest_version, update_available and sha256 to core's
	 * entries and appends add-ons from the manifest that core does not know yet.
	 *
	 * @param array $catalog Entries keyed by module key.
	 * @return array
	 */
	public static function filter_catalog( $catalog ) {
		if ( ! is_array( $catalog ) ) {
			$catalog = array();
		}
		$state   = self::get();
		$by_slug = array();
		foreach ( $state['addons'] as $entry ) {
			if ( 'addon' === $entry['kind'] ) {
				$by_slug[ $entry['slug'] ] = $entry;
			}
		}

		$seen = array();
		foreach ( $catalog as $key => $item ) {
			if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
				continue;
			}
			$slug          = (string) $item['slug'];
			$seen[ $slug ] = true;
			if ( ! isset( $by_slug[ $slug ] ) ) {
				$catalog[ $key ]['latest_version']   = null;
				$catalog[ $key ]['update_available'] = false;
				continue;
			}
			$catalog[ $key ] = array_merge( $catalog[ $key ], self::catalog_fields( $by_slug[ $slug ] ) );
		}

		foreach ( $by_slug as $slug => $entry ) {
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$key = '' !== $entry['module'] ? $entry['module'] : $slug;
			if ( isset( $catalog[ $key ] ) ) {
				$key = $slug;
			}
			$catalog[ $key ] = array_merge(
				array(
					'slug'         => $slug,
					'plugin'       => $entry['plugin'],
					'name'         => $entry['name'],
					'description'  => $entry['description'],
					'module'       => '' !== $entry['module'] ? $entry['module'] : null,
					'download_url' => self::base_url() . 'download/' . $slug . '/latest.zip',
					'details_url'  => self::base_url() . 'addons/' . $slug,
				),
				self::catalog_fields( $entry )
			);
		}
		return $catalog;
	}

	/**
	 * Fields the manager adds to a catalog entry.
	 *
	 * @param array $entry Manifest entry.
	 * @return array
	 */
	private static function catalog_fields( array $entry ) {
		$installed = self::installed( $entry['plugin'] );
		return array(
			'latest_version'   => $entry['version'],
			'update_available' => null !== $installed && '' !== $installed['version'] && version_compare( $entry['version'], $installed['version'], '>' ),
			'sha256'           => $entry['sha256'],
		);
	}

	/**
	 * ISO-8601 UTC time or null.
	 *
	 * @param int|null $timestamp Unix time.
	 * @return string|null
	 */
	public static function iso( $timestamp ) {
		return $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp ) : null;
	}
}
