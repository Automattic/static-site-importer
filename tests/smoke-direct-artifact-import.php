<?php
/** Run: php tests/smoke-direct-artifact-import.php */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'STATIC_SITE_IMPORTER_PATH', dirname( __DIR__ ) . '/' );

$test_root = sys_get_temp_dir() . '/ssi-direct-artifact-' . bin2hex( random_bytes( 4 ) );
$GLOBALS['ssi_direct_filters'] = array();
$GLOBALS['ssi_direct_actions'] = array();
$GLOBALS['ssi_direct_mutations'] = 0;
$GLOBALS['ssi_direct_last_args'] = array();
$GLOBALS['ssi_direct_compiled_results'] = array();
$GLOBALS['ssi_direct_checkpoint_reads'] = array();
$GLOBALS['ssi_direct_lifecycle_preparations'] = 0;

class WP_Error {
	public function __construct( private string $code, private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_salt( $scheme = 'auth' ): string { return 'plan-test-salt-' . $scheme; }
function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); }
function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0777, true ); }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . '/'; }
function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ); }
function get_theme_root(): string { return $GLOBALS['test_root'] . '/themes'; }
function wp_upload_dir(): array { return array( 'basedir' => $GLOBALS['test_root'] ); }
function get_current_blog_id(): int { return 17; }
function get_current_user_id(): int { return 827; }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000827'; }
function apply_filters( string $hook, $value, ...$args ) {
	if ( 'static_site_importer_run_storage_root' === $hook ) { return $GLOBALS['test_root'] . '/static-site-importer'; }
	foreach ( $GLOBALS['ssi_direct_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( string $hook, callable $callback ): bool {
	$GLOBALS['ssi_direct_filters'][ $hook ][] = $callback;
	return true;
}
function remove_filter( string $hook, callable $callback ): bool {
	$callbacks = $GLOBALS['ssi_direct_filters'][ $hook ] ?? array();
	foreach ( $callbacks as $index => $registered ) {
		if ( $registered === $callback ) {
			unset( $callbacks[ $index ] );
			$GLOBALS['ssi_direct_filters'][ $hook ] = array_values( $callbacks );
			return true;
		}
	}
	return false;
}
function add_action( string $hook, callable $callback ): void {
	$GLOBALS['ssi_direct_actions'][ $hook ][] = $callback;
}
function remove_action( string $hook, callable $callback ): void {
	$GLOBALS['ssi_direct_actions'][ $hook ] = array_values( array_filter( $GLOBALS['ssi_direct_actions'][ $hook ] ?? array(), static fn ( $registered ): bool => $registered !== $callback ) );
}
function do_action( string $hook, ...$args ): void {
	foreach ( $GLOBALS['ssi_direct_actions'][ $hook ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}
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

class Static_Site_Importer_Theme_Generator {
	public static function import_website_artifact( array $artifact, array $args = array() ) {
		if ( ! empty( $GLOBALS['ssi_pending_runtime_regression'] ) ) {
			$dependencies = Static_Site_Importer_Dependency_Manager::materialize_lifecycle_dependencies(
				array(
					'dependencies' => array(
						'form' => array(
							'required' => true,
							'adapter'  => array(
								'dependencies' => array(
									array(
										'type'                  => 'wp_org_plugin',
										'slug'                  => 'jetpack',
										'plugin_file'           => 'jetpack/jetpack.php',
										'availability_callback' => static fn (): bool => 'resume' === ( $args['runtime_lifecycle_phase'] ?? '' ),
									),
								),
							),
						),
					),
				),
				$args
			);
			if ( is_wp_error( $dependencies ) ) {
				return $dependencies;
			}
			$GLOBALS['ssi_pending_dependency_reports'] = $dependencies;
		}
		if ( true !== ( $args['_static_site_importer_precompiled_source'] ?? null ) || ! is_array( $args['compiled_artifact_result'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $args['import_run_id'] ?? '' ) ) ) {
			throw new RuntimeException( 'Materialization must receive the frozen precompiled result and stable run id.' );
		}
		if ( 'blocks-engine/wordpress-site-plan-view/v2' === ( $args['compiled_artifact_result']['schema'] ?? '' ) ) {
			$args['compiled_artifact_result'] = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView::materialize( $args['compiled_artifact_result'] );
		}
		// Outside a measured materialization (the prepare pass) this must record nothing.
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.pages' );
		usleep( 2000 );
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.navigation' );
		Static_Site_Importer_Materialize_Timings::enter( 'materialize.pages' );
		if ( is_wp_error( $GLOBALS['ssi_direct_materialization_error'] ?? null ) ) {
			return $GLOBALS['ssi_direct_materialization_error'];
		}
		if ( 'prepare' === ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
			++$GLOBALS['ssi_direct_lifecycle_preparations'];
			$GLOBALS['ssi_direct_last_args'] = $args;
			return array(
				'status'                       => 'dependencies_prepared',
				'runtime_lifecycle_checkpoint' => '0123456789abcdef0123456789abcdef',
				'fresh_runtime'                => array( 'request_id' => '00000000-0000-4000-8000-000000000827' ),
			);
		}
		if ( 'resume' !== ( $args['runtime_lifecycle_phase'] ?? '' ) ) {
			return new WP_Error( 'static_site_importer_required_runtime_dependency_missing', 'The fixture dependency becomes available only in a fresh runtime.' );
		}
		++$GLOBALS['ssi_direct_mutations'];
		$GLOBALS['ssi_direct_last_args'] = $args;
		$GLOBALS['ssi_direct_compiled_results'][] = $args['compiled_artifact_result'];
		$plan = $args['compiled_artifact_result']['wordpress_site_plan'] ?? array();
		return array(
			'theme_slug'            => 'direct-artifact-fixture',
			'theme_name'            => 'Direct Artifact Fixture',
			'quality'               => array( 'fallback_count' => 2, 'unsupported_fallback_count' => 2, 'pass' => false, 'fail_import' => true ),
			'import_report'         => array( 'quality' => array( 'fallback_count' => 2, 'unsupported_fallback_count' => 2 ) ),
			'import_report_summary' => array( 'status' => 'failed', 'quality_pass' => false, 'fail_import' => true, 'fallback_count' => 2, 'unsupported_fallback_count' => 2 ),
			'import_validation_result' => array(
				'status'       => 'failed',
				'quality_pass' => false,
				'fail_import'  => true,
				'counts'       => array( 'fallback_blocks' => 2, 'unsupported_fallbacks' => 2 ),
			),
			'materialization_receipt' => array(
				'status'     => 'completed',
				'page_count' => count( $plan['pages'] ?? array() ),
				...( ! empty( $GLOBALS['ssi_direct_test_retained_plan'] ) ? array( 'plan' => $plan, 'plan_identity' => $plan['plan_identity'] ?? array() ) : array() ),
			),
		);
	}
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-canonical-import-service.php';
require_once dirname( __DIR__ ) . '/includes/cli.php';

// Each host step runs in another PHP process, just as the default CLI invoker does.
if ( '--pending-runtime-step' === ( $argv[1] ?? '' ) ) {
	$test_root = (string) $argv[2];
	$GLOBALS['ssi_pending_runtime_regression'] = true;
	class Static_Site_Importer_Plugin_Materializer {
		public static function ensure_wp_org_plugin( string $slug, string $plugin_file, ?callable $availability_check = null, ?callable $preparation_callback = null ): array {
			return array(
				'slug' => $slug,
				'installed' => true,
				'active' => true,
				'status' => $availability_check() ? 'available' : 'activated_pending_fresh_runtime',
			);
		}
	}
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
	$request = json_decode( (string) stream_get_contents( STDIN ), true );
	$result = Static_Site_Importer_Canonical_Import_Service::import( $request );
	$result['test_dependency_reports'] = $GLOBALS['ssi_pending_dependency_reports'] ?? array();
	echo wp_json_encode( $result );
	exit( 0 );
}

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
// Run with SSI_FINALIZATION_PROBE=74 php -d memory_limit=512M tests/smoke-direct-artifact-import.php.
// Public-safe compiler/checkpoint probe: the materializer here is a stub and
// continuations share one PHP process (unlike separate CLI invocations). This
// cannot establish live WordPress materialization cost or CWCTU parity.
if ( getenv( 'SSI_FINALIZATION_PROBE' ) ) {
	$count = min( 74, max( 2, (int) getenv( 'SSI_FINALIZATION_PROBE' ) ) );
	$root  = dirname( __DIR__ ) . '/tests/fixtures/direct-artifact-multi-page/';
	$html  = (string) file_get_contents( $root . 'about.html' );
	$files = array( array( 'path' => 'website/index.html', 'content' => (string) file_get_contents( $root . 'index.html' ) ) );
	for ( $i = 1; $i < $count; ++$i ) {
		$files[] = array( 'path' => sprintf( 'website/page-%03d.html', $i ), 'content' => str_replace( 'About', 'Page ' . $i, $html ) );
	}
	$files[] = array( 'path' => 'website/styles.css', 'content' => (string) file_get_contents( $root . 'styles.css' ) );
	$stages = array();
	$sample = static function ( string $stage ) use ( &$stages ): void {
		$usage = getrusage();
		$stages[] = array( 'stage' => $stage, 'php_bytes' => memory_get_usage( true ), 'php_peak_bytes' => memory_get_peak_usage( true ), 'rss_max_native' => $usage['ru_maxrss'] );
	};
	$compile_batches = 0;
	$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'][] = static function ( string $phase ) use ( $sample, &$compile_batches, $count ): void {
		if ( 'compile_pages' === $phase ) {
			++$compile_batches;
			if ( 1 !== $compile_batches && $count !== $compile_batches ) { return; }
		}
		$sample( 'before_' . $phase . ( 'compile_pages' === $phase ? '_' . $compile_batches : '' ) );
	};
	$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_checkpoint_read'][] = static function ( string $kind ) use ( $sample ): void {
		if ( in_array( $kind, array( 'composed', 'artifact', 'materialization' ), true ) ) { $sample( 'read_' . $kind ); }
	};
	$input = array( 'operation' => 'apply', 'slug' => 'direct-artifact-fixture', 'source_metadata' => array( 'source_path' => 'https://source.example.test/' ), 'source' => array( 'type' => 'files', 'entrypoint' => 'website/index.html', 'files' => $files ) );
	$sample( 'start' );
	for ( $attempt = 0; $attempt < $count + 10; ++$attempt ) {
		$result = Static_Site_Importer_Canonical_Import_Service::import( $input );
		if ( empty( $result['success'] ) ) { throw new RuntimeException( 'Probe failed: ' . json_encode( $result['error'] ?? $result ) ); }
		if ( empty( $result['continuation'] ) ) { break; }
		$input['source'] = array( 'type' => 'files', 'import_id' => $result['import_id'] );
		if ( 'dependencies_prepared' === ( $result['continuation_reason'] ?? '' ) ) {
			$input['runtime_lifecycle_phase'] = 'resume';
			$input['runtime_lifecycle_request_id'] = $result['result']['fresh_runtime']['request_id'];
			$input['runtime_lifecycle_checkpoint'] = $result['result']['runtime_lifecycle_checkpoint'];
		}
	}
	$assert( empty( $result['continuation'] ), 'probe must complete' );
	$plan = $GLOBALS['ssi_direct_compiled_results'][0]['wordpress_site_plan'] ?? array();
	$assert( $count === count( $plan['pages'] ?? array() ) && $count === ( $result['artifact_run']['work']['pages_compiled'] ?? 0 ), 'probe must retain every generated page in the completed output' );
	$sample( 'completed' );
	print json_encode( array( 'fixture' => 'public-safe direct-artifact-multi-page, synthetic about-page variants', 'source_pages' => $count, 'rss_max_units' => 'Darwin bytes; Linux KiB', 'stages' => $stages, 'output_sha256' => hash( 'sha256', json_encode( $plan ) ), 'output_pages' => count( $plan['pages'] ), 'compile_batches' => $compile_batches, 'materializations' => $result['artifact_run']['work']['materializations'] ?? null ), JSON_PRETTY_PRINT ) . "\n";
	exit( 0 );
}
$validate_receipt = new ReflectionMethod( Static_Site_Importer_Direct_Artifact_Import::class, 'validate_receipt' );
$shared_receipt_contract = array( 'digest' => 'shared-digest', 'shared_reduction_digest' => 'shared-reduction-digest' );
$page_receipt_contract = array( 'page_id' => 'website/index.html', 'digest' => 'page-digest', 'compiler_options' => array(), 'output_schema' => 'blocks-engine/php-transformer/result/v1' );
$compact_receipt = array(
	'receipt_schema'          => 'blocks-engine/php-transformer/compiled-page-receipt/v3',
	'page_id'                 => 'website/index.html',
	'shared_digest'           => 'shared-digest',
	'shared_reduction_digest' => 'shared-reduction-digest',
	'compiler_options'        => array(),
	'output_schema'           => 'blocks-engine/php-transformer/result/v1',
	'digest'                  => 'compact-receipt-digest',
	'compiled_documents'      => array(),
	'owned_document_paths'    => array(),
	'terminal_reduction'      => array_fill_keys( array( 'normalization', 'source_documents', 'owned_transformable_paths', 'component_facts', 'block_types' ), array() ),
);
$assert( true === $validate_receipt->invoke( null, $compact_receipt, $page_receipt_contract, $shared_receipt_contract ), 'compact v3 receipts must validate without duplicated shared files' );
foreach ( array_keys( $compact_receipt['terminal_reduction'] ) as $required_fact ) {
	$incomplete_receipt = $compact_receipt;
	unset( $incomplete_receipt['terminal_reduction'][ $required_fact ] );
	$assert( is_wp_error( $validate_receipt->invoke( null, $incomplete_receipt, $page_receipt_contract, $shared_receipt_contract ) ), 'compact v3 receipts must retain required terminal facts: ' . $required_fact );
}
$legacy_receipt = $compact_receipt;
$legacy_receipt['receipt_schema'] = 'blocks-engine/php-transformer/compiled-page-receipt/v2';
$assert( is_wp_error( $validate_receipt->invoke( null, $legacy_receipt, $page_receipt_contract, $shared_receipt_contract ) ), 'retired v2 receipts are rejected' );
$hash_json = new ReflectionMethod( Static_Site_Importer_Direct_Artifact_Import::class, 'hash_json' );
$ordered = array( 'z' => array( 'b' => 2, 'a' => 1 ), 'a' => 'https://example.com/a/b' );
$canonical = array( 'a' => 'https://example.com/a/b', 'z' => array( 'a' => 1, 'b' => 2 ) );
$assert( hash( 'sha256', (string) wp_json_encode( $ordered ) ) === $hash_json->invoke( null, $ordered, false ), 'streamed source identity must preserve the exact ordered JSON hash' );
$assert( hash( 'sha256', (string) wp_json_encode( $canonical ) ) === $hash_json->invoke( null, $ordered, true ), 'streamed checkpoint identity must preserve the exact recursively canonical JSON hash' );
$assert( wp_mkdir_p( $test_root ), 'the fixture workspace root must be created' );
require_once __DIR__ . '/fixtures/content-policy-intakes.php';
$freeze_policy = static fn ( array $policy ): array => array_merge( $policy, array( 'freeze_continuation_bytes' => 1 ) );
add_filter( 'static_site_importer_direct_artifact_run_policy', $freeze_policy );
ssi_test_content_policy_intakes( static function ( string $label, bool $accepted, $runtime, array $artifact, ?object $reader ) use ( $assert ): void {
	// Normalization carries every file; the freeze boundary owns the one static-content decision.
	$assert( is_array( $runtime ), 'real normalizer defers the static-content decision: ' . $label );
	$counted_reader = null === $reader ? null : new class( $reader ) {
		public int $reads = 0;
		public function __construct( private object $reader ) {}
		public function read( array $reference ): string { ++$this->reads; return $this->reader->read( $reference ); }
	};
	$result = Static_Site_Importer_Direct_Artifact_Import::start( $artifact, array(), 'files', 'plan', array(), $counted_reader );
	$assert( $accepted ? is_array( $result ) && 'artifact_frozen' === ( $result['continuation_reason'] ?? '' ) : is_wp_error( $result ) && 'static_site_importer_executable_source_rejected' === $result->get_error_code(), 'direct freeze verdict: ' . $label );
	if ( $accepted && null !== $counted_reader && isset( $artifact['files'][0]['payload_reference'] ) ) {
		$assert( 1 === $counted_reader->reads, 'direct freeze must scan and retain textual source in one read: ' . $label );
	}
} );
remove_filter( 'static_site_importer_direct_artifact_run_policy', $freeze_policy );
$primitive_workspace = new Static_Site_Importer_Artifact_Run_Workspace( $test_root, 'direct-checkpoint-primitives' );
$assert( ! is_wp_error( $primitive_workspace->publish_json_once( 'ordered.json', $ordered ) ) && wp_json_encode( $ordered, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION ) === $primitive_workspace->read_raw( 'ordered.json' ), 'streamed immutable JSON must preserve exact pretty-printed checkpoint bytes' );
$exclusive_copy        = new ReflectionMethod( Static_Site_Importer_Artifact_Run_Workspace::class, 'copy_exclusively' );
$exclusive_source      = $test_root . '/exclusive-source';
$exclusive_destination = $test_root . '/exclusive-destination';
file_put_contents( $exclusive_source, 'checkpoint' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Builds an isolated checkpoint fallback fixture.
$assert( true === $exclusive_copy->invoke( null, $exclusive_source, $exclusive_destination ) && 'checkpoint' === file_get_contents( $exclusive_destination ) && false === $exclusive_copy->invoke( null, $exclusive_source, $exclusive_destination ), 'exclusive checkpoint fallback supports filesystems without hard links without replacing the first writer' );
$large_chunk = str_repeat( 'x', 1024 * 1024 );
$large_artifact = array();
for ( $index = 0; $index < 96; ++$index ) {
	$large_artifact[ 'file-' . $index ] = array( 'content' => $large_chunk );
}
memory_reset_peak_usage();
$memory_before = memory_get_usage( true );
$large_identity = $hash_json->invoke( null, $large_artifact, false );
$large_checkpoint = $primitive_workspace->publish_json_once( 'large.json', $large_artifact );
$identity_peak_delta = memory_get_peak_usage( true ) - $memory_before;
$assert( preg_match( '/^[a-f0-9]{64}$/', $large_identity ) && ! is_wp_error( $large_checkpoint ) && $identity_peak_delta < 16 * 1024 * 1024, 'streamed identity and checkpoint publication must not allocate the logical 96 MB artifact as one JSON string' );
unset( $large_artifact, $large_chunk );
$assert( ! is_wp_error( $primitive_workspace->publish_raw_once( 'immutable.json', '{"value":1}' ) ), 'immutable checkpoint publication must succeed once' );
$assert( ! is_wp_error( $primitive_workspace->publish_raw_once( 'immutable.json', '{"value":1}' ) ), 'identical immutable checkpoint replay must be accepted' );
$immutable_conflict = $primitive_workspace->publish_raw_once( 'immutable.json', '{"value":2}' );
$assert( is_wp_error( $immutable_conflict ) && 'static_site_importer_artifact_workspace_conflict' === $immutable_conflict->get_error_code(), 'different immutable checkpoint bytes must fail closed' );
$fixture = dirname( __DIR__ ) . '/tests/fixtures/direct-artifact-multi-page';
$files = array();
foreach ( array( 'index.html', 'about.html', 'contact.html', 'styles.css' ) as $name ) {
	$files[] = array(
		'path'    => 'website/' . $name,
		'content' => (string) file_get_contents( $fixture . '/' . $name ),
	);
}
$input = static fn ( string $operation = 'apply' ): array => array(
	'operation'               => $operation,
	'slug'                    => 'direct-artifact-fixture',
	'source_metadata'         => array( 'source_path' => 'https://source.example.test/' ),
	'source'                  => array(
		'type'       => 'files',
		'entrypoint' => 'website/index.html',
		'files'      => $files,
	),
);
$resume = static fn ( string $id, string $operation = 'apply' ): array => array(
	'operation'                    => $operation,
	'slug'                         => 'direct-artifact-fixture',
	'source_metadata'              => array( 'source_path' => 'https://source.example.test/' ),
	'source'                       => array(
		'type'      => 'files',
		'import_id' => $id,
	),
);
$drive_apply = static function ( array $request, ?callable $invoke = null ): array {
	$invoke = $invoke ?? static fn ( array $step ): array => Static_Site_Importer_Canonical_Import_Service::import( $step );
	for ( $attempt = 0; $attempt < 20; ++$attempt ) {
		$GLOBALS['ssi_direct_last_drive_request'] = $request;
		$result = $invoke( $request );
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
	throw new RuntimeException( 'The direct apply fixture exceeded its continuation bound.' );
};
// Real folder and ZIP sources should produce the same pages and assets with or without macOS metadata.
$macos_files = array(
	'index.html' => '<link rel="stylesheet" href="style.css"><main><h1>Home</h1></main>',
	'about.html' => '<main><h1>About</h1></main>',
	'style.css'  => 'main{color:#123456}',
);
$macos_metadata = array(
	'._index.html'                    => "\x00\x05\x16\x07Mac OS X metadata",
	'._photo.png'                     => "\x00\x05\x16\x07Mac OS X metadata",
	'__MACOSX/extra.html'             => '<main><h1>Extra</h1></main>',
	'assets/__MACOSX/deep/hidden.html' => '<main><h1>Hidden</h1></main>',
);
$macos_inventory = array();
foreach ( array( 'clean' => $macos_files, 'metadata' => $macos_files + $macos_metadata ) as $variant => $source_files ) {
	$dirname  = 'macos-' . $variant;
	$zip_name = $dirname . '.zip';
	$zip      = new ZipArchive();
	$assert( true === $zip->open( $test_root . '/' . $zip_name, ZipArchive::CREATE ), 'open macOS fixture ZIP' );
	foreach ( $source_files as $path => $content ) {
		$file_path = $test_root . '/' . $dirname . '/' . $path;
		wp_mkdir_p( dirname( $file_path ) );
		file_put_contents( $file_path, $content );
		$assert( $zip->addFile( $file_path, $path ), 'add real file to macOS fixture ZIP: ' . $path );
	}
	$assert( $zip->close(), 'write macOS fixture ZIP' );
	foreach ( array( 'files' => $dirname, 'zip' => $zip_name ) as $type => $name ) {
		$request = Static_Site_Importer_Request_Bundle::prepare(
			array(
				'operation' => 'plan',
				'slug'      => 'macos-metadata-fixture',
				'source'    => array( 'type' => $type, 'ref' => 'request-bundle:' . $name ),
			),
			$test_root . '/request.json'
		);
		$assert( is_array( $request ), 'prepare macOS fixture request: ' . $name );
		$result = $drive_apply( $request );
		$assert( ! empty( $result['success'] ), 'plan macOS fixture: ' . $name );
		$pages  = array_column( $result['plan']['pages'] ?? array(), 'source_path' );
		$assets = array_column( $result['plan']['assets'] ?? array(), 'source_path' );
		sort( $pages );
		sort( $assets );
		$assert( array( 'website/about.html', 'website/index.html' ) === $pages, 'import only the two site pages: ' . $name . ' (' . implode( ', ', $pages ) . ')' );
		$assert( in_array( 'website/style.css', $assets, true ), 'import the linked stylesheet: ' . $name );
		// An unreferenced binary sidecar must not be retained even if it would not appear in the plan.
		$inventory = array( $assets, $result['artifact_run']['work']['payloads_retained'] ?? null );
		if ( 'clean' === $variant ) {
			$macos_inventory[ $type ] = $inventory;
		} else {
			$assert( $macos_inventory[ $type ] === $inventory, 'macOS metadata does not change the pages or files imported from ' . $type );
		}
	}
}
// Declared capture reports use their intake budget all the way through public import.
$report_root = $test_root . '/report-capture';
mkdir( $report_root . '/website', 0777, true );
file_put_contents( $report_root . '/website/index.html', '<main><h1>Report capture</h1></main>' );
file_put_contents( $report_root . '/interaction-states.json', '{"states":[],"padding":"' . str_repeat( 'x', 11 * 1024 * 1024 ) . '"}' );
file_put_contents( $report_root . '/capture-receipt.json', wp_json_encode( array(
	'schema' => 'blocks-engine-capture/capture-receipt/v1',
	'websiteRoot' => 'website',
	'reports' => array( 'interaction-states.json' ),
) ) );
$report_request_path = $test_root . '/report-request.json';
file_put_contents( $report_request_path, wp_json_encode( array(
	'operation' => 'apply',
	'slug' => 'report-budget-regression',
	'source' => array( 'type' => 'files', 'ref' => 'request-bundle:report-capture' ),
) ) );
$flags          = array( 'request' => $report_request_path );
$report_request = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$report_result = $drive_apply( $report_request );
$assert( ! empty( $report_result['success'] ) && empty( $report_result['continuation'] ), 'declared 11 MiB interaction-states.json must import through the public request-bundle path: ' . wp_json_encode( $report_result ) );
echo "PASS: declared 11 MiB interaction-states.json imports\n";
// The asset-record reader must use the same declared-report budget.
$asset_root = $test_root . '/asset-capture';
wp_mkdir_p( $asset_root . '/website' );
copy( $report_root . '/website/index.html', $asset_root . '/website/index.html' );
$asset_fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/image-asset-capture/artifact.json' ), true );
$asset_receipt = json_decode( $asset_fixture['files'][3]['content'], true );
$asset_record = $asset_receipt['assets'][0];
$asset_path = preg_replace( '#^website/#', '', $asset_record['path'] );
foreach ( $asset_fixture['files'] as $asset_file ) {
	if ( $asset_file['path'] === 'website/' . $asset_path || $asset_file['path'] === $asset_path ) {
		wp_mkdir_p( dirname( $asset_root . '/website/' . $asset_path ) );
		file_put_contents( $asset_root . '/website/' . $asset_path, base64_decode( $asset_file['content_base64'] ) );
	}
}
file_put_contents( $asset_root . '/capture-receipt.json', wp_json_encode( array(
	'schema' => 'blocks-engine-capture/capture-receipt/v1',
	'websiteRoot' => 'website',
	'reports' => array( 'capture-receipt.json' ),
	'assets' => array( $asset_record ),
	'padding' => str_repeat( 'x', 11 * 1024 * 1024 ),
) ) );
$asset_request_path = $test_root . '/asset-report-request.json';
file_put_contents( $asset_request_path, wp_json_encode( array(
	'operation' => 'apply',
	'slug' => 'asset-report-budget-regression',
	'source' => array( 'type' => 'files', 'ref' => 'request-bundle:asset-capture' ),
) ) );
$flags         = array( 'request' => $asset_request_path );
$asset_request = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_array( $asset_request ), 'asset receipt request must resolve: ' . wp_json_encode( $asset_request ) );
$asset_result = $drive_apply( $asset_request );
$assert( ! empty( $asset_result['success'] ) && empty( $asset_result['continuation'] ), 'declared 11 MiB capture-receipt.json with a valid asset record must import: ' . wp_json_encode( $asset_result ) );
echo "PASS: declared 11 MiB capture-receipt.json with an asset record imports\n";
// Report read failures retain the underlying code and bounded-reference evidence.
foreach ( array( 'capture-receipt.json', 'image-assets.json' ) as $report_path ) {
	foreach ( array( 33 * 1024 * 1024, null ) as $report_bytes ) {
		$unreadable = Static_Site_Importer_Image_Assets::extract( array( 'files' => array( array(
			'path' => $report_path,
			'payload_reference' => array( 'schema' => 'blocks-engine/payload-reference/v1', 'id' => 'report', 'sha256' => str_repeat( 'a', 64 ), 'bytes' => $report_bytes ),
		) ) ) );
		$expected_code = null === $report_bytes ? 'static_site_importer_payload_reference_invalid' : 'static_site_importer_payload_file_too_large';
		$assert( is_wp_error( $unreadable ) && $expected_code === $unreadable->get_error_code(), 'report read failure must retain its error code' );
		$assert( array( 'path' => $report_path, 'bytes' => $report_bytes, 'max_bytes' => 32 * 1024 * 1024 ) === $unreadable->get_error_data(), 'report read failure must retain path, size and report budget' );
	}
}
// Keep the exact bytes and remove only the receipt declaration.
file_put_contents( $report_root . '/capture-receipt.json', wp_json_encode( array(
	'schema' => 'blocks-engine-capture/capture-receipt/v1',
	'websiteRoot' => 'website',
	'reports' => array(),
) ) );
copy( $report_root . '/interaction-states.json', $report_root . '/website/interaction-states.json' );
$flags             = array( 'request' => $report_request_path );
$undeclared_result = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_wp_error( $undeclared_result ) && 'static_site_importer_cli_request_bundle_file_too_large' === $undeclared_result->get_error_code(), 'undeclared textual payload of the same size must still be refused: ' . wp_json_encode( $undeclared_result ) );
echo "PASS: undeclared 11 MiB textual payload is refused\n";
$GLOBALS['ssi_direct_mutations'] = 0;
$GLOBALS['ssi_direct_compiled_results'] = array();

$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'][] = static fn ( array $policy ): array => array_merge(
	$policy,
	array(
		'compile_in_process_pages' => 1,
	)
);
$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_checkpoint_read'][] = static function ( string $kind ): void {
	$GLOBALS['ssi_direct_checkpoint_reads'][ $kind ] = (int) ( $GLOBALS['ssi_direct_checkpoint_reads'][ $kind ] ?? 0 ) + 1;
};
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'][] = static fn ( array $policy ): array => array_merge( $policy, array( 'freeze_continuation_bytes' => 1 ) );
$frozen = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$assert( ! empty( $frozen['success'] ) && ! empty( $frozen['continuation'] ) && 'artifact_frozen' === ( $frozen['continuation_reason'] ?? '' ) && 0 === ( $frozen['artifact_run']['progress']['prepared_count'] ?? -1 ), 'large direct artifacts must yield after durable freezing so source request memory can unwind before compilation' );
array_pop( $GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] );
// A fresh-runtime host (the CLI policy) yields once the shared plan is durable: page
// preparation starts in a new runtime instead of on top of the source artifact and
// the plan shared preparation returned.
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'][] = 'static_site_importer_cli_direct_artifact_run_policy';
$original_argv_zero = $_SERVER['argv'][0] ?? null;
unset( $_SERVER['argv'][0] );
$shared_prepared = Static_Site_Importer_Canonical_Import_Service::import( $resume( (string) $frozen['import_id'], 'plan' ) );
if ( null !== $original_argv_zero ) {
	$_SERVER['argv'][0] = $original_argv_zero;
}
array_pop( $GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] );
$shared_prepared_cache = ( new ReflectionProperty( Static_Site_Importer_Direct_Artifact_Import::class, 'checkpoint_read_cache' ) )->getValue();
$assert( ! empty( $shared_prepared['success'] ) && 'shared_prepared' === ( $shared_prepared['continuation_reason'] ?? '' ) && 'preparing_pages' === ( $shared_prepared['artifact_run']['phase'] ?? '' ) && 0 === ( $shared_prepared['artifact_run']['progress']['prepared_count'] ?? -1 ) && array() === $shared_prepared_cache && 0 === $GLOBALS['ssi_direct_mutations'], 'a fresh-runtime host must yield once the shared plan is durable, before preparing pages and without retaining the artifact or shared plan' );
$frozen_resumed = Static_Site_Importer_Canonical_Import_Service::import( $resume( (string) $frozen['import_id'], 'plan' ) );
$assert( ! empty( $frozen_resumed['success'] ) && ! empty( $frozen_resumed['continuation'] ) && 3 === ( $frozen_resumed['artifact_run']['progress']['prepared_count'] ?? 0 ) && 1 === ( $frozen_resumed['artifact_run']['progress']['receipt_count'] ?? 0 ), 'source-free resume must hydrate the immutable artifact once, prepare every page in one pass, and compile only its bounded receipt batch' );
$frozen_terminal = $frozen_resumed;
for ( $attempt = 0; $attempt < 10 && ! empty( $frozen_terminal['continuation'] ); ++$attempt ) {
	$frozen_terminal = Static_Site_Importer_Canonical_Import_Service::import( $resume( (string) $frozen['import_id'], 'plan' ) );
}
$assert( ! empty( $frozen_terminal['success'] ) && empty( $frozen_terminal['continuation'] ), 'the frozen plan run must drive to its terminal receipt so identical later plan requests own fresh runs: ' . wp_json_encode( $frozen_terminal['error'] ?? array() ) );

