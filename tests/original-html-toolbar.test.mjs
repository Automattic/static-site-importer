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

/** Changes a class, and says how far each transition of the element got in the middle of its time. */
const change = ( page, selector, name, force ) => page.evaluate( async ( [ to, className, on ] ) => {
	const node = document.querySelector( to );
	node.classList.toggle( className, on );
	await new Promise( ( done ) => requestAnimationFrame( () => requestAnimationFrame( done ) ) );
	const running = node.getAnimations().map( ( one ) => one.transitionProperty );
	node.getAnimations().forEach( ( one ) => { one.pause(); one.currentTime = one.effect.getComputedTiming().duration / 2; } );
	const opacity = Number( getComputedStyle( node ).opacity );
	node.getAnimations().forEach( ( one ) => one.play() );
	return { running, opacity };
}, [ selector, name, force ] );

test( 'pictures that take turns fade as designed, and are never written to', async () => {
	const css = '.hero{position:relative;height:500px}.slides{position:absolute;inset:0}.slides img{position:absolute;inset:0;opacity:0;transition:opacity .8s linear,transform 1.3s}.slides .show{opacity:1}';
	const page = await open( css, '<section class="hero"><div class="slides"><img class="a show" alt=""><img class="b" alt=""></div></section>' );
	await page.evaluate( () => {
		window.written = 0;
		new MutationObserver( ( all ) => ( window.written += all.length ) ).observe( document.querySelector( '.hero' ), { subtree: true, attributes: true, attributeFilter: [ 'style' ] } );
	} );
	assert.deepEqual( await change( page, '.a', 'show', false ), { running: [ 'opacity' ], opacity: 0.5 } );
	assert.deepEqual( await change( page, '.b', 'show', true ), { running: [ 'opacity' ], opacity: 0.5 } );
	assert.equal( await page.evaluate( () => window.written ), 0 );
} );

test( 'what is moved keeps its own fade, and is not moved slowly', async () => {
	for ( const [ place, start ] of [ [ 'position:fixed;top:0', '' ], [ 'position:sticky;top:0', '' ], [ 'position:absolute;top:0', '' ], [ '', 'position:fixed;inset:0;height:100vh' ] ] ) {
		const css = `.top{${ place };height:60px;opacity:0;transition:all .3s linear}.top.open{opacity:1;${ start }}`;
		const page = await open( css, '<header class="top">Mill</header>' );
		for ( const on of [ true, false, true ] ) {
			const { running, opacity } = await change( page, '.top', 'open', on );
			assert.equal( opacity, 0.5, `${ place || start }: it fades` );
			assert.ok( ! running.some( ( name ) => /margin|top|max/.test( name ) ), `${ place || start }: ${ running }` );
			assert.equal( await top( page, '.top' ), 32 );
			await page.waitForTimeout( 400 );
			assert.equal( await top( page, '.top' ), 32, 'and after the fade' );
		}
	}
} );

test( 'a place is not measured halfway', async () => {
	const opened = async ( css ) => {
		const page = await open( `.menu{position:fixed;left:0;right:0;overflow:hidden;transition:all .3s linear}${ css }`, '<nav class="menu"><p style="height:2000px;margin:0">A</p></nav>' );
		await page.evaluate( () => document.querySelector( '.menu' ).classList.add( 'open' ) );
		await page.waitForTimeout( 500 );
		return page.locator( '.menu' ).evaluate( ( node ) => { const box = node.getBoundingClientRect(); return [ box.top, box.bottom ]; } );
	};
	assert.deepEqual( await opened( '.menu{top:100%;height:100vh}.open{top:0}' ), [ 32, 800 ], 'its top' );
	assert.deepEqual( await opened( '.menu{top:0;margin-top:-300px;height:200px}.open{margin-top:10px}' ), [ 42, 242 ], 'its margin' );
	assert.deepEqual( await opened( '.menu{top:0;height:0}.open{height:100vh}' ), [ 32, 800 ], 'its height' );
	assert.deepEqual( await opened( '.menu{top:0;max-height:0}.open{max-height:100vh}' ), [ 32, 800 ], 'its greatest height' );
} );

test( 'what a panel holds is clear of the toolbar once the panel has slid in', async () => {
	for ( const [ away, here ] of [ [ 'transform:translateX(-100%)', 'transform:none' ], [ 'translate:-100%', 'translate:none' ], [ 'filter:blur(4px)', 'filter:none' ] ] ) {
		const page = await open( `.panel{position:fixed;inset:0;transition:all .3s linear;${ away }}.panel.open{${ here }}.close{position:fixed;top:0}`, '<div class="panel"><button class="close">Close</button></div>' );
		await page.evaluate( () => document.querySelector( '.panel' ).classList.add( 'open' ) );
		await page.waitForTimeout( 500 );
		assert.deepEqual( [ await top( page, '.panel' ), await top( page, '.close' ) ], [ 32, 32 ], here );
	}
} );

test( 'without the toolbar nothing happens', async () => {
	const page = await browser.newPage();
	await page.setContent( `<!doctype html><style>.top{position:fixed;top:0}</style><header class="top">Mill</header><script>${ script }</script>` );
	assert.equal( await page.locator( '.top' ).getAttribute( 'style' ), null );
	assert.equal( await page.locator( 'html' ).getAttribute( 'style' ), null );
} );
