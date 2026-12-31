import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

// What Jetpack's stylesheet states for the confirmation.
const provider = `
.contact-form.submission-success{display:none}
.contact-form-submission{box-sizing:border-box;margin:0 auto 4em;max-width:600px;width:100%}
.contact-form-submission h4{font-size:1.75rem;font-weight:500;line-height:1.3;margin-bottom:40px;margin-top:16px}
.contact-form-submission .go-back-message{margin:0}
.contact-form-submission .link{color:inherit;font-size:.875rem}
.contact-form-submission .jetpack_forms_contact-form-success-summary{padding:24px 0}
.contact-form-submission .field-name-wrapper{display:flex;gap:8px;margin-bottom:8px}
.contact-form-submission .field-type-icon{height:20px;width:20px;opacity:.6}
.contact-form-submission .field-name{font-size:.875rem;opacity:.6}
.contact-form-submission .field-value{font-size:1rem;font-weight:600}`;

test( 'a sent form shows its confirmation in the look of the form', async () => {
	const fixture = JSON.parse( execFileSync( 'php', [ 'tests/smoke-form-confirmation.php', '--json' ], { encoding: 'utf8' } ) );
	const styles = readFileSync( new URL( './fixtures/form-confirmation.html', import.meta.url ), 'utf8' ).match( /<style>([\s\S]*?)<\/style>/ )[ 1 ];
	const browser = await chromium.launch( { headless: true } );
	try {
		for ( const width of [ 390, 768, 1440 ] ) {
			const page = await browser.newPage( { viewport: { width, height: 900 } } );
			// A root font size of 10px, as many sites set it.
			await page.setContent( `<style>html{font-size:10px}${ styles }${ provider }${ fixture.css }</style><div class="panel"><div class="card"><div class="backdrop"></div>${ fixture.container }</div></div>` );
			const parts = await page.locator( 'h4, .link, .field-name, .field-value' ).evaluateAll( ( nodes ) => nodes.map( ( node ) => {
				const box = node.getBoundingClientRect();
				const style = getComputedStyle( node );
				return {
					text: node.textContent,
					onTop: document.elementFromPoint( box.x + 4, box.y + box.height / 2 ) === node,
					inside: box.bottom <= document.querySelector( '.panel' ).getBoundingClientRect().bottom,
					color: style.color,
					font: style.fontFamily,
					size: parseFloat( style.fontSize ),
				};
			} ) );
			assert.equal( parts.length, 6 );
			for ( const { text, size, ...look } of parts ) {
				assert.deepEqual( look, { onTop: true, inside: true, color: 'rgb(255, 255, 255)', font: 'Verdana, sans-serif' }, `${ text } at ${ width }px` );
				assert.ok( size >= ( width <= 600 ? 16 : 15 ), `${ text } is ${ size }px at ${ width }px` );
			}
			await page.close();
		}
	} finally {
		await browser.close();
	}
} );
