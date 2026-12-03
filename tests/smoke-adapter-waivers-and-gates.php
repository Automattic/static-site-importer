<?php
/**
 * Smoke the registered provider waiver and quality-gate contracts.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once $wp_root . '/wp-includes/plugin.php';

foreach ( array( 'woo-product-seeder', 'form-seeder', 'consent-banner', 'external-metric-runtime', 'report-diagnostics', 'quality-gates', 'website-artifact-import-input', 'import-command' ) as $component ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-' . $component . '.php';
}
require_once dirname( __DIR__ ) . '/includes/integrations/load.php';

$assert = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI smoke failure.
	}
};

$provider_ready = false;
add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ) use ( &$provider_ready ): array {
		$adapters['smoke_adapter'] = array(
			'id'                   => 'smoke_adapter',
			'provider'             => 'smoke-provider',
			'waiver_arg'           => 'skip_smoke_dependency',
			'rollback_contract_id' => 'test/smoke-rollback/v1',
			'dependencies'         => array(
				array(
					'type'                  => 'wp_org_plugin',
					'availability_callback' => static function () use ( &$provider_ready ): bool {
						return $provider_ready;
					},
				),
			),
		);
		return $adapters;
	}
);

$providers = array(
	'woocommerce'                 => 'allow_missing_woocommerce',
	'jetpack'                     => 'allow_missing_jetpack',
	'the-events-calendar'         => '',
	'translatepress-multilingual' => '',
	'redirection'                 => '',
	'external_source'             => '',
	'smoke-provider'              => 'skip_smoke_dependency',
);
$adapters  = Static_Site_Importer_Entity_Materializer_Registry::adapters();
$schema    = Static_Site_Importer_Website_Artifact_Import_Input::schema_properties();
$quality   = Static_Site_Importer_Quality_Gates::finalize_quality_report( Static_Site_Importer_Import_Report::from_array( array() ), array() );
$assert( array() === $quality['failure_reasons'], 'Inactive providers do not affect imports without provider intent' );
foreach ( $providers as $provider => $waiver ) {
	$matches = array_filter( $adapters, static fn( array $adapter ): bool => $provider === $adapter['provider'] );
	$assert( array() !== $matches, 'Registered provider: ' . $provider );
	if ( '' !== $waiver ) {
		$assert( array( 'type' => 'boolean' ) === $schema[ $waiver ], 'Waiver schema: ' . $provider );
		$input = Static_Site_Importer_Import_Command::resolve_input(
			array(),
			array(
				'url'                            => 'https://example.com/',
				str_replace( '_', '-', $waiver ) => true,
			)
		);
		$assert( true === Static_Site_Importer_Website_Artifact_Import_Input::normalize( $input )[ $waiver ], 'CLI and normalized waiver: ' . $provider );
		$assert( false === Static_Site_Importer_Website_Artifact_Import_Input::normalize( array() )[ $waiver ], 'Waiver default: ' . $provider );
	}

	$intent = array();
	foreach ( $matches as $adapter_id => $adapter ) {
		$intent[ $adapter_id ] = array( 'adapter' => $adapter );
	}
	$receipt  = array( 'runtime_lifecycle' => array( 'dependencies' => $intent ) );
	$report   = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => $receipt ) );
	$quality  = Static_Site_Importer_Quality_Gates::finalize_quality_report( $report, array() );
	$expected = 'external_source' === $provider ? array() : array( $provider . '_missing' );
	$assert( $expected === $quality['failure_reasons'], 'Missing provider gate (once): ' . $provider );

	if ( '' !== $waiver ) {
		$quality = Static_Site_Importer_Quality_Gates::finalize_quality_report( $report, array( $waiver => true ) );
		$assert( array() === $quality['failure_reasons'], 'Waived provider gate: ' . $provider );
		$receipt['completed']['runtime_declarations']['dependencies'] = array_fill_keys( array_keys( $intent ), array( 'status' => 'waived' ) );
		$waived_report = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => $receipt ) );
		$quality       = Static_Site_Importer_Quality_Gates::finalize_quality_report( $waived_report, array() );
		$assert( array() === $quality['failure_reasons'], 'Receipt preserves the waiver: ' . $provider );
	}
	if ( 'smoke-provider' === $provider ) {
		$provider_ready = true;
		$quality        = Static_Site_Importer_Quality_Gates::finalize_quality_report( $report, array() );
		$assert( array() === $quality['failure_reasons'], 'Available provider does not fail quality' );
	}
}

$report  = Static_Site_Importer_Import_Report::from_array( array( 'quality' => array( 'commerce_dependency_failures' => 1 ) ) );
$quality = Static_Site_Importer_Quality_Gates::finalize_quality_report( $report, array() );
$assert( array( 'woocommerce_missing' ) === $quality['failure_reasons'], 'Legacy WooCommerce counter and gate' );

echo "Adapter waivers and quality gates smoke passed.\n";