$first = Static_Site_Importer_Canonical_Import_Service::import( $input() );
$assert( ! empty( $first['success'] ) && ! empty( $first['continuation'] ) && 'pages_remaining' === ( $first['continuation_reason'] ?? '' ) && 3 === ( $first['artifact_run']['progress']['prepared_count'] ?? 0 ) && 1 === ( $first['artifact_run']['progress']['receipt_count'] ?? -1 ) && 'continuing' === ( $first['import_report_summary']['status'] ?? '' ), 'the first invocation must durably prepare all page plans in one partition, compile one bounded receipt batch, and explicitly continue' );
$import_id = (string) $first['import_id'];
$frozen_workspace = new Static_Site_Importer_Artifact_Run_Workspace( $test_root . '/static-site-importer/direct-artifact-imports', 'direct-' . $import_id );
$frozen_artifact  = json_decode( (string) $frozen_workspace->read_raw( 'artifact.json' ), true );
$assert( 'https://source.example.test/' === ( $frozen_artifact['payload']['artifact']['provenance']['source_url'] ?? '' ), 'direct artifact intake must project its explicit source metadata URL into the immutable compiler artifact' );
$mismatch = $resume( $import_id );
$mismatch['slug'] = 'different-frozen-contract';
$mismatch = Static_Site_Importer_Canonical_Import_Service::import( $mismatch );
$assert( 'static_site_importer_direct_artifact_run_mismatch' === ( $mismatch['error']['code'] ?? '' ) && 0 === $GLOBALS['ssi_direct_mutations'], 'resume must reject normalized argument mismatches before compile or mutation' );
$locked_workspace = new Static_Site_Importer_Artifact_Run_Workspace( $test_root . '/static-site-importer/direct-artifact-imports', 'direct-' . $import_id );
$execution_lock = $locked_workspace->acquire_lock( 'execution.lock' );
$assert( is_resource( $execution_lock ), 'the fixture must own the serialized execution lock' );
$busy = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
$assert( ! empty( $busy['continuation'] ) && 'run_in_progress' === ( $busy['continuation_reason'] ?? '' ) && 0 === $GLOBALS['ssi_direct_mutations'], 'a concurrent resume must yield without mutating run state or WordPress' );
$locked_workspace->release_lock( $execution_lock );
$GLOBALS['ssi_direct_checkpoint_reads'] = array();
$second = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
$assert( ! empty( $second['continuation'] ) && 3 === ( $second['artifact_run']['progress']['prepared_count'] ?? 0 ) && 2 === ( $second['artifact_run']['progress']['receipt_count'] ?? -1 ), 'resume must reuse every durable page plan and compile only the next receipt batch' );
$assert( 0 === ( $GLOBALS['ssi_direct_checkpoint_reads']['artifact'] ?? 0 ) && 1 === ( $GLOBALS['ssi_direct_checkpoint_reads']['shared'] ?? 0 ) && 1 === ( $GLOBALS['ssi_direct_checkpoint_reads']['page_plan'] ?? 0 ), 'a compile-only resume must skip the source artifact and decode each consumed checkpoint once' );
// A fresh-runtime host (the CLI policy) yields once composition is durable: the
// composing runtime never reads that checkpoint back on top of composition's
// working set, and the read cache no longer pins the receipts and page plans.
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'][] = 'static_site_importer_cli_direct_artifact_run_policy';
$GLOBALS['ssi_direct_checkpoint_reads'] = array();
$original_argv_zero = $_SERVER['argv'][0] ?? null;
unset( $_SERVER['argv'][0] );
// Use deterministic compose timings alongside the real receipt timing observations.
$compose_step_timings = array(
	array( 'step' => 'reduce_pages', 'ms' => 12.5, 'calls' => 3 ),
	array( 'step' => 'build_plan', 'ms' => 2.25, 'calls' => 1 ),
);
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = static function ( object $compiler ) use ( $compose_step_timings ): object {
	return new class( $compiler, $compose_step_timings ) {
		public function __construct( private object $compiler, private array $timings ) {}
		public function __call( string $method, array $args ) { return $this->compiler->$method( ...$args ); }
		public function compose( array $shared, array $receipts, ?object $payload_reader = null, ?callable $on_progress = null ) {
			$result = $this->compiler->compose( $shared, $receipts, $payload_reader, $on_progress );
			return new class( $result, $this->timings ) {
				public array $metrics;
				public function __construct( private object $result, array $timings ) {
					$this->metrics = array_merge( $result->metrics, array( 'step_timings' => $timings ) );
				}
				public function toCompactWordPressSitePlanView(): array { return $this->result->toCompactWordPressSitePlanView(); }
			};
		}
	};
};
$compose_progress = array();
$observe_compose  = static function ( array $event ) use ( &$compose_progress, $frozen_workspace ): void {
	if ( 'compose' === ( $event['artifact_run']['phase'] ?? '' ) && null === $frozen_workspace->read_raw( 'composed-result.json' ) ) {
		$progress           = Static_Site_Importer_Import_Command::progress( $event, 1, microtime( true ), 'heartbeat' );
		$compose_progress[] = array( $progress['stage'] ?? null, $progress['completed_units'], $progress['total_units'] );
	}
};
add_action( 'static_site_importer_direct_artifact_progress', $observe_compose );
$composed = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
remove_action( 'static_site_importer_direct_artifact_progress', $observe_compose );
$assert( array( 'compose', 0, 1 ) === ( $compose_progress[0] ?? null ) && in_array( array( 'compose_pages', 3, 3 ), $compose_progress, true ), 'compose must publish its start and Blocks Engine stage progress before the composed checkpoint exists' );
array_pop( $GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'] );
$timed_run = json_decode( (string) $frozen_workspace->read_raw( 'run.json' ), true );
$expected_compile_timings = array();
foreach ( $timed_run['payload']['page_ids'] as $page_id ) {
	$receipt_file = $timed_run['payload']['refs']['receipts'][ $page_id ]['file'];
	$receipt_raw = (string) $frozen_workspace->read_raw( $receipt_file );
	$assert( ! preg_match( '/"(step_timings|compile_duration_ms|page_compile_ms|page_compile_cpu_ms|peak_memory_bytes)"/', $receipt_raw ), 'receipt checkpoints and identities must exclude compile observations' );
	$observations = json_decode( (string) $frozen_workspace->read_raw( $receipt_file . '.timings' ), true );
	foreach ( $observations['step_timings'] ?? $observations as $timing ) {
		$name = $timing['step'];
		$expected_compile_timings[ $name ] ??= array( 'step' => $name, 'ms' => 0, 'calls' => 0 );
		$expected_compile_timings[ $name ]['ms'] += $timing['ms'];
		$expected_compile_timings[ $name ]['calls'] += $timing['calls'];
	}
}
$assert( ! empty( $expected_compile_timings ) && array_values( $expected_compile_timings ) === ( $timed_run['payload']['step_timings']['compile'] ?? null ) && $compose_step_timings === ( $timed_run['payload']['step_timings']['compose'] ?? null ), 'run.json must retain ordered compile totals from each adopted page once across resumes alongside compose timings' );
$timed_checkpoint = json_decode( (string) $frozen_workspace->read_raw( 'composed-result.json' ), true );
$assert( ! str_contains( (string) wp_json_encode( $timed_checkpoint ), 'step_timings' ), 'compose step timings must never enter the published checkpoint or its digest' );
$run_hash = new ReflectionMethod( Static_Site_Importer_Direct_Artifact_Import::class, 'hash' );
$untimed_run = $timed_run['payload'];
unset( $untimed_run['step_timings'], $untimed_run['page_compile_ms'], $untimed_run['page_compile_cpu_ms'], $untimed_run['compose_cpu_ms'], $untimed_run['peak_memory_bytes'] );
$assert( $timed_run['payload_sha256'] === $run_hash->invoke( null, $untimed_run ), 'run checksum must exclude observational step timings' );
if ( null !== $original_argv_zero ) {
	$_SERVER['argv'][0] = $original_argv_zero;
}
array_pop( $GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] );
$composed_cache = array_keys( ( new ReflectionProperty( Static_Site_Importer_Direct_Artifact_Import::class, 'checkpoint_read_cache' ) )->getValue() );
$assert( 'composed' === ( $composed['continuation_reason'] ?? '' ) && 'composed' === ( $composed['artifact_run']['phase'] ?? '' ) && 3 === ( $composed['artifact_run']['progress']['receipt_count'] ?? 0 ) && 0 === ( $GLOBALS['ssi_direct_checkpoint_reads']['composed'] ?? 0 ) && array() === $composed_cache && 0 === $GLOBALS['ssi_direct_mutations'], 'a fresh-runtime host must yield once composition is durable, without reading it back or retaining receipts, page plans or the shared plan' );
$GLOBALS['ssi_direct_checkpoint_reads'] = array();
$composed_read_clock = 0.0;
$slow_composed_read = static function ( string $kind ) use ( &$composed_read_clock ): void {
	if ( 'composed' === $kind ) {
		$composed_read_clock += 11.0;
	}
};
$composed_read_policy = static function ( array $policy ) use ( &$composed_read_clock ): array {
	$policy['max_invocation_seconds'] = 10.0;
	$policy['clock'] = static function () use ( &$composed_read_clock ): float { return $composed_read_clock; };
	return $policy;
};
add_action( 'static_site_importer_direct_artifact_checkpoint_read', $slow_composed_read );
add_filter( 'static_site_importer_direct_artifact_run_policy', $composed_read_policy );
$third = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
remove_action( 'static_site_importer_direct_artifact_checkpoint_read', $slow_composed_read );
remove_filter( 'static_site_importer_direct_artifact_run_policy', $composed_read_policy );
$assert( 11.0 === $composed_read_clock && 'dependencies_prepared' === ( $third['continuation_reason'] ?? '' ), 'a retained composed checkpoint read exceeding the invocation budget must still proceed to lifecycle preparation, not yield deadline_exhausted' );
$assert( 1 === ( $GLOBALS['ssi_direct_checkpoint_reads']['composed'] ?? 0 ) && 0 === ( $GLOBALS['ssi_direct_checkpoint_reads']['shared'] ?? 0 ) && 0 === ( $GLOBALS['ssi_direct_checkpoint_reads']['page_plan'] ?? 0 ) && 0 === ( $GLOBALS['ssi_direct_checkpoint_reads']['receipt'] ?? 0 ), 'a run whose composition is durable must read only the composed checkpoint, never the shared plan, page plans or receipts it replaced' );
$third_work = $third['artifact_run']['work'] ?? array();
$assert( 'dependencies_prepared' === ( $third['continuation_reason'] ?? '' ) && 0 === ( $third_work['materialization_claims'] ?? -1 ) && 0 === $GLOBALS['ssi_direct_mutations'], 'ordinary apply must prepare dependencies before reserving its only materialization attempt' );
$terminal_request = $resume( $import_id );
$terminal_request['runtime_lifecycle_phase'] = 'resume';
$terminal_request['runtime_lifecycle_request_id'] = (string) ( $third['result']['fresh_runtime']['request_id'] ?? '' );
$terminal_request['runtime_lifecycle_checkpoint'] = (string) ( $third['result']['runtime_lifecycle_checkpoint'] ?? '' );
$terminal = Static_Site_Importer_Canonical_Import_Service::import( $terminal_request );
$work = $terminal['artifact_run']['work'] ?? array();
$terminal_work = $terminal['artifact_run']['terminal_result_work'] ?? array();
$assert( ! empty( $terminal['success'] ) && empty( $terminal['continuation'] ) && 1 === $GLOBALS['ssi_direct_mutations'], 'resumed apply must perform exactly one importer mutation' );
$assert( 'completed' === ( $terminal['result']['materialization_receipt_summary']['status'] ?? '' ), 'terminal direct artifact response preserves completed materialization status' );
$assert( 'failed' === ( $terminal['result']['import_report_summary']['status'] ?? '' ) && false === ( $terminal['result']['import_report_summary']['quality_pass'] ?? true ) && true === ( $terminal['result']['import_report_summary']['fail_import'] ?? false ), 'terminal direct artifact response reports failed quality status' );
$assert( 'failed' === ( $terminal['result']['import_validation_result']['status'] ?? '' ) && 2 === ( $terminal['result']['import_validation_result']['counts']['fallback_blocks'] ?? null ), 'terminal direct artifact response retains failed validation evidence' );
$assert( false === ( $terminal['fixture_diagnostics']['success'] ?? true ) && 2 === ( $terminal['fixture_diagnostics']['quality_counts']['fallback_count'] ?? null ), 'terminal direct artifact response retains nonzero fallback diagnostics without claiming quality acceptance' );
$assert( array( 1, 1, 1 ) === ( $work['page_compile_counts'] ?? null ) && 3 === count( $terminal['artifact_run']['receipt_identities'] ?? array() ) && 3 === ( $work['pages_compiled'] ?? 0 ), 'durable counters and receipt evidence must prove every page compiled exactly once' );
$assert( 1 === ( $work['page_prepare_passes'] ?? 0 ) && 3 === ( $work['page_plans_prepared'] ?? 0 ), 'durable counters must prove every page plan was prepared by one whole-artifact partition' );
$assert( 1 === ( $work['content_policy_applications'] ?? 0 ) && 1 === ( $work['client_script_policy_applications'] ?? 0 ), 'content and client script policy must each run once before the artifact is frozen' );
$assert( 1 === ( $work['materialization_claims'] ?? 0 ) && 1 === ( $work['materializations'] ?? 0 ) && true === ( $GLOBALS['ssi_direct_last_args']['_static_site_importer_precompiled_source'] ?? false ), 'apply must claim once and use the precompiled source handoff' );
$assert( 0 === ( $terminal_work['html_document_transform_count'] ?? -1 ) && 0 === ( $terminal_work['normalization_count'] ?? -1 ), 'terminal composition must perform zero HTML transforms and normalization' );
$assert( ! str_contains( (string) json_encode( $terminal['artifact_run'] ), $test_root ) && ! str_contains( (string) json_encode( array_diff_key( $terminal['artifact_run'], array( 'page_compile_ms' => true, 'page_compile_cpu_ms' => true ) ) ), 'website/index.html' ), 'public run evidence must remain bounded and path-free' );
$assert( null === $frozen_workspace->read_raw( 'composed-result.json' ) && is_string( $frozen_workspace->read_raw( 'artifact.json' ) ) && is_string( $frozen_workspace->read_raw( 'shared-plan.json' ) ) && is_string( $frozen_workspace->read_raw( 'final-response.json' ) ), 'a quality-failed completed run retains composition inputs and its terminal response' );
$completed_run = json_decode( (string) $frozen_workspace->read_raw( 'run.json' ), true );
$completed_timings = $completed_run['payload']['step_timings'] ?? array();
$materialize_steps = $completed_timings['materialize'] ?? array();
unset( $completed_timings['materialize'] );
$assert( ! isset( $timed_run['payload']['step_timings']['materialize'] ) && array( 'materialize.source_handoff' => 1, 'materialize.pages' => 2, 'materialize.navigation' => 1, 'materialize.result_checkpoint' => 1 ) === array_column( $materialize_steps, 'calls', 'step' ), 'run.json must record each materialize step once with its call count' );
$materialize_ms = 1000 * ( $completed_run['payload']['timings']['materialize_seconds'] ?? 0 );
$step_ms        = array_sum( array_column( $materialize_steps, 'ms' ) );
$assert( min( array_column( $materialize_steps, 'ms' ) ) >= 0 && $step_ms >= 2 && $step_ms <= $materialize_ms + 1 && $step_ms > 0.9 * $materialize_ms, 'materialize step totals must account for materialize_seconds without double-counting' );
$assert( $timed_run['payload']['step_timings'] === $completed_timings, 'compile and compose step timings must survive resume and terminal checkpoint pruning' );
$page_ms = $completed_run['payload']['page_compile_ms'] ?? array();
$peaks = $completed_run['payload']['peak_memory_bytes'] ?? array();
$assert( 3 === count( $page_ms ) && ! array_diff( $timed_run['payload']['page_ids'], array_keys( $page_ms ) ) && min( $page_ms ) > 0 && max( $page_ms ) < 60000 && $page_ms === $timed_run['payload']['page_compile_ms'], 'run must retain plausible wall times for every compiled page across resume and pruning' );
$assert( 7 === count( $peaks ) && ! array_diff( array( 'freeze', 'prepare_shared', 'prepare_pages', 'compile_pages', 'compose', 'materialize', 'max' ), array_keys( $peaks ) ) && min( $peaks ) >= 1048576 && $peaks['max'] === max( array_diff_key( $peaks, array( 'max' => true ) ) ), 'run must record plausible per-phase and overall memory peaks' );
$assert( $page_ms === (array) ( $terminal['artifact_run']['page_compile_ms'] ?? array() ) && $peaks === (array) ( $terminal['artifact_run']['peak_memory_bytes'] ?? array() ), 'terminal receipt must expose run observations' );
if ( function_exists( 'getrusage' ) ) {
	$page_cpu = $completed_run['payload']['page_compile_cpu_ms'] ?? array();
	$compose_cpu = $completed_run['payload']['compose_cpu_ms'] ?? null;
	$compose_steps = $completed_run['payload']['step_timings']['compose_progress'] ?? array();
	$assert( count( $page_ms ) === count( $page_cpu ) && ! array_diff_key( $page_ms, $page_cpu ) && array_sum( $page_cpu ) > 0 && $compose_cpu > 0, 'run must retain CPU time for page compiles and composition' );
	$assert( $page_cpu === ( $terminal['artifact_run']['page_compile_cpu_ms'] ?? null ) && $compose_cpu === ( $terminal['artifact_run']['compose_cpu_ms'] ?? null ) && $compose_steps === ( $terminal['artifact_run']['step_timings']['compose_progress'] ?? null ), 'terminal receipt must expose CPU observations' );
	$assert( abs( $compose_cpu - array_sum( array_column( $compose_steps, 'cpu_ms' ) ) ) < 0.001, 'compose progress stages must account for compose CPU without double-counting' );
}
$replayed = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
$assert( $terminal['artifact_run'] === $replayed['artifact_run'] && ! preg_match( '/"(step_timings|page_compile_ms|page_compile_cpu_ms|compose_cpu_ms|peak_memory_bytes)"/', (string) $frozen_workspace->read_raw( 'final-response.json' ) ), 'terminal replay must restore observations without storing them in the checkpoint' );
$assert( ( $replayed['artifact_run']['receipt_identities'] ?? null ) === ( $terminal['artifact_run']['receipt_identities'] ?? array() ) && 1 === $GLOBALS['ssi_direct_mutations'], 'a pruned completed run still replays its terminal response without mutation' );
$composed_plan = $GLOBALS['ssi_direct_compiled_results'][0]['wordpress_site_plan'] ?? array();
$form_declarations = array_values( array_filter( $composed_plan['runtime_declarations'] ?? array(), static fn( $declaration ): bool => is_array( $declaration ) && 'entity_collection' === ( $declaration['kind'] ?? '' ) && 'forms' === ( $declaration['type'] ?? '' ) ) );
$form_dependencies = array_values( array_filter( $composed_plan['runtime_declarations'] ?? array(), static fn( $declaration ): bool => is_array( $declaration ) && 'dependency' === ( $declaration['kind'] ?? '' ) && 'form' === ( $declaration['capability'] ?? '' ) ) );
$assert( 2 === ( $composed_plan['quality']['metrics']['fallback_count'] ?? -1 ) && 2 === count( $form_declarations[0]['payload']['entities'] ?? array() ), 'real terminal composition must retain both route-level provider-materializable form entities' );
$assert( array() === array_filter( $form_declarations[0]['payload']['entities'] ?? array(), static fn( $entity ): bool => ! is_array( $entity ) || empty( $entity['bindings'] ) ), 'real terminal composition must retain an exact provider binding for each form entity' );
$assert( in_array( 'entity_collection:forms', $form_dependencies[0]['required_for'] ?? array(), true ), 'compact page receipts must compose the form provider admission relationship' );

