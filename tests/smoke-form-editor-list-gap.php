<?php
/**
 * Jetpack's editor stylesheet sets the form's inner list 16px below the form's
 * place. The published form has no such gap, so the editor overlay removes it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/integration-modules.php';
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-form-presentation-overlay.php';
}

$assertions = 0;
$assert     = static function ( bool $condition, string $message ) use ( &$assertions ): void {
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$scope    = '.ssi-form-123456789abc';
$graph    = array(
	'nodes' => array(
		array(
			'id'     => 'form',
			'layout' => array( 'margin_top' => '0px' ),
		),
	),
);
$map      = array(
	'schema'               => Static_Site_Importer_Form_Presentation_Overlay::MAP_SCHEMA,
	'provider'             => 'synthetic',
	'scope'                => $scope,
	'targets'              => array(
		array(
			'node'         => 'form',
			'selector'     => $scope . ' > form.provider-form',
			'capabilities' => array( 'container_layout' ),
		),
	),
	'presentation_targets' => array(),
);
$surfaces = Static_Site_Importer_Form_Presentation_Overlay::compile_surfaces( $graph, $map, $map );
$overlay  = $surfaces['overlay'] ?? array();
$gap      = ' > div.jetpack-contact-form{margin-top:0!important}';

$assert( str_contains( $overlay['editor_css'] ?? '', '.editor-styles-wrapper ' . $scope ) && str_contains( $overlay['editor_css'], $gap ), 'the editor list starts where the published form does: ' . json_encode( $surfaces ) );
$assert( ! str_contains( $overlay['css'] ?? '', $gap ), 'the published form is untouched' );
$assert( null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay ), 'the overlay is admitted' );

echo "form editor list gap smoke passed ({$assertions} assertions)\n";
