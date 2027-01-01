<?php
/**
 * Loss-ledger coverage for the import report.
 *
 * A site plan carrying every degrade code SSI and Blocks Engine register, plus
 * self-describing source findings (docs/contracts/website-artifact-evidence.md),
 * is projected through Receipt_Projection::compose() and finalized. Each code must land as an
 * accepted, reported loss with its unit and owning layer; every row must carry
 * the canonical finding fields; and the compact summary must keep code,
 * location and metrics, count losses, and keep losses ahead of informational
 * rows under its row cap.
 *
 * Run from the repository root:
 * php tests/smoke-import-report-loss-ledger.php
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

$static_site_importer_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( is_readable( $static_site_importer_autoload ) ) {
	require_once $static_site_importer_autoload;
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-product-handoff-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-import-report.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-loss-classes.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-source-findings.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-contract.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-artifact-diagnostics-adapter.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-report-diagnostics.php';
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

$be_compiler  = 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler';
$be_manifest  = 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\RuntimeEntityManifest';
$be_transform = 'Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer';

/*
 * Producer rows in the shapes Blocks Engine and SSI emit them today: flat
 * site-plan rows, ArtifactCompiler::diagnostic() rows with the page nested in
 * `context`, runtime manifest rows with `metrics`, and SSI's intake finding.
 */
