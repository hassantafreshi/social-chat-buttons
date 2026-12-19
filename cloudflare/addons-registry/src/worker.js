/**
 * Social Chat Buttons add-on registry (Cloudflare Worker + R2).
 *
 * Serves the add-on manifest and the add-on zips that live in the R2 bucket bound as ADDONS.
 * Contract: docs/addons-distribution.md ("Cloudflare registry (Worker + R2)").
 *
 * Routes (GET and HEAD only, anything else is 405):
 *   /  and  /v1/                         service info
 *   /v1/manifest.json                    manifest, {{BASE}} rewritten to <origin>/v1/
 *   /v1/download/<slug>/<version>.zip    the zip from addons/<slug>/<slug>-<version>.zip
 *   /v1/download/<slug>/latest.zip       302 to the current version (from the manifest)
 *   /v1/addons/<slug>                    that add-on's manifest entry
 *   anything else                        404 { "error": "not_found" }
 *
 * No cookies, no CORS headers, nothing is logged.
 */

export const SLUG_RE = /^[a-z0-9-]{3,64}$/;
export const VERSION_RE = /^\d+\.\d+\.\d+([-.][0-9A-Za-z.-]+)?$/;

const MANIFEST_KEY = 'manifest.json';
const BASE_TOKEN = /\{\{BASE\}\}/g;
const SHA256_RE = /^[0-9a-f]{64}$/;

const CACHE_MANIFEST = 'public, max-age=300';
const CACHE_ZIP = 'public, max-age=31536000, immutable';
const CACHE_SHORT = 'public, max-age=60';

/**
 * The base URL every {{BASE}} placeholder is replaced with: request origin + /v1/.
 *
 * @param {URL} url
 * @returns {string}
 */
function baseUrl( url ) {
	return url.origin + '/v1/';
}

/**
 * @param {Record<string,string>} extra
 * @returns {Headers}
 */
function baseHeaders( extra = {} ) {
	const headers = new Headers( {
		'X-Content-Type-Options': 'nosniff',
		'Referrer-Policy': 'no-referrer',
	} );
	for ( const [ k, v ] of Object.entries( extra ) ) {
		headers.set( k, v );
	}
	return headers;
}

/**
 * JSON response. HEAD gets the same headers without a body.
 *
 * @param {Request} request
 * @param {unknown} data
 * @param {number} status
 * @param {Record<string,string>} extra
 * @returns {Response}
 */
function json( request, data, status = 200, extra = {} ) {
	const body = JSON.stringify( data );
	const headers = baseHeaders( {
		'Content-Type': 'application/json; charset=utf-8',
		'Cache-Control': CACHE_SHORT,
		...extra,
	} );
	headers.set( 'Content-Length', String( new TextEncoder().encode( body ).byteLength ) );
	return new Response( 'HEAD' === request.method ? null : body, { status, headers } );
}

function notFound( request ) {
	return json( request, { error: 'not_found' }, 404, { 'Cache-Control': 'no-store' } );
}

function methodNotAllowed( request ) {
	return json( request, { error: 'method_not_allowed' }, 405, {
		Allow: 'GET, HEAD',
		'Cache-Control': 'no-store',
	} );
}

/**
 * Reads manifest.json from R2 and replaces {{BASE}}.
 *
 * @param {object} env
 * @param {URL} url
 * @returns {Promise<{ text: string, data: any } | null>} null when missing or invalid.
 */
async function loadManifest( env, url ) {
	const obj = await env.ADDONS.get( MANIFEST_KEY );
	if ( ! obj ) {
		return null;
	}
	const raw = await obj.text();
	const text = raw.replace( BASE_TOKEN, baseUrl( url ) );
	let data;
	try {
		data = JSON.parse( text );
	} catch ( e ) {
		return null;
	}
	if ( ! data || 'object' !== typeof data || ! Array.isArray( data.addons ) ) {
		return null;
	}
	return { text, data };
}

/**
 * @param {any} manifest
 * @param {string} slug
 * @returns {any|null}
 */
function findEntry( manifest, slug ) {
	for ( const entry of manifest.addons ) {
		if ( entry && 'object' === typeof entry && entry.slug === slug ) {
			return entry;
		}
	}
	return null;
}

/**
 * Strong ETag for an R2 object.
 *
 * @param {any} obj
 * @returns {string|null}
 */
