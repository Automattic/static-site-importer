<?php
/**
 * Smoke coverage for an omitted non-entry page in a direct artifact import.
 *
 * Blocks Engine omits a non-entrypoint page whose conversion hits a
 * representability limit and records a `page_compile_omitted` warning in the
 * WordPress site plan. The import must keep the remaining pages and carry the
 * omission as a finding in the stored report and compact summary, on both the
 * in-process and the per-page worker compile paths. The omitted page is still
 * a source document and absent content, so the quality gate fails with
 * `page_compile_omitted` unless the caller sets `allow_omitted_pages`. An
 * omitted entrypoint stays fail-closed.
 *
 * Run from the repository root:
 * php tests/smoke-direct-artifact-omitted-page.php
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'STATIC_SITE_IMPORTER_PATH', dirname( __DIR__ ) . '/' );

$test_root                     = sys_get_temp_dir() . '/ssi-direct-omitted-page-' . bin2hex( random_bytes( 4 ) );
$GLOBALS['ssi_omitted_filters'] = array();
$GLOBALS['ssi_omitted_imports'] = array();

class WP_Error {
	public function __construct( private string $code, private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); }
function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0777, true ); }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . '/'; }
function sanitize_key( $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) ); }
function sanitize_text_field( $text ): string { return trim( (string) $text ); }
function wp_upload_dir(): array { return array( 'basedir' => $GLOBALS['test_root'] ); }
function get_current_blog_id(): int { return 17; }
function get_current_user_id(): int { return 827; }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000827'; }
function apply_filters( string $hook, $value, ...$args ) {
	if ( 'static_site_importer_run_storage_root' === $hook ) { return $GLOBALS['test_root'] . '/static-site-importer'; }
	foreach ( $GLOBALS['ssi_omitted_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( string $hook, callable $callback ): bool {
	$GLOBALS['ssi_omitted_filters'][ $hook ][] = $callback;
	return true;
}
function remove_filter( string $hook, callable $callback ): bool {
	$GLOBALS['ssi_omitted_filters'][ $hook ] = array_values( array_filter( $GLOBALS['ssi_omitted_filters'][ $hook ] ?? array(), static fn ( $registered ): bool => $registered !== $callback ) );
	return true;
}
function do_action( string $hook, ...$args ): void {}
function __( string $message ): string { return $message; }

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once dirname( __DIR__ ) . '/includes/rest.php';
require_once dirname( __DIR__ ) . '/includes/cli.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-artifact-run.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-website-artifact-import-input.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-direct-artifact-import.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-report-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-asset-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-document-metadata-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-block-document-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-receipt-projection.php';

/**
 * WordPress persistence is out of scope here; the stub persists exactly the
 * plan pages it receives and projects the real import report from that plan.
 */
class Static_Site_Importer_Theme_Generator {
	public static function import_website_artifact( array $artifact, array $args = array() ) {
		if ( 'prepare' === ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
			return array(
				'status'                       => 'dependencies_prepared',
				'runtime_lifecycle_checkpoint' => '0123456789abcdef0123456789abcdef',
				'fresh_runtime'                => array( 'request_id' => '00000000-0000-4000-8000-000000000827' ),
			);
		}
		$compiled = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView::materialize( $args['compiled_artifact_result'] );
		$plan     = $compiled['wordpress_site_plan'];
		$pages    = array();
		foreach ( $plan['pages'] as $index => $page ) {
			$pages[ $page['source_path'] ] = 100 + $index;
		}
		$receipt    = array(
			'status'           => 'completed',
			'plan'             => $plan,
			'theme'            => array(
				'slug' => 'omitted-page-fixture',
				'dir'  => $GLOBALS['test_root'] . '/theme',
			),
			'completed'        => array(
				'pages'                => $pages,
				'files'                => array(),
				'font_materialization' => array( 'files' => array() ),
			),
			'existing_matches' => array( 'pages' => array() ),
			'extensions'       => array(),
		);
		$projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, $args, array(), array(), array(), (string) $args['import_run_id'], array(), array() );
		$report     = $projection['report'];
		$quality    = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $args );
		$stored     = $GLOBALS['test_root'] . '/import-report-' . count( $GLOBALS['ssi_omitted_imports'] ) . '.json';
		file_put_contents( $stored, wp_json_encode( $report->to_array() ) );
		$GLOBALS['ssi_omitted_imports'][] = array(
			'plan'        => $plan,
			'report_path' => $stored,
		);
		return array(
			'theme_slug'               => 'omitted-page-fixture',
			'theme_name'               => 'Omitted Page Fixture',
			'report_path'              => $stored,
			'pages'                    => $pages,
			'quality'                  => $quality,
			'import_report'            => $report->to_array(),
			'import_report_summary'    => $report['compact_summary'],
			'import_validation_result' => $report['import_validation_result'],
			'materialization_receipt'  => array(
				'status'     => 'completed',
				'page_count' => count( $plan['pages'] ),
			),
		);
	}
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-canonical-import-service.php';

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

