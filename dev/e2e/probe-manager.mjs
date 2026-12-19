import { launch, login, context, SITE } from './lib.mjs';
const b = await launch(); const st = await login( b ); const ctx = await context( b, 'desktop', st ); const p = await ctx.newPage();
p.on( 'pageerror', ( e ) => console.log( 'pageerror:', e.message ) );
p.on( 'console', ( m ) => m.type() === 'error' && console.log( 'console.error:', m.text() ) );
await p.goto( SITE + '/wp-admin/admin.php?page=wpscb_addons#manager' );
await p.waitForTimeout( 4000 );
console.log( await p.evaluate( () => { const r = document.querySelector( '.wpscb-am' ); return r ? r.outerHTML.slice( 0, 2500 ) : 'no .wpscb-am'; } ) );
await b.close();
