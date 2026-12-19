import { launch, context, SITE } from './lib.mjs';
const b = await launch(); const ctx = await context( b, 'desktop' ); const p = await ctx.newPage();
await p.goto( SITE + '/contact/' ); await p.waitForTimeout( 1200 );
await p.click( '#wpscb-widget-root .wpscb-fab' ); await p.waitForTimeout( 2500 );
console.log( await p.evaluate( () => {
  const out = [];
  document.querySelectorAll( '#wpscb-widget-root [class*="chat-head"], #wpscb-widget-root [class*="chat-head"] *' ).forEach( ( e ) => {
    const cs = getComputedStyle( e );
    out.push( `${ e.tagName }.${ e.className.baseVal ?? e.className } color=${ cs.color } opacity=${ cs.opacity } bg=${ cs.backgroundImage.slice( 0, 40 ) }` );
  } );
  return out.slice( 0, 25 ).join( '\n' );
} ) );
await b.close();
