/** In the editor a kept design's photos and rows have the shape they have on the page. */
import assert from 'node:assert/strict';
import test, { after, before } from 'node:test';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const theme = 'includes/original-html-theme/';
const [ script, css ] = [ 'editor.js', 'editor.css' ].map( ( file ) => readFileSync( theme + file, 'utf8' ) );
const svg = ( width, height ) => `data:image/svg+xml,${ encodeURIComponent( `<svg xmlns="http://www.w3.org/2000/svg" width="${ width }" height="${ height }"/>` ) }`;
const photo = svg( 400, 300 );
let browser;
before( async () => { browser = await chromium.launch( { headless: true } ); } );
after( async () => { await browser.close(); } );

/** A stand-in for the editor: its frame, the blocks' attributes, and the markup core puts round them. */
async function edit( design, body, blocks, sprite = '' ) {
	const page = await browser.newPage( { viewport: { width: 1000, height: 800 } } );
	await page.setContent( '<!doctype html><style>iframe{width:900px;height:700px;border:0}</style><iframe name="editor-canvas"></iframe>' );
	await page.evaluate( ( [ html, attributes, icons ] ) => {
		const doc = document.querySelector( 'iframe' ).contentDocument;
		doc.open(); doc.write( html ); doc.close();
		window.importedDesign = { html: {}, body: {}, sprite: icons };
		window.blocks = attributes;
		const store = { getBlockAttributes: ( id ) => window.blocks[ id ] ?? null, getSelectedBlockClientId: () => null, getBlockEditingMode: () => 'default' };
		window.wp = { data: { select: () => store, dispatch: () => ( {} ), subscribe: ( run ) => run() }, domReady: ( run ) => run() };
	}, [ `<!doctype html><style>.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}body{margin:0}${ design }</style><style>${ css }</style><body class="is-root-container">${ body }`, blocks, sprite ] );
	await page.addScriptTag( { content: script } );
	await page.waitForTimeout( 250 );
	return page.frame( 'editor-canvas' );
}
const figure = ( id, style = 'height:auto', size = [ 400, 300 ] ) => `<figure class="wp-block wp-block-image" data-block="${ id }"><img src="${ photo }" width="${ size[ 0 ] }" height="${ size[ 1 ] }" style="${ style }"></figure>`;
const block = ( attrs, more = {} ) => ( { url: photo, metadata: { original: { src: photo, ...( attrs ? { attrs } : {} ) } }, ...more } );
const size = ( frame, selector ) => frame.locator( selector ).evaluate( ( node ) => [ node.offsetWidth, node.offsetHeight ] );

test( 'a photo has the height of the design, not of the file', async () => {
	const frame = await edit( ':is(#k,html) img{display:block;width:100%}:is(#k,html) h1 img{height:80px}', `<h1>${ figure( 'a' ) }</h1><div style="width:200px">${ figure( 'b' ) }</div>`, { a: block(), b: block() } );
	assert.deepEqual( await size( frame, 'h1 img' ), [ 900, 80 ] );
	assert.deepEqual( await size( frame, 'div img' ), [ 200, 150 ], 'one without a height keeps its shape' );
	// Core draws the block again, as when it is picked.
	await frame.locator( 'h1 img' ).evaluate( ( image ) => { image.style.height = 'auto'; image.setAttribute( 'height', '300' ); } );
	assert.deepEqual( await size( frame, 'h1 img' ), [ 900, 80 ], 'also after core writes its own again' );
} );

test( 'a photo has the size and style written on it', async () => {
	const frame = await edit( '', figure( 'a' ) + figure( 'b' ), { a: block( { width: '120', height: '40' } ), b: block( { style: 'width:50px;height:70px;object-position:10% 20%' } ) } );
	assert.deepEqual( await size( frame, '[data-block=a] img' ), [ 120, 40 ] );
	assert.deepEqual( await size( frame, '[data-block=b] img' ), [ 50, 70 ] );
	assert.equal( await frame.locator( '[data-block=b] img' ).evaluate( ( image ) => image.style.objectPosition ), '10% 20%' );
} );

test( 'a photo may be wider than what it is in, and one someone adds stays as core makes it', async () => {
	const frame = await edit( ':is(#k,html) .wide img{width:150%}', `<div class="wide" style="width:200px">${ figure( 'a' ) }</div>${ figure( 'new', 'height:auto;width:80px' ) }`, { a: block(), new: { url: photo, width: '80px' } } );
	assert.deepEqual( await size( frame, '.wide img' ), [ 300, 225 ] );
	assert.deepEqual( await size( frame, '[data-block=new] img' ), [ 80, 60 ] );
	assert.equal( await frame.locator( '[data-block=new] img' ).evaluate( ( image ) => image.style.height ), 'auto' );
} );

