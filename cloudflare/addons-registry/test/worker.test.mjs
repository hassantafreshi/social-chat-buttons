// Unit tests for the add-on registry Worker, without Cloudflare.
// Run from the repository root: node --test cloudflare/addons-registry/test/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';

import worker from '../src/worker.js';

const ZIP_BYTES = new TextEncoder().encode( 'PK\u0003\u0004 fake zip payload' );
const ZIP_SHA = createHash( 'sha256' ).update( ZIP_BYTES ).digest( 'hex' );
const OLD_ZIP = new TextEncoder().encode( 'PK old' );

function manifestText() {
	return JSON.stringify( {
		schema: 1,
		generated: '2026-12-13T10:00:00Z',
		public_key: 'cHVibGlj',
		addons: [
			{
				slug: 'wpscb-telegram',
				kind: 'addon',
				module: 'telegram',
				plugin: 'wpscb-telegram/wpscb-telegram.php',
				name: 'Telegram',
				version: '1.0.0',
				download_url: '{{BASE}}download/wpscb-telegram/1.0.0.zip',
				sha256: ZIP_SHA,
				signature: 'c2ln',
				size: ZIP_BYTES.byteLength,
			},
			{
				slug: 'wpscb-addon-manager',
				kind: 'manager',
				module: null,
				plugin: 'wpscb-addon-manager/wpscb-addon-manager.php',
				name: 'Add-on Manager',
				version: '1.0.0-beta.1',
				download_url: '{{BASE}}download/wpscb-addon-manager/1.0.0-beta.1.zip',
				sha256: 'a'.repeat( 64 ),
				signature: 'c2ln',
				size: 7,
			},
		],
	} );
}

/** In-memory stand-in for an R2 bucket binding. */
function fakeBucket( objects ) {
	const store = new Map();
	for ( const [ key, o ] of Object.entries( objects ) ) {
		const bytes = 'string' === typeof o.data ? new TextEncoder().encode( o.data ) : o.data;
		store.set( key, { ...o, bytes } );
	}
	const calls = [];
	const meta = ( key, o ) => ( {
		key,
		size: o.bytes.byteLength,
		etag: o.etag || 'etag-' + key.length,
		httpEtag: o.etag ? '"' + o.etag + '"' : undefined,
		httpMetadata: o.httpMetadata || {},
		customMetadata: o.customMetadata || {},
		uploaded: new Date( '2026-12-13T10:00:00Z' ),
	} );
	return {
		calls,
		async head( key ) {
			calls.push( [ 'head', key ] );
			const o = store.get( key );
			return o ? meta( key, o ) : null;
		},
		async get( key ) {
			calls.push( [ 'get', key ] );
			const o = store.get( key );
			if ( ! o ) {
				return null;
			}
			return {
				...meta( key, o ),
				body: new Blob( [ o.bytes ] ).stream(),
				async text() {
					return new TextDecoder().decode( o.bytes );
				},
				async arrayBuffer() {
					return o.bytes.slice().buffer;
				},
			};
		},
	};
}

function defaultEnv( overrides = {} ) {
	return {
		ADDONS: fakeBucket( {
			'manifest.json': { data: manifestText(), etag: 'm1' },
			'addons/wpscb-telegram/wpscb-telegram-1.0.0.zip': {
				data: ZIP_BYTES,
				etag: 'zip1',
				customMetadata: { sha256: ZIP_SHA },
			},
			'addons/wpscb-telegram/wpscb-telegram-0.9.0.zip': { data: OLD_ZIP, etag: 'zip0' },
			'addons/wpscb-addon-manager/wpscb-addon-manager-1.0.0-beta.1.zip': {
				data: 'PK mgr!',
				etag: 'mgr',
			},
			...overrides,
		} ),
	};
}

function call( path, init = {}, env = defaultEnv(), origin = 'http://localhost:8787' ) {
	return worker.fetch( new Request( origin + path, init ), env );
}

async function assertNotFound( res ) {
	assert.equal( res.status, 404 );
	assert.match( res.headers.get( 'Content-Type' ), /^application\/json/ );
	assert.deepEqual( await res.json(), { error: 'not_found' } );
}

function assertNoCorsNoCookies( res ) {
	assert.equal( res.headers.get( 'Set-Cookie' ), null );
	assert.equal( res.headers.get( 'Access-Control-Allow-Origin' ), null );
}