$replay = Static_Site_Importer_Canonical_Import_Service::import( $resume( $import_id ) );
$assert( $terminal === $replay && 1 === $GLOBALS['ssi_direct_mutations'], 'terminal replay must return the durable response without compile or mutation' );

$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array();
// One-page shards send any multi-page CLI batch to process workers, and here
// argv[0] is this smoke script, so each worker would re-run the whole smoke.
// Keep this run in-process; the fake WP-CLI worker below covers process fanout.
$original_argv_zero = $_SERVER['argv'][0] ?? null;
unset( $_SERVER['argv'][0] );
$clean_receipt = Static_Site_Importer_Import_Command::run_host( $input(), 'static_site_importer_cli_import' );
if ( null !== $original_argv_zero ) {
	$_SERVER['argv'][0] = $original_argv_zero;
}
$clean = $clean_receipt['response'] ?? array();
// The fixture import fails its quality gate, so the CLI receipt carries the
// single failed verdict over the same evidence the ability returned.
$assert( 'completed' === ( $clean_receipt['status'] ?? '' ) && ! isset( $clean['error'] ) && true === ( $clean['success'] ?? null ), 'materialized apply completes without a quality rejection' );
$canonical = static function ( array $response ): array {
	unset( $response['import_id'], $response['artifact_run'], $response['success'], $response['error'] );
	return $response;
};
$clean_work = $clean['artifact_run']['work'] ?? array();
$assert( empty( $clean['continuation'] ) && 3 === ( $clean_work['pages_compiled'] ?? 0 ), 'the CLI import must compile every page of a multi-page artifact' );
$assert( empty( $GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] ) && 2 === $GLOBALS['ssi_direct_mutations'] && $canonical( $terminal ) === $canonical( $clean ), 'the CLI policy must remain scoped while clean and resumed canonical apply outputs match' );
$canonical_compiled = static function ( array $result ) use ( &$canonical_compiled ): array {
	unset( $result['metrics'], $result['work'] );
	foreach ( $result as $key => &$value ) {
		if ( is_array( $value ) ) {
			$value = $canonical_compiled( $value );
		} elseif ( is_string( $key ) && str_ends_with( $key, '_duration_ms' ) ) {
			unset( $result[ $key ] );
		}
	}
	unset( $value );
	return $result;
};
$assert( $canonical_compiled( $GLOBALS['ssi_direct_compiled_results'][0] ) === $canonical_compiled( $GLOBALS['ssi_direct_compiled_results'][1] ), 'clean and resumed composition must produce identical canonical plans, companion payloads, pages, writes, diagnostics, and reconciliation identities' );

$original_argv_zero = $_SERVER['argv'][0] ?? null;
unset( $_SERVER['argv'][0] );
$no_worker_receipt = Static_Site_Importer_Import_Command::run_host( $input(), 'static_site_importer_cli_import' );
if ( null === $original_argv_zero ) {
	unset( $_SERVER['argv'][0] );
} else {
	$_SERVER['argv'][0] = $original_argv_zero;
}
$no_worker = $no_worker_receipt['response'] ?? array();
$no_worker_work = $no_worker['artifact_run']['work'] ?? array();
$assert( empty( $no_worker['continuation'] ) && 3 === ( $no_worker_work['compile_batches'] ?? 0 ) && array( 1, 1, 1 ) === ( $no_worker_work['page_compile_counts'] ?? null ), 'the canonical CLI path without a process worker must checkpoint each in-process page unit' );
$assert( $canonical( $terminal ) === $canonical( $no_worker ), 'in-process CLI fallback must preserve terminal response identity' );

