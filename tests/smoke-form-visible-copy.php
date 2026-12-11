<?php
/**
 * Regression for #2898 and #3725: visible field copy renders once, and
 * survives the provider renderer.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failed = false;
$cases  = array(
	'label-description' => array( '<div class="field"><label for="em"><span>Email</span><span class="description required">(required)</span></label><p class="description">Email</p><input id="em" type="email" aria-required="true"></div>', array( 'Email', '(required)', 'INPUT', 'Email' ) ),
	'legend-description' => array( '<div class="field"><label for="n">Name</label><input id="n" type="text"></div><fieldset class="form-item phone"><legend id="ph-w"><div class="title"><span>Phone</span><span class="description required">(required)</span></div><p class="description">Phone</p></legend><div class="field"><label class="caption" for="ph"><div class="caption-text"></div></label><input id="ph" type="text" name="fullPhone" autocomplete="tel-national" aria-labelledby="ph-w" aria-required="true"></div></fieldset>', array( 'Name', 'INPUT', 'Phone', '(required)', 'INPUT', 'Phone' ) ),
	'help-between-label-and-input' => array( '<div class="field"><label for="zip">ZIP code</label><p class="description">Where the system is located.</p><input id="zip" type="text"></div>', array( 'ZIP code', 'INPUT', 'Where the system is located.' ) ),
	'legend-help' => array( '<div class="field"><label for="n">Name</label><input id="n" type="text"></div><fieldset class="group"><legend id="ph-w"><div class="title"><span>Phone</span></div><p class="description">We may call or text you.</p></legend><div class="field"><label class="caption" for="ph"><div class="caption-text"></div></label><input id="ph" type="tel" aria-labelledby="ph-w"></div></fieldset>', array( 'Name', 'INPUT', 'Phone', 'INPUT', 'We may call or text you.' ) ),
);
foreach ( $cases as $name => [ $field, $expected ] ) {
	$html      = '<form>' . $field . '<button type="submit">Send</button></form>';
	$compiled  = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'c.html', 'files' => array( 'c.html' => $html ) ) )->toArray();
	$fallback  = array_values( array_filter( $compiled['fallbacks'], static fn( $f ) => ! empty( $f['controls'] ) ) )[0];
	$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $fallback ) ) );
	$row       = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
	$markup    = $row['block_markup'];
	// Model Jetpack's visible render order. A field renders from its label,
	// input and option children only (Contact_Form_Plugin::gutenblock_render_field()
	// ignores any other inner block), and its helpText renders after the input.
	$copy  = array();
	$help  = array();
	$field = 0;
	preg_match_all( '/<!-- wp:([\w\/-]+) (\{.*?\}) (\/?)-->|<!-- \/wp:([\w\/-]+) -->|>([^<>]+)(?=<)/s', $markup, $tokens, PREG_SET_ORDER );
	foreach ( $tokens as $token ) {
		if ( ! empty( $token[4] ) ) {
			if ( str_starts_with( $token[4], 'jetpack/field-' ) ) {
				--$field;
				array_push( $copy, ...$help );
				$help = array();
			}
		} elseif ( ! empty( $token[1] ) ) {
			$attrs = json_decode( $token[2], true ) ?: array();
			if ( str_starts_with( $token[1], 'jetpack/field-' ) && '/' !== $token[3] ) {
				++$field;
				if ( isset( $attrs['helpText'] ) ) {
					$help[] = $attrs['helpText'];
				}
			}
			if ( 'jetpack/label' === $token[1] ) {
				$copy[] = $attrs['label'] ?? '';
				if ( isset( $attrs['requiredText'] ) ) {
					$copy[] = $attrs['requiredText'];
				}
			}
			if ( in_array( $token[1], array( 'jetpack/input', 'jetpack/phone-input' ), true ) ) {
				$copy[] = 'INPUT';
			}
		} elseif ( 0 === $field && '' !== trim( $token[5] ?? '' ) && 'Send' !== trim( $token[5] ) ) {
			$copy[] = trim( html_entity_decode( $token[5] ) );
		}
	}
	if ( $copy !== $expected || 'mapped' !== $row['status'] || ! empty( $validated['errors'] ) ) {
		fwrite( STDERR, "FAIL $name: " . json_encode( $copy ) . "\n" );
		$failed = true;
	}
}
if ( $failed ) {
	exit( 1 );
}
echo "form visible copy passed\n";
