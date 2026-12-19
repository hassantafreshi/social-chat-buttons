<?php
/**
 * REST routes (namespace wpscb-am/v1). Cookie authentication: wp.apiFetch sends the
 * X-WP-Nonce header; without a valid nonce the request runs as a logged-out user and the
 * capability checks fail.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST controller.
 */
class WPSCB_AM_Rest {

	const NS = 'wpscb-am/v1';

	/**
	 * Hooks the routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function register_routes() {
		$slug_arg = array(
			'slug' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => array( __CLASS__, 'validate_slug' ),
			),
		);

		register_rest_route(
			self::NS,
			'/catalog',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_catalog' ),
				'permission_callback' => array( __CLASS__, 'can_view' ),
			)
		);
		register_rest_route(
			self::NS,
			'/refresh',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'refresh' ),
				'permission_callback' => array( __CLASS__, 'can_view' ),
			)
		);
		register_rest_route(
			self::NS,
			'/install',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'install' ),
				'permission_callback' => array( __CLASS__, 'can_install' ),
				'args'                => $slug_arg,
			)
		);
		register_rest_route(
			self::NS,
			'/update',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'update' ),
				'permission_callback' => array( __CLASS__, 'can_update' ),
				'args'                => $slug_arg,
			)
		);
	}

	/**
	 * Validates the slug argument.
	 *
	 * @param mixed $value Value.
	 * @return true|WP_Error
	 */
	public static function validate_slug( $value ) {
		if ( is_string( $value ) && 1 === preg_match( WPSCB_AM_Registry::SLUG_RE, $value ) ) {
			return true;
		}
		return new WP_Error( 'wpscb_am_invalid_slug', __( 'Invalid add-on name.', 'wpscb-addon-manager' ), array( 'status' => 400 ) );
	}

	/**
	 * Permission error with the right status (401 when logged out, 403 otherwise).
	 *
	 * @return WP_Error
	 */
	private static function forbidden() {
		return new WP_Error(
			'wpscb_am_forbidden',
			__( 'Sorry, you are not allowed to manage add-ons on this site.', 'wpscb-addon-manager' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Catalog and refresh: users who may install or update plugins.
	 *
	 * @return true|WP_Error
	 */
	public static function can_view() {
		return current_user_can( 'install_plugins' ) || current_user_can( 'update_plugins' ) ? true : self::forbidden();
	}

	/**
	 * Install: install_plugins.
	 *
	 * @return true|WP_Error
	 */
	public static function can_install() {
		return current_user_can( 'install_plugins' ) ? true : self::forbidden();
	}

	/**
	 * Update: update_plugins.
	 *
	 * @return true|WP_Error
	 */
	public static function can_update() {
		return current_user_can( 'update_plugins' ) ? true : self::forbidden();
	}

	/**
	 * The catalog payload.
	 *
	 * @param bool $force Re-fetch the manifest.
	 * @return array
	 */
	public static function catalog_payload( $force = false ) {
		$state  = WPSCB_AM_Registry::get( $force );
		$addons = array();
		foreach ( $state['addons'] as $entry ) {
			$addons[] = WPSCB_AM_Registry::with_state( $entry );
		}
		return array(
			'addons'       => $addons,
			'fetched_at'   => WPSCB_AM_Registry::iso( isset( $state['fetched_at'] ) ? $state['fetched_at'] : null ),
			'error'        => isset( $state['error'] ) && is_string( $state['error'] ) ? $state['error'] : null,
			'generated'    => isset( $state['generated'] ) ? $state['generated'] : null,
			'registry_url' => WPSCB_AM_Registry::base_url(),
			'can_install'  => current_user_can( 'install_plugins' ) && wp_is_file_mod_allowed( 'wpscb_addon_manager' ),
			'can_update'   => current_user_can( 'update_plugins' ) && wp_is_file_mod_allowed( 'wpscb_addon_manager' ),
			'fs_direct'    => WPSCB_AM_Installer::filesystem_is_direct(),
		);
	}

	/**
	 * GET /catalog.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_catalog() {
		return rest_ensure_response( self::catalog_payload() );
	}

	/**
	 * POST /refresh.
	 *
	 * @return WP_REST_Response
	 */
	public static function refresh() {
		WPSCB_AM_Registry::flush();
		wp_clean_plugins_cache( false );
		return rest_ensure_response( self::catalog_payload( true ) );
	}

	/**
	 * POST /install { slug }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function install( WP_REST_Request $request ) {
		return self::respond( WPSCB_AM_Installer::install( (string) $request->get_param( 'slug' ) ) );
	}

	/**
	 * POST /update { slug }.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update( WP_REST_Request $request ) {
		return self::respond( WPSCB_AM_Installer::update( (string) $request->get_param( 'slug' ) ) );
	}

	/**
	 * Makes sure every error carries an HTTP status.
	 *
	 * @param array|WP_Error $result Installer result.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				$result->add_data( array( 'status' => 500 ) );
			}
			return $result;
		}
		return rest_ensure_response( $result );
	}
}