$document = static fn ( string $title, string $body ): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="styles.css"></head><body><main><h1>' . $title . '</h1>' . $body . '</main></body></html>';
$input    = static fn (): array => array(
	'operation' => 'apply',
	'slug'      => 'omitted-page-fixture',
	'source'    => array(
		'type'       => 'files',
		'entrypoint' => 'website/index.html',
		'files'      => array(
			array( 'path' => 'website/index.html', 'content' => $document( 'Home', '<p>Welcome.</p><a href="about.html">About</a> <a href="pricing.html">Pricing</a>' ) ),
			array( 'path' => 'website/about.html', 'content' => $document( 'About', '<p>About us.</p><a href="index.html">Home</a>' ) ),
			array( 'path' => 'website/pricing.html', 'content' => $document( 'Pricing', '<p>Plans.</p><a href="index.html">Home</a>' ) ),
			array( 'path' => 'website/styles.css', 'content' => 'body{font-family:serif}main p{text-indent:1em}' ),
		),
	),
);
$drive = static function ( array $request ): array {
	for ( $attempt = 0; $attempt < 20; ++$attempt ) {
		$result = Static_Site_Importer_Canonical_Import_Service::import( $request );
		if ( empty( $result['continuation'] ) ) {
			return $result;
		}
		$request = static_site_importer_cli_apply_import_id( $request, (string) ( $result['import_id'] ?? '' ) );
		if ( 'dependencies_prepared' === ( $result['continuation_reason'] ?? '' ) ) {
			$request['runtime_lifecycle_phase']      = 'resume';
			$request['runtime_lifecycle_request_id'] = (string) ( $result['result']['fresh_runtime']['request_id'] ?? '' );
			$request['runtime_lifecycle_checkpoint'] = (string) ( $result['result']['runtime_lifecycle_checkpoint'] ?? '' );
		}
	}
	throw new RuntimeException( 'The omitted-page fixture exceeded its continuation bound.' );
};
// Blocks Engine's documented consumer seam: a throw before one page converts
// is handled exactly like a representability throw from its converter.
$throw_on = static function ( string $source_path ): void {
	add_filter(
		'static_site_importer_direct_artifact_compiler',
		static fn (): object => new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler(
			beforeDocumentTransform: static function ( string $path ) use ( $source_path ): void {
				if ( $source_path === $path ) {
					throw new InvalidArgumentException( 'Form layout graph exceeds its node limit.' );
				}
			}
		)
	);
};
$use_policy = static function ( array $overrides ): void {
	$GLOBALS['ssi_omitted_filters']['static_site_importer_direct_artifact_run_policy'] = array(
		static fn ( array $policy ): array => array_merge( $policy, $overrides ),
	);
};
$verify_omission = static function ( array $result, string $label, bool $allow_omitted_pages = false ) use ( $assert ): void {
	$import  = end( $GLOBALS['ssi_omitted_imports'] );
	$plan    = is_array( $import ) ? $import['plan'] : array();
	$stored  = is_array( $import ) ? json_decode( (string) file_get_contents( $import['report_path'] ), true ) : array();
	$summary = $result['result']['import_report_summary'] ?? array();
	$assert( ! empty( $result['success'] ) && empty( $result['continuation'] ), "$label: the import succeeds" );
	$persisted = array_column( $plan['pages'] ?? array(), 'source_path' );
	sort( $persisted );
	$assert( array( 'website/about.html', 'website/index.html' ) === $persisted, "$label: only the two compiled pages are persisted" );
	$assert( 2 === count( $result['result']['pages'] ?? array() ) && ! isset( $result['result']['pages']['website/pricing.html'] ), "$label: the result names two persisted pages" );

	$finding = array_values( array_filter( $stored['diagnostics'] ?? array(), static fn ( $row ): bool => is_array( $row ) && 'page_compile_omitted' === ( $row['code'] ?? '' ) ) );
	$assert( 1 === count( $finding ), "$label: the stored report carries one omission finding" );
	$finding = $finding[0] ?? array();
	$assert( 'website/pricing.html' === ( $finding['source_path'] ?? '' ) && 'page_compile_representability_limit' === ( $finding['reason_code'] ?? '' ) && 'Form layout graph exceeds its node limit.' === ( $finding['message'] ?? '' ), "$label: the stored finding names the page, reason and message" );
	$assert( 'page' === ( $finding['unit'] ?? '' ) && 'blocks-engine' === ( $finding['owning_layer'] ?? '' ) && 'warning' === ( $finding['severity'] ?? '' ), "$label: the stored finding is a blocks-engine page-unit warning" );
	$assert( Static_Site_Importer_Diagnostic_Loss_Classes::PAGE_COMPILE_OMITTED === ( $finding['loss_class'] ?? '' ), "$label: the stored finding carries the page_compile_omitted loss class" );
	$assert( Static_Site_Importer_Diagnostic_Loss_Classes::ACCEPTED_REPORTED_LOSS === ( $finding['acceptability'] ?? '' ) && 'website/pricing.html' === ( $finding['location'] ?? '' ), "$label: the stored finding is an accepted, reported loss at its page" );
	// The omitted page is still a source document: three in the artifact, two compiled.
	$assert( 3 === ( $stored['source_documents']['total_count'] ?? 0 ) && 2 === ( $stored['source_documents']['blocks_engine_document_count'] ?? 0 ), "$label: the stored report counts three source documents, two compiled" );
	$assert( array( 'website/pricing.html' ) === ( $stored['source_documents']['omitted_documents'] ?? null ) && 3 === ( $summary['source_document_count'] ?? 0 ), "$label: the stored report names the omitted source document" );

	// An absent page is content loss: the gate fails unless the caller opts in to a partial site.
	$validation = $stored['import_validation_result'] ?? array();
	$assert( 1 === ( $stored['quality']['omitted_page_count'] ?? 0 ) && 1 === ( $validation['counts']['omitted_pages'] ?? 0 ) && 3 === ( $validation['counts']['source_documents'] ?? 0 ), "$label: quality and validation counts carry the omitted page" );
	$assert( 'reported' === ( $validation['quality_gates']['omitted_pages']['status'] ?? '' ) && 1 === count( $validation['quality_gates']['omitted_pages']['diagnostic_refs'] ?? array() ), "$label: the omitted_pages gate reports the omission with its diagnostic ref" );
	if ( $allow_omitted_pages ) {
		$assert( 'completed' === ( $summary['status'] ?? '' ) && true === ( $summary['quality_pass'] ?? false ) && false === ( $summary['fail_import'] ?? true ) && array() === ( $summary['failure_reasons'] ?? null ), "$label: allow_omitted_pages keeps a partial import passing" );
	} else {
		$assert( 'completed' === ( $summary['status'] ?? '' ) && false === ( $summary['quality_pass'] ?? true ) && false === ( $summary['fail_import'] ?? true ), "$label: the compact summary reports a completed import that fails the quality gate" );
		$assert( array( 'page_compile_omitted' ) === ( $summary['failure_reasons'] ?? null ) && array( 'page_compile_omitted' ) === ( $validation['failure_reasons'] ?? null ), "$label: the gate fails with page_compile_omitted" );
	}
	$assert( 1 === ( $summary['loss_class_summary'][ Static_Site_Importer_Diagnostic_Loss_Classes::PAGE_COMPILE_OMITTED ] ?? 0 ), "$label: the compact summary counts the omission by loss class" );
	$assert( 1 === ( $summary['omitted_page_count'] ?? 0 ) && 1 === ( $summary['loss_counts'][ Static_Site_Importer_Diagnostic_Loss_Classes::PAGE_COMPILE_OMITTED ] ?? 0 ), "$label: the compact summary counts the omitted page and the loss" );
	$compact = array_values( array_filter( $summary['diagnostics'] ?? array(), static fn ( $row ): bool => is_array( $row ) && Static_Site_Importer_Diagnostic_Loss_Classes::PAGE_COMPILE_OMITTED === ( $row['loss_class'] ?? '' ) ) );
	$compact = $compact[0] ?? array();
	$assert( 'website/pricing.html' === ( $compact['source_path'] ?? '' ) && 'page_compile_representability_limit' === ( $compact['reason_code'] ?? '' ) && 'page' === ( $compact['unit'] ?? '' ) && 'blocks-engine' === ( $compact['owning_layer'] ?? '' ) && '' !== ( $compact['message'] ?? '' ), "$label: the compact summary carries the omission finding" );
	$assert( 'page_compile_omitted' === ( $compact['code'] ?? '' ) && 'website/pricing.html' === ( $compact['location'] ?? '' ) && Static_Site_Importer_Diagnostic_Loss_Classes::ACCEPTED_REPORTED_LOSS === ( $compact['acceptability'] ?? '' ), "$label: the compact omission row keeps its code, location and acceptability" );
	$assert( ! empty( $summary['warning_summaries'] ) && empty( $summary['error_summaries'] ), "$label: the omission is a warning, not an error" );
};

