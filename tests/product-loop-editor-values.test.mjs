import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The block editor itself, around a stand-in for WooCommerce's product loop:
// the first product's card holds the real blocks, the others preview them.
const entry = `
import * as element from '@wordpress/element';
import * as data from '@wordpress/data';
import * as hooks from '@wordpress/hooks';
import * as blocks from '@wordpress/blocks';
import * as blockEditor from '@wordpress/block-editor';
import * as paragraph from '@wordpress/block-library/build-module/paragraph/index.mjs';
const el = element.createElement;
window.requests = [];
window.wp = { element, data, hooks, blocks, blockEditor, apiFetch: ( { path, data } ) => {
	window.requests.push( { path, items: data.items } );
	return Promise.resolve( data.items.map( ( { product } ) => window.prices[ product ] === undefined ? null : String( window.prices[ product ] ).startsWith( '<' ) ? window.prices[ product ] : '<p class="price wide" style="letter-spacing:2px" data-price>' + window.prices[ product ] + '</p>' ) );
} };
window.start = ( products, markup ) => {
	const { useBlockProps, useInnerBlocksProps, BlockContextProvider, BlockEditorProvider, BlockList, __experimentalUseBlockPreview: usePreview, store } = blockEditor;
	const Card = ( { blocks: list } ) => el( 'li', usePreview( { blocks: list } ) );
	const Active = () => el( 'li', useInnerBlocksProps( {}, { __unstableDisableLayoutClassNames: true } ) );
	blocks.registerBlockType( 'test/loop', { apiVersion: 3, title: 'Loop', category: 'text', attributes: {}, save: () => el( blockEditor.InnerBlocks.Content ), edit: ( { clientId } ) => {
		const list = data.useSelect( ( select ) => select( store ).getBlocks( clientId ), [ clientId ] );
		return el( 'ul', useBlockProps(), products.map( ( postId, i ) => el( BlockContextProvider, { key: postId, value: { postId, postType: 'product' } }, el( i ? Card : Active, { blocks: list } ) ) ) );
	} } );
	blocks.registerBlockType( paragraph.metadata, paragraph.settings );
	// WooCommerce's picture block, which leaves the picture's size out in the editor.
	blocks.registerBlockType( 'woocommerce/product-image', { apiVersion: 3, title: 'Image', category: 'text', attributes: { url: { type: 'string' } }, usesContext: [ 'postId' ], save: () => null, edit: ( { attributes } ) => el( 'div', useBlockProps(), el( 'a', null, el( 'img', { src: attributes.url, alt: '' } ) ) ) } );
	// WooCommerce's product list: the card being edited stands beside its hidden preview.
	blocks.registerBlockType( 'woocommerce/product-collection', { apiVersion: 3, title: 'Collection', category: 'text', attributes: { query: { type: 'object' } }, providesContext: { query: 'query' }, save: () => el( blockEditor.InnerBlocks.Content ), edit: () => el( 'div', useInnerBlocksProps( useBlockProps() ) ) } );
	blocks.registerBlockType( 'woocommerce/product-template', { apiVersion: 3, title: 'Template', category: 'text', attributes: {}, save: () => null, edit: () => el( 'ul', useBlockProps(), products.flatMap( ( id, i ) => [ ...( i ? [] : [ el( 'li', { key: 'active', className: 'wc-block-product' }, 'Active' ) ] ), el( 'li', { key: id, className: 'wc-block-product', style: i ? {} : { display: 'none' } }, 'Card' ) ] ) ) } );
	blocks.registerBlockType( 'core/query-pagination', { apiVersion: 3, title: 'Pagination', category: 'text', attributes: {}, usesContext: [ 'query' ], save: () => null, edit: () => el( 'nav', useBlockProps(), '1 2 3 4 5 ... 7' ) } );
	element.createRoot( document.getElementById( 'root' ) ).render( el( BlockEditorProvider, { value: blocks.parse( markup ), settings: {}, useSubRegistry: false }, el( BlockList ) ) );
};`;
const script = execFileSync( 'php', [ '-r', 'define( "ABSPATH", __DIR__ . "/" ); function wp_json_encode( $value ) { return json_encode( $value ); } require "includes/integrations/woocommerce/class-static-site-importer-product-grid-runtime.php"; echo json_encode( array( Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY, Static_Site_Importer_Product_Grid_Runtime::editor_script() ) );' ], { encoding: 'utf8' } );
const [ slotKey, runtime ] = JSON.parse( script );
const bundle = ( await build( { stdin: { contents: entry, resolveDir: process.cwd() }, bundle: true, write: false, format: 'iife', loader: { '.css': 'empty' }, define: { 'process.env.NODE_ENV': '"production"', 'globalThis.IS_GUTENBERG_PLUGIN': 'false', 'globalThis.IS_WORDPRESS_CORE': 'false', 'globalThis.SCRIPT_DEBUG': 'false' }, logLevel: 'error' } ) ).outputFiles[ 0 ].text;

