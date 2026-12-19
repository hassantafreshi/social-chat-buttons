<?php
/**
 * Admin integration: the "Add-on Manager" tab script on core's Add-ons screen and the
 * "Check for add-on updates" plugin row action.
 *
 * @package WPSCB_Addon_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin hooks.
 */
class WPSCB_AM_Admin {

	/** admin-post action of the row link. */
	const CHECK_ACTION = 'wpscb_am_check_updates';

	/** Query flag shown after the check. */
	const CHECKED_FLAG = 'wpscb_am_checked';

	/**
	 * Hooks everything.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 5 );
		add_filter( 'plugin_action_links_' . plugin_basename( WPSCB_AM_FILE ), array( __CLASS__, 'row_actions' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( WPSCB_AM_FILE ), array( __CLASS__, 'row_actions' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'checked_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'checked_notice' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );
	}

	/**
	 * Enqueues the "Add-on Manager" tab on core's Add-ons screen. Priority 5 so it registers
	 * itself in window.WPSCB_CHAT_ADMIN_TABS before core's admin-chat.js starts.
	 */
	public static function enqueue() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which screen we are on.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'wpscb_addons' !== $page || ( ! current_user_can( 'install_plugins' ) && ! current_user_can( 'update_plugins' ) ) ) {
			return;
		}
		$js  = WPSCB_AM_DIR . 'assets/admin-manager.js';
		$css = WPSCB_AM_DIR . 'assets/admin-manager.css';
		wp_enqueue_style(
			'wpscb-am-admin',
			WPSCB_AM_URL . 'assets/admin-manager.css',
			array(),
			WPSCB_AM_VERSION . ( file_exists( $css ) ? '.' . filemtime( $css ) : '' )
		);
		wp_enqueue_script(
			'wpscb-am-admin',
			WPSCB_AM_URL . 'assets/admin-manager.js',
			array( 'wp-i18n', 'wp-api-fetch' ),
			WPSCB_AM_VERSION . ( file_exists( $js ) ? '.' . filemtime( $js ) : '' ),
			false
		);
		wp_set_script_translations( 'wpscb-am-admin', 'wpscb-addon-manager', WPSCB_AM_DIR . 'languages' );
		wp_localize_script(
			'wpscb-am-admin',
			'WPSCB_AM',
			array(
				'restPath'    => '/' . WPSCB_AM_Rest::NS . '/',
				'registryUrl' => WPSCB_AM_Registry::base_url(),
				'canInstall'  => current_user_can( 'install_plugins' ),
				'canUpdate'   => current_user_can( 'update_plugins' ),
				'pluginsUrl'  => self_admin_url( 'plugins.php' ),
				'isRtl'       => is_rtl(),
			)
		);
	}

	/**
	 * Admin URL of the "Check for add-on updates" action.
	 *
	 * @return string
	 */
	public static function check_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::CHECK_ACTION ), self::CHECK_ACTION );
	}

	/**
	 * Adds "Check for add-on updates" to the manager's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function row_actions( $links ) {
		if ( ! is_array( $links ) ) {
			$links = array();
		}
		if ( current_user_can( 'update_plugins' ) ) {
			$links['wpscb_am_check'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::check_url() ),
				esc_html__( 'Check for add-on updates', 'wpscb-addon-manager' )
			);
		}
		return $links;
	}

	/**
	 * admin-post handler: clears the manifest cache and WordPress' plugin update cache, runs a
	 * fresh check and redirects back.
	 */
	public static function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to update plugins on this site.', 'wpscb-addon-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CHECK_ACTION );

		WPSCB_AM_Registry::flush();
		delete_site_transient( 'update_plugins' );
		wp_clean_plugins_cache( false );
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . WPINC . '/update.php';
		}
		wp_update_plugins();

		$state  = WPSCB_AM_Registry::get();
		$result = empty( $state['error'] ) ? 'ok' : 'error';
		$back   = wp_get_referer();
		if ( ! $back ) {
			$back = self_admin_url( 'plugins.php' );
		}
		wp_safe_redirect( add_query_arg( self::CHECKED_FLAG, $result, $back ) );
		exit;
	}

	/**
	 * Notice after "Check for add-on updates".
	 */
	public static function checked_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag.
		$flag = isset( $_GET[ self::CHECKED_FLAG ] ) ? sanitize_key( wp_unslash( $_GET[ self::CHECKED_FLAG ] ) ) : '';
		if ( '' === $flag || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		if ( 'ok' === $flag ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Checked the add-on registry. Available add-on updates are listed on this screen.', 'wpscb-addon-manager' ) . '</p></div>';
			return;
		}
		$state = WPSCB_AM_Registry::get();
		$error = ! empty( $state['error'] ) ? $state['error'] : __( 'The add-on registry could not be reached.', 'wpscb-addon-manager' );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
	}

	/**
	 * Removes the notice flag from the address bar.
	 *
	 * @param array $args Removable query args.
	 * @return array
	 */
	public static function removable_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			$args = array();
		}
		$args[] = self::CHECKED_FLAG;
		return $args;
	}
}