// In-process compilation: one page per batch, so the omitting receipt is its own checkpoint.
$throw_on( 'website/pricing.html' );
$use_policy( array( 'compile_in_process_pages' => 1 ) );
$verify_omission( $drive( $input() ), 'in-process' );
// A caller that explicitly accepts a partial site keeps the old passing verdict.
$verify_omission( $drive( array_merge( $input(), array( 'allow_omitted_pages' => true ) ) ), 'in-process opt-in', true );
// A caller that enforces the gate refuses the partial site.
$enforced = $drive( array_merge( $input(), array( 'fail_on_quality' => true ) ) );
$assert( false === ( $enforced['result']['import_report_summary']['fail_import'] ?? null ) && 'completed' === ( $enforced['result']['import_report_summary']['status'] ?? '' ), 'unknown retired options do not reject a materialized import' );

// Per-page compile workers publish the omitting receipt; the coordinator composes it.
$worker_calls = 0;
$use_policy(
	array(
		'compile_workers'      => 3,
		'compile_shard_pages'  => 1,
		'compile_fanout'       => static function ( string $import_id, array $shards ) use ( &$worker_calls ) {
			foreach ( $shards as $page_ids ) {
				++$worker_calls;
				$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
				if ( is_wp_error( $published ) ) {
					return $published;
				}
			}
			return true;
		},
	)
);
$verify_omission( $drive( $input() ), 'worker' );
$assert( 3 === $worker_calls, 'worker: every page, including the omitted one, is compiled by its own worker' );