$baseline_plan = $drive_apply( $input( 'plan' ) );
$slow_clock    = 0.0;
$slow_compose  = false;
$slow_compiler = static function ( object $compiler ) use ( &$slow_clock, &$slow_compose ): object {
	return new class( $compiler, $slow_clock, $slow_compose ) {
		private $elapsed;

		public function __construct( private object $compiler, &$elapsed, private bool $slow_compose ) {
			$this->elapsed =& $elapsed;
		}

		public function compilePreparedPages( array $shared, array $plans, ?object $payload_reader = null ) {
			$this->elapsed += 11.0 * count( $plans );
			$receipts = $this->compiler->compilePreparedPages( $shared, $plans, $payload_reader );
			foreach ( $receipts as &$receipt ) {
				$receipt['work']['compile_duration_ms'] = 11000.0;
			}
			return $receipts;
		}

		public function compose( array $shared, array $receipts, ...$arguments ) {
			$result = $this->compiler->compose( $shared, $receipts, ...$arguments );
			if ( $this->slow_compose ) {
				// Deadline omissions have synthetic receipts but no compiled document.
				$this->elapsed += 11.0 * count( $result->toCompactWordPressSitePlanView()['wordpress_site_plan']['pages'] );
			}
			return $result;
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	};
};
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = $slow_compiler;

$slow_policy = static function ( ?float $import_deadline ) use ( &$slow_clock ): array {
	return array(
		static function ( array $policy ) use ( &$slow_clock, $import_deadline ): array {
			return array_merge(
				$policy,
				array(
					'compile_in_process_pages' => 1,
					'max_invocation_seconds'   => 10.0,
					'import_deadline_seconds'  => $import_deadline,
					'clock'                    => static function () use ( &$slow_clock ): float { return $slow_clock; },
				)
			);
		},
	);
};
$drive_slow = static function ( array $first ) use ( $resume ): array {
	$terminal = $first;
	$request  = $resume( (string) $first['import_id'], 'plan' );
	for ( $attempt = 0; $attempt < 10 && ! empty( $terminal['continuation'] ); ++$attempt ) {
		$terminal = Static_Site_Importer_Canonical_Import_Service::import( $request );
	}
	return $terminal;
};

// The invocation budget only bounds one step: a host that relaunches
// continuations compiles every page, whichever phase overran the budget.
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = $slow_policy( null );
$step_first = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$assert( 'deadline_exhausted' === ( $step_first['continuation_reason'] ?? '' ) && 1 === ( $step_first['artifact_run']['progress']['receipt_count'] ?? 0 ), 'a slow compiler checkpoints one bounded unit near the invocation deadline and continues' );
$step_terminal = $drive_slow( $step_first );
$assert( ! empty( $step_terminal['success'] ) && array() === Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $step_terminal['plan']['diagnostics'] ?? array() ) && $canonical_compiled( $baseline_plan['plan'] ) === $canonical_compiled( $step_terminal['plan'] ), 'continuations past the invocation budget compile every page and the same plan' );
$slow_clock = 0.0;
$slow_prepare = static function ( string $phase ) use ( &$slow_clock ): void {
	if ( 'prepare_pages' === $phase ) {
		$slow_clock += 11.0;
	}
};
$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'][] = $slow_prepare;
$prepare_overrun = $drive_slow( Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) ) );
array_pop( $GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'] );
$assert( ! empty( $prepare_overrun['success'] ) && array() === Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $prepare_overrun['plan']['diagnostics'] ?? array() ), 'page preparation that overruns the invocation budget continues into compilation' );

// Request deadlines survive opaque continuations and fresh-runtime request files.
unset( $_SERVER['argv'][0] ); // Exercise the slow in-process compiler, not receipt workers.
foreach ( array( 'absent', 'retain', 60, '60', null, 0, -1, 'nope', false, array(), '', '1e999' ) as $deadline ) {
	$slow_clock = 0.0;
	$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = $slow_policy( null );
	$request = $input( 'plan' );
	$retain  = 'retain' === $deadline;
	$deadline = $retain ? 'absent' : $deadline;
	if ( $retain ) {
		$request['retain_replay'] = true;
	}
	if ( 'absent' !== $deadline ) {
		$request['import_deadline_seconds'] = $deadline;
	}
	$path = static_site_importer_cli_write_step_request( $request );
	$flags   = array( 'request' => $path );
	$request = Static_Site_Importer_Import_Command::prepare_request(
		Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
		$flags
	);
	unlink( $path );
	if ( 'absent' !== $deadline && ( ! is_numeric( $deadline ) || ! is_finite( (float) $deadline ) || $deadline <= 0 ) ) {
		$assert( is_wp_error( $request ) && 'static_site_importer_invalid_import_deadline' === $request->get_error_code(), 'CLI rejects invalid request deadline: ' . wp_json_encode( $deadline ) );
		continue;
	}
	$steps = 0;
	do {
		$result = static_site_importer_cli_import( $request );
		if ( empty( $result['continuation'] ) ) {
			break;
		}
		$request = Static_Site_Importer_Import_Command::next_input( $request, $result );
		$path = static_site_importer_cli_write_step_request( $request );
		$flags   = array( 'request' => $path );
		$request = Static_Site_Importer_Import_Command::prepare_request(
			Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
			$flags
		);
		unlink( $path );
	} while ( ++$steps < 10 );
	$omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $result['plan']['diagnostics'] ?? array() );
	$assert( ! empty( $result['success'] ) && empty( $result['continuation'] ) && $steps > 0, 'CLI slow compiler completes across request-file continuations' );
	$assert( ( 'absent' === $deadline ? 3 : 2 ) === count( $result['plan']['pages'] ?? array() ), 'CLI request deadline retains compiled pages: ' . wp_json_encode( $deadline ) );
	$assert( ( 'absent' === $deadline ? 0 : 1 ) === count( $omitted ) && ( 'absent' === $deadline || array( 'deadline' ) === array_column( $omitted, 'reason_code' ) ), 'CLI request deadline reports remaining pages as deadline omissions' );
	if ( 'absent' === $deadline ) {
		$replay_workspace = new Static_Site_Importer_Artifact_Run_Workspace( $test_root . '/static-site-importer/direct-artifact-imports', 'direct-' . $result['import_id'] );
		$replay_kept      = array_map( static fn( string $file ): bool => null !== $replay_workspace->read_raw( $file ), array( 'artifact.json', 'shared-plan.json' ) );
		$assert( empty( $result['fixture_diagnostics'] ) || false !== $result['fixture_diagnostics']['success'], 'the CLI no-deadline run is a clean completed run' );
		$assert( ( $retain ? array( true, true ) : array( false, false ) ) === $replay_kept && ( ! $retain || is_array( Static_Site_Importer_Direct_Artifact_Import::recompose( (string) $result['import_id'] ) ) ), $retain ? 'retain_replay keeps the compose replay boundary on a clean completed run and recompose replays it' : 'a clean completed run without retain_replay prunes its compose replay boundary' );
	}
}

if ( null !== $original_argv_zero ) {
	$_SERVER['argv'][0] = $original_argv_zero;
}

// The host's import deadline ends the import with the pages it compiled.
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = $slow_policy( 10.0 );
$deadline_cases = array(
	'during entrypoint compile' => 0.0,
	'before compile starts'     => 11.0,
);
foreach ( $deadline_cases as $expires => $prepare_time ) {
	$slow_clock = 0.0;
	$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'][] = static function ( string $phase ) use ( &$slow_clock, $prepare_time ): void {
		if ( 'prepare_pages' === $phase ) {
			$slow_clock = $prepare_time;
		}
	};
	$slow_first = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
	array_pop( $GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'] );
	$skipped       = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $slow_first['plan']['diagnostics'] ?? array() );
	$skipped_paths = array_column( $skipped, 'source_path' );
	sort( $skipped_paths );
	$assert( ! empty( $slow_first['success'] ) && empty( $slow_first['continuation'] ) && array( 'website/index.html' ) === array_column( $slow_first['plan']['pages'] ?? array(), 'source_path' ) && 1 === ( $slow_first['artifact_run']['progress']['receipt_count'] ?? 0 ), 'deadline ' . $expires . ': compiles exactly the entrypoint and finishes' );
	$assert( array( 'website/about.html', 'website/contact.html' ) === $skipped_paths && array( 'deadline', 'deadline' ) === array_column( $skipped, 'reason_code' ), 'deadline ' . $expires . ': the plan names both skipped pages with the deadline reason' );
}
$slow_first_receipt = $slow_first['artifact_run']['receipt_identities'][0] ?? '';
$slow_terminal = $drive_slow( $slow_first );
$assert( ! empty( $slow_terminal['success'] ) && empty( $slow_terminal['continuation'] ) && in_array( $slow_first_receipt, $slow_terminal['artifact_run']['receipt_identities'] ?? array(), true ), 'deadline completion preserves its compiled receipt' );
foreach ( array( 'product-handoff-contract', 'import-report', 'source-findings', 'diagnostic-contract', 'artifact-diagnostics-adapter', 'report-diagnostics', 'asset-reporter', 'document-metadata-reporter', 'block-document-reporter', 'receipt-projection' ) as $report_class ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-' . $report_class . '.php';
}
$deadline_receipt = array(
	'plan' => $slow_terminal['plan'],
	'theme' => array( 'slug' => 'deadline', 'dir' => $test_root . '/deadline' ),
	'completed' => array( 'files' => array() ),
	'existing_matches' => array( 'pages' => array() ),
	'extensions' => array(),
);
$deadline_projection = Static_Site_Importer_Receipt_Projection::compose( $deadline_receipt, array(), array(), array(), array(), 'deadline-run', array(), array() );
Static_Site_Importer_Report_Diagnostics::finalize_report( $deadline_projection['report'], array() );
$deadline_report = $deadline_projection['report']->to_array();
$deadline_rows = array_values( array_filter( $deadline_report['diagnostics'] ?? array(), static fn ( array $row ): bool => 'page_compile_omitted' === ( $row['code'] ?? '' ) ) );
$assert( 2 === count( $deadline_rows ) && array( 'deadline' ) === array_values( array_unique( array_column( $deadline_rows, 'reason_code' ) ) ), 'the import report loss ledger retains deadline omissions' );
foreach ( $deadline_rows as $row ) {
	$assert( ! empty( $row['location'] ) && 'accepted_reported_loss' === ( $row['acceptability'] ?? '' ), 'each deadline loss names its route and is nonfatal' );
}
$mutations_before_deadline = $GLOBALS['ssi_direct_mutations'];
$slow_clock = 0.0;
$slow_apply = $drive_apply( $input() );
$assert( ! empty( $slow_apply['success'] ) && empty( $slow_apply['continuation'] ) && 1 === ( $slow_apply['artifact_run']['work']['materializations'] ?? 0 ), 'deadline imports materialize their compiled pages exactly once' );

// The public apply path must budget for atomic compose, not just page compilation.
$slow_clock   = 0.0;
$slow_compose = true;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = $slow_policy( 60.0 );
$partial_site = $drive_apply( $input() );
$applied = end( $GLOBALS['ssi_direct_compiled_results'] );
$pages   = array_column( $applied['wordpress_site_plan']['pages'] ?? array(), 'source_path' );
$omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $applied['wordpress_site_plan']['diagnostics'] ?? array() );
$assert( ! empty( $partial_site['success'] ) && 2 === count( $pages ) && in_array( 'website/index.html', $pages, true ) && 1 === ( $partial_site['artifact_run']['work']['materializations'] ?? 0 ), 'slow compose: apply materializes a partial site with the entrypoint' );
$assert( array( 'deadline' ) === array_column( $omitted, 'reason_code' ), 'slow compose: the skipped page has a deadline omission' );
$assert( 44.0 === $slow_clock, 'slow compose: apply finishes at 44 seconds, before the 60-second import deadline' );
// Three pages need 33 s to compile and a 28.5 s compose reserve at 11 s/page.
// With 2 s/page for the host, that equals the 67.5 s deadline and page three
// no longer fits. Without the host cost, compilation still fits all three.
unset( $_SERVER['argv'][0] ); // Keep compilation on the fake clock.
foreach ( array( 0, 2 ) as $finish_cost ) {
	$slow_clock                                 = 0.0;
	$reserve_request                            = $input( 'plan' );
	$reserve_request['import_deadline_seconds'] = 67.5;
	if ( 0 < $finish_cost ) {
		$reserve_request['import_finish_seconds_per_page'] = $finish_cost;
	}
	$reserve_result = static_site_importer_cli_import( $reserve_request );
	for ( $attempt = 0; $attempt < 10 && ! empty( $reserve_result['continuation'] ); ++$attempt ) {
		$reserve_request = Static_Site_Importer_Import_Command::next_input( $reserve_request, $reserve_result );
		$reserve_result  = static_site_importer_cli_import( $reserve_request );
	}
	$reserve_omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $reserve_result['plan']['diagnostics'] ?? array() );
	$assert( ! empty( $reserve_result['success'] ) && empty( $reserve_result['continuation'] ) && ( 0 === $finish_cost ? 3 : 2 ) === count( $reserve_result['plan']['pages'] ?? array() ), 'host finish cost ' . $finish_cost . ': compiled pages fit the combined reserve' );
	$assert( ( 0 === $finish_cost ? array() : array( 'deadline' ) ) === array_column( $reserve_omitted, 'reason_code' ), 'host finish cost ' . $finish_cost . ': the report lists pages that no longer fit' );
}
if ( null !== $original_argv_zero ) {
	$_SERVER['argv'][0] = $original_argv_zero;
}
remove_filter( 'static_site_importer_direct_artifact_compiler', $slow_compiler );
$GLOBALS['ssi_direct_mutations'] = $mutations_before_deadline;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array();

// Use real worker receipts with an injected wall clock. In the smaller run,
// the first full queue hits its cutoff with two pages still waiting to start.
foreach ( array( array( 200, 0.0 ), array( 20, 0.0 ), array( 20, 1.0 ) ) as list( $page_count, $finish_cost ) ) {
	$clock        = 0.0;
	$budget       = 200 === $page_count ? 420.0 : 44.0;
	$worker_calls = array();
	$unstarted    = array();
	$request      = $input( 'plan' );
	for ( $page = 3; $page < $page_count; ++$page ) {
		$request['source']['files'][] = array(
			'path'    => 'website/page-' . $page . '.html',
			'content' => '<main><h1>Page ' . $page . '</h1><p>Content.</p></main>',
		);
	}
	$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
		static function ( array $policy ) use ( &$clock, $budget, $page_count, $finish_cost, &$worker_calls, &$unstarted, $assert ): array {
			$policy['import_deadline_seconds']        = $budget;
			$policy['import_finish_seconds_per_page'] = $finish_cost;
			$policy['max_invocation_seconds']         = $budget;
			$policy['compile_batches_per_invocation'] = 1000;
			$policy['compile_workers']                = 2;
			$policy['compile_shard_pages']            = 1;
			$policy['clock']                          = static function () use ( &$clock ): float { return $clock; };
			$policy['compile_fanout']                 = static function ( string $import_id, array $shards, ?int $workers, array $bounds ) use ( &$clock, $budget, $page_count, $finish_cost, &$worker_calls, &$unstarted, $assert ) {
				$worker_calls[] = array_merge( ...$shards );
				if ( 0.0 < $finish_cost && 1 < count( $worker_calls ) ) {
					$planned = count( array_merge( ...$worker_calls ) );
					$assert( $budget - 12.0 - ( 1.0 + $finish_cost ) * $planned === $bounds['deadline'], 'deadline fanout: worker cutoff reserves compose and host time for receipts plus the entire batch' );
				}
				$stalled = array();
				foreach ( $shards as $index => $ids ) {
					if ( 0.0 === $finish_cost && 20 === $page_count && 3 === count( $worker_calls ) && count( $shards ) - 2 === $index ) {
						$clock = $bounds['deadline'];
					}
					if ( $clock >= $bounds['deadline'] && ! in_array( $bounds['entry_id'], $ids, true ) ) {
						$stalled[] = array( 'page_ids' => $ids, 'not_started' => true );
						$unstarted = array_merge( $unstarted, $ids );
						continue;
					}
					$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $ids );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$clock += 200 === $page_count ? ( 1 === count( $worker_calls ) ? 20.0 : 0.7 ) : 0.5;
				}
				return array( 'stalled_workers' => $stalled );
			};
			return $policy;
		},
	);
	$result = $drive_apply( $request );
	$pages  = array_column( $result['plan']['pages'] ?? array(), 'source_path' );
	$assert( ! empty( $result['success'] ) && array( 'website/index.html' ) === $worker_calls[0] && in_array( 'website/index.html', $pages, true ), 'deadline fanout: entrypoint is built first on its own' );
	if ( 200 === $page_count ) {
		$assert( 4 === count( $worker_calls[1] ?? array() ), 'deadline fanout: sample two waves before sizing the full queue' );
		$assert( 200 === count( $pages ) && $clock + 12 + 0.5 * count( $pages ) < $budget, 'deadline fanout: a slow entrypoint does not prevent all 200 light pages from fitting' );
	} elseif ( 0.0 < $finish_cost ) {
		// 12 s fixed + 2.5 s/page (compile, compose and host) leaves room for 12 pages.
		$omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $result['plan']['diagnostics'] ?? array() );
		$assert( 12 === count( $pages ) && array_fill( 0, 8, 'deadline' ) === array_column( $omitted, 'reason_code' ), 'deadline fanout: the additional host reserve reduces the queue and reports omitted pages' );
	} else {
		$assert( 2 === count( $unstarted ) && array( $unstarted[0] ) === ( $worker_calls[3] ?? array() ) && 19 === count( $pages ) && in_array( $unstarted[0], $pages, true ), 'deadline fanout: an unstarted page is retried when the refreshed plan fits it' );
		$omitted = Static_Site_Importer_Diagnostic_Loss_Classes::omitted_pages( $result['plan']['diagnostics'] ?? array() );
		$assert( array( $unstarted[1] ) === array_column( $omitted, 'source_path' ) && array( 'deadline' ) === array_column( $omitted, 'reason_code' ), 'deadline fanout: only the page that no longer fits is omitted' );
	}
}

