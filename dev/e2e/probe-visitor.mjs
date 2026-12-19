import { launch, context, SITE } from './lib.mjs';
const b = await launch(); const ctx = await context( b, 'desktop' ); const p = await ctx.newPage();
p.on( 'pageerror', ( e ) => console.log( 'pageerror:', e.message ) );
await p.goto( SITE + '/contact/' ); await p.waitForTimeout( 1200 );
await p.click( '#wpscb-widget-root button' ); await p.waitForTimeout( 1500 );
console.log( await p.evaluate( () => [ ...document.querySelectorAll( '#wpscb-widget-root input, #wpscb-widget-root textarea, #wpscb-widget-root button, #wpscb-widget-root form' ) ].map( ( e ) => e.outerHTML.slice( 0, 220 ) ).join( '\n' ) ) );
await b.close();