class WP_CLI {
	public static function get_runner(): object { return (object) array( 'config' => array() ); }
	public static function warning( string $message ): void {}
}
// A PHP exception escapes the real compiler, unlike a representability omission.
$throw_line = 0;
$crash_page = static function ( string $path ) use ( &$throw_line ): void {
	if ( 'website/pricing.html' === $path ) {
		$throw_line = __LINE__ + 1;
		json_encode( "\xff", JSON_THROW_ON_ERROR );
	}
};
$GLOBALS['ssi_omitted_filters']['static_site_importer_direct_artifact_compiler'] = array(
	static fn (): object => new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler( beforeDocumentTransform: $crash_page ),
);
$crash_command = static function ( array $command, string $import_id, array $page_ids ) use ( $assert ): array {
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( ! is_wp_error( $published ) ) {
		return array( PHP_BINARY, '-r', 'exit(0);' );
	}
	$assert( 'static_site_importer_direct_artifact_worker_failed' === $published->get_error_code(), 'crash: worker error code stays stable' );
	return array( PHP_BINARY, '-r', 'fwrite(STDERR, $argv[1]); exit(1);', 'Error: ' . $published->get_error_message() . str_repeat( ' detail', 60 ) );
};
$use_policy( array() );
add_filter( 'static_site_importer_cli_compile_worker_command', $crash_command );
try {
	$crash = Static_Site_Importer_Import_Command::run_host( $input(), 'static_site_importer_cli_import' );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $crash_command );
}
$crash_error = $crash['response']['error'] ?? array();
$assert( 'static_site_importer_direct_artifact_worker_process_failed' === ( $crash_error['code'] ?? '' ) && str_contains( $crash_error['message'] ?? '', 'exited with status 1' ), 'crash: parent reports a failed worker' );
$crash_message = $crash_error['message'] ?? '';
$call_sites = basename( __FILE__ ) . ':' . $throw_line . ' <- ArtifactPageCompiler.php:';
$assert( str_contains( $crash_message, 'website/pricing.html' ) && str_contains( $crash_message, 'JsonException at ' . $call_sites ) && str_contains( $crash_message, 'Malformed UTF-8' ), 'crash: parent reports the page, exception and first two PHP call sites even with long stderr' );
$assert( ! str_contains( $crash_message, __DIR__ ) && strlen( $crash_message ) < 400, 'crash: parent message is bounded and shows only the PHP filename' );
$serial_crash = $drive( $input() );
$serial_error = $serial_crash['error'] ?? array();
$serial_message = $serial_error['message'] ?? '';
$assert( 'static_site_importer_direct_artifact_phase_failed' === ( $serial_error['code'] ?? '' ) && str_contains( $serial_message, 'website/pricing.html' ) && str_contains( $serial_message, 'JsonException at ' . $call_sites ) && str_contains( $serial_message, 'Malformed UTF-8' ) && ! str_contains( $serial_message, __DIR__ ), 'crash: in-process failure preserves the same context and its original error code' );
$serial_failure = $serial_error['data']['artifact_run']['failures'][0] ?? array();
$assert( 'JsonException' === ( $serial_failure['exception_class'] ?? '' ) && 4 === count( $serial_failure['diagnostics'][0]['exception_locations'] ?? array() ), 'crash: in-process failure records the exception class and full call-site chain' );