$plan_rows = array(
	array(
		'code'        => 'page_compile_omitted',
		'severity'    => 'warning',
		'unit'        => 'page',
		'source_path' => 'website/pricing.html',
		'reason_code' => 'page_compile_representability_limit',
		'message'     => 'Form layout graph exceeds its node limit.',
	),
	array(
		'code'     => 'editability_policy_degraded',
		'severity' => 'warning',
		'message'  => 'website/about.html wrapper_to_content_ratio 9 exceeds 6.',
		'source'   => $be_compiler,
		'context'  => array(
			'policy_schema' => 'blocks-engine/editability-policy/v1',
			'metric'        => 'wrapper_to_content_ratio',
			'actual'        => 9,
			'maximum'       => 6,
			'source_path'   => 'website/about.html',
		),
	),
	array(
		'code'     => 'html_include_budget_exceeded',
		'severity' => 'warning',
		'message'  => 'A document exceeds the include count; its includes were left unexpanded.',
		'source'   => $be_compiler,
		'context'  => array(
			'source_path' => 'website/includes.html',
			'reason'      => 'html_include_count_exceeded: website/includes.html',
		),
	),
	array(
		'code'     => 'html_include_directive_ignored',
		'severity' => 'warning',
		'message'  => 'A document has a non-standard or unresolvable include directive; its includes were left unexpanded.',
		'source'   => $be_compiler,
		'context'  => array(
			'source_path' => 'website/directive.html',
			'reason'      => 'html_include_missing_path: partials/nav.html',
		),
	),
	array(
		'code'        => 'glyph_color_undecodable',
		'severity'    => 'warning',
		'message'     => 'A social icon glyph could not be decoded by this PHP image library, so its authored icon colour was not carried and core default icon colours apply.',
		'source'      => $be_transform,
		'mime_type'   => 'image/webp',
		'src'         => 'website/icons/x.webp',
		'source_path' => 'website/index.html',
	),
	array(
		'code'        => 'wordpress_site_plan_omitted_link_declaration',
		'severity'    => 'warning',
		'message'     => 'Omitted /manifest.json (manifest declaration), which names neither a captured asset nor an artifact route.',
		'source_path' => 'website/index.html',
		'rel'         => 'manifest',
		'value'       => '/manifest.json',
		'reason_code' => 'unresolved_local_url',
	),
	array(
		'code'          => 'wordpress_site_plan_unresolved_navigation_link',
		'severity'      => 'warning',
		'message'       => '3 more unresolved navigation links were resolved or neutralized; omitted from this diagnostic list.',
		'reason'        => 'truncated',
		'omitted_count' => 3,
	),
	array(
		'code'        => 'runtime_entity_dropped',
		'severity'    => 'warning',
		'message'     => 'A generated runtime entity was dropped with its bindings, so its block stays static.',
		'source'      => $be_manifest,
		'unit'        => 'item',
		'source_path' => 'website/shop.html',
		'selector'    => '.product-card',
		'reason_code' => 'runtime_entity_exceeds_byte_limit',
		'metrics'     => array(
			'bytes'       => 70000,
			'limit_bytes' => 65536,
		),
	),
	array(
		'code'            => 'runtime_declaration_dropped',
		'severity'        => 'warning',
		'message'         => 'The generated product entity collection was dropped with its dependency and bindings.',
		'source'          => $be_manifest,
		'unit'            => 'declaration',
		'source_path'     => 'website/shop.html',
		'declaration_key' => 'entity_collection:product',
		'reason_code'     => 'runtime_declaration_manifest_exceeds_byte_limit',
		'metrics'         => array(
			'entity_count' => 400,
			'limit_bytes'  => 65536,
		),
	),
	array(
		'code'        => 'runtime_dependency_target_missing',
		'severity'    => 'warning',
		'message'     => 'Script website/app.js references #slider, but the generated block markup does not expose that DOM target.',
		'source'      => $be_compiler,
		'unit'        => 'block',
		'source_path' => 'website/index.html',
		'selector'    => '#slider',
		'script_path' => 'website/app.js',
	),
	array(
		'code'                  => 'wordpress_site_plan_colliding_asset_target',
		'severity'              => 'warning',
		'unit'                  => 'asset',
		'message'               => 'Two assets resolved to one target with different content; the later one was given a suffixed target.',
		'source_path'           => 'website/b/style.css',
		'reason_code'           => 'colliding_asset_target',
		'colliding_source_path' => 'website/a/style.css',
		'target_path'           => 'assets/style.css',
		'resolved_target_path'  => 'assets/style-2.css',
		'omitted_count'         => 1,
	),
	array(
		'code'          => 'runtime_entity_binding_unanchored',
		'severity'      => 'warning',
		'unit'          => 'binding',
		'message'       => 'A runtime entity binding names no emitted anchor; the binding was dropped.',
		'source_path'   => 'website/shop.html',
		'reason_code'   => 'binding_anchor_missing',
		'entity_id'     => 'product-1',
		'omitted_count' => 1,
	),
	array(
		'code'                   => 'runtime_form_graph_rejected',
		'severity'               => 'warning',
		'message'                => 'A generic form layout graph failed its structural contract and was omitted from the runtime entity.',
		'source_path'            => 'website/contact.html',
		'selector'               => 'form#contact',
		'graph'                  => 'layout graph',
		'control_count'          => 4,
		'entity_schema'          => 'generic/forms/v1',
		'reason_code'            => 'runtime_form_graph_rejected',
		'pattern_family'         => 'interactive_form',
		'repair_bucket'          => 'materialize_form_provider',
		'suggested_repair_class' => 'materialize_form_provider',
		'source'                 => $be_compiler,
	),
	array(
		'code'                    => 'runtime_declaration_rejected',
		'type'                    => 'static-site-importer',
		'severity'                => 'warning',
		'stage'                   => 'entity_materialization',
		'unit'                    => 'item',
		'owning_layer'            => 'blocks-engine',
		'message'                 => 'The forms declaration was dropped: 1 of 1 declared forms failed SSI provider validation ($.forms[0].control_topology: control_topology violates the producer contract). The imported pages keep their converted source markup and its runtime bindings are ignored.',
		'source_path'             => 'website/contact.html',
		'path'                    => '$.forms[0].control_topology',
		'declaration_id'          => str_repeat( 'a', 64 ),
		'entity_collection'       => 'forms',
		'declared_count'          => 1,
		'accepted_count'          => 0,
		'rejected_count'          => 1,
	),
	array(
		'code'          => 'document_head_element_dropped',
		'severity'      => 'warning',
		'unit'          => 'item',
		'message'       => 'Document head <meta> http-equiv=x-ua-compatible is not rendered by WordPress (unrendered); it was dropped.',
		'source_path'   => 'website/index.html',
		'reason_code'   => 'unrendered',
		'tag'           => 'meta',
		'name'          => 'http-equiv=x-ua-compatible',
		'omitted_count' => 1,
	),
);
$intake_row = array(
	'code'        => 'static_site_importer_non_static_file_skipped',
	'type'        => 'static-site-importer',
	'severity'    => 'warning',
	'stage'       => 'archive_intake',
	'source_path' => 'website/assets/style.php',
	'path'        => 'website/assets/style.php',
	'reason_code' => 'non_static_extension',
	'message'     => 'Skipped website/assets/style.php: only static content can be imported, so references to it are unresolved.',
);
// Other intake decisions, including evidence omitted without losing a page.
$more_intake_rows = array(
	array(
		'code'        => 'static_site_importer_non_static_page_dropped',
		'type'        => 'static-site-importer',
		'severity'    => 'warning',
		'stage'       => 'content_policy',
		'source_path' => 'website/blog/feed.php',
		'path'        => 'website/blog/feed.php',
		'reason_code' => 'non_static_extension',
		'message'     => 'Dropped page website/blog/feed.php because it is not static content; the remaining pages import.',
	),
	array(
		'code'        => 'static_site_importer_archive_entry_skipped',
		'type'        => 'static-site-importer',
		'severity'    => 'warning',
		'stage'       => 'archive_intake',
		'source_path' => 'website/assets/clip.mp4',
		'path'        => 'website/assets/clip.mp4',
		'reason_code' => 'entry_uncompressed_bytes_exceeded',
		'metrics'     => array( 'uncompressed_bytes' => 30000000 ),
		'message'     => 'Skipped website/assets/clip.mp4: the archive entry exceeds the entry_uncompressed_bytes limit, so references to it are unresolved.',
	),
	array(
		'code'     => 'static_site_importer_capture_report_skipped',
		'severity' => 'warning',
		'stage'    => 'bundle_intake',
		'path'     => 'interaction-states.json',
		'metrics'  => array( 'bytes' => 33554433, 'max_bytes' => 33554432 ),
		'message'  => 'Skipped the declared capture report interaction-states.json (33554433 bytes): it exceeds the 32 MiB report limit (33554432 bytes).',
	),
	array(
		'code'        => 'static_site_importer_svg_active_content_removed',
		'type'        => 'static-site-importer',
		'severity'    => 'warning',
		'stage'       => 'content_policy',
		'source_path' => 'website/assets/logo.svg',
		'path'        => 'website/assets/logo.svg',
		'reason_code' => 'svg_active_content_removed',
		'message'     => 'Removed script and other active content from website/assets/logo.svg; its artwork imports.',
	),
	array(
		'code'        => 'static_site_importer_url_route_omitted',
		'type'        => 'static-site-importer',
		'severity'    => 'warning',
		'stage'       => 'url_collection',
		'url'         => 'https://example.com/gone/',
		'reason_code' => 'static_site_importer_url_http_status',
		'message'     => 'Omitted route https://example.com/gone/ because it could not be collected (The URL returned HTTP status 404.); the remaining routes import.',
	),
);
// Compiler file drops, as Blocks Engine emits them in the plan; re-owned as omitted files.
$compiler_drop_rows = array(
	array(
		'code'     => 'artifact_inputs_rejected',
		'severity' => 'warning',
		'source'   => 'artifact_normalization',
		'context'  => array( 'rejected_by_code' => array( 'file_limit_exceeded' => 20 ) ),
	),
	array(
		'code'     => 'artifact_file_too_large',
		'severity' => 'warning',
		'source'   => 'artifact_normalization',
		'path'     => 'website/assets/huge.svg',
		'context'  => array( 'file_size' => 10485761 ),
	),
);
// A font face the materializer could not localize, as the receipt records it.
$font_row = array(
	'code'        => 'font_face_unavailable',
	'type'        => 'font_face_unavailable',
	'severity'    => 'warning',
	'stage'       => 'font_materialization',
	'reason'      => 'producer_font_fetch_failed',
	'reason_code' => 'producer_font_fetch_failed',
	'resolution'  => 'dropped',
	'url'         => 'https://fonts.example.test/inter.woff2',
	'message'     => 'The font face for Inter was unavailable (producer_font_fetch_failed) and was dropped; the theme uses its fallback font.',
);
$font_source_row = array(
	'code'        => 'font_producer_source_unavailable',
	'type'        => 'font_producer_source_unavailable',
	'severity'    => 'warning',
	'stage'       => 'font_materialization',
	'reason_code' => 'webfont_import_unsupported_provider',
	'source_path' => 'website/assets/style.css',
	'message'     => 'A web font source could not be materialized (webfont_import_unsupported_provider).',
);
// An image the Media Library refused, as the receipt records it.
$media_row = array(
	'code'        => 'media_library_asset_unavailable',
	'type'        => 'media_library_asset_unavailable',
	'severity'    => 'warning',
	'stage'       => 'media_library',
	'reason'      => 'media_library_upload_failed',
	'reason_code' => 'media_library_upload_failed',
	'resolution'  => 'theme_file',
	'source_path' => 'website/images/banner.webp',
	'target_path' => 'assets/website/images/banner.webp',
	'message'     => 'The image website/images/banner.webp could not be added to the Media Library (media_library_upload_failed); it is served from the theme instead.',
);
// Source findings, as intake reads them from `source-findings.json`: each row names its own class, unit and layer.
$source_finding = static fn( string $code, string $loss_class, string $unit, string $route, string $path = '' ): array => array(
	'code'         => $code,
	'severity'     => 'warning',
	'unit'         => $unit,
	'loss_class'   => $loss_class,
	'location'     => array_filter(
		array(
			'url'  => 'https://example.com/' . $route,
			'path' => $path,
		)
	),
	'message'      => $code . ' on ' . $route,
	'owning_layer' => 'example-capture',
);
$source_rows    = Static_Site_Importer_Source_Findings::findings(
	array(
		'findings' => array(
			$source_finding( 'route_capture_failed', 'omitted_unit', 'route', 'slow/' ),
			$source_finding( 'route_export_failed', 'omitted_unit', 'route', 'pricing-export/' ),
			$source_finding( 'route_path_collision', 'omitted_unit', 'route', 'a.html' ),
			$source_finding( 'route_off_origin', 'omitted_unit', 'route', 'elsewhere/' ),
			$source_finding( 'route_profile_uncaptured', 'omitted_unit', 'profile', 'tablet/', 'tablet/index.html' ),
			$source_finding( 'route_capture_skipped_budget', 'omitted_unit', 'route', 'archive/page-9/' ),
			$source_finding( 'asset_exceeds_file_limit', 'omitted_unit', 'asset', 'media/', 'assets/tour.mp4' ),
			$source_finding( 'route_capture_degraded', 'degraded_unit', 'route', 'about/', 'about/index.html' ),
			$source_finding( 'stylesheet_unparseable', 'degraded_unit', 'stylesheet', 'styled/', 'assets/site.css' ),
			$source_finding( 'native_timeline_unproven', 'degraded_unit', 'block', 'motion/', 'motion/index.html' ),
			$source_finding( 'disclosure_unrestored', 'degraded_unit', 'block', 'faq/', 'faq/index.html' ),
		),
	)
);
$source_expected = array(
	'route_capture_failed'         => array( 'omitted_unit', 'route', 'example-capture', 'https://example.com/slow/' ),
	'route_export_failed'          => array( 'omitted_unit', 'route', 'example-capture', 'https://example.com/pricing-export/' ),
	'route_path_collision'         => array( 'omitted_unit', 'route', 'example-capture', 'https://example.com/a.html' ),
	'route_off_origin'             => array( 'omitted_unit', 'route', 'example-capture', 'https://example.com/elsewhere/' ),
	'route_profile_uncaptured'     => array( 'omitted_unit', 'profile', 'example-capture', 'website/tablet/index.html' ),
	'route_capture_skipped_budget' => array( 'omitted_unit', 'route', 'example-capture', 'https://example.com/archive/page-9/' ),
	'asset_exceeds_file_limit'     => array( 'omitted_unit', 'asset', 'example-capture', 'website/assets/tour.mp4' ),
	'route_capture_degraded'       => array( 'degraded_unit', 'route', 'example-capture', 'website/about/index.html' ),
	'stylesheet_unparseable'       => array( 'degraded_unit', 'stylesheet', 'example-capture', 'website/assets/site.css' ),
	'native_timeline_unproven'     => array( 'degraded_unit', 'block', 'example-capture', 'website/motion/index.html' ),
	'disclosure_unrestored'        => array( 'degraded_unit', 'block', 'example-capture', 'website/faq/index.html' ),
);

