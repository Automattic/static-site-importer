<?php
/**
 * Smoke test: REST URL import helpers route through the unified import ability.
 *
 * The unified `static-site-importer/import` ability dispatches on
 * `source.type`; URL sources are routed through
 * `Static_Site_Importer_Canonical_Import_Service::import_url_operation()`. The REST router
 * (`static_site_importer_rest_route_url_import`) shapes the input the
 * ability expects and unwraps the result envelope into the REST response.
 *
 * Run from the repository root:
 * php tests/smoke-rest-url-import-helpers.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$assertions = 0;
$failures   = array();

$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private mixed $data;
		public function __construct( string $code, string $message, mixed $data = null ) { $this->code = $code; $this->message = $this->message ?? $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string { return $text; }
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; }
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '/' ) { return 'https://current-site.test' . $path; }
}

if ( ! class_exists( 'Static_Site_Importer_Content_Policy' ) ) {
	class Static_Site_Importer_Content_Policy {
		public static function validate_artifact( array $artifact ): bool {
			unset( $artifact );
			return true;
		}
	}
}

$GLOBALS['ssi_ability_results']  = array();
$GLOBALS['ssi_ability_last_input'] = null;

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		if ( 'static-site-importer/import' !== $name ) {
			return null;
		}
		return new class {
			public function execute( array $input ) {
				$GLOBALS['ssi_ability_last_input'] = $input;
				$GLOBALS['ssi_ability_inputs'][] = $input;
				return array_shift( $GLOBALS['ssi_ability_results'] );
			}
		};
	}
}

require_once __DIR__ . '/fixtures/core-html-api.php';
require_once dirname( __DIR__ ) . '/includes/rest.php';

$assert( 'website/export/index.html' === static_site_importer_rest_entrypoint( array( array( 'path' => 'website/export/about.html' ), array( 'path' => 'website/export/index.html' ) ), true ), 'nested-zip-index-precedes-alphabetical-document' );
$assert( is_wp_error( static_site_importer_rest_entrypoint( array( array( 'path' => 'website/fixture.json' ) ), true ) ), 'zip-without-entry-document-fails-at-intake' );
$assert( is_wp_error( static_site_importer_rest_entrypoint( array( array( 'path' => 'website/one/index.html' ), array( 'path' => 'website/two/index.html' ) ), true ) ), 'ambiguous-nested-zip-entrypoints-are-rejected' );

$report_paths = array( 'interaction-states.json', 'reports/capture.json' );
$assert( 'interaction-states.json' === static_site_importer_rest_source_file_path( 'interaction-states.json', $report_paths ), 'declared-root-report-path-is-preserved' );
$assert( 'reports/capture.json' === static_site_importer_rest_source_file_path( 'reports/capture.json', $report_paths ), 'declared-nested-report-path-is-preserved' );
$assert( 'website/index.html' === static_site_importer_rest_source_file_path( 'index.html', $report_paths ), 'ordinary-source-file-remains-website-rooted' );
$assert( 'website/interaction-states.json' === static_site_importer_rest_source_file_path( 'interaction-states.json', array() ), 'undeclared-report-like-file-remains-website-rooted' );
$artifact_runtime = static_site_importer_source_runtime(
	array(
		'entrypoint' => 'website/index.html',
		'metadata'   => array( 'reports' => $report_paths ),
		'files'      => array(
			array( 'path' => 'website/index.html', 'content' => '<main>Example</main>' ),
			array( 'path' => 'interaction-states.json', 'content' => '{}' ),
			array( 'path' => 'diagnostics.json', 'content' => '{}' ),
		),
	)
);
$artifact_paths = is_array( $artifact_runtime ) ? array_column( $artifact_runtime['artifact']['files'] ?? array(), 'path' ) : array();
$assert( array( 'website/index.html', 'interaction-states.json', 'website/diagnostics.json' ) === $artifact_paths, 'source-runtime-preserves-only-declared-report-paths' );

$continuation_envelope = array(
	'success'               => true,
	'continuation'          => true,
	'continuation_reason'   => 'effective_batch_limit',
	'import_id'             => 'abc123',
	'url_batch_run'         => array(
		'status'           => 'continuing',
		'completed_batches' => 0,
		'total_batches'     => 3,
	),
	'import_report_summary' => array( 'status' => 'continuing' ),
);

$terminal_envelope = array(
	'success'               => true,
	'continuation'          => false,
	'import_id'             => 'def456',
	'plan'                  => array( 'schema' => 'blocks-engine/wordpress-site-plan/v2' ),
	'result'                => array( 'theme_slug' => 'remote-site' ),
	'import_report_summary' => array( 'status' => 'completed' ),
	'url_batch_run'         => array(
		'status'                => 'completed',
		'terminal_batch_result' => array( 'theme_slug' => 'remote-site', 'report_path' => '/tmp/x.json' ),
	),
);

$GLOBALS['ssi_ability_results'] = array( $continuation_envelope );

$result = static_site_importer_rest_route_url_import(
	array( 'url' => 'https://example.test/start' ),
	array( 'slug' => 'rest-continuation' )
);

$assert( is_array( $result ), 'route-url-import-returns-array' );
$assert( true === ( $result['success'] ?? false ), 'continuation-success-true' );
$assert( true === ( $result['continuation'] ?? false ), 'continuation-flag-propagates' );
$assert( 'effective_batch_limit' === ( $result['continuation_reason'] ?? '' ), 'continuation-reason-propagates' );
$assert( 'abc123' === ( $result['import_id'] ?? '' ), 'import-id-propagates' );
$assert( 'continuing' === ( $result['url_batch_run']['status'] ?? '' ), 'url-batch-run-status-propagates' );
$assert( 'https://example.test/start' === ( $GLOBALS['ssi_ability_last_input']['source']['url'] ?? '' ), 'ability-receives-source-url' );
$assert( 'url' === ( $GLOBALS['ssi_ability_last_input']['source']['type'] ?? '' ), 'ability-input-source-type-is-url' );
$assert( 'plan' === $GLOBALS['ssi_ability_last_input']['operation'], 'url-collection-uses-canonical-planning' );

$applied_envelope = array( 'success' => true, 'operation' => 'apply', 'result' => array( 'status' => 'completed', 'theme' => array( 'slug' => 'remote-site' ) ) );
$GLOBALS['ssi_ability_results'] = array( $terminal_envelope, $applied_envelope );
$GLOBALS['ssi_ability_inputs'] = array();
$GLOBALS['ssi_ability_last_input'] = null;

$result = static_site_importer_rest_route_url_import(
	array( 'url' => 'https://example.test/done' ),
	array( 'slug' => 'rest-terminal' )
);

$assert( true === ( $result['success'] ?? false ), 'terminal-success-true' );
$assert( false === ( $result['continuation'] ?? false ), 'terminal-continuation-false' );
$assert( 'def456' === ( $result['import_id'] ?? '' ), 'terminal-import-id-propagates' );
$assert( 'remote-site' === ( $result['result']['theme']['slug'] ?? '' ), 'terminal-result-is-materialization-receipt' );
$assert( array( 'plan', 'apply' ) === array_column( $GLOBALS['ssi_ability_inputs'], 'operation' ), 'complete-url-plan-is-applied-once' );
$assert( $terminal_envelope === $GLOBALS['ssi_ability_last_input']['plan'], 'apply-receives-server-produced-plan-envelope' );
$assert( ! isset( $result['preview'] ), 'terminal-current-site-does-not-advertise-preview' );

$import_id_envelope = array(
	'success'               => true,
	'continuation'          => true,
	'import_id'             => 'bound-id',
	'continuation_reason'   => 'deadline_exhausted',
);

$GLOBALS['ssi_ability_results'] = array( $import_id_envelope );

$result = static_site_importer_rest_route_url_import(
	array( 'url' => 'https://example.test/continue', 'import_id' => 'bound-id' ),
	array( 'slug' => 'rest-import-id' )
);

$assert( 'bound-id' === ( $GLOBALS['ssi_ability_last_input']['source']['import_id'] ?? '' ), 'ability-receives-rest-import-id' );
$assert( 'bound-id' === ( $result['import_id'] ?? '' ), 'import-id-echoes-through-result' );

$failure = array(
	'success'     => false,
	'error'       => array( 'code' => 'source_rejected', 'message' => 'Source could not be imported.' ),
	'diagnostics' => array( array( 'severity' => 'error', 'code' => 'source_rejected' ) ),
);
$GLOBALS['ssi_ability_results'] = array( $failure );
$result = static_site_importer_rest_route_url_import(
	array( 'url' => 'https://example.test/failure' ),
	array( 'client_script_policy' => 'isolated_preview', 'client_script_isolated' => true, 'client_script_provenance' => array( 'ref' => 'untrusted' ) )
);
$assert( $failure === $result, 'canonical-failure-preserves-error-and-diagnostics' );
$assert( 'inert' === $GLOBALS['ssi_ability_last_input']['client_script_policy'], 'url-import-forces-current-site-inert-policy' );
$assert( false === $GLOBALS['ssi_ability_last_input']['client_script_isolated'], 'url-import-clears-isolation' );
$assert( array() === $GLOBALS['ssi_ability_last_input']['client_script_provenance'], 'url-import-clears-preview-provenance' );
$GLOBALS['ssi_ability_results'] = array( array_merge( $failure, array( 'success' => true, 'continuation' => true ) ) );
$result = static_site_importer_rest_route_url_import( array( 'url' => 'https://example.test/failure' ), array() );
$assert( false === $result['success'] && 'source_rejected' === $result['error']['code'], 'error-cannot-be-masked-by-continuation' );

$GLOBALS['ssi_ability_results'] = array( $failure );
static_site_importer_rest_route_url_import(
	array( 'url' => 'https://example.test/walled' ),
	array( 'client_script_policy' => 'walled' )
);
$assert( 'inert' === $GLOBALS['ssi_ability_last_input']['client_script_policy'], 'url-import-refuses-walled-policy' );
$assert( 'walled' === $GLOBALS['ssi_ability_last_input']['_static_site_importer_forced_inert'], 'url-import-retains-requested-policy-for-report' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo sprintf( "REST URL import helper smoke passed (%d assertions).\n", $assertions );