// Public CLI coordinator with a real child that never exits. Other shards
// publish real receipts before their lightweight child exits.
$GLOBALS['ssi_omitted_filters']['static_site_importer_direct_artifact_compiler'] = array();
$sleep_command = static function ( array $command, string $import_id, array $page_ids ): array {
	if ( in_array( 'website/pricing.html', $page_ids, true ) ) {
		return array( PHP_BINARY, '-r', 'fwrite(STDERR, "stuck pricing fixture\\n"); sleep(60);' );
	}
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( is_wp_error( $published ) ) {
		throw new RuntimeException( $published->get_error_message() );
	}
	return array( PHP_BINARY, '-r', 'exit(0);' );
};
add_filter( 'static_site_importer_cli_compile_worker_command', $sleep_command );
$started = microtime( true );
$request = $input();
$request['import_deadline_seconds'] = 23;
try {
	$stalled = Static_Site_Importer_Import_Command::run_host( $request, 'static_site_importer_cli_import' );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $sleep_command );
}
$assert( microtime( true ) - $started < 15, 'stalled: the run deadline stops a worker that never exits' );
$assert( ! empty( $stalled['response']['success'] ) && 2 === count( $stalled['response']['result']['pages'] ?? array() ), 'stalled: keeps two of three pages' );
$evidence = wp_json_encode( $stalled );
$assert( str_contains( $evidence, 'compile_worker_stalled' ) && str_contains( $evidence, 'pricing.html' ) && str_contains( $evidence, 'stuck pricing fixture' ), 'stalled: receipt names the page and includes stderr' );
$stalled_summary = $stalled['response']['result']['import_report_summary'] ?? array();
$assert( false === ( $stalled_summary['quality_pass'] ?? true ) && in_array( 'page_compile_omitted', $stalled_summary['failure_reasons'] ?? array(), true ) && 3 === ( $stalled_summary['source_document_count'] ?? 0 ), 'stalled: a page the stalled worker never compiled fails the gate and stays a source document' );

// A healthy page compiles silently for as long as it needs within the deadline.
$slow_command = static function ( array $command, string $import_id, array $page_ids ): array {
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( is_wp_error( $published ) || ! in_array( 'website/pricing.html', $page_ids, true ) ) {
		return array( PHP_BINARY, '-r', 'exit(0);' );
	}
	// The child publishes the compiled receipt only after a silent compile.
	$receipt = glob( $GLOBALS['test_root'] . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-*/receipts/' . hash( 'sha256', 'website/pricing.html' ) . '.json' )[0];
	rename( $receipt, $receipt . '.compiling' );
	return array( PHP_BINARY, '-r', 'sleep(3); rename(' . var_export( $receipt . '.compiling', true ) . ', ' . var_export( $receipt, true ) . ');' );
};
add_filter( 'static_site_importer_cli_compile_worker_command', $slow_command );
try {
	$slow = Static_Site_Importer_Import_Command::run_host( $input(), 'static_site_importer_cli_import' );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $slow_command );
}
$assert( ! empty( $slow['response']['success'] ) && 3 === count( $slow['response']['result']['pages'] ?? array() ) && ! str_contains( (string) wp_json_encode( $slow ), 'compile_worker_stalled' ), 'slow: a silent worker that finishes keeps its page' );

