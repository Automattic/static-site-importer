/** Regression for #4349: what a phone field's country trigger paints before and after a country is chosen. */
import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

// The rules of Jetpack's combobox stylesheet that lay the trigger out.
const PROVIDER = '.jetpack-field__input-phone-wrapper{display:flex}.jetpack-combobox-trigger{align-items:center;background:#0000;border:0;color:inherit;display:flex;font:inherit;gap:.4em;justify-content:space-between;padding:0;width:100%}.jetpack-combobox-trigger-arrow{align-items:center;display:flex;justify-content:center;margin-left:4px;width:.6em}.jetpack-combobox-trigger-arrow svg{height:100%;width:100%}.jetpack-combobox-selected{white-space:nowrap}';

test( 'the source icon shows until a country is chosen, then the provider flag shows alone', async () => {
	const { source, front, css } = JSON.parse( execFileSync( 'php', [ 'tests/smoke-form-phone-country-icon.php', '--json' ], { encoding: 'utf8' } ) );
	const authored = source.match( /<style>([\s\S]*?)<\/style>/ )[ 1 ];
	const browser = await chromium.launch( { headless: true } );
	try {
		const page = await browser.newPage();
		const imported = async ( overlay ) => {
			await page.setContent( `<!doctype html><style>${ PROVIDER }${ authored }${ overlay }</style>${ front }` );
		};
		const trigger = () => page.evaluate( () => {
			const button = document.querySelector( '.jetpack-combobox-trigger' );
			const left = button.getBoundingClientRect().left;
			const icon = getComputedStyle( button.querySelector( '.jetpack-combobox-selected' ), '::before' );
			const arrow = button.querySelector( '.jetpack-combobox-trigger-arrow' ).getBoundingClientRect();
			return { icon: icon.content === 'none' ? null : { width: icon.width, height: icon.height, color: icon.backgroundColor, drawn: icon.maskImage.startsWith( 'url("data:image/svg+xml,' ) }, arrow: arrow.left + arrow.width / 2 - left, width: button.getBoundingClientRect().width };
		} );
		// Jetpack writes the chosen country's flag and dial code into these two spans.
		const choose = ( flag, code ) => page.evaluate( ( texts ) => document.querySelectorAll( '.jetpack-combobox-selected' ).forEach( ( node, index ) => {
			node.textContent = texts[ index ];
		} ), [ flag, code ] );

		await page.setContent( source );
		const expected = await page.evaluate( () => {
			const button = document.querySelector( '.prefix button' ).getBoundingClientRect();
			const arrow = document.querySelector( '.open' ).getBoundingClientRect();
			return { arrow: arrow.left + arrow.width / 2 - button.left, width: button.width };
		} );

		// The arrow Jetpack prints is 10 by 6; the source one shows in its place, centred on it.
		const drawnArrow = () => page.evaluate( () => {
			const node = document.querySelector( '.jetpack-combobox-trigger-arrow' );
			const drawing = getComputedStyle( node, '::before' );
			return { width: drawing.width, height: drawing.height, drawn: drawing.maskImage.startsWith( 'url("data:image/svg+xml,' ), provider: node.querySelector( 'svg' ).getClientRects().length };
		} );
		const sourceArrow = { width: '16px', height: '16px', drawn: true, provider: 0 };
		await imported( css );
		assert.deepEqual( await drawnArrow(), sourceArrow );
		const unselected = await trigger();
		assert.deepEqual( unselected.icon, { width: '24px', height: '24px', color: 'rgb(0, 71, 255)', drawn: true } );
		assert.ok( Math.abs( unselected.arrow - expected.arrow ) < 1, `arrow at ${ unselected.arrow }, source ${ expected.arrow }` );
		assert.ok( Math.abs( unselected.width - expected.width ) < 1, `trigger ${ unselected.width } wide, source ${ expected.width }` );

		await choose( '🇫🇷', '+33' );
		const selected = await trigger();
		assert.equal( selected.icon, null );
		assert.deepEqual( await drawnArrow(), sourceArrow );
		// A selected country keeps the provider's own layout.
		await imported( css.split( '\n' ).filter( ( rule ) => ! rule.includes( 'jetpack-combobox' ) ).join( '\n' ) );
		await choose( '🇫🇷', '+33' );
		assert.deepEqual( selected, await trigger() );

		await imported( css );
		await choose( '🇫🇷', '+33' );
		await choose( '', '' );
		assert.deepEqual( await trigger(), unselected );
	} finally {
		await browser.close();
	}
} );
