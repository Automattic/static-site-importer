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
//
// The provider fieldset stands for the source fieldset (#3624): it takes the
// source fieldset's box (padding, border, margin, explicit zeros included)
// over the provider's own fieldset defaults, and the preserved group that kept
// the source fieldset's classes draws no second box around it. That group is a
// block of its own, so a box its owner gives it in the editor shows.
const { chromium } = ( await import( 'playwright' ).catch( () => null ) ) ?? {};

const TOLERANCE = 1;
const SELECTORS = {
	source: { tiles: '.opts > label', fieldset: 'fieldset.fs', legend: 'fieldset.fs > legend' },
	front: { tiles: '.wp-block-jetpack-option', fieldset: 'fieldset.jetpack-field-multiple__fieldset', legend: 'fieldset.jetpack-field-multiple__fieldset > legend' },
	// The editor renders the radio field as one box with no fieldset or legend.
	editor: { tiles: '[data-type="jetpack/option"]', fieldset: '[data-type="jetpack/field-radio"]', legend: null },
};
const BOX = [ 'top', 'right', 'bottom', 'left' ].flatMap( ( side ) => [ `padding-${ side }`, `margin-${ side }`, `border-${ side }-width`, `border-${ side }-style` ] );

function documentsFor( variant ) {
	const form = JSON.parse( execFileSync( 'php', [ 'tests/fixtures/form-radio-option-grid-fixture.php', ...( variant ? [ variant ] : [] ) ], { encoding: 'utf8', env: process.env, maxBuffer: 64 * 1024 * 1024 } ) );
	return {
		source: `<!doctype html><html><body>${ form.sourceHtml }</body></html>`,
		front: frontDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ),
		editor: editorDocument( form, { layoutCss: IMPORTED_THEME_LAYOUT_CSS } ),
	};
}

async function measure( page, html, selectors ) {
	await page.setContent( html );
	return page.evaluate( ( { selectors: s, box } ) => {
		const rect = ( node ) => {
			const r = node.getBoundingClientRect();
			return { left: r.left, top: r.top, width: r.width };
		};
		const column = document.querySelector( 'div[style*="width:576px"]' );
		const fieldset = document.querySelector( s.fieldset );
		const legend = s.legend ? document.querySelector( s.legend ) : null;
		const style = fieldset ? getComputedStyle( fieldset ) : null;
		// The owner's spacing and border, saved on the group around the field.
		const group = document.querySelector( '.wp-block-group.fs' );
		const owned = [ 'padding-top', 'margin-top', 'border-top-width' ];
		const measuredTiles = [ ...document.querySelectorAll( s.tiles ) ].map( rect );
		const measuredLegend = legend ? rect( legend ) : null;
		owned.forEach( ( property ) => group?.style.setProperty( property, '23px' ) );
		group?.style.setProperty( 'border-top-style', 'solid' );
		return {
			column: column ? rect( column ) : null,
			tiles: measuredTiles,
			legend: measuredLegend,
			owned: group ? owned.map( ( property ) => getComputedStyle( group ).getPropertyValue( property ) ) : null,
			box: style ? Object.fromEntries( box.map( ( property ) => [ property, style.getPropertyValue( property ) ] ) ) : null,
		};
	}, { selectors, box: BOX } );
}