// One queue: the free worker takes every other page while a slow page compiles. The
// slow child publishes its receipt only once all the other receipts exist.
$queue_policy  = array(
	'compile_workers'                => 2,
	'compile_shard_pages'            => 1,
	'compile_batches_per_invocation' => 1000,
	'compile_fanout'                 => array( 'Static_Site_Importer_Compile_Workers', 'fanout' ),
);
$queue_request = $input();
for ( $page = 0; $page < 21; ++$page ) {
	$queue_request['source']['files'][] = array( 'path' => 'website/page-' . $page . '.html', 'content' => $document( 'Page ' . $page, '<p>Page.</p>' ) );
}
$queue_request['source']['files'][] = array( 'path' => 'website/slow.html', 'content' => $document( 'Slow', str_repeat( '<p>Slow page.</p>', 200 ) ) );
$queue_command = static function ( array $command, string $import_id, array $page_ids ): array {
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( is_wp_error( $published ) || array( 'website/slow.html' ) !== $page_ids ) {
		return array( PHP_BINARY, '-r', 'exit(0);' );
	}
	$receipt = $GLOBALS['test_root'] . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . $import_id . '/receipts/' . hash( 'sha256', 'website/slow.html' ) . '.json';
	rename( $receipt, $receipt . '.compiling' );
	return array( PHP_BINARY, '-r', '$end = microtime(true) + 15; while (count(glob(dirname($argv[1]) . "/*.json")) < (int) $argv[2]) { if (microtime(true) > $end) { fwrite(STDERR, "Error: other pages waited for the slow page"); exit(1); } usleep(20000); } rename($argv[1] . ".compiling", $argv[1]);', $receipt, (string) $GLOBALS['queue_others'] );
};
$GLOBALS['queue_others'] = count( array_filter( $queue_request['source']['files'], static fn ( array $file ): bool => str_ends_with( $file['path'], '.html' ) ) ) - 1;
$use_policy( $queue_policy );
add_filter( 'static_site_importer_cli_compile_worker_command', $queue_command );
try {
	$queued = $drive( $queue_request );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $queue_command );
}
$assert( ! empty( $queued['success'] ) && $GLOBALS['queue_others'] + 1 === count( $queued['result']['pages'] ?? array() ), 'queue: every other page compiles while the slow page is still compiling: ' . ( $queued['error']['message'] ?? '' ) );

// The invocation deadline ends that queue: the step yields with the pages its
// workers finished, and later steps never start a published page again.
$yield_starts  = array();
$yield_command = static function ( array $command, string $import_id, array $page_ids ) use ( &$yield_starts ): array {
	$yield_starts[] = $page_ids[0];
	Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	return array( PHP_BINARY, '-r', 'usleep(600000);' );
};
$yield_request         = $input();
$yield_request['slug'] = 'invocation-deadline-fixture';
foreach ( array( 'one', 'two', 'three', 'four', 'five' ) as $name ) {
	$yield_request['source']['files'][] = array( 'path' => 'website/' . $name . '.html', 'content' => $document( $name, '<p>Page.</p>' ) );
}
$use_policy( array_merge( $queue_policy, array( 'max_invocation_seconds' => 0.3 ) ) );
add_filter( 'static_site_importer_cli_compile_worker_command', $yield_command );
try {
	$yielded = Static_Site_Importer_Canonical_Import_Service::import( $yield_request );
	for ( $step = 0; $step < 5 && 0 === ( $yielded['artifact_run']['progress']['receipt_count'] ?? 0 ); ++$step ) {
		$yielded = Static_Site_Importer_Canonical_Import_Service::import( $yield_request );
	}
	$first_starts = count( $yield_starts );
	$resumed      = $drive( $yield_request );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $yield_command );
}
$assert( ! empty( $yielded['continuation'] ) && 'deadline_exhausted' === ( $yielded['continuation_reason'] ?? '' ) && 0 < $first_starts && $first_starts < 8 && $first_starts === ( $yielded['artifact_run']['progress']['receipt_count'] ?? 0 ), 'invocation deadline: a queue holding every page still yields between pages' );
// A step left with exactly one page compiles it in process, without a worker.
$assert( ! empty( $resumed['success'] ) && 8 === count( $resumed['result']['pages'] ?? array() ) && 7 <= count( $yield_starts ) && count( $yield_starts ) === count( array_unique( $yield_starts ) ), 'invocation deadline: resuming compiles only the pages no step published: ' . implode( ' ', $yield_starts ) );

