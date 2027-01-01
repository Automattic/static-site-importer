<?php
/**
 * Unified WP-CLI import host: continuation, receipts, malformed input, fresh runtimes.
 *
 * Run from the repository root:
 * php tests/smoke-cli-import-continuation.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, int $options = 0 ) {
		return json_encode( $value, $options );
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	$GLOBALS['ssi_cli_filters'] = array();
	function add_filter( string $hook, callable $callback ): void {
		$GLOBALS['ssi_cli_filters'][ $hook ][] = $callback;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['ssi_cli_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require dirname( __DIR__ ) . '/includes/cli.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-portable-source-manifest.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require dirname( __DIR__ ) . '/includes/rest.php';

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $condition, string $label ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

$compiler_version = \Composer\InstalledVersions::getPrettyVersion( 'automattic/blocks-engine-php-transformer' );
$assert( is_string( $compiler_version ) && '' !== $compiler_version, 'export-regression-records-installed-locked-blocks-engine-php-transformer-version' );

// Normalize a source, then apply the one static-content decision, as the freeze boundary does.
$admit_normalized = static function ( array $source, ?object $reader ) {
	$runtime = static_site_importer_source_runtime( $source, $reader );
	return is_wp_error( $runtime ) ? $runtime : Static_Site_Importer_Content_Policy::admit_artifact( $runtime['artifact'], $reader );
};
// A CLI request bundle through the same normalization and admission as REST and staged ZIPs.
$admit_bundle = static function ( string $directory ) use ( $admit_normalized ) {
	$bundle = Static_Site_Importer_Request_Bundle::files( $directory );
	return is_wp_error( $bundle ) ? $bundle : $admit_normalized( array( 'files' => $bundle['files'] ), $bundle['payload_reader'] );
};
// Left out of the import with exactly one finding for the path.
$left_out = static fn ( $admission, string $code, string $path ): bool => is_array( $admission ) && ! in_array( $path, array_column( $admission['artifact']['files'], 'path' ), true ) && array( $path ) === array_column( array_filter( $admission['findings'], static fn ( array $finding ): bool => $code === $finding['code'] ), 'source_path' );
require_once __DIR__ . '/fixtures/content-policy-intakes.php';
ssi_test_content_policy_intakes( static function ( string $label, bool $accepted, $runtime, array $artifact, ?object $reader ) use ( $assert, $admit_normalized ): void {
	// Normalization carries every file; the one static-content decision is admission.
	$assert( is_array( $runtime ), 'real-normalizer-defers-static-content-decision:' . $label );
	$policy = Static_Site_Importer_Content_Policy::admit_artifact( $artifact, $reader );
	$assert( $accepted ? is_array( $policy ) && array() === $policy['findings'] : is_wp_error( $policy ) && 'static_site_importer_executable_source_rejected' === $policy->get_error_code(), 'real-intake-policy:' . $label );
	if ( is_array( $runtime ) ) {
		$runtime_policy = Static_Site_Importer_Content_Policy::admit_artifact( $runtime['artifact'], $reader );
		$assert( $accepted ? is_array( $runtime_policy ) : is_wp_error( $runtime_policy ) && 'static_site_importer_executable_source_rejected' === $runtime_policy->get_error_code(), 'normalized-entrypoint-admission:' . $label );
	}
	if ( $accepted && isset( $artifact['files'][0]['payload_reference'] ) ) {
		$files = $artifact['files'];
		unset( $files[0]['payload_reference']['bytes'] );
		$malformed = $admit_normalized( array( 'files' => $files ), $reader );
		$assert( is_wp_error( $malformed ) && 'static_site_importer_payload_reference_invalid' === $malformed->get_error_code(), 'admission-reference-requires-bounded-size:' . $label );
		$files[0]['payload_reference'] = 'string-reference';
		$malformed = $admit_normalized( array( 'files' => $files ), $reader );
		$assert( is_wp_error( $malformed ) && 'static_site_importer_payload_reference_invalid' === $malformed->get_error_code(), 'normalizer-preserves-malformed-reference-for-rejection:' . $label );
		$files = $artifact['files'];
		$files[0]['payload'] = array( 'reference' => $files[0]['payload_reference'] );
		unset( $files[0]['payload_reference'] );
		$aliased = static_site_importer_source_runtime( array( 'files' => $files ), $reader );
		$assert( is_array( $aliased ) && $files[0]['payload']['reference'] === ( $aliased['artifact']['files'][0]['payload_reference'] ?? null ), 'normalizer-preserves-canonical-reference-alias:' . $label );
	}
} );

$missing = Static_Site_Importer_Import_Command::resolve_input( array(), array() );
$assert( is_wp_error( $missing ) && 'static_site_importer_cli_request_invalid' === $missing->get_error_code(), 'malformed-missing-request' );

$conflict = Static_Site_Importer_Import_Command::resolve_input(
	array(),
	array(
		'request' => '/tmp/request.json',
		'url'     => 'https://example.com/',
	)
);
$assert( is_wp_error( $conflict ) && 'static_site_importer_cli_request_conflict' === $conflict->get_error_code(), 'malformed-request-url-conflict' );

$bad_file = Static_Site_Importer_Import_Command::read_request_json( '/tmp/ssi-missing-import-request.json' );
$assert( is_wp_error( $bad_file ), 'malformed-missing-file' );

$list_path = tempnam( sys_get_temp_dir(), 'ssi-import-list-' );
file_put_contents( $list_path, "[1]\n" );
$list = Static_Site_Importer_Import_Command::read_request_json( $list_path );
unlink( $list_path );
$assert( is_wp_error( $list ) && 'static_site_importer_cli_request_invalid' === $list->get_error_code(), 'malformed-json-list' );

$invalid_json_path = tempnam( sys_get_temp_dir(), 'ssi-import-bad-' );
file_put_contents( $invalid_json_path, '{not-json' );
$invalid_json = Static_Site_Importer_Import_Command::read_request_json( $invalid_json_path );
unlink( $invalid_json_path );
$assert( is_wp_error( $invalid_json ), 'malformed-invalid-json' );

$finish_flags = array( 'finish-seconds-per-page' => '1.5' );
$finish_input = Static_Site_Importer_Import_Command::resolve_input( array( __FILE__ ), $finish_flags );
$no_deadline  = Static_Site_Importer_Import_Command::prepare_request( $finish_input, $finish_flags );
$assert( is_wp_error( $no_deadline ) && str_contains( $no_deadline->get_error_message(), 'requires import_deadline_seconds' ), 'finishing reserve requires an import deadline' );
$finish_flags['deadline-seconds'] = '10';
$finish_input = Static_Site_Importer_Import_Command::resolve_input( array( __FILE__ ), $finish_flags );
$finish_input = Static_Site_Importer_Import_Command::prepare_request( $finish_input, $finish_flags );
$assert( is_array( $finish_input ) && '1.5' === ( $finish_input['import_finish_seconds_per_page'] ?? null ), 'finishing reserve accepts a fractional CLI value with a deadline' );
foreach ( array( 0, -1, null, false, 'not-a-number', '1e999' ) as $invalid_cost ) {
	$invalid_finish = Static_Site_Importer_Import_Command::prepare_request( array( 'import_finish_seconds_per_page' => $invalid_cost, 'import_deadline_seconds' => 10 ), array() );
	$assert( is_wp_error( $invalid_finish ) && str_contains( $invalid_finish->get_error_message(), 'positive finite' ), 'finishing reserve refuses invalid request values' );
}

$bundle_dir = sys_get_temp_dir() . '/ssi-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $bundle_dir );
$bundle_request = $bundle_dir . '/request.json';
$bundle_source  = $bundle_dir . '/source';
mkdir( $bundle_source );
mkdir( $bundle_source . '/_files/ugd', 0777, true );
// CWCTU-style portable download: the link, manifest hash, and referenced
// binary must survive intake and the paired compiler as one asset.
$word_path   = '_files/ugd/guide.docx';
$word_bytes  = "PK\x03\x04\x00\x00\x00\x00word/document.xml\x00\xFF";
$bundle_html = '<h1>Bundle</h1><a href="_files/ugd/guide.docx">Download guide</a>';
file_put_contents( $bundle_source . '/index.html', $bundle_html );
file_put_contents( $bundle_source . '/' . $word_path, $word_bytes );
file_put_contents(
	$bundle_source . '/' . Static_Site_Importer_Portable_Source_Manifest::FILENAME,
	wp_json_encode(
		array(
			'schema'     => Static_Site_Importer_Portable_Source_Manifest::SCHEMA,
			'root'       => '.',
			'entrypoint' => 'index.html',
			'files'      => array(
				array(
					'path'   => 'index.html',
					'sha256' => hash( 'sha256', $bundle_html ),
				),
				array(
					'path'   => $word_path,
					'sha256' => hash( 'sha256', $word_bytes ),
				),
			),
		)
	)
);
file_put_contents(
	$bundle_request,
	wp_json_encode(
		array(
			'operation' => 'apply',
			'source'    => array(
				'type' => 'files',
				'ref'  => 'request-bundle:source',
			),
		)
	)
);
$flags           = array( 'request' => $bundle_request );
$bundle_input    = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$bundle_real_dir = realpath( $bundle_dir );
$assert( is_array( $bundle_input ) && $bundle_real_dir === ( $bundle_input['_cli_request_bundle_dir'] ?? '' ), 'request-bundle-registers-directory' );
$assert( realpath( $bundle_source ) === Static_Site_Importer_Request_Bundle::path( $bundle_request, 'request-bundle:source' ), 'request-bundle-resolves-source' );
$resolved_bundle = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:source', 'files' );
$bundle_files    = array_column( $resolved_bundle['source']['files'] ?? array(), null, 'path' );
$assert( isset( $bundle_files['index.html'] ), 'request-bundle-registers-opaque-resolver' );
$assert( $bundle_html === $resolved_bundle['payload_reader']->read( $bundle_files['index.html']['payload_reference'] ), 'request-bundle-reader-returns-source-bytes' );
$assert( isset( $bundle_files[ $word_path ] ) && strlen( $word_bytes ) === $bundle_files[ $word_path ]['payload_reference']['bytes'] && hash( 'sha256', $word_bytes ) === $bundle_files[ $word_path ]['payload_reference']['sha256'], 'request-bundle-retains-word-payload-reference-and-digest' );
if ( isset( $bundle_files[ $word_path ] ) ) {
	$assert( $word_bytes === $resolved_bundle['payload_reader']->read( $bundle_files[ $word_path ]['payload_reference'] ), 'request-bundle-reader-retains-portable-word-bytes' );
}
$assert( ! Static_Site_Importer_Request_Bundle::is_read_source( $word_path ), 'request-bundle-budgets-word-as-opaque-media' );
$assert( 104857600 === Static_Site_Importer_Request_Bundle::file_byte_limit( $word_path, Static_Site_Importer_Request_Bundle::limits(), 0 ), 'request-bundle-bounds-word-by-media-file-cap' );
$projected_bundle = Static_Site_Importer_Portable_Source_Manifest::project(
	array( 'files' => $resolved_bundle['source']['files'] ),
	$resolved_bundle['payload_reader']
);
$assert( ! is_wp_error( $projected_bundle ) && array( 'index.html', $word_path ) === array_column( $projected_bundle['files'] ?? array(), 'path' ), 'request-bundle-projects-portable-manifest-through-payload-reader' );
$assert( ! is_wp_error( $projected_bundle ) && $bundle_html === $resolved_bundle['payload_reader']->read( $projected_bundle['files'][0]['payload_reference'] ) && $word_bytes === $resolved_bundle['payload_reader']->read( $projected_bundle['files'][1]['payload_reference'] ), 'projected-source-link-points-at-portable-word-bytes' );
$word_compiler = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
$word_shared   = $word_compiler->prepareShared( $projected_bundle, $resolved_bundle['payload_reader'] );
$word_pages    = $word_compiler->preparePages( $projected_bundle, $word_shared, $resolved_bundle['payload_reader'] );
$word_result   = $word_compiler->compose( $word_shared, $word_pages, $resolved_bundle['payload_reader'] )->toArray();
$word_plan     = $word_result['source_reports']['wordpress_site_plan'] ?? array();
$word_assets   = array_values( array_filter( $word_plan['assets'] ?? array(), static fn( array $asset ): bool => $word_path === ( $asset['source_path'] ?? '' ) ) );
$assert( 1 === count( $word_plan['pages'] ?? array() ), 'word-document-is-not-compiled-as-a-page' );
$assert( 1 === count( $word_assets ), 'compiled-source-retains-portable-word-asset' );
$word_asset = $word_assets[0] ?? array();
$assert( hash( 'sha256', $word_bytes ) === ( $word_asset['payload_reference']['sha256'] ?? '' ) && $word_path === ( $word_asset['references'][0]['value'] ?? '' ), 'compiled-asset-retains-portable-word-bytes-and-source-link' );
$assert( '' !== ( $word_asset['token'] ?? '' ) && str_contains( (string) ( $word_plan['pages'][0]['canonical_block_markup'] ?? '' ), '{{wordpress-site-plan:asset:' . $word_asset['token'] . '}}' ), 'compiled-page-links-to-portable-word-asset-token' );
file_put_contents( $bundle_source . '/' . $word_path . '.php', $word_bytes );
$executable_word_bundle = $admit_bundle( realpath( $bundle_source ) );
$assert( $left_out( $executable_word_bundle, Static_Site_Importer_Content_Policy::PAGE_DROPPED, 'website/' . $word_path . '.php' ) && in_array( 'website/' . $word_path, array_column( $executable_word_bundle['artifact']['files'], 'path' ), true ), 'request-bundle-drops-word-document-with-executable-suffix-and-keeps-the-document' );
unlink( $bundle_source . '/' . $word_path . '.php' );

$capture_bundle_dir = sys_get_temp_dir() . '/ssi-capture-request-bundle-' . bin2hex( random_bytes( 6 ) );
$capture_root       = $capture_bundle_dir . '/capture';
$capture_request    = $capture_bundle_dir . '/request.json';
mkdir( $capture_root . '/media', 0777, true );
mkdir( $capture_root . '/website/media', 0777, true );
file_put_contents( $capture_root . '/capture-receipt.json', wp_json_encode( array( 'schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website' ) ) );
file_put_contents( $capture_root . '/media/mark.svg', '<svg/>' );
file_put_contents( $capture_root . '/website/media/mark.svg', '<svg/>' );
file_put_contents( $capture_root . '/website/index.html', '<h1>Captured</h1><img src="media/mark.svg">' );
file_put_contents( $capture_request, wp_json_encode( array( 'operation' => 'plan', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:capture' ) ) ) );
$flags            = array( 'request' => $capture_request );
$capture_input    = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$resolved_capture = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:capture', 'files' );
$capture_paths    = array_column( $resolved_capture['source']['files'] ?? array(), 'path' );
sort( $capture_paths );
$assert( is_array( $capture_input ) && array( 'index.html', 'media/mark.svg' ) === $capture_paths, 'request-bundle-capture-root-imports-its-declared-website-root' );
$capture_runtime = static_site_importer_source_runtime( is_array( $resolved_capture ) ? $resolved_capture['source'] : array(), $resolved_capture['payload_reader'] ?? null );
$assert( is_array( $capture_runtime ) && ! is_wp_error( Static_Site_Importer_Portable_Source_Manifest::project( $capture_runtime['artifact'], $resolved_capture['payload_reader'] ) ), 'request-bundle-capture-root-has-no-duplicate-transport-paths' );
file_put_contents( $capture_root . '/capture-receipt.json', wp_json_encode( array( 'schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => '../outside' ) ) );
$staged_root    = $capture_bundle_dir . '/staged';
$staged_request = $capture_bundle_dir . '/staged-request.json';
mkdir( $staged_root . '/media', 0777, true );
file_put_contents( $staged_root . '/capture-receipt.json', wp_json_encode( array( 'schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website' ) ) );
file_put_contents( $staged_root . '/media/mark.svg', '<svg/>' );
file_put_contents( $staged_root . '/index.html', '<h1>Staged</h1><img src="media/mark.svg">' );
file_put_contents( $staged_request, wp_json_encode( array( 'operation' => 'plan', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:staged', 'metadata' => array( 'reports' => array( 'capture-receipt.json' ) ) ) ) ) );
$flags           = array( 'request' => $staged_request );
$staged_input    = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$resolved_staged = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:staged', 'files' );
$staged_paths    = array_column( $resolved_staged['source']['files'] ?? array(), 'path' );
sort( $staged_paths );
$assert( is_array( $staged_input ) && array( 'capture-receipt.json', 'index.html', 'media/mark.svg' ) === $staged_paths, 'request-bundle-declared-capture-receipt-keeps-the-staged-artifact-root' );
$escaped_capture = Static_Site_Importer_Request_Bundle::prepare( array( 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:capture' ) ), $capture_request );
$assert( is_wp_error( $escaped_capture ) && 'static_site_importer_cli_capture_website_root_invalid' === $escaped_capture->get_error_code(), 'request-bundle-capture-root-rejects-escaping-website-root' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $capture_bundle_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
	$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
}
rmdir( $capture_bundle_dir );

$report_bundle_dir  = sys_get_temp_dir() . '/ssi-report-request-bundle-' . bin2hex( random_bytes( 6 ) );
$report_source      = $report_bundle_dir . '/report-source';
$report_request     = $report_bundle_dir . '/request.json';
mkdir( $report_source, 0777, true );
file_put_contents( $report_source . '/index.html', '<h1>Home</h1>' );
file_put_contents( $report_source . '/scroll-states.json', '{"pages":[]}' );
file_put_contents(
	$report_request,
	wp_json_encode(
		array(
			'operation' => 'plan',
			'source'    => array(
				'type'     => 'files',
				'ref'      => 'request-bundle:report-source',
				'metadata' => array( 'reports' => array( 'scroll-states.json' ) ),
			),
		)
	)
);
$flags           = array( 'request' => $report_request );
$report_input    = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$resolved_report = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:report-source', 'files' );
$assert( is_array( $report_input ) && array( 'scroll-states.json' ) === ( $resolved_report['source']['metadata']['reports'] ?? null ), 'request-bundle-preserves-declared-report-paths' );
$report_runtime = static_site_importer_source_runtime( is_array( $resolved_report ) ? $resolved_report['source'] : array(), $resolved_report['payload_reader'] ?? null );
$report_paths   = is_array( $report_runtime ) ? array_column( $report_runtime['artifact']['files'] ?? array(), 'path' ) : array();
$assert( array( 'website/index.html', 'scroll-states.json' ) === $report_paths, 'request-bundle-keeps-declared-reports-at-artifact-root' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $report_bundle_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
	$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
}
rmdir( $report_bundle_dir );

$figma_source = $bundle_dir . '/design.fig';
file_put_contents( $figma_source, 'figma bytes' );
$figma_bundle_input = Static_Site_Importer_Request_Bundle::prepare(
	array( 'source' => array( 'type' => 'figma', 'ref' => 'request-bundle:design.fig' ) ),
	$bundle_request
);
$resolved_figma = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:design.fig', 'figma' );
$assert( is_array( $figma_bundle_input ) && realpath( $figma_source ) === ( $resolved_figma['source']['figma_file']['staged_path'] ?? '' ), 'request-bundle-registers-figma-source' );
$bundle_step = static_site_importer_cli_write_step_request( $bundle_input );
$assert( is_string( $bundle_step ) && $bundle_real_dir === dirname( $bundle_step ), 'request-bundle-keeps-fresh-runtime-adjacent' );
if ( is_string( $bundle_step ) ) {
	unlink( $bundle_step );
}
$traversal = Static_Site_Importer_Request_Bundle::path( $bundle_request, 'request-bundle:../source' );
$assert( is_wp_error( $traversal ) && 'static_site_importer_cli_request_bundle_invalid' === $traversal->get_error_code(), 'request-bundle-rejects-traversal' );
$missing_source = Static_Site_Importer_Request_Bundle::path( $bundle_request, 'request-bundle:missing' );
$assert( is_wp_error( $missing_source ), 'request-bundle-rejects-missing-source' );
$bundle_link = $bundle_dir . '/linked';
symlink( $bundle_source, $bundle_link );
$linked_source = Static_Site_Importer_Request_Bundle::path( $bundle_request, 'request-bundle:linked' );
$assert( is_wp_error( $linked_source ), 'request-bundle-rejects-symlink' );
unlink( $bundle_link );
unlink( $figma_source );
unlink( $bundle_source . '/' . Static_Site_Importer_Portable_Source_Manifest::FILENAME );
unlink( $bundle_source . '/index.html' );
unlink( $bundle_source . '/' . $word_path );
rmdir( $bundle_source . '/_files/ugd' );
rmdir( $bundle_source . '/_files' );
rmdir( $bundle_source );
unlink( $bundle_request );
rmdir( $bundle_dir );

$cursor_bundle_dir = sys_get_temp_dir() . '/ssi-cursor-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $cursor_bundle_dir . '/assets', 0777, true );
$cursor_bundle_dir = realpath( $cursor_bundle_dir );
try {
	$cursor_bytes = file_get_contents( __DIR__ . '/fixtures/cursor.cur' );
	file_put_contents( $cursor_bundle_dir . '/index.html', '<main style="cursor:url(assets/pointer.cur),pointer">Cursor</main>' );
	file_put_contents( $cursor_bundle_dir . '/assets/pointer.cur', $cursor_bytes );
	$cursor_bundle = Static_Site_Importer_Request_Bundle::files( $cursor_bundle_dir );
	$cursor_files  = is_array( $cursor_bundle ) ? array_column( $cursor_bundle['files'], null, 'path' ) : array();
	$assert( isset( $cursor_files['index.html'], $cursor_files['assets/pointer.cur'] ), 'request-bundle-retains-static-cursor-assets' );
	if ( isset( $cursor_files['assets/pointer.cur'] ) ) {
		$assert( $cursor_bytes === $cursor_bundle['payload_reader']->read( $cursor_files['assets/pointer.cur']['payload_reference'] ), 'request-bundle-preserves-cursor-bytes' );
	}
	file_put_contents( $cursor_bundle_dir . '/assets/pointer.cur.php', '<?php echo "unsafe";' );
	$executable_bundle = $admit_bundle( $cursor_bundle_dir );
	$assert( $left_out( $executable_bundle, Static_Site_Importer_Content_Policy::PAGE_DROPPED, 'website/assets/pointer.cur.php' ) && array( 'website/assets/pointer.cur', 'website/index.html' ) === array_column( $executable_bundle['artifact']['files'], 'path' ), 'request-bundle-drops-executable-cursor-suffix-and-keeps-the-cursor' );
} finally {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $cursor_bundle_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
		$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $cursor_bundle_dir );
}

$bounded_bundle_dir = sys_get_temp_dir() . '/ssi-bounded-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $bounded_bundle_dir );
$inline_styles  = str_repeat( '<style>.bounded{display:grid}</style>', 9 );
$inline_scripts = str_repeat( '<script>document.documentElement.dataset.ready="true"</script>', 2 );
file_put_contents( $bounded_bundle_dir . '/index.html', $inline_styles . $inline_scripts . '<h1>Bounded</h1>' );
for ( $index = 0; $index < 500; ++$index ) {
	file_put_contents( $bounded_bundle_dir . '/asset-' . $index . '.css', 'a{}' );
}
// Media the compiler never opens is reserved on its own file budget, so a
// capture whose images push the total past the 5,000 parsed-file limit fits.
for ( $index = 0; $index < 4600; ++$index ) {
	file_put_contents( $bounded_bundle_dir . '/photo-' . $index . '.jpg', 'x' );
}
$bounded_bundle = Static_Site_Importer_Request_Bundle::files( $bounded_bundle_dir );
$assert( is_array( $bounded_bundle ) && 5101 === count( $bounded_bundle['files'] ?? array() ), 'request-bundle-retains-files-above-compiler-default' );
$assert(
	array(
		'max_files'              => 503,
		'max_media_files'        => 4600,
		'max_file_bytes'         => 10485760,
		'max_total_bytes'        => 335544320,
		'max_media_file_bytes'   => 104857600,
		'max_media_total_bytes'  => 1073741824,
		'max_report_file_bytes'  => 33554432,
		'max_report_total_bytes' => 67108864,
	) === ( $bounded_bundle['compiler_limits'] ?? null ),
	'request-bundle-reserves one file per distinct inline style and script body'
);
foreach ( scandir( $bounded_bundle_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $bounded_bundle_dir . '/' . $entry );
	}
}
rmdir( $bounded_bundle_dir );

$export_bundle_dir = sys_get_temp_dir() . '/ssi-export-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $export_bundle_dir );
try {
	$export_source_dir          = $export_bundle_dir . '/export-source';
	$export_request             = $export_bundle_dir . '/request.json';
	$export_stylesheet_content  = 'main{color:#123456}';
	$export_stylesheet_path     = 'assets/export-' . hash( 'sha256', $export_stylesheet_content ) . '.css';
	mkdir( $export_source_dir . '/assets', 0777, true );
	file_put_contents( $export_source_dir . '/' . $export_stylesheet_path, $export_stylesheet_content );
	for ( $index = 0; $index < 186; ++$index ) {
		$path    = 0 === $index ? 'index.html' : 'practice-' . $index . '/index.html';
		$dirname = dirname( $path );
		if ( '.' !== $dirname ) {
			mkdir( $export_source_dir . '/' . $dirname, 0777, true );
		}
		// This is the one remaining unsafe-inline author stylesheet in the export.
		file_put_contents( $export_source_dir . '/' . $path, '<html><head><link rel="stylesheet" href="/' . $export_stylesheet_path . '">' . ( 0 === $index ? '<style>main{display:grid}</style>' : '' ) . '</head><body><main><h1>Export ' . $index . '</h1></main></body></html>' );
	}
	file_put_contents( $export_request, wp_json_encode( array( 'operation' => 'plan', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:export-source' ) ) ) );
	$flags           = array( 'request' => $export_request );
	$export_input    = Static_Site_Importer_Import_Command::prepare_request(
		Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
		$flags
	);
	$export_resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:export-source', 'files' );
	$export_runtime  = is_array( $export_resolved ) ? static_site_importer_source_runtime( $export_resolved['source'], $export_resolved['payload_reader'] ) : new WP_Error( 'static_site_importer_cli_request_bundle_invalid' );
	$export_artifact = is_array( $export_runtime ) ? $export_runtime['artifact'] : array();
	$export_reader   = is_array( $export_resolved ) ? $export_resolved['payload_reader'] : null;
	$export_files    = is_array( $export_artifact['files'] ?? null ) ? $export_artifact['files'] : array();
	$assert( is_array( $export_input ) && 187 === count( $export_files ) && 187 === count( array_filter( $export_files, static fn( array $file ): bool => isset( $file['payload_reference'] ) && ! isset( $file['content'] ) ) ), 'export-request-bundle-resolver-hands-canonical-payload-references-to-ssi-source-runtime' );
	$assert( 188 === ( $export_artifact['compiler_limits']['max_files'] ?? 0 ), 'export-request-bundle-resolver-hands-exact-compiler-limits-through-ssi-source-runtime' );

	$export_compiler   = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
	$export_shared     = $export_compiler->prepareShared( $export_artifact, $export_reader );
	$export_page_plans = $export_compiler->preparePages( $export_artifact, $export_shared, $export_reader );
	$export_result     = $export_compiler->compose( $export_shared, $export_page_plans, $export_reader )->toArray();
	$export_plan        = $export_result['source_reports']['wordpress_site_plan'] ?? array();
	$export_diagnostics = $export_result['source_reports']['wordpress_site_plan_diagnostics'] ?? array();
	$export_assets      = $export_plan['assets'] ?? array();
	$assert( 186 === count( $export_plan['pages'] ?? array() ), 'locked-transformer-compiles-every-export-page-through-referenced-request-bundle-path' );
	$assert( array() === array_filter( $export_diagnostics, static fn( array $diagnostic ): bool => 'file_limit_exceeded' === ( $diagnostic['code'] ?? '' ) ), 'locked-transformer-does-not-truncate-export-export-at-request-bundle-compiler-limit' );
	// The shared stylesheet's colour becomes the theme's contrast token, and
	// every page binds to that token rather than repeating the literal.
	$export_palette           = array_column( $export_plan['theme']['design_system']['palette'] ?? array(), 'color', 'slug' );
	$export_pages_with_styles = count( array_filter( $export_plan['pages'] ?? array(), static fn( array $page ): bool => str_contains( (string) ( $page['canonical_block_markup'] ?? '' ), 'has-contrast-color' ) ) );
	$assert( '#123456' === ( $export_palette['contrast'] ?? null ), 'locked-transformer-derives-the-shared-linked-stylesheet-colour-as-a-design-token' );
	$assert( 186 === $export_pages_with_styles, 'locked-transformer-applies-the-shared-linked-stylesheet-to-every-export-document-' . $export_pages_with_styles );
	$assert( 1 === count( array_filter( $export_assets, static fn( array $asset ): bool => 'website/' . $export_stylesheet_path === ( $asset['source_path'] ?? '' ) ) ), 'locked-transformer-keeps-the-reused-linked-content-addressed-stylesheet-as-one-theme-asset' );
	$assert( 1 === count( array_filter( $export_assets, static fn( array $asset ): bool => 'inline-style' === ( $asset['source'] ?? '' ) ) ), 'locked-transformer-materializes-the-remaining-inline-stylesheet' );
} finally {
	if ( is_dir( $export_bundle_dir ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $export_bundle_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $export_bundle_dir );
	}
}

$count_limit_dir = sys_get_temp_dir() . '/ssi-request-bundle-count-' . bin2hex( random_bytes( 6 ) );
mkdir( $count_limit_dir );
for ( $index = 0; $index <= 5000; ++$index ) {
	file_put_contents( $count_limit_dir . '/asset-' . $index . '.css', '' );
}
$count_limit = Static_Site_Importer_Request_Bundle::files( $count_limit_dir );
$assert( is_wp_error( $count_limit ) && 'static_site_importer_cli_request_bundle_file_limit_exceeded' === $count_limit->get_error_code(), 'request-bundle-rejects-file-count-over-hard-boundary' );
foreach ( scandir( $count_limit_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $count_limit_dir . '/' . $entry );
	}
}
rmdir( $count_limit_dir );

// The reservation has to track what Blocks Engine actually expands. Blocks that
// expand into nothing still consumed budget, which rejected captures that fit.
$expansion_dir  = sys_get_temp_dir() . '/ssi-inline-expansion-' . bin2hex( random_bytes( 6 ) );
mkdir( $expansion_dir );
$expansion_page = $expansion_dir . '/index.html';
file_put_contents(
	$expansion_page,
	'<html><head>'
	. '<style></style><style>   </style><style type="text/css"></style>'
	. '<style type="text/plain">.skipped{color:red}</style>'
	. '<style type="text/css">.kept{color:blue}</style>'
	. '<script src="vendor.js"></script>'
	. '<script type="application/json">{"skipped":true}</script>'
	. '<script></script>'
	. '<script type="text/javascript">console.log(1);</script>'
	. '</head><body></body></html>'
);
$assert( 2 === count( Static_Site_Importer_Request_Bundle::inline_expansion_keys( $expansion_page ) ), 'inline-expansion-reserves-only-blocks-blocks-engine-expands' );

// A document with no expandable stylesheet still reserves one slot, because
// spacing authored on <body> is carried as generated CSS.
file_put_contents( $expansion_page, '<html><head><style></style></head><body style="margin:3rem"></body></html>' );
$assert( 1 === count( Static_Site_Importer_Request_Bundle::inline_expansion_keys( $expansion_page ) ), 'inline-expansion-keeps-a-slot-for-generated-body-spacing-css' );

// A page that expands into nothing reserves nothing.
file_put_contents( $expansion_page, '<html><head><style></style><script src="vendor.js"></script></head><body></body></html>' );
$assert( 0 === count( Static_Site_Importer_Request_Bundle::inline_expansion_keys( $expansion_page ) ), 'inline-expansion-reserves-nothing-for-a-page-that-expands-into-nothing' );

// A capture whose pages are dense with non-expanding blocks must be accepted.
unlink( $expansion_page );
for ( $index = 0; $index < 40; ++$index ) {
	file_put_contents(
		$expansion_dir . '/page-' . $index . '.html',
		'<html><head>' . str_repeat( '<style></style>', 60 ) . '<style type="text/css">.a{color:red}</style></head><body></body></html>'
	);
}
$expansion_bundle = Static_Site_Importer_Request_Bundle::files( $expansion_dir );
$assert( ! is_wp_error( $expansion_bundle ), 'request-bundle-accepts-pages-dense-with-non-expanding-blocks' );
// Blocks Engine content-addresses expansions: one stylesheet body repeated on
// every page is one generated file, not one per page.
$assert( is_array( $expansion_bundle ) && 41 === ( $expansion_bundle['compiler_limits']['max_files'] ?? 0 ), 'request-bundle-reserves-one-expansion-per-distinct-inline-body' );
foreach ( scandir( $expansion_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $expansion_dir . '/' . $entry );
	}
}
rmdir( $expansion_dir );

$file_limit_dir = sys_get_temp_dir() . '/ssi-request-bundle-file-' . bin2hex( random_bytes( 6 ) );
mkdir( $file_limit_dir );
$file_limit_handle = fopen( $file_limit_dir . '/asset.css', 'w' );
ftruncate( $file_limit_handle, 10485761 );
fclose( $file_limit_handle );
$file_limit = Static_Site_Importer_Request_Bundle::files( $file_limit_dir );
$assert( is_wp_error( $file_limit ) && 'static_site_importer_cli_request_bundle_file_too_large' === $file_limit->get_error_code(), 'request-bundle-rejects-file-bytes-over-hard-boundary' );
$assert( str_contains( $file_limit->get_error_message(), '10 MiB' ), 'request-bundle-parsed-file-rejection-message-reports-the-parse-limit-it-exceeded' );
unlink( $file_limit_dir . '/asset.css' );
rmdir( $file_limit_dir );

// A binary media file the compiler only copies, never parses, gets a far
// wider per-file ceiling than a parsed source — comfortably past the old
// flat 10 MiB cap, and still nowhere near the 256 MiB aggregate budget.
$media_bundle_dir = sys_get_temp_dir() . '/ssi-request-bundle-media-' . bin2hex( random_bytes( 6 ) );
mkdir( $media_bundle_dir );
$media_bundle_dir  = realpath( $media_bundle_dir );
$media_clip_handle = fopen( $media_bundle_dir . '/clip.mp4', 'w' );
ftruncate( $media_clip_handle, 13600000 );
fclose( $media_clip_handle );
$media_bundle = Static_Site_Importer_Request_Bundle::files( $media_bundle_dir );
$media_files  = is_array( $media_bundle ) ? array_column( $media_bundle['files'], null, 'path' ) : array();
$assert( ! is_wp_error( $media_bundle ) && isset( $media_files['clip.mp4'] ) && 13600000 === $media_files['clip.mp4']['payload_reference']['bytes'], 'request-bundle-accepts-a-media-file-above-the-old-flat-per-file-cap-when-the-aggregate-budget-allows' );
$media_admission = $admit_bundle( $media_bundle_dir );
$assert( is_array( $media_admission ) && array( 'website/clip.mp4' ) === array_column( $media_admission['artifact']['files'], 'path' ), 'content-policy-uses-the-media-ceiling-for-reference-backed-media' );
unlink( $media_bundle_dir . '/clip.mp4' );
rmdir( $media_bundle_dir );

// A PARSED file (HTML) above the parse-oriented cap is still rejected — the
// wider ceiling only applies to opaque binaries the compiler copies, not to
// documents it converts to blocks.
$parsed_over_cap_dir = sys_get_temp_dir() . '/ssi-request-bundle-parsed-' . bin2hex( random_bytes( 6 ) );
mkdir( $parsed_over_cap_dir );
file_put_contents( $parsed_over_cap_dir . '/index.html', '<html><body>' . str_repeat( 'a', 10485761 ) . '</body></html>' );
$parsed_over_cap = Static_Site_Importer_Request_Bundle::files( $parsed_over_cap_dir );
$assert( is_wp_error( $parsed_over_cap ) && 'static_site_importer_cli_request_bundle_file_too_large' === $parsed_over_cap->get_error_code(), 'request-bundle-still-rejects-a-parsed-html-file-above-the-parse-cap' );
$assert( str_contains( $parsed_over_cap->get_error_message(), '10 MiB' ), 'request-bundle-parsed-html-rejection-message-reports-the-parse-limit' );
unlink( $parsed_over_cap_dir . '/index.html' );
rmdir( $parsed_over_cap_dir );

// Media the compiler never opens no longer spends the budget that bounds what
// it parses. A photography portfolio (runs r26/r36) projects 9.9 MiB of text beside
// 336.5 MiB of Pixieset srcset candidates, and used to be refused outright on
// the 256 MiB aggregate: 270 MiB of media beside a page is now admitted whole.
$media_aggregate_dir = sys_get_temp_dir() . '/ssi-request-bundle-media-aggregate-' . bin2hex( random_bytes( 6 ) );
mkdir( $media_aggregate_dir );
$media_aggregate_dir = realpath( $media_aggregate_dir );
file_put_contents( $media_aggregate_dir . '/index.html', '<main><img src="hero-0.jpg" alt="Hero"></main>' );
for ( $index = 0; $index < 6; ++$index ) {
	$hero_handle = fopen( $media_aggregate_dir . '/hero-' . $index . '.jpg', 'w' );
	ftruncate( $hero_handle, 47185920 );
	fclose( $hero_handle );
}
$media_aggregate = Static_Site_Importer_Request_Bundle::files( $media_aggregate_dir );
$assert( ! is_wp_error( $media_aggregate ) && 7 === count( $media_aggregate['files'] ?? array() ), 'request-bundle-admits-media-past-the-aggregate-budget-for-parsed-sources' );
foreach ( scandir( $media_aggregate_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $media_aggregate_dir . '/' . $entry );
	}
}
rmdir( $media_aggregate_dir );


// An image-heavy capture (run r65) is refused for a capture report, not for its
// pages: asset-evidence.json is 10,666,142 bytes (10.17 MiB) beside a 47 MB
// website tree with no oversized file in it. A declared capture report is
// evidence about the capture, not page source the compiler converts, so it is
// bounded on its own budget and the capture is admitted whole.
$report_dir = sys_get_temp_dir() . '/ssi-request-bundle-report-' . bin2hex( random_bytes( 6 ) );
mkdir( $report_dir . '/website', 0777, true );
$report_dir = realpath( $report_dir );
$declared_reports = array( 'capture-receipt.json', 'asset-evidence.json' );
file_put_contents( $report_dir . '/website/index.html', '<main><h1>Ghestilistes</h1></main>' );
file_put_contents( $report_dir . '/capture-receipt.json', '{"schema":"blocks-engine-capture/capture-receipt/v1"}' );
file_put_contents( $report_dir . '/asset-evidence.json', '{"assets":"' . str_repeat( 'x', 10666142 - 13 ) . '"}' );
$report_bundle = Static_Site_Importer_Request_Bundle::files( $report_dir, $declared_reports );
$report_files  = is_array( $report_bundle ) ? array_column( $report_bundle['files'], null, 'path' ) : array();
$assert( ! is_wp_error( $report_bundle ) && isset( $report_files['asset-evidence.json'] ) && 10666142 === $report_files['asset-evidence.json']['payload_reference']['bytes'], 'request-bundle-admits-a-declared-capture-report-above-the-parse-budget' );
$assert(
	is_array( $report_bundle ) && 33554432 === ( $report_bundle['compiler_limits']['max_report_file_bytes'] ?? null ) && 67108864 === ( $report_bundle['compiler_limits']['max_report_total_bytes'] ?? null ),
	'request-bundle-declares-the-report-budget-to-the-compiler'
);

// The declaration, not the extension or the directory, decides the budget: the
// very same file is still refused as page source when no manifest declares it.
$undeclared_report = Static_Site_Importer_Request_Bundle::files( $report_dir );
$assert( is_wp_error( $undeclared_report ) && 'static_site_importer_cli_request_bundle_file_too_large' === $undeclared_report->get_error_code(), 'request-bundle-still-budgets-an-undeclared-json-file-as-page-source' );

// An oversized optional report does not spend any of the aggregate budget.
$over_report_dir = sys_get_temp_dir() . '/ssi-request-bundle-report-budget-' . bin2hex( random_bytes( 6 ) );
mkdir( $over_report_dir );
$over_report_dir = realpath( $over_report_dir );
file_put_contents( $over_report_dir . '/index.html', '<main>Report budget</main>' );
$over_report_handle = fopen( $over_report_dir . '/asset-evidence.json', 'w' );
ftruncate( $over_report_handle, 33554433 );
fclose( $over_report_handle );
$report_aggregate_handle = fopen( $over_report_dir . '/diagnostics.json', 'w' );
ftruncate( $report_aggregate_handle, 33554432 );
fclose( $report_aggregate_handle );
$over_report = Static_Site_Importer_Request_Bundle::files( $over_report_dir, array( 'asset-evidence.json', 'diagnostics.json' ) );
$assert( is_array( $over_report ) && array( 'diagnostics.json', 'index.html' ) === array_column( $over_report['files'], 'path' ), 'request-bundle-keeps-source-after-skipping-an-oversized-optional-report' );

// Aggregate refusals name the full total and budget, not a per-file remainder.
$report_aggregate_handle = fopen( $over_report_dir . '/asset-evidence.json', 'w' );
ftruncate( $report_aggregate_handle, 33554432 );
fclose( $report_aggregate_handle );
$report_overflow_handle = fopen( $over_report_dir . '/cleanup-evidence.json', 'w' );
ftruncate( $report_overflow_handle, 1 );
fclose( $report_overflow_handle );
$report_aggregate = Static_Site_Importer_Request_Bundle::files( $over_report_dir, array( 'asset-evidence.json', 'diagnostics.json', 'cleanup-evidence.json' ) );
$assert( is_wp_error( $report_aggregate ) && 'static_site_importer_cli_request_bundle_report_total_too_large' === $report_aggregate->get_error_code(), 'request-bundle-rejects-the-report-aggregate-independently' );
$assert( is_wp_error( $report_aggregate ) && str_contains( $report_aggregate->get_error_message(), '67108865 bytes' ) && str_contains( $report_aggregate->get_error_message(), '64 MiB aggregate report budget' ), 'request-bundle-report-aggregate-rejection-reports-total-and-budget' );
foreach ( scandir( $over_report_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $over_report_dir . '/' . $entry );
	}
}
rmdir( $over_report_dir );

// A declared report never loosens the budget for the pages beside it: the same
// capture with an oversized page source is still refused on the parse budget.
$report_source_handle = fopen( $report_dir . '/website/huge.html', 'w' );
ftruncate( $report_source_handle, 10485761 );
fclose( $report_source_handle );
$report_source = Static_Site_Importer_Request_Bundle::files( $report_dir, $declared_reports );
$assert( is_wp_error( $report_source ) && 'static_site_importer_cli_request_bundle_file_too_large' === $report_source->get_error_code(), 'request-bundle-still-refuses-oversized-page-source-beside-a-declared-report' );
$assert( str_contains( $report_source->get_error_message(), '10 MiB' ), 'request-bundle-page-source-rejection-beside-a-report-still-reports-the-parse-limit' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $report_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $report_item ) {
	$report_item->isDir() ? rmdir( $report_item->getPathname() ) : unlink( $report_item->getPathname() );
}
rmdir( $report_dir );

// A realistic box-tree capture must pass the public request path, admission,
// and compiler normalization, not just the filesystem scanner.
$large_capture = sys_get_temp_dir() . '/ssi-scaled-reports-' . bin2hex( random_bytes( 6 ) );
mkdir( $large_capture . '/large-source/website', 0777, true );
mkdir( $large_capture . '/large-source/box-tree' );
$large_reports = array();
for ( $route = 0; $route < 110; ++$route ) {
	file_put_contents( $large_capture . '/large-source/website/route-' . $route . '.html', '<main>Route ' . $route . '</main>' );
	$large_reports[] = 'box-tree/route-' . $route . '.json';
	file_put_contents( $large_capture . '/large-source/box-tree/route-' . $route . '.json', '{"nodes":"' . str_repeat( 'x', 681564 ) . '"}' );
}
$large_request = $large_capture . '/request.json';
file_put_contents( $large_request, wp_json_encode( array( 'operation' => 'plan', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:large-source', 'metadata' => array( 'reports' => $large_reports ) ) ) ) );
$flags       = array( 'request' => $large_request );
$large_input = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_array( $large_input ), 'large-capture-public-request-admitted: ' . ( is_wp_error( $large_input ) ? $large_input->get_error_code() . ': ' . $large_input->get_error_message() : get_debug_type( $large_input ) ) );
$large_resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:large-source', 'files' );
$assert( is_array( $large_resolved ), 'large-capture-reference-resolves: ' . ( is_wp_error( $large_resolved ) ? $large_resolved->get_error_code() . ': ' . $large_resolved->get_error_message() : get_debug_type( $large_resolved ) ) );
if ( is_array( $large_resolved ) ) {
	$large_runtime = static_site_importer_source_runtime( $large_resolved['source'], $large_resolved['payload_reader'] ?? null );
	$assert( is_array( $large_runtime ), 'large-capture-runtime-admitted: ' . ( is_wp_error( $large_runtime ) ? $large_runtime->get_error_code() . ': ' . $large_runtime->get_error_message() : get_debug_type( $large_runtime ) ) );
	if ( is_array( $large_runtime ) ) {
		$assert( 220 === count( $large_runtime['artifact']['files'] ), 'large-capture-retains-all-routes-and-reports' );
		$large_admission = Static_Site_Importer_Content_Policy::admit_artifact( $large_runtime['artifact'], $large_resolved['payload_reader'] );
		$assert( is_array( $large_admission ) && 220 === count( $large_admission['artifact']['files'] ), 'large-capture-content-policy-admits-all-reports' );
		$large_rest_artifact = $large_runtime['artifact'];
		unset( $large_rest_artifact['compiler_limits'] );
		$large_rest_admission = Static_Site_Importer_Content_Policy::admit_artifact( $large_rest_artifact, $large_resolved['payload_reader'] );
		$assert( is_array( $large_rest_admission ) && 134217728 === $large_rest_admission['artifact']['compiler_limits']['max_report_total_bytes'], 'artifact-admission-without-cli-limits-receives-scaled-report-budget' );
		$large_normalized = ( new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer() )->normalize( $large_runtime['artifact'], $large_resolved['payload_reader'] );
		$assert( 220 === count( $large_normalized['files'] ?? array() ), 'large-capture-compiler-normalizer-retains-all-reports' );
	}
}
// Stay below the per-file cap but exceed the scaled 128 MiB hard bound.
foreach ( $large_reports as $large_report ) {
	$large_handle = fopen( $large_capture . '/large-source/' . $large_report, 'w' );
	ftruncate( $large_handle, 1300000 );
	fclose( $large_handle );
}
$flags          = array( 'request' => $large_request );
$large_overflow = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_wp_error( $large_overflow ) && 'static_site_importer_cli_request_bundle_report_total_too_large' === $large_overflow->get_error_code(), 'large-capture-public-request-rejects-scaled-aggregate' );
$assert( is_wp_error( $large_overflow ) && str_contains( $large_overflow->get_error_message(), '143000000 bytes' ) && str_contains( $large_overflow->get_error_message(), '128 MiB aggregate report budget' ), 'large-capture-aggregate-error-names-full-total-and-scaled-budget' );
$assert( 83886080 === Static_Site_Importer_Request_Bundle::limits( 20 )['max_report_total_bytes'], 'report-budget-scales-per-route-before-hard-ceiling' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $large_capture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $large_item ) {
	$large_item->isDir() ? rmdir( $large_item->getPathname() ) : unlink( $large_item->getPathname() );
}
rmdir( $large_capture );

// Blocks Engine hydrates a declared report too, so the two sides must agree on
// the budget that bounds it, exactly as they agree on the read-source rule.
$assert( Static_Site_Importer_Request_Bundle::declared_reports( array( './asset-evidence.json', '../escape.json', '/abs.json', 42 ) ) === array( 'asset-evidence.json' => true ), 'request-bundle-reads-the-report-declaration-as-safe-relative-paths-only' );
$artifact_path_class = 'Automattic\\BlocksEngine\\PhpTransformer\\Path\\ArtifactPath';
if ( class_exists( $artifact_path_class ) ) {
	foreach ( array( './asset-evidence.json', '../escape.json', '/abs.json', 'reports//a.json', 'asset-evidence.json' ) as $declared_path ) {
		$blocks_engine_path = (string) $artifact_path_class::safeRelativePath( $declared_path );
		$assert(
			array_keys( Static_Site_Importer_Request_Bundle::declared_reports( array( $declared_path ) ) ) === ( '' === $blocks_engine_path ? array() : array( $blocks_engine_path ) ),
			'request-bundle-tracks-the-blocks-engine-report-declaration-rule-for-' . $declared_path
		);
	}
}

// The two budgets can only stay coherent if SSI and Blocks Engine agree on
// which sources the compiler reads. Every extension Blocks Engine hydrates
// behind a payload reference must be a read source here, or SSI would wave
// through a file Blocks Engine then refuses on its own source-read budget.
// The list is the engine's own, so a type it adds is checked here at once.
$normalizer_class = 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactNormalizer';
$assert( class_exists( $normalizer_class ) && ( new ReflectionClass( $normalizer_class ) )->hasConstant( 'REFERENCE_TEXT_EXTENSIONS' ), 'blocks-engine-declares-the-sources-it-reads' );
foreach ( constant( $normalizer_class . '::REFERENCE_TEXT_EXTENSIONS' ) as $extension ) {
	if ( ! Static_Site_Importer_Content_Policy::is_static_path( 'source.' . $extension ) ) {
		// Never reaches a budget: a non-static source is refused outright.
		continue;
	}
	$assert( Static_Site_Importer_Request_Bundle::is_read_source( 'source.' . $extension ), 'request-bundle-budgets-' . $extension . '-as-a-read-source' );
}
foreach ( array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'webm', 'mp3', 'wav', 'ogg', 'pdf', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'ico', 'cur', 'bmp' ) as $extension ) {
	$assert( ! Static_Site_Importer_Request_Bundle::is_read_source( 'media.' . $extension ), 'request-bundle-budgets-' . $extension . '-as-media' );
}

// The wider media ceiling never loosens the static-content decision: a
// large file with a disallowed extension is still left out at admission,
// however far under the media ceiling it is.
$executable_media_dir = sys_get_temp_dir() . '/ssi-request-bundle-executable-media-' . bin2hex( random_bytes( 6 ) );
mkdir( $executable_media_dir );
$executable_media_handle = fopen( $executable_media_dir . '/clip.mp4.php', 'w' );
ftruncate( $executable_media_handle, 13600000 );
fclose( $executable_media_handle );
$executable_media = $admit_bundle( realpath( $executable_media_dir ) );
$assert( $left_out( $executable_media, Static_Site_Importer_Content_Policy::PAGE_DROPPED, 'website/clip.mp4.php' ), 'request-bundle-wider-media-ceiling-does-not-loosen-the-static-content-decision' );
unlink( $executable_media_dir . '/clip.mp4.php' );
rmdir( $executable_media_dir );

$redirects_bundle_dir = sys_get_temp_dir() . '/ssi-redirects-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $redirects_bundle_dir );
$redirects_bundle_dir = realpath( $redirects_bundle_dir );
file_put_contents( $redirects_bundle_dir . '/index.html', '<main>Home</main>' );
file_put_contents( $redirects_bundle_dir . '/_redirects', "/blog.html  /blog/index.html  301\n" );
$redirects_bundle = Static_Site_Importer_Request_Bundle::files( $redirects_bundle_dir );
$redirects_files  = is_array( $redirects_bundle ) ? array_column( $redirects_bundle['files'], 'path' ) : array();
$assert( is_array( $redirects_bundle ) && in_array( '_redirects', $redirects_files, true ), 'request-bundle-accepts-root-redirects-manifest' );
file_put_contents( $redirects_bundle_dir . '/evil', 'payload' );
$evil_bundle = $admit_bundle( $redirects_bundle_dir );
$assert( $left_out( $evil_bundle, Static_Site_Importer_Content_Policy::FILE_SKIPPED, 'website/evil' ) && in_array( 'website/_redirects', array_column( $evil_bundle['artifact']['files'], 'path' ), true ), 'request-bundle-skips-extensionless-evil-beside-redirects' );
unlink( $redirects_bundle_dir . '/evil' );
mkdir( $redirects_bundle_dir . '/nested' );
file_put_contents( $redirects_bundle_dir . '/nested/_redirects', "/a /b 301\n" );
$nested_redirects = $admit_bundle( $redirects_bundle_dir );
$assert( $left_out( $nested_redirects, Static_Site_Importer_Content_Policy::FILE_SKIPPED, 'website/nested/_redirects' ), 'request-bundle-skips-nested-redirects-manifest' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $redirects_bundle_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $redirects_item ) {
	$redirects_item->isDir() ? rmdir( $redirects_item->getPathname() ) : unlink( $redirects_item->getPathname() );
}

// A file left out of a source tree is named in its finding, so the operator
// can find it in a large bundle.
$named_bundle_dir = sys_get_temp_dir() . '/ssi-named-rejection-request-bundle-' . bin2hex( random_bytes( 6 ) );
mkdir( $named_bundle_dir . '/assets', 0777, true );
$named_bundle_dir = realpath( $named_bundle_dir );
file_put_contents( $named_bundle_dir . '/index.html', '<link rel="stylesheet" href="assets/site.scss"><main>Home</main>' );
file_put_contents( $named_bundle_dir . '/assets/site.scss', 'body{margin:0}' );
$named_rejection = $admit_bundle( $named_bundle_dir );
$assert( $left_out( $named_rejection, Static_Site_Importer_Content_Policy::FILE_SKIPPED, 'website/assets/site.scss' ), 'request-bundle-skips-unknown-stylesheet-suffix' );
$assert( is_array( $named_rejection ) && str_contains( (string) ( $named_rejection['findings'][0]['message'] ?? '' ), 'assets/site.scss' ), 'request-bundle-finding-names-the-offending-path' );
unlink( $named_bundle_dir . '/assets/site.scss' );
$oversized_redirects = fopen( $named_bundle_dir . '/_redirects', 'w' );
ftruncate( $oversized_redirects, Static_Site_Importer_Content_Policy::REDIRECTS_MANIFEST_MAX_BYTES + 1 );
fclose( $oversized_redirects );
$oversized_rejection = $admit_bundle( $named_bundle_dir );
$assert( is_wp_error( $oversized_rejection ) && 'static_site_importer_redirects_manifest_too_large' === $oversized_rejection->get_error_code(), 'request-bundle-oversized-redirects-manifest-fails-closed' );
$assert( is_wp_error( $oversized_rejection ) && str_contains( $oversized_rejection->get_error_message(), '_redirects' ) && 'website/_redirects' === ( $oversized_rejection->get_error_data()['path'] ?? null ) && 'redirects_manifest_too_large' === ( $oversized_rejection->get_error_data()['reason_code'] ?? null ), 'request-bundle-oversized-redirects-rejection-names-the-path' );
unlink( $named_bundle_dir . '/_redirects' );
unlink( $named_bundle_dir . '/index.html' );
rmdir( $named_bundle_dir . '/assets' );
rmdir( $named_bundle_dir );
rmdir( $redirects_bundle_dir );

$total_limit_dir = sys_get_temp_dir() . '/ssi-request-bundle-total-' . bin2hex( random_bytes( 6 ) );
mkdir( $total_limit_dir );
for ( $index = 0; $index < 26; ++$index ) {
	$total_limit_handle = fopen( $total_limit_dir . '/asset-' . $index . '.css', 'w' );
	ftruncate( $total_limit_handle, 10485760 );
	fclose( $total_limit_handle );
}
$total_limit = Static_Site_Importer_Request_Bundle::files( $total_limit_dir );
$assert( is_wp_error( $total_limit ) && 'static_site_importer_cli_request_bundle_total_too_large' === $total_limit->get_error_code(), 'request-bundle-rejects-aggregate-bytes-over-hard-boundary' );
// Media beside those parsed sources does not bring the aggregate forward: the
// same 260 MiB of CSS is what refuses the bundle, not the media next to it.
$total_limit_media_handle = fopen( $total_limit_dir . '/clip.mp4', 'w' );
ftruncate( $total_limit_media_handle, 94371840 );
fclose( $total_limit_media_handle );
$total_limit_with_media = Static_Site_Importer_Request_Bundle::files( $total_limit_dir );
$assert( is_wp_error( $total_limit_with_media ) && 'static_site_importer_cli_request_bundle_total_too_large' === $total_limit_with_media->get_error_code(), 'request-bundle-charges-the-parsed-aggregate-to-parsed-sources-alone' );
foreach ( scandir( $total_limit_dir ) as $entry ) {
	if ( '.' !== $entry && '..' !== $entry ) {
		unlink( $total_limit_dir . '/' . $entry );
	}
}
rmdir( $total_limit_dir );

$request_path = tempnam( sys_get_temp_dir(), 'ssi-import-req-' );
file_put_contents(
	$request_path,
	wp_json_encode(
		array(
			'operation' => 'nope',
			'source'    => array(
				'type' => 'html',
				'html' => '<h1>Hi</h1>',
			),
		)
	)
);
$flags         = array( 'request' => $request_path );
$bad_operation = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
unlink( $request_path );
$assert( is_wp_error( $bad_operation ) && 'static_site_importer_invalid_import_operation' === $bad_operation->get_error_code(), 'malformed-operation' );

$html_path = tempnam( sys_get_temp_dir(), 'ssi-import-html-' );
file_put_contents(
	$html_path,
	wp_json_encode(
		array(
			'operation' => 'apply',
			'source'    => array(
				'type'  => 'files',
				'files' => array(
					array(
						'path'    => 'website/index.html',
						'content' => '<h1>Keep out of continuation</h1>',
					),
				),
			),
			'slug'      => 'northwind',
		)
	)
);
$flags       = array( 'request' => $html_path );
$files_input = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
unlink( $html_path );
$assert( is_array( $files_input ) && 'files' === ( $files_input['source']['type'] ?? '' ), 'request-files-source' );

$continued_files = static_site_importer_cli_apply_import_id( $files_input, 'abc' );
$assert( array( 'type' => 'files', 'import_id' => 'abc' ) === ( $continued_files['source'] ?? null ), 'files-continuation-strips-source-bytes' );
$assert( 'northwind' === ( $continued_files['slug'] ?? '' ), 'continuation-preserves-import-options' );

$flags         = array( 'url' => 'https://example.com/', 'slug' => 'example' );
$url_input     = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$continued_url   = static_site_importer_cli_apply_import_id( $url_input, 'url-1' );
$assert(
	array(
		'type'      => 'url',
		'import_id' => 'url-1',
		'url'       => 'https://example.com/',
	) === ( $continued_url['source'] ?? null ),
	'url-continuation-keeps-url'
);

$requests = array();
$queue    = array(
	array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-1',
	),
	array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-1',
	),
	array(
		'success'      => true,
		'continuation' => false,
		'result'       => array( 'theme_slug' => 'northwind' ),
	),
);
$receipt  = Static_Site_Importer_Import_Command::run_host(
	$files_input,
	static function ( array $request ) use ( &$requests, &$queue ): array {
		$requests[] = $request;
		return array_shift( $queue );
	}
);
$assert( 3 === count( $requests ), 'multi-step-runs-three-invocations' );
$assert( isset( $requests[0]['source']['files'] ), 'first-step-keeps-source-bytes' );
$assert( array( 'type' => 'files', 'import_id' => 'opaque-1' ) === ( $requests[1]['source'] ?? null ), 'second-step-is-opaque-continuation' );
$assert( array( 'type' => 'files', 'import_id' => 'opaque-1' ) === ( $requests[2]['source'] ?? null ), 'third-step-is-opaque-continuation' );
$assert( 'static-site-importer/import-cli-receipt/v1' === ( $receipt['schema'] ?? '' ), 'terminal-receipt-schema' );
$assert( 'completed' === ( $receipt['status'] ?? '' ) && 3 === ( $receipt['steps'] ?? 0 ), 'terminal-success-status' );
$assert( true === ( $receipt['response']['success'] ?? false ) && empty( $receipt['response']['continuation'] ), 'terminal-success-has-no-continuation' );

$progress_events = array();
$slow_queue      = array(
	array(
		'success'             => true,
		'continuation'        => true,
		'continuation_reason' => 'run_in_progress',
		'import_id'           => 'durable-slow-run',
		'artifact_run'        => array(
			'phase'    => 'compile_pages',
			'progress' => array( 'page_count' => 34, 'receipt_count' => 12 ),
		),
	),
	array(
		'success'      => true,
		'continuation' => false,
		'result'       => array( 'theme_slug' => 'slow-import' ),
	),
);
$slow_receipt    = Static_Site_Importer_Import_Command::run_host(
	$files_input,
	static function () use ( &$slow_queue, &$progress_events ): array {
		// A synchronous worker starts only after the durable-phase heartbeat is emitted.
		if ( 1 === count( $slow_queue ) && 'heartbeat' !== ( $progress_events[1]['event'] ?? '' ) ) {
			throw new RuntimeException( 'Slow worker started without a heartbeat.' );
		}
		return array_shift( $slow_queue );
	},
	0,
	static function ( array $event ) use ( &$progress_events ): void {
		$progress_events[] = $event;
	},
	'wp static-site-importer import --request=\'/tmp/request.json\' --import-id=<import-id>'
);
$assert( 'completed' === ( $slow_receipt['status'] ?? '' ) && 2 === ( $slow_receipt['steps'] ?? 0 ), 'slow-work-completes-with-one-terminal-receipt' );
$assert( 2 === count( $progress_events ), 'slow-work-emits-continuation-and-heartbeat' );
$assert( 'continuation' === ( $progress_events[0]['event'] ?? '' ) && 'compile_pages' === ( $progress_events[0]['phase'] ?? '' ), 'continuation-projects-durable-phase' );
$assert( 12 === ( $progress_events[0]['completed_units'] ?? -1 ) && 34 === ( $progress_events[0]['total_units'] ?? -1 ), 'continuation-projects-durable-unit-counts' );
$assert( 'heartbeat' === ( $progress_events[1]['event'] ?? '' ) && 'run_in_progress' === ( $progress_events[1]['continuation_reason'] ?? '' ), 'slow-work-heartbeat-precedes-next-synchronous-step' );
$assert( 'wp static-site-importer import --request=\'/tmp/request.json\' --import-id=durable-slow-run' === ( $progress_events[1]['resume_command'] ?? '' ), 'progress-includes-exact-resume-command' );

$interrupted_step = array(
	'success'             => true,
	'continuation'        => true,
	'continuation_reason' => 'deadline_exhausted',
	'import_id'           => 'durable-interrupted-run',
	'artifact_run'        => array(
		'phase'    => 'compile_pages',
		'progress' => array( 'page_count' => 2, 'receipt_count' => 1 ),
	),
);
$resume_requests = array();
$resumed          = Static_Site_Importer_Import_Command::run_host(
	static_site_importer_cli_apply_import_id( $files_input, (string) $interrupted_step['import_id'] ),
	static function ( array $request ) use ( &$resume_requests ): array {
		$resume_requests[] = $request;
		return array( 'success' => true, 'continuation' => false, 'result' => array( 'theme_slug' => 'resumed-import' ) );
	}
);
$assert( 'compile_pages' === ( $interrupted_step['artifact_run']['phase'] ?? '' ) && 1 === ( $interrupted_step['artifact_run']['progress']['receipt_count'] ?? 0 ), 'interruption-keeps-durable-progress' );
$assert( array( 'type' => 'files', 'import_id' => 'durable-interrupted-run' ) === ( $resume_requests[0]['source'] ?? null ), 'interruption-resumes-using-existing-durable-import-id' );
$assert( 'completed' === ( $resumed['status'] ?? '' ) && 1 === ( $resumed['steps'] ?? 0 ), 'interrupted-run-resumes-to-terminal-receipt' );

$lifecycle_requests = array();
$lifecycle_queue    = array(
	array(
		'success'               => true,
		'continuation'          => true,
		'continuation_reason'   => 'dependencies_prepared',
		'import_id'             => 'durable-direct-run',
		'result'                => array(
			'status'                       => 'dependencies_prepared',
			'runtime_lifecycle_checkpoint' => 'checkpoint-1453',
			'fresh_runtime'                => array(
				'request_id'              => 'prepare-request-1453',
				'lifecycle_checkpoint_id' => 'checkpoint-1453',
			),
		),
	),
	array(
		'success'      => true,
		'continuation' => false,
		'result'       => array( 'theme_slug' => 'fresh-runtime' ),
	),
);
$lifecycle_receipt  = Static_Site_Importer_Import_Command::run_host(
	$files_input,
	static function ( array $request ) use ( &$lifecycle_requests, &$lifecycle_queue ): array {
		$lifecycle_requests[] = $request;
		return array_shift( $lifecycle_queue );
	}
);
$assert( ! isset( $lifecycle_requests[0]['runtime_lifecycle_phase'] ), 'ordinary-request-omits-caller-lifecycle' );
$assert( 'resume' === ( $lifecycle_requests[1]['runtime_lifecycle_phase'] ?? '' ), 'dependency-continuation-enters-resume' );
$assert( 'prepare-request-1453' === ( $lifecycle_requests[1]['runtime_lifecycle_request_id'] ?? '' ) && 'checkpoint-1453' === ( $lifecycle_requests[1]['runtime_lifecycle_checkpoint'] ?? '' ), 'fresh-runtime-preserves-lifecycle-transport' );
$assert( array( 'type' => 'files', 'import_id' => 'durable-direct-run' ) === ( $lifecycle_requests[1]['source'] ?? null ), 'fresh-runtime-preserves-direct-run-identity' );
$assert( 'completed' === ( $lifecycle_receipt['status'] ?? '' ) && 2 === ( $lifecycle_receipt['steps'] ?? 0 ), 'dependency-checkpoint-resumes-terminally' );

$failed = Static_Site_Importer_Import_Command::run_host(
	array( 'source' => array( 'type' => 'html', 'html' => '<h1>x</h1>' ) ),
	static fn (): array => array(
		'success' => false,
		'error'   => array(
			'code'    => 'materialization_failed',
			'message' => 'nope',
		),
	)
);
$assert( 'failed' === ( $failed['status'] ?? '' ) && 1 === ( $failed['steps'] ?? 0 ), 'terminal-failure-status' );
$assert( 'materialization_failed' === ( $failed['response']['error']['code'] ?? '' ), 'terminal-failure-error' );

$missing_id = Static_Site_Importer_Import_Command::run_host(
	array( 'source' => array( 'type' => 'zip' ) ),
	static fn (): array => array(
		'success'      => true,
		'continuation' => true,
	)
);
$assert( 'failed' === ( $missing_id['status'] ?? '' ) && 'static_site_importer_cli_import_id_missing' === ( $missing_id['response']['error']['code'] ?? '' ), 'continuation-without-import-id-fails' );

$bounded = Static_Site_Importer_Import_Command::run_host(
	array(
		'source' => array(
			'type' => 'url',
			'url'  => 'https://example.com/',
		),
	),
	static fn (): array => array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-url-id',
	),
	2
);
$assert( 'failed' === ( $bounded['status'] ?? '' ) && 2 === ( $bounded['steps'] ?? 0 ), 'bound-exceeded-steps' );
$assert( 'static_site_importer_cli_continuation_bound_exceeded' === ( $bounded['response']['error']['code'] ?? '' ), 'bound-exceeded-code' );
$resumable = Static_Site_Importer_Import_Command::run_host(
	array( 'source' => array( 'type' => 'zip' ) ),
	static fn (): array => array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-bounded-id',
	),
	1,
	null,
	"wp static-site-importer import '/tmp/site.zip' --import-id=<import-id>"
);
$assert( "wp static-site-importer import '/tmp/site.zip' --import-id=opaque-bounded-id" === ( $resumable['resume_command'] ?? '' ), 'bound-exceeded-receipt-names-the-resume-command' );
$assert( ! isset( Static_Site_Importer_Import_Command::receipt( static_site_importer_cli_import_error( 'x', 'y' ), 1, 'wp static-site-importer import --import-id=<import-id>' )['resume_command'] ), 'non-resumable-failure-has-no-resume-command' );

$stalled = Static_Site_Importer_Import_Command::run_host(
	array( 'source' => array( 'type' => 'zip' ) ),
	static fn (): array => array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-stalled-id',
		'artifact_run' => array( 'phase' => 'compile_pages', 'progress' => array( 'receipt_count' => 3 ) ),
	)
);
$assert( 'static_site_importer_cli_continuation_stalled' === ( $stalled['response']['error']['code'] ?? '' ) && Static_Site_Importer_Import_Command::stall_limit() + 1 === ( $stalled['steps'] ?? 0 ), 'stall-guard-stops-a-run-without-progress' );

$advancing_calls = 0;
$advancing       = Static_Site_Importer_Import_Command::run_host(
	array( 'source' => array( 'type' => 'zip' ) ),
	static function () use ( &$advancing_calls ): array {
		++$advancing_calls;
		if ( $advancing_calls > 600 ) {
			return array( 'success' => true, 'result' => array( 'status' => 'completed' ) );
		}
		return array(
			'success'      => true,
			'continuation' => true,
			'import_id'    => 'opaque-large-id',
			'artifact_run' => array( 'phase' => 'compile_pages', 'progress' => array( 'receipt_count' => $advancing_calls ) ),
		);
	}
);
$assert( 'completed' === ( $advancing['status'] ?? '' ) && 601 === ( $advancing['steps'] ?? 0 ), 'advancing-runs-are-not-bounded-by-a-fixed-step-budget' );

$leaked = Static_Site_Importer_Import_Command::receipt(
	array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'leaked',
	),
	1
);
$assert( 'failed' === ( $leaked['status'] ?? '' ) && 'static_site_importer_cli_nonterminal_receipt' === ( $leaked['response']['error']['code'] ?? '' ), 'receipt-rejects-continuation-as-success' );

$spec = static_site_importer_cli_import_fresh_runtime_spec( '/tmp/ssi-step.json', '768M' );
$assert( true === ( $spec['options']['launch'] ?? null ), 'fresh-runtime-launches-new-process' );
$assert( false === ( $spec['options']['exit_error'] ?? null ), 'fresh-runtime-does-not-halt-on-child-error' );
$assert( 'all' === ( $spec['options']['return'] ?? null ), 'fresh-runtime-captures-full-process' );
$assert( ! array_key_exists( 'parse', $spec['options'] ), 'fresh-runtime-decodes-stdout-locally' );
$assert( str_contains( $spec['command'], 'static-site-importer import' ) && str_contains( $spec['command'], '--single-step' ) && str_contains( $spec['command'], '--exec=' ) && str_contains( $spec['command'], 'memory_limit' ) && str_contains( $spec['command'], '768M' ), 'fresh-runtime-invokes-single-step-command-with-memory-limit' );
$assert( str_contains( $spec['command'], escapeshellarg( '/tmp/ssi-step.json' ) ), 'fresh-runtime-passes-request-file' );
$assert( ! str_contains( $spec['command'], 'content_base64' ) && ! str_contains( $spec['command'], 'website/index.html' ), 'fresh-runtime-command-has-no-source-payload' );

$resume_command = Static_Site_Importer_Import_Command::resume_command(
	array( 'url' => 'https://example.com/', 'slug' => 'example', 'activate' => true, 'max-steps' => 1 ),
	'opaque-resume-id'
);
$assert( "wp static-site-importer import --url='https://example.com/' --slug='example' --activate --import-id=opaque-resume-id" === $resume_command, 'resume-command-preserves-import-arguments-and-omits-host-controls' );
$path_resume_command = Static_Site_Importer_Import_Command::resume_command( array( 'name' => 'Acme', 'activate' => false, 'state' => '/tmp/state.json' ), 'opaque-path-id', array( '/nonexistent/capture' ) );
$assert( "wp static-site-importer import '/nonexistent/capture' --name='Acme' --no-activate --import-id=opaque-path-id" === $path_resume_command, 'resume-command-carries-the-source-path-and-negated-flags' );
$path_conflict = Static_Site_Importer_Import_Command::resolve_input( array( '/tmp' ), array( 'request' => '/tmp/request.json' ) );
$assert( is_wp_error( $path_conflict ) && 'static_site_importer_cli_request_conflict' === $path_conflict->get_error_code(), 'source-path-conflicts-with-request' );
$missing_path = Static_Site_Importer_Import_Command::resolve_input( array( '/nonexistent/ssi-source' ), array() );
$assert( is_wp_error( $missing_path ) && 'static_site_importer_cli_source_not_found' === $missing_path->get_error_code(), 'missing-source-path-is-rejected' );

$decoded = static_site_importer_cli_decode_import_step( "Deprecated: noise\n{\"success\":true,\"continuation\":false}\n" );
$assert( true === ( $decoded['success'] ?? false ) && empty( $decoded['continuation'] ), 'fresh-process-decoding-selects-final-json-line' );
$assert( null === static_site_importer_cli_decode_import_step( 'not json' ), 'fresh-process-output-without-json-is-rejected' );

class WP_CLI {
	public static array $lines = array();
	public static ?int $halt   = null;
	public static array $commands = array();
	public static array $warnings = array();
	public static function line( string $text ): void {
		self::$lines[] = $text;
	}
	public static function halt( int $code ): void {
		self::$halt = $code;
		throw new RuntimeException( 'halt:' . $code );
	}
	public static function error( string $message ): void {
		throw new RuntimeException( $message );
	}
	public static function warning( string $message ): void {
		self::$warnings[] = $message;
	}
	public static function runcommand( string $command, array $options ) {
		$request = null;
		if ( 1 === preg_match( "/--request='([^']+)'/", $command, $match ) && is_file( $match[1] ) ) {
			$request = json_decode( (string) file_get_contents( $match[1] ), true );
		}
		self::$commands[] = array(
			'command' => $command,
			'options' => $options,
			'request' => $request,
		);
		if ( ! empty( $GLOBALS['ssi_cli_runtime_queue'] ) ) {
			return array_shift( $GLOBALS['ssi_cli_runtime_queue'] );
		}
		return $GLOBALS['ssi_cli_runtime_result'] ?? (object) array(
			'stdout'      => "notice\n" . wp_json_encode(
				array(
					'success' => false,
					'error'   => array(
						'code'    => 'materialization_failed',
						'message' => 'child failed',
					),
				)
			),
			'stderr'      => "Warning: Compile worker 2 exited with status 2.\nStderr:\nworker failure\n" . str_repeat( 'x', 6000 ),
			'return_code' => 1,
		);
	}
}

$receipt_path = tempnam( sys_get_temp_dir(), 'ssi-cli-receipt-' );
try {
	static_site_importer_cli_import_command( array(), array( 'single-step' => true, 'receipt' => $receipt_path ) );
} catch ( RuntimeException $error ) {
	$assert( 'halt:1' === $error->getMessage(), 'invalid-command-halts-with-exit-one' );
}
$invalid_receipt = json_decode( (string) ( WP_CLI::$lines[0] ?? '' ), true );
$assert( 'failed' === ( $invalid_receipt['status'] ?? '' ) && 0 === ( $invalid_receipt['steps'] ?? null ) && 'static_site_importer_cli_request_invalid' === ( $invalid_receipt['response']['error']['code'] ?? '' ), 'invalid-single-step-request-prints-a-zero-step-receipt' );
$assert( array() === WP_CLI::$commands, 'invalid-command-does-not-start-a-child' );
$assert( 1 === count( WP_CLI::$lines ) && WP_CLI::$lines[0] . "\n" === file_get_contents( $receipt_path ), 'invalid-command-writes-the-stdout-receipt' );
unlink( $receipt_path );

WP_CLI::$lines = array();
WP_CLI::$halt  = null;
try {
	Static_Site_Importer_Import_Command::emit_receipt( $failed );
} catch ( RuntimeException $error ) {
	$assert( 'halt:1' === $error->getMessage(), 'terminal-failure-exits-nonzero' );
}
$emitted = json_decode( (string) ( WP_CLI::$lines[0] ?? '' ), true );
$assert( is_array( $emitted ) && 'failed' === ( $emitted['status'] ?? '' ), 'terminal-failure-prints-json-receipt' );
$assert( ! str_contains( (string) ( WP_CLI::$lines[0] ?? '' ), 'Success:' ), 'terminal-failure-does-not-print-success' );

WP_CLI::$lines = array();
WP_CLI::$halt  = null;
Static_Site_Importer_Import_Command::emit_progress( $progress_events[0] );
Static_Site_Importer_Import_Command::emit_receipt( $slow_receipt );
$typed_progress = json_decode( (string) ( WP_CLI::$lines[0] ?? '' ), true );
$terminal_after_progress = json_decode( (string) ( WP_CLI::$lines[1] ?? '' ), true );
$assert( 'static-site-importer/import-cli-progress/v1' === ( $typed_progress['schema'] ?? '' ), 'json-consumers-receive-typed-progress-events' );
$assert( 'static-site-importer/import-cli-receipt/v1' === ( $terminal_after_progress['schema'] ?? '' ), 'json-consumers-receive-one-terminal-receipt-after-progress' );

WP_CLI::$lines = array();
WP_CLI::$halt  = null;
Static_Site_Importer_Import_Command::emit_step(
	array(
		'success'      => true,
		'continuation' => true,
		'import_id'    => 'opaque-1',
	)
);
$step = json_decode( (string) ( WP_CLI::$lines[0] ?? '' ), true );
$assert( null === WP_CLI::$halt, 'step-continuation-does-not-halt' );
$assert( true === ( $step['continuation'] ?? false ) && 'static-site-importer/import-cli-receipt/v1' !== ( $step['schema'] ?? '' ), 'step-emits-ability-envelope-not-terminal-receipt' );

$fresh_fail = static_site_importer_cli_import_run_fresh_runtime( array( 'source' => array( 'type' => 'html' ) ) );
$assert( 'materialization_failed' === ( $fresh_fail['error']['code'] ?? '' ), 'fresh-runtime-decodes-child-json' );
$assert( 1 === count( WP_CLI::$commands ), 'fresh-runtime-runcommand-once' );
$assert( true === ( WP_CLI::$commands[0]['options']['launch'] ?? null ), 'fresh-runtime-runcommand-launch' );
$assert( str_contains( (string) ( WP_CLI::$commands[0]['command'] ?? '' ), '--single-step' ), 'fresh-runtime-runcommand-single-step' );
$assert( 1 === count( WP_CLI::$warnings ) && str_contains( WP_CLI::$warnings[0], 'Compile worker 2 exited with status 2.' ) && str_contains( WP_CLI::$warnings[0], 'worker failure' ) && strlen( WP_CLI::$warnings[0] ) <= 5100, 'fresh-runtime-relays-bounded-child-failure-diagnostics' );

$GLOBALS['ssi_cli_runtime_result'] = (object) array(
	'stdout'      => '',
	'stderr'      => "PHP Fatal error: Allowed memory size exhausted\n",
	'return_code' => 255,
);
$fresh_invalid = static_site_importer_cli_import_run_fresh_runtime( array( 'source' => array( 'type' => 'html' ) ) );
$assert( 'static_site_importer_cli_step_response_invalid' === ( $fresh_invalid['error']['code'] ?? '' ), 'fresh-runtime-invalid-response-code' );
$assert( str_contains( (string) ( $fresh_invalid['error']['message'] ?? '' ), 'code 255' ) && str_contains( (string) ( $fresh_invalid['error']['message'] ?? '' ), 'Allowed memory size exhausted' ), 'fresh-runtime-invalid-response-reports-process-failure' );

// A fresh runtime the kernel kills for memory (#1634) is continued once from its
// last durable checkpoint with the smallest units; a second kill is final.
$killed          = static fn (): object => (object) array( 'stdout' => '', 'stderr' => 'Killed', 'return_code' => 137 );
$step_json       = static fn ( array $body ): object => (object) array( 'stdout' => wp_json_encode( $body ), 'stderr' => '', 'return_code' => 0 );
$resume_step     = array( 'source' => array( 'type' => 'files', 'import_id' => 'run-oom' ) );
$continuation    = array( 'success' => true, 'continuation' => true, 'import_id' => 'run-oom', 'continuation_reason' => 'pages_remaining', 'artifact_run' => array( 'phase' => 'compiling_pages', 'progress' => array( 'receipt_count' => 1 ) ) );
$continuation_2  = array( 'success' => true, 'continuation' => true, 'import_id' => 'run-oom', 'continuation_reason' => 'pages_remaining', 'artifact_run' => array( 'phase' => 'compiling_pages', 'progress' => array( 'receipt_count' => 2 ) ) );
$terminal_ok     = array( 'success' => true, 'continuation' => false, 'import_id' => 'run-oom', 'theme_slug' => 'oom-site' );
$reset_oom_state = static function () use ( $step_json ): void {
	WP_CLI::$commands            = array();
	WP_CLI::$warnings            = array();
	$GLOBALS['ssi_cli_runtime_queue'] = array();
	unset( $GLOBALS['ssi_cli_runtime_result'] );
	static_site_importer_cli_constrained_runtime( false );
};

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $killed(), $step_json( $continuation ) );
$recovered                        = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( ! empty( $recovered['continuation'] ) && 'run-oom' === ( $recovered['import_id'] ?? '' ), 'oom-killed-runtime-is-continued-and-returns-the-retry-result' );
$assert( 2 === count( WP_CLI::$commands ), 'oom-killed-runtime-is-retried-exactly-once' );
$assert( empty( WP_CLI::$commands[0]['request']['_cli_constrained_runtime'] ) && true === ( WP_CLI::$commands[1]['request']['_cli_constrained_runtime'] ?? null ), 'oom-retry-requests-the-smallest-units-and-the-first-attempt-does-not' );
$assert( 'run-oom' === ( WP_CLI::$commands[1]['request']['source']['import_id'] ?? '' ), 'oom-retry-resumes-the-same-durable-run' );
$assert( 1 === count( WP_CLI::$warnings ) && str_contains( WP_CLI::$warnings[0], 'signal 9' ) && str_contains( WP_CLI::$warnings[0], 'last durable checkpoint' ), 'oom-retry-is-announced' );
$GLOBALS['ssi_cli_runtime_queue'] = array( $step_json( $continuation_2 ) );
static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( true === ( WP_CLI::$commands[2]['request']['_cli_constrained_runtime'] ?? null ), 'oom-smallest-units-persist-for-the-rest-of-the-import' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( (object) array( 'stdout' => '', 'stderr' => '', 'return_code' => 9 ), $step_json( $continuation ) );
$direct_kill                      = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( ! empty( $direct_kill['continuation'] ) && 2 === count( WP_CLI::$commands ), 'oom-kill-reported-as-the-bare-signal-number-is-retried-too' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $killed(), $killed() );
$final                            = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( false === $final['success'] && 'static_site_importer_cli_import_runtime_out_of_memory' === ( $final['error']['code'] ?? '' ), 'oom-killed-twice-is-an-explicit-out-of-memory-failure' );
$assert( 2 === count( WP_CLI::$commands ), 'oom-killed-twice-is-not-retried-again' );
$assert( 'run-oom' === ( $final['error']['data']['import_id'] ?? '' ) && true === ( $final['error']['data']['resumable'] ?? null ), 'oom-failure-names-the-durable-run-it-can-resume' );
$assert( str_contains( (string) ( $final['error']['message'] ?? '' ), 'out of memory' ) && ! str_contains( (string) ( $final['error']['message'] ?? '' ), 'without a JSON response' ), 'oom-failure-says-what-happened' );

$reset_oom_state();
static_site_importer_cli_constrained_runtime( true );
$GLOBALS['ssi_cli_runtime_queue'] = array( $killed() );
$late                             = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( 'static_site_importer_cli_import_runtime_out_of_memory' === ( $late['error']['code'] ?? '' ) && 1 === count( WP_CLI::$commands ), 'oom-kill-after-the-retry-budget-is-spent-fails-immediately' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $killed(), $step_json( array( 'success' => false, 'error' => array( 'code' => 'static_site_importer_direct_artifact_materialization_ambiguous', 'message' => 'claimed' ) ) ) );
$claimed                          = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( 'static_site_importer_cli_import_runtime_out_of_memory' === ( $claimed['error']['code'] ?? '' ), 'oom-kill-during-a-claimed-materialization-reports-the-kill-not-the-claim' );
$assert( false === ( $claimed['error']['data']['resumable'] ?? null ) && str_contains( (string) ( $claimed['error']['message'] ?? '' ), 'never repeated' ), 'oom-kill-during-a-claimed-materialization-is-not-offered-as-resumable' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $killed(), $step_json( array( 'success' => false, 'error' => array( 'code' => 'materialization_failed', 'message' => 'real failure' ) ) ) );
$real_failure                     = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( 'materialization_failed' === ( $real_failure['error']['code'] ?? '' ), 'oom-retry-keeps-an-unrelated-failure-it-reaches' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( (object) array( 'stdout' => '', 'stderr' => "PHP Fatal error: Allowed memory size exhausted\n", 'return_code' => 255 ) );
$php_oom                          = static_site_importer_cli_import_run_fresh_runtime( $resume_step );
$assert( 'static_site_importer_cli_step_response_invalid' === ( $php_oom['error']['code'] ?? '' ) && 1 === count( WP_CLI::$commands ), 'only-signal-9-is-retried' );

// The whole host: a killed step is continued and the import still completes.
$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $step_json( $continuation ), $killed(), $step_json( $continuation_2 ), $step_json( $terminal_ok ) );
$host_ok                          = Static_Site_Importer_Import_Command::run_host( array( 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => array() ) ) );
$assert( 'completed' === $host_ok['status'] && 'oom-site' === ( $host_ok['response']['theme_slug'] ?? '' ) && 3 === $host_ok['steps'], 'host-completes-an-import-whose-runtime-was-killed-once' );
$host_flags = array_map( static fn ( array $command ): bool => ! empty( $command['request']['_cli_constrained_runtime'] ), WP_CLI::$commands );
$assert( array( false, false, true, true ) === $host_flags, 'host-carries-the-smallest-units-flag-only-from-the-retry-onward' );

$reset_oom_state();
$GLOBALS['ssi_cli_runtime_queue'] = array( $step_json( $continuation ), $killed(), $killed() );
$host_oom                         = Static_Site_Importer_Import_Command::run_host( array( 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => array() ) ) );
$assert( 'failed' === $host_oom['status'] && 'static_site_importer_cli_import_runtime_out_of_memory' === ( $host_oom['response']['error']['code'] ?? '' ), 'host-fails-explicitly-when-the-runtime-is-killed-twice' );
$reset_oom_state();

WP_CLI::$lines                    = array();
WP_CLI::$halt                     = null;
$GLOBALS['ssi_cli_runtime_queue'] = array( $step_json( $continuation ), $step_json( $terminal_ok ) );
static_site_importer_cli_import_command( array(), array( 'url' => 'https://example.com/' ) );
$host_events = array_map( static fn ( string $line ): array => json_decode( $line, true ), WP_CLI::$lines );
$assert( array( 'static-site-importer/import-cli-progress/v1', 'static-site-importer/import-cli-progress/v1', 'static-site-importer/import-cli-receipt/v1' ) === array_column( $host_events, 'schema' ), 'host-command-emits-progress-before-its-receipt' );
$assert( null === WP_CLI::$halt && 'completed' === ( $host_events[2]['status'] ?? '' ) && 2 === count( WP_CLI::$commands ), 'host-command-continues-to-success-without-halting' );
$reset_oom_state();

// The smallest units a retried runtime works in.
$base_policy = array( 'compile_workers' => 1, 'compile_shard_pages' => 2, 'compile_fanout' => null, 'compile_in_process_pages' => 1, 'compile_batches_per_invocation' => 1 );
$normal      = static_site_importer_cli_direct_artifact_run_policy( $base_policy );
$assert( is_callable( $normal['compile_fanout'] ) && 1 <= $normal['compile_workers'] && 0 < $normal['compile_memory']['budget_bytes'], 'normal-policy-fans-out-with-a-host-sized-worker-count' );
$assert( 1 === $normal['compile_shard_pages'], 'normal-policy-dispatches-one-page-per-worker-so-the-largest-page-never-shares-a-worker' );
static_site_importer_cli_constrained_runtime( true );
$small = static_site_importer_cli_direct_artifact_run_policy( $base_policy );
static_site_importer_cli_constrained_runtime( false );
$assert( true === $small['yield_after_compose'] && null === $small['compile_fanout'] && 1 === $small['compile_in_process_pages'] && 1 === $small['compile_batches_per_invocation'], 'constrained-runtime-compiles-one-page-in-process-and-yields-after-each-batch' );
$assert( ! isset( $small['compile_workers'] ) || 1 === $small['compile_workers'], 'constrained-runtime-never-fans-out-workers' );

// Workers follow the CPUs this process may use and the free memory, whichever allows fewer.
$cpu_status   = static fn ( string $list ): array => array( 'proc/self/status' => "Name:\tphp\nCpus_allowed:\tffffffff\nCpus_allowed_list:\t" . $list . "\n" );
$cpu_cgroup   = array(
	'proc/self/cgroup'    => "0::/jobs/import\n",
	'proc/self/mountinfo' => "46 43 0:29 / /sys/fs/cgroup rw,nosuid shared:7 - cgroup2 cgroup2 rw,nsdelegate\n",
);
$cpu_cgroup_1 = array(
	'proc/self/cgroup'    => "5:memory:/box\n4:cpu,cpuacct:/box\n",
	'proc/self/mountinfo' => "31 23 0:26 /box /sys/fs/cgroup/memory rw - cgroup cgroup rw,memory\n32 23 0:27 /box /sys/fs/cgroup/cpu,cpuacct rw - cgroup cgroup rw,cpu,cpuacct\n",
);
$gb           = 1024 ** 3;
$worker_cases = array(
	'many-cpus-much-memory' => array( $cpu_status( '0-31' ), 64 * $gb, 32 ),
	'few-cpus'              => array( $cpu_status( '0,4-5' ), 64 * $gb, 3 ),
	'cgroup-v2-quota'       => array( $cpu_status( '0-31' ) + $cpu_cgroup + array( 'sys/fs/cgroup/jobs/import/cpu.max' => "600000 100000\n" ), 64 * $gb, 6 ),
	'parent-cgroup-quota'   => array( $cpu_status( '0-31' ) + $cpu_cgroup + array( 'sys/fs/cgroup/jobs/import/cpu.max' => "max 100000\n", 'sys/fs/cgroup/jobs/cpu.max' => "150000 100000\n" ), 64 * $gb, 2 ),
	'cgroup-v1-quota'       => array( $cpu_status( '0-31' ) + $cpu_cgroup_1 + array( 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_quota_us' => "500000\n", 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_period_us' => "100000\n" ), 64 * $gb, 5 ),
	'little-memory'         => array( $cpu_status( '0-31' ), 2 * $gb, 1 ),
	'unreadable-cpu-count'  => array( array(), 64 * $gb, 4 ),
	'unreadable-memory'     => array( $cpu_status( '0-31' ), null, 4 ),
);
foreach ( $worker_cases as $name => [ $files, $available, $expected ] ) {
	$cpu_root = sys_get_temp_dir() . '/ssi-cpus-' . bin2hex( random_bytes( 6 ) );
	foreach ( $files as $file => $content ) {
		if ( ! is_dir( dirname( $cpu_root . '/' . $file ) ) ) {
			mkdir( dirname( $cpu_root . '/' . $file ), 0700, true );
		}
		file_put_contents( $cpu_root . '/' . $file, $content );
	}
	$workers = Static_Site_Importer_Compile_Workers::count( $available, $gb, intdiv( $gb, 4 ), Static_Site_Importer_Compile_Workers::available_cpus( $cpu_root ) );
	$assert( $expected === $workers, 'compile-workers-' . $name . '-got-' . $workers );
}

// Externally driven continuation (#1779).
//
// A host that supplies fresh runtimes but cannot fork -- PHP.wasm has no
// subprocesses at all -- must be able to drive the same state machine by
// repeating one identical command. Without this it has to reimplement the
// host loop's state transition, and every copy of that logic rots when the
// continuation contract moves.
$state_dir  = sys_get_temp_dir() . '/ssi-state-' . bin2hex( random_bytes( 6 ) );
mkdir( $state_dir );
$state_path = $state_dir . '/state.json';

$GLOBALS['ssi_stateful_steps']   = 0;
$GLOBALS['ssi_stateful_inputs']  = array();
$GLOBALS['ssi_stateful_scripted'] = array(
	array( 'success' => true, 'continuation' => true, 'import_id' => 'run-1', 'continuation_reason' => 'pages_remaining' ),
	array(
		'success'             => true,
		'continuation'        => true,
		'import_id'           => 'run-1',
		'continuation_reason' => 'dependencies_prepared',
		'result'              => array( 'fresh_runtime' => array( 'request_id' => 'req-9', 'lifecycle_checkpoint_id' => 'ckpt-9' ) ),
	),
	array( 'success' => true, 'continuation' => false, 'import_id' => 'run-1', 'theme_slug' => 'generated-site' ),
);

function static_site_importer_cli_import( array $input ): array {
	$GLOBALS['ssi_stateful_inputs'][] = $input;
	$index                            = $GLOBALS['ssi_stateful_steps']++;

	return $GLOBALS['ssi_stateful_scripted'][ $index ] ?? array( 'success' => false, 'error' => array( 'code' => 'ran_too_many_times' ) );
}

$request = array( 'source' => array( 'type' => 'files', 'entrypoint' => 'website/index.html', 'files' => array() ), 'slug' => 'generated-site' );

$first = Static_Site_Importer_Import_Command::run_stateful_step( $request, $state_path );
$assert( ! empty( $first['continuation'] ), 'stateful-first-invocation-reports-continuation' );
$assert( is_file( $state_path ), 'stateful-first-invocation-persists-state' );

$second = Static_Site_Importer_Import_Command::run_stateful_step( $request, $state_path );
$assert( 'dependencies_prepared' === ( $second['continuation_reason'] ?? '' ), 'stateful-second-invocation-advances' );
$assert( 'run-1' === ( $GLOBALS['ssi_stateful_inputs'][1]['source']['import_id'] ?? '' ), 'stateful-resume-carries-import-id-without-caller' );

$third = Static_Site_Importer_Import_Command::run_stateful_step( $request, $state_path );
$assert( empty( $third['continuation'] ) && 'generated-site' === ( $third['theme_slug'] ?? '' ), 'stateful-third-invocation-is-terminal' );
$assert( 'resume' === ( $GLOBALS['ssi_stateful_inputs'][2]['runtime_lifecycle_phase'] ?? '' ), 'stateful-lifecycle-handoff-applied-without-caller' );
$assert( 'ckpt-9' === ( $GLOBALS['ssi_stateful_inputs'][2]['runtime_lifecycle_checkpoint'] ?? '' ), 'stateful-lifecycle-checkpoint-applied-without-caller' );

// Over-provisioned steps are the whole point: a Blueprint cannot know the page
// count in advance, so extra invocations must replay rather than start again.
$fourth = Static_Site_Importer_Import_Command::run_stateful_step( $request, $state_path );
$assert( 'generated-site' === ( $fourth['theme_slug'] ?? '' ), 'stateful-post-terminal-invocation-replays-receipt' );
$assert( 3 === $GLOBALS['ssi_stateful_steps'], 'stateful-post-terminal-invocation-runs-no-further-import' );

file_put_contents( $state_path, '{"schema":"something-else"}' );
$rejected = Static_Site_Importer_Import_Command::run_stateful_step( $request, $state_path );
$assert( 'static_site_importer_cli_import_state_invalid' === ( $rejected['error']['code'] ?? '' ), 'stateful-foreign-state-file-is-refused' );

array_map( 'unlink', glob( $state_dir . '/*' ) ?: array() );
rmdir( $state_dir );

if ( $failures ) {
	fwrite( STDERR, "Unified CLI import smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Unified CLI import continuation smoke passed ({$assertions} assertions; locked compiler {$compiler_version}).\n";
