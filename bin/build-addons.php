<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- file name fixed by docs/addons-distribution.md.
/**
 * Builds the Cloudflare-hosted add-ons: zips, SHA-256, Ed25519 signatures and dist/addons/manifest.json.
 *
 * Contract: docs/addons-distribution.md. Run from anywhere:
 *
 *   php bin/build-addons.php                     build every add-on in addons/
 *   php bin/build-addons.php --only=<slug>       build one add-on (other manifest entries are kept)
 *   php bin/build-addons.php --out=<dir>         write to <dir> instead of dist/addons
 *   php bin/build-addons.php --print-public-key  print the base64 public key and exit
 *   php bin/build-addons.php --init-key          create .keys/addons-signing.key when no key exists
 *
 * Signing key: env WPSCB_ADDONS_SIGNING_KEY (base64 of the 64-byte Ed25519 secret key) or the file
 * .keys/addons-signing.key (same format). When neither exists the build stops (exit 1); a new key
 * pair is created only with --init-key.
 *
 * The signing key's public key must equal the WPSCB_AM_PUBLIC_KEY default baked into
 * addons/wpscb-addon-manager/wpscb-addon-manager.php, otherwise every site would reject the packages,
 * so the build stops (exit 1). For local development against a site that overrides the key in
 * wp-config.php, set the environment variable WPSCB_AM_PUBLIC_KEY to that key: the build then
 * compares against it instead, but only with --dev-key. With --init-key a mismatch is reported with instructions instead.
 *
 * This is a developer tool that runs outside WordPress, so its messages are not translatable and
 * it writes to STDOUT/STDERR and the file system directly.
 *
 * @package Social_Chat_Buttons
 */

// phpcs:disable WordPress.WP.AlternativeFunctions --CLI tool outside WordPress: no WP_Filesystem.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keys and signatures are base64 by contract.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- keys are base64 by contract.
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date -- gmdate() is used; date() is not.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Add-on builder.
 */
final class WPSCB_Addons_Builder {

	/** @var bool --dev-key: honour the env WPSCB_AM_PUBLIC_KEY override (local test sites only). */
	private $dev_key = false;

	const SLUG_RE    = '/^[a-z0-9-]{3,64}$/';
	const VERSION_RE = '/^\d+\.\d+\.\d+([-.][0-9A-Za-z.-]+)?$/';
	const MANAGER    = 'wpscb-addon-manager';
	const KEY_ENV    = 'WPSCB_ADDONS_SIGNING_KEY';

	/**
	 * Fixed timestamp for every zip entry so identical sources give identical zips.
	 * SOURCE_DATE_EPOCH overrides it.
	 */
	const ZIP_MTIME = 1767225600; // 2026-01-01T00:00:00Z.

	/**
	 * Repository root.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Output directory (dist/addons).
	 *
	 * @var string
	 */
	private $out;

	/**
	 * Ed25519 secret key (64 bytes).
	 *
	 * @var string
	 */
	private $secret = '';

	/**
	 * Ed25519 public key (32 bytes).
	 *
	 * @var string
	 */
	private $public = '';

	/**
	 * Constructor.
	 *
	 * @param string      $root Repository root.
	 * @param string|null $out  Output directory or null for dist/addons.
	 */
	public function __construct( $root, $out = null ) {
		$this->root = rtrim( str_replace( '\\', '/', $root ), '/' );
		$this->out  = null === $out ? $this->root . '/dist/addons' : rtrim( str_replace( '\\', '/', $out ), '/' );
	}