$expected = array(
	'page_compile_omitted'                           => array( 'page_compile_omitted', 'page', 'blocks-engine', 'website/pricing.html' ),
	'editability_policy_degraded'                    => array( 'degraded_unit', 'page', 'blocks-engine', 'website/about.html' ),
	'html_include_budget_exceeded'                   => array( 'degraded_unit', 'page', 'blocks-engine', 'website/includes.html' ),
	'html_include_directive_ignored'                 => array( 'degraded_unit', 'page', 'blocks-engine', 'website/directive.html' ),
	'glyph_color_undecodable'                        => array( 'degraded_unit', 'item', 'blocks-engine', 'website/index.html' ),
	'wordpress_site_plan_unresolved_navigation_link' => array( 'degraded_unit', 'item', 'blocks-engine', '' ),
	'runtime_dependency_target_missing'              => array( 'degraded_unit', 'block', 'blocks-engine', 'website/index.html' ),
	'wordpress_site_plan_colliding_asset_target'     => array( 'degraded_unit', 'asset', 'blocks-engine', 'website/b/style.css' ),
	'wordpress_site_plan_omitted_link_declaration'   => array( 'omitted_unit', 'item', 'blocks-engine', 'website/index.html' ),
	'runtime_entity_dropped'                         => array( 'omitted_unit', 'item', 'blocks-engine', 'website/shop.html' ),
	'runtime_declaration_dropped'                    => array( 'omitted_unit', 'declaration', 'blocks-engine', 'website/shop.html' ),
	'runtime_entity_binding_unanchored'              => array( 'omitted_unit', 'binding', 'blocks-engine', 'website/shop.html' ),
	'runtime_form_graph_rejected'                    => array( 'omitted_unit', 'item', 'blocks-engine', 'website/contact.html' ),
	'runtime_declaration_rejected'                   => array( 'degraded_unit', 'item', 'blocks-engine', 'website/contact.html' ),
	'document_head_element_dropped'                  => array( 'omitted_unit', 'item', 'blocks-engine', 'website/index.html' ),
	'static_site_importer_non_static_file_skipped'   => array( 'omitted_unit', 'file', 'static-site-importer', 'website/assets/style.php' ),
	'static_site_importer_non_static_page_dropped'   => array( 'omitted_unit', 'page', 'static-site-importer', 'website/blog/feed.php' ),
	'static_site_importer_svg_active_content_removed' => array( 'degraded_unit', 'file', 'static-site-importer', 'website/assets/logo.svg' ),
	'static_site_importer_script_content_dropped'     => array( 'degraded_unit', 'block', 'static-site-importer', 'website/work.html' ),
	'static_site_importer_archive_entry_skipped'     => array( 'omitted_unit', 'file', 'static-site-importer', 'website/assets/clip.mp4' ),
	'static_site_importer_capture_report_skipped'     => array( 'omitted_unit', 'report', 'static-site-importer', 'interaction-states.json' ),
	'static_site_importer_url_route_omitted'         => array( 'omitted_unit', 'route', 'static-site-importer', 'https://example.com/gone/' ),
	'font_face_unavailable'                          => array( 'omitted_unit', 'asset', 'static-site-importer', 'https://fonts.example.test/inter.woff2' ),
	'font_producer_source_unavailable'               => array( 'omitted_unit', 'asset', 'static-site-importer', 'website/assets/style.css' ),
	'media_library_asset_unavailable'                => array( 'degraded_unit', 'asset', 'static-site-importer', 'website/images/banner.webp' ),
	'provider_purchase_action_omitted'               => array( 'omitted_unit', 'control', 'static-site-importer', 'website/product/lamp.html' ),
	'overlapping_provider_binding'                   => array( 'omitted_unit', 'control', 'static-site-importer', 'website/product/lamp.html' ),
	'omitted_artifact_files'                         => array( 'omitted_unit', 'file', 'blocks-engine', 'artifact_normalization' ),
	'omitted_artifact_file'                          => array( 'omitted_unit', 'file', 'blocks-engine', 'artifact_normalization' ),
);