test( 'an option-group grid lays out the provider option tiles side by side', async ( t ) => {
	assert.ok( chromium, 'Playwright is required; run `npm install`' );
	assert.ok( existsSync( chromium.executablePath() ), `Playwright Chromium is missing at ${ chromium.executablePath() }; run \`npx playwright install chromium\`` );
	const variants = { reduced: documentsFor( null ), boxed: documentsFor( 'boxed' ) };
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		for ( const [ variant, documents ] of Object.entries( variants ) ) {
			for ( const width of [ 390, 768, 1440 ] ) {
				await page.setViewportSize( { width, height: 900 } );
				const measured = {};
				for ( const [ surface, html ] of Object.entries( documents ) ) {
					measured[ surface ] = await measure( page, html, SELECTORS[ surface ] );
				}
				await t.test( `${ variant } ${ width }px`, () => {
					const [ a, b ] = measured.source.tiles;
					assert.ok( Math.abs( a.top - b.top ) <= TOLERANCE, `source tiles share a row: ${ JSON.stringify( measured.source.tiles ) }` );
					if ( 'reduced' === variant ) {
						assert.ok( Math.abs( a.width - 283.5 ) <= TOLERANCE, `source tiles fill 1fr tracks: ${ JSON.stringify( measured.source.tiles ) }` );
					}
					for ( const surface of [ 'front', 'editor' ] ) {
						const { tiles: actual, box, column, owned } = measured[ surface ];
						assert.equal( actual.length, 2, `${ surface }: two option tiles` );
						const [ first, second ] = actual;
						assert.ok( Math.abs( first.top - second.top ) <= TOLERANCE, `${ surface }: tiles sit side by side: ${ JSON.stringify( actual ) }` );
						assert.ok( Math.abs( first.width - a.width ) <= TOLERANCE && Math.abs( second.width - b.width ) <= TOLERANCE, `${ surface }: each tile fills its 1fr track: ${ JSON.stringify( actual ) } vs ${ JSON.stringify( measured.source.tiles ) }` );
						assert.ok( Math.abs( ( second.left - ( first.left + first.width ) ) - ( b.left - ( a.left + a.width ) ) ) <= TOLERANCE, `${ surface }: the source gap separates the tiles: ${ JSON.stringify( actual ) }` );
						assert.deepEqual( owned, [ '23px', '23px', '23px' ], `${ surface }: the group around the field shows the box its owner sets` );
						assert.deepEqual( box, measured.source.box, `${ surface }: the provider fieldset carries the source fieldset box` );
						assert.ok( Math.abs( ( first.left - column.left ) - ( a.left - measured.source.column.left ) ) <= TOLERANCE, `${ surface }: the fieldset box insets the tiles once: ${ first.left - column.left } vs ${ a.left - measured.source.column.left }` );
					}
					// The option grid starts below the legend as in the source. The
					// editor has no legend: the producer reports no presentation for
					// it, so its caption typography is not compared here.
					const { tiles: [ first ], legend } = measured.front;
					assert.ok( Math.abs( ( first.top - legend.top ) - ( a.top - measured.source.legend.top ) ) <= TOLERANCE, `front: tiles start below the legend as in the source: ${ first.top - legend.top } vs ${ a.top - measured.source.legend.top }` );
				} );
			}
		}
	} finally {
		await browser.close();
	}
} );

// Radio groups whose row comes from inline labels, a flex fieldset, or a plain
// flex or grid wrapper (#4569): choices the source shows on one line stay on
// one line at every width, and choices it stacks stay stacked.
test( 'radio options share a line exactly where the source choices do', async ( t ) => {
	assert.ok( chromium, 'Playwright is required; run `npm install`' );
	const documents = documentsFor( 'rows' );
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage();
		const read = async ( html, group, option ) => {
			await page.setContent( html );
			return page.evaluate( ( [ g, o ] ) => [ ...document.querySelectorAll( g ) ].map( ( node ) => {
				const options = [ ...node.querySelectorAll( o ) ];
				const boxes = options.map( ( label ) => label.getBoundingClientRect() );
				return {
					sideBySide: boxes.slice( 1 ).map( ( b, i ) => boxes[ i ].bottom > b.top && b.left >= boxes[ i ].right - 1 ),
					gap: boxes[ 1 ].left - boxes[ 0 ].right,
					captionsBeside: options.every( ( label ) => {
						const caption = document.createRange();
						const walker = document.createTreeWalker( label, NodeFilter.SHOW_TEXT, ( node ) => node.data.trim() ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP );
						caption.selectNodeContents( walker.nextNode() );
						const text = caption.getBoundingClientRect();
						const input = label.querySelector( 'input' ).getBoundingClientRect();
						return text.left >= input.right && text.top < input.bottom && text.bottom > input.top;
					} ),
				};
			} ), [ group, option ] );
		};
		for ( const width of [ 390, 768, 1440 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			const source = await read( documents.source, 'fieldset', 'label' );
			assert.equal( source.length, 28 );
			assert.ok( source.some( ( group ) => group.sideBySide[ 0 ] ) && source.some( ( group ) => ! group.sideBySide[ 0 ] ) );
			for ( const [ surface, option ] of [ [ 'front', '.wp-block-jetpack-option' ], [ 'editor', '[data-type="jetpack/option"]' ] ] ) {
				const actual = await read( documents[ surface ], SELECTORS[ surface ].fieldset, option );
				await t.test( `${ surface } ${ width }px`, () => {
					assert.deepEqual( actual.map( ( group ) => group.sideBySide ), source.map( ( group ) => group.sideBySide ) );
					// The editor still drops the caption where only a width makes the label a block (`narrow-label`).
					assert.deepEqual( actual.flatMap( ( group, index ) => group.captionsBeside ? [] : [ index ] ), surface === 'editor' && width === 390 ? [ 5 ] : [], 'each caption stays beside its control' );
					for ( const [ index, group ] of source.entries() ) {
						if ( group.sideBySide[ 0 ] ) {
							assert.ok( Math.abs( actual[ index ].gap - group.gap ) <= 5, `group ${ index } gap: ${ actual[ index ].gap } vs ${ group.gap }` );
						}
					}
				} );
			}
		}
	} finally {
		await browser.close();
	}
} );

