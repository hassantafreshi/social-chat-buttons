// End-to-end QA flow for the Cloudflare add-on process, with desktop + mobile screenshots.
//
// Prerequisites (see dev/README.md): Docker stack up, add-ons built and published to the local R2
// (php bin/build-addons.php && node bin/publish-addons.mjs --local), the registry Worker running
// (npm --prefix cloudflare/addons-registry run dev -- --ip 0.0.0.0) and the mock Telegram API
// (node dev/mock-telegram/server.mjs). Core plugin active with Live Chat on.
//
// Usage: node dev/e2e/flow.mjs [--from=<stage>]   stages: before, manager, install, telegram, chat, update
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { launch, login, context, shot, SITE, OUT, REPO, setCounter } from './lib.mjs';

const REGISTRY = 'http://host.docker.internal:8787/v1/';
const MOCK = 'http://localhost:8081';
const MOCK_FROM_WP = 'http://host.docker.internal:8081';
const TOKEN = '123456:' + 'A'.repeat( 35 );
const GROUP_ID = -1001234567890;
const STAGES = [ 'before', 'manager', 'install', 'telegram', 'chat', 'pages', 'update' ];
const from = ( process.argv.find( ( a ) => a.startsWith( '--from=' ) ) || '--from=before' ).slice( 7 );
const only = ( process.argv.find( ( a ) => a.startsWith( '--only=' ) ) || '' ).slice( 7 );
const run = ( s ) => ( only ? only === s : STAGES.indexOf( s ) >= STAGES.indexOf( from ) );
const results = [];
function check( name, ok, detail = '' ) {
	results.push( { name, ok, detail } );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ detail ? '  — ' + detail : '' }` );
}

const browser = await launch();
const state = await login( browser );
const pages = {};
for ( const kind of [ 'desktop', 'mobile' ] ) {
	const ctx = await context( browser, kind, state );
	const page = await ctx.newPage();
	page.on( 'pageerror', ( e ) => check( `no JS error (${ kind })`, false, e.message ) );
	pages[ kind ] = page;
}
const D = pages.desktop;
const ADDONS = SITE + '/wp-admin/admin.php?page=wpscb_addons';

async function both( url, name, prep ) {
	for ( const kind of [ 'desktop', 'mobile' ] ) {
		const p = pages[ kind ];
		if ( url ) {
			// Always load the page fresh (a hash-only change would keep the previous screen).
			await p.goto( 'about:blank' );
			await p.goto( url );
		}
		if ( prep ) {
			await prep( p, kind );
		}
		await shot( p, name, kind );
	}
}
async function waitAddons( p ) {
	await p.waitForSelector( '.wpscb-addons [role=tab]' );
	await p.waitForTimeout( 1500 );
}
async function rest( p, route, method = 'GET', body ) {
	return p.evaluate(
		async ( [ r, m, b ] ) => {
			const res = await window.wp.apiFetch( { path: r, method: m, data: b, parse: false } );
			return { status: res.status, body: await res.json() };
		},
		[ route, method, body ]
	).catch( ( e ) => ( { status: 0, body: String( e ) } ) );
}
async function mock( pathname, body ) {
	const res = await fetch( MOCK + pathname, {
		method: body ? 'POST' : 'GET',
		headers: { 'content-type': 'application/json' },
		body: body ? JSON.stringify( body ) : undefined,
	} );
	return res.json();
}

// ---------------------------------------------------------------- 1. before: no add-on installed
if ( run( 'before' ) ) {
	setCounter( 0 );
	await both( ADDONS, 'addons-before-manager', waitAddons );
	const card = D.locator( '.wpscb-addons :text("Download (.zip)")' );
	check( 'Telegram card offers Download (.zip) when nothing is installed', ( await card.count() ) > 0 );
}

// ---------------------------------------------------------------- 2. manager: download from Cloudflare, upload, activate
if ( run( 'manager' ) ) {
	setCounter( 10 );
	await D.goto( ADDONS );
	await waitAddons( D );
	const [ dl ] = await Promise.all( [ D.waitForEvent( 'download' ), D.click( 'a:has-text("Add-on Manager (.zip)")' ) ] );
	const zipPath = path.join( OUT, '_downloads', dl.suggestedFilename() );
	fs.mkdirSync( path.dirname( zipPath ), { recursive: true } );
	await dl.saveAs( zipPath );
	const manifest = await ( await fetch( 'http://localhost:8787/v1/manifest.json' ) ).json();
	const entry = manifest.addons.find( ( a ) => a.slug === 'wpscb-addon-manager' );
	const sha = crypto.createHash( 'sha256' ).update( fs.readFileSync( zipPath ) ).digest( 'hex' );
	check( 'Manager zip downloaded from Cloudflare (browser download)', dl.suggestedFilename() === `wpscb-addon-manager-${ entry.version }.zip`, dl.suggestedFilename() );
	check( 'Downloaded zip SHA-256 matches the manifest', sha === entry.sha256 );

	await both( SITE + '/wp-admin/plugin-install.php?tab=upload', 'upload-plugin-page', async ( p ) => {
		if ( ! ( await p.isVisible( '#pluginzip' ) ) ) {
			await p.click( '.upload-view-toggle' ).catch( () => {} );
		}
		await p.setInputFiles( '#pluginzip', zipPath );
	} );
	await D.click( '#install-plugin-submit' );
	await D.waitForLoadState( 'load' );
	await shot( D, 'manager-uploaded', 'desktop' );
	const activate = D.locator( 'a:has-text("Activate Plugin")' );
	check( 'WordPress installed the uploaded Manager zip', ( await activate.count() ) > 0 );
	await activate.click();
	await D.waitForLoadState( 'load' );
	await both( SITE + '/wp-admin/plugins.php', 'plugins-manager-active' );
	check( 'Add-on Manager is active', ( await D.locator( 'tr.active:has-text("Add-on Manager")' ).count() ) > 0 );
}

// ---------------------------------------------------------------- 3. install: one-click Telegram from Cloudflare
if ( run( 'install' ) ) {
	setCounter( 20 );
	await both( ADDONS, 'addons-with-manager', waitAddons );
	await both( ADDONS + '#manager', 'manager-tab', async ( p ) => {
		await waitAddons( p );
		await p.click( '[role=tab]:has-text("Add-on Manager")' ).catch( () => {} );
		await p.waitForTimeout( 2000 );
	} );
	await D.goto( ADDONS );
	await waitAddons( D );
	const btn = D.locator( '.wpscb-addons button:has-text("Install")' ).first();
	check( 'Telegram card shows one-click Install with the Manager active', ( await btn.count() ) > 0 );
	await btn.click();
	await D.waitForTimeout( 400 );
	await shot( D, 'installing', 'desktop', { settle: 0 } );
	await D.waitForFunction( () => ! document.querySelector( '.wpscb-addons [aria-busy="true"]' ), null, { timeout: 60000 } );
	await D.waitForTimeout( 1200 );
	await shot( D, 'installed', 'desktop' );
	const plugins = await rest( D, '/wp/v2/plugins?search=telegram' );
	const tg = Array.isArray( plugins.body ) ? plugins.body.find( ( x ) => x.plugin.startsWith( 'wpscb-telegram/' ) ) : null;
	check( 'Telegram add-on installed and active from Cloudflare', !! tg && tg.status === 'active', tg ? `${ tg.plugin } ${ tg.version } ${ tg.status }` : JSON.stringify( plugins.body ).slice( 0, 200 ) );
	await both( ADDONS, 'addons-after-install', waitAddons );
}

// ---------------------------------------------------------------- 4. telegram: turn on, configure against the mock Bot API
if ( run( 'telegram' ) ) {
	setCounter( 30 );
	await mock( '/_control/reset', {} );
	await D.goto( ADDONS );
	await waitAddons( D );
	let r = await rest( D, '/wpscb/v1/admin/modules/telegram', 'POST', { enabled: true } );
	check( 'Telegram module switched on', r.status === 200, String( r.status ) );
	await both( ADDONS + '#telegram', 'telegram-tab', waitAddons );
	r = await rest( D, '/wpscb/v1/admin/channels/telegram', 'POST', { api_base: MOCK_FROM_WP, update_mode: 'polling' } );
	check( 'API base set to the mock (http allowed on local env)', r.status === 200, String( r.status ) + ' ' + JSON.stringify( r.body ).slice( 0, 160 ) );
	r = await rest( D, '/wpscb/v1/admin/channels/telegram', 'POST', { token: TOKEN } );
	check( 'Bot token accepted (getMe against mock)', r.status === 200, JSON.stringify( r.body ).slice( 0, 200 ) );
	const tgState = r.body.telegram || r.body;
	const code = tgState.link_code;
	check( 'Link code issued', !! code, String( code ) );
	await both( ADDONS + '#telegram', 'telegram-link-step', waitAddons );
	await mock( '/_control/agent-message', { chat_id: GROUP_ID, chat_type: 'supergroup', is_forum: true, chat_title: 'Support Team', text: `/link ${ code }`, from: { id: 777, username: 'hassan_agent', first_name: 'Agent' } } );
	// Polling mode: the admin screen / cron fetch updates.
	for ( let i = 0; i < 10; i++ ) {
		await D.waitForTimeout( 1500 );
		r = await rest( D, '/wpscb/v1/admin/channels/telegram' );
		const s = r.body.telegram || r.body;
		if ( s.chat_id ) {
			break;
		}
	}
	const linked = r.body.telegram || r.body;
	check( 'Group linked through /link', String( linked.chat_id ) === String( GROUP_ID ), JSON.stringify( linked ).slice( 0, 240 ) );
	await both( ADDONS + '#telegram', 'telegram-connected', waitAddons );
	// Agent with Telegram username (fields only exist when the add-on is active).
	await both( SITE + '/wp-admin/admin.php?page=wpscb_agents', 'agents-page', async ( p ) => p.waitForTimeout( 1500 ) );
}

// ---------------------------------------------------------------- 5. chat: visitor ↔ Telegram round trip
if ( run( 'chat' ) ) {
	setCounter( 40 );
	await mock( '/_control/reset-log', {} ).catch( () => {} );
	const vctx = { desktop: await context( browser, 'desktop' ), mobile: await context( browser, 'mobile' ) };
	for ( const kind of [ 'desktop', 'mobile' ] ) {
		const p = await vctx[ kind ].newPage();
		p.on( 'pageerror', ( e ) => check( `visitor page no JS error (${ kind })`, false, e.message ) );
		await p.goto( SITE + '/contact/' );
		await p.waitForTimeout( 1500 );
		await shot( p, 'visitor-page', kind, { fullPage: false } );
		await p.click( '#wpscb-widget-root .wpscb-fab' ).catch( () => {} );
		await p.waitForTimeout( 800 );
		await shot( p, 'widget-open', kind, { fullPage: false } );
		const chatBtn = p.locator( '#wpscb-widget-root .wpscb-chat-start' ).first();
		if ( await chatBtn.isVisible().catch( () => false ) ) {
			await chatBtn.click();
		}
		await p.waitForSelector( 'textarea.wpscb-chat-input', { timeout: 15000 } ).catch( () => {} );
		await shot( p, 'chat-intro', kind, { fullPage: false } );
		const nameIn = p.locator( '#wpscb-widget-root input[autocomplete="name"]:visible' ).first();
		if ( await nameIn.count() ) {
			await nameIn.fill( kind === 'desktop' ? 'Sara (desktop)' : 'Reza (mobile)' );
		}
		const emailIn = p.locator( '#wpscb-widget-root input[type="email"]:visible' ).first();
		if ( await emailIn.count() ) {
			await emailIn.fill( kind === 'desktop' ? 'sara@example.test' : 'reza@example.test' );
		}
		const consent = p.locator( '#wpscb-widget-root input[type="checkbox"]:visible' ).first();
		if ( await consent.count() ) {
			await consent.check().catch( () => {} );
		}
		await p.waitForTimeout( 1700 ); // human-timing check (t >= 1500ms)
		const ta = p.locator( 'textarea.wpscb-chat-input:visible' ).first();
		await ta.fill( `Hello, I have a question about my order (${ kind })` );
		await ta.press( 'Enter' );
		await p.waitForTimeout( 2500 );
		await shot( p, 'visitor-sent', kind, { fullPage: false } );
		pages[ 'visitor_' + kind ] = p;
	}
	const log = await mock( '/_control/log' );
	const calls = log.calls || log.result || log;
	const topics = calls.filter( ( c ) => c.method === 'createForumTopic' ).slice( -2 );
	const sent = calls.filter( ( c ) => c.method === 'sendMessage' && /question about my order/.test( JSON.stringify( c.params || c.body ) ) );
	check( 'One forum topic per visitor created in Telegram', topics.length >= 2, `${ topics.length } topics` );
	check( 'Visitor messages delivered to Telegram', sent.length >= 2, `${ sent.length } messages` );
	// Agent replies from Telegram inside each topic.
	for ( const [ i, kind ] of [ 'desktop', 'mobile' ].entries() ) {
		const t = topics[ i ];
		const threadId = t && ( t.response?.message_thread_id ?? t.response?.result?.message_thread_id );
		await mock( '/_control/agent-message', { chat_id: GROUP_ID, chat_type: 'supergroup', is_forum: true, thread_id: threadId, text: `Hi! Your order ships tomorrow 🚚 (${ kind })`, from: { id: 777, username: 'hassan_agent', first_name: 'Hassan' } } );
	}
	for ( const kind of [ 'desktop', 'mobile' ] ) {
		const p = pages[ 'visitor_' + kind ];
		let got = false;
		for ( let i = 0; i < 12 && ! got; i++ ) {
			await p.waitForTimeout( 2000 );
			got = ( await p.locator( `text=Your order ships tomorrow` ).count() ) > 0;
		}
		check( `Agent reply from Telegram shown to visitor (${ kind })`, got );
		await shot( p, 'visitor-got-reply', kind, { fullPage: false } );
	}
	await both( SITE + '/wp-admin/admin.php?page=wpscb_inbox', 'inbox', async ( p ) => p.waitForTimeout( 2000 ) );
	await D.locator( '.wpscb-inbox [role=option], .wpscb-inbox li, .wpscb-conv-item' ).first().click().catch( () => {} );
	await D.waitForTimeout( 1500 );
	await shot( D, 'inbox-conversation', 'desktop' );
}

// ---------------------------------------------------------------- 5b. other new admin pages
if ( run( 'pages' ) ) {
	setCounter( 60 );
	await both( ADDONS + '#chat', 'live-chat-settings', waitAddons );
	await both( ADDONS + '#email', 'email-settings', waitAddons );
	await both( SITE + '/wp-admin/admin.php?page=wpscb_agents', 'agents-add-modal', async ( p ) => {
		await p.waitForTimeout( 1500 );
		await p.locator( 'button:has-text("Add agent")' ).first().click();
		await p.waitForTimeout( 800 );
	} );
	await both( SITE + '/wp-admin/admin.php?page=wpscb_inbox', 'inbox-list', async ( p ) => p.waitForTimeout( 2000 ) );
}

// ---------------------------------------------------------------- 6. update: new version on Cloudflare → update
if ( run( 'update' ) ) {
	setCounter( 70 );
	await D.goto( SITE + '/wp-admin/plugins.php' );
	const link = D.locator( 'a:has-text("Check for add-on updates")' ).first();
	if ( await link.count() ) {
		await link.click();
		await D.waitForLoadState( 'load' );
	}
	await both( SITE + '/wp-admin/plugins.php', 'plugins-update-available' );
	await both( ADDONS, 'addons-update-available', waitAddons );
	const btn = D.locator( '.wpscb-addons button:has-text("Update")' ).first();
	check( 'Update button shown for the newer Telegram version', ( await btn.count() ) > 0 );
	if ( await btn.count() ) {
		await btn.click();
		await D.waitForFunction( () => ! document.querySelector( '.wpscb-addons [aria-busy="true"]' ), null, { timeout: 60000 } );
		await D.waitForTimeout( 1200 );
		await shot( D, 'updated', 'desktop' );
	}
	const plugins = await rest( D, '/wp/v2/plugins?search=telegram' );
	const tg = Array.isArray( plugins.body ) ? plugins.body.find( ( x ) => x.plugin.startsWith( 'wpscb-telegram/' ) ) : null;
	check( 'Telegram add-on updated and still active', !! tg && tg.version === process.env.EXPECT_VERSION && tg.status === 'active', tg ? `${ tg.version } ${ tg.status }` : '' );
	await both( ADDONS, 'addons-after-update', waitAddons );

	// The Manager updates itself through WordPress's normal "update now" link on the Plugins screen.
	await D.goto( SITE + '/wp-admin/plugins.php' );
	const selfUpdate = D.locator( 'tr.plugin-update-tr:has-text("Add-on Manager") a.update-link' ).first();
	if ( process.env.EXPECT_MANAGER !== '0' ) check( 'WordPress shows "update now" for the Add-on Manager (self-update)', ( await selfUpdate.count() ) > 0 );
	if ( await selfUpdate.count() ) {
		await selfUpdate.click();
		await D.waitForSelector( 'tr.plugin-update-tr:has-text("Add-on Manager") .updated-message, tr.plugin-update-tr:has-text("Add-on Manager") .notice-error', { timeout: 60000 } ).catch( () => {} );
		await shot( D, 'manager-self-updated', 'desktop' );
	}
	const am = await rest( D, '/wp/v2/plugins?search=manager' );
	const amp = Array.isArray( am.body ) ? am.body.find( ( x ) => x.plugin.startsWith( 'wpscb-addon-manager/' ) ) : null;
	if ( process.env.EXPECT_MANAGER !== '0' ) check( 'Add-on Manager updated itself and is still active', !! amp && amp.version === ( process.env.EXPECT_MANAGER_VERSION || process.env.EXPECT_VERSION ) && amp.status === 'active', amp ? `${ amp.version } ${ amp.status }` : '' );
	await both( ADDONS + '#manager', 'manager-tab-after-update', async ( p ) => {
		await waitAddons( p );
		await p.click( '[role=tab]:has-text("Add-on Manager")' ).catch( () => {} );
		await p.waitForTimeout( 2500 );
	} );
}

await browser.close();
fs.writeFileSync( path.join( OUT, 'results.json' ), JSON.stringify( results, null, 2 ) );
const failed = results.filter( ( r ) => ! r.ok );
console.log( `\n${ results.length - failed.length }/${ results.length } checks passed` );
process.exitCode = failed.length ? 1 : 0;
void REPO;