// Simulate two workers finishing together: each receipt records 11 s, while
// the invocation clock advances only 11 s per wave of up to two workers.
add_filter( 'static_site_importer_direct_artifact_compiler', $slow_compiler );
$clock          = 0.0;
$parallel_calls = array();
$request        = $input( 'plan' );
for ( $page = 3; $page < 10; ++$page ) {
	$request['source']['files'][] = array(
		'path'    => 'website/parallel-' . $page . '.html',
		'content' => '<main><h1>Parallel page ' . $page . '</h1></main>',
	);
}
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static function ( array $policy ) use ( &$clock, &$parallel_calls ): array {
		$policy['import_deadline_seconds']        = 140.0;
		$policy['max_invocation_seconds']         = 140.0;
		$policy['compile_workers']                = 2;
		$policy['compile_shard_pages']            = 1;
		$policy['compile_batches_per_invocation'] = 1000;
		$policy['clock']                          = static function () use ( &$clock ): float { return $clock; };
		$policy['compile_fanout']                 = static function ( string $import_id, array $shards, ?int $workers, array $bounds ) use ( &$clock, &$parallel_calls ) {
			$parallel_calls[] = array( count( $shards ), $bounds['deadline'] );
			foreach ( array_chunk( $shards, $workers ) as $wave ) {
				foreach ( $wave as $ids ) {
					$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $ids );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				$clock += 11.0;
			}
			return true;
		};
		return $policy;
	},
);
$parallel_result = $drive_apply( $request );
remove_filter( 'static_site_importer_direct_artifact_compiler', $slow_compiler );
// After the sample, the batch rate is 33/5 = 6.6 s/page. All ten pages
// fit at that rate, with a compose reserve of 12 + 10 * (0.5 * 11) = 67 s.
$assert( array( array( 1, 140.0 ), array( 4, 100.5 ), array( 5, 73.0 ) ) === $parallel_calls, 'parallel deadline fanout: size the queue with wall time but reserve compose using average worker time' );
$assert( ! empty( $parallel_result['success'] ) && 10 === count( $parallel_result['plan']['pages'] ?? array() ), 'parallel deadline fanout: all pages fit within the worker cutoff' );

$successful_fanout_shards = array();
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static function ( array $policy ) use ( &$successful_fanout_shards ): array {
		$policy['compile_memory']      = array( 'available_bytes' => 2800000000, 'budget_bytes' => 1024000000, 'reserve_bytes' => 300000000 );
		$policy['compile_workers']     = 2;
		$policy['compile_shard_pages'] = 2;
		$policy['compile_fanout']      = static function ( string $import_id, array $shards ) use ( &$successful_fanout_shards ) {
			$successful_fanout_shards[] = array_map( 'count', $shards );
			foreach ( $shards as $page_ids ) {
				$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			return true;
		};
		return $policy;
	}
);
$fanout_succeeded = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$successful_fanout_work = $fanout_succeeded['artifact_run']['work'] ?? array();
$assert( array( 'compile_workers' => 2, 'compile_cpus' => null, 'compile_memory' => array( 'available_bytes' => 2800000000, 'budget_bytes' => 1024000000, 'reserve_bytes' => 300000000 ) ) === ( $successful_fanout_work['compile_policy'] ?? null ), 'run evidence must retain the filtered worker count and memory sizing inputs' );
$assert( ! empty( $fanout_succeeded['success'] ) && empty( $fanout_succeeded['continuation'] ) && array( 2, 1 ) === ( $successful_fanout_shards[0] ?? null ) && 2 === ( $successful_fanout_work['compile_batches'] ?? 0 ) && array( 1, 1, 1 ) === ( $successful_fanout_work['page_compile_counts'] ?? null ), 'successful bounded fan-out must adopt every immutable worker receipt before the coordinator composes the result' );
if ( function_exists( 'getrusage' ) ) {
	$assert( 3 === count( $fanout_succeeded['artifact_run']['page_compile_cpu_ms'] ?? array() ), 'fan-out must adopt a CPU sample for every page, including pages sharing a worker shard' );
}

$fanout_shards = array();
$GLOBALS['ssi_direct_worker_compile_calls'] = 0;
$GLOBALS['ssi_direct_fail_second_worker_page'] = true;
$interrupt_worker = static function ( object $compiler ): object {
	return new class( $compiler ) {
		public function __construct( private object $compiler ) {}

		public function compilePreparedPages( array $shared, array $plans, ?object $payload_reader = null ) {
			++$GLOBALS['ssi_direct_worker_compile_calls'];
			if ( ! empty( $GLOBALS['ssi_direct_fail_second_worker_page'] ) && 2 === $GLOBALS['ssi_direct_worker_compile_calls'] ) {
				$GLOBALS['ssi_direct_fail_second_worker_page'] = false;
				throw new RuntimeException( 'Injected interruption within one worker shard.' );
			}
			return $this->compiler->compilePreparedPages( $shared, $plans, $payload_reader );
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	};
};
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = $interrupt_worker;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static function ( array $policy ) use ( &$fanout_shards ): array {
		$policy['compile_workers']     = 2;
		$policy['compile_shard_pages'] = 2;
		$policy['compile_fanout']      = static function ( string $import_id, array $shards ) use ( &$fanout_shards ) {
			$fanout_shards[] = array_map( 'count', $shards );
			foreach ( $shards as $page_ids ) {
				$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $page_ids );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			return true;
		};
		return $policy;
	}
);
$fanout_failed = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$fanout_failure_data = $fanout_failed['error']['data'] ?? array();
$interrupted_receipts = glob( $test_root . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . ( $fanout_failure_data['import_id'] ?? '' ) . '/receipts/*.json' );
$assert( 'static_site_importer_direct_artifact_worker_failed' === ( $fanout_failed['error']['code'] ?? '' ) && array( 2, 1 ) === ( $fanout_shards[0] ?? null ) && 1 === count( is_array( $interrupted_receipts ) ? $interrupted_receipts : array() ) && 0 === ( $fanout_failure_data['artifact_run']['progress']['receipt_count'] ?? -1 ), 'an interruption within one worker shard must leave run state coordinator-owned after publishing each completed page receipt' );
$fanout_recovered = Static_Site_Importer_Canonical_Import_Service::import( $resume( (string) ( $fanout_failure_data['import_id'] ?? '' ), 'plan' ) );
$fanout_work = $fanout_recovered['artifact_run']['work'] ?? array();
$assert( ! empty( $fanout_recovered['success'] ) && empty( $fanout_recovered['continuation'] ) && array( 1, 1, 1 ) === ( $fanout_work['page_compile_counts'] ?? null ) && 3 === ( $fanout_work['pages_compiled'] ?? 0 ), 'resume must adopt the page published before an interrupted shard and compile every page exactly once' );
$fanout_run_path = $test_root . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . $fanout_failure_data['import_id'] . '/run.json';
$fanout_run = json_decode( (string) file_get_contents( $fanout_run_path ), true );
$fanout_timings = $fanout_run['payload']['step_timings']['compile'] ?? array();
$assert( array_column( array_values( $expected_compile_timings ), 'step' ) === array_column( $fanout_timings, 'step' ) && array_column( array_values( $expected_compile_timings ), 'calls' ) === array_column( $fanout_timings, 'calls' ), 'worker receipt adoption and interrupted-shard resume must report each page timing once in first-seen order' );
$assert( 3 === count( $fanout_run['payload']['page_compile_ms'] ?? array() ) && min( $fanout_run['payload']['page_compile_ms'] ) > 0, 'fanout run must retain the wall time of every adopted page, including interrupted shards' );
remove_filter( 'static_site_importer_direct_artifact_compiler', $interrupt_worker );

$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array( static fn ( array $policy ): array => array_merge( $policy, array( 'compile_in_process_pages' => 1 ) ) );
$lifecycle_preparations_before = $GLOBALS['ssi_direct_lifecycle_preparations'];
$lifecycle_input = $input();
$lifecycle_prepared = Static_Site_Importer_Canonical_Import_Service::import( $lifecycle_input );
$lifecycle_id = (string) ( $lifecycle_prepared['import_id'] ?? '' );
$assert( ! isset( $lifecycle_input['runtime_lifecycle_phase'], $lifecycle_input['runtime_lifecycle_request_id'], $lifecycle_input['runtime_lifecycle_checkpoint'] ) && 'pages_remaining' === ( $lifecycle_prepared['continuation_reason'] ?? '' ) && $lifecycle_preparations_before === $GLOBALS['ssi_direct_lifecycle_preparations'], 'an ordinary bounded apply must continue compilation before runtime dependency preparation' );
$lifecycle_retry = $resume( $lifecycle_id );
for ( $attempt = 0; $attempt < 10 && 'dependencies_prepared' !== ( $lifecycle_prepared['continuation_reason'] ?? '' ); ++$attempt ) {
	$lifecycle_prepared = Static_Site_Importer_Canonical_Import_Service::import( $lifecycle_retry );
}
$prepared_work = $lifecycle_prepared['artifact_run']['work'] ?? array();
$assert( ! empty( $lifecycle_prepared['success'] ) && ! empty( $lifecycle_prepared['continuation'] ) && 'dependencies_prepared' === ( $lifecycle_prepared['continuation_reason'] ?? '' ) && '0123456789abcdef0123456789abcdef' === ( $lifecycle_prepared['result']['runtime_lifecycle_checkpoint'] ?? '' ) && $lifecycle_preparations_before + 1 === $GLOBALS['ssi_direct_lifecycle_preparations'] && 0 === ( $prepared_work['materialization_claims'] ?? -1 ), 'ordinary direct apply must durably prepare dependencies before the one-shot materialization claim' );
$assert( $lifecycle_prepared === Static_Site_Importer_Canonical_Import_Service::import( $lifecycle_retry ) && $lifecycle_preparations_before + 1 === $GLOBALS['ssi_direct_lifecycle_preparations'], 'a resume without the lifecycle checkpoint must replay the durable dependency preparation response without mutation' );
$lifecycle_resume = $lifecycle_retry;
$lifecycle_resume['runtime_lifecycle_phase'] = 'resume';
$lifecycle_resume['runtime_lifecycle_request_id'] = '00000000-0000-4000-8000-000000000827';
$lifecycle_resume['runtime_lifecycle_checkpoint'] = 'ffffffffffffffffffffffffffffffff';
$lifecycle_mismatch = Static_Site_Importer_Canonical_Import_Service::import( $lifecycle_resume );
$assert( 'static_site_importer_direct_artifact_lifecycle_resume_mismatch' === ( $lifecycle_mismatch['error']['code'] ?? '' ) && 3 === $GLOBALS['ssi_direct_mutations'], 'invalid lifecycle transport must fail before consuming the final materialization claim' );
$lifecycle_resume['runtime_lifecycle_checkpoint'] = '0123456789abcdef0123456789abcdef';
$lifecycle_terminal = Static_Site_Importer_Canonical_Import_Service::import( $lifecycle_resume );
$assert( ! empty( $lifecycle_terminal['success'] ) && empty( $lifecycle_terminal['continuation'] ) && 'resume' === ( $GLOBALS['ssi_direct_last_args']['runtime_lifecycle_phase'] ?? '' ) && '0123456789abcdef0123456789abcdef' === ( $GLOBALS['ssi_direct_last_args']['runtime_lifecycle_checkpoint'] ?? '' ), 'the lifecycle checkpoint must resume the compiled direct artifact through exactly one terminal materialization' );
$lifecycle_work = $lifecycle_terminal['artifact_run']['work'] ?? array();
$assert( 1 === ( $lifecycle_work['lifecycle_preparation_claims'] ?? 0 ) && 1 === ( $lifecycle_work['lifecycle_preparations'] ?? 0 ) && 1 === ( $lifecycle_work['materialization_claims'] ?? 0 ) && 1 === ( $lifecycle_work['materializations'] ?? 0 ), 'direct lifecycle evidence must distinguish one dependency preparation from one final materialization' );

// Larger than the compiler's own per-file default, so the run only reaches
// prepare_shared if the staged ZIP declared the contract its intake verified.
$binary = str_repeat( "\x00\xffZIP", 1441792 );
$binary_ref = array(
	'schema' => 'blocks-engine/payload-reference/v1',
	'id'     => 'zip-entry:assets%2Fphoto.png',
	'sha256' => hash( 'sha256', $binary ),
	'bytes'  => strlen( $binary ),
);
$zip_path = $test_root . '/website.zip';
$zip = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE );
foreach ( $files as $file ) {
	$entry = preg_replace( '#^website/#', '', $file['path'] );
	$zip->addFromString( $entry, $file['content'] );
	$zip->setCompressionName( $entry, ZipArchive::CM_STORE );
}
$zip->addFromString( 'assets/photo.png', $binary );
$zip->setCompressionName( 'assets/photo.png', ZipArchive::CM_STORE );
$zip->close();
$zip_source = array( 'name' => 'website.zip', 'staged_path' => $zip_path );
$zip_files = static_site_importer_staged_archive_files( $zip_source, true );
$GLOBALS['ssi_direct_filters']['static_site_importer_resolve_source_reference'][] = static function ( $resolved, string $reference, string $type ) use ( $zip_source ) {
	return 'durable-zip' === $reference && 'zip' === $type ? array(
		'source' => array( 'zip' => $zip_source ),
		'provenance' => array( 'owner' => 'server' ),
	) : $resolved;
};
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array( static fn ( array $policy ): array => array_merge( $policy, array( 'compile_in_process_pages' => 1 ) ) );
$zip_first = Static_Site_Importer_Canonical_Import_Service::import(
	array(
		'operation' => 'plan',
		'source'    => array( 'type' => 'zip', 'ref' => 'durable-zip' ),
	)
);
$zip_id = (string) ( $zip_first['import_id'] ?? '' );
$assert( 'A payload reference exceeds the compiler per-file byte limit.' !== ( $zip_first['error']['message'] ?? '' ), 'a staged ZIP payload the intake verified must not be rejected by the compiler per-file default' );
$assert( ! empty( $zip_first['continuation'] ) && 1 === ( $zip_first['artifact_run']['work']['payloads_retained'] ?? 0 ), 'resolver-owned multi-page ZIP planning must enter the durable phase machine and retain each referenced payload once' );
$zip_workspace = new Static_Site_Importer_Artifact_Run_Workspace( $test_root . '/static-site-importer/direct-artifact-imports', 'direct-' . $zip_id );
$assert( $binary === $zip_workspace->read_raw( 'payloads/' . hash( 'sha256', $binary_ref['id'] ) . '.bin' ), 'the direct run must own verified payload bytes without changing their canonical reference id' );
$zip_artifact = static_site_importer_source_runtime(
	array(
		'files'    => $zip_files,
		'metadata' => array( 'compiler_limits' => static_site_importer_staged_archive_compiler_limits() ),
	)
)['artifact'];
$zip_reader = static_site_importer_staged_archive_payload_reader( $zip_source );
// Both uninterrupted and resumed compilation receive the consumer-owned namespaces.
$zip_identity                     = Static_Site_Importer_Site_Identity::resolve( array( 'artifact' => $zip_artifact, 'payload_reader' => $zip_reader ) );
$zip_artifact['block_namespace'] = $zip_identity['block_namespace'];
$zip_artifact['class_namespace'] = $zip_identity['slug'];
$zip_compiler = new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
$zip_shared = $zip_compiler->prepareShared( $zip_artifact, $zip_reader );
$zip_pages = $zip_compiler->preparePages( $zip_artifact, $zip_shared, $zip_reader );
$zip_receipts = $zip_compiler->compilePreparedPages( $zip_shared, array_values( $zip_pages ), $zip_reader );
$zip_uninterrupted_plan = $zip_compiler->compose( $zip_shared, array_values( $zip_receipts ) )->toArray()['source_reports']['wordpress_site_plan'];
unlink( $zip_path );
$GLOBALS['ssi_direct_compose_payload_reader'] = null;
$GLOBALS['ssi_direct_compose_reused_compile_reader'] = false;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = static function ( object $compiler ): object {
	return new class( $compiler ) {
		private ?object $compile_reader = null;

		public function __construct( private object $compiler ) {}

		public function compilePreparedPages( array $shared, array $plans, ?object $payload_reader = null ) {
			$this->compile_reader = $payload_reader;
			return $this->compiler->compilePreparedPages( $shared, $plans, $payload_reader );
		}

		public function compose( array $shared, array $receipts, ?object $payload_reader = null, ?callable $on_progress = null ) {
			$GLOBALS['ssi_direct_compose_payload_reader'] = $payload_reader;
			$GLOBALS['ssi_direct_compose_reused_compile_reader'] = null !== $payload_reader && $payload_reader === $this->compile_reader;
			return $this->compiler->compose( $shared, $receipts, $payload_reader, $on_progress );
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	};
};
$zip_terminal = $zip_first;
for ( $attempt = 0; $attempt < 10 && ! empty( $zip_terminal['continuation'] ); ++$attempt ) {
	$zip_terminal = Static_Site_Importer_Canonical_Import_Service::import(
		array(
			'operation' => 'plan',
			'source'    => array( 'type' => 'zip', 'import_id' => $zip_id ),
		)
	);
}
$assert( ! empty( $zip_terminal['success'] ) && empty( $zip_terminal['continuation'] ) && 'blocks-engine/wordpress-site-plan/v3' === ( $zip_terminal['plan']['schema'] ?? '' ), 'ZIP continuation must finish from retained payloads without reacquiring the resolver-owned archive' );
$assert( true === $GLOBALS['ssi_direct_compose_reused_compile_reader'] && $binary === $GLOBALS['ssi_direct_compose_payload_reader']->read( $binary_ref ), 'terminal ZIP composition must receive the exact retained payload reader used by the final compile batch' );
$assert( str_contains( (string) wp_json_encode( $zip_terminal['plan'] ), $binary_ref['id'] ) && ! str_contains( (string) wp_json_encode( $zip_terminal['plan'] ), base64_encode( $binary ) ), 'durable ZIP planning must preserve compact canonical payload references instead of inlining binary bytes' );
$first_difference = static function ( $left, $right, string $path = '$' ) use ( &$first_difference ): string {
	if ( gettype( $left ) !== gettype( $right ) ) {
		return $path . ':type';
	}
	if ( ! is_array( $left ) ) {
		return $left === $right ? '' : $path . ':' . (string) wp_json_encode( array( $left, $right ) );
	}
	if ( array_keys( $left ) !== array_keys( $right ) ) {
		return $path . ':keys:' . (string) wp_json_encode( array( array_keys( $left ), array_keys( $right ) ) );
	}
	foreach ( $left as $key => $value ) {
		$difference = $first_difference( $value, $right[ $key ], $path . '.' . $key );
		if ( '' !== $difference ) {
			return $difference;
		}
	}
	return '';
};
$zip_uninterrupted_canonical = $canonical_compiled( $zip_uninterrupted_plan );
$zip_resumed_canonical = $canonical_compiled( $zip_terminal['plan'] );
$assert( \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::planIdentity( $zip_uninterrupted_canonical ) === \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan::planIdentity( $zip_resumed_canonical ), 'resumed ZIP planning must preserve the canonical plan identity outside transport-only view compaction: ' . $first_difference( $zip_uninterrupted_canonical, $zip_resumed_canonical ) );
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array( static fn ( array $policy ): array => array_merge( $policy, array( 'compile_in_process_pages' => 4 ) ) );
$owned_report_destination = (string) ( $GLOBALS['ssi_direct_last_args']['failed_plan_report_destination'] ?? '' );
$assert( str_contains( $owned_report_destination, '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' ) && str_ends_with( $owned_report_destination, '/failed-plan/import-report.json' ) && is_dir( dirname( $owned_report_destination ) ), 'direct Ability runs reserve an importer-owned failed-plan report destination inside the retained workspace' );

$fail_materialization = true;
$multi_page_batch = $drive_apply( $input() );
if ( function_exists( 'getrusage' ) ) {
	$assert( 3 === count( $multi_page_batch['artifact_run']['page_compile_cpu_ms'] ?? array() ), 'every page in a multi-page in-process batch must have its own CPU sample' );
}

$mutations_before_interruption = $GLOBALS['ssi_direct_mutations'];
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_checkpoint_publish'][] = static function ( $allowed, string $kind ) use ( &$fail_materialization ) {
	if ( $fail_materialization && 'materialization' === $kind ) {
		$fail_materialization = false;
		return new WP_Error( 'injected_materialization_publication_failure', 'Injected post-mutation checkpoint failure.' );
	}
	return $allowed;
};
$interrupted = $drive_apply( $input() );
$interrupted_data = $interrupted['error']['data'] ?? array();
$assert( 'injected_materialization_publication_failure' === ( $interrupted['error']['code'] ?? '' ) && $mutations_before_interruption + 1 === $GLOBALS['ssi_direct_mutations'], 'post-mutation checkpoint failure must return structured interruption evidence' );
$interrupted_id = (string) ( $interrupted_data['import_id'] ?? '' );
$ambiguous_request = $GLOBALS['ssi_direct_last_drive_request'];
$ambiguous_request['source'] = array( 'type' => 'files', 'import_id' => $interrupted_id );
$ambiguous = Static_Site_Importer_Canonical_Import_Service::import( $ambiguous_request );
$assert( 'static_site_importer_direct_artifact_materialization_ambiguous' === ( $ambiguous['error']['code'] ?? '' ) && $mutations_before_interruption + 1 === $GLOBALS['ssi_direct_mutations'], 'resume across the mutation receipt boundary must fail closed instead of repeating WordPress mutation' );
$kept = array_values( array_diff( (array) scandir( $test_root . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-' . $interrupted_id ), array( '.', '..' ) ) );
$assert( array() === array_diff( $kept, array( 'workspace.json', 'run.json', 'final-response.json', 'execution.lock', 'materialization-claim', 'failed-plan', 'artifact.json', 'artifact-files', 'shared-plan.json', 'shared-files', 'page-plans', 'receipts', 'payloads' ) ) && in_array( 'materialization-claim', $kept, true ), 'a terminal materialization failure keeps evidence and composition inputs: ' . implode( ',', $kept ) );

$fail_run_after_receipt = true;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_checkpoint_publish'][] = static function ( $allowed, string $kind, string $relative, array $evidence ) use ( &$fail_run_after_receipt ) {
	if ( $fail_run_after_receipt && 'run' === $kind && 1 === ( $evidence['progress']['receipt_count'] ?? 0 ) ) {
		$fail_run_after_receipt = false;
		return new WP_Error( 'injected_run_publication_failure', 'Injected run checkpoint failure after immutable receipt publication.' );
	}
	return $allowed;
};
$run_failed = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$run_failure_data = $run_failed['error']['data'] ?? array();
$assert( 'injected_run_publication_failure' === ( $run_failed['error']['code'] ?? '' ) && preg_match( '/^[a-f0-9]{64}$/', (string) ( $run_failure_data['import_id'] ?? '' ) ), 'run checkpoint failures after immutable work publication must retain a structured resumable import id' );
$run_recovered = Static_Site_Importer_Canonical_Import_Service::import( $resume( (string) $run_failure_data['import_id'], 'plan' ) );
$assert( ! empty( $run_recovered['success'] ) && array( 1, 1, 1 ) === ( $run_recovered['artifact_run']['work']['page_compile_counts'] ?? null ), 'resume must adopt the immutable receipt and never recompile completed page work' );
$identity_source = $input( 'plan' )['source'];
$identity_source['metadata']['compiler_limits'] = Static_Site_Importer_Compiler_Limits::resolve();
$source_artifact = static_site_importer_source_runtime( $identity_source )['artifact'];
$source_artifact['provenance'] = array( 'source_url' => 'https://source.example.test/' );
$assert( hash( 'sha256', (string) wp_json_encode( $source_artifact ) ) === ( $run_recovered['source']['identity'] ?? '' ), 'staged planning must preserve the canonical normalized source identity from before script policy transforms' );

$fail_receipt = true;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_checkpoint_publish'][] = static function ( $allowed, string $kind ) use ( &$fail_receipt ) {
	if ( $fail_receipt && 'receipt' === $kind ) {
		$fail_receipt = false;
		return new WP_Error( 'injected_receipt_publication_failure', 'Injected receipt checkpoint failure.' );
	}
	return $allowed;
};
$failed = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$failure_data = $failed['error']['data'] ?? array();
$assert( 'injected_receipt_publication_failure' === ( $failed['error']['code'] ?? '' ) && 0 === ( $failure_data['artifact_run']['progress']['receipt_count'] ?? -1 ) && 0 === ( $failure_data['artifact_run']['work']['compositions'] ?? -1 ), 'receipt publication failure must fail closed before receipt progress or composition' );
$failed_id = (string) ( $failure_data['import_id'] ?? '' );
$recovered = Static_Site_Importer_Canonical_Import_Service::import( $resume( $failed_id, 'plan' ) );
$assert( ! empty( $recovered['success'] ) && empty( $recovered['continuation'] ), 'a structured checkpoint publication failure must remain resumable' );

$throw_compose = true;
$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'][] = static function ( string $phase ) use ( &$throw_compose ): void {
	if ( $throw_compose && 'compose' === $phase ) {
		$throw_compose = false;
		throw new RuntimeException( 'Injected compose exception.' );
	}
};
$thrown = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$thrown_data = $thrown['error']['data'] ?? array();
$last_failure = $thrown_data['artifact_run']['failures'][0] ?? array();
$assert( 'static_site_importer_direct_artifact_phase_failed' === ( $thrown['error']['code'] ?? '' ) && 'compose' === ( $last_failure['phase'] ?? '' ) && 'RuntimeException' === ( $last_failure['exception_class'] ?? '' ) && ! empty( $last_failure['artifact_identity'] ), 'thrown exceptions must persist structured phase, class, and artifact evidence' );
$thrown_id = (string) ( $thrown_data['import_id'] ?? '' );
$recovered_throw = Static_Site_Importer_Canonical_Import_Service::import( $resume( $thrown_id, 'plan' ) );
$assert( ! empty( $recovered_throw['success'] ) && empty( $recovered_throw['continuation'] ), 'a thrown phase failure must resume from durable receipts without recompiling pages' );

