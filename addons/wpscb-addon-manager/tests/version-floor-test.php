<?php
/**
 * CLI self-test for the per-slug version floor (rollback protection).
 * Run: php addons/wpscb-addon-manager/tests/version-floor-test.php
 *
 * Needs no WordPress: the WordPress functions the registry, installer and updates classes use are
 * stubbed below with in-memory options, transients, plugins and HTTP responses.
 *
 * @package WPSCB_Addon_Manager
 */

// phpcs:disable -- Standalone CLI test with WordPress stubs.

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'MB_IN_BYTES', 1048576 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'WPSCB_AM_VERSION', 'test' );
define( 'WPSCB_AM_DEFAULT_ADDONS_URL', 'https://addons.example.test/v1/' );
define( 'WPSCB_ADDONS_URL', WPSCB_AM_DEFAULT_ADDONS_URL );
define( 'WPSCB_VERSION', '2.0.0' );

$wpscb_test_plugin_dir = sys_get_temp_dir() . '/wpscb-am-floor-' . getmypid();
define( 'WP_PLUGIN_DIR', $wpscb_test_plugin_dir );

/* ---------- Stubs ---------- */

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function add_data( $data ) {
		$this->data = $data;
	}
}

$GLOBALS['wpscb_test'] = array(
	'options'    => array(),
	'transients' => array(),
	'plugins'    => array(),
	'body'       => '',
	'http_calls' => 0,
);

function __( $text, $domain = 'default' ) {
	return $text;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function get_site_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['wpscb_test']['options'] ) ? $GLOBALS['wpscb_test']['options'][ $name ] : $default;
}
function update_site_option( $name, $value ) {
	$GLOBALS['wpscb_test']['options'][ $name ] = $value;
	return true;
}
function delete_site_option( $name ) {
	unset( $GLOBALS['wpscb_test']['options'][ $name ] );
	return true;
}
function get_site_transient( $name ) {
	return isset( $GLOBALS['wpscb_test']['transients'][ $name ] ) ? $GLOBALS['wpscb_test']['transients'][ $name ] : false;
}
function set_site_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['wpscb_test']['transients'][ $name ] = $value;
	return true;
}
function delete_site_transient( $name ) {
	unset( $GLOBALS['wpscb_test']['transients'][ $name ] );
	return true;
}
function apply_filters( $hook, $value ) {
	return $value;
}
function esc_url_raw( $url, $protocols = null ) {
	return (string) $url;
}
function trailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' ) . '/';
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function get_bloginfo( $what ) {
	return '6.8';
}
function sanitize_text_field( $text ) {
	return trim( (string) $text );
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function wp_kses_post( $html ) {
	return (string) $html;
}
function wp_safe_remote_get( $url, $args = array() ) {
	++$GLOBALS['wpscb_test']['http_calls'];
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => $GLOBALS['wpscb_test']['body'],
	);
}
function wp_remote_get( $url, $args = array() ) {
	return wp_safe_remote_get( $url, $args );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function get_plugins() {
	$out = array();
	foreach ( $GLOBALS['wpscb_test']['plugins'] as $plugin => $version ) {
		$out[ $plugin ] = array( 'Version' => $version );
	}
	return $out;
}
function validate_file( $file ) {
	return false !== strpos( $file, '..' ) ? 1 : 0;
}
function get_file_data( $file, $headers, $context = '' ) {
	return array( 'UpdateURI' => WPSCB_AM_DEFAULT_ADDONS_URL );
}
function is_plugin_active( $plugin ) {
	return true;
}
function is_multisite() {
	return false;
}
function wp_tempnam( $name = '' ) {
	// Returning false makes download_verified() stop with wpscb_am_no_temp, which proves every
	// check before the download passed.
	return false;
}

require dirname( __DIR__ ) . '/includes/class-wpscb-am-verifier.php';
require dirname( __DIR__ ) . '/includes/class-wpscb-am-registry.php';
require dirname( __DIR__ ) . '/includes/class-wpscb-am-installer.php';
require dirname( __DIR__ ) . '/includes/class-wpscb-am-updates.php';

/* ---------- Helpers ---------- */

$failures = 0;
$count    = 0;

function wpscb_am_check( $name, $got, $expected ) {
	global $failures, $count;
	++$count;
	if ( $got instanceof WP_Error ) {
		$got = $got->get_error_code();
	}
	if ( $got === $expected ) {
		echo "ok   - $name\n";
		return;
	}
	++$failures;
	echo "FAIL - $name: expected " . var_export( $expected, true ) . ', got ' . var_export( $got, true ) . "\n";
}

function wpscb_am_entry( $slug, $version ) {
	return array(
		'slug'          => $slug,
		'kind'          => 'addon',
		'module'        => '',
		'plugin'        => $slug . '/' . $slug . '.php',
		'name'          => $slug,
		'version'       => $version,
		'download_url'  => '{{BASE}}download/' . $slug . '/' . $version . '.zip',
		'sha256'        => str_repeat( 'a', 64 ),
		'signature'     => base64_encode( str_repeat( 'x', 64 ) ),
		'requires_core' => '2.0.0',
	);
}

function wpscb_am_serve( array $entries ) {
	$GLOBALS['wpscb_test']['body'] = json_encode(
		array(
			'schema' => 1,
			'addons' => $entries,
		)
	);
}

function wpscb_am_versions( array $state ) {
	$out = array();
	foreach ( $state['addons'] as $e ) {
		$out[] = $e['slug'] . '@' . $e['version'];
	}
	return implode( ',', $out );
}

function wpscb_am_install_plugin( $slug, $version ) {
	$dir = WP_PLUGIN_DIR . '/' . $slug;
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0777, true );
	}
	file_put_contents( $dir . '/' . $slug . '.php', "<?php\n" );
	$GLOBALS['wpscb_test']['plugins'][ $slug . '/' . $slug . '.php' ] = $version;
}

