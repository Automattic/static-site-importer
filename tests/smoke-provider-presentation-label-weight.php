<?php
/**
 * Provider label defaults must not replace source weight or spacing (#2890, #3962).
 * Set CHROMIUM_PATH to also check computed margins and row height in Chromium.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

$cases = array(
	'source defaults' => 'body{font-weight:400}',
	'authored label'  => 'body{font-weight:400}.ctx label{font-weight:600;margin-bottom:8px}',
);
foreach ( $cases as $name => $css ) {
	$html      = '<style>' . $css . '</style><section class="ctx"><form><label for="e">Email Address</label><input id="e" name="email" type="email"><button type="submit">Send</button></form></section>';
	$compiled  = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile(
		array(
			'entrypoint' => 'contact.html',
			'files'      => array( 'contact.html' => $html ),
		)
	)->toArray();
	$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ) ) );
	$row       = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
	$overlay   = (string) ( $row['provider_layout_overlay_css']['css'] ?? '' );
	// More specific than Jetpack's .contact-form :where(label), but less
	// specific than the authored .ssi-form-* .ssi-node-* carriage below.
	if ( 1 !== preg_match( '/^(\.ssi-form-[a-z][a-z0-9-]*--[0-9]+ label[^{]*)\{font-weight:inherit([^}]*)\}$/m', $overlay, $reset ) ) {
		throw new RuntimeException( esc_html( $name ) . ': provider label weight must yield to source inheritance within the form scope.' );
	}
	$parsed = Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::parse( $reset[1] );
	if ( 11 !== Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::specificity( $parsed ) ) {
		throw new RuntimeException( 'The label reset must weigh (0,1,1).' );
	}
	// Provider and classless labels reset; a source label keeps its own class rule.
	$scope = substr( strtok( $reset[1], ' ' ), 1 );
	$doc   = new DOMDocument();
	$doc->loadHTML( '<div class="' . $scope . '"><label class="grunion-field-label email">a</label><label class="jetpack-field-rating__label">b</label><label>c</label><label class="_label_ys16b_2">d</label></div>' );
	$matched = array();
	foreach ( $doc->getElementsByTagName( 'label' ) as $label ) {
		$matched[] = Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches( $label, $parsed )['matches'];
	}
	if ( array( true, true, true, false ) !== $matched ) {
		throw new RuntimeException( 'The label reset must reach provider and classless labels only: ' . wp_json_encode( $matched ) );
	}
	$chromium = getenv( 'CHROMIUM_PATH' );
	if ( 'source defaults' === $name && $chromium ) {
		// Relevant defaults from Jetpack Forms' grunion stylesheet.
		$browser_html = <<<HTML
			<!doctype html><style>
			.contact-form label { display: block; }
			.contact-form :is(:where(label), :where(legend.grunion-field-label)) { margin-bottom: .25em; font-weight: 700; }
			.contact-form .grunion-field-wrap input { display: block; margin: 0; }
			{$overlay}
			</style><form class="contact-form {$scope}"><div class="grunion-field-wrap"><label for="email">Email Address</label><input id="email" type="email"></div></form>
			<script>
			const [label, control] = document.querySelector('.grunion-field-wrap').children;
			const height = (node) => node.getBoundingClientRect().height;
			document.body.dataset.layout = [getComputedStyle(label).marginBottom, height(label.parentElement) - height(label) - height(control)].join(',');
			</script>
			HTML;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Standalone smoke checks layout in a local browser.
		exec( escapeshellarg( $chromium ) . ' --headless --no-sandbox --disable-dev-shm-usage --dump-dom ' . escapeshellarg( 'data:text/html,' . rawurlencode( $browser_html ) ), $dom, $status );
		if ( 0 !== $status || ! str_contains( implode( "\n", $dom ), 'data-layout="0px,0"' ) ) {
			throw new RuntimeException( 'The classless label must have zero bottom margin and the row must be exactly as tall as its label and control.' );
		}
	}
	if ( ';margin-bottom:0' !== $reset[2] ) {
		throw new RuntimeException( esc_html( $name ) . ': the label reset must remove the provider bottom margin.' );
	}
	if ( 'authored label' === $name && 1 !== preg_match( '/\.ssi-form-[a-z][a-z0-9-]*--[0-9]+(?:\.ssi-form-[a-z][a-z0-9-]*--[0-9]+)? \.ssi-form__[a-z][a-z0-9-]*_[0-9]+__label-[0-9]+\{[^}]*font-weight:600;margin-bottom:8px(?:[;}])/', $overlay ) ) {
		throw new RuntimeException( 'Authored label weight and margin must retain their higher-specificity node carriage.' );
	}
}

echo "PASS: provider label weight and margin resets\n";
