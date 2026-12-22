import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { IMPORTED_THEME_LAYOUT_CSS, editorDocument, frontDocument } from './fixtures/form-role-box-parity-jetpack-models.mjs';

// An imported form keeps the source form's geometry. Each reduced source form
// in tests/fixtures/form-source-geometry-fixture.php is rendered as the source
// page, as the front end (Jetpack's server render through the provider runtime
// filters) and as the editor canvas, at phone, tablet and desktop widths. The
// form box and every control (and the submit) must sit at the same place, at
// the same size, on all three surfaces.
const { chromium } = ( await import( 'playwright' ).catch( () => null ) ) ?? {};

const TOLERANCE = 1;
const VIEWPORTS = [ 390, 768, 1440 ];

const transformer = process.env.STATIC_SITE_IMPORTER_BLOCKS_ENGINE_PATH
	? `${ process.env.STATIC_SITE_IMPORTER_BLOCKS_ENGINE_PATH.replace( /\/$/, '' ) }/php-transformer.php`
	: 'vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

// Per surface: the form box, and the boxes standing for each source control in
// source order (Jetpack renders one field per control, then the submit).
const SURFACES = {
	source: {
		form: 'main form',
		parentBox: 'main > div',
		controls: 'form :is(input:not([type="hidden"]), select, textarea, button[type="submit"])',
		choices: 'label:has(> input[type="checkbox"])',
	},
	front: {
		form: '.wp-block-jetpack-contact-form > .wp-block-group',
		parentBox: '#ssi-role-root > div:not([class*="ssi-form-"])',
		controls: '[data-jp-field-id] :is(input:not([type="hidden"]):not(.jetpack-combobox-search), select, textarea), .wp-block-button__link',
		choices: 'label.grunion-field-label.checkbox',
	},
	editor: {
		form: '[data-type="jetpack/contact-form"] [data-type="core/group"]',
		parentBox: '#ssi-role-root > div:not([data-type])',
		controls: ':is([data-type="jetpack/input"], [data-type="jetpack/phone-input"], input.jetpack-field-option__checkbox, [data-type="core/button"] .wp-block-button__link)',
		choices: '.jetpack-field-option__label-wrapper > .rich-text',
	},
};

/** In-page: the form box and each control box, relative to the form's origin. */
function measure( { form, controls, parentBox, choices } ) {
	const root = document.querySelector( form );
	if ( ! root ) {
		return null;
	}
	const origin = root.getBoundingClientRect();
	const box = ( node ) => {
		const rect = node.getBoundingClientRect();
		return { left: rect.left - origin.left, top: rect.top - origin.top, width: rect.width, height: rect.height };
	};
	// A checkbox paints its own box per surface; its corners are not authored.
	const corners = ( node ) => {
		if ( node.matches( '[type="checkbox"]' ) ) {
			return {};
		}
		const style = getComputedStyle( node );
		return Object.fromEntries( [ 'TopLeft', 'TopRight', 'BottomRight', 'BottomLeft' ].map( ( corner ) => [ `radius${ corner }`, parseFloat( style[ `border${ corner }Radius` ] ) ] ) );
	};
	// Decorative images inside the form (a field's leading icon): their box,
	// and whether they paint at their own centre rather than under a sibling.
	const decorations = [ ...root.querySelectorAll( 'img' ) ].map( ( node ) => {
		const rect = node.getBoundingClientRect();
		const hit = document.elementFromPoint( rect.left + rect.width / 2, rect.top + rect.height / 2 );
		return { ...box( node ), painted: hit === node ? 1 : 0 };
	} );
	// The source parent the case wraps the form in: its box, relative to the
	// form, shows whether the form's vertical margins still collapse through it.
	const parent = document.querySelector( parentBox );
	// Copy the page keeps beside the provider form sits where it sat in the source.
	const copy = document.querySelector( '.terms' );
	const beside = copy ? { copyLeft: copy.getBoundingClientRect().left - origin.left, copyTop: copy.getBoundingClientRect().top - origin.top } : {};
	const placement = parent ? { parentTop: parent.getBoundingClientRect().top - origin.top, parentHeight: parent.getBoundingClientRect().height } : {};
	// Where a single checkbox's text starts, and where its last line ends.
	const choiceTexts = [ ...document.querySelectorAll( choices ) ].map( ( node ) => {
		const walker = document.createTreeWalker( node, NodeFilter.SHOW_TEXT, ( text ) => text.data.trim() ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP );
		const first = walker.nextNode();
		const start = document.createRange();
		start.setStart( first, first.data.search( /\S/ ) );
		start.setEnd( first, first.data.search( /\S/ ) + 1 );
		const all = document.createRange();
		all.setStart( first, first.data.search( /\S/ ) );
		all.setEndAfter( node.lastChild );
		const from = start.getBoundingClientRect();
		return { left: from.left - origin.left, top: from.top - origin.top, bottom: all.getBoundingClientRect().bottom - origin.top };
	} );
	return { choiceTexts, form: { width: origin.width, height: origin.height, ...placement, ...beside }, controls: [ ...document.querySelectorAll( controls ) ].map( ( node ) => ( { ...box( node ), ...corners( node ) } ) ), decorations };
}