	/**
	 * Entry point.
	 *
	 * @param string[] $argv Arguments.
	 * @return int Exit code.
	 */
	public function run( array $argv ) {
		$only      = null;
		$print_key = false;
		$init_key  = false;
		foreach ( array_slice( $argv, 1 ) as $arg ) {
			if ( '--print-public-key' === $arg ) {
				$print_key = true;
			} elseif ( '--init-key' === $arg ) {
				$init_key = true;
			} elseif ( '--dev-key' === $arg ) {
				$this->dev_key = true;
			} elseif ( 0 === strpos( $arg, '--only=' ) ) {
				$only = substr( $arg, 7 );
			} elseif ( 0 === strpos( $arg, '--out=' ) ) {
				$this->out = rtrim( str_replace( '\\', '/', substr( $arg, 6 ) ), '/' );
			} elseif ( '--help' === $arg || '-h' === $arg ) {
				$this->help();
				return 0;
			} else {
				$this->err( 'Unknown argument: ' . $arg );
				$this->help();
				return 2;
			}
		}

		foreach ( array( 'sodium_crypto_sign_detached', 'sodium_crypto_sign_keypair' ) as $fn ) {
			if ( ! function_exists( $fn ) ) {
				$this->err( 'The sodium extension is required.' );
				return 1;
			}
		}

		if ( ! $this->load_key( $init_key ) ) {
			return 1;
		}

		if ( $print_key ) {
			echo base64_encode( $this->public ) . PHP_EOL;
			return 0;
		}

		if ( ! $this->check_public_key( $init_key ) ) {
			return 1;
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->err( 'The zip extension (ZipArchive) is required.' );
			return 1;
		}

		if ( null !== $only && ! preg_match( self::SLUG_RE, $only ) ) {
			$this->err( 'Invalid slug for --only: ' . $only );
			return 2;
		}

		$slugs = $this->find_addons( $only );
		if ( empty( $slugs ) ) {
			$this->err( null === $only ? 'No add-ons found in addons/.' : 'Add-on not found: addons/' . $only . '/' . $only . '.php' );
			return 1;
		}

		$entries = array();
		foreach ( $slugs as $slug ) {
			$entry = $this->build_one( $slug );
			if ( null === $entry ) {
				return 1;
			}
			$entries[ $slug ] = $entry;
		}

		$this->write_manifest( $entries, null !== $only );
		$this->summary( $entries );
		return 0;
	}

	/**
	 * Prints usage.
	 */
	private function help() {
		echo 'Usage: php bin/build-addons.php [--only=<slug>] [--out=<dir>] [--print-public-key] [--init-key] [--dev-key]' . PHP_EOL;
	}

	/**
	 * Writes a line to STDERR.
	 *
	 * @param string $message Message.
	 */
	private function err( $message ) {
		fwrite( STDERR, 'build-addons: ' . $message . PHP_EOL );
	}

