<?php
/**
 * Typed import-report envelope coverage.
 *
 * Run from the repository root:
 * php tests/smoke-import-report.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.keyFound
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( (string) $str );
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public $code = '', public $message = '' ) {}
	}
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-product-handoff-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-import-report.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-loss-classes.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-artifact-diagnostics-adapter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-report-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-stylesheet-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-asset-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-document-metadata-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-block-document-reporter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-receipt-projection.php';

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

$report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$assert( $report instanceof Static_Site_Importer_Import_Report, 'factory-returns-typed-report' );
$assert( Static_Site_Importer_Import_Report::SCHEMA === $report['schema'], 'schema-constant' );
$assert( 'index.html' === $report['entry_file'], 'arrayaccess-read' );

$report['theme_slug'] = 'typed-report';
$assert( 'typed-report' === $report->get( 'theme_slug' ), 'top-level-set' );

$report->append_diagnostic( array( 'type' => 'document_metadata_routed' ) );
$assert( 1 === count( $report->diagnostics() ), 'append-diagnostic' );

$nested_write_notice = false;
set_error_handler(
	static function ( int $severity, string $message ) use ( &$nested_write_notice ): bool {
		if ( str_contains( $message, 'Indirect modification of overloaded element' ) ) {
			$nested_write_notice = true;
			return true;
		}
		return false;
	}
);
$report['quality']['fallback_count'] = 99;
restore_error_handler();
$assert( $nested_write_notice, 'nested-arrayaccess-write-warns' );
$assert( 99 !== ( $report->quality()['fallback_count'] ?? null ), 'nested-arrayaccess-write-does-not-persist' );

$report->merge_quality( array( 'fallback_count' => 2 ) );
$assert( 2 === $report->quality()['fallback_count'], 'merge-quality' );

$roundtrip = $report->to_array();
$assert( is_array( $roundtrip ), 'to-array-is-array' );
$assert( 'typed-report' === $roundtrip['theme_slug'], 'to-array-preserves-writes' );
$assert( $roundtrip === Static_Site_Importer_Import_Report::from_array( $roundtrip )->to_array(), 'from-array-roundtrip' );

$unknown_threw = false;
try {
	$report->set( 'not_a_real_top_level_key', 1 );
} catch ( InvalidArgumentException $e ) {
	$unknown_threw = str_contains( $e->getMessage(), 'not_a_real_top_level_key' );
}
$assert( $unknown_threw, 'unknown-key-throws' );

// A stale envelope round-trips its unknown keys but never launders them into the schema.
$stale = Static_Site_Importer_Import_Report::from_array(
	array(
		'schema'        => Static_Site_Importer_Import_Report::SCHEMA,
		'retired_field' => 'carried',
	)
);
$assert( 'carried' === $stale->get( 'retired_field' ), 'stale-key-readable' );
$assert( 'carried' === ( $stale->to_array()['retired_field'] ?? null ), 'stale-key-round-trips' );
$stale_threw = false;
try {
	$stale->set( 'retired_field', 'rewritten' );
} catch ( InvalidArgumentException $e ) {
	$stale_threw = true;
}
$assert( $stale_threw, 'stale-key-is-not-writable' );

$isolated = Static_Site_Importer_Import_Report::from_array( array() );
$policy   = Static_Site_Importer_Asset_Reporter::initialize_report( $isolated, array() );
$assert( 'copy_to_theme' === $policy, 'asset-reporter-default-policy' );
$assert( 'theme' === $isolated->section( 'assets' )['policy'], 'asset-reporter-sets-policy' );
$assert( 'copy_to_theme' === $isolated->section( 'assets' )['local_policy'], 'asset-reporter-sets-local-policy' );
$assert( false === $isolated->section( 'asset_map' )['supplied'], 'asset-reporter-empty-map' );

$isolated = Static_Site_Importer_Import_Report::from_array( array() );
Static_Site_Importer_Document_Metadata_Reporter::record( $isolated, array() );
$assert( array() === $isolated->diagnostics(), 'metadata-reporter-ignores-missing-contract' );
Static_Site_Importer_Document_Metadata_Reporter::record(
	$isolated,
	array(
		'document_metadata' => array(
			'schema'      => 'blocks-engine/php-transformer/document-metadata/v1',
			'source_path' => 'website/index.html',
			'title'       => 'Home',
			'meta'        => array(),
			'links'       => array(),
			'styles'      => array(),
			'scripts'     => array(),
		),
	)
);
$assert( 'document_metadata_routed' === ( $isolated->diagnostics()[0]['type'] ?? '' ), 'metadata-reporter-appends-diagnostic' );
$assert( 'website/index.html' === ( $isolated->section( 'generated_theme' )['document_metadata']['source_path'] ?? '' ), 'metadata-reporter-stores-document-metadata' );

$compiler_warning = array(
	'code'     => 'normalizer_limit_warning',
	'severity' => 'warning',
	'message'  => 'A normalizer limit was reached after successful compilation.',
	'context'  => array(
		'rejected_count'   => 1,
		'rejected_by_code' => array( 'artifact_file_too_large' => 1 ),
		'samples'          => array( array( 'code' => 'artifact_file_too_large', 'bytes' => 16230577 ) ),
		'samples_omitted'  => 0,
	),
);
$compiler_plan = array(
	'schema'         => 'blocks-engine/wordpress-site-plan/v2',
	'diagnostics'    => array(),
	'quality'        => array(),
	'source'         => array(
		'schema'      => 'blocks-engine/php-transformer/site-artifact/v1',
		'source_hash' => 'compiler-warning-smoke',
		'entry_path'  => 'website/index.html',
		'provenance'  => array(),
	),
	'template_parts' => array(),
	'pages'          => array(),
	'writes'         => array(),
	'assets'         => array(),
);
$receipt = array(
	'plan'             => $compiler_plan,
	'theme'            => array( 'slug' => 'compiler-warning', 'dir' => sys_get_temp_dir() . '/compiler-warning' ),
	'completed'        => array( 'files' => array(), 'font_materialization' => array( 'files' => array() ) ),
	'existing_matches' => array( 'pages' => array() ),
	'extensions'       => array(),
);
$projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, array( 'compiler_diagnostics' => array( $compiler_warning ) ), array(), array(), array(), 'compiler-warning-run', array(), array() );
$persisted  = $projection['report']->to_array();
$assert( array( $compiler_warning ) === ( $persisted['diagnostics'] ?? null ), 'persisted-import-report-retains-compiler-warning' );
$summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $persisted, array() );
$assert( $compiler_warning['context'] === ( $summary['diagnostics'][0]['context'] ?? null ), 'compact-summary-retains-bounded-compiler-warning-context' );
$shell_receipt = $receipt;
$shell_receipt['plan']['template_parts'] = array(
	array( 'slug' => 'masthead', 'area' => 'header', 'placement' => array( 'kind' => 'shared_shell', 'excluded_template_slugs' => array( 'page-auth' ) ) ),
	array( 'slug' => 'header-alternate', 'placement' => array( 'kind' => 'shared_shell', 'excluded_template_slugs' => array( 'page-auth', 'page-standalone' ) ) ),
	array( 'slug' => 'footer', 'placement' => array( 'kind' => 'shared_shell', 'excluded_template_slugs' => array( 'page-auth' ) ) ),
	array( 'slug' => 'header-local', 'placement' => array( 'kind' => 'page', 'excluded_template_slugs' => array( 'page-stray' ) ) ),
	array( 'slug' => 'sidebar', 'placement' => array( 'kind' => 'shared_shell', 'excluded_template_slugs' => array( 'page-stray' ) ) ),
	array( 'slug' => 'footer-local', 'area' => 'uncategorized', 'placement' => array( 'kind' => 'shared_shell', 'excluded_template_slugs' => array( 'page-stray' ) ) ),
);
$shell_projection = Static_Site_Importer_Receipt_Projection::compose( $shell_receipt, array(), array(), array(), array(), 'shell-exclusions-run', array(), array() );
$assert(
	array( 'header' => array( 'page-auth', 'page-standalone' ), 'footer' => array( 'page-auth' ) ) === $shell_projection['report']['materialization_receipt']['scorecard_context']['shell_exclusions'],
	'receipt-merges-shared-shell-exclusions-by-explicit-or-conventional-area'
);
// A menu the scorecard expects a navigation reference for is one the plan
// declares as a navigation entity; a link inventory row (no entity token) is
// never saved as a wp_navigation menu, so no block can reference it.
$menu_receipt                  = $receipt;
$menu_receipt['plan']['menus'] = array(
	array( 'kind' => 'menu', 'source_path' => 'index.html', 'target_slug' => 'navigation', 'source_relation' => 'navigation_entity', 'order' => 0, 'items' => 3, 'block_markup' => '<!-- wp:navigation-link {"label":"One","url":"/one/"} /-->', 'token' => 'navigation-0123456789abcdef', 'reconciliation_identity' => str_repeat( 'a', 64 ) ),
	array( 'kind' => 'menu', 'source_path' => 'about.html', 'target_slug' => 'about', 'source_relation' => 'navigation_links', 'order' => 1, 'items' => 3 ),
);
$menu_projection = Static_Site_Importer_Receipt_Projection::compose( $menu_receipt, array(), array(), array(), array(), 'declared-menus-run', array(), array() );
$assert( 1 === ( $menu_projection['report']['materialization_receipt']['scorecard_context']['distinct_menus'] ?? null ), 'scorecard-counts-only-declared-navigation-entity-menus' );
$naming_receipt                                  = $receipt;
$naming_receipt['plan']['published_class_names'] = array( 'be-m-1' => 'acme-hero', 'be-m-2' => 'acme-hero', 'be-m-3' => 'acme-card' );
$naming_projection                               = Static_Site_Importer_Receipt_Projection::compose( $naming_receipt, array(), array(), array(), array(), 'published-engine-classes-run', array(), array() );
$assert( array( 'acme-hero', 'acme-card' ) === ( $naming_projection['report']['materialization_receipt']['scorecard_context']['published_engine_classes'] ?? null ), 'scorecard-receives-published-engine-classes' );
$skipped_asset_finding = array(
	'code'        => 'static_site_importer_non_static_file_skipped',
	'type'        => 'static-site-importer',
	'severity'    => 'warning',
	'stage'       => 'archive_intake',
	'source_path' => 'website/assets/style.php',
	'path'        => 'website/assets/style.php',
	'reason_code' => 'non_static_extension',
	'message'     => 'Skipped website/assets/style.php: only static content can be imported, so references to it are unresolved.',
);
$intake_projection     = Static_Site_Importer_Receipt_Projection::compose( $receipt, array( 'source_metadata' => array( 'intake_findings' => array( $skipped_asset_finding ) ) ), array(), array(), array(), 'intake-finding-run', array(), array() );
$intake_persisted      = $intake_projection['report']->to_array();
$assert( in_array( $skipped_asset_finding, $intake_persisted['diagnostics'] ?? array(), true ), 'persisted-import-report-retains-skipped-archive-asset-finding' );
$intake_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $intake_persisted, array() );
$assert( 'non_static_extension' === ( array_column( $intake_summary['diagnostics'] ?? array(), 'reason_code', 'source_path' )['website/assets/style.php'] ?? '' ), 'compact-summary-surfaces-skipped-archive-asset-finding' );

$unsafe_layout_artifact = array( 'files' => array( 'website/index.html' => '<div id="changed"></div>' ) );
$unsafe_layout_plan = array(
	'quality'     => array( 'metrics' => array( 'block_count' => 179, 'diagnostic_count' => 1 ) ),
	'diagnostics' => array( array( 'code' => 'author_layout_topology_changed', 'source_path' => 'website/index.html', 'selector' => 'div:nth-of-type(1)' ) ),
	'assets'      => array( array( 'source' => 'engine-support', 'content' => '.fixed-height{height:50px !important}' ) ),
	'pages'       => array( array( 'source_path' => 'website/index.html', 'resolved_block_markup' => '<div id="changed" class="fixed-height blocks-engine-css-owned-layout"></div>' ) ),
);
$unsafe_layout_diagnostics = Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $unsafe_layout_plan, $unsafe_layout_artifact );
$assert( 1 === count( $unsafe_layout_diagnostics ) && 50 === ( $unsafe_layout_diagnostics[0]['context']['fixed_height_px'] ?? 0 ), 'fixed-height-on-topology-changed-css-container-is-unsafe-layout-evidence' );
$safe_topology_plan = $unsafe_layout_plan;
$safe_topology_plan['assets'][0]['content'] = '.fixed-height{height:auto !important}';
$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $safe_topology_plan, $unsafe_layout_artifact ), 'topology-warning-without-generated-fixed-height-remains-reportable-not-fatal' );
$min_height_plan = $unsafe_layout_plan;
$min_height_plan['assets'][0]['content'] = '.fixed-height{min-height:640px !important}';
$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $min_height_plan, $unsafe_layout_artifact ), 'min-height-floor-on-topology-changed-css-container-is-not-unsafe-layout-evidence' );
$page_scope_coincidence_plan = $unsafe_layout_plan;
$page_scope_coincidence_plan['pages'][0]['resolved_block_markup'] = '<div id="changed" class="topology-target blocks-engine-css-owned-layout"></div><div class="fixed-height blocks-engine-css-owned-layout"></div>';
$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $page_scope_coincidence_plan, $unsafe_layout_artifact ), 'fixed-height-on-different-css-container-is-not-unsafe-layout-evidence' );
$legacy_topology_plan = $unsafe_layout_plan;
unset( $legacy_topology_plan['diagnostics'][0]['selector'] );
$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $legacy_topology_plan, $unsafe_layout_artifact ), 'topology-warning-without-definite-container-contract-is-not-unsafe-layout-evidence' );

// Compile through the public API: chrome moves into a part, so its source path
// would resolve to the unrelated fixed-height button in post content.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
$shifted_artifact = array(
	'entrypoint' => 'index.html',
	'files' => array(
		'index.html' => file_get_contents( __DIR__ . '/fixtures/topology-coordinate-space.html' ),
		'chat.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
	),
);
$shifted_result = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $shifted_artifact )->toArray();
$shifted_plan = $shifted_result['source_reports']['wordpress_site_plan'];
$shifted_topology = array_values( array_filter( $shifted_plan['diagnostics'], static fn( array $row ): bool => 'author_layout_topology_changed' === $row['code'] ) );
$assert( ! empty( $shifted_topology ) && 'div:nth-of-type(1) > div:nth-of-type(1)' === $shifted_topology[0]['selector'] && ! empty( $shifted_plan['template_parts'] ), 'reduced-page-produces-source-relative-topology-evidence-and-extracted-chrome' );
$shifted_targets = Static_Site_Importer_Stylesheet_Diagnostics::topology_selector_elements( $shifted_plan['pages'][0]['canonical_block_markup'], $shifted_topology[0]['selector'] );
$assert( 1 === count( $shifted_targets ) && 'button' === $shifted_targets[0]->getAttribute( 'id' ), 'source-selector-in-post-coordinates-hits-unrelated-button' );
$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $shifted_plan, $shifted_artifact ), 'source-chrome-selector-does-not-identify-post-content-button' );
foreach ( array( 'missing', 'duplicate-source', 'duplicate-output' ) as $identity_case ) {
	$identity_plan = $unsafe_layout_plan;
	$identity_artifact = $unsafe_layout_artifact;
	if ( 'missing' === $identity_case ) {
		$identity_artifact = array();
	} elseif ( 'duplicate-source' === $identity_case ) {
		$identity_artifact['files']['website/index.html'] .= '<div id="changed"></div>';
	} else {
		$identity_plan['pages'][0]['resolved_block_markup'] .= '<div id="changed"></div>';
	}
	$assert( array() === Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $identity_plan, $identity_artifact ), 'unproven-container-identity-is-not-fatal-' . $identity_case );
}
$multi_page_plan = $unsafe_layout_plan;
$multi_page_plan['pages'][] = array_merge( $unsafe_layout_plan['pages'][0], array( 'source_path' => 'website/second.html' ) );
$multi_page_plan['diagnostics'][] = array_merge( $unsafe_layout_plan['diagnostics'][0], array( 'source_path' => 'website/second.html' ) );
$multi_page_plan['diagnostics'][] = $multi_page_plan['diagnostics'][0];
$multi_page_artifact = $unsafe_layout_artifact;
$multi_page_artifact['files']['website/second.html'] = $unsafe_layout_artifact['files']['website/index.html'];
$assert( array( 'website/index.html', 'website/second.html' ) === array_column( Static_Site_Importer_Stylesheet_Diagnostics::unsafe_layout_constraint_diagnostics( $multi_page_plan, $multi_page_artifact ), 'source_path' ), 'unsafe-class-is-reported-on-each-page-without-duplicates' );

$unsafe_report = Static_Site_Importer_Import_Report::from_array( array( 'quality' => $unsafe_layout_plan['quality'], 'diagnostics' => $unsafe_layout_diagnostics, 'blocks_engine' => array( 'plan_summary' => $unsafe_layout_plan ) ) );
$unsafe_quality = Static_Site_Importer_Report_Diagnostics::finalize_report( $unsafe_report, array( 'fail_on_quality' => true ) );
$unsafe_summary = $unsafe_report['compact_summary'];
$assert( false === $unsafe_quality['pass'] && false === $unsafe_quality['fail_import'] && 1 === $unsafe_quality['unsafe_layout_constraint_count'] && in_array( 'unsafe_layout_constraint', $unsafe_quality['failure_reasons'], true ), 'quality-reports-unsafe-layout-constraint' );
$assert( true === ( $unsafe_summary['compiler']['available'] ?? false ) && 179 === ( $unsafe_summary['compiler']['block_count'] ?? 0 ) && 1 === ( $unsafe_summary['compiler']['page_count'] ?? 0 ), 'compact-summary-derives-compiler-evidence-from-canonical-plan' );
$assert( 'unverified' === ( $unsafe_summary['gutenberg_save_validation'] ?? '' ), 'compact-summary-marks-gutenberg-save-validation-unverified' );
$assert( 'unverified' === ( $unsafe_report['import_validation_result']['quality_gates']['gutenberg_block_validation']['status'] ?? '' ), 'validation-result-keeps-unrun-gutenberg-save-validation-unverified' );
$assert( null === ( $unsafe_summary['invalid_block_count'] ?? null ) && 0 === ( $unsafe_summary['parser_invalid_block_count'] ?? -1 ), 'unverified-editor-validation-leaves-total-invalid-count-null-and-retains-parser-count' );
$editor_evidence = array(
	'schema'            => 'static-site-importer/runtime-editor-validation/v1',
	'validation_method' => 'wp.blocks.validateBlock',
	'total_blocks'      => 4,
	'invalid_blocks'    => 3,
	'results'           => array(
		array( 'name' => 'core/video', 'route' => '/', 'block_path' => '1.0', 'is_valid' => false, 'issues' => array( 'Expected attributes %o, instead saw %o.' ) ),
		array( 'name' => 'ssi-imported-site/authored-button', 'route' => '/actualites', 'block_path' => '1.0.3.1.0', 'is_valid' => false, 'issues' => array( 'Expected attribute `%s` of value `%s`, saw `%s`.' ) ),
		array( 'name' => 'ssi-imported-site/authored-button', 'route' => '/actualites', 'block_path' => '1.0.4.1.0', 'is_valid' => false, 'issues' => array( 'Expected attribute `%s` of value `%s`, saw `%s`.' ) ),
		array( 'name' => 'core/paragraph', 'block_path' => '3', 'is_valid' => true, 'issues' => array() ),
	),
);
$editor_gate = Static_Site_Importer_Diagnostic_Projection::gutenberg_block_validation_gate( $editor_evidence );
$assert( 'failed' === ( $editor_gate['status'] ?? '' ) && 3 === ( $editor_gate['invalid_block_count'] ?? 0 ), 'measured-editor-validation-counts-the-three-real-invalid-blocks' );
$assert( 'core/video' === ( $editor_gate['findings'][0]['block_name'] ?? '' ) && '/' === ( $editor_gate['findings'][0]['path'] ?? '' ) && '1.0' === ( $editor_gate['findings'][0]['block_path'] ?? '' ) && 'Expected attributes %o, instead saw %o.' === ( $editor_gate['findings'][0]['issue'] ?? '' ), 'measured-editor-validation-retains-video-path-and-issue' );
$assert( '/actualites' === ( $editor_gate['findings'][1]['path'] ?? '' ) && 'ssi-imported-site/authored-button' === ( $editor_gate['findings'][1]['block_name'] ?? '' ), 'measured-editor-validation-retains-authored-button-route' );
$incomplete_editor_gate = Static_Site_Importer_Diagnostic_Projection::gutenberg_block_validation_gate( array_merge( $editor_evidence, array( 'total_blocks' => 5 ) ) );
$assert( 'unverified' === ( $incomplete_editor_gate['status'] ?? '' ) && null === ( $incomplete_editor_gate['invalid_block_count'] ?? null ), 'incomplete-editor-validation-evidence-remains-unverified' );
$capture_excerpt = file_get_contents( __DIR__ . '/fixtures/soscalvaires-editor-validation/video.html' );
$assert( is_string( $capture_excerpt ) && str_contains( $capture_excerpt, 'data-autoplay="true"' ) && str_contains( $capture_excerpt, 'playsinline=""' ) && str_contains( $capture_excerpt, '67497230361e910ccb81de3f_vide' ), 'regression-context-is-trimmed-from-the-real-soscalvaires-capture' );
$unsafe_report['gutenberg_editor_validation'] = $editor_evidence;
$measured_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $unsafe_report, $unsafe_quality );
$assert( 3 === ( $measured_summary['invalid_block_count'] ?? 0 ) && 0 === ( $measured_summary['parser_invalid_block_count'] ?? -1 ), 'receipt-combines-editor-invalid-count-and-preserves-parser-count' );
$assert( (bool) $unsafe_quality['pass'] === ( $measured_summary['quality_pass'] ?? null ), 'editor-validation-evidence-does-not-change-conversion-quality-policy' );
$assert( 'wp.blocks.validateBlock' === ( $unsafe_report['import_validation_result']['quality_gates']['gutenberg_block_validation']['method'] ?? '' ), 'validation-result-names-the-missing-gutenberg-method' );
$assert( 'unverified' === ( $unsafe_report['visual_parity_artifacts']['artifacts']['block_validation']['status'] ?? '' ), 'block-validation-artifact-is-unverified-without-validateBlock' );
$assert( 'not_run' === ( $unsafe_report['visual_parity_artifacts']['artifacts']['block_validation']['validation_method'] ?? '' ), 'block-validation-artifact-does-not-imply-validateBlock' );

$nested_context = array();
for ( $index = 0; $index < 20; ++$index ) {
	$nested_context[ 'outer-' . $index . '-' . str_repeat( 'key-', 100 ) ] = array(
		'inner-' . $index . '-' . str_repeat( 'key-', 100 ) => array(
			'empty-' . $index . '-' . str_repeat( 'key-', 100 ) => array(),
			'value-' . $index . '-' . str_repeat( 'key-', 100 ) => str_repeat( 'payload-', 100 ),
		),
	);
}
$single_compiler_diagnostic = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize(
	array(
		array(
			'code'     => 'nested-context-boundary',
			'severity' => 'notice',
			'message'  => 'Nested compiler context must remain serializable and bounded.',
			'context'  => $nested_context,
		)
	)
);
$single_context      = $single_compiler_diagnostic[0]['context'] ?? null;
$single_context_json = is_array( $single_context ) ? json_encode( $single_context ) : false;
$assert( 'nested-context-boundary' === ( $single_compiler_diagnostic[0]['code'] ?? '' ) && 'notice' === ( $single_compiler_diagnostic[0]['severity'] ?? '' ), 'single-compiler-diagnostic-preserves-expected-fields' );
$assert( is_string( $single_context_json ) && strlen( $single_context_json ) <= 4096, 'single-compiler-diagnostic-bounds-json-keys-delimiters-and-empty-arrays' );

$normal_provenance_diagnostic = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize(
	array( array( 'source' => 'artifact', 'stage' => 'compile' ) )
);
$assert( 'artifact' === ( $normal_provenance_diagnostic[0]['source'] ?? '' ) && 'compile' === ( $normal_provenance_diagnostic[0]['stage'] ?? '' ), 'single-compiler-diagnostic-retains-scalar-source-and-stage' );
$provenance_diagnostic = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize(
	array(
		array(
			'code'     => 'provenance-boundary',
			'severity' => 'notice',
			'message'  => 'Compiler provenance is a bounded projection.',
			'context'  => array( 'preserved' => true ),
			'source'   => 'compiler/' . str_repeat( 'source-', 30 ),
			'stage'    => 'materialize/' . str_repeat( 'stage-', 30 ),
			'unknown'  => 'omitted',
		)
	)
);
$provenance_row  = $provenance_diagnostic[0] ?? array();
$provenance_json = json_encode( $provenance_row, JSON_INVALID_UTF8_SUBSTITUTE );
$assert( 'provenance-boundary' === ( $provenance_row['code'] ?? '' ) && 'notice' === ( $provenance_row['severity'] ?? '' ) && array( 'preserved' => true ) === ( $provenance_row['context'] ?? null ), 'single-compiler-diagnostic-preserves-code-severity-and-context' );
$assert( 'compiler/' === substr( (string) ( $provenance_row['source'] ?? '' ), 0, 9 ) && 128 === strlen( (string) ( $provenance_row['source'] ?? '' ) ) && 'materialize/' === substr( (string) ( $provenance_row['stage'] ?? '' ), 0, 12 ) && 128 === strlen( (string) ( $provenance_row['stage'] ?? '' ) ), 'single-compiler-diagnostic-caps-scalar-source-and-stage' );
$assert( ! isset( $provenance_row['unknown'] ) && is_string( $provenance_json ) && strlen( $provenance_json ) <= 4096, 'single-compiler-diagnostic-omits-unknown-fields-and-remains-valid-json' );
$array_provenance_diagnostic = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize(
	array( array( 'source' => array( 'not' => 'scalar' ), 'stage' => array( 'not' => 'scalar' ) ) )
);
$assert( ! isset( $array_provenance_diagnostic[0]['source'], $array_provenance_diagnostic[0]['stage'] ), 'compiler-diagnostic-omits-non-scalar-provenance' );

$adversarial_compiler_diagnostics = array();
for ( $index = 0; $index < 80; ++$index ) {
	$adversarial_compiler_diagnostics[] = array(
		'code'     => 'compiler-' . $index,
		'severity' => 0 === $index % 7 ? 'error' : 'warning',
		'message'  => str_repeat( 'message-', 200 ),
		'context'  => array( 'nested' => array( 'again' => array( 'payload' => str_repeat( 'context-', 1000 ), 'extra' => array( 'discard' => true ) ) ) ),
	);
}
$adversarial_compiler_diagnostics[] = $adversarial_compiler_diagnostics[ 79 ];
$adversarial_projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, array( 'compiler_diagnostics' => $adversarial_compiler_diagnostics ), array(), array(), array(), 'compiler-adversarial-run', array(), array() );
$adversarial_report     = $adversarial_projection['report'];
$adversarial_quality    = Static_Site_Importer_Report_Diagnostics::finalize_report( $adversarial_report, array() );
$adversarial_persisted  = $adversarial_report->to_array();
$adversarial_summary    = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $adversarial_persisted, $adversarial_quality );
$aggregate              = $adversarial_persisted['diagnostics'][0] ?? array();
$aggregate_context_json = json_encode( $aggregate['context'] ?? array() );
$summary_context_json   = json_encode( $adversarial_summary['diagnostics'][0]['context'] ?? array() );
$assert( 1 === count( $adversarial_persisted['diagnostics'] ?? array() ), 'final-receipt-has-one-compiler-aggregate' );
$assert( 'compiler_diagnostics_aggregated' === ( $aggregate['code'] ?? '' ), 'final-receipt-retains-compiler-aggregate-code' );
$assert( 81 === ( $aggregate['context']['diagnostic_count'] ?? 0 ) && 12 === ( $aggregate['context']['diagnostic_by_severity']['error'] ?? 0 ) && 69 === ( $aggregate['context']['diagnostic_by_severity']['warning'] ?? 0 ) && 61 === ( $aggregate['context']['code_occurrences_omitted'] ?? 0 ) && ! isset( $aggregate['context']['codes_omitted'] ), 'final-receipt-retains-truthful-compiler-counts' );
$assert( 5 === count( $aggregate['context']['samples'] ?? array() ) && 76 === ( $aggregate['context']['samples_omitted'] ?? -1 ), 'final-receipt-bounds-compiler-samples' );
$assert( 20 === count( $aggregate['context']['diagnostic_by_code'] ?? array() ), 'final-receipt-bounds-compiler-code-categories' );
$assert( is_string( $aggregate_context_json ) && strlen( $aggregate_context_json ) <= 4096, 'final-receipt-bounds-compiler-context' );
$assert( 1 === count( $adversarial_summary['diagnostics'] ?? array() ), 'compact-cli-summary-does-not-duplicate-staged-compiler-warning' );
$assert( is_string( $summary_context_json ) && strlen( $summary_context_json ) <= 4096, 'final-apply-summary-keeps-compiler-aggregate-bounded' );

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: import report smoke passed (' . $assertions . " assertions)\n";
