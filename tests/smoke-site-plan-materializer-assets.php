<?php
/**
 * Font and asset publication contracts.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

$font_result          = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Example+Font:wght@400&amp;display=swap"><style>body{font-family:"Example Font",sans-serif}</style></head><body><main><svg xmlns="http://www.w3.org/2000/svg"><filter id="f"><feImage href="#a"/></filter><text font-family="Example Font, sans-serif">Label</text></svg></main></body></html>',
		),
	)
)->toArray();
$font_plan            = $font_result['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $font_plan );
$font_materialization = $font_result['source_reports']['font_materialization'];
$assert( $font_materialization === ( $font_plan['theme']['font_materialization'] ?? null ), 'released Blocks Engine places font materialization in the canonical theme plan' );
$font_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$font_plan,
	array(
		'slug'                 => 'font-site-plan',
		'font_materialization' => array( 'unexpected_arg_overlay' => true ),
	)
);
ssi_plan_mark_theme_owned( 'font-site-plan' );
$font_root    = $GLOBALS['ssi_plan_root'] . '/font-site-plan';
$assert( 'completed' === $font_receipt['status'], 'canonical theme font materialization ignores conflicting mutable args' );
$assert( $font_plan['plan_identity'] === ( $font_receipt['plan_identity'] ?? null ), 'font overlay leaves the producer canonical plan identity unchanged' );
$assert( ! file_exists( $font_root . '/assets/css/fonts.css' ), 'typed font contracts omit the external stylesheet projection' );
$font_css = (string) file_get_contents( $font_root . '/assets/css/embedded-fonts.css' );
$assert( 1 === preg_match( '#src:url\(\.\./fonts/([a-f0-9]{64}\.woff2)\)#', $font_css, $font_asset_match ) && 'font-payload' === file_get_contents( $font_root . '/assets/fonts/' . $font_asset_match[1] ), 'font stylesheet references its materialized local font asset' );
$assert( str_contains( Static_Site_Importer_Theme_Bootstrap_Files::source( $font_root ), "wp_enqueue_style( 'static-site-importer-embedded-fonts'" ) && str_contains( Static_Site_Importer_Theme_Bootstrap_Files::source( $font_root ), "add_editor_style( 'assets/css/embedded-fonts.css' )" ), 'generated theme loads its self-contained font stylesheet on the frontend and in the editor' );
$font_svg_files = array_values( array_filter( $font_receipt['completed']['font_materialization']['files'] ?? array(), static fn( array $file ): bool => str_ends_with( (string) ( $file['target_path'] ?? '' ), '.svg' ) ) );
$assert( ! empty( $font_svg_files ) && array() === array_filter( $font_svg_files, static fn( array $file ): bool => ! str_contains( (string) file_get_contents( $font_root . '/' . $file['target_path'] ), 'data:font/woff2;base64,' ) ), 'legacy font plans retain self-contained generated SVGs when typed consumers are unavailable' );
$assert( 2 === count( $GLOBALS['ssi_plan_font_requests'] ), 'font materialization fetches one declared stylesheet and one unique payload' );
$assert( Static_Site_Importer_Font_Materializer::svg_uses_font_family( '<svg><text style="font-family:\'Example Font\', serif">Label</text></svg>', array( 'Example Font' ) ), 'SVG style declarations match quoted families within fallback lists' );
$assert( Static_Site_Importer_Font_Materializer::svg_uses_font_family( '<svg><text font-family="serif, Example Font">Label</text></svg>', array( 'example font' ) ), 'SVG presentation attributes normalize case and fallback-list position' );
$assert( ! Static_Site_Importer_Font_Materializer::svg_uses_font_family( '<svg><text font-family="Example Font Pro, sans-serif">Label</text></svg>', array( 'Example Font' ) ), 'SVG font matching compares complete family tokens instead of prefixes' );

$generator_font_result  = Static_Site_Importer_Theme_Generator::import_website_artifact(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			array( 'path' => 'index.html', 'content' => '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Example+Font:wght@400&amp;display=swap"><style>body{font-family:"Example Font",sans-serif}</style></head><body><main>Plan-owned font intent</main></body></html>' ),
		),
	),
	array(
		'slug' => 'generator-plan-owned-fonts',
		'name' => 'Generator Plan-Owned Fonts',
	)
);
$generator_font_root    = $GLOBALS['ssi_plan_root'] . '/generator-plan-owned-fonts';
$generator_font_receipt = is_array( $generator_font_result ) ? ( $generator_font_result['materialization_receipt'] ?? array() ) : array();
$generator_font_files   = $generator_font_receipt['completed']['font_materialization']['files'] ?? array();
$generator_font_css     = is_file( $generator_font_root . '/assets/css/embedded-fonts.css' ) ? (string) file_get_contents( $generator_font_root . '/assets/css/embedded-fonts.css' ) : '';
if ( is_wp_error( $generator_font_result ) ) { throw new RuntimeException( $generator_font_result->get_error_code() . ': ' . $generator_font_result->get_error_message() ); }
$assert(
	'completed' === ( $generator_font_receipt['status'] ?? '' ) && str_contains( $generator_font_css, 'src:url(../fonts/' ) && 1 === count( array_filter( $generator_font_files, static fn( array $file ): bool => 'assets/css/embedded-fonts.css' === ( $file['target_path'] ?? '' ) ) ),
	'released compiler font intent flows through Theme_Generator into one materialized CSS file and receipt'
);

$no_font_plan     = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => '<html><body><main>No font intent</main></body></html>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$no_font_requests = count( $GLOBALS['ssi_plan_font_requests'] );
$register_plan_blocks( $no_font_plan );
$no_font_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize( $no_font_plan, array( 'slug' => 'no-font-intent' ) );
$assert( 'completed' === $no_font_receipt['status'] && ! is_file( $GLOBALS['ssi_plan_root'] . '/no-font-intent/assets/css/embedded-fonts.css' ) && $no_font_requests === count( $GLOBALS['ssi_plan_font_requests'] ), 'canonical plans without font intent materialize no font files or requests' );

$page_ready_requests = count( $GLOBALS['ssi_plan_font_requests'] );
$page_ready_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize( $font_plan, array( 'slug' => 'page-ready-font-suppressed', 'page_ready_checkpoint' => 'page-ready-test' ) );
$assert( 'completed' === $page_ready_receipt['status'] && ! is_file( $GLOBALS['ssi_plan_root'] . '/page-ready-font-suppressed/assets/css/embedded-fonts.css' ) && $page_ready_requests === count( $GLOBALS['ssi_plan_font_requests'] ), 'page-ready execution suppresses canonical font materialization without changing plan intent' );

$inter_payload                                        = "\xff" . str_repeat( "\x80", 1048575 );
$GLOBALS['ssi_plan_binary_font']                      = $inter_payload;
$typed_font_plan                                      = array(
	'schema'           => 'blocks-engine/php-transformer/font-materialization-plan/v1',
	'provider'          => 'google_fonts',
	'fonts'             => array( array( 'family' => 'Inter-like', 'weights' => array( 400, 700 ) ) ),
	'roles'             => array(),
	'css'               => '',
	'stylesheets'       => array(),
	'webfont_contract' => array(
		'schema'            => 'blocks-engine/webfont-materialization/v1',
		'imports'           => array(
			array(
				'id'     => 'webfont-import-inter',
				'provider' => 'google_fonts',
				'state'  => 'declared',
				'source' => array(
					'url'             => 'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700',
					'format'          => 'css',
					'expected_digest' => null,
					'observed_digest' => null,
				),
				'provenance' => array(),
				'diagnostics' => array(),
			),
		),
		'faces'             => array(
			array(
				'id'             => 'webfont-face-inter-400',
				'import_id'      => 'webfont-import-inter',
				'receipt_id'     => 'webfont-receipt-inter-400',
				'state'          => 'declared',
				'family'         => 'Inter-like',
				'style'          => 'normal',
				'weight'         => array(
					'kind'  => 'static',
					'value' => 400,
				),
				'axes'           => array(
					'wght' => array(
						'kind'  => 'static',
						'value' => 400,
					),
				),
				'unicode_ranges' => array(),
				'sources'        => array( array( 'url' => 'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700', 'format' => 'css', 'expected_digest' => null, 'observed_digest' => null ) ),
			),
			array(
				'id'             => 'webfont-face-inter-700',
				'import_id'      => 'webfont-import-inter',
				'receipt_id'     => 'webfont-receipt-inter-700',
				'state'          => 'declared',
				'family'         => 'Inter-like',
				'style'          => 'normal',
				'weight'         => array(
					'kind'  => 'static',
					'value' => 700,
				),
				'axes'           => array(
					'wght' => array(
						'kind'  => 'static',
						'value' => 700,
					),
				),
				'unicode_ranges' => array(),
				'sources'        => array( array( 'url' => 'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700', 'format' => 'css', 'expected_digest' => null, 'observed_digest' => null ) ),
			),
			array(
				'id'             => 'webfont-face-inter-variable',
				'import_id'      => 'webfont-import-inter',
				'receipt_id'     => 'webfont-receipt-inter-variable',
				'state'          => 'declared',
				'family'         => 'Inter-like',
				'style'          => 'normal',
				'weight'         => array(
					'kind' => 'range',
					'min'  => 100,
					'max'  => 900,
				),
				'axes'           => array(
					'wght' => array(
						'kind' => 'range',
						'min'  => 100,
						'max'  => 900,
					),
					'wdth' => array(
						'kind' => 'range',
						'min'  => 75,
						'max'  => 125,
					),
				),
				'unicode_ranges' => array( 'U+0000-00FF' ),
				'sources'        => array( array( 'url' => 'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700', 'format' => 'css', 'expected_digest' => null, 'observed_digest' => null ) ),
			),
		),
		'receipts'          => array(
			array(
				'id'        => 'webfont-receipt-inter-400',
				'face_id'   => 'webfont-face-inter-400',
				'import_id' => 'webfont-import-inter',
				'required'  => true,
				'state'     => 'pending_browser_readiness',
			),
			array(
				'id'        => 'webfont-receipt-inter-700',
				'face_id'   => 'webfont-face-inter-700',
				'import_id' => 'webfont-import-inter',
				'required'  => true,
				'state'     => 'pending_browser_readiness',
			),
			array(
				'id'        => 'webfont-receipt-inter-variable',
				'face_id'   => 'webfont-face-inter-variable',
				'import_id' => 'webfont-import-inter',
				'required'  => true,
				'state'     => 'pending_browser_readiness',
			),
		),
		'browser_readiness' => array(
			'schema'               => 'blocks-engine/webfont-browser-readiness/v1',
			'state'                => 'required',
			'required_receipt_ids' => array( 'webfont-receipt-inter-400', 'webfont-receipt-inter-700', 'webfont-receipt-inter-variable' ),
		),
		'diagnostics'       => array(),
	),
);
$typed_svg_writes                                     = array_values( array_filter( $font_plan['writes'], static fn( array $write ): bool => str_ends_with( (string) $write['target_path'], '.svg' ) ) );
$typed_svg_write                                      = $typed_svg_writes[0] ?? array();
$typed_svg_hash                                       = hash( 'sha256', $typed_svg_write['payload']['data'] );
$typed_svg_face_ids                                   = array( 'webfont-face-inter-400' );
$typed_svg_source_path                                = $typed_svg_write['source_path'];
$typed_svg_write_path                                 = str_starts_with( $typed_svg_write['target_path'], 'assets/' ) ? substr( $typed_svg_write['target_path'], 7 ) : $typed_svg_write['target_path'];
$typed_font_plan['webfont_contract']['svg_consumers'] = array(
	array(
		'id'                         => 'svg-webfont-consumer-' . substr( hash( 'sha256', $typed_svg_source_path . "\n" . $typed_svg_write_path . "\n" . $typed_svg_hash . "\n" . implode( "\n", $typed_svg_face_ids ) ), 0, 20 ),
		'source_path'                => $typed_svg_source_path,
		'write_path'                 => $typed_svg_write_path,
		'pre_transform_payload_hash' => $typed_svg_hash,
		'face_ids'                   => $typed_svg_face_ids,
		'receipt_ids'                => array( 'webfont-receipt-inter-400' ),
		'required'                   => true,
	),
);
$typed_font_site_plan                                 = $font_plan;
$typed_font_site_plan['theme']['font_materialization'] = $typed_font_plan;
$typed_font_site_plan['plan_identity']                 = WordPressSitePlan::planIdentity( $typed_font_site_plan );
try {
	WordPressSitePlan::assertValid( $typed_font_site_plan );
} catch ( InvalidArgumentException $error ) {
	throw new RuntimeException( 'typed canonical font plan is invalid: ' . $error->getMessage() );
}
$typed_font_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $typed_font_site_plan, array( 'slug' => 'typed-font-site-plan' ) );
$typed_font_root    = $GLOBALS['ssi_plan_root'] . '/typed-font-site-plan';
$typed_faces        = $typed_font_receipt['completed']['font_materialization']['required_faces'] ?? array();
$assert(
	'completed' === $typed_font_receipt['status'] && 3 === count( $typed_faces ) && array(
		'kind' => 'range',
		'min'  => 100,
		'max'  => 900,
	) === ( $typed_faces[2]['weight'] ?? null ) && array(
		'kind' => 'range',
		'min'  => 75,
		'max'  => 125,
	) === ( $typed_faces[2]['axes']['wdth'] ?? null ) && array( 'U+0000-00FF' ) === ( $typed_faces[2]['unicode_ranges'] ?? null ),
	'nested producer contract retains static and range weights, all axes, unicode ranges, and receipt provenance'
);
$assert( $inter_payload === file_get_contents( $typed_font_root . '/' . $typed_faces[0]['assets'][0]['target_path'] ) && $inter_payload === file_get_contents( $typed_font_root . '/' . $typed_faces[1]['assets'][0]['target_path'] ), 'typed font assets are locally materialized as verified binary payloads without network-dependent test fixtures' );
$typed_asset = $typed_faces[0]['assets'][0] ?? array();
$assert( array( 'target_path', 'format', 'source_url', 'expected_sha256', 'observed_sha256' ) === array_keys( $typed_asset ) && ! isset( $typed_asset['payload'] ) && hash( 'sha256', $inter_payload ) === ( $typed_asset['observed_sha256'] ?? '' ) && is_string( wp_json_encode( $typed_font_receipt, JSON_UNESCAPED_SLASHES ) ), 'completed font receipts exclude invalid binary payloads while retaining path, format, source, and digest evidence' );
$typed_plan_writes = $typed_font_receipt['plan']['writes'] ?? array();
$assert( ! empty( $typed_plan_writes ) && array() === array_filter( $typed_plan_writes, static fn( array $write ): bool => ! isset( $write['payload']['encoding'], $write['payload']['data'] ) ), 'public receipt plan preserves the canonical v2 write payload shape and encoding' );
$projection_path    = $GLOBALS['ssi_plan_root'] . '/large-invalid-binary-report.json';
$projection_payload = array( 'schema' => 'static-site-importer/import-report/v1', 'materialization_receipt' => $typed_font_receipt );
$projection_receipt = $typed_font_receipt;
$write_projection   = new ReflectionMethod( Static_Site_Importer_Journaled_Report_Writer::class, 'write' );
// The same test file can compare the immutable pre-extraction baseline.
$document_metadata_projection = class_exists( 'Static_Site_Importer_Receipt_Projection' )
	? new ReflectionMethod( Static_Site_Importer_Receipt_Projection::class, 'document_metadata' )
	: new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'document_metadata_from_plan_receipt' );
$metadata_projection          = $document_metadata_projection->invoke(
	null,
	array(
		'pages' => array(
			array(
				'entrypoint'        => true,
				'document_metadata' => array(
					'links'   => array( array( 'href' => 'source.css', 'resolved_url' => 'https://example.test/assets/site.css' ) ),
					'scripts' => array( array( 'src' => 'source.js', 'resolved_url' => 'https://example.test/assets/site.js' ) ),
				),
			),
		),
	)
);
$assert( 'https://example.test/assets/site.css' === ( $metadata_projection['links'][0]['href'] ?? '' ) && 'https://example.test/assets/site.js' === ( $metadata_projection['scripts'][0]['src'] ?? '' ), 'report document metadata rewrites resolved link and script URLs on the owned metadata arrays' );
$malformed_metadata_projection = $document_metadata_projection->invoke(
	null,
	array(
		'pages' => array(
			array(
				'entrypoint'        => true,
				'document_metadata' => array(
					'links'   => 'not-an-array',
					'scripts' => array( 'not-an-array-row' ),
				),
			),
		),
	)
);
$assert( 'not-an-array' === ( $malformed_metadata_projection['links'] ?? '' ) && array( 'not-an-array-row' ) === ( $malformed_metadata_projection['scripts'] ?? array() ), 'report document metadata preserves malformed collections without reference iteration warnings or mutation' );
$write_projection->invokeArgs( null, array( $projection_path, $projection_payload, &$projection_receipt ) );
$projection_json = (string) file_get_contents( $projection_path );
$projection      = json_decode( $projection_json, true );
$assert( is_array( $projection ) && false === str_contains( $projection_json, $inter_payload ) && hash( 'sha256', $inter_payload ) === ( $projection['materialization_receipt']['completed']['font_materialization']['required_faces'][0]['assets'][0]['observed_sha256'] ?? '' ), 'streamed report persistence retains canonical receipt structure without invalid font bytes while retaining digest evidence' );
$json_compatibility_payload = array(
	'unicode' => json_decode( '"\\u00e9 \\u6f22 \\ud83d\\ude80"' ),
	'escaped' => "quote:\" slash:/ backslash:\\ control:\n\t\x01",
);
$json_compatibility_path    = $GLOBALS['ssi_plan_root'] . '/json-compatibility.json';
$json_compatibility_receipt = array();
$write_projection->invokeArgs( null, array( $json_compatibility_path, $json_compatibility_payload, &$json_compatibility_receipt ) );
$assert( (string) wp_json_encode( $json_compatibility_payload, JSON_UNESCAPED_SLASHES ) . "\n" === file_get_contents( $json_compatibility_path ), 'streamed public JSON stays compact for Unicode, quotes, slashes, and control characters' );
$failed_projection_path = $GLOBALS['ssi_plan_root'] . '/failed-projection-destination';
mkdir( $failed_projection_path, 0777, true );
$failed_projection_receipt = array( 'transaction' => (object) array( 'state' => array( 'rollback' => array( 'files' => array() ) ) ) );
set_error_handler( static fn(): bool => true );
try {
	Static_Site_Importer_Journaled_Report_Writer::write( $failed_projection_path, array( 'status' => 'failed' ), $failed_projection_receipt );
} catch ( RuntimeException $error ) {
	$failed_projection_error = $error;
} finally {
	restore_error_handler();
}
$assert( isset( $failed_projection_error ) && 'Failed to write a preflighted import artifact.' === $failed_projection_error->getMessage() && is_dir( $failed_projection_path ) && array() === glob( $GLOBALS['ssi_plan_root'] . '/.ssi-projection-*' ) && array( 'exists' => false ) === ( $failed_projection_receipt['transaction']->state['rollback']['files'][ $failed_projection_path ] ?? null ), 'journaled report publication failure preserves its destination, cleans its temporary file, and records the target before writing' );
$encoding_failure_path = $GLOBALS['ssi_plan_root'] . '/encoding-failure.json';
file_put_contents( $encoding_failure_path, 'previous report bytes' );
$encoding_failure_receipt = array( 'transaction' => (object) array( 'state' => array( 'rollback' => array( 'files' => array() ) ) ) );
try {
	Static_Site_Importer_Journaled_Report_Writer::write( $encoding_failure_path, array( 'written_first' => 'partial temporary bytes', 'unencodable' => NAN ), $encoding_failure_receipt );
} catch ( RuntimeException $error ) {
	$encoding_failure_error = $error;
}
$assert( isset( $encoding_failure_error ) && 'Failed to write a preflighted import artifact.' === $encoding_failure_error->getMessage() && 'previous report bytes' === file_get_contents( $encoding_failure_path ) && array() === glob( $GLOBALS['ssi_plan_root'] . '/.ssi-projection-*' ) && 'previous report bytes' === ( $encoding_failure_receipt['transaction']->state['rollback']['files'][ $encoding_failure_path ]['content'] ?? null ), 'partial JSON encoding failure retains prior destination bytes, journals them, and removes temporary output' );
$deferred_font_receipt                       = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$typed_font_site_plan,
	array(
		'slug'                        => 'deferred-font-report-plan',
		'defer_materialization_commit' => true,
	)
);
$large_asset_base64                          = base64_encode( $inter_payload );
$deferred_font_receipt['plan']['assets'][]   = array(
	'source_path'    => 'assets/fonts/large-invalid.woff2',
	'target_path'    => 'assets/fonts/large-invalid.woff2',
	'content_base64' => $large_asset_base64,
);
$GLOBALS['ssi_plan_json_array_calls']        = 0;
$GLOBALS['ssi_plan_count_aggregate_encodes'] = true;
$production_result                           = ( new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'public_result_from_wordpress_site_plan_receipt' ) )->invoke(
	null,
	$deferred_font_receipt,
	array(
		'slug'                         => 'deferred-font-report-plan',
		'artifact_hash'                => hash( 'sha256', 'deferred-font-report-plan' ),
		'write_theme_report_artifacts' => true,
	)
);
$GLOBALS['ssi_plan_count_aggregate_encodes'] = false;
$production_report_json                      = (string) file_get_contents( $production_result['report_path'] ?? '' );
$production_report                           = json_decode( $production_report_json, true );
$production_report_last_asset                = $production_report['blocks_engine']['plan_summary']['assets'][ count( $production_report['blocks_engine']['plan_summary']['assets'] ) - 1 ] ?? array();
$assert( 0 === $GLOBALS['ssi_plan_json_array_calls'] && is_array( $production_report ) && 'assets/fonts/large-invalid.woff2' === ( $production_report_last_asset['target_path'] ?? '' ) && ! isset( $production_report_last_asset['content_base64'] ) && false === str_contains( $production_report_json, $large_asset_base64 ) && ! isset( $production_report['materialization_receipt']['transaction'] ) && isset( $deferred_font_receipt['transaction'] ) && hash( 'sha256', $inter_payload ) === ( $production_report['materialization_receipt']['completed']['font_materialization']['required_faces'][0]['assets'][0]['observed_sha256'] ?? '' ), 'production report assembly keeps asset payload bytes and the live rollback journal out of the persisted report while preserving target paths and invalid-font digest evidence' );
$typed_css = (string) file_get_contents( $typed_font_root . '/assets/css/embedded-fonts.css' );
$assert( str_contains( $typed_css, 'font-weight:100 900' ) && str_contains( $typed_css, 'font-stretch:75% 125%' ) && str_contains( $typed_css, 'unicode-range:U+0000-00FF' ) && ! str_contains( $typed_css, 'fonts.example.test' ), 'producer font faces preserve all declared axes and unicode ranges while rewriting only local sources' );
$typed_readiness = (string) file_get_contents( $typed_font_root . '/assets/js/font-readiness.js' );
$assert( str_contains( $typed_readiness, 'document.fonts.load' ) && str_contains( $typed_readiness, 'SSI glyph evidence' ) && str_contains( $typed_readiness, 'setTimeout' ) && str_contains( $typed_readiness, 'error:"timeout"' ) && str_contains( $typed_readiness, 'status:"missing"' ), 'required typed faces install a bounded glyph-based document.fonts readiness probe with retained missing evidence' );
$typed_svg_receipts = $typed_font_receipt['completed']['font_materialization']['svg_receipts'] ?? array();
$assert( 1 === count( $typed_svg_receipts ) && hash( 'sha256', file_get_contents( $typed_font_root . '/' . $typed_svg_write['target_path'] ) ) === ( $typed_svg_receipts[0]['output_sha256'] ?? '' ) && str_contains( (string) file_get_contents( $typed_font_root . '/' . $typed_svg_write['target_path'] ), 'data:font/woff2;base64,' ), 'final write verification accepts the declared SVG change only through its hash-bound materialization receipt' );
$assert( str_contains( (string) ( $typed_svg_write['payload']['data'] ?? '' ), '<feImage' ) && ! str_contains( (string) file_get_contents( $typed_font_root . '/' . $typed_svg_write['target_path'] ), 'feImage' ), 'the receipt holds when publishing the SVG as inert artwork changes its bytes' );
$invalid_typed_plan = $typed_font_plan;
$invalid_typed_plan['webfont_contract']['imports'][0]['source']['expected_digest'] = 'sha256:' . str_repeat( '0', 64 );
$invalid_typed_site_plan                                  = $typed_font_site_plan;
$invalid_typed_site_plan['theme']['font_materialization'] = $invalid_typed_plan;
$invalid_typed_site_plan['plan_identity']                 = WordPressSitePlan::planIdentity( $invalid_typed_site_plan );
$invalid_typed_receipt                                    = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$invalid_typed_site_plan,
	array( 'slug' => 'invalid-typed-font-site-plan' )
);
$assert( 'rejected' === $invalid_typed_receipt['status'] && 'static_site_importer_font_materialization_producer_stylesheet_digest_mismatch' === ( $invalid_typed_receipt['errors'][0]['code'] ?? '' ) && ! is_dir( $GLOBALS['ssi_plan_root'] . '/invalid-typed-font-site-plan' ) && is_string( wp_json_encode( $invalid_typed_receipt ) ) && ! str_contains( (string) wp_json_encode( $invalid_typed_receipt ), 'font_overlay' ), 'invalid canonical font intent rejects before filesystem mutation with a serializable public receipt' );
$assert( 'producer_stylesheet_digest_mismatch' === ( $invalid_typed_receipt['diagnostics'][1]['reason_code'] ?? '' ), 'font materialization receipts retain the producer failure reason instead of only the generic error code' );

$font_without_svg_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Example+Font:wght@400&amp;display=swap"><style>body{font-family:"Example Font",sans-serif}</style></head><body><main>Text</main></body></html>',
		),
	)
)->toArray();
$font_without_svg_plan   = $font_without_svg_result['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $font_without_svg_plan );
$assert( $font_without_svg_result['source_reports']['font_materialization'] === ( $font_without_svg_plan['theme']['font_materialization'] ?? null ), 'released Blocks Engine places no-SVG font intent in the canonical theme plan' );
$font_without_svg_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$font_without_svg_plan,
	array( 'slug' => 'font-site-plan-without-svg' )
);
$font_without_svg_root    = $GLOBALS['ssi_plan_root'] . '/font-site-plan-without-svg';
$assert( 'completed' === $font_without_svg_receipt['status'], 'canonical font materialization completes without SVG consumers' );
$font_without_svg_css = (string) file_get_contents( $font_without_svg_root . '/assets/css/embedded-fonts.css' );
$assert( 1 === preg_match( '#src:url\(\.\./fonts/([a-f0-9]{64}\.woff2)\)#', $font_without_svg_css, $font_without_svg_asset_match ) && 'font-payload' === file_get_contents( $font_without_svg_root . '/assets/fonts/' . $font_without_svg_asset_match[1] ), 'page fonts materialize locally without SVG consumers' );
$assert( str_contains( Static_Site_Importer_Theme_Bootstrap_Files::source( $font_without_svg_root ), "wp_enqueue_style( 'static-site-importer-embedded-fonts'" ), 'page fonts load without SVG consumers' );
// Includes the deferred report-publication import above: it resolves the same
// typed stylesheet and payload once before streaming the receipt.
$assert( array(
	'https://fonts.googleapis.com/css2?family=Example+Font:wght@400&display=swap',
	'https://fonts.gstatic.com/s/example/font.woff2',
	'https://fonts.googleapis.com/css2?family=Example+Font:wght@400&display=swap',
	'https://fonts.gstatic.com/s/example/font.woff2',
	'https://fonts.googleapis.com/css2?family=Example+Font:wght@400&display=swap',
	'https://fonts.gstatic.com/s/example/font.woff2',
	'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700',
	'https://fonts.example.test/inter.woff2',
	'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700',
	'https://fonts.example.test/inter.woff2',
	'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700',
	'https://fonts.googleapis.com/css2?family=Example+Font:wght@400&display=swap',
	'https://fonts.gstatic.com/s/example/font.woff2',
) === array_column( $GLOBALS['ssi_plan_font_requests'], 'url' ), 'each successful and rejected font materialization resolves only its declared stylesheet or typed payload URLs' );

$publication_svg         = '<svg xmlns="http://www.w3.org/2000/svg"><text style="font-family:Example">Example</text></svg>';
$publication_css         = '@font-face{font-family:Example;src:url(font.woff2)}';
$publication_font        = 'local-font-bytes';
$publication_token       = 'asset-' . substr( hash( 'sha256', 'assets/assets/font.woff2' ), 0, 16 );
$publication_face        = '@font-face{font-family:Example;src:url({{wordpress-site-plan:asset:' . $publication_token . '}});}';
$publication_content     = '<svg xmlns="http://www.w3.org/2000/svg"><text style="font-family:Example">Example</text><style>' . $publication_face . '</style></svg>';
$publication_input       = array(
	'css'   => array(
		array(
			'source_path'  => 'assets/fonts.css',
			'content_hash' => hash( 'sha256', $publication_css ),
			'font_faces'   => array( $publication_face ),
		),
	),
	'fonts' => array(
		array(
			'source_path'  => 'assets/font.woff2',
			'content_hash' => hash( 'sha256', base64_encode( $publication_font ) ),
		),
	),
);
$publication_declaration = array(
	'kind'                  => 'asset_publication',
	'type'                  => 'asset',
	'source_path'           => 'assets/logo.svg',
	'provenance'            => array(
		'source_path' => 'assets/logo.svg',
		'source'      => 'files',
		'hash'        => hash( 'sha256', $publication_svg ),
		'mime_type'   => 'image/svg+xml',
		'role'        => 'image',
		'bytes'       => strlen( $publication_svg ),
	),
	'destination'           => array(
		'capability' => 'asset_materialization',
		'required'   => true,
	),
	'source_role'           => 'image',
	'mime_type'             => 'image/svg+xml',
	'source_hash'           => hash( 'sha256', $publication_svg ),
	'expected_content_hash' => hash( 'sha256', $publication_content ),
	'sanitization'          => array(
		'schema'     => 'generic/svg-sanitization/v1',
		'input_hash' => hash( 'sha256', $publication_svg ),
	),
	'reference_targets'     => array(
		array(
			'target_path'                   => 'assets/assets/fonts.css',
			'write_reconciliation_identity' => hash( 'sha256', "wordpress-site-plan/write/v2\nassets/fonts.css\nassets/assets/fonts.css" ),
			'token'                         => $publication_token,
			'count'                         => 1,
			'context'                       => 'css_url',
		),
	),
	'transformation'        => array(
		'kind'                  => 'svg_font_enrichment',
		'css_source_paths'      => array( 'assets/fonts.css' ),
		'font_source_paths'     => array( 'assets/font.woff2' ),
		'input_hash'            => RuntimeDeclarations::hash( $publication_input ),
		'expected_content_hash' => hash( 'sha256', $publication_content ),
	),
);
$publication_artifact    = array(
	'entrypoint'           => 'index.html',
	'runtime_declarations' => array( $publication_declaration ),
	'files'                => array(
		'index.html'        => '<main><img src="assets/logo.svg"></main>',
		'assets/logo.svg'   => $publication_svg,
		'assets/fonts.css'  => $publication_css,
		'assets/font.woff2' => $publication_font,
	),
);
$publication_plan        = ( new ArtifactCompiler() )->compile( $publication_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $publication_plan );
$publication_receipt     = Static_Site_Importer_Site_Plan_Persistence::materialize( $publication_plan, array( 'slug' => 'publication-plan' ) );
$publication_id          = $publication_plan['runtime_declarations'][0]['reconciliation_identity'];
$publication_report      = $publication_receipt['completed']['runtime_declarations']['asset_publications'][ $publication_id ] ?? array();
$publication_file        = $GLOBALS['ssi_plan_root'] . '/publication-plan/assets/assets/logo.svg';
$assert( 'completed' === $publication_receipt['status'] && 'completed' === ( $publication_report['status'] ?? '' ), 'required asset publication capability completes and is receipt-owned' );
$assert( hash_file( 'sha256', $publication_file ) === ( $publication_report['actual_content_hash'] ?? '' ) && $publication_plan['runtime_declarations'][0]['expected_content_hash'] === ( $publication_report['expected_content_hash'] ?? '' ), 'publication receipt proves canonical and resolved content integrity' );
$assert( str_contains( file_get_contents( $publication_file ), 'https://example.test/wp-content/themes/publication-plan/assets/assets/font.woff2' ), 'font-bearing SVG resolves only its declared local font URL' );
$publication_css_file  = $GLOBALS['ssi_plan_root'] . '/publication-plan/assets/assets/fonts.css';
$publication_reference = $publication_report['references'][0] ?? array();
$assert( is_file( $publication_css_file ) && str_contains( file_get_contents( $publication_css_file ), 'url(font.woff2)' ) && ! str_contains( file_get_contents( $publication_css_file ), 'example.test' ) && 'font.woff2' === ( $publication_reference['expected_resolved_url'] ?? null ), 'asset publication verification binds CSS-file-relative URLs while SVG document content remains site-resolved' );

// Font overlays are journaled before each write, so a later verification failure restores bytes exactly.
$font_before = array();
foreach ( $font_plan['writes'] as $write ) {
	$path                 = $GLOBALS['ssi_plan_root'] . '/font-site-plan/' . $write['target_path'];
	$font_before[ $path ] = is_file( $path ) ? file_get_contents( $path ) : false;
}
$font_failed = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$font_plan,
	array(
		'slug'                           => 'font-site-plan',
		'overwrite'                      => true,
		'inject_materialization_failure' => 'font_verification',
	)
);
$assert( 'partial' === $font_failed['status'] && in_array( 'injected_font_verification_failure', array_column( $font_failed['diagnostics'], 'reason_code' ), true ), 'font verification failure follows overlay writes' );
foreach ( $font_before as $path => $bytes ) {
	$assert( $bytes === ( is_file( $path ) ? file_get_contents( $path ) : false ), 'font verification rollback restores theme bytes exactly: ' . $path );
}

// A theme whose PHP does not parse fails every request, so it is rejected and rolled back, never activated.
$broken_plan = $font_plan;
foreach ( $broken_plan['writes'] as &$broken_write ) {
	if ( 'functions.php' === $broken_write['target_path'] ) {
		$broken_write['payload']['data'] .= "\nadd_filter( 'x', array( 'it's broken' ) );\n";
		$broken_write['payload_hash']     = hash( 'sha256', $broken_write['payload']['data'] );
	}
}
unset( $broken_write );
// The transformer re-derives an unpublished plan's bootstrap; a published plan's reaches the importer as written.
$broken_plan[ ClassPublisher::MAP_KEY ] = array();
$broken_plan['plan_identity']            = WordPressSitePlan::planIdentity( $broken_plan );
$broken_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$broken_plan,
	array(
		'slug'      => 'font-site-plan',
		'overwrite' => true,
	)
);
$assert( 'partial' === $broken_receipt['status'] && 'generated_php_parse_error' === ( $broken_receipt['errors'][0]['code'] ?? '' ), 'theme PHP that does not parse fails the import: ' . wp_json_encode( $broken_receipt['errors'] ?? array() ) );
$assert( $font_before[ $font_root . '/functions.php' ] === file_get_contents( $font_root . '/functions.php' ), 'rejected theme PHP is rolled back' );

$root_media_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'        => '<main><img src="/media/example.jpg?size=large#hero" srcset="/media/example.jpg?size=small#hero 1x, https://cdn.example.test/example.jpg 2x, data:image/png;base64,AA== 3x"><div style="background-image:url(/media/example.jpg?size=large#hero)"></div></main>',
			'website/media/example.jpg' => 'fixture image',
		),
	)
)->toArray();
$root_media_plan   = $root_media_result['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $root_media_plan );
ssi_plan_mark_theme_owned( 'root-media-plan' );
$root_media_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $root_media_plan, array( 'slug' => 'root-media-plan' ) );
$root_media_page_id = (int) ( $root_media_receipt['completed']['pages']['website/index.html'] ?? 0 );
$root_media_content = stripslashes( (string) ( $GLOBALS['ssi_plan_posts'][ $root_media_page_id ]['post_content'] ?? '' ) );
$root_media_url     = 'https://example.test/wp-content/themes/root-media-plan/assets/website/media/example.jpg';
$root_media_markup  = str_replace( '\u0022', '"', $root_media_content );
$assert( 'completed' === $root_media_receipt['status'] && 3 === substr_count( $root_media_markup, $root_media_url ) && 2 === substr_count( $root_media_markup, 'src="' . $root_media_url . '?size=large#hero"' ) && str_contains( $root_media_markup, 'srcset="' . $root_media_url . '?size=small#hero 1x, https://cdn.example.test/example.jpg 2x, data:image/png;base64,AA== 3x"' ) && str_contains( $root_media_markup, 'blocks-engine-background-image' ) && ! str_contains( $root_media_markup, '"/media/example.jpg' ), 'root-relative captured media and authored srcset candidates resolve through the canonical theme asset map while preserving query and fragment suffixes' );
$assert( ( $root_media_plan['pages'][0]['reconciliation_identity'] ?? '' ) === ( $GLOBALS['ssi_plan_meta'][ $root_media_page_id ]['_blocks_engine_reconciliation_identity'] ?? '' ), 'materialized posts expose the producer reconciliation identity required by scoped theme bootstrap assets' );
unset( $GLOBALS['ssi_plan_meta'][ $root_media_page_id ]['_blocks_engine_reconciliation_identity'] );
$assert( wp_delete_file( (string) $root_media_receipt['theme']['dir'] . '/style.css' ), 'rollback fixture removes one generated target to force overwrite materialization' );
$root_media_rollback = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$root_media_plan,
	array(
		'slug'                           => 'root-media-plan',
		'overwrite'                      => true,
		'inject_materialization_failure' => 'theme_write_short',
	)
);
$assert( 'partial' === $root_media_rollback['status'], 'injected theme write failure produces a partial re-import receipt' );
$assert( ! array_key_exists( '_blocks_engine_reconciliation_identity', $GLOBALS['ssi_plan_meta'][ $root_media_page_id ] ?? array() ), 'failed re-import restores the absence of producer reconciliation metadata on an existing post' );

$resolved_root_media_plan = ( new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve(
	$root_media_plan,
	array( 'theme_uri' => 'https://example.test/wp-content/themes/root-media-plan', 'runtime_capabilities' => array( 'asset_materialization' ) )
);
$resolve_companion_assets = new ReflectionMethod( Static_Site_Importer_Prepared_Plan_Application::class, 'resolve_companion_asset_references' );
$resolved_companion       = $resolve_companion_assets->invoke(
	null,
	array( 'blocks' => array( array( 'render' => '<img src="/media/example.jpg"><source srcset="/media/example.jpg 1x">' ) ) ),
	$root_media_plan,
	$resolved_root_media_plan
);
$resolved_companion_html  = (string) ( $resolved_companion['blocks'][0]['render'] ?? '' );
$assert( str_contains( $resolved_companion_html, 'src="' . $root_media_url . '"' ) && str_contains( $resolved_companion_html, 'srcset="' . $root_media_url . ' 1x"' ) && ! str_contains( $resolved_companion_html, '="/media/example.jpg' ), 'generated companion block renders resolve canonical root-relative assets through the materialized theme map' );

// A generated-theme import keeps publishing into its own theme exactly as before.
$generated_surface_plan    = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'      => '<main><h1>Generated surface</h1></main>',
			'assets/page.css' => '.generated-surface{color:invisible}',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $generated_surface_plan );
$generated_surface_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $generated_surface_plan, array( 'slug' => 'generated-surface', 'overwrite' => true ) );
$generated_surface_css     = get_theme_root() . '/generated-surface/assets/assets/page.css';
$generated_surface_styles  = array_values( array_filter(
	$generated_surface_receipt['completed']['files'] ?? array(),
	static fn( array $file ): bool => str_ends_with( strtolower( (string) ( $file['target_path'] ?? '' ) ), '.css' )
) );
$assert(
	'completed' === ( $generated_surface_receipt['status'] ?? '' )
	&& is_file( $generated_surface_css ) && str_contains( (string) file_get_contents( $generated_surface_css ), 'invisible' )
	&& count( $generated_surface_styles ) > 0
	&& array() === array_filter( $generated_surface_styles, static fn( array $file ): bool => 'generated_theme' !== ( $file['publication']['mode'] ?? '' ) ),
	'a generated-theme import still publishes its own assets in its own theme directory with unchanged receipt identity: ' . wp_json_encode( $generated_surface_receipt['errors'] ?? array() )
);

echo "Site plan materializer assets smoke passed.\n";