	/**
	 * Loads the signing key, or creates one when none exists and $init is true.
	 *
	 * @param bool $init Create a new key pair when no key exists (--init-key).
	 * @return bool
	 */
	private function load_key( $init ) {
		$env = getenv( self::KEY_ENV );
		if ( is_string( $env ) && '' !== trim( $env ) ) {
			return $this->set_key( trim( $env ), self::KEY_ENV );
		}

		$dir  = $this->root . '/.keys';
		$file = $dir . '/addons-signing.key';
		if ( is_file( $file ) ) {
			return $this->set_key( trim( (string) file_get_contents( $file ) ), $file );
		}

		if ( ! $init ) {
			$this->err( 'No signing key found: set ' . self::KEY_ENV . ' (base64 Ed25519 secret key) or put the key in ' . $file . '.' );
			$this->err( 'Packages signed with any other key are rejected by every site, so no key was created.' );
			$this->err( 'To start a NEW key pair on purpose, run: php bin/build-addons.php --init-key' );
			return false;
		}

		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) {
			$this->err( 'Cannot create ' . $dir );
			return false;
		}
		$pair         = sodium_crypto_sign_keypair();
		$this->secret = sodium_crypto_sign_secretkey( $pair );
		$this->public = sodium_crypto_sign_publickey( $pair );
		if ( false === file_put_contents( $file, base64_encode( $this->secret ) . "\n" ) ) {
			$this->err( 'Cannot write ' . $file );
			return false;
		}
		chmod( $file, 0600 );
		file_put_contents( $dir . '/addons-signing.pub', base64_encode( $this->public ) . "\n" );
		$this->err( 'Created a new signing key pair in .keys/ (keep addons-signing.key secret and backed up).' );
		$this->err( 'Public key: ' . base64_encode( $this->public ) . ' (bake it into WPSCB_AM_PUBLIC_KEY).' );
		return true;
	}

	/**
	 * Reads the WPSCB_AM_PUBLIC_KEY default baked into the Add-on Manager's main file.
	 *
	 * @return string Base64 key, or '' when it cannot be found.
	 */
	private function baked_public_key() {
		$file = $this->root . '/addons/' . self::MANAGER . '/' . self::MANAGER . '.php';
		if ( ! is_file( $file ) ) {
			return '';
		}
		$code = (string) file_get_contents( $file );
		if ( preg_match( '/define\(\s*[\'"]WPSCB_AM_PUBLIC_KEY[\'"]\s*,\s*[\'"]([A-Za-z0-9+\/=]+)[\'"]\s*\)/', $code, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Makes sure the signing key matches the public key sites verify with: the environment variable
	 * WPSCB_AM_PUBLIC_KEY (local development override) or else the default baked into the manager.
	 *
	 * @param bool $init --init-key was given: report a mismatch with instructions instead of failing.
	 * @return bool
	 */
	private function check_public_key( $init ) {
		$actual   = base64_encode( $this->public );
		$env      = getenv( 'WPSCB_AM_PUBLIC_KEY' );
		$override = is_string( $env ) ? trim( $env ) : '';
		$baked    = $this->baked_public_key();
		$manager  = 'addons/' . self::MANAGER . '/' . self::MANAGER . '.php';

		// The environment override only counts with an explicit --dev-key flag, so a stray variable in
		// a release shell can never produce packages that production sites reject.
		if ( '' !== $override && ! $this->dev_key ) {
			$this->err( 'Note: ignoring env WPSCB_AM_PUBLIC_KEY (pass --dev-key to sign for a local test site).' );
			$override = '';
		}
		if ( '' !== $override ) {
			if ( $override === $actual ) {
				if ( $override !== $baked ) {
					$this->err( 'Note: signing with a development key (env WPSCB_AM_PUBLIC_KEY). Only sites that define WPSCB_AM_PUBLIC_KEY with this key in wp-config.php accept these packages.' );
				}
				return true;
			}
			if ( $init ) {
				$this->err( 'Note: env WPSCB_AM_PUBLIC_KEY (' . $override . ') differs from the signing key (' . $actual . '). Set it, and the test site\'s wp-config.php override, to ' . $actual . '.' );
				return true;
			}
			$this->err( 'The signing key\'s public key ' . $actual . ' does not match env WPSCB_AM_PUBLIC_KEY ' . $override . '.' );
			$this->err( 'Sites using that key would reject every package. Fix the environment variable or the signing key.' );
			return false;
		}

		if ( '' === $baked ) {
			if ( $init ) {
				$this->err( 'Note: no WPSCB_AM_PUBLIC_KEY default found in ' . $manager . '. Add: define( \'WPSCB_AM_PUBLIC_KEY\', \'' . $actual . '\' );' );
				return true;
			}
			$this->err( 'Cannot read the WPSCB_AM_PUBLIC_KEY default from ' . $manager . ', so the signing key cannot be checked.' );
			return false;
		}
		if ( $baked === $actual ) {
			return true;
		}
		if ( $init ) {
			$this->err( 'The signing key\'s public key differs from the WPSCB_AM_PUBLIC_KEY default in ' . $manager . '.' );
			$this->err( 'Every site running the current manager rejects these packages. To ship them:' );
			$this->err( '  1. In ' . $manager . ' replace ' . $baked . ' with ' . $actual );
			$this->err( '  2. Bump the manager\'s version, rebuild, and install the new manager on every site manually' );
			$this->err( '     (the old manager cannot verify an update signed with the new key).' );
			$this->err( 'For a local test site only, set WPSCB_AM_PUBLIC_KEY=' . $actual . ' in the environment and in its wp-config.php instead.' );
			return true;
		}
		$this->err( 'The signing key\'s public key ' . $actual . ' does not match the WPSCB_AM_PUBLIC_KEY default ' . $baked . ' in ' . $manager . '.' );
		$this->err( 'Every site would reject these packages. Use the right signing key (env ' . self::KEY_ENV . ' or .keys/addons-signing.key),' );
		$this->err( 'or, for a local test site with a key override, set the environment variable WPSCB_AM_PUBLIC_KEY to that key.' );
		$this->err( 'To build with this key anyway (key rotation), run with --init-key for instructions.' );
		return false;
	}

	/**
	 * Decodes and validates a base64 secret key.
	 *
	 * @param string $b64    Base64 key.
	 * @param string $source Where it came from (for messages).
	 * @return bool
	 */
	private function set_key( $b64, $source ) {
		$raw = base64_decode( $b64, true );
		if ( false === $raw ) {
			$this->err( 'Signing key from ' . $source . ' is not valid base64.' );
			return false;
		}
		if ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $raw ) ) {
			$this->secret = $raw;
		} elseif ( SODIUM_CRYPTO_SIGN_SEEDBYTES === strlen( $raw ) ) {
			$this->secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_seed_keypair( $raw ) );
		} else {
			$this->err( 'Signing key from ' . $source . ' must be a 64-byte Ed25519 secret key (base64).' );
			return false;
		}
		$this->public = sodium_crypto_sign_publickey_from_secretkey( $this->secret );

		// Sanity check: the key must sign and verify.
		$probe = sodium_crypto_sign_detached( 'probe', $this->secret );
		if ( ! sodium_crypto_sign_verify_detached( $probe, 'probe', $this->public ) ) {
			$this->err( 'Signing key from ' . $source . ' is corrupt.' );
			return false;
		}
		return true;
	}

	/**
	 * Lists add-on slugs: directories addons/<slug>/ with a main file <slug>.php.
	 *
	 * @param string|null $only Limit to this slug.
	 * @return string[]
	 */
	private function find_addons( $only ) {
		$base = $this->root . '/addons';
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$slugs = array();
		foreach ( (array) scandir( $base ) as $name ) {
			if ( '.' === $name[0] || ! is_dir( $base . '/' . $name ) ) {
				continue;
			}
			if ( null !== $only && $only !== $name ) {
				continue;
			}
			if ( ! is_file( $base . '/' . $name . '/' . $name . '.php' ) ) {
				continue;
			}
			if ( ! preg_match( self::SLUG_RE, $name ) ) {
				$this->err( 'Skipping addons/' . $name . ': folder name is not a valid slug.' );
				continue;
			}
			$slugs[] = $name;
		}
		sort( $slugs, SORT_STRING );
		return $slugs;
	}

	/**
	 * Reads WordPress-style file headers (same rules as get_file_data()).
	 *
	 * @param string   $file    File.
	 * @param string[] $headers Map key => header name.
	 * @return array<string,string>
	 */
	private function file_headers( $file, array $headers ) {
		$data = (string) file_get_contents( $file, false, null, 0, 8192 );
		$data = str_replace( "\r", "\n", $data );
		$out  = array();
		foreach ( $headers as $key => $name ) {
			if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $data, $m ) && '' !== trim( $m[1] ) ) {
				$out[ $key ] = trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
			} else {
				$out[ $key ] = '';
			}
		}
		return $out;
	}

	/**
	 * Builds one add-on.
	 *
	 * @param string $slug Slug.
	 * @return array<string,mixed>|null Manifest entry or null on error.
	 */
	private function build_one( $slug ) {
		$src  = $this->root . '/addons/' . $slug;
		$main = $src . '/' . $slug . '.php';
		$h    = $this->file_headers(
			$main,
			array(
				'name'          => 'Plugin Name',
				'description'   => 'Description',
				'version'       => 'Version',
				'requires_wp'   => 'Requires at least',
				'requires_php'  => 'Requires PHP',
				'tested'        => 'Tested up to',
				'requires_core' => 'Requires Core',
				'module'        => 'Module',
			)
		);

		$readme = $src . '/readme.txt';
		if ( is_file( $readme ) ) {
			$rh = $this->file_headers(
				$readme,
				array(
					'requires_wp'  => 'Requires at least',
					'requires_php' => 'Requires PHP',
					'tested'       => 'Tested up to',
				)
			);
			foreach ( $rh as $k => $v ) {
				if ( '' === $h[ $k ] && '' !== $v ) {
					$h[ $k ] = $v;
				}
			}
		}

		if ( '' === $h['name'] ) {
			$this->err( $slug . ': missing "Plugin Name" header.' );
			return null;
		}
		if ( ! preg_match( self::VERSION_RE, $h['version'] ) ) {
			$this->err( $slug . ': missing or invalid "Version" header (' . $h['version'] . ').' );
			return null;
		}

		$version = $h['version'];
		$dir     = $this->out . '/' . $slug;
		$zip     = $dir . '/' . $slug . '-' . $version . '.zip';
		if ( ! $this->prepare_dir( $dir ) ) {
			return null;
		}
		if ( ! $this->zip_dir( $src, $slug, $zip ) ) {
			return null;
		}

		$sha256 = hash_file( 'sha256', $zip );
		$size   = filesize( $zip );
		$msg    = $slug . '|' . $version . '|' . $sha256;
		$sig    = sodium_crypto_sign_detached( $msg, $this->secret );
		if ( ! sodium_crypto_sign_verify_detached( $sig, $msg, $this->public ) ) {
			$this->err( $slug . ': signature self-check failed.' );
			return null;
		}

		$kind = self::MANAGER === $slug ? 'manager' : 'addon';

		return array(
			'slug'          => $slug,
			'kind'          => $kind,
			'module'        => ( 'addon' === $kind && '' !== $h['module'] ) ? $h['module'] : null,
			'plugin'        => $slug . '/' . $slug . '.php',
			'name'          => $h['name'],
			'description'   => $h['description'],
			'version'       => $version,
			'requires_core' => '' !== $h['requires_core'] ? $h['requires_core'] : null,
			'requires_wp'   => '' !== $h['requires_wp'] ? $h['requires_wp'] : null,
			'requires_php'  => '' !== $h['requires_php'] ? $h['requires_php'] : null,
			'tested'        => '' !== $h['tested'] ? $h['tested'] : null,
			'released'      => gmdate( 'Y-m-d' ),
			'changelog'     => is_file( $readme ) ? $this->changelog_html( (string) file_get_contents( $readme ) ) : '',
			'download_url'  => '{{BASE}}download/' . $slug . '/' . $version . '.zip',
			'sha256'        => $sha256,
			'signature'     => base64_encode( $sig ),
			'size'          => $size,
		);
	}

	/**
	 * Creates an empty dist/addons/<slug>/ (older built zips of that slug are removed).
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	private function prepare_dir( $dir ) {
		if ( is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '/*.zip' ) as $old ) {
				unlink( $old );
			}
			return true;
		}
		if ( ! mkdir( $dir, 0755, true ) ) {
			$this->err( 'Cannot create ' . $dir );
			return false;
		}
		return true;
	}

	/**
	 * Lists files to package, relative to $src, sorted.
	 *
	 * @param string $src    Source directory.
	 * @param string $prefix Relative prefix.
	 * @return string[] Relative paths; directories end with "/".
	 */
	private function list_files( $src, $prefix = '' ) {
		$out   = array();
		$names = (array) scandir( $src . ( '' === $prefix ? '' : '/' . rtrim( $prefix, '/' ) ) );
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			if ( '.' === $name[0] ) {
				continue; // ".", "..", dotfiles and dot-directories.
			}
			$rel  = $prefix . $name;
			$full = $src . '/' . $rel;
			if ( is_dir( $full ) ) {
				if ( 'node_modules' === $name || 'tests' === $name ) {
					continue;
				}
				$out[] = $rel . '/';
				$out   = array_merge( $out, $this->list_files( $src, $rel . '/' ) );
			} elseif ( is_file( $full ) ) {
				if ( preg_match( '/\.md$/i', $name ) ) {
					continue;
				}
				$out[] = $rel;
			}
		}
		return $out;
	}

	/**
	 * Zips $src with "<slug>/" as the root folder, deterministically.
	 *
	 * @param string $src  Source directory.
	 * @param string $slug Slug (root folder in the zip).
	 * @param string $zip  Destination file.
	 * @return bool
	 */
	private function zip_dir( $src, $slug, $zip ) {
		$mtime = self::ZIP_MTIME;
		$env   = getenv( 'SOURCE_DATE_EPOCH' );
		if ( is_string( $env ) && ctype_digit( $env ) ) {
			$mtime = (int) $env;
		}

		$za = new ZipArchive();
		if ( true !== $za->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			$this->err( 'Cannot create ' . $zip );
			return false;
		}
		$entries = array_merge( array( '' ), $this->list_files( $src ) );
		foreach ( $entries as $rel ) {
			$name = $slug . '/' . $rel;
			if ( '' === $rel || '/' === substr( $rel, -1 ) ) {
				$za->addEmptyDir( rtrim( $name, '/' ) );
				$name = rtrim( $name, '/' ) . '/';
				$mode = 040755;
			} else {
				$za->addFile( $src . '/' . $rel, $name );
				$za->setCompressionName( $name, ZipArchive::CM_DEFLATE );
				$mode = 0100644;
			}
			if ( method_exists( $za, 'setMtimeName' ) ) {
				$za->setMtimeName( $name, $mtime );
			}
			$za->setExternalAttributesName( $name, ZipArchive::OPSYS_UNIX, $mode << 16 );
		}
		if ( ! $za->close() ) {
			$this->err( 'Cannot write ' . $zip );
			return false;
		}
		return true;
	}

	/**
	 * Converts the "== Changelog ==" section of a readme.txt to minimal HTML.
	 *
	 * "= 1.0.0 =" becomes <h4>, "* item" lines become a <ul>, other lines become <p>.
	 *
	 * @param string $readme Readme contents.
	 * @return string
	 */
	private function changelog_html( $readme ) {
		$readme = str_replace( array( "\r\n", "\r" ), "\n", $readme );
		if ( ! preg_match( '/^==\s*Changelog\s*==\s*$(.*?)(?=^==[^=].*==\s*$|\z)/msi', $readme, $m ) ) {
			return '';
		}
		$html    = '';
		$in_list = false;
		foreach ( explode( "\n", trim( $m[1] ) ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^[*\-+]\s+(.*)$/', $line, $li ) ) {
				if ( ! $in_list ) {
					$html   .= '<ul>';
					$in_list = true;
				}
				$html .= '<li>' . $this->inline( $li[1] ) . '</li>';
				continue;
			}
			if ( $in_list ) {
				$html   .= '</ul>';
				$in_list = false;
			}
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^=\s*(.*?)\s*=$/', $line, $hm ) ) {
				$html .= '<h4>' . $this->inline( $hm[1] ) . '</h4>';
			} else {
				$html .= '<p>' . $this->inline( $line ) . '</p>';
			}
		}
		if ( $in_list ) {
			$html .= '</ul>';
		}
		return $html;
	}

	/**
	 * Escapes a line and turns `code` and **bold** into tags.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function inline( $text ) {
		$text = htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$text = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $text );
		return (string) preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text );
	}

	/**
	 * Writes manifest.json.
	 *
	 * @param array<string,array> $entries Built entries by slug.
	 * @param bool                $merge   Keep other entries from an existing manifest (--only).
	 */
	private function write_manifest( array $entries, $merge ) {
		$file = $this->out . '/manifest.json';
		$all  = array();
		if ( $merge && is_file( $file ) ) {
			$old = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $old ) && isset( $old['addons'] ) && is_array( $old['addons'] ) ) {
				if ( isset( $old['public_key'] ) && base64_encode( $this->public ) !== $old['public_key'] ) {
					$this->err( 'Warning: the existing manifest was signed with another key; its other entries will not verify.' );
				}
				foreach ( $old['addons'] as $e ) {
					if ( is_array( $e ) && isset( $e['slug'] ) && is_string( $e['slug'] ) ) {
						$all[ $e['slug'] ] = $e;
					}
				}
			}
		}
		foreach ( $entries as $slug => $e ) {
			$all[ $slug ] = $e;
		}
		ksort( $all, SORT_STRING );

		$manifest = array(
			'schema'     => 1,
			'generated'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'public_key' => base64_encode( $this->public ),
			'addons'     => array_values( $all ),
		);
		if ( ! is_dir( $this->out ) ) {
			mkdir( $this->out, 0755, true );
		}
		file_put_contents( $file, json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	}

	/**
	 * Prints the summary table.
	 *
	 * @param array<string,array> $entries Built entries.
	 */
	private function summary( array $entries ) {
		$rows = array( array( 'slug', 'kind', 'version', 'size', 'sha256' ) );
		foreach ( $entries as $e ) {
			$rows[] = array( $e['slug'], $e['kind'], $e['version'], (string) $e['size'], substr( $e['sha256'], 0, 16 ) . '...' );
		}
		$widths = array();
		foreach ( $rows as $row ) {
			foreach ( $row as $i => $cell ) {
				$widths[ $i ] = max( isset( $widths[ $i ] ) ? $widths[ $i ] : 0, strlen( $cell ) );
			}
		}
		echo PHP_EOL;
		foreach ( $rows as $n => $row ) {
			$cells = array();
			foreach ( $row as $i => $cell ) {
				$cells[] = str_pad( $cell, $widths[ $i ] );
			}
			echo '  ' . implode( '  ', $cells ) . PHP_EOL;
			if ( 0 === $n ) {
				echo '  ' . implode( '  ', array_map( array( $this, 'dashes' ), $widths ) ) . PHP_EOL;
			}
		}
		echo PHP_EOL . 'Manifest:   ' . $this->out . '/manifest.json' . PHP_EOL;
		echo 'Public key: ' . base64_encode( $this->public ) . PHP_EOL;
	}

	/**
	 * Returns a row of dashes.
	 *
	 * @param int $width Width.
	 * @return string
	 */
	public function dashes( $width ) {
		return str_repeat( '-', $width );
	}
}

$wpscb_builder = new WPSCB_Addons_Builder( dirname( __DIR__ ) );
exit( $wpscb_builder->run( $argv ) );
