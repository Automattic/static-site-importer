import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { JSDOM, VirtualConsole } from 'jsdom';

// An imported page section carries `templateLock: contentOnly`, where the
// editor disables every block that declares no content attribute. Jetpack's
// label and input blocks declare none, so the form runtime declares their text
// as content. The blocks below repeat Jetpack's own attribute declarations; the
// lock and the block registry are Gutenberg's.
const { window } = new JSDOM( '<!doctype html>', { url: 'http://localhost/', virtualConsole: new VirtualConsole() } );
window.matchMedia = () => ( { matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} } );
window.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
window.CSS = { escape: String, supports: () => false };
for ( const key of Object.getOwnPropertyNames( window ) ) {
	if ( ! ( key in globalThis ) ) {
		globalThis[ key ] = window[ key ];
	}
}
globalThis.window = window;

const require = createRequire( import.meta.url );
const hooks = require( '@wordpress/hooks' );
const blocks = require( '@wordpress/blocks' );
const { store } = require( '@wordpress/block-editor' );
const { createRegistry } = require( '@wordpress/data' );

const text = ( role ) => ( { type: 'string', default: '', ...( role && { role } ) } );

test( 'a form question, field and choice stay editable in a content-only section', () => {
	const scripts = JSON.parse( execFileSync( 'php', [ 'tests/fixtures/form-field-text-editor-script.php' ], { encoding: 'utf8' } ) );
	for ( const script of scripts[ 'wp-blocks' ]?.after ?? [] ) {
		new Function( 'wp', script )( { hooks } );
	}
	const register = ( name, attributes = {} ) => blocks.registerBlockType( name, { apiVersion: 3, title: name, category: 'text', attributes, save: () => null } );
	register( 'core/group', { templateLock: { type: [ 'string', 'boolean' ] } } );
	register( 'jetpack/contact-form' );
	register( 'jetpack/field-text', { helpText: text() } );
	register( 'jetpack/label', { label: text(), placeholder: text() } );
	register( 'jetpack/input', { placeholder: text(), type: { type: 'string' } } );
	register( 'jetpack/phone-input', { placeholder: text() } );
	register( 'jetpack/option', { label: text( 'content' ) } );

	const registry = createRegistry();
	registry.register( store );
	const leaves = [ 'jetpack/label', 'jetpack/input', 'jetpack/phone-input', 'jetpack/option' ].map( ( name ) => blocks.createBlock( name ) );
	const field = blocks.createBlock( 'jetpack/field-text', {}, leaves );
	const form = blocks.createBlock( 'jetpack/contact-form', {}, [ field ] );
	const section = blocks.createBlock( 'core/group', { templateLock: 'contentOnly' }, [ form ] );
	const editor = registry.dispatch( store );
	editor.resetBlocks( [ section ] );
	for ( const { clientId } of [ section, form, field ] ) {
		editor.updateBlockListSettings( clientId, { templateLock: 'contentOnly' } );
	}
	const select = registry.select( store );

	assert.deepEqual( Object.fromEntries( [ form, field, ...leaves ].map( ( block ) => [ block.name, select.getBlockEditingMode( block.clientId ) ] ) ), {
		'jetpack/contact-form': 'disabled',
		'jetpack/field-text': 'disabled',
		'jetpack/label': 'contentOnly',
		'jetpack/input': 'contentOnly',
		'jetpack/phone-input': 'contentOnly',
		'jetpack/option': 'contentOnly',
	} );
	// The form keeps its structure: no field loses its question or its control.
	assert.deepEqual( leaves.map( ( block ) => select.canRemoveBlock( block.clientId ) ), [ false, false, false, false ] );
	// Only the text gains the role.
	assert.deepEqual( blocks.getBlockAttributesNamesByRole( 'jetpack/label', 'content' ), [ 'label' ] );
	assert.deepEqual( blocks.getBlockAttributesNamesByRole( 'jetpack/input', 'content' ), [ 'placeholder' ] );
} );