// Checkbox groups whose options each sit in a wrapper: chips keep the source
// tracks or wrapping row, its font and its hidden input, and a drawn box stays
// drawn. A hidden input is still focusable, and the chip shows its state.
test( 'checkbox options keep the source layout, font and drawn control', async () => {
	assert.ok( chromium, 'Playwright is required; run `npm install`' );
	const { source, front } = documentsFor( 'checkboxes' );
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage( { viewport: { width: 1440, height: 900 } } );
		const read = ( html, group ) => page.setContent( html ).then( () => page.evaluate( ( [ option, text ] ) => {
			const labels = [ ...document.querySelectorAll( option ) ];
			const origin = labels[ 0 ].getBoundingClientRect();
			return labels.map( ( label ) => {
				const rect = label.getBoundingClientRect();
				const caption = label.querySelector( text );
				const style = getComputedStyle( caption );
				const box = label.querySelector( '.box' ) ?? label.querySelector( 'input' );
				const drawn = getComputedStyle( box );
				const at = box.getBoundingClientRect();
				const hidden = drawn.clipPath === 'inset(50%)';
				return {
					left: Math.round( rect.left - origin.left ),
					top: Math.round( rect.top - origin.top ),
					width: Math.round( rect.width ),
					font: `${ style.fontFamily } ${ style.fontSize } ${ style.color }`,
					box: hidden ? 'hidden' : `${ Math.round( at.width ) }x${ Math.round( at.height ) } ${ drawn.borderTopWidth } ${ drawn.borderTopStyle } ${ drawn.borderTopColor }`,
				};
			} );
		}, group ) );
		const sourceGroups = [ '.grid', '.row', '.list' ];
		for ( const [ index, name ] of sourceGroups.entries() ) {
			const expected = await read( source, [ `${ name } label`, 'span:last-child' ] );
			await page.setContent( front );
			const scope = await page.evaluate( ( at ) => document.querySelectorAll( 'fieldset.jetpack-field-multiple__fieldset' )[ at ].parentElement.dataset.jpFieldId, index );
			const actual = await read( front, [ `[data-jp-field-id="${ scope }"] .wp-block-jetpack-option`, '.grunion-field-text' ] );
			assert.deepEqual( actual, expected, name );
		}

		const paint = ( at ) => page.locator( '.wp-block-jetpack-option' ).nth( at ).evaluate( ( option ) => {
			const style = getComputedStyle( option );
			return { checked: option.querySelector( 'input' ).checked, shadow: style.boxShadow, outline: style.outlineStyle, box: getComputedStyle( option.querySelector( 'input' ) ).backgroundColor };
		} );
		const idle = await paint( 0 );
		await page.locator( '.wp-block-jetpack-option input' ).first().focus();
		await page.keyboard.press( 'Space' );
		const selected = await paint( 0 );
		assert.ok( selected.checked && ! idle.checked, 'the keyboard selects a chip' );
		assert.notEqual( selected.shadow, idle.shadow, 'a selected chip shows it' );
		assert.notEqual( selected.outline, idle.outline, 'a focused chip shows it' );
		const empty = await paint( 7 );
		await page.locator( '.wp-block-jetpack-option' ).nth( 7 ).click();
		assert.notEqual( ( await paint( 7 ) ).box, empty.box, 'a checked drawn box shows it' );
	} finally {
		await browser.close();
	}
} );