$fail_compose = true;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = static function ( object $compiler ) use ( &$fail_compose ): object {
	return new class( $compiler, $fail_compose ) {
		public function __construct( private object $compiler, private bool &$fail ) {}

		public function compose( array $shared, array $receipts, ?object $payload_reader = null, ?callable $on_progress = null ) {
			$result = $this->compiler->compose( $shared, $receipts, $payload_reader, $on_progress );
			if ( ! $this->fail ) {
				return $result;
			}
			$this->fail = false;
			// Mirror Blocks Engine's failed composition: no canonical plan, only plan diagnostics.
			$reports                                    = $result->sourceReports;
			unset( $reports['wordpress_site_plan'] );
			$reports['wordpress_site_plan_diagnostics'] = array(
				array(
					'code'             => 'wordpress_site_plan_invalid_declaration',
					'message'          => 'WordPress site plan contains unresolved local browser reference ./luna.zip (staged at /Users/alice/private-site/website/luna.zip).',
					'source_path'      => 'website/interactive/index.html',
					'declaration_kind' => 'browser_reference',
					'reason'           => 'unresolved_local_browser_reference',
					'fields'           => array( 'attribute' => 'href', 'context' => 'page', 'value' => './luna.zip', 'resolved' => '/Users/alice/private-site/website/luna.zip' ),
					'severity'         => 'error',
				),
			);
			return new \Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult( 'failed', $result->components, $result->blockTypes, $reports, $result->blocks, $result->serializedBlocks, $result->documents, $result->assets, $result->diagnostics, $result->fallbacks, $result->provenance, $result->coverage, $result->context, $result->metrics );
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	};
};
$compose_failed      = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$compose_failed_json = (string) wp_json_encode( $compose_failed );
$compose_diagnostic  = $compose_failed['diagnostics'][0] ?? array();
$compose_evidence    = $compose_failed['error']['data']['artifact_run']['failures'][0]['diagnostics'][0] ?? array();
$assert( 'static_site_importer_direct_artifact_phase_failed' === ( $compose_failed['error']['code'] ?? '' ) && 'compose' === ( $compose_failed['error']['data']['artifact_run']['failures'][0]['phase'] ?? '' ), 'a failed composition must keep the stable phase failure code and phase' );
$assert( 'Materialization failed for website/interactive/index.html: WordPress site plan contains unresolved local browser reference ./luna.zip (staged at [path]).' === ( $compose_failed['error']['message'] ?? '' ), 'a failed composition must surface the plan diagnostic reason and source path in the CLI-facing message: ' . ( $compose_failed['error']['message'] ?? '' ) );
$assert( 'unresolved_local_browser_reference' === ( $compose_diagnostic['reason'] ?? '' ) && 'website/interactive/index.html' === ( $compose_diagnostic['source_path'] ?? '' ) && array( 'attribute' => 'href', 'context' => 'page', 'value' => './luna.zip', 'resolved' => '[path]' ) === ( $compose_diagnostic['fields'] ?? null ), 'a failed composition must carry the plan diagnostic reason, source path, and fields into the receipt' );
$assert( 'unresolved_local_browser_reference' === ( $compose_evidence['reason'] ?? '' ) && 'website/interactive/index.html' === ( $compose_evidence['source_path'] ?? '' ), 'a failed composition must persist the plan diagnostic in the run failure evidence' );
$assert( ! str_contains( $compose_failed_json, 'invalid canonical plan' ) && ! str_contains( $compose_failed_json, '/Users/alice' ) && ! str_contains( $compose_failed_json, 'private-site' ), 'a failed composition must not be compacted, and absolute paths must be redacted' );
$compose_failed_id = (string) ( $compose_failed['error']['data']['import_id'] ?? '' );
$compose_run_json  = (string) ( new Static_Site_Importer_Artifact_Run_Workspace( $test_root . '/static-site-importer/direct-artifact-imports', 'direct-' . $compose_failed_id ) )->read_raw( 'run.json' );
$assert( str_contains( $compose_run_json, 'unresolved_local_browser_reference' ) && ! str_contains( $compose_run_json, '/Users/alice' ), 'the durable run record must keep the redacted composition diagnostic' );
$recovered_compose = Static_Site_Importer_Canonical_Import_Service::import( $resume( $compose_failed_id, 'plan' ) );
$assert( ! empty( $recovered_compose['success'] ) && empty( $recovered_compose['continuation'] ), 'a failed composition must remain resumable from durable receipts' );

// A plan diagnostic whose message is not usable text must still say why the import failed.
// The failure is projected more than once on its way to the CLI; a projection must not read
// its own generic "Materialization failed for <path>." line back in as the reason.
$unreadable_compose = null;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_compiler'][] = static function ( object $compiler ) use ( &$unreadable_compose ): object {
	return new class( $compiler, $unreadable_compose ) {
		public function __construct( private object $compiler, private ?array &$diagnostic ) {}

		public function compose( array $shared, array $receipts, ?object $payload_reader = null, ?callable $on_progress = null ) {
			$result = $this->compiler->compose( $shared, $receipts, $payload_reader, $on_progress );
			if ( null === $this->diagnostic ) {
				return $result;
			}
			$reports = $result->sourceReports;
			unset( $reports['wordpress_site_plan'] );
			$reports['wordpress_site_plan_diagnostics'] = array( $this->diagnostic );
			$this->diagnostic                           = null;
			return new \Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult( 'failed', $result->components, $result->blockTypes, $reports, $result->blocks, $result->serializedBlocks, $result->documents, $result->assets, $result->diagnostics, $result->fallbacks, $result->provenance, $result->coverage, $result->context, $result->metrics );
		}

		public function __call( string $method, array $arguments ) {
			return $this->compiler->{$method}( ...$arguments );
		}
	};
};
foreach (
	array(
		'a message cut inside a multibyte character' => array(
			'diagnostic' => array(
				'code'        => 'wordpress_site_plan_invalid_declaration',
				'severity'    => 'error',
				'message'     => "Heading text \"Caf\xC3\" cannot be declared.",
				'source_path' => 'website/interactive/index.html',
			),
			'expected'   => "Materialization failed for website/interactive/index.html: Heading text \"Caf\u{FFFD}\" cannot be declared.",
		),
		'no message'                                 => array(
			'diagnostic' => array(
				'code'        => 'wordpress_site_plan_not_self_contained',
				'severity'    => 'error',
				'source_path' => 'website/interactive/index.html',
			),
			'expected'   => 'Materialization failed for website/interactive/index.html (wordpress_site_plan_not_self_contained).',
		),
	) as $label => $case
) {
	$unreadable_compose = $case['diagnostic'];
	$unreadable_failed  = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
	$unreadable_message = (string) ( $unreadable_failed['error']['message'] ?? '' );
	$assert( 'static_site_importer_direct_artifact_phase_failed' === ( $unreadable_failed['error']['code'] ?? '' ), 'a composition failing with ' . $label . ' must keep the phase failure code' );
	$assert( $case['expected'] === $unreadable_message, 'a composition failing with ' . $label . ' must still state its reason once in the CLI-facing message: ' . $unreadable_message );
	$receipt_message  = (string) ( $unreadable_failed['diagnostics'][0]['message'] ?? '' );
	$evidence_message = (string) ( $unreadable_failed['error']['data']['artifact_run']['failures'][0]['diagnostics'][0]['message'] ?? '' );
	$assert( $case['expected'] === $receipt_message && $case['expected'] === $evidence_message, 'every projection of ' . $label . ' must carry the same reason' );
	$unreadable_id = (string) ( $unreadable_failed['error']['data']['import_id'] ?? '' );
	$recovered     = Static_Site_Importer_Canonical_Import_Service::import( $resume( $unreadable_id, 'plan' ) );
	$assert( ! empty( $recovered['success'] ) && empty( $recovered['continuation'] ), 'a composition failing with ' . $label . ' must remain resumable' );
}

// Exercise the real canonical build boundary, not fail() or the projector in isolation.
$type_error_line = 0;
$type_error_hook = static function ( string $phase ) use ( &$type_error_line ): void {
	if ( 'compose' === $phase ) {
		$type_error_line = __LINE__ + 1;
		throw new TypeError( 'Known build failure at /private/server/input; api_key=hidden.' );
	}
};
add_action( 'static_site_importer_direct_artifact_before_phase', $type_error_hook );
$type_failed = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
remove_action( 'static_site_importer_direct_artifact_before_phase', $type_error_hook );
$type_message = (string) ( $type_failed['error']['message'] ?? '' );
$assert( str_contains( $type_message, 'TypeError:' ) && str_contains( $type_message, 'tests/smoke-direct-artifact-import.php:' . $type_error_line ), 'the public build failure must name the TypeError file and line: ' . $type_message );
$assert( str_contains( $type_message, 'includes/class-static-site-importer-direct-artifact-import.php:' ), 'the public build failure must include importer call frames' );
$type_diagnostic = $type_failed['diagnostics'][0] ?? array();
$assert( $type_message === ( $type_diagnostic['message'] ?? '' ) && $type_message === ( $type_failed['error']['data']['artifact_run']['failures'][0]['diagnostics'][0]['message'] ?? '' ), 'exception locations must survive every public projection unchanged' );
$type_json = (string) wp_json_encode( $type_failed, JSON_UNESCAPED_SLASHES );
$assert( ! str_contains( $type_json, dirname( __DIR__ ) ) && ! str_contains( $type_json, '/private/server' ) && ! str_contains( $type_json, 'hidden' ), 'exception evidence must not expose absolute paths or secrets' );

$throw_detailed_compose = true;
$GLOBALS['ssi_direct_actions']['static_site_importer_direct_artifact_before_phase'][] = static function ( string $phase ) use ( &$throw_detailed_compose ): void {
	if ( $throw_detailed_compose && 'compose' === $phase ) {
		$throw_detailed_compose = false;
		throw new InvalidArgumentException( 'Entity declaration at /var/www/html/wp-content/uploads/static-site-importer/run/plan.json is invalid; api_key=abc123 rejected.' );
	}
};
$detailed_throw      = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$detailed_throw_json = (string) wp_json_encode( $detailed_throw );
$assert( 'static_site_importer_direct_artifact_phase_failed' === ( $detailed_throw['error']['code'] ?? '' ) && str_starts_with( ( $detailed_throw['error']['message'] ?? '' ), 'Materialization failed (static_site_importer_direct_artifact_phase_failed): InvalidArgumentException: Entity declaration at [path] is invalid; api_key=[redacted] rejected. at tests/smoke-direct-artifact-import.php:' ), 'a thrown phase failure must surface its redacted exception class and message: ' . ( $detailed_throw['error']['message'] ?? '' ) );
$assert( 'InvalidArgumentException' === ( $detailed_throw['error']['data']['artifact_run']['failures'][0]['diagnostics'][0]['exception_class'] ?? '' ) && 'compose' === ( $detailed_throw['diagnostics'][0]['phase'] ?? '' ) && ! str_contains( $detailed_throw_json, '/var/www' ) && ! str_contains( $detailed_throw_json, 'abc123' ), 'thrown phase failure evidence must be redacted and bounded' );

