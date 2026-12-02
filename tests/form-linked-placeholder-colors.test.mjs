import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

test( 'linked frontend and editor stylesheets preserve source placeholder colours', async () => {
	const fixture = JSON.parse( execFileSync( 'php', [ 'tests/smoke-form-linked-placeholder-colors.php', '--json' ], { encoding: 'utf8' } ) );
	const source = readFileSync( new URL( './fixtures/linked-placeholder-form.html', import.meta.url ), 'utf8' );
	const sourceCss = readFileSync( new URL( './fixtures/assets/form.css', import.meta.url ), 'utf8' );
	const scope = fixture.overlay.match( /\.ssi-form-[a-z][a-z0-9-]*--[0-9]+/ )[ 0 ].slice( 1 );
	const fields = [ ...fixture.markup.matchAll( /<!-- wp:jetpack\/input (.*?) -->/g ) ].map( ( match ) => JSON.parse( match[ 1 ] ) );
	assert.equal( fields.length, 2 );
	const controls = fields.map( ( attrs, index ) => {
		const tag = index === 0 ? 'input' : 'textarea';
		return `<div class="grunion-field-wrap"><${ tag } class="grunion-field ${ attrs.className ?? '' }" placeholder="${ attrs.placeholder }">${ tag === 'textarea' ? '</textarea>' : '' }</div>`;
	} ).join( '' );
	const provider = '.contact-form input::placeholder,.contact-form textarea::placeholder{color:inherit}';
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await browser.newPage();
		let linkedCss = sourceCss;
		await page.route( 'https://fixture.test/**', ( route ) => route.fulfill( {
			contentType: route.request().url().endsWith( '.css' ) ? 'text/css' : 'text/html',
			body: route.request().url().endsWith( '.css' ) ? ( linkedCss instanceof Map ? linkedCss.get( route.request().url() ) : linkedCss ) : source,
		} ) );
		const colours = () => page.locator( 'input,textarea' ).evaluateAll( ( nodes ) => nodes.map( ( node ) => ( {
			color: getComputedStyle( node, '::placeholder' ).color,
			opacity: getComputedStyle( node, '::placeholder' ).opacity,
		} ) ) );
		for ( const width of [ 600, 1000 ] ) {
			await page.setViewportSize( { width, height: 700 } );
			linkedCss = sourceCss;
			await page.goto( 'https://fixture.test/index.html' );
			const base = await colours();
			assert.equal( base[ 1 ].color, 'rgb(156, 163, 175)' );
			assert.equal( base[ 0 ].color, width < 800 ? 'rgb(156, 163, 175)' : 'rgb(37, 99, 235)' );
			await page.locator( 'textarea' ).focus();
			const focused = await colours();
			assert.equal( focused[ 1 ].color, 'rgb(190, 18, 60)' );
			// Both contexts load the same set of linked stylesheets.
			linkedCss = new Map( Object.entries( fixture.assets ).map( ( [ path, css ] ) => [ `https://fixture.test/${ path }`, css ] ) );
			const links = [ ...linkedCss.keys() ].map( ( url ) => `<link rel="stylesheet" href="${ url }">` ).join( '' );
			for ( const context of [ fixture.css, fixture.editor ] ) {
				await page.setContent( `${ links }<style>${ provider }${ context }</style><div class="editor-styles-wrapper"><form class="contact-form ${ scope }">${ controls }</form></div>` );
				assert.deepEqual( await colours(), base );
				await page.locator( 'textarea' ).focus();
				assert.deepEqual( await colours(), focused );
				await page.locator( 'textarea' ).blur();
				// The linked CSS also projects root variables onto the editor wrapper.
				await page.addStyleTag( { content: ':root,.editor-styles-wrapper{--hint-color:#15803d}' } );
				assert.equal( ( await colours() )[ 1 ].color, 'rgb(21, 128, 61)', 'authored variables remain live' );
			}
		}
	} finally {
		await browser.close();
	}
} );