test( 'root and /v1/ describe the service with an absolute manifest URL', async () => {
	for ( const path of [ '/', '/v1/' ] ) {
		const res = await call( path, {}, defaultEnv(), 'https://addons.whitestudio.team' );
		assert.equal( res.status, 200 );
		assert.match( res.headers.get( 'Content-Type' ), /^application\/json/ );
		assert.deepEqual( await res.json(), {
			service: 'wpscb-addons',
			manifest: 'https://addons.whitestudio.team/v1/manifest.json',
		} );
		assertNoCorsNoCookies( res );
	}
} );

test( 'manifest is served with {{BASE}} rewritten to the request origin', async () => {
	const res = await call( '/v1/manifest.json' );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'Content-Type' ), 'application/json; charset=utf-8' );
	assert.equal( res.headers.get( 'Cache-Control' ), 'public, max-age=300' );
	const text = await res.text();
	assert.ok( ! text.includes( '{{BASE}}' ) );
	const data = JSON.parse( text );
	assert.equal( data.addons[ 0 ].download_url, 'http://localhost:8787/v1/download/wpscb-telegram/1.0.0.zip' );

	const prod = await call( '/v1/manifest.json', {}, defaultEnv(), 'https://addons.whitestudio.team' );
	const pdata = await prod.json();
	assert.equal(
		pdata.addons[ 1 ].download_url,
		'https://addons.whitestudio.team/v1/download/wpscb-addon-manager/1.0.0-beta.1.zip'
	);
	assertNoCorsNoCookies( res );
} );

test( 'HEAD manifest has headers and no body', async () => {
	const res = await call( '/v1/manifest.json', { method: 'HEAD' } );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'Cache-Control' ), 'public, max-age=300' );
	assert.ok( Number( res.headers.get( 'Content-Length' ) ) > 0 );
	assert.equal( res.body, null );
} );

test( 'missing or broken manifest is a 404', async () => {
	const empty = { ADDONS: fakeBucket( {} ) };
	await assertNotFound( await call( '/v1/manifest.json', {}, empty ) );
	const broken = { ADDONS: fakeBucket( { 'manifest.json': { data: '{nope' } } ) };
	await assertNotFound( await call( '/v1/manifest.json', {}, broken ) );
	await assertNotFound( await call( '/v1/download/wpscb-telegram/latest.zip', {}, empty ) );
	await assertNotFound( await call( '/v1/addons/wpscb-telegram', {}, empty ) );
} );

test( 'zip download has the contract headers and body', async () => {
	const res = await call( '/v1/download/wpscb-telegram/1.0.0.zip' );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'Content-Type' ), 'application/zip' );
	assert.equal(
		res.headers.get( 'Content-Disposition' ),
		'attachment; filename="wpscb-telegram-1.0.0.zip"'
	);
	assert.equal( res.headers.get( 'Cache-Control' ), 'public, max-age=31536000, immutable' );
	assert.equal( res.headers.get( 'ETag' ), '"zip1"' );
	assert.equal( res.headers.get( 'X-Content-SHA256' ), ZIP_SHA );
	assert.equal( res.headers.get( 'Content-Length' ), String( ZIP_BYTES.byteLength ) );
	const body = new Uint8Array( await res.arrayBuffer() );
	assert.deepEqual( body, ZIP_BYTES );
	assertNoCorsNoCookies( res );
} );

test( 'HEAD zip uses R2 head(), returns headers and no body', async () => {
	const env = defaultEnv();
	const res = await call( '/v1/download/wpscb-telegram/1.0.0.zip', { method: 'HEAD' }, env );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'X-Content-SHA256' ), ZIP_SHA );
	assert.equal( res.headers.get( 'ETag' ), '"zip1"' );
	assert.equal( res.body, null );
	assert.ok( env.ADDONS.calls.some( ( c ) => 'head' === c[ 0 ] && c[ 1 ].endsWith( '1.0.0.zip' ) ) );
	assert.ok( ! env.ADDONS.calls.some( ( c ) => 'get' === c[ 0 ] && c[ 1 ].endsWith( '.zip' ) ) );
} );

test( 'If-None-Match with the current ETag returns 304', async () => {
	const res = await call( '/v1/download/wpscb-telegram/1.0.0.zip', {
		headers: { 'If-None-Match': '"zip1"' },
	} );
	assert.equal( res.status, 304 );
	assert.equal( res.headers.get( 'ETag' ), '"zip1"' );
} );