$quality_failure_data = array(
	'import_report_summary' => array(
		'status'      => 'failed',
		'quality_pass' => false,
		'fail_import' => true,
	),
	'quality' => array(
		'status'             => 'failed',
		'fallbacks'          => array( array( 'pattern_family' => 'inline_svg', 'reason' => 'inline_svg_fallback' ) ),
		'editability_policy' => array( 'failures' => array( 'runtime_dependent_content' ) ),
		'path'               => $test_root . '/private-path',
		'workspace'          => 'private-workspace',
		'manifest'           => 'private-manifest',
		'nested'             => array( 'authorization' => 'Bearer private-token', 'filesystem_path' => '/private/var/import' ),
		'long_value'         => str_repeat( 'x', 1001 ),
		'many'               => array_fill( 0, 21, 'item' ),
		'over_deep'          => array( 'one' => array( 'two' => array( 'three' => array( 'four' => array( 'five' => 'bounded' ) ) ) ) ),
	),
	'diagnostics' => array(
		array(
			'code'                         => 'provider_entity_materialization_failed',
			'source_path'                  => 'website/contact/index.html',
			'selector'                     => 'form.contact',
			'provider'                     => 'generic-provider',
			'provider_available'           => false,
			'provider_availability_reason' => 'required capability is unavailable',
			'reason_code'                  => 'provider_unavailable',
			'loss_count'                   => 2,
			'context'                      => array( 'access_token' => 'private-token', 'temporary_path' => '/private/var/token' ),
			'message'                      => 'Provider failed at https://user:password@example.test/private?token=secret',
		),
	),
);
$GLOBALS['ssi_direct_materialization_error'] = new WP_Error( 'static_site_importer_quality_gate_failed', 'Website artifact did not pass the canonical plan quality gate.', $quality_failure_data );
$quality_failure = $drive_apply( $input() );
$quality_failure_data = $quality_failure['error']['data'] ?? array();
$assert( ! isset( $quality_failure_data['quality'], $quality_failure_data['failure'] ), 'quality-gate failures must return only bounded public report and diagnostic data' );
$assert( empty( $quality_failure['success'] ) && 'failed' === ( $quality_failure['import_report_summary']['status'] ?? '' ) && true === ( $quality_failure['import_report_summary']['fail_import'] ?? false ), 'direct artifact quality-gate failures cannot be projected as successful imports' );
$assert( 'website/contact/index.html' === ( $quality_failure['diagnostics'][0]['source_path'] ?? '' ) && 'form.contact' === ( $quality_failure['diagnostics'][0]['selector'] ?? '' ) && false === ( $quality_failure['diagnostics'][0]['provider_available'] ?? true ) && ! isset( $quality_failure['diagnostics'][0]['context'] ), 'CLI and API failure receipts retain safe provider diagnostics without nested secrets' );
$assert( ! str_contains( (string) ( $quality_failure['error']['message'] ?? '' ), 'password' ) && false !== json_encode( $quality_failure ), 'terminal CLI failure messages are importer-owned and JSON-safe' );

// The producer-required editability gate, in the shape the plan records it (runs/r23 and runs/r33).
$editability_failure_data = array(
	'status'                => 'rejected',
	'import_report_summary' => array(
		'status'          => 'failed',
		'quality_pass'    => false,
		'fail_import'     => true,
		'failure_reasons' => array( 'editability_policy_failed', 'empty_wrapper_count', 'unsupported_html_fallback' ),
	),
	'diagnostics'           => array(
		array(
			'code'                    => 'editability_policy_failed',
			'severity'                => 'error',
			'reason_code'             => 'editability_policy_failed',
			'owning_layer'            => 'blocks-engine',
			'source_path'             => 'website/functions-and-scope/index.html',
			'detail'                  => 'empty_wrapper_count is 16; meaningful editability allows at most 10.',
			'threshold_failure_count' => 3,
			'threshold_failures'      => array(
				array( 'metric' => 'empty_wrapper_count', 'actual' => 16, 'maximum' => 10, 'message' => 'empty_wrapper_count is 16; meaningful editability allows at most 10.', 'source_path' => 'website/functions-and-scope/index.html' ),
				array( 'metric' => 'empty_wrapper_count', 'actual' => 20, 'maximum' => 10, 'source_path' => 'website/objects-and-arrays/index.html' ),
				array( 'metric' => 'empty_wrapper_count', 'actual' => 22, 'maximum' => 10, 'source_path' => $test_root . '/private/leaked.html', 'message' => 'Rejected while reading https://user:password@example.test/private' ),
			),
		),
	),
);
$GLOBALS['ssi_direct_materialization_error'] = new WP_Error( 'static_site_importer_quality_gate_failed', 'Website artifact did not pass the producer-required editability policy.', $editability_failure_data );
$editability_failure = $drive_apply( $input() );
$assert( 'Materialization failed the editability policy: empty_wrapper_count is 16 (max 10) in website/functions-and-scope/index.html, and 2 more pages.' === ( $editability_failure['error']['message'] ?? '' ), 'a failed producer gate names itself and states its own first measurement' );
$editability_diagnostic = $editability_failure['diagnostics'][0] ?? array();
$assert( 'editability_policy_failed' === ( $editability_diagnostic['code'] ?? '' ) && array( 'metric' => 'empty_wrapper_count', 'actual' => 16, 'maximum' => 10, 'source_path' => 'website/functions-and-scope/index.html', 'detail' => 'empty_wrapper_count is 16; meaningful editability allows at most 10.' ) === ( $editability_diagnostic['threshold_failures'][0] ?? array() ) && 3 === ( $editability_diagnostic['threshold_failure_count'] ?? 0 ), 'the metric, its value, its bound and its page reach the failure receipt' );
$assert( ! isset( $editability_diagnostic['threshold_failures'][2]['source_path'] ) && 'Rejected while reading [url]' === ( $editability_diagnostic['threshold_failures'][2]['detail'] ?? '' ) && ! str_contains( (string) json_encode( $editability_failure ), 'password' ), 'threshold evidence obeys the same path and URL redaction as every other public diagnostic' );
$editability_evidence = $editability_failure['error']['data']['artifact_run']['failures'][0]['diagnostics'][0] ?? array();
$assert( 'empty_wrapper_count' === ( $editability_evidence['threshold_failures'][0]['metric'] ?? '' ) && 16 === ( $editability_evidence['threshold_failures'][0]['actual'] ?? 0 ), 'resumability evidence keeps the measurements that rejected the run' );
$assert( 'editability_policy_failed' === ( $editability_failure['import_report_summary']['failure_reasons'][0] ?? '' ), 'the failure summary names the gate that failed' );

// A runtime entity rejection states its subject and findings in error data alone, with no diagnostics list (runs/r31).
$entity_declaration_id = str_repeat( 'e', 64 );
$GLOBALS['ssi_direct_materialization_error'] = new WP_Error(
	'static_site_importer_runtime_entity_invalid',
	'Runtime entity declaration failed SSI provider validation.',
	array(
		'status'            => 'rejected',
		'declaration_id'    => $entity_declaration_id,
		'entity_collection' => 'forms',
		'error_count'       => 2,
		'errors'            => array(
			array( 'path' => '$.forms[0].presentation_graph', 'message' => 'presentation_graph provenance is malformed.' ),
			array( 'path' => '$.forms[1].presentation_graph', 'message' => 'presentation_graph provenance is malformed.' ),
		),
	)
);
$entity_failure = $drive_apply( $input() );
$assert( 'Runtime entity declaration ' . $entity_declaration_id . ' (forms) rejected: $.forms[0].presentation_graph — presentation_graph provenance is malformed. (and 1 more)' === ( $entity_failure['error']['message'] ?? '' ), 'a rejected runtime declaration names itself and quotes the validator finding' );
$entity_diagnostic = $entity_failure['diagnostics'][0] ?? array();
$assert( $entity_declaration_id === ( $entity_diagnostic['declaration_id'] ?? '' ) && 'forms' === ( $entity_diagnostic['entity_collection'] ?? '' ) && array( 'path' => '$.forms[0].presentation_graph', 'detail' => 'presentation_graph provenance is malformed.' ) === ( $entity_diagnostic['errors'][0] ?? array() ) && 2 === ( $entity_diagnostic['error_count'] ?? 0 ), 'the declaration id and its validator findings reach the failure receipt' );
$assert( 'static_site_importer_runtime_entity_invalid' === ( $entity_failure['error']['code'] ?? '' ), 'machine-readable failure codes are unchanged' );
$assert( '$.forms[0].presentation_graph' === ( $entity_failure['error']['data']['artifact_run']['failures'][0]['diagnostics'][0]['errors'][0]['path'] ?? '' ), 'resumability evidence keeps the pointer identifying the rejected entity' );

// Each retry of the same artifact replaces the earlier failed workspace.
$failed_root = $test_root . '/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-';
foreach ( array( 'quality' => array( $quality_failure, false ), 'editability' => array( $editability_failure, false ), 'entity' => array( $entity_failure, true ) ) as $label => list( $failure, $latest ) ) {
	$failed_dir = $failed_root . ( $failure['error']['data']['import_id'] ?? '' );
	$assert( $latest === is_dir( $failed_dir ), $label . ' failure workspace must survive only until the same artifact is retried' );
}

$GLOBALS['ssi_direct_materialization_error'] = null;
$cli_report = $test_root . '/cli-import-report.json';
$drive_apply( $input(), static fn ( array $step ): array => Static_Site_Importer_Canonical_Import_Service::import_with_cli_report( $step, $cli_report ) );
$assert( $cli_report === ( $GLOBALS['ssi_direct_last_args']['report'] ?? '' ) && ! isset( $GLOBALS['ssi_direct_last_args']['failed_plan_report_destination'] ), 'the explicit CLI report destination remains authoritative over the owned failed-plan destination' );

define( 'WP_CLI', true );
class WP_CLI {
	public static array $warnings = array();

	public static function get_runner(): object {
		return (object) array( 'config' => array() );
	}

	public static function warning( string $message ): void {
		self::$warnings[] = $message;
	}
}
$worker_events = $test_root . '/worker-events.log';
$worker_script = $test_root . '/fake-wp-worker';
$worker_source = '#!' . PHP_BINARY . "\n<?php\n"
	. 'if (ini_get("memory_limit") !== "384M") exit(3);' . "\n"
	. '$pages = array_values(array_filter($argv, static fn($arg) => str_starts_with($arg, "--pages=")));' . "\n"
	. '$decoded = json_decode(rawurldecode(substr($pages[0] ?? "", 8)), true);' . "\n"
	. '$events = $decoded[0] ?? ""; $marker = $decoded[1] ?? "missing";' . "\n"
	. '$retry = in_array("start:" . $marker, file_exists($events) ? file($events, FILE_IGNORE_NEW_LINES) : [], true);' . "\n"
	. 'file_put_contents($events, "start:" . $marker . "\\n", FILE_APPEND | LOCK_EX);' . "\n"
	. 'usleep($retry ? 100000 : (int) ($decoded[2] ?? 500000));' . "\n"
	. 'file_put_contents($events, "end:" . $marker . "\\n", FILE_APPEND | LOCK_EX);' . "\n"
	. 'if ("fail" === $marker) { fwrite(STDERR, "worker failure\\n" . str_repeat("x", 15000) . "\\nPHP Fatal error:  Allowed memory size of 402653184 bytes exhausted in /srv/wp/blocks.php on line 12\\n"); fwrite(STDOUT, "worker output\\n" . str_repeat("y", 15000)); exit(2); }' . "\n"
	. 'if ("kill" === $marker) { fwrite(STDERR, "Deprecated: Case statements followed by a semicolon (;) are deprecated, use a colon (:) instead in /srv/wp/promise.php on line 369\n"); exec("kill -9 " . getmypid()); sleep(5); exit(0); }' . "\n"
	. 'if ("oom-once" === $marker && ! file_exists($events . ".oom")) { touch($events . ".oom"); exec("kill -9 " . getmypid()); sleep(5); }' . "\n"
	. 'if ("three" === $marker) echo json_encode(["success" => true, "published" => 1, "peak_memory_bytes" => 8388608]) . "\n";' . "\n"
	. 'exit(0);' . "\n";
$assert( false !== file_put_contents( $worker_script, $worker_source ) && chmod( $worker_script, 0600 ), 'the process fan-out fixture must match a readable, non-executable WP-CLI PHAR' );
$original_argv_zero = $_SERVER['argv'][0] ?? null;
$original_memory_limit = ini_get( 'memory_limit' );
ini_set( 'memory_limit', '384M' );
$_SERVER['argv'][0] = $worker_script;
$process_fanout = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'a', 64 ), array( array( $worker_events, 'one' ), array( $worker_events, 'two' ), array( $worker_events, 'three' ) ) );
$events = file( $worker_events, FILE_IGNORE_NEW_LINES );
$starts = array_slice( is_array( $events ) ? $events : array(), 0, 3 );
sort( $starts, SORT_STRING );
$assert( 8388608 === ( $process_fanout['peak_memory_bytes'] ?? null ) && array( 'start:one', 'start:three', 'start:two' ) === $starts, 'the CLI fan-out adapter must start all workers before waiting and collect their PHP peak' );
$bounded_events = $test_root . '/worker-events-bounded.log';
$bounded_fanout = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'e', 64 ), array( array( $bounded_events, 'one' ), array( $bounded_events, 'two' ), array( $bounded_events, 'three' ) ), 2 );
$bounded_log    = (array) file( $bounded_events, FILE_IGNORE_NEW_LINES );
$third_start    = array_search( 'start:three', $bounded_log, true );
$first_end      = min( array_keys( array_filter( $bounded_log, static fn ( string $event ): bool => str_starts_with( $event, 'end:' ) ) ) ?: array( PHP_INT_MAX ) );
$assert( 8388608 === ( $bounded_fanout['peak_memory_bytes'] ?? null ) && array( 'start:one', 'start:two' ) === ( static function ( array $first ): array { sort( $first, SORT_STRING ); return $first; } )( array_slice( $bounded_log, 0, 2 ) ) && false !== $third_start && $third_start > $first_end, 'a bounded CLI fan-out starts the first shards together and dispatches the next shard only when a worker frees up: ' . implode( ' ', $bounded_log ) );
$process_failure = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'b', 64 ), array( array( $worker_events, 'ok' ), array( $worker_events, 'fail' ) ) );
$assert( is_wp_error( $process_failure ) && 'static_site_importer_direct_artifact_worker_process_failed' === $process_failure->get_error_code(), 'the CLI fan-out adapter must surface a nonzero worker exit as a structured compile failure' );
$assert( is_wp_error( $process_failure ) && 'Compile worker 2 of 2 exited with status 2: Fatal error:  Allowed memory size of 402653184 bytes exhausted in /srv/wp/blocks.php on line 12.' === $process_failure->get_error_message(), 'a failed CLI worker must name itself, its status and its fatal in the error message, not only that some worker failed' );
$worker_public = Static_Site_Importer_Public_Error_Projection::project_public_error_message(
	$process_failure->get_error_code(),
	Static_Site_Importer_Public_Error_Projection::project_public_diagnostics(
		array(
			array(
				'type'        => 'validation_error',
				'severity'    => 'error',
				'code'        => $process_failure->get_error_code(),
				'reason_code' => $process_failure->get_error_code(),
				'message'     => $process_failure->get_error_message(),
			),
		)
	)
);
$assert( 'Materialization failed (static_site_importer_direct_artifact_worker_process_failed): Compile worker 2 of 2 exited with status 2: Fatal error: Allowed memory size of 402653184 bytes exhausted in [path] on line 12.' === $worker_public, 'the worker failure must reach the public failure message with its path redacted: ' . $worker_public );
$assert( 'Fatal error:  Uncaught TypeError: bad block' === Static_Site_Importer_Compile_Workers::failure_cause( "notice one\nPHP Fatal error:  Uncaught TypeError: bad block\nStack trace:\n#0 {main}", '' ), 'the cause is the fatal line, not the stack trace after it' );
$assert( 'last words' === Static_Site_Importer_Compile_Workers::failure_cause( '', "noise\nlast words\n" ), 'without stderr the cause falls back to the last stdout line' );
$assert( '' === Static_Site_Importer_Compile_Workers::failure_cause( '', '' ), 'a silent worker has no cause to report' );
$worker_warning = WP_CLI::$warnings[0] ?? '';
$assert( 1 === count( WP_CLI::$warnings ) && str_contains( $worker_warning, 'Compile worker 2 exited with status 2.' ) && str_contains( $worker_warning, "Stderr:\nworker failure" ) && str_contains( $worker_warning, "Stdout:\nworker output" ) && strlen( $worker_warning ) <= 1100, 'a failed CLI worker must emit one bounded operator diagnostic with its exit status, stderr, and stdout' );
$killed_failure = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'c', 64 ), array( array( $worker_events, 'ok' ), array( $worker_events, 'kill' ) ) );
$assert( is_wp_error( $killed_failure ) && 'Compile worker 2 of 2 was killed by signal 9 (likely out of memory).' === $killed_failure->get_error_message(), 'a SIGKILLed CLI worker must report the signal, not status -1 or a deprecation line: ' . ( is_wp_error( $killed_failure ) ? $killed_failure->get_error_message() : '' ) );
$kill_starts = array_values( array_filter( (array) file( $worker_events, FILE_IGNORE_NEW_LINES ), static fn ( string $event ): bool => 'start:kill' === $event ) );
$assert( 2 === count( $kill_starts ) && str_contains( implode( "\n", WP_CLI::$warnings ), 'Compile worker 2 was killed by signal 9 (likely out of memory); retrying its shard on its own.' ), 'a SIGKILLed CLI worker shard must be retried on its own before the import fails with the out-of-memory cause' );
WP_CLI::$warnings = array();
$oom_recovered    = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'd', 64 ), array( array( $worker_events, 'ok' ), array( $worker_events, 'oom-once' ) ) );
$assert( true === $oom_recovered && 1 === count( WP_CLI::$warnings ) && str_contains( WP_CLI::$warnings[0], 'retrying its shard on its own' ), 'a shard whose worker was killed for memory alongside its siblings must complete when retried on its own' );
$assert( 'Fatal error: boom' === Static_Site_Importer_Compile_Workers::failure_cause( "Fatal error: boom\nDeprecated: noise on line 369\nPHP Notice:  more noise", '' ), 'deprecation and notice lines never win as the failure cause' );
$assert( 'last words' === Static_Site_Importer_Compile_Workers::failure_cause( "Deprecated: noise", "last words" ), 'a stream holding only deprecations falls through to the next stream' );
$assert( str_contains( static_site_importer_cli_invalid_step_message( (object) array( 'return_code' => 137, 'stderr' => "Deprecated: noise\nKilled" ) ), 'code 137 (killed by signal 9, likely out of memory) without a JSON response. Killed' ), 'a 137 fresh runtime must name the likely out-of-memory kill and drop deprecation noise' );
// Synthetic free-memory readings exercise admission and the guard with real subprocesses.
$mib = 1024 * 1024;
foreach ( array(
	'plenty of memory'  => array( 4096 * $mib, 3, 3, array() ),
	'exactly for two'   => array( ( 2 * ( 384 + 32 ) + 256 ) * $mib, 2, 2, array() ), // Two worker budgets plus the system margin, with no extra RSS charge.
	'memory for one'    => array( 512 * $mib, 3, 1, array() ),
	'falling memory'    => array( 4096 * $mib, 3, 3, array( 'gamma', 'beta' ) ),
	'last worker'      => array( 0, 1, 1, array() ),
	'unreadable memory' => array( null, 3, 3, array() ),
) as $scenario => list( $available, $workers, $overlap, $killed ) ) {
	$memory_events = $test_root . '/worker-memory-' . str_replace( ' ', '-', $scenario ) . '.log';
	$markers       = array_slice( array( 'alpha', 'beta', 'gamma' ), 0, $workers );
	$shards        = array_map( static fn ( string $marker ): array => array( $memory_events, $marker, empty( $killed ) ? '200000' : '1800000' ), $markers );
	$memory_probe  = static function () use ( $available, $killed, $memory_events, $mib ): ?int {
		$events = file_exists( $memory_events ) ? file( $memory_events, FILE_IGNORE_NEW_LINES ) : array();
		// Stay just below the system margin, well above the old guard floor.
		return ! empty( $killed ) && in_array( 'start:gamma', $events, true ) ? 255 * $mib : $available;
	};
	WP_CLI::$warnings = array();
	$bounds           = array( 'memory_probe' => $memory_probe );
	if ( ! empty( $killed ) ) {
		// Both guarded shards must reach serial retry even after the invocation's yield time.
		$bounds['yield_at'] = microtime( true ) + 1.4;
	}
	$memory_result = Static_Site_Importer_Compile_Workers::fanout( str_repeat( 'f', 64 ), $shards, $workers, $bounds );
	$memory_log    = file( $memory_events, FILE_IGNORE_NEW_LINES );
	$first_end     = min( array_keys( array_filter( $memory_log, static fn ( string $event ): bool => str_starts_with( $event, 'end:' ) ) ) );
	$assert( true === $memory_result && $overlap === $first_end, $scenario . ': expected all pages to finish with the specified overlap: ' . implode( ' ', $memory_log ) );
	if ( 1 === $overlap && 1 < $workers ) {
		$assert( array( 'start:alpha', 'end:alpha', 'start:beta', 'end:beta', 'start:gamma', 'end:gamma' ) === $memory_log, $scenario . ': waiting workers start in order, each after the previous one finishes' );
	}
	foreach ( $markers as $marker ) {
		$attempts = array_keys( $memory_log, 'start:' . $marker, true );
		$ends     = array_keys( $memory_log, 'end:' . $marker, true );
		$retried  = in_array( $marker, $killed, true );
		$assert( ( $retried ? 2 : 1 ) === count( $attempts ) && 1 === count( $ends ), $scenario . ': ' . $marker . ' compiles exactly once, with a retry only if killed' );
		if ( $retried ) {
			$assert( $attempts[1] > $first_end && $ends[0] > $attempts[1], $scenario . ': the killed worker compiles its page after its siblings exit' );
		}
	}
}
ini_set( 'memory_limit', $original_memory_limit );
if ( null === $original_argv_zero ) {
	unset( $_SERVER['argv'][0] );
} else {
	$_SERVER['argv'][0] = $original_argv_zero;
}

