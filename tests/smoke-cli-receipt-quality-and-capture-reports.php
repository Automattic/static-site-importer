<?php
/**
 * CLI receipt quality verdict and capture-receipt report resolution,
 * including a zip of a capture root.
 *
 * Run from the repository root:
 * php tests/smoke-cli-receipt-quality-and-capture-reports.php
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
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.keyFound
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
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

// --- Part 1: findings never override successful materialization. ---

// The ability envelope for a materialized import whose quality gate failed
// Findings stay in the response without changing its success.
$quality_failed_response = array(
	'success'     => true,
	'result'      => array(
		'theme_slug'               => 'quality-site',
		'import_report_summary'    => array(
			'status'                     => 'failed',
			'quality_pass'               => false,
			'fail_import'                => true,
			'failure_reasons'            => array( 'unsupported_html_fallback', 'core_html_block' ),
			'fallback_count'             => 3,
			'unsupported_fallback_count' => 3,
			'core_html_block_count'      => 1,
		),
		'import_validation_result' => array(
			'status'          => 'failed',
			'quality_pass'    => false,
			'fail_import'     => true,
			'failure_reasons' => array( 'unsupported_html_fallback', 'core_html_block' ),
			'counts'          => array(
				'fallback_blocks'       => 3,
				'unsupported_fallbacks' => 3,
			),
		),
	),
	'diagnostics' => array(),
);
$failed_receipt          = Static_Site_Importer_Import_Command::receipt( $quality_failed_response, 1 );
$message        = (string) ( $failed_receipt['response']['error']['message'] ?? '' );
$assert( 'static-site-importer/import-cli-receipt/v1' === ( $failed_receipt['schema'] ?? '' ), 'quality-failed-receipt-keeps-schema' );
$assert( 'completed' === $failed_receipt['status'] && true === $failed_receipt['response']['success'] && ! isset( $failed_receipt['response']['error'] ), 'findings-do-not-override-materialization' );
$assert( 'quality-site' === ( $failed_receipt['response']['result']['theme_slug'] ?? '' ), 'quality-failed-receipt-keeps-import-evidence' );

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-report-diagnostics.php';
$choice_report = Static_Site_Importer_Import_Report::from_array( array(
	'quality'     => array( 'fallback_count' => 0 ),
	'diagnostics' => array( array(
		'code'        => 'preserved_runtime_island',
		'kind'        => 'form',
		'form_intent' => 'choice_submission',
		'source_path' => 'question.html',
		'selector'    => 'form.question',
	) ),
) );
$choice_quality = Static_Site_Importer_Report_Diagnostics::finalize_report( $choice_report, array() );
$choice_result = array(
	'import_report_summary'    => $choice_report['compact_summary'],
	'import_validation_result' => $choice_report['import_validation_result'],
	'quality'                  => $choice_quality,
);
foreach ( array( array_merge( array( 'success' => true ), $choice_result ), array( 'success' => true, 'result' => $choice_result ) ) as $choice_response ) {
	$choice_receipt = Static_Site_Importer_Import_Command::receipt( $choice_response, 1 );
	$assert( 'completed' === $choice_receipt['status'] && true === $choice_receipt['response']['success'], 'editable-choice-form-completes-with-setup-finding' );
}

// No failure reasons: the message falls back to the fallback-block count.
$fallback_only = Static_Site_Importer_Import_Command::receipt(
	array(
		'success' => true,
		'result'  => array(
			'import_validation_result' => array(
				'fail_import' => true,
				'counts'      => array( 'fallback_blocks' => 3 ),
			),
		),
	),
	2
);
$assert( 'completed' === $fallback_only['status'] && ! isset( $fallback_only['response']['error'] ), 'fallback-count-does-not-reject-import' );

// A top-level summary (direct artifact responses) is read the same way.
$top_level = Static_Site_Importer_Import_Command::receipt(
	array(
		'success'               => true,
		'import_report_summary' => array(
			'fail_import'     => true,
			'failure_reasons' => array( 'dropped_artifact_files' ),
			'omitted_file_count' => 2,
		),
	),
	1
);
$assert( 'completed' === $top_level['status'] && ! isset( $top_level['response']['error'] ), 'top-level-findings-do-not-reject-import' );

// A passing import completes and never carries fail_import: true.
$completed = Static_Site_Importer_Import_Command::receipt(
	array(
		'success' => true,
		'result'  => array(
			'import_report_summary'    => array( 'status' => 'completed', 'quality_pass' => false, 'fail_import' => false, 'failure_reasons' => array( 'unsupported_html_fallback' ) ),
			'import_validation_result' => array( 'status' => 'reported', 'fail_import' => false ),
			'quality'                  => array( 'pass' => false, 'fail_import' => false ),
		),
	),
	1
);
$assert( 'completed' === ( $completed['status'] ?? '' ) && ! isset( $completed['response']['error'] ), 'reported-quality-without-fail-import-completes' );
$assert( ! str_contains( (string) wp_json_encode( $completed ), '"fail_import":true' ), 'completed-receipt-never-carries-fail-import' );

// An import that already failed keeps its own error.
$already_failed = Static_Site_Importer_Import_Command::receipt(
	array(
		'success'               => false,
		'error'                 => array( 'code' => 'static_site_importer_quality_gate_failed', 'message' => 'Policy rejected.' ),
		'import_report_summary' => array( 'fail_import' => true ),
	),
	1
);
$assert( 'failed' === ( $already_failed['status'] ?? '' ) && 'static_site_importer_quality_gate_failed' === ( $already_failed['response']['error']['code'] ?? '' ), 'failed-import-keeps-its-own-error' );

// --- Part 2: capture receipts name their reports. ---

$remove_tree = static function ( string $directory ): void {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
		$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $directory );
};
$bundle_dir = sys_get_temp_dir() . '/ssi-capture-reports-' . bin2hex( random_bytes( 6 ) );
$stage      = static function ( string $name, array $receipt, ?array $metadata = null ) use ( $bundle_dir ): string {
	$root = $bundle_dir . '/' . $name;
	mkdir( $root . '/website', 0777, true );
	mkdir( $root . '/reports', 0777, true );
	file_put_contents( $root . '/capture-receipt.json', wp_json_encode( array( 'schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website' ) + $receipt ) );
	file_put_contents( $root . '/website/index.html', '<h1>Captured</h1>' );
	file_put_contents( $root . '/website/other.json', '{"page":true}' );
	file_put_contents( $root . '/scroll-states.json', '{"pages":[]}' );
	file_put_contents( $root . '/reports/asset-evidence.json', '{"assets":[]}' );
	$source = array(
		'type' => 'files',
		'ref'  => 'request-bundle:' . $name,
	);
	if ( null !== $metadata ) {
		$source['metadata'] = $metadata;
	}
	$request = $bundle_dir . '/' . $name . '-request.json';
	file_put_contents( $request, wp_json_encode( array( 'operation' => 'plan', 'source' => $source ) ) );
	return $request;
};
$resolve = static function ( string $name, string $request ) {
	$flags = array( 'request' => $request );
	$input = Static_Site_Importer_Import_Command::prepare_request(
		Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
		$flags
	);
	if ( is_wp_error( $input ) ) {
		return $input;
	}
	return apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:' . $name, 'files' );
};
$paths_of = static function ( $resolved ): array {
	$paths = array_column( is_array( $resolved ) ? $resolved['source']['files'] : array(), 'path' );
	sort( $paths );
	return $paths;
};
$runtime_paths = static function ( $resolved ): array {
	$runtime = is_array( $resolved ) ? static_site_importer_source_runtime( $resolved['source'], $resolved['payload_reader'] ) : null;
	$paths   = is_array( $runtime ) ? array_column( $runtime['artifact']['files'] ?? array(), 'path' ) : array();
	sort( $paths );
	return $paths;
};

// Receipt `reports` are forwarded from the capture root without the caller naming them.
$forwarded = $resolve( 'forwarded', $stage( 'forwarded', array( 'reports' => array( 'scroll-states.json', './reports/asset-evidence.json', '../escape.json', '/abs.json', 'missing.json' ) ) ) );
$assert( is_array( $forwarded ), 'capture-receipt-reports-resolve' );
$assert( array( 'scroll-states.json', 'reports/asset-evidence.json' ) === ( $forwarded['source']['metadata']['reports'] ?? null ), 'capture-receipt-reports-become-safe-declared-reports' );
$assert( array( 'index.html', 'other.json', 'reports/asset-evidence.json', 'scroll-states.json' ) === $paths_of( $forwarded ), 'capture-receipt-reports-are-forwarded-beside-the-website-tree' );
$assert( array( 'reports/asset-evidence.json', 'scroll-states.json', 'website/index.html', 'website/other.json' ) === $runtime_paths( $forwarded ), 'capture-receipt-reports-stay-at-the-artifact-root' );
$reader = $forwarded['payload_reader'] ?? null;
$file   = array_values( array_filter( $forwarded['source']['files'] ?? array(), static fn( array $entry ): bool => 'scroll-states.json' === $entry['path'] ) )[0] ?? array();
$assert( is_object( $reader ) && '{"pages":[]}' === $reader->read( $file['payload_reference'] ?? array() ), 'capture-receipt-report-payload-reads-the-capture-root-file' );

// A report inside the website tree (Data Liberation's per-route box-tree
// evidence) is transported once, as the report.
$inside = $resolve( 'inside', $stage( 'inside', array( 'reports' => array( 'scroll-states.json', 'website/other.json' ) ) ) );
$assert( array( 'scroll-states.json', 'website/index.html', 'website/other.json' ) === $runtime_paths( $inside ), 'capture-receipt-report-inside-the-website-tree-is-transported-once' );

// A caller-declared `metadata.reports` wins over the receipt.
$explicit = $resolve( 'explicit', $stage( 'explicit', array( 'reports' => array( 'scroll-states.json' ) ), array( 'reports' => array( 'other.json' ) ) ) );
$assert( array( 'other.json' ) === ( $explicit['source']['metadata']['reports'] ?? null ), 'explicit-metadata-reports-win' );
$assert( array( 'index.html', 'other.json' ) === $paths_of( $explicit ), 'explicit-metadata-reports-do-not-forward-receipt-reports' );
$assert( array( 'other.json', 'website/index.html' ) === $runtime_paths( $explicit ), 'explicit-metadata-reports-keep-existing-artifact-layout' );

// A receipt without `reports` behaves as before.
$plain = $resolve( 'plain', $stage( 'plain', array() ) );
$assert( is_array( $plain ) && ! isset( $plain['source']['metadata']['reports'] ), 'receipt-without-reports-declares-none' );
$assert( array( 'index.html', 'other.json' ) === $paths_of( $plain ), 'receipt-without-reports-imports-only-the-website-tree' );
$assert( array( 'website/index.html', 'website/other.json' ) === $runtime_paths( $plain ), 'receipt-without-reports-keeps-existing-artifact-layout' );

// The receipt's source URL becomes the artifact's source origin, so the
// compiler can resolve captured absolute links to the same site.
$origin = $resolve( 'origin', $stage( 'origin', array( 'source' => array( 'url' => 'https://captured.example/' ) ) ) );
$origin_runtime = static_site_importer_source_runtime( $origin['source'], $origin['payload_reader'] );
$assert( 'https://captured.example/' === ( $origin_runtime['artifact']['provenance']['source_url'] ?? null ), 'capture-receipt-source-url-becomes-artifact-source-origin' );
$declared = $resolve( 'declared', $stage( 'declared', array( 'source' => array( 'url' => 'https://captured.example/' ) ), array( 'provenance' => array( 'source_url' => 'https://declared.example/' ) ) ) );
$assert( 'https://declared.example/' === ( $declared['source']['metadata']['provenance']['source_url'] ?? null ), 'declared-source-url-wins-over-the-receipt' );
$assert( ! isset( $plain['source']['metadata']['provenance'] ), 'receipt-without-source-url-declares-no-origin' );

// A declared report that is a symlink is refused.
$linked_request = $stage( 'linked', array( 'reports' => array( 'linked.json' ) ) );
symlink( $bundle_dir . '/linked/scroll-states.json', $bundle_dir . '/linked/linked.json' );
$flags  = array( 'request' => $linked_request );
$linked = Static_Site_Importer_Import_Command::prepare_request(
	Static_Site_Importer_Import_Command::resolve_input( array(), $flags ),
	$flags
);
$assert( is_wp_error( $linked ) && 'static_site_importer_cli_request_bundle_invalid' === $linked->get_error_code(), 'capture-receipt-symlinked-report-is-refused' );

// At the report ceiling, the interaction evidence is still carried. One
// byte over, the site is identical to a capture without that report.
foreach ( array( 'within-limit' => 33554432, 'over-limit' => 33554433 ) as $name => $size ) {
	$request = $stage( $name, array( 'reports' => array( 'interaction-states.json' ) ) );
	$handle  = fopen( $bundle_dir . '/' . $name . '/interaction-states.json', 'w' );
	ftruncate( $handle, $size );
	fclose( $handle );
	$resolved = $resolve( $name, $request );
	$findings = is_array( $resolved ) ? ( $resolved['intake_findings'] ?? array() ) : array();
	if ( 'within-limit' === $name ) {
		$assert( array( 'interaction-states.json', 'website/index.html', 'website/other.json' ) === $runtime_paths( $resolved ) && array() === $findings, 'report-at-limit-is-kept-without-a-warning' );
		continue;
	}
	$assert( is_array( $resolved ) && $runtime_paths( $plain ) === $runtime_paths( $resolved ) && array() === ( $resolved['source']['metadata']['reports'] ?? null ), 'oversized-optional-report-is-absent-from-files-and-declarations' );
	$assert(
		1 === count( $findings )
		&& 'static_site_importer_capture_report_skipped' === ( $findings[0]['code'] ?? '' )
		&& 'warning' === ( $findings[0]['severity'] ?? '' )
		&& 'interaction-states.json' === ( $findings[0]['path'] ?? '' )
		&& array( 'bytes' => 33554433, 'max_bytes' => 33554432 ) === ( $findings[0]['metrics'] ?? null )
		&& 'Skipped the declared capture report interaction-states.json (33554433 bytes): it exceeds the 32 MiB report limit (33554432 bytes).' === ( $findings[0]['message'] ?? '' ),
		'oversized-optional-report-warns-with-name-size-and-limit'
	);
}

// An explicit declaration is pruned too, without rewriting unrelated entries.
$request = $stage( 'explicit-over-limit', array(), array( 'reports' => array( './evidence.json', 'other.json' ) ) );
$handle  = fopen( $bundle_dir . '/explicit-over-limit/website/evidence.json', 'w' );
ftruncate( $handle, 33554433 );
fclose( $handle );
$resolved = $resolve( 'explicit-over-limit', $request );
$assert( is_array( $resolved ) && array( 'other.json' ) === ( $resolved['source']['metadata']['reports'] ?? null ) && $runtime_paths( $explicit ) === $runtime_paths( $resolved ), 'oversized-explicit-report-is-removed-without-changing-other-declarations' );

// An oversized report that supplies import data retains the old refusal.
$essential_reports = array( 'capture-receipt.json', 'image-assets.json', 'commerce-catalog.json', 'content-index.json', 'consent-banner.json', '_redirects', '.static-site-importer-source.json' );
foreach ( $essential_reports as $report ) {
	$request = $stage( 'essential-' . $report, array( 'reports' => array( $report ) ), array( 'reports' => array( $report ) ) );
	$handle  = fopen( $bundle_dir . '/essential-' . $report . '/' . ( 'capture-receipt.json' === $report ? '' : 'website/' ) . $report, 'w' );
	ftruncate( $handle, 33554433 );
	fclose( $handle );
	$refused = $resolve( 'essential-' . $report, $request );
	$assert( is_wp_error( $refused ) && 'static_site_importer_cli_request_bundle_report_file_too_large' === $refused->get_error_code() && "The declared capture report $report exceeds the 32 MiB report limit." === $refused->get_error_message(), 'oversized-essential-report-retains-refusal-' . $report );
}

$remove_tree( $bundle_dir );

// --- Part 3: a zip of a capture root imports like the capture directory. ---

require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-commerce-catalog.php';

$work = sys_get_temp_dir() . '/ssi-capture-zip-smoke-' . bin2hex( random_bytes( 6 ) );
mkdir( $work, 0777, true );
$zip_of          = static function ( string $name, array $entries ) use ( $work ): string {
	$path = $work . '/' . $name . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $entries as $entry => $content ) {
		$zip->addFromString( $entry, $content );
	}
	$zip->close();
	return $path;
};
$catalog         = wp_json_encode(
	array(
		'schema'        => 'data-liberation/commerce-catalog/v1',
		'platform'      => 'shopify',
		'complete'      => true,
		'product_count' => 1,
		'products'      => array(
			array(
				'name'     => 'Crunchy Cookies',
				'slug'     => 'crunchy-cookies',
				'price'    => '4.99',
				'currency' => 'USD',
			),
		),
	)
);
$capture_entries = array(
	'capture-receipt.json'  => wp_json_encode(
		array(
			'schema'      => 'blocks-engine-capture/capture-receipt/v1',
			'websiteRoot' => 'website',
			'title'       => 'Captured Shop',
			'source'      => array( 'url' => 'https://shop.example/' ),
			'reports'     => array( 'capture-receipt.json', 'commerce-catalog.json', 'diagnostics.json' ),
		)
	),
	'commerce-catalog.json' => $catalog,
	'diagnostics.json'      => '{"diagnostics":[]}',
	'website/index.html'    => '<h1>Captured Shop</h1>',
	'website/style.css'     => 'h1{color:red}',
	'screenshots/home.json' => '{"evidence":true}',
);
$resolve         = static function ( string $zip ) {
	$input = Static_Site_Importer_Import_Command::resolve_input( array( $zip ), array() );
	if ( is_wp_error( $input ) ) {
		return array( $input, null );
	}
	$type = (string) ( $input['source']['type'] ?? '' );
	return array( $input, apply_filters( 'static_site_importer_resolve_source_reference', null, (string) ( $input['source']['ref'] ?? '' ), $type ) );
};
$runtime_of      = static function ( $resolved ): ?array {
	if ( ! is_array( $resolved ) || 'files' !== ( $resolved['source']['type'] ?? '' ) ) {
		return null;
	}
	$runtime = static_site_importer_source_runtime( $resolved['source'], $resolved['payload_reader'] );
	return is_array( $runtime ) ? $runtime : null;
};

// A zip of a Data Liberation capture root imports like the capture directory:
// only its websiteRoot and declared reports, the reports at the artifact root.
list( $capture_input, $capture ) = $resolve( $zip_of( 'capture', $capture_entries ) );
$assert( ! is_wp_error( $capture_input ), 'capture-zip-resolves: ' . ( is_wp_error( $capture_input ) ? $capture_input->get_error_code() : '' ) );
$assert( 'files' === ( $capture_input['source']['type'] ?? null ), 'capture-zip-is-classified-as-a-capture-root: ' . wp_json_encode( $capture_input['source'] ?? null ) );
$assert( 'Captured Shop' === ( $capture_input['site_title'] ?? null ), 'capture-zip-site-title-comes-from-the-receipt' );

// A receipt title that only repeats the entry document title is left to the
// artifact evidence, for a capture directory and its zip; the operator still wins.
$same_title_capture = __DIR__ . '/fixtures/cli-import-path/same-title-capture';
$same_title_zip     = $zip_of(
	'same-title-capture',
	array(
		'capture-receipt.json'    => (string) file_get_contents( $same_title_capture . '/capture-receipt.json' ),
		'interaction-states.json' => (string) file_get_contents( $same_title_capture . '/interaction-states.json' ),
		'website/index.html'      => (string) file_get_contents( $same_title_capture . '/website/index.html' ),
	)
);
foreach ( array( 'directory' => $same_title_capture, 'zip' => $same_title_zip ) as $label => $source ) {
	foreach ( array(
		array( array(), null ),
		array( array( 'name' => 'Operator Name' ), 'Operator Name' ),
		array( array( 'name' => 'Operator Name', 'site-title' => 'Operator Title' ), 'Operator Title' ),
	) as list( $flags, $expected ) ) {
		$same_title_input = Static_Site_Importer_Import_Command::resolve_input( array( $source ), $flags );
		$actual           = is_wp_error( $same_title_input ) ? $same_title_input->get_error_code() : ( $same_title_input['site_title'] ?? null );
		$assert( $expected === $actual, "same-title-capture-$label-" . wp_json_encode( $flags ) . ': ' . wp_json_encode( $actual ) );
	}
}
$assert( array( 'capture-receipt.json', 'commerce-catalog.json', 'diagnostics.json' ) === ( $capture['source']['metadata']['reports'] ?? null ), 'capture-zip-receipt-reports-are-declared' );
$runtime = $runtime_of( $capture );
$paths   = is_array( $runtime ) ? array_column( $runtime['artifact']['files'] ?? array(), 'path' ) : array();
sort( $paths );
$assert( array( 'capture-receipt.json', 'commerce-catalog.json', 'diagnostics.json', 'website/index.html', 'website/style.css' ) === $paths, 'capture-zip-reports-stay-at-the-artifact-root-and-evidence-is-not-read: ' . wp_json_encode( $paths ) );
$assert( array() === array_filter( $paths, static fn( string $path ): bool => str_starts_with( $path, 'website/' ) && str_ends_with( $path, '.json' ) ), 'capture-zip-reports-are-never-website-files' );
$assert( 'https://shop.example/' === ( $runtime['artifact']['provenance']['source_url'] ?? null ), 'capture-zip-source-url-becomes-artifact-source-origin' );
$intake = is_array( $runtime ) ? Static_Site_Importer_Commerce_Catalog::intake( array( 'artifact' => $runtime['artifact'] ), $capture['payload_reader'] ) : array();
$assert( is_array( $intake['catalog'] ?? null ) && empty( $intake['catalog']['invalid'] ) && 1 === count( $intake['catalog']['products'] ?? array() ), 'capture-zip-commerce-catalog-is-read: ' . wp_json_encode( $intake['catalog'] ?? null ) );

// ZIP staging can skip the sidecar from its entry metadata without reading it.
$oversized_zip = $zip_of( 'oversized-report', array( 'diagnostics.json' => str_repeat( ' ', 33554433 ) ) + $capture_entries );
list( $oversized_input, $oversized_capture ) = $resolve( $oversized_zip );
$oversized_paths = array_column( $runtime_of( $oversized_capture )['artifact']['files'] ?? array(), 'path' );
sort( $oversized_paths );
$assert( ! is_wp_error( $oversized_input ) && array_values( array_diff( $paths, array( 'diagnostics.json' ) ) ) === $oversized_paths, 'capture-zip-still-imports-the-site-with-an-oversized-optional-report' );
$assert( array( 'diagnostics.json' ) === array_column( $oversized_capture['intake_findings'] ?? array(), 'path' ), 'capture-zip-warns-about-the-oversized-report' );

// The host loop hands the prepared request to a fresh runtime
// (`--single-step --request`), which prepares it again from the zip.
$step_request = $work . '/step-request.json';
file_put_contents( $step_request, wp_json_encode( $capture_input, JSON_UNESCAPED_SLASHES ) );
$step_input = Static_Site_Importer_Import_Command::resolve_input( array(), array( 'request' => $step_request ) );
$step       = is_wp_error( $step_input ) ? null : apply_filters( 'static_site_importer_resolve_source_reference', null, (string) ( $step_input['source']['ref'] ?? '' ), 'files' );
$step_paths = array_column( $runtime_of( $step )['artifact']['files'] ?? array(), 'path' );
sort( $step_paths );
$assert( ! is_wp_error( $step_input ) && $paths === $step_paths, 'capture-zip-continuation-request-resolves-the-same-capture: ' . ( is_wp_error( $step_input ) ? $step_input->get_error_message() : wp_json_encode( $step_paths ) ) );

// A plain website zip (no capture receipt) still resolves to the staged archive.
list( $plain_input, $plain ) = $resolve( $zip_of( 'plain', array(
	'index.html' => '<h1>Plain</h1>',
	'data.json'  => '{}',
) ) );
$assert( 'zip' === ( $plain_input['source']['type'] ?? null ) && 'zip' === ( $plain['source']['type'] ?? null ) && str_ends_with( (string) ( $plain['source']['zip']['staged_path'] ?? '' ), '/plain.zip' ), 'plain-zip-resolves-to-the-staged-archive' );

// A receipt with another schema is a plain zip too.
$foreign                         = $capture_entries;
$foreign['capture-receipt.json'] = wp_json_encode( array(
	'schema'      => 'other/receipt/v1',
	'websiteRoot' => 'website',
) );
list( $foreign_input )           = $resolve( $zip_of( 'foreign', $foreign ) );
$assert( 'zip' === ( $foreign_input['source']['type'] ?? null ), 'foreign-receipt-zip-stays-a-plain-zip' );

// A capture zip whose websiteRoot escapes the capture is refused like the directory form.
$escape                         = $capture_entries;
$escape['capture-receipt.json'] = wp_json_encode( array(
	'schema'      => 'blocks-engine-capture/capture-receipt/v1',
	'websiteRoot' => '../website',
) );
list( $escape_input )           = $resolve( $zip_of( 'escape', $escape ) );
$assert( is_wp_error( $escape_input ) && 'static_site_importer_cli_capture_website_root_invalid' === $escape_input->get_error_code(), 'capture-zip-escaping-website-root-is-refused' );

$remove_tree( $work );

if ( $failures ) {
	fwrite( STDERR, "CLI receipt quality / capture reports smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "CLI receipt quality / capture reports smoke passed ({$assertions} assertions).\n";