function etagOf( obj ) {
	if ( obj.httpEtag ) {
		return obj.httpEtag;
	}
	if ( obj.etag ) {
		return '"' + String( obj.etag ).replace( /"/g, '' ) + '"';
	}
	return null;
}

/**
 * @param {Request} request
 * @param {string} etag
 * @returns {boolean}
 */
function etagMatches( request, etag ) {
	const inm = request.headers.get( 'If-None-Match' );
	if ( ! inm || ! etag ) {
		return false;
	}
	if ( '*' === inm.trim() ) {
		return true;
	}
	const bare = etag.replace( /^W\//, '' );
	return inm.split( ',' ).some( ( t ) => t.trim().replace( /^W\//, '' ) === bare );
}

async function handleManifest( request, env, url ) {
	const manifest = await loadManifest( env, url );
	if ( ! manifest ) {
		return notFound( request );
	}
	const bytes = new TextEncoder().encode( manifest.text );
	const headers = baseHeaders( {
		'Content-Type': 'application/json; charset=utf-8',
		'Cache-Control': CACHE_MANIFEST,
		'Content-Length': String( bytes.byteLength ),
	} );
	return new Response( 'HEAD' === request.method ? null : bytes, { status: 200, headers } );
}

async function handleLatest( request, env, url, slug ) {
	const manifest = await loadManifest( env, url );
	const entry = manifest ? findEntry( manifest.data, slug ) : null;
	if ( ! entry || 'string' !== typeof entry.version || ! VERSION_RE.test( entry.version ) ) {
		return notFound( request );
	}
	const location = baseUrl( url ) + 'download/' + slug + '/' + entry.version + '.zip';
	return new Response( null, {
		status: 302,
		headers: baseHeaders( { Location: location, 'Cache-Control': CACHE_MANIFEST } ),
	} );
}

async function handleZip( request, env, url, slug, version ) {
	const key = 'addons/' + slug + '/' + slug + '-' + version + '.zip';
	const isHead = 'HEAD' === request.method;
	const obj = isHead ? await env.ADDONS.head( key ) : await env.ADDONS.get( key );
	if ( ! obj ) {
		return notFound( request );
	}

	let sha256 = obj.customMetadata && obj.customMetadata.sha256;
	if ( 'string' !== typeof sha256 || ! SHA256_RE.test( sha256.toLowerCase() ) ) {
		// wrangler r2 object put cannot set custom metadata: fall back to the manifest.
		sha256 = null;
		const manifest = await loadManifest( env, url );
		const entry = manifest ? findEntry( manifest.data, slug ) : null;
		if (
			entry &&
			entry.version === version &&
			'string' === typeof entry.sha256 &&
			SHA256_RE.test( entry.sha256.toLowerCase() )
		) {
			sha256 = entry.sha256;
		}
	}

	const etag = etagOf( obj );
	const headers = baseHeaders( {
		'Content-Type': 'application/zip',
		'Content-Disposition': 'attachment; filename="' + slug + '-' + version + '.zip"',
		'Cache-Control': CACHE_ZIP,
	} );
	if ( etag ) {
		headers.set( 'ETag', etag );
	}
	if ( sha256 ) {
		headers.set( 'X-Content-SHA256', sha256.toLowerCase() );
	}
	if ( obj.uploaded instanceof Date ) {
		headers.set( 'Last-Modified', obj.uploaded.toUTCString() );
	}

	if ( etag && etagMatches( request, etag ) ) {
		return new Response( null, { status: 304, headers } );
	}
	if ( 'number' === typeof obj.size ) {
		headers.set( 'Content-Length', String( obj.size ) );
	}
	return new Response( isHead ? null : obj.body, { status: 200, headers } );
}

async function handleAddon( request, env, url, slug ) {
	const manifest = await loadManifest( env, url );
	const entry = manifest ? findEntry( manifest.data, slug ) : null;
	if ( ! entry ) {
		return notFound( request );
	}
	return json( request, entry, 200, { 'Cache-Control': CACHE_MANIFEST } );
}

/**
 * @param {Request} request
 * @param {{ ADDONS: any }} env
 * @returns {Promise<Response>}
 */
export async function handle( request, env ) {
	if ( 'GET' !== request.method && 'HEAD' !== request.method ) {
		return methodNotAllowed( request );
	}
	const url = new URL( request.url );
	const path = url.pathname;

	if ( '/' === path || '/v1/' === path || '/v1' === path ) {
		return json( request, { service: 'wpscb-addons', manifest: baseUrl( url ) + 'manifest.json' } );
	}

	if ( '/v1/manifest.json' === path ) {
		return handleManifest( request, env, url );
	}

	let m = path.match( /^\/v1\/download\/([^/]+)\/([^/]+)\.zip$/ );
	if ( m ) {
		const slug = m[ 1 ];
		const version = m[ 2 ];
		if ( ! SLUG_RE.test( slug ) ) {
			return notFound( request );
		}
		if ( 'latest' === version ) {
			return handleLatest( request, env, url, slug );
		}
		if ( ! VERSION_RE.test( version ) ) {
			return notFound( request );
		}
		return handleZip( request, env, url, slug, version );
	}

	m = path.match( /^\/v1\/addons\/([^/]+)\/?$/ );
	if ( m ) {
		if ( ! SLUG_RE.test( m[ 1 ] ) ) {
			return notFound( request );
		}
		return handleAddon( request, env, url, m[ 1 ] );
	}

	return notFound( request );
}

export default {
	async fetch( request, env ) {
		try {
			return await handle( request, env );
		} catch ( e ) {
			return json( request, { error: 'internal_error' }, 500, { 'Cache-Control': 'no-store' } );
		}
	},
};
