// Shared helpers for the E2E QA flow. Drives an installed Edge/Chrome through playwright-core.
import { chromium } from 'playwright-core';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
export const REPO = path.resolve( HERE, '..', '..' );
export const SITE = process.env.WPSCB_E2E_SITE || 'http://localhost:8088';
export const OUT = path.resolve( process.env.WPSCB_E2E_OUT || path.join( REPO, 'qa-screenshots' ) );

const BROWSERS = [
	process.env.WPSCB_E2E_BROWSER,
	'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
	'C:/Program Files/Google/Chrome/Application/chrome.exe',
	'/usr/bin/google-chrome',
	'/usr/bin/chromium',
].filter( Boolean );

export const VIEWPORTS = {
	desktop: { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 },
	mobile: {
		viewport: { width: 390, height: 844 },
		deviceScaleFactor: 2,
		isMobile: true,
		hasTouch: true,
		userAgent:
			'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
	},
};

/** Local test credentials live in the git-ignored .keys/dev-wp-admin.txt (written by the dev setup). */
export function credentials() {
	const txt = fs.readFileSync( path.join( REPO, '.keys', 'dev-wp-admin.txt' ), 'utf8' );
	return {
		user: /user:\s*(\S+)/.exec( txt )[ 1 ],
		pass: /pass:\s*(\S+)/.exec( txt )[ 1 ],
	};
}

export async function launch() {
	const exe = BROWSERS.find( ( p ) => fs.existsSync( p ) );
	if ( ! exe ) {
		throw new Error( 'No Chromium-based browser found; set WPSCB_E2E_BROWSER.' );
	}
	// The WordPress container reaches the host's wrangler/mock through host.docker.internal; on the
	// host that name may point at a firewalled LAN address, so the test browser maps it to loopback.
	return chromium.launch( {
		executablePath: exe,
		headless: true,
		args: [ '--host-resolver-rules=MAP host.docker.internal 127.0.0.1' ],
	} );
}

export async function context( browser, kind, storageState ) {
	return browser.newContext( { ...VIEWPORTS[ kind ], storageState, locale: 'en-US' } );
}

export async function login( browser ) {
	const ctx = await context( browser, 'desktop' );
	const page = await ctx.newPage();
	const { user, pass } = credentials();
	await page.goto( SITE + '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', pass );
	await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );
	const state = await ctx.storageState();
	await ctx.close();
	return state;
}

let counter = 0;
/** Full-page screenshot: qa-screenshots/<NN>-<name>-<kind>.png */
export async function shot( page, name, kind, opts = {} ) {
	fs.mkdirSync( OUT, { recursive: true } );
	const file = path.join( OUT, `${ String( ++counter ).padStart( 2, '0' ) }-${ name }-${ kind }.png` );
	await page.waitForTimeout( opts.settle ?? 400 );
	await page.screenshot( { path: file, fullPage: opts.fullPage ?? true } );
	console.log( 'shot', path.relative( REPO, file ) );
	return file;
}

export function setCounter( n ) {
	counter = n;
}
