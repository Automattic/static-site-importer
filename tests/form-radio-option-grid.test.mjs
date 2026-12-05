import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { IMPORTED_THEME_LAYOUT_CSS, editorDocument, frontDocument } from './fixtures/form-role-box-parity-jetpack-models.mjs';

// A source option group laid out as a grid (#3619): its items are the choice
// tiles. On the imported form the provider option list takes that grid, and
// the preserved source row around the provider field lays out nothing, so the
// tiles sit side by side in their own tracks on the front end and in the
// editor, as in the source.
const { chromium } = ( await import( 'playwright' ).catch( () => null ) ) ?? {};

const TOLERANCE = 1;
const TILES = {
	source: '.opts > label',
	front: '.wp-block-jetpack-option',
	editor: '[data-type="jetpack/option"]',
};

test( 'an option-group grid lays out the provider option tiles side by side', async ( t ) => {
	assert.ok( chromium, 'Playwright is required; run `npm install`' );
	assert.ok( existsSync( chromium.executablePath() ), `Playwright Chromium is missing at ${ chromium.executablePath() }; run \`npx playwright install chromium\`` );
	const form = JSON.parse( execFileSync( 'php', [ 'tests/fixtures/form-radio-option-grid-fixture.php' ], { encoding: 'utf8', env: process.env, maxBuffer: 64 * 1024 * 1024 } ) );
	const documents = {
		source: `<!doctype html><html><body>${ form.sourceHtml }</body></html>`,
		front: frontDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ),
		editor: editorDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ),
	};
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		for ( const width of [ 390, 768, 1440 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			const tiles = {};
			for ( const [ surface, html ] of Object.entries( documents ) ) {
				await page.setContent( html );
				tiles[ surface ] = await page.locator( TILES[ surface ] ).evaluateAll( ( nodes ) => nodes.map( ( node ) => {
					const rect = node.getBoundingClientRect();
					return { left: rect.left, top: rect.top, width: rect.width };
				} ) );
			}
			await t.test( `${ width }px`, () => {
				const [ a, b ] = tiles.source;
				assert.ok( Math.abs( a.top - b.top ) <= TOLERANCE && Math.abs( a.width - 283.5 ) <= TOLERANCE, `source tiles share a row of 1fr tracks: ${ JSON.stringify( tiles.source ) }` );
				for ( const surface of [ 'front', 'editor' ] ) {
					const actual = tiles[ surface ];
					assert.equal( actual.length, 2, `${ surface }: two option tiles` );
					const [ first, second ] = actual;
					assert.ok( Math.abs( first.top - second.top ) <= TOLERANCE, `${ surface }: tiles sit side by side: ${ JSON.stringify( actual ) }` );
					assert.ok( Math.abs( first.width - a.width ) <= TOLERANCE && Math.abs( second.width - b.width ) <= TOLERANCE, `${ surface }: each tile fills its 1fr track: ${ JSON.stringify( actual ) } vs ${ JSON.stringify( tiles.source ) }` );
					assert.ok( Math.abs( ( second.left - ( first.left + first.width ) ) - ( b.left - ( a.left + a.width ) ) ) <= TOLERANCE, `${ surface }: the source gap separates the tiles: ${ JSON.stringify( actual ) }` );
				}
			} );
		}
	} finally {
		await browser.close();
	}
} );
