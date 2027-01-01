<?php
/**
 * Smoke test: the REST import adapter normalizes canonical importer input.
 *
 * Run inside a WordPress site:
 * wp eval-file tests/smoke-rest-import-normalization.php
 *
 * Or standalone from the repository root, with minimal WordPress stubs:
 * php tests/smoke-rest-import-normalization.php
 *
 * @package StaticSiteImporter
 */

$plugin_root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $plugin_root . '/' );
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
	function sanitize_title( $value ) {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( strip_tags( (string) $value ) ) ) ), '-' );
	}
	require_once $plugin_root . '/includes/class-static-site-importer-website-artifact-import-input.php';
	require_once $plugin_root . '/includes/rest.php';
} elseif ( ! defined( 'STATIC_SITE_IMPORTER_PATH' ) && is_readable( $plugin_root . '/static-site-importer.php' ) ) {
	require_once $plugin_root . '/static-site-importer.php';
}

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

$options = array(
	'destination'                          => 'existing_theme',
	'conversion'                           => 'original_html',
	'pages'                                => array( 'website/index.html' ),
	'page_routes'                          => array( 'website/index.html' => array( 'slug' => 'home' ) ),
	'navigation'                           => true,
	'post_status'                          => 'draft',
	'slug'                                 => 'REST Import!!!',
	'name'                                 => '<strong>REST Import</strong>',
	'site_title'                           => 'REST Site',
	'site_tagline'                         => 'REST tagline',
	'stale_page_action'                    => 'draft',
	'activate'                             => true,
	'overwrite'                            => true,
	'disable_smilies'                      => false,
	'remove_default_content'               => false,
	'allow_missing_woocommerce'            => true,
	'allow_missing_jetpack'                => true,
	'allow_omitted_pages'                  => true,
	'materialize_dependencies'             => false,
	'runtime_lifecycle_phase'              => 'prepare',
	'runtime_lifecycle_request_id'         => 'rest-request',
	'runtime_lifecycle_checkpoint'         => 'rest-checkpoint',
	'require_proven_dynamic_client_assets' => false,
	'products_manifest'                    => array( 'products' => array( array( 'sku' => 'rest-product' ) ) ),
	'commerce_context'                     => array( 'currency' => 'USD' ),
	'write_theme_report_artifacts'         => true,
	'asset_materialization_policy'         => 'use_map',
	'asset_map'                            => array( 'logo.svg' => 'https://example.test/logo.svg' ),
	'compiler_options'                     => array( 'include_conversion_report' => false ),
	'source_metadata'                      => array( 'request_id' => 'rest-normalization-smoke', 'source' => 'caller' ),
	'validation_artifacts'                 => array( 'visual_diff' => array( 'ref' => 'rest-diff' ) ),
	'quality_budget'                       => array( 'max_blockers' => 0 ),
	'client_script_policy'                 => 'isolated_preview',
	'client_script_provenance'             => array( 'ref' => 'rest-normalization-smoke' ),
	'client_script_isolated'               => true,
	'theme_materialization'                => 'classic',
);
$artifact = array(
	'schema'     => 'blocks-engine/php-transformer/site-artifact/v1',
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array( 'path' => 'website/index.html', 'content' => '<main><h1>REST smoke</h1></main>' ),
	),
);
$captured = static_site_importer_rest_import_args( array_merge( $options, array( 'source' => array( 'artifact' => $artifact ) ) ) );

foreach ( array_keys( Static_Site_Importer_Website_Artifact_Import_Input::schema_properties() ) as $field ) {
	if ( in_array( $field, array( 'slug', 'name', 'source_metadata' ), true ) ) {
		continue;
	}
	$assert( $options[ $field ] === ( $captured[ $field ] ?? null ), 'canonical-option-' . $field );
}

$assert( 'rest-import' === ( $captured['slug'] ?? '' ), 'slug-is-rest-sanitized' );
$assert( 'REST Import' === ( $captured['name'] ?? '' ), 'name-is-rest-sanitized' );
$assert( 'rest-normalization-smoke' === ( $captured['source_metadata']['request_id'] ?? '' ), 'caller-source-metadata-is-preserved' );
$assert( 'static_site_importer_rest' === ( $captured['source_metadata']['source'] ?? '' ), 'rest-source-metadata-is-applied' );
$assert( ! array_key_exists( 'report', $captured ), 'rest-rejects-report-destination' );

$rejected_report_params = static_site_importer_rest_import_args( array( 'report' => '/tmp/report.json' ) );
$assert( ! array_key_exists( 'report', $rejected_report_params ), 'rest-schema-rejects-report-destination' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: REST import normalization smoke passed (' . $assertions . " assertions)\n";
