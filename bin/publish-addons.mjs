#!/usr/bin/env node
// Uploads dist/addons/** (built by bin/build-addons.php) to the R2 bucket of the add-on registry.
// Contract: docs/addons-distribution.md. No dependencies besides the wrangler installed in
// cloudflare/addons-registry (npm --prefix cloudflare/addons-registry install).
//
//   node bin/publish-addons.mjs --local     upload to the local R2 simulator used by `npm run dev`
//   node bin/publish-addons.mjs --remote    upload to the real bucket of the logged-in account
//
// Options:
//   --dry-run              print the wrangler commands, upload nothing
//   --manifest=<file>      upload this manifest instead of dist/addons/manifest.json (rollback)
//   --manifest-only        upload only the manifest, no zips (rollback)
//   --dist=<dir>           read from <dir> instead of dist/addons (matches build-addons --out)
//   --persist-to=<dir>     local R2 state directory (default .wrangler/state; only with --local)
//
// Zips are uploaded first and the manifest last, so the live manifest never points at a zip that
// is not there yet. With --remote, the current live manifest is saved to
// dist/addons/backups/manifest-<timestamp>.json before it is replaced.
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const BUCKET = 'wpscb-addons';
const SLUG_RE = /^[a-z0-9-]{3,64}$/;
const VERSION_RE = /^\d+\.\d+\.\d+([-.][0-9A-Za-z.-]+)?$/;

const ROOT = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const REGISTRY = join( ROOT, 'cloudflare', 'addons-registry' );
let DIST = join( ROOT, 'dist', 'addons' );
let PERSIST = join( ROOT, '.wrangler', 'state' );
const WRANGLER = join( REGISTRY, 'node_modules', 'wrangler', 'bin', 'wrangler.js' );

function help() {
	console.log( `Usage: node bin/publish-addons.mjs (--local | --remote) [--dry-run] [--manifest=<file>] [--manifest-only]

  --local           upload to the local R2 state in .wrangler/state (used by "npm run dev")
  --remote          upload to the real "${ BUCKET }" bucket of the Cloudflare account you are logged in to
  --dry-run         print the commands only
  --manifest=FILE   upload FILE as manifest.json (e.g. a backup, to roll back)
  --manifest-only   upload only the manifest
  --dist=DIR        read zips and manifest from DIR instead of dist/addons
  --persist-to=DIR  local R2 state directory (default .wrangler/state, with --local only)

One of --local or --remote is required.` );
}

function fail( message, code = 1 ) {
	console.error( 'publish-addons: ' + message );
	process.exit( code );
}

function parseArgs( argv ) {
	const opts = { local: false, remote: false, dryRun: false, manifest: null, manifestOnly: false };
	for ( const arg of argv ) {
		if ( '--local' === arg ) {
			opts.local = true;
		} else if ( '--remote' === arg ) {
			opts.remote = true;
		} else if ( '--dry-run' === arg ) {
			opts.dryRun = true;
		} else if ( '--manifest-only' === arg ) {
			opts.manifestOnly = true;
		} else if ( arg.startsWith( '--dist=' ) ) {
			DIST = resolve( process.cwd(), arg.slice( 7 ) );
		} else if ( arg.startsWith( '--persist-to=' ) ) {
			PERSIST = resolve( process.cwd(), arg.slice( 13 ) );
		} else if ( arg.startsWith( '--manifest=' ) ) {
			opts.manifest = resolve( process.cwd(), arg.slice( 11 ) );
		} else if ( '--help' === arg || '-h' === arg ) {
			help();
			process.exit( 0 );
		} else {
			console.error( 'publish-addons: unknown argument ' + arg );
			help();
			process.exit( 2 );
		}
	}
	if ( opts.local === opts.remote ) {
		help();
		process.exit( 2 );
	}
	return opts;
}

function sha256File( file ) {
	return createHash( 'sha256' ).update( readFileSync( file ) ).digest( 'hex' );
}

function listZips() {
	const out = [];
	if ( ! existsSync( DIST ) ) {
		return out;
	}
	for ( const slug of readdirSync( DIST ).sort() ) {
		const dir = join( DIST, slug );
		if ( ! SLUG_RE.test( slug ) || ! statSync( dir ).isDirectory() ) {
			continue;
		}
		for ( const name of readdirSync( dir ).sort() ) {
			const prefix = slug + '-';
			if ( ! name.startsWith( prefix ) || ! name.endsWith( '.zip' ) ) {
				continue;
			}
			const version = name.slice( prefix.length, -4 );
			if ( ! VERSION_RE.test( version ) ) {
				continue;
			}
			out.push( { slug, version, file: join( dir, name ), key: `addons/${ slug }/${ name }` } );
		}
	}
	return out;
}

