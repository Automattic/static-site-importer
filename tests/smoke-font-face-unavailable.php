<?php
/**
 * An unavailable web font face is a finding (Automattic/static-site-importer#2054, item 5).
 *
 * The font materializer drops a face whose stylesheet, matching source or
 * font binary is unavailable (or keeps the source's remote Google stylesheet) and
 * reports `font_face_unavailable`; the remaining faces materialize and the
 * import continues. A digest mismatch stays an integrity failure. The finding
 * reaches Receipt_Projection::compose() as an accepted, reported asset loss.
 *
 * Run from the repository root:
 * php tests/smoke-font-face-unavailable.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO -- Standalone smoke stubs WordPress.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_parse_url( string $url ) { return parse_url( $url ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Stub.
function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); }
function sanitize_key( $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_text_field( $text ): string { return trim( (string) $text ); }
require_once __DIR__ . '/support/url-fetcher-transport.inc';

function apply_filters( string $hook, $value ) {
	return match ( $hook ) {
		'static_site_importer_url_resolved_ips' => array( '1.1.1.1' ),
		'static_site_importer_url_transport'    => ssi_fixture_url_transport( 'ssi_font_fixture_response' ),
		default                               => $value,
	};
}

function ssi_font_fixture_response( string $url, array $args ) {
	$body = $GLOBALS['ssi_font_responses'][ $url ] ?? null;
	return null === $body ? new WP_Error( 'http_request_failed' ) : array(
		'response' => array( 'code' => 200 ),
		'body'     => $body,
	);
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
foreach ( array( 'product-handoff-contract', 'import-report', 'diagnostic-loss-classes', 'source-findings', 'diagnostic-contract', 'artifact-diagnostics-adapter', 'report-diagnostics', 'asset-reporter', 'document-metadata-reporter', 'block-document-reporter', 'receipt-projection', 'site-plan-receipt', 'font-materializer' ) as $class_file ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-' . $class_file . '.php';
}

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

$google_url = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
$font_400   = 'https://fonts.gstatic.com/s/inter/v1/inter-400.woff2';
$font_700   = 'https://fonts.gstatic.com/s/inter/v1/inter-700.woff2';
$face_css   = static fn ( int $weight, string $url ): string => "@font-face { font-family: 'Inter'; font-style: normal; font-weight: {$weight}; src: url({$url}) format('woff2'); }";
$fixture    = "@import url('{$google_url}');\n:root{--font:'Inter',system-ui,sans-serif}body{font-family:var(--font)}";
$plan       = ( new Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder() )->fromWebFontSources(
	'<!doctype html><html><head><link rel="stylesheet" href="css/style.css"></head><body><main>Inter</main></body></html>',
	$fixture,
	array(
		array(
			'path'        => 'css/style.css',
			'content'     => $fixture,
			'source_hash' => hash( 'sha256', $fixture ),
		),
	)
);
$resolved   = array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => '<?php' ) ) ) );
$findings   = static fn ( array $overlay ): array => array_values( array_filter( $overlay['diagnostics'] ?? array(), static fn ( array $row ): bool => 'font_face_unavailable' === ( $row['code'] ?? '' ) ) );
$write      = static function ( array $overlay, string $target ): ?array {
	foreach ( $overlay['writes'] ?? array() as $candidate ) {
		if ( $target === $candidate['target_path'] ) {
			return $candidate;
		}
	}
	return null;
};
$weights    = static fn ( array $faces ): array => array_map( static fn ( array $face ): int => (int) $face['weight']['value'], $faces );
$assert( array( 700, 400 ) === $weights( $plan['webfont_contract']['faces'] ?? array() ), 'fixture: the producer declares the 700 and 400 Inter faces' );

// Producer: one font binary unavailable. That face is dropped; the other materializes.
$GLOBALS['ssi_font_responses'] = array(
	$google_url => $face_css( 400, $font_400 ) . "\n" . $face_css( 700, $font_700 ),
	$font_400   => 'inter-400-bytes',
);
$partial = Static_Site_Importer_Font_Materializer::prepare_overlay( $plan, $resolved );
$assert( ! is_wp_error( $partial ), 'producer-partial: an unavailable font binary no longer fails the import' );
$dropped = $findings( $partial );
$assert( 1 === count( $dropped ) && 'producer_font_fetch_failed' === ( $dropped[0]['reason_code'] ?? '' ) && 'dropped' === ( $dropped[0]['resolution'] ?? '' ) && $font_700 === ( $dropped[0]['url'] ?? '' ), 'producer-partial: one font_face_unavailable finding names the unavailable binary' );
$assert( 'Inter' === ( $dropped[0]['details']['family'] ?? '' ) && 700 === ( $dropped[0]['details']['weight']['value'] ?? null ) && 'normal' === ( $dropped[0]['details']['style'] ?? '' ) && str_contains( $dropped[0]['message'] ?? '', 'Inter (normal, weight 700)' ), 'producer-partial: the finding identifies the unavailable face by family, style and weight' );
$assert( array( 400 ) === $weights( $partial['required_faces'] ?? array() ), 'producer-partial: only the available face is required by the readiness probe' );
$embedded = $write( $partial, 'assets/css/embedded-fonts.css' );
$assert( null !== $embedded && str_contains( $embedded['content'], 'font-weight: 400' ) && ! str_contains( $embedded['content'], 'font-weight: 700' ) && ! str_contains( $embedded['content'], 'fonts.gstatic.com' ), 'producer-partial: embedded-fonts.css carries only the localized face' );

// Producer: the stylesheet is unavailable to the import. Visitors may still reach it, so its import is kept.
$GLOBALS['ssi_font_responses'] = array();
$unavailable                   = Static_Site_Importer_Font_Materializer::prepare_overlay( $plan, $resolved );
$assert( ! is_wp_error( $unavailable ), 'producer-stylesheet: an unavailable stylesheet no longer fails the import' );
$assert( array( 'producer_stylesheet_fetch_failed', 'producer_stylesheet_fetch_failed' ) === array_column( $findings( $unavailable ), 'reason_code' ), 'producer-stylesheet: each face reports font_face_unavailable once' );
$assert( array( 'remote_import_retained', 'remote_import_retained' ) === array_column( $findings( $unavailable ), 'resolution' ), 'producer-stylesheet: each finding says the remote import is kept' );
$assert( '@import "' . $google_url . '";' === trim( (string) ( $write( $unavailable, 'assets/css/embedded-fonts.css' )['content'] ?? '' ) ) && str_contains( (string) ( $write( $unavailable, 'functions.php' )['content'] ?? '' ), 'embedded-fonts.css' ), 'producer-stylesheet: the remote import is written once and enqueued' );
$assert( array() === $unavailable['required_faces'], 'producer-stylesheet: the readiness probe requires no remote face' );

// Producer: the stylesheet carries no source for one face, and an untrusted URL for the other.
$GLOBALS['ssi_font_responses'] = array( $google_url => $face_css( 700, 'http://fonts.example.test/inter-700.woff2' ) );
$sourceless                    = Static_Site_Importer_Font_Materializer::prepare_overlay( $plan, $resolved );
$assert( ! is_wp_error( $sourceless ), 'producer-source: missing and untrusted face sources no longer fail the import' );
$reasons = array_column( $findings( $sourceless ), 'reason_code' );
sort( $reasons );
$assert( array( 'producer_face_source_missing', 'producer_font_url_invalid' ) === $reasons, 'producer-source: the missing source and the invalid URL are each reported' );
$assert( null === $write( $sourceless, 'assets/css/embedded-fonts.css' ) && ! str_contains( (string) ( $write( $sourceless, 'functions.php' )['content'] ?? '' ), 'embedded-fonts.css' ), 'producer-source: no empty embedded stylesheet is written or enqueued' );

// Google answers some requests with kit URLs, which name no format. The file's signature decides.
$kit_400                       = 'https://fonts.gstatic.com/l/font?kit=inter400&skey=1&v=v1';
$kit_700                       = 'https://fonts.gstatic.com/l/font?kit=inter700&skey=1&v=v1';
$GLOBALS['ssi_font_responses'] = array(
	$google_url => $face_css( 400, $kit_400 ) . "\n" . $face_css( 700, $kit_700 ),
	$kit_400    => 'wOF2-inter-400-bytes',
	$kit_700    => '<html>not a font</html>',
);
$kits = Static_Site_Importer_Font_Materializer::prepare_overlay( $plan, $resolved );
$assert( ! is_wp_error( $kits ) && array( 400 ) === $weights( $kits['required_faces'] ?? array() ) && null !== $write( $kits, 'assets/fonts/' . hash( 'sha256', 'wOF2-inter-400-bytes' ) . '.woff2' ), 'producer-kit: a kit URL that returns a font is localized' );
$assert( array( $kit_700 ) === array_column( $findings( $kits ), 'url' ), 'producer-kit: a kit URL that returns something else is reported' );

// Real producer diagnostics have import references, but no face for an unsupported source.
$three_url      = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;700&display=swap';
$font_500       = 'https://fonts.gstatic.com/s/inter/v1/inter-500.woff2';
$good_css       = "@import url('{$three_url}');";
$missing_import = '@import url("https://fonts.example.test/missing.css");';
$stack          = 'main{font-family:"Missing Sans",Georgia,serif;font-style:italic;font-weight:600}';
$build_plan     = static function ( string $css, string $extra = '' ): array {
	$sources = array( array( 'path' => 'css/style.css', 'content' => $css ) );
	if ( '' !== $extra ) {
		$sources[] = array( 'path' => 'css/extra.css', 'content' => $extra );
	}
	return ( new Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder() )->fromWebFontSources( '<main>Text with an authored fallback stack</main>', $extra . $css, $sources );
};
$resolved['writes'][] = array( 'target_path' => 'style.css', 'payload' => array( 'encoding' => 'utf8', 'data' => $stack ) );
$GLOBALS['ssi_font_responses'] = array(
	$three_url => implode( "\n", array( $face_css( 400, $font_400 ), $face_css( 500, $font_500 ), $face_css( 700, $font_700 ) ) ),
	$font_400  => 'inter-400-bytes',
	$font_500  => 'inter-500-bytes',
	$font_700  => 'inter-700-bytes',
);
$good = Static_Site_Importer_Font_Materializer::prepare_overlay( $build_plan( $good_css . $stack ), $resolved );
$good_weights = $weights( $good['required_faces'] ?? array() );
sort( $good_weights );
$assert( array( 400, 500, 700 ) === $good_weights && array() === ( $good['diagnostics'] ?? null ) && 3 === substr_count( (string) ( $write( $good, 'assets/css/embedded-fonts.css' )['content'] ?? '' ), '@font-face' ), 'producer-good: all three good faces publish and require readiness without findings' );
$missing_face = '@font-face{font-family:"Missing Sans";font-style:italic;font-weight:600;src:url("https://fonts.example.test/missing.woff2")}';
$mixed_plan   = $build_plan( $good_css . $stack, $missing_import . $missing_face );
$assert( 'required' === $mixed_plan['webfont_contract']['browser_readiness']['state'] && array( 'webfont_import_unsupported_provider' ) === array_column( $mixed_plan['webfont_contract']['diagnostics'], 'code' ), 'fixture: a producer diagnostic accompanies three required faces' );
$mixed = Static_Site_Importer_Font_Materializer::prepare_overlay( $mixed_plan, $resolved );
$assert( ! is_wp_error( $mixed ), 'producer-mixed: an unsupported font source does not abort browser readiness for good faces' );
$mixed = is_wp_error( $mixed ) ? array() : $mixed;
$mixed_findings = $mixed['diagnostics'] ?? array();
$assert( array( 'webfont_import_unsupported_provider', 'producer_font_fetch_failed' ) === array_column( $mixed_findings, 'reason_code' ), 'producer-mixed: both the engine diagnostic and the unavailable declared face are findings' );
$assert( str_contains( $mixed_findings[1]['message'] ?? '', 'Missing Sans (italic, weight 600)' ), 'producer-mixed: the report names the face that was dropped' );
$assert( $good === array_replace( $mixed, array( 'diagnostics' => array() ) ) && null === $write( $mixed, 'style.css' ), 'producer-mixed: good font bytes, CSS, readiness and receipts are identical; no overlay rewrites the authored stack' );

$bad_imports = $missing_import . '@import url("https://fonts.googleapis.com/css2");';
$no_faces    = Static_Site_Importer_Font_Materializer::prepare_overlay( $build_plan( $bad_imports . $stack ), $resolved );
$assert( ! is_wp_error( $no_faces ) && array( 'font_producer_source_unavailable', 'font_producer_source_unavailable' ) === array_column( $no_faces['diagnostics'] ?? array(), 'code' ) && array() === ( $no_faces['required_faces'] ?? null ), 'producer-none: even without declared faces, both engine diagnostics become quality findings' );
$only_bad    = Static_Site_Importer_Font_Materializer::prepare_overlay( $build_plan( $bad_imports . $missing_face . $stack ), $resolved );
$assert( ! is_wp_error( $only_bad ), 'producer-none: an all-unusable site still imports' );
$only_bad = is_wp_error( $only_bad ) ? array() : $only_bad;
$assert( array( 'font_producer_source_unavailable', 'font_producer_source_unavailable', 'font_face_unavailable' ) === array_column( $only_bad['diagnostics'] ?? array(), 'code' ), 'producer-none: unresolved sources and the dropped face all become quality findings' );
$assert( array() === ( $only_bad['required_faces'] ?? null ) && null === $write( $only_bad, 'assets/css/embedded-fonts.css' ) && null === $write( $only_bad, 'style.css' ), 'producer-none: no font CSS or readiness obligations prevent native fallback' );

// Unknown schemas and digest mismatches stay integrity failures, even with a producer warning.
$unknown_plan = $mixed_plan;
$unknown_plan['webfont_contract']['schema'] .= '-unknown';
$unknown = Static_Site_Importer_Font_Materializer::prepare_overlay( $unknown_plan, $resolved );
$assert( is_wp_error( $unknown ) && 'static_site_importer_font_materialization_producer_contract_invalid' === $unknown->get_error_code() && '' !== $unknown->get_error_message(), 'integrity: unknown producer schema fails closed with a reason' );
if ( is_wp_error( $unknown ) ) {
	$failure_state = Static_Site_Importer_Site_Plan_Receipt::with_error_diagnostics( array(), $unknown );
	$assert( str_contains( $failure_state['failure_message'] ?? '', 'unsupported schema' ), 'integrity: the failure receipt keeps the reason for the user' );
}
$GLOBALS['ssi_font_responses'] = array(
	$google_url => $face_css( 400, $font_400 ) . "\n" . $face_css( 700, $font_700 ),
	$font_400   => 'inter-400-bytes',
	$font_700   => 'inter-700-bytes',
);
$digest_plan = $mixed_plan;
foreach ( $digest_plan['webfont_contract']['imports'] as &$import ) {
	if ( $three_url === $import['source']['url'] ) {
		$import['source']['expected_digest'] = 'sha256:' . str_repeat( '0', 64 );
		break;
	}
}
unset( $import );
$GLOBALS['ssi_font_responses'][ $three_url ] = $face_css( 400, $font_400 );
$digest      = Static_Site_Importer_Font_Materializer::prepare_overlay( $digest_plan, $resolved );
$assert( is_wp_error( $digest ) && 'static_site_importer_font_materialization_producer_stylesheet_digest_mismatch' === $digest->get_error_code() && '' !== $digest->get_error_message(), 'integrity: a stylesheet digest mismatch fails closed with a reason' );
$face_digest_plan = $plan;
$face_digest_plan['webfont_contract']['faces'][0]['expected_sha256'] = str_repeat( 'a', 64 );
$face_digest = Static_Site_Importer_Font_Materializer::prepare_overlay( $face_digest_plan, $resolved );
$assert( is_wp_error( $face_digest ) && 'static_site_importer_font_materialization_producer_font_digest_mismatch' === $face_digest->get_error_code() && '' !== $face_digest->get_error_message(), 'integrity: a font binary digest mismatch fails closed with a reason' );

// Legacy Google path: an unavailable stylesheet keeps the remote @import.
$legacy = array(
	'schema'      => 'blocks-engine/php-transformer/font-materialization-plan/v1',
	'provider'    => 'google_fonts',
	'fonts'       => array( array( 'family' => 'Inter' ) ),
	'stylesheets' => array(
		array(
			'path'    => 'assets/css/fonts.css',
			'content' => "@import url('{$google_url}');\n",
		),
	),
);
$GLOBALS['ssi_font_responses'] = array();
$legacy_overlay                = Static_Site_Importer_Font_Materializer::prepare_overlay( $legacy, $resolved );
$assert( ! is_wp_error( $legacy_overlay ), 'legacy: an unavailable Google stylesheet no longer fails the import' );
$legacy_findings = $findings( $legacy_overlay );
$assert( 1 === count( $legacy_findings ) && 'remote_import_retained' === ( $legacy_findings[0]['resolution'] ?? '' ) && 'stylesheet_fetch_failed' === ( $legacy_findings[0]['reason_code'] ?? '' ), 'legacy: one font_face_unavailable finding records the retained remote import' );
$assert( str_contains( (string) ( $write( $legacy_overlay, 'assets/css/embedded-fonts.css' )['content'] ?? '' ), '@import "' . $google_url . '"' ), 'legacy: the remote Google @import is kept' );

// The findings reach Receipt_Projection::compose() as accepted, reported asset losses.
$receipt = array(
	'plan'             => array(
		'schema'         => 'blocks-engine/wordpress-site-plan/v2',
		'diagnostics'    => array(),
		'quality'        => array(),
		'source'         => array(
			'schema'      => 'blocks-engine/php-transformer/site-artifact/v1',
			'source_hash' => 'font-face-unavailable',
			'entry_path'  => 'website/index.html',
			'provenance'  => array(),
		),
		'template_parts' => array(),
		'pages'          => array(),
		'writes'         => array(),
		'assets'         => array(),
	),
	'theme'            => array(
		'slug' => 'font-face-unavailable',
		'dir'  => sys_get_temp_dir() . '/font-face-unavailable',
	),
	'completed'        => array(
		'files'                => array(),
		'font_materialization' => array(
			'files'       => array(),
			'diagnostics' => array_merge( $partial['diagnostics'], $legacy_overlay['diagnostics'], $mixed_findings ),
		),
	),
	'existing_matches' => array( 'pages' => array() ),
	'extensions'       => array(),
);
$projection = Static_Site_Importer_Receipt_Projection::compose( $receipt, array(), array(), array(), array(), 'font-face-unavailable-run', array(), array() );
$report     = $projection['report'];
$quality    = Static_Site_Importer_Report_Diagnostics::finalize_report( $report, array() );
$stored     = json_decode( (string) json_encode( $report->to_array() ), true );
$rows       = array_values( array_filter( $stored['diagnostics'] ?? array(), static fn ( $row ): bool => is_array( $row ) && 'font_face_unavailable' === ( $row['code'] ?? '' ) ) );
$assert( 3 === count( $rows ), 'compose: all font_face_unavailable findings reach the stored report' );
$missing_rows = array_values( array_filter( $rows, static fn ( array $row ): bool => 'Missing Sans' === ( $row['details']['family'] ?? '' ) ) );
$assert( 1 === count( $missing_rows ) && str_contains( $missing_rows[0]['message'] ?? '', 'Missing Sans (italic, weight 600)' ), 'compose: the stored report names the dropped face and its descriptors' );
foreach ( $rows as $row ) {
	$assert(
		'asset' === ( $row['unit'] ?? '' ) && 'static-site-importer' === ( $row['owning_layer'] ?? '' ) && 'omitted_unit' === ( $row['loss_class'] ?? '' ) && 'accepted_reported_loss' === ( $row['acceptability'] ?? '' ) && '' !== ( $row['location'] ?? '' ),
		'compose: ' . ( $row['reason_code'] ?? '' ) . ' is an accepted, reported asset loss at its URL'
	);
}
$assert( array() === array_filter( $stored['diagnostics'] ?? array(), static fn ( $row ): bool => is_array( $row ) && 'font_materialization_failed' === ( $row['type'] ?? '' ) ), 'compose: internal font evidence rows stay in the receipt, not the findings' );
$source_findings = array_values( array_filter( $stored['diagnostics'] ?? array(), static fn ( array $row ): bool => 'font_producer_source_unavailable' === ( $row['code'] ?? '' ) ) );
$assert( 1 === count( $source_findings ) && 'accepted_reported_loss' === ( $source_findings[0]['acceptability'] ?? '' ) && 'css/extra.css' === ( $source_findings[0]['location'] ?? '' ), 'compose: the missing producer source is a located, accepted loss' );
$assert( false === $quality['fail_import'], 'compose: an unavailable font face does not fail the import' );

if ( array() !== $failures ) {
	fwrite( STDERR, 'FAIL: ' . implode( "\nFAIL: ", $failures ) . "\n" );
	exit( 1 );
}
echo "smoke-font-face-unavailable: ok\n";