// A host that lost its import_id (crash, kill, reboot) must find and continue its
// interrupted run from the identical request alone, instead of recompiling from zero.
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static fn ( array $policy ): array => array_merge(
		$policy,
		array(
			'compile_in_process_pages' => 1,
		)
	),
);
$amnesiac_first = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$amnesiac_id    = (string) ( $amnesiac_first['import_id'] ?? '' );
$assert( ! empty( $amnesiac_first['continuation'] ) && preg_match( '/^[a-f0-9]{64}$/', $amnesiac_id ) && 1 === ( $amnesiac_first['artifact_run']['progress']['receipt_count'] ?? 0 ), 'the amnesiac scenario must begin with a fresh interrupted run holding one durable receipt' );
$amnesiac_second = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$assert( $amnesiac_id === (string) ( $amnesiac_second['import_id'] ?? '' ) && 2 === ( $amnesiac_second['artifact_run']['progress']['receipt_count'] ?? 0 ), 'an identical request without an import_id must discover and continue the interrupted run instead of recompiling from zero' );
$divergent         = $input( 'plan' );
$divergent['slug'] = 'discovery-mismatch-fixture';
$divergent_run     = Static_Site_Importer_Canonical_Import_Service::import( $divergent );
$assert( '' !== (string) ( $divergent_run['import_id'] ?? '' ) && $amnesiac_id !== (string) ( $divergent_run['import_id'] ?? '' ), 'a request with different import options must never adopt another request\'s interrupted run' );
$amnesiac_terminal = $amnesiac_second;
for ( $attempt = 0; $attempt < 10 && ! empty( $amnesiac_terminal['continuation'] ); ++$attempt ) {
	$amnesiac_terminal = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
	$assert( $amnesiac_id === (string) ( $amnesiac_terminal['import_id'] ?? '' ), 'every amnesiac re-request must keep continuing the same discovered run' );
}
$amnesiac_work = $amnesiac_terminal['artifact_run']['work'] ?? array();
$assert( ! empty( $amnesiac_terminal['success'] ) && empty( $amnesiac_terminal['continuation'] ) && array( 1, 1, 1 ) === ( $amnesiac_work['page_compile_counts'] ?? null ), 'a run driven only by amnesiac re-requests must complete with every page compiled exactly once' );
$post_completion = Static_Site_Importer_Canonical_Import_Service::import( $input( 'plan' ) );
$assert( '' !== (string) ( $post_completion['import_id'] ?? '' ) && $amnesiac_id !== (string) ( $post_completion['import_id'] ?? '' ), 'a completed run must never be adopted by discovery; identical new requests start their own run' );

$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array( static fn ( array $policy ): array => array_merge( $policy, array( 'compile_in_process_pages' => 1, 'compile_batches_per_invocation' => 10 ) ) );
$batched_input         = $input( 'plan' );
$batched_input['slug'] = 'direct-artifact-batched-fixture';
$batched               = Static_Site_Importer_Canonical_Import_Service::import( $batched_input );
$batched_work          = $batched['artifact_run']['work'] ?? array();
$assert( ! empty( $batched['success'] ) && 3 === ( $batched_work['pages_compiled'] ?? 0 ) && 3 === ( $batched_work['compile_batches'] ?? 0 ) && 'pages_remaining' !== ( $batched['continuation_reason'] ?? '' ), 'a multi-batch policy compiles every pending batch in one invocation, each batch durable on its own' );
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array();

// The fresh-runtime parent must forward progress before the child exits, not
// wait for runcommand() to return its buffered stdout.
$assert( null === static_site_importer_cli_decode_import_step( wp_json_encode( array( 'schema' => 'static-site-importer/import-cli-progress/v1', 'phase' => 'compile_pages' ) ) ), 'progress without a final result must not hide a failed or killed child runtime' );
$progress_child = $test_root . '/progress-child.php';
$progress_ack = $test_root . '/progress-ack';
file_put_contents( $progress_child, '<?php
$record = json_encode(array("schema" => "static-site-importer/import-cli-progress/v1", "phase" => "compile_pages", "import_id" => "fixture", "completed_units" => 2, "total_units" => 6)) . "\\n";
fwrite(STDOUT, substr($record, 0, 20));
fwrite(STDERR, str_repeat("x", 100000));
fwrite(STDOUT, substr($record, 20));
fflush(STDOUT);
$deadline = microtime(true) + 5;
while (!file_exists($argv[1]) && microtime(true) < $deadline) { usleep(10000); }
echo json_encode(array("success" => file_exists($argv[1]))) . "\\n";
' );
$_SERVER['argv'][0] = $progress_child;
$child_progress = array();
$acknowledge = static function ( array $result ) use ( &$child_progress, $progress_ack ): void {
	$child_progress[] = Static_Site_Importer_Import_Command::progress( $result, 1, microtime( true ), 'heartbeat' );
	touch( $progress_ack );
};
add_action( 'static_site_importer_direct_artifact_progress', $acknowledge );
try {
	$child = static_site_importer_cli_run_import_process(
		array(
			'command' => escapeshellarg( $progress_ack ),
			'args'    => array( $progress_ack ),
		)
	);
} finally {
	remove_action( 'static_site_importer_direct_artifact_progress', $acknowledge );
	$_SERVER['argv'][0] = $original_argv_zero;
}
$assert( ! empty( static_site_importer_cli_decode_import_step( $child->stdout )['success'] ) && 0 === $child->return_code && 100000 === strlen( $child->stderr ) && array( 2 ) === array_column( $child_progress, 'completed_units' ), 'fresh-runtime progress must reach the existing publication seam while the child runs and both pipes drain' );

// Observe the ordinary CLI publication callback while the one page queue is still
// running, including preparation and the last page.
$progress_input = $input( 'plan' );
$progress_input['slug'] = 'fanout-progress-fixture';
foreach ( array( 'extra-one.html', 'extra-two.html', 'extra-three.html' ) as $name ) {
	$progress_input['source']['files'][] = array( 'path' => 'website/' . $name, 'content' => '<!doctype html><html><body><h1>Extra page</h1></body></html>' );
}
$published_progress = array();
$step_returned = false;
$fanout_calls = 0;
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static function ( array $policy ) use ( &$fanout_calls, &$published_progress, $assert ): array {
		return array_merge( $policy, array(
			'compile_workers' => 2,
			'compile_shard_pages' => 1,
			'compile_batches_per_invocation' => 1000,
			'compile_fanout' => static function ( string $import_id, array $shards, ?int $workers, array $bounds ) use ( &$fanout_calls, &$published_progress, $assert ) {
				++$fanout_calls;
				foreach ( $shards as $done => $ids ) {
					$assert( $done === ( end( $published_progress )['completed_units'] ?? -1 ), 'each page publishes its progress before the queue ends' );
					$result = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $ids );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$bounds['on_finish']();
				}
				return true;
			},
		) );
	},
);
Static_Site_Importer_Import_Command::run_host(
	$progress_input,
	static function ( array $request ) use ( &$step_returned ): array {
		$result = Static_Site_Importer_Canonical_Import_Service::import( $request );
		$step_returned = true;
		return $result;
	},
	1,
	static function ( array $progress ) use ( &$published_progress, &$step_returned, $assert ): void {
		if ( 'compile_pages' === $progress['phase'] ) {
			$assert( ! $step_returned, 'compile progress must publish before the step returns' );
			$published_progress[] = $progress;
		}
	}
);
$assert( 1 === $fanout_calls && array( 0, 1, 2, 3, 4, 5, 6 ) === array_values( array_unique( array_column( $published_progress, 'completed_units' ) ) ) && array( 6 ) === array_values( array_unique( array_column( $published_progress, 'total_units' ) ) ) && array( 'compile_pages' ) === array_values( array_unique( array_column( $published_progress, 'phase' ) ) ), 'the existing CLI progress record must announce planned pages after preparation and advancing receipts as pages finish' );
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array();

// One page per worker, largest first (#3090): the entrypoint gets its own shard
// and the remaining pages are dispatched by payload size to workers as they free up.
$sized_input         = $input( 'plan' );
$sized_input['slug'] = 'fanout-largest-first-fixture';
foreach ( array( 'tiny.html' => 1, 'huge.html' => 400, 'mid.html' => 80 ) as $name => $paragraphs ) {
	$sized_input['source']['files'][] = array( 'path' => 'website/' . $name, 'content' => '<!doctype html><html><body><h1>Sized</h1>' . str_repeat( '<p>Sized page paragraph text.</p>', $paragraphs ) . '</body></html>' );
}
$sized_dispatch = array();
$sized_workers  = array();
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array(
	static function ( array $policy ) use ( &$sized_dispatch, &$sized_workers ): array {
		return array_merge(
		$policy,
		array(
			'compile_workers'                => 2,
			'compile_shard_pages'            => 1,
			'compile_batches_per_invocation' => 1000,
			'compile_fanout'                 => static function ( string $import_id, array $shards, ?int $workers = null ) use ( &$sized_dispatch, &$sized_workers ) {
				$sized_workers[] = $workers;
				foreach ( $shards as $ids ) {
					$sized_dispatch[] = $ids;
					$result           = Static_Site_Importer_Direct_Artifact_Import::compile_worker( $import_id, $ids );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				return true;
			},
		)
	);
	},
);
$sized = $drive_apply( $sized_input );
$GLOBALS['ssi_direct_filters']['static_site_importer_direct_artifact_run_policy'] = array();
$sized_order = array_map( static fn ( array $ids ): string => implode( ',', $ids ), $sized_dispatch );
$assert( ! empty( $sized['success'] ) && array( 2 ) === $sized_workers && 6 === count( $sized_dispatch ) && array( 1 ) === array_values( array_unique( array_map( 'count', $sized_dispatch ) ) ), 'fanout dispatches every page as its own shard to the policy worker count in one batch' );
$assert( array( 'website/index.html', 'website/huge.html', 'website/mid.html' ) === array_slice( $sized_order, 0, 3 ) && 'website/tiny.html' === end( $sized_order ), 'the entrypoint gets its own shard first and the remaining pages dispatch largest payload first: ' . implode( ' ', $sized_order ) );
$assert( array( 1, 1, 1, 1, 1, 1 ) === array_values( $sized['artifact_run']['work']['page_compile_counts'] ?? array() ), 'largest-first dispatch compiles every page exactly once' );

// A single inline page used to skip preparation and propagate the dependency
// manager's pending_fresh_runtime WP_Error as a terminal canonical failure.
$pending_results = array();
$pending_receipt = Static_Site_Importer_Import_Command::run_host(
	array(
		'operation' => 'apply',
		'slug' => 'pending-fresh-runtime',
		'materialize_dependencies' => true,
		'source' => array( 'type' => 'html', 'html' => '<main><h1>Comment box</h1></main>' ),
	),
	static function ( array $request ) use ( $test_root, &$pending_results ): array {
		$process = proc_open(
			array( PHP_BINARY, __FILE__, '--pending-runtime-step', $test_root ),
			array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		fwrite( $pipes[0], wp_json_encode( $request ) );
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		if ( 0 !== proc_close( $process ) ) {
			throw new RuntimeException( 'Fresh dependency step failed: ' . $error );
		}
		$result = json_decode( $output, true );
		$pending_results[] = $result;
		return $result;
	},
	10
);
// The generator deliberately returns failed quality diagnostics in this smoke.
// Judge this regression on dependency readiness and materialization, not quality.
$pending_prepared = array_values( array_filter( $pending_results, static fn ( array $result ): bool => 'dependencies_prepared' === ( $result['continuation_reason'] ?? '' ) ) );
$assert( 1 === count( $pending_prepared ) && ! empty( $pending_prepared[0]['continuation'] ), 'pending dependency must use the existing dependencies_prepared continuation exactly once' );
$assert( 'activated_pending_fresh_runtime' === ( $pending_prepared[0]['test_dependency_reports']['form']['jetpack']['status'] ?? '' ), 'first request must carry the pending dependency report' );
$pending_terminal = end( $pending_results );
$assert( 'available' === ( $pending_terminal['test_dependency_reports']['form']['jetpack']['status'] ?? '' ) && 'completed' === ( $pending_terminal['result']['materialization_receipt_summary']['status'] ?? '' ), 'next fresh request must observe a ready dependency and complete materialization' );
$pending_prepared_index = array_search( $pending_prepared[0], $pending_results, true );
$assert( count( $pending_results ) - 2 === $pending_prepared_index && count( $pending_results ) === $pending_receipt['steps'] && empty( $pending_terminal['continuation'] ), 'the CLI host must materialize in the very next fresh request after dependency preparation' );

// Studio stages the capture root and declares the receipt's reports.
$capture_root = __DIR__ . '/fixtures/captured-menu';
$capture_receipt = json_decode( (string) file_get_contents( $capture_root . '/capture-receipt.json' ), true );
$capture_stage = $test_root . '/captured-menu';
wp_mkdir_p( $capture_stage . '/website' );
foreach ( array_merge( $capture_receipt['reports'], array( 'website/index.html' ) ) as $capture_path ) {
	copy( $capture_root . '/' . $capture_path, $capture_stage . '/' . $capture_path );
}
$capture_request_path = $test_root . '/captured-menu-request.json';
file_put_contents( $capture_request_path, wp_json_encode( array(
	'operation' => 'apply',
	'slug'      => 'captured-menu',
	'source'    => array(
		'type'     => 'files',
		'ref'      => 'request-bundle:captured-menu',
		'metadata' => array( 'reports' => $capture_receipt['reports'] ),
	),
) ) );
$flags           = array( 'request' => $capture_request_path );
$capture_request = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_array( $capture_request ), 'capture request-bundle must resolve' );
$capture_result = $drive_apply( $capture_request );
$assert( empty( $capture_result['continuation'] ) && ! empty( $capture_result['success'] ), 'capture request-bundle must compile and materialize' );
$capture_compiled = end( $GLOBALS['ssi_direct_compiled_results'] );
$capture_output = (string) wp_json_encode( $capture_compiled );
$assert( ! str_contains( $capture_output, '_route_map_missing' ), 'capture request-bundle must retain the receipt route map for every projector' );
// A captured dialog mounts in its trigger's header so it travels with the
// trigger when that header is extracted as a shared template part; assert
// the projection across every persisted plan document, not pages alone.
$capture_documents = array_merge(
	$capture_compiled['wordpress_site_plan']['pages'] ?? array(),
	$capture_compiled['wordpress_site_plan']['templates'] ?? array(),
	$capture_compiled['wordpress_site_plan']['template_parts'] ?? array()
);
$capture_markup = implode( '\n', array_column( $capture_documents, 'canonical_block_markup' ) );
// Blocks Engine lowers a captured dialog to a core group whose metadata
// carries the dialog element and its trigger binding.
$assert( str_contains( $capture_markup, '"blocksEngineDialog":{"tagName":"dialog"' ) && str_contains( $capture_markup, '"data-blocks-engine-triggers":"menu-toggle"' ), 'capture request-bundle must project a dialog bound to the source menu toggle' );
$capture_dialog_documents = array_values( array_filter( $capture_documents, static fn ( $document ): bool => is_array( $document ) && str_contains( (string) ( $document['canonical_block_markup'] ?? '' ), '"data-blocks-engine-triggers":"menu-toggle"' ) ) );
$assert( 1 === count( $capture_dialog_documents ) && str_contains( (string) ( $capture_dialog_documents[0]['canonical_block_markup'] ?? '' ), '"blocksEngineDialog":{"tagName":"dialog"' ) && str_contains( (string) ( $capture_dialog_documents[0]['canonical_block_markup'] ?? '' ), 'id="menu-toggle"' ), 'the captured dialog must stay in one document with its menu-toggle trigger so a shared header keeps the binding after template-part extraction' );

$GLOBALS['ssi_direct_test_retained_plan'] = true;
$retained_result = $drive_apply( $input() );
$retained_descriptor = $retained_result['result']['response_artifacts']['artifacts']['wordpress_site_plan'] ?? array();
$retained_plan = Static_Site_Importer_Canonical_Import_Service::load_response_artifact( $retained_descriptor );
$assert( ! empty( $retained_plan['pages'] ) && '/payload/result/wordpress_site_plan' === ( $retained_descriptor['json_pointer'] ?? '' ), 'completed import keeps its canonical compose checkpoint readable through the response descriptor' );
$assert( $retained_result === Static_Site_Importer_Canonical_Import_Service::import( $resume( $retained_result['import_id'] ) ), 'retained checkpoint descriptor survives terminal replay' );
unset( $GLOBALS['ssi_direct_test_retained_plan'] );

Static_Site_Importer_Artifact_Run_Workspace::purge_expired_in( $test_root );
$primitive_workspace->purge();
echo "Direct artifact import smoke passed.\n";