// The conversion that keeps a design's HTML reports these. They pass through the same ledger.
$kept = array(
	'original_html_article_lists_fixed'      => 'site',
	'original_html_article_unclear'          => 'page',
	'original_html_articles_undated'         => 'page',
	'original_html_base_address_ignored'     => 'page',
	'original_html_fields_without_form'      => 'item',
	'original_html_form_left_alone'          => 'item',
	'original_html_form_notice_to_check'     => 'item',
	'original_html_form_own_ending_left_out' => 'item',
	'original_html_form_server_missing'      => 'item',
	'original_html_form_with_upload_not_sent' => 'item',
	'original_html_page_drawn_by_script'     => 'page',
	'static_site_importer_original_html_article_kept_as_page' => 'page',
	'static_site_importer_original_html_forms_not_connected' => 'item',
	'static_site_importer_original_html_icon_only_in_theme' => 'asset',
	'static_site_importer_original_html_unavailable' => 'site',
);
foreach ( $kept as $code => $unit ) {
	$row = Static_Site_Importer_Diagnostic_Loss_Classes::reown_reported_loss( array( 'code' => $code ) );
	$assert( array( 'degraded_unit', $unit, str_starts_with( $code, 'static' ) ? 'static-site-importer' : 'blocks-engine' ) === array( $row['loss_class'] ?? '', $row['unit'] ?? '', $row['owning_layer'] ?? '' ), 'reported-loss-' . $code );
}