test( 'sha256 falls back to the manifest when R2 has no custom metadata', async () => {
	const res = await call( '/v1/download/wpscb-addon-manager/1.0.0-beta.1.zip' );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'X-Content-SHA256' ), 'a'.repeat( 64 ) );
	assert.equal( res.headers.get( 'ETag' ), '"mgr"' );
	assert.equal(
		res.headers.get( 'Content-Disposition' ),
		'attachment; filename="wpscb-addon-manager-1.0.0-beta.1.zip"'
	);
} );

test( 'an older version still downloads; no sha header when the manifest does not list it', async () => {
	const res = await call( '/v1/download/wpscb-telegram/0.9.0.zip' );
	assert.equal( res.status, 200 );
	assert.equal( res.headers.get( 'X-Content-SHA256' ), null );
	assert.deepEqual( new Uint8Array( await res.arrayBuffer() ), OLD_ZIP );
} );

test( 'latest.zip redirects (302) to the manifest version', async () => {
	const res = await call( '/v1/download/wpscb-telegram/latest.zip', { redirect: 'manual' } );
	assert.equal( res.status, 302 );
	assert.equal(
		res.headers.get( 'Location' ),
		'http://localhost:8787/v1/download/wpscb-telegram/1.0.0.zip'
	);
	const head = await call( '/v1/download/wpscb-addon-manager/latest.zip', { method: 'HEAD' } );
	assert.equal( head.status, 302 );
	assert.equal(
		head.headers.get( 'Location' ),
		'http://localhost:8787/v1/download/wpscb-addon-manager/1.0.0-beta.1.zip'
	);
	await assertNotFound( await call( '/v1/download/wpscb-unknown/latest.zip' ) );
} );

test( '/v1/addons/<slug> returns the manifest entry', async () => {
	const res = await call( '/v1/addons/wpscb-telegram', {}, defaultEnv(), 'https://addons.whitestudio.team' );
	assert.equal( res.status, 200 );
	const entry = await res.json();
	assert.equal( entry.slug, 'wpscb-telegram' );
	assert.equal( entry.version, '1.0.0' );
	assert.equal(
		entry.download_url,
		'https://addons.whitestudio.team/v1/download/wpscb-telegram/1.0.0.zip'
	);
	await assertNotFound( await call( '/v1/addons/wpscb-unknown' ) );
} );

test( 'invalid slugs and versions are 404', async () => {
	const paths = [
		'/v1/download/AB/1.0.0.zip',
		'/v1/download/ab/1.0.0.zip',
		'/v1/download/Wpscb-Telegram/1.0.0.zip',
		'/v1/download/' + 'a'.repeat( 65 ) + '/1.0.0.zip',
		'/v1/download/wpscb_telegram/1.0.0.zip',
		'/v1/download/wpscb-telegram/1.0.zip',
		'/v1/download/wpscb-telegram/v1.0.0.zip',
		'/v1/download/wpscb-telegram/1.0.0_beta.zip',
		'/v1/download/wpscb-telegram/..%2F..%2Fmanifest.zip',
		'/v1/download/wpscb-telegram/2.0.0.zip',
		'/v1/addons/A',
		'/v1/addons/wpscb%2Ftelegram',
	];
	for ( const path of paths ) {
		await assertNotFound( await call( path ) );
	}
} );

test( 'unknown paths are 404 JSON', async () => {
	for ( const path of [ '/v2/', '/manifest.json', '/v1/download/', '/v1/addons/', '/v1/download/wpscb-telegram/1.0.0.tar' ] ) {
		await assertNotFound( await call( path ) );
	}
} );

test( 'other methods are 405 with Allow', async () => {
	for ( const method of [ 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS' ] ) {
		const res = await call( '/v1/manifest.json', { method } );
		assert.equal( res.status, 405, method );
		assert.equal( res.headers.get( 'Allow' ), 'GET, HEAD' );
		assert.deepEqual( await res.json(), { error: 'method_not_allowed' } );
	}
} );

test( 'internal errors become a 500 JSON without details', async () => {
	const env = {
		ADDONS: {
			async get() {
				throw new Error( 'boom' );
			},
			async head() {
				throw new Error( 'boom' );
			},
		},
	};
	const res = await call( '/v1/manifest.json', {}, env );
	assert.equal( res.status, 500 );
	assert.deepEqual( await res.json(), { error: 'internal_error' } );
} );
