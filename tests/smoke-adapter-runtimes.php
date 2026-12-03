<?php
/**
 * Snapshot importer runtime hooks and generated companion inventory.
 *
 * @package StaticSiteImporter
 */

require_once __DIR__ . '/fixtures/adapter-runtime-wordpress.php';
require_once dirname( __DIR__ ) . '/static-site-importer.php';

$payload = array(
	'schema'             => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
	'site_slug'          => 'runtime-smoke',
	'blocks'             => array(),
	'runtime_features'   => array( 'forms', 'interactions', 'commerce' ),
	'post_source_routes' => true,
	'external_metrics'   => array( require __DIR__ . '/fixtures/adapter-runtime-metric.php' ),
);
// Only snapshot runtime hooks, not the filters used to discover adapters.
$snapshot = array( 'hooks' => array_values( array_filter( $GLOBALS['ssi_runtime_hooks'], static fn ( array $hook ): bool => ! in_array( $hook[0], array( 'static_site_importer_entity_materializers', 'static_site_importer_entity_capabilities', 'static_site_importer_provider_operations', 'static_site_importer_presentation_validators' ), true ) ) ) );
foreach ( array( 'plugin', 'theme' ) as $owner ) {
	$package = Static_Site_Importer_Companion_Plugin::scaffold( $payload, $owner );
	if ( is_wp_error( $package ) ) {
		throw new RuntimeException( $package->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI failure.
	}
	$entrypoint = $package['files'][ $package['plugin_file'] ];
	preg_match_all( '/^(?:require_once |[A-Za-z_][A-Za-z0-9_]+::).*;$/m', $entrypoint, $boot );
	$snapshot[ $owner ] = array(
		'files'     => array_keys( $package['files'] ),
		'bootstrap' => str_replace( preg_replace( '/_register_blocks$/', '', $package['registration_callback'] ), 'inventory', $boot[0] ),
	);
}
// Captured by running the same scaffold and hook recorder on the pre-refactor tree.
$expected = json_decode( file_get_contents( __DIR__ . '/fixtures/adapter-runtime-baseline.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local smoke fixture.
foreach ( $snapshot as $section => $actual ) {
	if ( ( $expected[ $section ] ?? null ) !== $actual ) {
		throw new RuntimeException( 'Runtime snapshot changed: ' . $section ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI failure.
	}
}

// A filter-registered adapter needs no change in the importer or packager.
final class Static_Site_Importer_Runtime_Smoke_Adapter {
	/** Record dispatch from the registry. */
	public static function register(): void {
		$GLOBALS['ssi_test_runtime_registered'] = true;
	}
}

add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$adapters['runtime_smoke'] = array(
			'id'                   => 'runtime_smoke',
			'rollback_contract_id' => 'static-site-importer/runtime-smoke/v1',
			'runtime'              => array(
				'class'     => Static_Site_Importer_Runtime_Smoke_Adapter::class,
				'companion' => array(
					'feature' => 'smoke',
					'files'   => array(
						'includes/smoke.php' => array( 'source' => __DIR__ . '/fixtures/adapter-runtime-metric.php' ),
					),
				),
			),
		);
		return $adapters;
	}
);
Static_Site_Importer_Entity_Materializer_Registry::register_runtimes();
$payload['runtime_features'][] = 'smoke';
$package                       = Static_Site_Importer_Companion_Plugin::scaffold( $payload );
if ( empty( $GLOBALS['ssi_test_runtime_registered'] ) || is_wp_error( $package ) || ! isset( $package['files']['ssi-runtime-smoke/includes/smoke.php'] ) ) {
	throw new RuntimeException( 'Filter-registered runtime was not dispatched and packaged.' );
}

echo "Adapter runtime hooks and package inventories match the baseline.\n";