// The registry names every ledger code, and nothing else.
$codes = array_keys( $expected + $kept );
$registry = Static_Site_Importer_Diagnostic_Loss_Classes::reported_loss_codes();
$assert( $codes == array_keys( $registry ), 'registry-covers-ledger-codes', implode( ',', array_diff( $codes, array_keys( $registry ) ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Order-insensitive key set comparison.

// Classification by code beats the contract lane and the heuristic.
foreach ( array_merge( $plan_rows, array( $intake_row ), $more_intake_rows, array( $font_row, $font_source_row, $media_row ), array_map( array( Static_Site_Importer_Diagnostic_Loss_Classes::class, 'reown_compiler_file_drop' ), $compiler_drop_rows ) ) as $row ) {
	$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $row );
	$assert(
		$expected[ $row['code'] ][0] === $provenance['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_CODE === $provenance['source'],
		'classified-by-code-' . $row['code'],
		'got: ' . $provenance['class'] . ' via ' . $provenance['source']
	);
}

// A source finding is classified by the loss class it declares.
foreach ( $source_rows as $row ) {
	$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $row );
	$assert(
		$source_expected[ $row['code'] ][0] === $provenance['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_EXPLICIT === $provenance['source'],
		'classified-by-declared-class-' . $row['code'],
		'got: ' . $provenance['class'] . ' via ' . $provenance['source']
	);
}
$expected = array_merge( $expected, $source_expected );

$plan    = array(
	'schema'         => 'blocks-engine/wordpress-site-plan/v2',
	'diagnostics'    => array_merge( $plan_rows, $compiler_drop_rows ),
	'quality'        => array(),
	'source'         => array(
		'schema'      => 'blocks-engine/php-transformer/site-artifact/v1',
		'source_hash' => 'loss-ledger-smoke',
		'entry_path'  => 'website/index.html',
		'provenance'  => array(),
	),
	'template_parts' => array(),
	'pages'          => array(),
	'writes'         => array(),
	'assets'         => array(),
);
$receipt = array(
	'plan'             => $plan,
	'theme'            => array(
		'slug' => 'loss-ledger',
		'dir'  => sys_get_temp_dir() . '/loss-ledger',
	),
	'completed'        => array(
		'files'                => array(),
		'font_materialization' => array(
			'files'       => array(),
			'diagnostics' => array( $font_row, $font_source_row ),
		),
		'media_library_findings' => array( $media_row ),
		// A completed provider binding reports the source control its native
		// block has no counterpart for; a binding that did not complete does not.
		'runtime_declarations'   => array(
			'entity_bindings' => array(
				array(
					'status'                  => 'completed',
					'reconciliation_identity' => str_repeat( 'a', 64 ),
					'source_path'             => 'website/product/lamp.html',
					'selector'                => '.purchase',
					'role'                    => 'commerce_add_to_cart_form',
					'provider'                => 'woocommerce',
					'losses'                  => array(
						array(
							'code'          => 'provider_purchase_action_omitted',
							'reason_code'   => 'provider_purchase_action_omitted',
							'unit'          => 'control',
							'control_index' => 4,
							'label'         => 'Buy Now',
						),
					),
				),
				array(
					'status'                  => 'prepared',
					'reconciliation_identity' => str_repeat( 'b', 64 ),
					'source_path'             => 'website/product/other.html',
					'losses'                  => array( array( 'code' => 'provider_purchase_action_omitted' ) ),
				),
			),
		),
	),
	'existing_matches' => array( 'pages' => array() ),
	'extensions'       => array(),
);
$args    = array(
	'source_metadata'             => array( 'intake_findings' => array_merge( array( $intake_row ), $more_intake_rows, $source_rows ) ),
	// The inert policy drops the inline script that fills the work grid.
	'client_script_policy_report' => Static_Site_Importer_Client_Script_Policy::apply(
		array(
			'files' => array(
				array(
					'path'      => 'website/work.html',
					'mime_type' => 'text/html',
					'content'   => (string) file_get_contents( __DIR__ . '/fixtures/inert-script-content/gallery-from-script.html' ),
				),
			),
		),
		array()
	)['report'],
);

$lifecycle = array(
	'diagnostics' => array(
		array(
			'id'               => 'overlapping-provider-binding-lamp',
			'code'             => 'overlapping_provider_binding',
			'type'             => 'static-site-importer',
			'severity'         => 'error',
			'stage'            => 'entity_materialization',
			'source_path'      => 'website/product/lamp.html',
			'entity_type'      => 'product',
			'selector'         => '.add-to-cart',
			'kept_entity_type' => 'form',
			'kept_selector'    => '.purchase',
			'reason_code'      => 'overlapping_provider_binding',
			'message'          => 'Skipped the product binding (.add-to-cart) in website/product/lamp.html because it overlaps the form binding (.purchase).',
		),
	),
);

$projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, $args, $lifecycle, array(), array(), 'loss-ledger-run', array(), array() );
$report     = $projection['report'];
$quality    = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, $args );
$stored     = json_decode( (string) json_encode( $report->to_array() ), true );
$rows       = array();
foreach ( $stored['diagnostics'] ?? array() as $row ) {
	if ( is_array( $row ) && isset( $expected[ $row['code'] ?? '' ] ) ) {
		$rows[ $row['code'] ] = $row;
	}
}

// Items 1-3: every ledger code is an accepted, reported loss with its unit and layer.
foreach ( $expected as $code => list( $loss_class, $unit, $owning_layer, $location ) ) {
	$row = $rows[ $code ] ?? array();
	$assert( array() !== $row, 'stored-row-' . $code );
	$assert( $loss_class === ( $row['loss_class'] ?? '' ), 'loss-class-' . $code, 'got: ' . ( $row['loss_class'] ?? '' ) );
	$assert( 'accepted_reported_loss' === ( $row['acceptability'] ?? '' ), 'acceptability-' . $code, 'got: ' . ( $row['acceptability'] ?? '' ) );
	$assert( $unit === ( $row['unit'] ?? '' ), 'unit-' . $code, 'got: ' . ( $row['unit'] ?? '' ) );
	$assert( $owning_layer === ( $row['owning_layer'] ?? '' ), 'owning-layer-' . $code, 'got: ' . ( $row['owning_layer'] ?? '' ) );
	$assert( $location === ( $row['location'] ?? null ), 'location-' . $code, 'got: ' . wp_json_encode_fallback( $row['location'] ?? null ) );
}
$assert( 'importer_materialization_bug' !== ( $rows['runtime_form_graph_rejected']['loss_class'] ?? '' ), 'form-graph-rejection-is-not-an-importer-bug' );
$purchase_rows = array_values( array_filter( $stored['diagnostics'] ?? array(), static fn( $row ): bool => 'provider_purchase_action_omitted' === ( $row['code'] ?? '' ) ) );
$assert( 1 === count( $purchase_rows ) && 4 === ( $purchase_rows[0]['control_index'] ?? null ) && 'Buy Now' === ( $purchase_rows[0]['label'] ?? '' ) && 'woocommerce' === ( $purchase_rows[0]['provider'] ?? '' ) && str_contains( (string) ( $purchase_rows[0]['message'] ?? '' ), '"Buy Now"' ), 'completed-binding-loss-is-reported-once', wp_json_encode_fallback( $purchase_rows ) );
// Quality findings never reject a materialized import, even when the gate fails.
$assert( 'completed' === ( $stored['compact_summary']['status'] ?? '' ) && false === $quality['fail_import'] && array( 'dropped_artifact_files', 'page_compile_omitted', 'overlapping_provider_binding' ) === $quality['failure_reasons'], 'reported-losses-keep-the-import-passing', wp_json_encode_fallback( $quality['failure_reasons'] ?? array() ) );
$strict_quality = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, array_merge( $args, array( 'fail_on_quality' => true ) ) );
$assert( false === $strict_quality['fail_import'], 'quality-findings-remain-report-only' );