/** Differences over the tolerance between two surfaces' boxes. */
function differences( expected, actual ) {
	const out = [];
	const compare = ( label, a, b ) => {
		for ( const key of Object.keys( a ) ) {
			if ( Math.abs( a[ key ] - b[ key ] ) > TOLERANCE ) {
				out.push( `${ label } ${ key }: ${ Math.round( a[ key ] * 10 ) / 10 } vs ${ Math.round( b[ key ] * 10 ) / 10 }` );
			}
		}
	};
	compare( 'form', expected.form, actual.form );
	if ( expected.controls.length !== actual.controls.length ) {
		out.push( `control count: ${ expected.controls.length } vs ${ actual.controls.length }` );
		return out;
	}
	expected.controls.forEach( ( control, index ) => compare( `control ${ index }`, control, actual.controls[ index ] ) );
	assert.equal( actual.choiceTexts.length, expected.choiceTexts.length, 'every single checkbox keeps its text' );
	expected.choiceTexts.forEach( ( text, index ) => compare( `choice text ${ index }`, text, actual.choiceTexts[ index ] ) );
	if ( expected.decorations && actual.decorations ) {
		if ( expected.decorations.length !== actual.decorations.length ) {
			out.push( `decoration count: ${ expected.decorations.length } vs ${ actual.decorations.length }` );
			return out;
		}
		expected.decorations.forEach( ( decoration, index ) => compare( `decoration ${ index }`, decoration, actual.decorations[ index ] ) );
	}
	return out;
}

test( 'imported forms keep the source form geometry on the front end and in the editor', async ( t ) => {
	assert.ok( chromium, 'Playwright is required; run `npm install`' );
	assert.ok( existsSync( chromium.executablePath() ), `Playwright Chromium is missing at ${ chromium.executablePath() }; run \`npx playwright install chromium\`` );
	assert.ok( existsSync( transformer ), `Blocks Engine transformer is missing at ${ transformer }` );
	const { forms } = JSON.parse( execFileSync( 'php', [ 'tests/fixtures/form-source-geometry-fixture.php' ], { encoding: 'utf8', env: process.env, maxBuffer: 64 * 1024 * 1024 } ) );
	const browser = await chromium.launch();
	const results = [];
	try {
		const page = await browser.newPage();
		for ( const form of forms ) {
			const documents = { source: `<!doctype html><html><body>${ form.sourceHtml }</body></html>`, front: frontDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ), editor: editorDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ) };
			for ( const width of VIEWPORTS ) {
				await page.setViewportSize( { width, height: 1200 } );
				const boxes = {};
				for ( const [ surface, html ] of Object.entries( documents ) ) {
					await page.setContent( html );
					// The intrinsic-width reduction only compares the native control
					// widths, not the placement of the converted Send button.
					if ( surface !== 'source' && form.name !== 'intrinsic_width' ) {
						const slots = await page.locator( '.wp-block-buttons[class*="-destination-slot"]' ).evaluateAll( ( nodes ) => nodes.map( ( node ) => getComputedStyle( node ).display ) );
						assert.ok( slots.length, `${ form.name } ${ surface }: submit keeps its required buttons parent` );
						assert.ok( slots.every( ( display ) => display === 'contents' ), `${ form.name } ${ surface }: the required parent does not introduce a source layout box` );
					}
					const selectors = 'source' === surface && form.sourceForm ? { ...SURFACES.source, form: form.sourceForm } : SURFACES[ surface ];
					boxes[ surface ] = await page.evaluate( measure, selectors );
				}
				results.push( { form: form.name, width, boxes } );
			}
		}
	} finally {
		await browser.close();
	}
	if ( process.env.SSI_GEOMETRY_REPORT ) {
		console.log( JSON.stringify( results, null, '\t' ) );
	}
	const editorParity = Object.fromEntries( forms.map( ( form ) => [ form.name, form.editorParity ] ) );
	for ( const { form, width, boxes } of results ) {
		await t.test( `${ form } at ${ width }px`, () => {
			for ( const surface of [ 'source', 'front', 'editor' ] ) {
				assert.ok( boxes[ surface ], `${ surface }: the form box renders` );
			}
			if ( form === 'intrinsic_width' ) {
				[ 255, 255, 222, 284 ].forEach( ( expected, index ) => {
					const source = boxes.source.controls[ index ]?.width;
					const front = boxes.front.controls[ index ]?.width;
					assert.ok( Math.abs( source - expected ) <= TOLERANCE, `source: control ${ index } is ${ source }px, expected ≈${ expected }px` );
					assert.ok( Math.abs( front - source ) <= TOLERANCE, `front: control ${ index } is ${ front }px, expected ≈${ source }px` );
				} );
				return;
			}
			// The front end against the source, and the editor against the front end.
			const editor = editorParity[ form ] ? { ...boxes.editor, decorations: undefined } : null;
			assert.deepEqual( [
				...differences( boxes.source, boxes.front ).map( ( line ) => `front ${ line }` ),
				// Jetpack's editor renders no space between the checkbox and its text.
				...( editor ? differences( { ...boxes.front, decorations: undefined, choiceTexts: boxes.front.choiceTexts.map( ( { top, bottom } ) => ( { top, bottom } ) ) }, editor ).map( ( line ) => `editor ${ line }` ) : [] ),
			], [] );
		} );
	}
} );
