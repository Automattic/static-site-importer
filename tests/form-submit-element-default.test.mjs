import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const TYPOGRAPHY = [ 'letterSpacing', 'textTransform', 'fontWeight', 'fontSize', 'fontFamily', 'lineHeight', 'borderTopLeftRadius' ];

for ( const [ name, args ] of [ [ 'authored typography', [] ], [ 'unauthored case, weight and corners', [ '--plain' ] ] ] ) test( `provider submit keeps its own typography over the projected button element default: ${ name }`, async () => {
	const fixture = JSON.parse( execFileSync( 'php', [ '-d', 'display_errors=stderr', 'tests/fixtures/form-submit-element-default.php', ...args ], { encoding: 'utf8' } ) );
	// The source's dominant link buttons project their look as the theme's
	// button element default, which the source submit does not share.
	assert.equal( fixture.element.typography?.letterSpacing, '2px' );
	assert.equal( fixture.element.border?.radius, '300px' );
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await browser.newPage();
		const presentation = ( selector ) => page.locator( selector ).evaluate( ( node, keys ) => {
			const style = getComputedStyle( node );
			return Object.fromEntries( keys.map( ( key ) => [ key, style[ key ] ] ) );
		}, TYPOGRAPHY );
		await page.setContent( fixture.source );
		const source = { button: await presentation( 'button[type="submit"]' ), label: await presentation( 'button[type="submit"] span' ) };
		assert.equal( source.button.letterSpacing, 'normal' );
		await page.setContent( `<style>${ fixture.global_styles }${ fixture.css }</style>${ fixture.html }` );
		assert.deepEqual( await presentation( 'button[type="submit"]' ), source.button, 'submit keeps its source typography and corners' );
		assert.deepEqual( await presentation( 'button[type="submit"] span' ), source.label, 'submit caption keeps its source typography' );
	} finally {
		await browser.close();
	}
} );

test( 'a link that submits takes no browser button look', async () => {
	const fixture = JSON.parse( execFileSync( 'php', [ '-d', 'display_errors=stderr', 'tests/fixtures/form-submit-element-default.php', '--link' ], { encoding: 'utf8' } ) );
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await browser.newPage();
		const look = ( selector ) => page.locator( selector ).evaluate( ( node, keys ) => {
			const style = getComputedStyle( node );
			return Object.fromEntries( keys.map( ( key ) => [ key, style[ key ] ] ) );
		}, [ ...TYPOGRAPHY, 'paddingTop', 'paddingLeft', 'borderTopWidth' ] );
		await page.setContent( fixture.source );
		const source = await look( 'a.submit-btn' );
		assert.equal( source.borderTopWidth, '0px' );
		const rowHeight = () => page.locator( 'form .actions' ).evaluate( ( row ) => row.getBoundingClientRect().height );
		const height = await rowHeight();
		await page.setContent( `<style>${ fixture.global_styles }${ fixture.css }</style>${ fixture.html }` );
		assert.deepEqual( await look( 'button[type="submit"]' ), source );
		assert.equal( await rowHeight(), height, 'the padding of an inline link adds no height' );
	} finally {
		await browser.close();
	}
} );