test( 'a photo shown because it is picked stays shown', async () => {
	const frame = await edit( '', figure( 'a' ), { a: block() } );
	await frame.locator( 'img' ).evaluate( ( image ) => { image.style.setProperty( 'opacity', '1', 'important' ); image.style.setProperty( 'display', 'block', 'important' ); } );
	await frame.waitForTimeout( 50 );
	assert.equal( await frame.locator( 'img' ).evaluate( ( image ) => image.style.cssText ), 'opacity: 1 !important; display: block !important;' );
} );

const text = ( inside ) => `<wp-inner-block-slot style="display:contents"><p class="wp-block is-inline-text" data-block="t" style="white-space:pre-wrap">${ inside }</p></wp-inner-block-slot>`;
const gap = ( frame ) => frame.evaluate( () => { const range = document.createRange(); range.selectNodeContents( document.querySelector( '.row p,.row' ).closest( '.row' ).querySelector( 'p' )?.firstChild ?? document.querySelector( '.row' ).firstChild ); const words = range.getBoundingClientRect(); const tag = document.querySelector( '.row b' ).getBoundingClientRect(); return [ Math.round( tag.left - words.right ), Math.round( tag.top - words.top ) ]; } );

test( 'words and a tag in a row keep their distance', async () => {
	for ( const rule of [ 'display:flex;gap:16px', 'display:flex;justify-content:space-between', 'display:flex;flex-direction:column;gap:5px', 'display:grid;grid-template-columns:1fr 2fr;gap:10px' ] ) {
		const made = [];
		for ( const inside of [ '3 days<b>CHF 690</b>', text( '3 days<b>CHF 690</b>' ) ] ) {
			made.push( await gap( await edit( `:is(#k,html) .row{${ rule }}`, `<span class="row">${ inside }</span>`, {} ) ) );
		}
		assert.deepEqual( made[ 1 ], made[ 0 ], rule );
	}
} );

test( 'a text that is one thing, or is not in a row, stays as it is', async () => {
	const frame = await edit( ':is(#k,html) .row{display:flex}', `<span class="row">${ text( 'Only words' ) }</span><span>${ text( 'Some <b>bold</b> words' ) }</span>`, {} );
	assert.equal( await frame.locator( '[data-design-row]' ).count(), 0 );
	await frame.locator( '.row p' ).evaluate( ( node ) => { node.innerHTML = 'Now <b>two</b>'; } );
	await frame.waitForTimeout( 150 );
	assert.equal( await frame.locator( '.row [data-design-row="flex alone"]' ).count(), 1, 'it follows what is typed' );
} );

test( 'a label the design keeps on one line stays on it', async () => {
	const label = ( name ) => `<p class="wp-block rich-text ${ name }" data-block="${ name }" style="white-space:pre-wrap">Two words</p>`;
	const frame = await edit( ':is(#k,html) p{width:10px;line-height:20px}:is(#k,html) .label{white-space:nowrap}', label( 'label' ) + label( 'text' ), {} );
	assert.equal( ( await size( frame, '.label' ) )[ 1 ], 20 );
	assert.equal( ( await size( frame, '.text' ) )[ 1 ], 40 );
	assert.equal( await frame.locator( '.label' ).evaluate( ( node ) => node.style.whiteSpace ), 'pre-wrap', 'what core wrote is still there' );
} );

test( 'the icons are there and nothing of them runs', async () => {
	const ran = "(parent.ran=parent.ran||[]).push(1)";
	const frame = await edit( '', '<p>Hello</p>', {}, `<svg hidden onload="${ ran }"><symbol id="a"><path d="M0 0"/></symbol><foreignObject><img src="x:" onerror="${ ran }"></foreignObject><a href=" javascript:${ ran }">a</a></svg><img src="x:" onerror="${ ran }"><script>${ ran }</script>` );
	assert.equal( await frame.locator( 'symbol#a path' ).count(), 1 );
	assert.equal( await frame.locator( 'script,foreignObject,[onload],[onerror],[href*="javascript"]' ).count(), 0 );
	assert.equal( await frame.evaluate( () => parent.ran ?? window.ran ), undefined );
} );