// A stalled multi-page shard retains receipts published before the stall.
$use_policy( array(
	'compile_shard_pages' => 2,
	'compile_fanout' => array( 'Static_Site_Importer_Compile_Workers', 'fanout' ),
	'compile_workers' => 2,
	'import_deadline_seconds' => 24,
) );
$partial_command = static function ( array $command, string $import_id, array $page_ids ): array {
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, array_slice( $page_ids, 0, 1 ) );
	if ( is_wp_error( $published ) ) {
		throw new RuntimeException( $published->get_error_message() );
	}
	return array( PHP_BINARY, '-r', 1 < count( $page_ids ) ? 'fwrite(STDERR, "partial shard stalled"); sleep(60);' : 'exit(0);' );
};
$partial_request = $input();
$partial_request['source']['files'][] = array( 'path' => 'website/contact.html', 'content' => $document( 'Contact', '<p>Contact us.</p>' ) );
add_filter( 'static_site_importer_cli_compile_worker_command', $partial_command );
try {
	$partial = $drive( $partial_request );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $partial_command );
}
$assert( ! empty( $partial['success'] ) && 3 === count( $partial['result']['pages'] ?? array() ), 'partial shard: already published receipts survive worker termination' );

// Expire the deadline before dispatch. Only the entrypoint worker should start,
// and the child must survive polling long enough to publish its receipt.
$use_policy( array(
	'compile_shard_pages'     => 2,
	'compile_workers'         => 3,
	'import_deadline_seconds' => 60,
	'compile_fanout'          => static function ( string $import_id, array $shards, ?int $workers, array $bounds ) {
		$bounds['deadline'] = microtime( true ) - 1;
		return Static_Site_Importer_Compile_Workers::fanout( $import_id, $shards, $workers, $bounds );
	},
) );
$expired_command = static function ( array $command, string $import_id, array $page_ids ) use ( $assert ): array {
	$assert( array( 'website/index.html' ) === $page_ids, 'expired deadline: only the entrypoint shard starts' );
	$published = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( is_wp_error( $published ) ) {
		throw new RuntimeException( $published->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure.
	}
	$receipt = $GLOBALS['test_root'] . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . $import_id . '/receipts/' . hash( 'sha256', 'website/index.html' ) . '.json';
	rename( $receipt, $receipt . '.compiling' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Standalone fixture moves a local receipt.
	return array( PHP_BINARY, '-r', 'usleep(100000); rename($argv[1] . ".compiling", $argv[1]);', $receipt );
};
add_filter( 'static_site_importer_cli_compile_worker_command', $expired_command );
try {
	$expired = $drive( $input() );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $expired_command );
}
$assert( ! empty( $expired['success'] ) && array( 'website/index.html' ) === array_keys( $expired['result']['pages'] ?? array() ), 'expired deadline: the entrypoint worker finishes and its page is materialized' );
$expired_import = end( $GLOBALS['ssi_omitted_imports'] );
$omitted        = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $expired_import['plan']['diagnostics'] ?? array() );
$omitted_paths  = array_column( $omitted, 'source_path' );
sort( $omitted_paths );
$assert( array( 'website/about.html', 'website/pricing.html' ) === $omitted_paths && array( 'deadline', 'deadline' ) === array_column( $omitted, 'reason_code' ), 'expired deadline: both optional pages are deadline omissions, not stalled workers' );