function readManifest( file ) {
	if ( ! existsSync( file ) ) {
		fail( `${ relative( ROOT, file ) } not found. Run: php bin/build-addons.php` );
	}
	let data;
	try {
		data = JSON.parse( readFileSync( file, 'utf8' ) );
	} catch ( e ) {
		fail( `${ file } is not valid JSON: ${ e.message }` );
	}
	if ( ! data || 1 !== data.schema || ! Array.isArray( data.addons ) ) {
		fail( `${ file } is not a schema 1 manifest.` );
	}
	return data;
}

function wrangler( args, opts, { allowFail = false } = {} ) {
	const full = [ ...args ];
	if ( opts.local ) {
		full.push( '--local', '--persist-to', PERSIST );
	} else {
		full.push( '--remote' );
	}
	console.log( '> wrangler ' + full.map( ( a ) => ( /\s/.test( a ) ? JSON.stringify( a ) : a ) ).join( ' ' ) );
	if ( opts.dryRun ) {
		return true;
	}
	// Run wrangler's JS entry with this node: no shell, no quoting issues on Windows.
	const res = spawnSync( process.execPath, [ WRANGLER, ...full ], { cwd: REGISTRY, stdio: 'inherit' } );
	if ( 0 !== res.status ) {
		if ( allowFail ) {
			return false;
		}
		fail( 'wrangler failed (exit ' + res.status + ').' );
	}
	return true;
}

function main() {
	const opts = parseArgs( process.argv.slice( 2 ) );

	if ( ! existsSync( WRANGLER ) && ! opts.dryRun ) {
		fail( 'wrangler is not installed. Run: npm --prefix cloudflare/addons-registry install' );
	}

	const manifestFile = opts.manifest || join( DIST, 'manifest.json' );
	const manifest = readManifest( manifestFile );
	const zips = opts.manifestOnly ? [] : listZips();

	// Every manifest entry must point at a zip that is uploaded now (or, for --manifest-only /
	// --manifest, that is already in the bucket) and whose hash and size match.
	const byKey = new Map( zips.map( ( z ) => [ z.key, z ] ) );
	for ( const entry of manifest.addons ) {
		if ( ! entry || ! SLUG_RE.test( entry.slug ) || ! VERSION_RE.test( entry.version ) ) {
			fail( 'Invalid manifest entry: ' + JSON.stringify( entry ) );
		}
		const expectedUrl = `{{BASE}}download/${ entry.slug }/${ entry.version }.zip`;
		if ( entry.download_url !== expectedUrl ) {
			console.warn( `publish-addons: warning: ${ entry.slug } download_url is not ${ expectedUrl }` );
		}
		const key = `addons/${ entry.slug }/${ entry.slug }-${ entry.version }.zip`;
		const zip = byKey.get( key );
		if ( ! zip ) {
			if ( opts.manifestOnly || opts.manifest ) {
				console.warn( `publish-addons: note: ${ key } is not uploaded now; it must already be in the bucket.` );
				continue;
			}
			fail( `${ key } is listed in the manifest but missing from dist/. Rebuild with php bin/build-addons.php` );
		}
		const sha = sha256File( zip.file );
		if ( sha !== entry.sha256 || statSync( zip.file ).size !== entry.size ) {
			fail( `${ key } does not match the manifest (sha256/size). Rebuild with php bin/build-addons.php` );
		}
	}

	console.log( `Publishing to ${ opts.local ? 'LOCAL (' + relative( ROOT, PERSIST ) + ')' : 'REMOTE' } bucket ${ BUCKET }: ${ zips.length } zip(s) + manifest.json` );

	for ( const z of zips ) {
		wrangler(
			[ 'r2', 'object', 'put', `${ BUCKET }/${ z.key }`, '--file', z.file, '--content-type', 'application/zip' ],
			opts
		);
	}

	if ( opts.remote ) {
		const backups = join( DIST, 'backups' );
		const stamp = new Date().toISOString().replace( /[:.]/g, '-' );
		const backup = join( backups, `manifest-${ stamp }.json` );
		if ( ! opts.dryRun ) {
			mkdirSync( backups, { recursive: true } );
		}
		const ok = wrangler( [ 'r2', 'object', 'get', `${ BUCKET }/manifest.json`, '--file', backup ], opts, { allowFail: true } );
		console.log( ok ? `${ opts.dryRun ? 'Would back up' : 'Backed up' } the live manifest to ${ relative( ROOT, backup ) }` : 'No live manifest to back up.' );
	}

	wrangler(
		[ 'r2', 'object', 'put', `${ BUCKET }/manifest.json`, '--file', manifestFile, '--content-type', 'application/json' ],
		opts
	);

	console.log( opts.dryRun ? 'Dry run: nothing uploaded.' : 'Done.' );
}

main();