// Item 6: every row carries the canonical finding fields; producer fields survive.
foreach ( $stored['diagnostics'] ?? array() as $row ) {
	foreach ( Static_Site_Importer_Diagnostic_Normalizer::CANONICAL_FINDING_FIELDS as $field ) {
		$assert( array_key_exists( $field, $row ), 'canonical-field-' . $field . '-' . ( $row['code'] ?? '?' ) );
	}
	$assert( is_array( $row['metrics'] ?? null ), 'canonical-metrics-is-map-' . ( $row['code'] ?? '?' ) );
}
$editability = $rows['editability_policy_degraded'] ?? array();
$assert( 'website/about.html' === ( $editability['source_path'] ?? '' ) && 'website/about.html' === ( $editability['context']['source_path'] ?? '' ), 'be-context-source-path-is-lifted-and-kept' );
$assert( array( 'wrapper_to_content_ratio' => 9, 'wrapper_to_content_ratio_maximum' => 6 ) === ( $editability['metrics'] ?? null ), 'be-editability-context-becomes-metrics' );
$include = $rows['html_include_directive_ignored'] ?? array();
$assert( 'A document has a non-standard or unresolvable include directive; its includes were left unexpanded.' === ( $include['message'] ?? '' ) && 'html_include_missing_path: partials/nav.html' === ( $include['context']['reason'] ?? '' ), 'be-include-message-and-raw-reason-kept' );
$entity = $rows['runtime_entity_dropped'] ?? array();
$assert( array( 'bytes' => 70000, 'limit_bytes' => 65536 ) === ( $entity['metrics'] ?? null ) && 'runtime_entity_exceeds_byte_limit' === ( $entity['reason_code'] ?? '' ), 'be-metrics-and-reason-code-kept' );
$overflow = $rows['wordpress_site_plan_unresolved_navigation_link'] ?? array();
$assert( array( 'omitted_count' => 3 ) === ( $overflow['metrics'] ?? null ) && 'truncated' === ( $overflow['reason'] ?? '' ) && 3 === ( $overflow['omitted_count'] ?? 0 ), 'be-overflow-row-count-becomes-metric' );
$intake = $rows['static_site_importer_non_static_file_skipped'] ?? array();
$assert( 'website/assets/style.php' === ( $intake['path'] ?? '' ) && 'non_static_extension' === ( $intake['reason_code'] ?? '' ) && str_starts_with( (string) ( $intake['message'] ?? '' ), 'Skipped website/assets/style.php' ), 'ssi-intake-row-canonical' );
$omitted = $rows['page_compile_omitted'] ?? array();
$assert( 'page_compile_representability_limit' === ( $omitted['reason_code'] ?? '' ) && 'warning' === ( $omitted['severity'] ?? '' ) && 'Form layout graph exceeds its node limit.' === ( $omitted['message'] ?? '' ), 'page-omission-row-canonical' );

// A row naming its text `reason` and its location `url` maps onto the canonical fields.
$reason_row = Static_Site_Importer_Diagnostic_Normalizer::with_canonical_finding_fields(
	array(
		'code'       => 'route_capture_degraded',
		'severity'   => 'warning',
		'unit'       => 'route',
		'url'        => 'https://example.com/about',
		'reason'     => 'Two capture stages failed.',
		'metrics'    => array( 'failedStages' => 2 ),
		'loss_class' => 'degraded_unit',
	)
);
$assert( 'https://example.com/about' === $reason_row['location'] && 'Two capture stages failed.' === $reason_row['message'] && array( 'failedStages' => 2 ) === $reason_row['metrics'] && 'accepted_reported_loss' === $reason_row['acceptability'], 'reason-row-variants-map-to-canonical-fields' );

// Item 5: compact summary keeps code, location and metrics, and counts losses.
$summary = $stored['compact_summary'] ?? array();
$compact = array();
foreach ( $summary['diagnostics'] ?? array() as $row ) {
	$compact[ $row['code'] ?? '' ] = $row;
}
foreach ( $expected as $code => list( $loss_class, $unit, $owning_layer, $location ) ) {
	$row = $compact[ $code ] ?? array();
	$assert( $code === ( $row['code'] ?? '' ) && $loss_class === ( $row['loss_class'] ?? '' ) && 'accepted_reported_loss' === ( $row['acceptability'] ?? '' ) && $unit === ( $row['unit'] ?? '' ) && $owning_layer === ( $row['owning_layer'] ?? '' ), 'compact-row-' . $code );
	if ( '' !== $location ) {
		$assert( $location === ( $row['location'] ?? '' ), 'compact-location-' . $code );
	}
}
$assert( array( 'bytes' => 70000, 'limit_bytes' => 65536 ) === ( $compact['runtime_entity_dropped']['metrics'] ?? null ), 'compact-row-keeps-metrics' );
$assert( '/manifest.json' === ( $compact['wordpress_site_plan_omitted_link_declaration']['value'] ?? '' ), 'compact-row-keeps-value' );
$assert( 1 === ( $summary['omitted_page_count'] ?? null ), 'compact-omitted-page-count' );
$assert( 1 === ( $summary['affected_page_count'] ?? null ) && 37 === ( $summary['unattributed_loss_count'] ?? null ), 'composed-report-counts-omitted-page-and-unattributed-losses' );
$assert( 40 === ( $summary['loss_count'] ?? null ), 'compact-loss-count', wp_json_encode_fallback( $summary['loss_counts'] ?? null ) );
$assert(
	array(
		'page_compile_omitted'         => 1,
		'degraded_unit'                => 15,
		'omitted_unit'                 => 24,
		'unsupported_loss'             => 0,
		'importer_materialization_bug' => 0,
	) === ( $summary['loss_counts'] ?? null ),
	'compact-loss-counts-by-loss-class',
	wp_json_encode_fallback( $summary['loss_counts'] ?? null )
);

