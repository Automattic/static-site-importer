/** WordPress's toolbar does not cover what a kept design places at the top of the window. */
import assert from 'node:assert/strict';
import test, { after, before } from 'node:test';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const script = readFileSync( 'includes/original-html-theme/toolbar.js', 'utf8' );
let browser;
before( async () => { browser = await chromium.launch( { headless: true } ); } );
after( async () => { await browser.close(); } );

/** A page as WordPress shows it to someone signed in, with core's own rules for the toolbar. */
const core = `html{--wp-admin--admin-bar--height:32px}#wpadminbar{position:fixed;top:0;left:0;width:100%;height:32px;z-index:99999}@media screen{html{margin-top:32px!important}}@media screen and (max-width:782px){html{--wp-admin--admin-bar--height:46px;margin-top:46px!important}#wpadminbar{height:46px}}@media screen and (max-width:600px){#wpadminbar{position:absolute}}`;
async function open( css, body, width = 1300, code = script ) {
	const page = await browser.newPage( { viewport: { width, height: 800 } } );
	await page.setContent( `<!doctype html><meta name="viewport" content="width=device-width"><style>${ core }</style><style>body{margin:0}${ css }</style><body>${ body }<div style="height:3000px"></div><div id="wpadminbar"></div><script>${ code }</script>` );
	return page;
}
const top = ( page, selector ) => page.locator( selector ).evaluate( ( node ) => node.getBoundingClientRect().top );
const scroll = ( page, y ) => page.evaluate( async ( to ) => { scrollTo( 0, to ); await new Promise( ( done ) => requestAnimationFrame( () => requestAnimationFrame( done ) ) ); }, y );

test( 'a header on top of the first photo', async () => {
	for ( const [ width, bar ] of [ [ 1300, 32 ], [ 700, 46 ], [ 390, 46 ] ] ) {
		const css = '.top{position:absolute;top:0;left:0;right:0;height:60px}';
		const without = await open( css, '<header class="top">Mill</header>', width, '' );
		assert.equal( await top( without, '.top' ), 0, 'the fault is there without the file' );
		const page = await open( css, '<header class="top">Mill</header>', width );
		assert.equal( await top( page, '.top' ), bar );
		await scroll( page, 200 );
		assert.equal( await top( page, '.top' ), bar - 200, 'it scrolls with the page' );
	}
} );

test( 'a header that stays in view', async () => {
	for ( const position of [ 'fixed', 'sticky' ] ) {
		const css = `.top{position:${ position };top:0;left:0;right:0;height:60px;transition:all .5s}`;
		const wide = await open( css, '<header class="top">Mill</header>' );
		assert.equal( await top( wide, '.top' ), 32, `${ position }, not moving there slowly` );
		await scroll( wide, 400 );
		assert.equal( await top( wide, '.top' ), 32, position );
		const phone = await open( css.replace( 'all .5s', 'none' ), '<header class="top">Mill</header>', 390 );
		assert.equal( await top( phone, '.top' ), 46, position );
		await scroll( phone, 400 );
		assert.equal( await top( phone, '.top' ), 0, `${ position }: the toolbar of a phone scrolls away` );
	}
} );

test( 'a menu that gets its place when it opens, and goes back', async () => {
	const page = await open( '.menu.open{position:fixed;inset:0;height:100vh}', '<nav class="menu"><a href="#a">A</a></nav>' );
	assert.equal( await top( page, '.menu' ), 32, 'where it was' );
	await page.evaluate( () => document.querySelector( '.menu' ).classList.add( 'open' ) );
	assert.deepEqual( await page.locator( '.menu' ).evaluate( ( node ) => { const box = node.getBoundingClientRect(); return [ box.top, box.bottom ]; } ), [ 32, 800 ] );
	await page.evaluate( () => document.querySelector( '.menu' ).classList.remove( 'open' ) );
	assert.equal( await page.locator( '.menu' ).evaluate( ( node ) => node.style.marginTop + node.style.maxHeight + node.style.transition ), '', 'nothing is left on it' );
} );

test( 'a skip link stays hidden and is shown when it is reached', async () => {
	const page = await open( '.skip{position:absolute;top:-60px;height:40px}.skip:focus{top:8px}', '<a class="skip" href="#main">Skip</a>' );
	assert.ok( ( await top( page, '.skip' ) ) + 40 <= 32 );
	await page.locator( '.skip' ).focus();
	assert.equal( await top( page, '.skip' ), 40 );
} );

test( 'everything else stays where it is', async () => {
	const css = `.box{position:relative;height:300px}.in{position:absolute;top:0}.turn{transform:translateX(0);height:100px}.fix{position:fixed;top:0}
		.back{position:fixed;inset:0;z-index:-1}.foot{position:fixed;bottom:0;height:50px}.mid{position:fixed;top:50%}.scroller{overflow:auto;height:100px}.stick{position:sticky;top:0}`;
	const body = '<div class="box"><b class="in">In</b></div><div class="turn"><b class="fix">Fix</b></div><div class="back"></div><div class="foot"></div><div class="mid"></div><div class="scroller"><b class="stick">S</b></div><dialog class="talk">Hi</dialog>';
	const made = [];
	for ( const code of [ '', script ] ) {
		const page = await open( css, body, 1300, code );
		await page.evaluate( () => document.querySelector( '.talk' ).showModal() );
		made.push( await Promise.all( [ '.in', '.fix', '.back', '.foot', '.mid', '.stick', '.talk' ].map( ( selector ) => top( page, selector ) ) ) );
	}
	assert.deepEqual( made[ 1 ], made[ 0 ] );
} );

test( 'without the toolbar nothing happens', async () => {
	const page = await browser.newPage();
	await page.setContent( `<!doctype html><style>.top{position:fixed;top:0}</style><header class="top">Mill</header><script>${ script }</script>` );
	assert.equal( await page.locator( '.top' ).getAttribute( 'style' ), null );
	assert.equal( await page.locator( 'html' ).getAttribute( 'style' ), null );
} );