const open = async ( browser, products, markup, prices = {}, style = '' ) => {
	const page = await browser.newPage();
	await page.setContent( `<!doctype html><style>${ style }</style><div id="root"></div>` );
	await page.addScriptTag( { content: bundle } );
	await page.addScriptTag( { content: runtime } );
	await page.evaluate( ( [ ids, saved, values ] ) => { window.prices = values; window.start( ids, saved ); }, [ products, markup, prices ] );
	return page;
};

test( 'an imported card picture has its size in the editor, as on the page', async () => {
	const picture = `data:image/svg+xml,${ encodeURIComponent( '<svg xmlns="http://www.w3.org/2000/svg" width="88" height="79"/>' ) }`;
	const image = ( className ) => `<!-- wp:woocommerce/product-image ${ JSON.stringify( { className, url: picture } ) } /-->`;
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await open( browser, [ 13, 12 ], `<!-- wp:test/loop -->${ image( 'photo ssi-item-template-card' ) }${ image( 'photo' ) }<!-- /wp:test/loop -->` );
		await page.waitForFunction( () => document.querySelectorAll( 'img' ).length === 4 && [ ...document.images ].every( ( one ) => one.complete ) );
		await page.waitForTimeout( 200 );
		assert.deepEqual( await page.locator( 'img' ).evaluateAll( ( all ) => all.map( ( one ) => [ one.getAttribute( 'width' ), one.getAttribute( 'height' ) ] ) ), [ [ '88', '79' ], [ null, null ], [ '88', '79' ], [ null, null ] ], 'only the imported card pictures' );
	} finally {
		await browser.close();
	}
} );

test( 'an imported card picture takes the size and files the page prints for its product', async () => {
	const picture = ( name, side ) => `data:image/svg+xml,${ encodeURIComponent( `<svg xmlns="http://www.w3.org/2000/svg" width="${ side }" height="${ side }"><desc>${ name }</desc></svg>` ) }`;
	const image = `<!-- wp:woocommerce/product-image ${ JSON.stringify( { className: 'ssi-item-template-card', url: picture( 'whole', 90 ), metadata: { staticSiteImporterFieldPresentation: { photoShape: '1/1' } } } ) } /-->`;
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await open( browser, [ 13, 12 ], `<!-- wp:test/loop -->${ image }<!-- /wp:test/loop -->`, { 13: `<img src="${ picture( 'whole', 90 ) }" width="937" height="931" loading="lazy" sizes="auto, 90px" srcset="${ picture( 'cut', 27 ) } 27w, ${ picture( 'cut twice', 54 ) } 54w, ${ picture( 'whole', 90 ) } 90w">` }, 'img{width:27px;height:27px}' );
		await page.waitForFunction( () => document.querySelectorAll( 'img' ).length === 2 && document.querySelector( 'img[srcset]' ) );
		await page.waitForTimeout( 300 );
		assert.deepEqual( await page.evaluate( () => window.requests.flatMap( ( { items } ) => items.map( ( { product } ) => product ) ) ), [ 13, 12 ] );
		const first = page.locator( 'img' ).first();
		const shown = () => first.evaluate( ( one ) => [ one.getAttribute( 'width' ), one.getAttribute( 'height' ), decodeURIComponent( one.currentSrc ).match( /<desc>(.*)<\/desc>/ )[ 1 ] ] );
		assert.deepEqual( await shown(), [ '937', '931', 'cut' ], 'although the editor holds the whole photo already' );
		await page.addStyleTag( { content: 'img{width:50px!important}' } );
		await page.waitForTimeout( 300 );
		assert.deepEqual( await shown(), [ '937', '931', 'cut twice' ], 'a wider card' );
	} finally {
		await browser.close();
	}
} );