/* ---------- Pure floor logic ---------- */

$tg  = 'wpscb-telegram';
$oth = 'wpscb-other';
$res = WPSCB_AM_Registry::apply_floor(
	array(
		WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.0.0' ) ),
		WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $oth, '2.0.0' ) ),
	),
	array( $tg => '1.1.0' )
);
wpscb_am_check( 'apply_floor drops an entry below the floor', wpscb_am_versions( $res ), $oth . '@2.0.0' );
wpscb_am_check( 'apply_floor reports the dropped entry', $res['dropped'][0]['slug'] . '@' . $res['dropped'][0]['version'] . '<' . $res['dropped'][0]['floor'], $tg . '@1.0.0<1.1.0' );
wpscb_am_check( 'apply_floor keeps the floor of a dropped slug', $res['floor'][ $tg ], '1.1.0' );
wpscb_am_check( 'apply_floor records a new slug', $res['floor'][ $oth ], '2.0.0' );

$res = WPSCB_AM_Registry::apply_floor( array( WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.1.0' ) ) ), array( $tg => '1.1.0' ) );
wpscb_am_check( 'apply_floor keeps an entry equal to the floor', wpscb_am_versions( $res ), $tg . '@1.1.0' );
$res = WPSCB_AM_Registry::apply_floor( array( WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.10.0' ) ) ), array( $tg => '1.9.0' ) );
wpscb_am_check( 'apply_floor compares versions numerically and raises the floor', $res['floor'][ $tg ], '1.10.0' );

wpscb_am_check(
	'sanitize_floor drops invalid slugs and versions',
	WPSCB_AM_Registry::sanitize_floor( array( $tg => '1.0.0', 'Bad Slug' => '1.0.0', $oth => 'x', 5 => '1.0.0', 'wpscb-arr' => array() ) ),
	array( $tg => '1.0.0' )
);
wpscb_am_check( 'sanitize_floor of a non-array', WPSCB_AM_Registry::sanitize_floor( 'junk' ), array() );

/* ---------- Registry: floor recorded on accepted manifests ---------- */

wpscb_am_serve( array( wpscb_am_entry( $tg, '1.1.0' ) ) );
$state = WPSCB_AM_Registry::get( true );
wpscb_am_check( 'first manifest accepted', wpscb_am_versions( $state ), $tg . '@1.1.0' );
wpscb_am_check( 'first manifest has no error', $state['error'], null );
wpscb_am_check( 'floor recorded in the site option', get_site_option( WPSCB_AM_Registry::FLOOR_OPTION ), array( $tg => '1.1.0' ) );

// Rollback attempt: the registry now lists an old, validly signed release.
wpscb_am_serve( array( wpscb_am_entry( $tg, '1.0.0' ), wpscb_am_entry( $oth, '1.0.0' ) ) );
$state = WPSCB_AM_Registry::get( true );
wpscb_am_check( 'old release dropped from the manifest', wpscb_am_versions( $state ), $oth . '@1.0.0' );
wpscb_am_check( 'error explains the dropped entry', is_string( $state['error'] ) && false !== strpos( $state['error'], $tg . ' 1.0.0' ) && false !== strpos( $state['error'], '1.1.0' ), true );
wpscb_am_check( 'floor not lowered', WPSCB_AM_Registry::floor_for( $tg ), '1.1.0' );
wpscb_am_check( 'other slug recorded', WPSCB_AM_Registry::floor_for( $oth ), '1.0.0' );
wpscb_am_check( 'find() does not return the old release', WPSCB_AM_Registry::find( $tg ), null );
wpscb_am_check( 'is_below_floor', WPSCB_AM_Registry::is_below_floor( $tg, '1.0.9' ), true );
wpscb_am_check( 'is_below_floor equal version', WPSCB_AM_Registry::is_below_floor( $tg, '1.1.0' ), false );
wpscb_am_check( 'is_below_floor unknown slug', WPSCB_AM_Registry::is_below_floor( 'wpscb-unknown', '0.0.1' ), false );

// Newer release raises the floor.
wpscb_am_serve( array( wpscb_am_entry( $tg, '1.2.0' ) ) );
$state = WPSCB_AM_Registry::get( true );
wpscb_am_check( 'newer release accepted', wpscb_am_versions( $state ), $tg . '@1.2.0' );
wpscb_am_check( 'floor raised', WPSCB_AM_Registry::floor_for( $tg ), '1.2.0' );

// A cached copy with an old entry (stored before the floor rose) is filtered on read.
$cached           = $state;
$cached['addons'] = array( WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.1.0' ) ) );
set_site_transient( WPSCB_AM_Registry::TRANSIENT, $cached );
$calls = $GLOBALS['wpscb_test']['http_calls'];
WPSCB_AM_Registry::flush();
set_site_transient( WPSCB_AM_Registry::TRANSIENT, $cached );
wpscb_am_check( 'cached old entry filtered by the floor', wpscb_am_versions( WPSCB_AM_Registry::get() ), '' );
wpscb_am_check( 'cached copy used without a request', $GLOBALS['wpscb_test']['http_calls'], $calls );

// The last-good fallback is filtered too.
$GLOBALS['wpscb_test']['options'][ WPSCB_AM_Registry::LAST_GOOD_OPTION ]['addons'] = $cached['addons'];
WPSCB_AM_Registry::flush();
$GLOBALS['wpscb_test']['body'] = 'not json';
$state = WPSCB_AM_Registry::get( true );
wpscb_am_check( 'last-good fallback filtered by the floor', wpscb_am_versions( $state ), '' );

/* ---------- Installer and update download: below floor / below installed ---------- */

$floor_entry = WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.1.0' ) );
wpscb_am_check( 'installer refuses a version below the floor (fresh install)', WPSCB_AM_Installer::floor_error( $floor_entry ), 'wpscb_am_below_floor' );
wpscb_am_check( 'installer accepts the floor version', WPSCB_AM_Installer::floor_error( WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $tg, '1.2.0' ) ) ), true );

wpscb_am_install_plugin( $oth, '1.5.0' );
wpscb_am_check( 'installer refuses a version below the installed one', WPSCB_AM_Installer::floor_error( WPSCB_AM_Registry::validate_entry( wpscb_am_entry( $oth, '1.0.0' ) ) ), 'wpscb_am_downgrade' );

// upgrader_pre_download: serve a manifest, then raise the floor / install a newer copy.
WPSCB_AM_Registry::flush();
delete_site_option( WPSCB_AM_Registry::FLOOR_OPTION );
wpscb_am_serve( array( wpscb_am_entry( $tg, '1.2.0' ), wpscb_am_entry( $oth, '1.0.0' ) ) );
WPSCB_AM_Registry::get( true );
$tg_pkg  = WPSCB_AM_DEFAULT_ADDONS_URL . 'download/' . $tg . '/1.2.0.zip';
$oth_pkg = WPSCB_AM_DEFAULT_ADDONS_URL . 'download/' . $oth . '/1.0.0.zip';

wpscb_am_check( 'pre_download passes a good package to verification (no hook_extra)', WPSCB_AM_Updates::filter_pre_download( false, $tg_pkg, null, array() ), 'wpscb_am_no_temp' );
wpscb_am_check( 'pre_download refuses below the installed version without hook_extra plugin', WPSCB_AM_Updates::filter_pre_download( false, $oth_pkg, null, array() ), 'wpscb_am_downgrade' );
wpscb_am_check( 'pre_download refuses below the installed version with hook_extra plugin', WPSCB_AM_Updates::filter_pre_download( false, $oth_pkg, null, array( 'plugin' => $oth . '/' . $oth . '.php' ) ), 'wpscb_am_downgrade' );
wpscb_am_check( 'pre_download refuses a package of another plugin', WPSCB_AM_Updates::filter_pre_download( false, $tg_pkg, null, array( 'plugin' => $oth . '/' . $oth . '.php' ) ), 'wpscb_am_package_mismatch' );

// The floor rises (another request accepted 1.3.0) while this request still holds 1.2.0.
update_site_option( WPSCB_AM_Registry::FLOOR_OPTION, array( $tg => '1.3.0' ) );
wpscb_am_check( 'pre_download refuses below the floor without hook_extra plugin', WPSCB_AM_Updates::filter_pre_download( false, $tg_pkg, null, array() ), 'wpscb_am_below_floor' );
wpscb_am_check( 'pre_download refuses below the floor with hook_extra plugin', WPSCB_AM_Updates::filter_pre_download( false, $tg_pkg, null, array( 'plugin' => $tg . '/' . $tg . '.php' ) ), 'wpscb_am_below_floor' );
wpscb_am_check( 'pre_download ignores foreign URLs', WPSCB_AM_Updates::filter_pre_download( false, 'https://downloads.wordpress.org/x.zip', null, array() ), false );

/* ---------- Clean up ---------- */

foreach ( array_keys( $GLOBALS['wpscb_test']['plugins'] ) as $plugin ) {
	@unlink( WP_PLUGIN_DIR . '/' . $plugin );
	@rmdir( dirname( WP_PLUGIN_DIR . '/' . $plugin ) );
}
@rmdir( WP_PLUGIN_DIR );

echo "\n" . ( $count - $failures ) . "/$count passed\n";
exit( $failures > 0 ? 1 : 0 );