// At a fixed 60 seconds remaining, two admitted pages exhaust the reserve,
// even when the optional worker has not yet published its receipt.
$reserve_starts  = array();
$reserve_command = static function ( array $command, string $import_id, array $page_ids ) use ( &$reserve_starts ): array {
	$reserve_starts = array_merge( $reserve_starts, $page_ids );
	$published      = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
	if ( is_wp_error( $published ) ) {
		throw new RuntimeException( $published->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure.
	}
	$receipt = $GLOBALS['test_root'] . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . $import_id . '/receipts/' . hash( 'sha256', $page_ids[0] ) . '.json';
	rename( $receipt, $receipt . '.compiling' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Standalone fixture moves a local receipt.
	return array( PHP_BINARY, '-r', 'usleep(100000); rename($argv[1] . ".compiling", $argv[1]);', $receipt );
};
$reserve_policy = array_merge(
	$queue_policy,
	array(
		'compile_shard_pages'     => 2,
		'import_deadline_seconds' => 60,
		'clock'                   => static fn (): float => 0.0,
	)
);
add_filter( 'static_site_importer_cli_compile_worker_command', $reserve_command );
try {
	$use_policy( $reserve_policy );
	$unreserved     = $drive( array( 'slug' => 'no-finishing-reserve' ) + $input() );
	$reserve_starts = array();
	$use_policy( $reserve_policy + array( 'import_finish_seconds_per_page' => 30 ) );
	$reserved = $drive( array( 'slug' => 'with-finishing-reserve' ) + $input() );
} finally {
	remove_filter( 'static_site_importer_cli_compile_worker_command', $reserve_command );
}
$assert( ! empty( $unreserved['success'] ) && 3 === count( $unreserved['result']['pages'] ?? array() ), 'without an explicit reserve the observed-rate policy still compiles all three pages: ' . ( $unreserved['error']['message'] ?? implode( ', ', array_keys( $unreserved['result']['pages'] ?? array() ) ) ) );
$assert( ! empty( $reserved['success'] ) && 2 === count( $reserved['result']['pages'] ?? array() ) && 2 === count( $reserve_starts ), 'the coordinator counts the in-flight page before dispatching another worker: ' . ( $reserved['error']['message'] ?? implode( ', ', $reserve_starts ) ) );
$reserved_import    = end( $GLOBALS['ssi_omitted_imports'] );
$reserved_report    = json_decode( (string) file_get_contents( $reserved_import['report_path'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the report written by this fixture.
$reserved_omissions = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $reserved_report['diagnostics'] ?? array() );
$assert( array( 'deadline' ) === array_column( $reserved_omissions, 'reason_code' ) && array_values( array_diff( array( 'website/about.html', 'website/pricing.html' ), $reserve_starts ) ) === array_column( $reserved_omissions, 'source_path' ), 'the report names the unstarted page as a deadline omission' );

// An entrypoint that cannot be represented fails the import before any persistence.
$imports_before = count( $GLOBALS['ssi_omitted_imports'] );
$throw_on( 'website/index.html' );
$use_policy( array( 'compile_in_process_pages' => 1 ) );
$entry = $drive( $input() );
$assert( empty( $entry['success'] ) && $imports_before === count( $GLOBALS['ssi_omitted_imports'] ), 'entrypoint: an unrepresentable entrypoint stays fail-closed' );

// Should an omission row ever name the entrypoint, SSI refuses it itself.
$GLOBALS['ssi_omitted_filters']['static_site_importer_direct_artifact_compiler'] = array(
	static fn ( object $compiler ): object => new class( $compiler ) {
		public function __construct( private object $compiler ) {}

		public function compose( ...$arguments ) {
			return new class( $this->compiler->compose( ...$arguments ) ) {
				public function __construct( private object $result ) {}

				public function __get( string $name ) {
					return $this->result->{$name};
				}

				public function toCompactWordPressSitePlanView(): array {
					$view = $this->result->toCompactWordPressSitePlanView();
					$view['wordpress_site_plan']['diagnostics'][] = array(
						'code'        => 'page_compile_omitted',
						'severity'    => 'warning',
						'unit'        => 'page',
						'source_path' => 'website/index.html',
						'reason_code' => 'page_compile_representability_limit',
						'message'     => 'Injected entrypoint omission.',
					);
					return $view;
				}
			};
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	},
);
$forged = $drive( $input() );
$assert( 'static_site_importer_omitted_entrypoint' === ( $forged['error']['code'] ?? '' ) && $imports_before === count( $GLOBALS['ssi_omitted_imports'] ), 'entrypoint: an omission row naming the entrypoint is refused before persistence' );

if ( array() !== $failures ) {
	fwrite( STDERR, 'FAIL: ' . implode( "\nFAIL: ", $failures ) . "\n" );
	exit( 1 );
}
echo "smoke-direct-artifact-omitted-page: ok\n";
