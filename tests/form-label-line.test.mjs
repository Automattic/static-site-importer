import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';
import { IMPORTED_THEME_LAYOUT_CSS, editorDocument, frontDocument } from './fixtures/form-role-box-parity-jetpack-models.mjs';

// A label holds its text, its required marker and the source's `::before` and
// `::after` on one line. Jetpack's editor puts the text in an element of its
// own inside the label block, so the others must still share its line, or every
// field is a line taller in the editor than on the published page.
test( 'an imported form label is as tall in the editor as on the front end', async () => {
	const { forms: [ form ] } = JSON.parse( execFileSync( 'php', [ 'tests/fixtures/form-responsive-border-fixture.php', 'form-label-line.html' ], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 } ) );
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		const heights = async ( html, selector ) => {
			await page.setContent( html );
			return page.locator( selector ).evaluateAll( ( labels ) => labels.map( ( label ) => Math.round( label.getBoundingClientRect().height ) ) );
		};
		for ( const width of [ 390, 1440 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			const front = await heights( frontDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ), 'label.grunion-field-label' );
			const editor = await heights( editorDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ), '[data-type="jetpack/label"]' );
			assert.equal( front.length, 6 );
			assert.equal( editor.length, 6 );
			// The marker's own font moves its line by a fraction of a pixel.
			assert.ok( front.every( ( height, index ) => Math.abs( height - editor[ index ] ) <= 1 ), `${ width }px: front ${ front }, editor ${ editor }` );
		}
	} finally {
		await browser.close();
	}
} );