// Count removed script elements, rather than every loss row in the policy report.
$shared_script = '<script src="shared.js"></script>';
$script_cases  = array(
	'shared script and file' => array( 2, array( 'index.html' => $shared_script, 'about.html' => $shared_script, 'shared.js' => 'window.loaded = true;' ) ),
	'inline'                 => array( 1, array( 'index.html' => '<script>window.loaded = true;</script>' ) ),
	'module'                 => array( 1, array( 'index.html' => '<script type="module">export default true;</script>' ) ),
	'remote and telemetry'   => array( 2, array( 'index.html' => '<script src="https://cdn.example.test/app.js"></script><script src="analytics.js"></script>' ) ),
	'preloads'               => array( 0, array( 'index.html' => '<link rel="preload" as="script" href="shared.js"><link rel="modulepreload" href="shared.js">' ) ),
	'JSON data'              => array( 0, array( 'index.html' => '<script type="application/json">{"ready":true}</script>' ) ),
	'no scripts'             => array( 0, array( 'index.html' => '<p>No scripts here.</p>' ) ),
	'unreadable document'    => array( 0, array( 'index.html' => null ) ),
	'no policy report'       => array( null, null ),
);
foreach ( $script_cases as $label => list( $expected_count, $contents ) ) {
	$script_report = array();
	if ( null !== $contents ) {
		$files = array();
		foreach ( $contents as $path => $content ) {
			$files[] = null === $content
				? array( 'path' => $path, 'payload_reference' => array() )
				: array( 'path' => $path, 'content' => $content );
		}
		$policy_result                        = Static_Site_Importer_Client_Script_Policy::apply( array( 'files' => $files ), array() );
		$script_report['client_script_policy'] = $policy_result['report'];
	}
	$script_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $script_report, array() );
	$assert( array_key_exists( 'removed_script_count', $script_summary ) && $expected_count === $script_summary['removed_script_count'], 'removed-script-count: ' . $label );
}

$empty_policy_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( array( 'client_script_policy' => array() ), array() );
$assert( array_key_exists( 'removed_script_count', $empty_policy_summary ) && null === $empty_policy_summary['removed_script_count'], 'empty-policy-section-means-no-policy-result' );
$assert( 1 === ( $summary['removed_script_count'] ?? null ), 'composed-report-summary-counts-its-removed-script' );

// A single compiler diagnostic keeps its canonical top-level fields through the compiler normalizer.
$single = Static_Site_Importer_Compiler_Diagnostic_Normalizer::normalize( array( $plan_rows[7] ) );
$assert( 'item' === ( $single[0]['unit'] ?? '' ) && 'website/shop.html' === ( $single[0]['source_path'] ?? '' ) && 'runtime_entity_exceeds_byte_limit' === ( $single[0]['reason_code'] ?? '' ) && array( 'bytes' => 70000, 'limit_bytes' => 65536 ) === ( $single[0]['metrics'] ?? null ), 'compiler-normalizer-keeps-canonical-fields' );

// Compact cap: losses are kept ahead of informational rows, in report order.
$noise = array();
for ( $index = 0; $index < 60; ++$index ) {
	$noise[] = array(
		'id'          => sprintf( 'noise-%02d', $index ),
		'code'        => 'document_metadata_routed',
		'severity'    => 'info',
		'source_path' => 'website/index.html',
		'loss_class'  => 'native_conversion',
	);
}
$losses   = array(
	array_merge( $plan_rows[0], array( 'id' => 'loss-page' ) ),
	array_merge( $plan_rows[12], array( 'id' => 'loss-form' ) ),
	array(
		'id'         => 'defect',
		'code'       => 'svg_materialization_failure',
		'type'       => 'svg_materialization_failure',
		'loss_class' => 'importer_materialization_bug',
	),
);
$capped   = Static_Site_Importer_Diagnostic_Projection::compact_import_report_diagnostics(
	array_map(
		static fn( array $row ): array => Static_Site_Importer_Diagnostic_Normalizer::with_canonical_finding_fields( Static_Site_Importer_Diagnostic_Loss_Classes::reown_reported_loss( $row ) ),
		array_merge( $noise, $losses )
	)
);
$kept_ids = array_column( $capped, 'id' );
$assert( Static_Site_Importer_Diagnostic_Projection::COMPACT_DIAGNOSTIC_LIMIT === count( $capped ), 'compact-cap-holds' );
$assert( array( 'loss-page', 'loss-form', 'defect' ) === array_slice( $kept_ids, -3 ), 'compact-cap-keeps-losses-in-report-order', wp_json_encode_fallback( array_slice( $kept_ids, -3 ) ) );
$assert( 'noise-00' === ( $kept_ids[0] ?? '' ) && ! in_array( 'noise-47', $kept_ids, true ), 'compact-cap-drops-trailing-informational-rows' );

// Use the report's source document identities, not the file suffix or the finding unit.
$page_report = array(
	'source_documents' => array(
		'total_count'             => 4,
		'blocks_engine_documents' => array(
			array( 'source_path' => 'website/about.html' ),
			array( 'source_path' => 'website/contact' ),
			array( 'source_path' => 'website/index.html' ),
		),
		'omitted_documents'       => array( 'website/pricing.html' ),
	),
	'diagnostics'      => array(
		$plan_rows[1], // The producer names the page only in context.
		array(
			'code'        => 'html_include_budget_exceeded',
			'source_path' => 'website/about.html',
		),
		$rows['page_compile_omitted'],
		array_replace( $rows['wordpress_site_plan_colliding_asset_target'], array( 'id' => 'shared-stylesheet' ) ),
		$rows['media_library_asset_unavailable'],
		$losses[2],
		array(
			'code'        => 'editability_policy_degraded',
			'source_path' => 'website/tag/news/index.html', // Served by a shared template, not a source document in the report.
			'unit'        => 'page',
		),
	),
);
$defect       = array(
	'id'                  => 'unsupported-on-contact',
	'source_path'         => 'website/contact',
	'loss_class'          => 'editable_approximation',
	'fallback_resolution' => array( 'gate_admission' => 'unsupported' ),
);
$preservation = array(
	'id'                  => 'preserved-on-index',
	'source_path'         => 'website/index.html',
	'loss_class'          => 'unsupported_loss',
	'fallback_resolution' => array( 'gate_admission' => 'accepted_preserved_runtime_island' ),
);
$page_report['diagnostics'][] = $defect;
$page_report['diagnostics'][] = $preservation;
$page_summary                = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $page_report, array() );
$assert( 3 === ( $page_summary['affected_page_count'] ?? null ), 'affected-pages-deduplicate-and-include-omissions-and-output-defects' );
$assert( 4 === ( $page_summary['unattributed_loss_count'] ?? null ), 'unattributed-losses-include-assets-shared-template-routes-and-rows-without-a-location' );

