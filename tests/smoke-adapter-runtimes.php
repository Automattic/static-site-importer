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
	// Load the projected metric runtime alongside the importer and the other owner.
	// This catches missing relative includes and any unprefixed class declarations.
	$prefix    = 'theme' === $owner ? 'SSI_THEME_RUNTIME_SMOKE' : 'SSI_RUNTIME_SMOKE';
	$directory = sys_get_temp_dir() . '/ssi-adapter-runtime-' . bin2hex( random_bytes( 8 ) );
	mkdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Standalone smoke scratch directory.
	try {
		foreach ( $package['files'] as $relative_path => $source ) {
			if ( in_array( basename( $relative_path ), array( 'external-metric-runtime.php', 'ip-classifier.php', 'class-static-site-importer-url-fetcher.php', 'class-static-site-importer-url-fetcher-native-handle.php' ), true ) ) {
				file_put_contents( $directory . '/' . basename( $relative_path ), $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Load generated PHP from disk.
			}
		}
		require $directory . '/external-metric-runtime.php';
		$fetcher = $prefix . '_External_Metric_Runtime_URL_Fetcher';
		if ( ! class_exists( $fetcher, false ) || ! class_exists( $fetcher . '_Native_Handle', false ) || ! class_exists( $prefix . '_IP_Classifier', false ) ) {
			throw new RuntimeException( 'Metric runtime dependencies were not loaded under the owner prefix.' );
		}
	} finally {
		foreach ( glob( $directory . '/*.php' ) ?: array() as $generated_file ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- An empty or failed glob has no files to clean up.
			unlink( $generated_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up the standalone smoke fixture.
		}
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up the standalone smoke fixture.
	}
	$entrypoint = $package['files'][ $package['plugin_file'] ];
	preg_match_all( '/^(?:require_once |[A-Za-z_][A-Za-z0-9_]+::).*;$/m', $entrypoint, $boot );
	$snapshot[ $owner ] = array(
		'files'     => array_keys( $package['files'] ),
		'bootstrap' => str_replace( preg_replace( '/_register_blocks$/', '', $package['registration_callback'] ), 'inventory', $boot[0] ),
	);
}
// Captured before the registry refactor, with the pinned transport files added.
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
