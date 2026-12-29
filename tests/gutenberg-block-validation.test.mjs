import assert from 'node:assert/strict';
import test from 'node:test';
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';

const require = createRequire( import.meta.url );
const {
	VALIDATION_METHOD,
	ensureRuntime,
	registerValidationBlockType,
	validateMarkup,
} = require( '../lib/gutenberg-block-validation.cjs' );

ensureRuntime();
const { createElement } = require( '@wordpress/element' );

const SAVE_MISMATCH_NAME = 'test/save-mismatch';
const HEALTHY_MARKUP = '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->';
const SAVE_MISMATCH_MARKUP = '<!-- wp:test/save-mismatch {"name":"country","required":true,"disabled":true} --><select name="country" required disabled></select><!-- /wp:test/save-mismatch -->';
const HEALTHY_CUSTOM_MARKUP = '<!-- wp:test/save-mismatch {"name":"country"} --><select name="country"></select><!-- /wp:test/save-mismatch -->';

registerValidationBlockType( SAVE_MISMATCH_NAME, {
	apiVersion: 3,
	title: 'Save mismatch',
	category: 'widgets',
	attributes: {
		name: { type: 'string', default: '' },
		required: { type: 'boolean', default: false },
		disabled: { type: 'boolean', default: false },
	},
	save( { attributes } ) {
		return createElement( 'select', { name: attributes.name } );
	},
} );

test( 'generated form button parents match core save with their destination slot classes', () => {
	const markup = execFileSync( 'php', [ 'tests/smoke-form-button-parent.php' ], { encoding: 'utf8' } );
	// Isolate native subtrees: the surrounding provider/layout-shell blocks are
	// not registered in this core-only validation runtime.
	const buttons = markup.match( /<!-- wp:buttons\b[\s\S]*?<!-- \/wp:buttons -->/g ) || [];
	assert.equal( buttons.length, 2 );
	const result = validateMarkup( buttons.join( '\n' ) );
	assert.equal( result.ok, true, JSON.stringify( result.failures ) );
	assert.equal( result.blocksChecked, 4 );
	assert.equal( result.results.filter( ( block ) => block.name === 'core/buttons' && block.isValid ).length, 2 );
	const { parse, validateBlock } = ensureRuntime();
	const [ parent ] = parse( buttons[ 0 ] );
	assert.match( parent.attributes.className, /\bssi-form__[a-z][a-z0-9-]*_[0-9]+__(?:field|submit|control|label)-[0-9]+-destination-slot\b/ );
	const missingSavedClass = {
		...parent,
		originalContent: parent.originalContent.replace( /class="wp-block-buttons [^"]*"/, 'class="wp-block-buttons"' ),
	};
	assert.equal( validateBlock( missingSavedClass )[ 0 ], false, 'Dropping the saved slot class must invalidate core/buttons' );
} );

test( 'form buttons keep their label elements as valid, editable rich text', () => {
	const markup = execFileSync( 'php', [ 'tests/smoke-form-button-label-elements.php', '--emit-markup' ], { encoding: 'utf8' } );
	const buttons = markup.match( /<!-- wp:(?:core\/)?buttons\b[\s\S]*?<!-- \/wp:(?:core\/)?buttons -->/g ) || [];
	assert.equal( buttons.length, 2, markup );
	const { parse } = ensureRuntime();
	const labels = buttons.map( ( block ) => {
		const [ { innerBlocks: [ button ] } ] = parse( block );
		assert.equal( button.name, 'core/button' );
		assert.equal( button.isValid, true, button.originalContent );
		return String( button.attributes.text );
	} );
	assert.deepEqual( labels, [
		'<strong>Garden Visit</strong><span class="pick__note">Walk the beds</span>',
		'<strong>Send</strong><small>We reply today</small>',
	] );
} );

test( 'icon-only form buttons save markup core/button validates in the editor', () => {
	const markup = execFileSync( 'php', [ 'tests/smoke-form-button-visible-caption.php', '--emit-icon-only-markup' ], { encoding: 'utf8' } );
	const buttons = markup.match( /<!-- wp:(?:core\/)?buttons\b[\s\S]*?<!-- \/wp:(?:core\/)?buttons -->/g ) || [];
	assert.equal( buttons.length, 4, markup );
	const iconOnly = buttons.filter( ( block ) => /<svg\b[\s\S]*?<\/svg>/.test( block ) );
	assert.equal( iconOnly.length, 2, 'both icon-only buttons are emitted' );
	const result = validateMarkup( iconOnly.join( '\n' ) );
	assert.equal( result.ok, true, JSON.stringify( result.failures ) );
	const { parse } = ensureRuntime();
	for ( const block of iconOnly ) {
		const [ { innerBlocks: [ button ] } ] = parse( block );
		assert.equal( button.name, 'core/button' );
		assert.equal( button.isValid, true, button.originalContent );
		// The icon is kept and no caption is painted; the name is read only.
		assert.match( String( button.attributes.text ), /^<svg\b[\s\S]*<\/svg><span class="screen-reader-text" style="[^"]*clip:rect\(0,0,0,0\)[^"]*">(?:Join newsletter|Next slide)<\/span>$/ );
	}
	// A picture stands as the button's caption, an inline image of its text.
	const [ { innerBlocks: [ pictured ] } ] = parse( buttons.find( ( block ) => block.includes( '<img' ) ) );
	assert.equal( pictured.isValid, true, pictured.originalContent );
	assert.match( String( pictured.attributes.text ), /^<img src="[^"]+" alt="Send">$/ );
} );

test( 'validateBlock flags stored markup that registered save() would not reproduce', () => {
	const result = validateMarkup( SAVE_MISMATCH_MARKUP, { file: 'posts/page-welfare.post_content' } );

	assert.equal( result.validation_method, VALIDATION_METHOD );
	assert.equal( result.validation_method, 'wp.blocks.validateBlock' );
	assert.equal( result.ok, false );
	assert.equal( result.invalidBlocks, 1 );
	assert.equal( result.blocksChecked, 1 );
	assert.equal( result.failures[ 0 ].blockName, SAVE_MISMATCH_NAME );
	assert.equal( result.results[ 0 ].isValid, false );
	assert.match(
		result.failures[ 0 ].reasons.join( ' ' ),
		/required|disabled|save output does not match|Expected attributes|Expected token/i
	);
} );

test( 'validateBlock does not flag a healthy document', () => {
	const result = validateMarkup( HEALTHY_MARKUP, { file: 'posts/page-home.post_content' } );

	assert.equal( result.validation_method, 'wp.blocks.validateBlock' );
	assert.equal( result.ok, true );
	assert.equal( result.invalidBlocks, 0 );
	assert.equal( result.blocksChecked, 1 );
	assert.equal( result.results[ 0 ].name, 'core/paragraph' );
	assert.equal( result.results[ 0 ].isValid, true );
	assert.deepEqual( result.failures, [] );
} );

test( 'validateBlock does not flag a custom block whose save() matches stored markup', () => {
	const result = validateMarkup( HEALTHY_CUSTOM_MARKUP, { file: 'posts/page-contact.post_content' } );

	assert.equal( result.ok, true );
	assert.equal( result.invalidBlocks, 0 );
	assert.equal( result.results[ 0 ].name, SAVE_MISMATCH_NAME );
	assert.equal( result.results[ 0 ].isValid, true );
} );
