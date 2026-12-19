// Ad-hoc helper: open an admin URL and print visible buttons/links (used while writing flow.mjs).
import { launch, login, context, SITE } from './lib.mjs';

const url = process.argv[ 2 ] || '/wp-admin/admin.php?page=wpscb_addons';
const out = process.argv[ 3 ];
const browser = await launch();
const state = await login( browser );
const ctx = await context( browser, 'desktop', state );
const page = await ctx.newPage();
page.on( 'console', ( m ) => m.type() === 'error' && console.log( 'console.error:', m.text() ) );
page.on( 'pageerror', ( e ) => console.log( 'pageerror:', e.message ) );
await page.goto( SITE + url );
await page.waitForTimeout( 2500 );
const items = await page.$$eval( '#wpbody button, #wpbody a, #wpbody [role=tab]', ( els ) =>
	els
		.filter( ( e ) => e.offsetParent !== null )
		.map( ( e ) => `${ e.tagName.toLowerCase() }${ e.getAttribute( 'role' ) ? '[' + e.getAttribute( 'role' ) + ']' : '' } "${ ( e.innerText || e.getAttribute( 'aria-label' ) || '' ).trim().replace( /\s+/g, ' ' ).slice( 0, 60 ) }" ${ e.getAttribute( 'href' ) || '' }` )
);
console.log( items.join( '\n' ) );
if ( out ) {
	await page.screenshot( { path: out, fullPage: true } );
}
await browser.close();
