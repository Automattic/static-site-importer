<?php
/**
 * Regression coverage for the public import and validation ability boundary.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone smoke uses disposable local files and CLI output.

require __DIR__ . '/fixtures/canonical-import-ability-harness.inc';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-validation-runtime.php';

function sanitize_title( string $value ): string {
	return sanitize_key( $value );
}
function trailingslashit( string $path ): string {
	return rtrim( $path, '/' ) . '/';
}
function wp_mkdir_p( string $path ): bool {
	return is_dir( $path ) || mkdir( $path, 0700, true );
}

static_site_importer_register_abilities();
$execute = static function ( string $name, array $input ): array {
	$ability = $GLOBALS['ssi_test_abilities'][ 'static-site-importer/' . $name ];
	$schema  = $ability['input_schema'];
	if ( false === ( $schema['additionalProperties'] ?? true ) && array_diff_key( $input, $schema['properties'] ) ) {
		return array( 'success' => false, 'error' => array( 'code' => 'invalid_input' ) );
	}
	if ( ! ( $ability['permission_callback'] )( $input ) ) {
		return array( 'success' => false, 'error' => array( 'code' => 'permission_denied' ) );
	}
	return ( $ability['execute_callback'] )( $input );
};
$check = static function ( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
};

$GLOBALS['ssi_can']['switch_themes'] = true;
$GLOBALS['ssi_can']['install_themes'] = true;
$root = sys_get_temp_dir() . '/ssi-plan-binding-' . bin2hex( random_bytes( 8 ) );
$GLOBALS['ssi_filters']['static_site_importer_run_storage_root'] = static fn () => $root . '/runs';

try {
	$check( wp_mkdir_p( $root ), 'The test workspace must be writable.' );
	// Validation resolves its output directory; the test temp root may be a symlink.
	$physical_root = realpath( $root );
	$check( false !== $physical_root, 'The test workspace must resolve to a physical directory.' );
	$request = array(
		'operation' => 'plan',
		'source'    => array( 'type' => 'html', 'html' => '<h1>Plan binding</h1>' ),
		'slug'      => 'binding',
	);
	$block   = $execute( 'import', $request );
	$classic = $execute( 'import', $request + array( 'theme_materialization' => 'classic' ) );
	$check( ! empty( $block['success'] ) && ! empty( $classic['success'] ), 'Both plan strategies must produce envelopes.' );

	$edited_report = $classic;
	$edited_report['classic_materialization']['normalized_args']['report'] = $root . '/unowned-report.json';
	$edited_report['classic_materialization']['args_hash'] = Static_Site_Importer_Canonical_Import_Service::handoff_hash( $edited_report['classic_materialization']['normalized_args'] );
	$edited_strategy = $classic;
	$edited_strategy['classic_materialization']['normalized_args']['theme_materialization'] = 'block';
	$edited_choices = $block;
	$edited_choices['page_choices']['theme_runtime_payload'] = array();
	$edited_target = $block;
	$edited_target['plan']['writes'][] = array( 'target_path' => '../unowned.php' );
	$unsigned = $block;
	unset( $unsigned['signature'] );

	foreach ( array(
		'untouched block'   => array( $block, true ),
		'untouched classic' => array( $classic, true ),
		'edited report'     => array( $edited_report, false ),
		'edited strategy'   => array( $edited_strategy, false ),
		'extra page choice' => array( $edited_choices, false ),
		'edited target'     => array( $edited_target, false ),
		'unsigned'          => array( $unsigned, false ),
	) as $label => list( $envelope, $allowed ) ) {
		$before = count( Static_Site_Importer_Site_Plan_Persistence::$plans ) + Static_Site_Importer_Theme_Generator::$applied;
		$result = $execute( 'import', array( 'operation' => 'apply', 'plan' => json_decode( wp_json_encode( $envelope ), true ) ) );
		$after  = count( Static_Site_Importer_Site_Plan_Persistence::$plans ) + Static_Site_Importer_Theme_Generator::$applied;
		$check( $allowed === ! empty( $result['success'] ) && $before + (int) $allowed === $after, $label );
		$check( $allowed || 'static_site_importer_plan_signature_invalid' === ( $result['error']['code'] ?? '' ), $label . ' must fail signature verification.' );
	}

	$validation_input = array( 'artifact' => array( 'schema' => 'fixture/v1' ) );
	$refused = $execute( 'validate-artifact', $validation_input + array( 'artifact_dir' => $root . '/unowned' ) );
	$check( 'invalid_input' === ( $refused['error']['code'] ?? '' ) && ! file_exists( $root . '/unowned' ), 'Validation must refuse a caller-supplied directory.' );
	$validation = $execute( 'validate-artifact', $validation_input );
	$report     = Static_Site_Importer_Theme_Generator::$last_args['report'] ?? '';
	$check( ! empty( $validation['success'] ) && ! file_exists( $root . '/unowned' ) && str_starts_with( $report, $physical_root . '/runs/validation-' ) && is_file( $report ), 'Validation reports must stay in run storage.' );

	// Test target admission separately: a signature failure must not mask a missing write guard.
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-receipt.php';
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-preparation.php';
	foreach ( array( '../unowned.php', 'assets/unexpected.php', '../outside.css', '.htaccess', 'assets/.user.ini' ) as $target ) {
		$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
			array( 'writes' => array( array( 'target_path' => $target ) ) ),
			array( 'remove_default_content' => false )
		);
		$check( 'static_site_importer_plan_write_target_invalid' === ( $prepared['receipt']['errors'][0]['code'] ?? '' ), 'Invalid write targets must fail materialization preflight.' );
	}

	$GLOBALS['ssi_can']['install_themes'] = false;
	foreach ( array( 'import' => $classic, 'materialize-wordpress-site-plan' => $block['plan'] ) as $name => $envelope ) {
		$result = $execute( $name, array( 'plan' => $envelope, 'slug' => 'binding' ) );
		$check( 'permission_denied' === ( $result['error']['code'] ?? '' ), $name . ' must require theme installation rights.' );
	}

	define( 'WP_CLI', true );
	$cli_file = $root . '/plan.json';
	unset( $edited_choices['signature'] );
	file_put_contents( $cli_file, wp_json_encode( $edited_choices ) );
	$cli_input = Static_Site_Importer_Import_Command::resolve_input( array(), array( 'plan' => $cli_file ) );
	$check( is_array( $cli_input ), 'An explicit CLI plan file must be readable.' );
	$cli_result = static_site_importer_cli_import( $cli_input + array( 'theme_runtime_payload' => array(), 'report_destinations' => array() ) );
	$last_plan  = end( Static_Site_Importer_Site_Plan_Persistence::$plans );
	$check( ! empty( $cli_result['success'] ) && ! isset( $last_plan['args']['theme_runtime_payload'] ) && ! isset( $last_plan['args']['report_destinations'] ), 'CLI plan choices and request overrides must not forward internal options.' );
} finally {
	if ( is_dir( $root ) ) {
		$paths = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $paths as $path ) {
			$path->isDir() ? rmdir( $path->getPathname() ) : unlink( $path->getPathname() );
		}
		rmdir( $root );
	}
}
echo "Plan envelope binding smoke passed.\n";