$acceptable_report                                          = $page_report;
$acceptable_report['source_documents']['omitted_documents'] = array();
$acceptable_report['diagnostics']                           = array( $noise[0], $preservation );
$acceptable_summary                                         = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $acceptable_report, array() );
$assert( 0 === ( $acceptable_summary['affected_page_count'] ?? null ) && 0 === ( $acceptable_summary['unattributed_loss_count'] ?? null ), 'acceptable-findings-do-not-count' );

$head_drop_report                = $acceptable_report;
$head_drop                       = $rows['document_head_element_dropped'];
$unattributed_head_drop          = array( 'code' => 'document_head_element_dropped' );
$head_drop_report['diagnostics'] = array( $head_drop, $unattributed_head_drop );
$head_drop_summary               = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $head_drop_report, array() );
$assert( 0 === ( $head_drop_summary['affected_page_count'] ?? null ) && 0 === ( $head_drop_summary['unattributed_loss_count'] ?? null ), 'head-drops-do-not-count-towards-page-impact' );
$assert( 2 === ( $head_drop_summary['loss_count'] ?? null ) && 2 === ( $head_drop_summary['loss_counts']['omitted_unit'] ?? null ), 'head-drops-still-count-as-reported-losses' );

$page_report['diagnostics'] = array_merge(
	array_fill( 0, Static_Site_Importer_Diagnostic_Projection::COMPACT_DIAGNOSTIC_LIMIT, $rows['editability_policy_degraded'] ),
	$page_report['diagnostics']
);
$page_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary( $page_report, array() );
$assert( array() === array_intersect( array( 'unsupported-on-contact', 'shared-stylesheet' ), array_column( $page_summary['diagnostics'], 'id' ) ), 'row-cap-hides-a-page-finding-and-an-unattributed-finding' );
$assert( 3 === ( $page_summary['affected_page_count'] ?? null ) && 4 === ( $page_summary['unattributed_loss_count'] ?? null ), 'page-impact-counts-all-findings-before-row-cap' );

// Item 4: Blocks Engine's newer repair lanes are mapped, not drift.
$contract_class = 'Automattic\\BlocksEngine\\PhpTransformer\\Contract\\ConversionFindingContract';
if ( class_exists( $contract_class ) ) {
	Static_Site_Importer_Diagnostic_Loss_Classes::reset_unmapped_repair_buckets();
	$lanes = array(
		'restore_compiled_document_identity' => array(
			array(
				'code'           => 'wordpress_site_plan_not_self_contained',
				'severity'       => 'error',
				'message'        => 'Compiled page "website/x.html" has empty block markup.',
				'source_path'    => 'website/x.html',
				'reason_code'    => 'wordpress_site_plan_not_self_contained',
				'pattern_family' => 'site_plan_document',
				'repair_bucket'  => 'restore_compiled_document_identity',
			),
			'unsupported_loss',
		),
		'restore_projected_selector_binding' => array(
			array(
				'code'           => 'dead_projected_author_selector',
				'severity'       => 'warning',
				'selector'       => '.hero h1',
				'path'           => 'website/styles.css',
				'summary'        => 'Author selector projection bound to no element in the emitted document scope(s).',
				'pattern_family' => 'projected_author_selector',
				'repair_bucket'  => 'restore_projected_selector_binding',
			),
			'editable_approximation',
		),
	);
	foreach ( $lanes as $lane => list( $row, $class ) ) {
		$provenance = Static_Site_Importer_Diagnostic_Loss_Classes::classify_with_provenance( $row );
		$assert( $class === $provenance['class'] && Static_Site_Importer_Diagnostic_Loss_Classes::SOURCE_CONTRACT === $provenance['source'] && $lane === $provenance['repair_bucket'], 'repair-lane-mapped-' . $lane, 'got: ' . $provenance['class'] . ' via ' . $provenance['source'] );
	}
	$assert( array() === Static_Site_Importer_Diagnostic_Loss_Classes::unmapped_repair_buckets(), 'repair-lanes-not-drift', wp_json_encode_fallback( Static_Site_Importer_Diagnostic_Loss_Classes::unmapped_repair_buckets() ) );
	$selector = Static_Site_Importer_Diagnostic_Normalizer::with_canonical_finding_fields( Static_Site_Importer_Diagnostic_Loss_Classes::apply( $lanes['restore_projected_selector_binding'][0] ) );
	$assert( 'website/styles.css' === $selector['location'] && 'Author selector projection bound to no element in the emitted document scope(s).' === $selector['message'], 'be-summary-and-path-map-to-canonical-fields' );
} else {
	$failures[] = 'FAIL [contract-unavailable]: run composer install first';
}

/**
 * Minimal JSON encoder so failure detail works without WordPress loaded.
 *
 * @param mixed $value Value to encode.
 * @return string
 */
function wp_json_encode_fallback( $value ): string {
	$encoded = json_encode( $value );

	return is_string( $encoded ) ? $encoded : '';
}

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'OK: import report loss ledger smoke passed (' . $assertions . " assertions)\n";