test( 'pagination shows in the editor only for a list that can have a second page', async () => {
	const markup = ( perPage, inherit = false ) => `<!-- wp:woocommerce/product-collection ${ JSON.stringify( { query: { perPage, inherit } } ) } --><!-- wp:woocommerce/product-template /--><!-- wp:query-pagination /--><!-- /wp:woocommerce/product-collection -->`;
	const browser = await chromium.launch( { headless: true } );
	try {
		const shows = async ( products, saved ) => {
			const page = await open( browser, products, saved );
			await page.waitForSelector( 'nav', { state: 'attached' } );
			await page.waitForTimeout( 200 );
			const visible = await page.locator( 'nav' ).isVisible();
			await page.evaluate( () => window.wp.data.dispatch( 'core/block-editor' ).selectBlock( document.querySelector( 'nav' ).dataset.block ) );
			await page.waitForTimeout( 200 );
			assert.equal( await page.locator( 'nav' ).isVisible(), true, 'a selected block always shows' );
			await page.close();
			return visible;
		};
		assert.equal( await shows( [ 1, 2 ], markup( 3 ) ), false, 'two of at most three' );
		assert.equal( await shows( [ 1, 2, 3 ], markup( 3 ) ), true, 'a full page can have a next one' );
		assert.equal( await shows( [ 1 ], markup( 3, true ) ), true, 'the page size of an archive is not known here' );
	} finally {
		await browser.close();
	}
} );

test( 'each card of an imported product loop shows its own product in the editor', async () => {
	const slot = ( template ) => ( { metadata: { [ slotKey ]: { role: 'field', optional: false, values: [], ...( template ? { template: { product_id: 13, name: 'First', price: '30' } } : {} ) } } } );
	const markup = `<!-- wp:test/loop --><!-- wp:paragraph ${ JSON.stringify( { className: 'price', ...slot( true ) } ) } --><p class="price">30</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>each</p><!-- /wp:paragraph --><!-- /wp:test/loop -->`;
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		await page.setContent( '<!doctype html><div id="root"></div>' );
		await page.addScriptTag( { content: bundle } );
		await page.addScriptTag( { content: runtime } );
		// The site has no product 15 the user may read.
		await page.evaluate( ( saved ) => { window.prices = { 12: '20', 14: '45,50' }; window.start( [ 13, 12, 14, 15 ], saved ); }, markup );
		await page.waitForFunction( () => document.querySelectorAll( 'li' ).length === 4 );
		const cards = () => page.locator( 'li' ).evaluateAll( ( items ) => items.map( ( item ) => [ ...item.querySelectorAll( 'p' ) ].map( ( text ) => text.textContent.trim() ) ) );
		await page.waitForTimeout( 500 );
		assert.deepEqual( await cards(), [ [ '30', 'each' ], [ '20', 'each' ], [ '45,50', 'each' ], [ '30', 'each' ] ] );
		const requests = await page.evaluate( () => window.requests );
		assert.deepEqual( requests.map( ( { path, items } ) => [ path, items.map( ( { product } ) => product ) ] ), [ [ '/static-site-importer/v1/item-slots', [ 12, 14, 15 ] ] ], 'one request, and none for the template product' );
		assert.match( requests[ 0 ].items[ 0 ].block, new RegExp( `^<!-- wp:paragraph .*"${ slotKey }"[^]*<p class="price">30</p>` ) );
		const second = page.locator( 'li' ).nth( 1 ).locator( 'p' ).first();
		assert.deepEqual( await second.evaluate( ( node ) => [ node.classList.contains( 'wide' ), node.style.letterSpacing, node.hasAttribute( 'data-price' ), node.classList.contains( 'wp-block' ) ] ), [ true, '2px', true, true ], 'as the page prints it, and still a block' );
		// An owner's edit of the template reaches the other cards.
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data, store = select( 'core/block-editor' );
			window.prices = { 12: '21', 14: '46' };
			dispatch( 'core/block-editor' ).updateBlockAttributes( store.getBlocks()[ 0 ].innerBlocks[ 0 ].clientId, { content: '30 net' } );
		} );
		await page.waitForTimeout( 500 );
		assert.deepEqual( ( await cards() ).map( ( [ price ] ) => price ), [ '30 net', '21', '46', '30 net' ] );
		assert.deepEqual( errors, [] );
	} finally {
		await browser.close();
	}
} );
