<?php
/**
 * Classic and block theme scaffolds, previews and runtime references.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';
require_once __DIR__ . '/fixtures/core-html-api.php';

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-compilation-preparation.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-exporter.php';

// The released producer assigns runtime scripts by their source document and
// occurrence. Exercise its paired theme/companion output before SSI resolves
// the plan into generated-theme writes.
$theme_owned_runtime  = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'        => '<main><canvas id="theme-chart" class="chart">fallback</canvas><script src="js/theme-chart.js"></script><script>const ctx = document.getElementById("theme-chart").getContext("2d"); ctx.fillRect(0, 0, 10, 10);</script></main>',
			'js/theme-chart.js' => 'const c = document.getElementById("theme-chart").getContext("2d"); c.strokeRect(0, 0, 5, 5);',
		),
	)
)->toArray();
$theme_owned_plan     = $theme_owned_runtime['source_reports']['wordpress_site_plan'];
$theme_owned_payload  = $theme_owned_runtime['source_reports']['companion_plugin_payload'] ?? array();
$theme_owned_resolved = ( new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $theme_owned_plan, array( 'theme_uri' => 'https://example.test/wp-content/themes/released-script-ownership' ) );
$theme_owned_scripts  = $theme_owned_resolved['pages'][0]['document_metadata']['scripts'] ?? array();
$assert( 2 === count( $theme_owned_scripts ) && isset( $theme_owned_scripts[0]['asset_reference'], $theme_owned_scripts[1]['asset_reference'] ) && array() === ( $theme_owned_payload['preserved_js'] ?? array() ), 'released producer keeps canvas-required runtime exclusively in generated-theme output' );

$inline_only_theme   = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<main><canvas id="inline-chart"></canvas><script>document.getElementById("inline-chart").getContext("2d");</script></main>',
		),
	)
)->toWordPressSitePlanView();
$inline_only_scripts = $inline_only_theme['wordpress_site_plan']['pages'][0]['document_metadata']['scripts'] ?? array();
$assert( 1 === count( $inline_only_scripts ) && isset( $inline_only_scripts[0]['asset_reference'] ) && array() === ( $inline_only_theme['companion_plugin_payload']['preserved_js'] ?? array() ), 'released producer keeps inline-only canvas execution in its generated-theme declaration' );

$companion_owned_runtime = ( new ArtifactCompiler() )->compile(
	array(
		'site'  => array( 'name' => 'Released Companion', 'slug' => 'released-companion' ),
		'files' => array(
			'index.html' => '<main><p class="status">Ready</p></main><script>window.__companionOnly=true;</script>',
		),
	)
)->toArray();
$companion_owned_payload = $companion_owned_runtime['source_reports']['companion_plugin_payload'] ?? array();
$standalone_plan         = $companion_owned_runtime['source_reports']['wordpress_site_plan'];
$standalone_scripts      = $standalone_plan['pages'][0]['document_metadata']['scripts'] ?? array();
$standalone_assets       = array_values( array_filter( $standalone_plan['assets'] ?? array(), static fn( array $asset ): bool => 'script' === ( $asset['role'] ?? '' ) ) );
$assert( array() === $companion_owned_payload && 1 === count( $standalone_scripts ) && 1 === count( $standalone_assets ) && 'window.__companionOnly=true;' === ( $standalone_assets[0]['content'] ?? '' ) && '{{wordpress-site-plan:asset:' . $standalone_assets[0]['token'] . '}}' === ( $standalone_scripts[0]['asset_reference'] ?? '' ), 'released producer preserves standalone script bytes with exactly one generated-theme owner and no duplicate companion enqueue' );
$theme_owned_script_writes = array_values(
	array_filter(
		$standalone_plan['writes'] ?? array(),
		static fn( array $write ): bool => str_contains( (string) ( $write['payload']['data'] ?? '' ), 'window.__companionOnly=true;' )
	)
);
$assert( 1 === count( $theme_owned_script_writes ) && array() === ( $companion_owned_payload['preserved_js'] ?? array() ), 'released producer carries standalone inline runtime in one generated-theme script asset without duplicating it in the companion payload' );

$same_content_cross_route = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<main><canvas id="chart"></canvas><script>document.getElementById("chart").getContext("2d");</script></main>',
			'about.html' => '<main><canvas id="chart"></canvas><script>document.getElementById("chart").getContext("2d");</script></main>',
		),
	)
)->toWordPressSitePlanView();
$cross_route_scripts      = array_map( static fn( array $page ): int => count( $page['document_metadata']['scripts'] ?? array() ), $same_content_cross_route['wordpress_site_plan']['pages'] ?? array() );
$assert( array( 1, 1 ) === $cross_route_scripts && array() === ( $same_content_cross_route['companion_plugin_payload']['preserved_js'] ?? array() ), 'released producer retains same-content inline scripts as separate generated-theme declarations across routes' );

[ $classic_plan, $classic_projection ] = $compile_classic_projection();

$classic_receipt             = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$classic_plan,
	array(
		'slug'                     => 'classic-site-plan',
		'name'                     => 'Classic Site',
		'theme_materialization'    => 'classic',
		'classic_theme_projection' => $classic_projection,
		'activate'                 => true,
	)
);
$classic_root                = $GLOBALS['ssi_plan_root'] . '/classic-site-plan';
$classic_pages               = json_decode( (string) file_get_contents( $classic_root . '/classic-pages.json' ), true );
$assert( 'completed' === $classic_receipt['status'] && 'source_artifact_projection' === ( $classic_receipt['theme_materialization']['status'] ?? '' ), 'classic strategy materializes through the canonical receipt path with strategy evidence' );
$assert( array() === array_diff( array( 'style.css', 'functions.php', 'header.php', 'footer.php', 'front-page.php', 'page.php', 'single.php', 'index.php', 'archive.php', 'search.php', '404.php', 'classic-pages.json', 'classic-chrome.json', 'classic-bindings.json', 'assets/assets/logo.svg', 'assets/assets/site.css' ), array_column( $classic_receipt['completed']['files'], 'target_path' ) ), 'classic receipt records the complete fixed scaffold, canonical assets, and inert data files' );
$assert( str_contains( (string) ( $classic_pages['pages']['index.html']['html'] ?? '' ), 'https://example.test/wp-content/themes/classic-site-plan/assets/assets/logo.svg' ) && ! str_contains( (string) ( $classic_pages['pages']['index.html']['html'] ?? '' ), 'onerror=' ) && ! str_contains( (string) ( $classic_pages['pages']['index.html']['html'] ?? '' ), 'javascript:' ) && ! str_contains( (string) ( $classic_pages['pages']['index.html']['html'] ?? '' ), '<script' ), 'classic page data rewrites declared asset URLs and strips executable artifact HTML' );
$assert( str_contains( (string) file_get_contents( $classic_root . '/functions.php' ), 'get_post_meta( get_queried_object_id()' ) && str_contains( (string) file_get_contents( $classic_root . '/functions.php' ), "wp_enqueue_style( 'static-site-importer-classic'" ) && 'classic-site-plan' === ( $GLOBALS['ssi_plan_options']['stylesheet'] ?? '' ), 'classic scaffold resolves data by reconciliation provenance, enqueues its stylesheet, and activates through the existing operation lifecycle' );
$hostile_projection                                   = $classic_projection;
$hostile_projection['pages']['index.html']['html']    = '<main><script>classic-hostile</script><img src="javascript:classic-hostile" onerror="classic-hostile"><iframe srcdoc="<script>classic-hostile</script>"></iframe><svg><animate attributeName="href" values="javascript:classic-hostile"></animate></svg></main>';
$hostile_projection['chrome']['header']               = '<header onclick="classic-hostile"><a href="javascript:classic-hostile">Hostile</a><svg><set attributeName="href" to="javascript:classic-hostile"></set></svg></header>';
$hostile_projection['stylesheets']['assets/site.css'] = 'body{background:url(javascript:classic-hostile);behavior:url(classic-hostile)}';
$hostile_receipt                                      = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$classic_plan,
	array(
		'slug'                     => 'classic-hostile-direct',
		'name'                     => 'Classic Hostile Direct',
		'theme_materialization'    => 'classic',
		'classic_theme_projection' => $hostile_projection,
	)
);
$hostile_root   = $GLOBALS['ssi_plan_root'] . '/classic-hostile-direct';
$hostile_output = (string) file_get_contents( $hostile_root . '/classic-pages.json' ) . (string) file_get_contents( $hostile_root . '/classic-chrome.json' ) . (string) file_get_contents( $hostile_root . '/classic-bindings.json' ) . (string) file_get_contents( $hostile_root . '/functions.php' ) . (string) file_get_contents( $hostile_root . '/style.css' );
$assert( 'completed' === $hostile_receipt['status'] && array() === array_filter( array( '<script', 'onerror', 'onclick', 'javascript:', 'srcdoc', '<iframe', '<animate', '<set', 'behavior:' ), static fn( string $needle ): bool => str_contains( strtolower( $hostile_output ), $needle ) ), 'direct classic projections sanitize script, event, javascript URL, srcdoc, and SVG mutation payloads before JSON or PHP rendering' );
$invalid_projection                         = $classic_projection;
$invalid_projection['pages']['forged.html'] = array(
	'source_path' => 'forged.html',
	'html'        => '<script>classic-hostile</script>',
);
$invalid_projection_receipt                 = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$classic_plan,
	array(
		'slug'                     => 'classic-invalid-direct',
		'theme_materialization'    => 'classic',
		'classic_theme_projection' => $invalid_projection,
	)
);
$assert( 'rejected' === $invalid_projection_receipt['status'] && 'static_site_importer_classic_projection_page_structure_invalid' === ( $invalid_projection_receipt['diagnostics'][0]['reason_code'] ?? '' ) && ! is_dir( $GLOBALS['ssi_plan_root'] . '/classic-invalid-direct' ), 'direct classic projections reject forged structural page fields before mutation' );

// A preview is consumed automatically at the artifact boundary and uses the
// same conflict/rollback contract as the rest of the generated theme.
$preview_png      = getenv( 'SSI_THEME_PREVIEW' ) ? file_get_contents( getenv( 'SSI_THEME_PREVIEW' ) ) : base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXioAAAAASUVORK5CYII=' );
$preview_artifact = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array( 'path' => 'website/index.html', 'content' => '<!doctype html><title>Preview</title><main><h1>Preview homepage</h1></main>' ),
		array( 'path' => 'website/site-preview.png', 'content_base64' => base64_encode( $preview_png ) ),
	),
);
foreach ( array( 'block', 'classic' ) as $preview_strategy ) {
	$preview_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $preview_artifact, array( 'slug' => 'preview-' . $preview_strategy, 'theme_materialization' => $preview_strategy ) );
	$assert( ! is_wp_error( $preview_compiled ) && isset( $preview_compiled['args']['theme_screenshot'] ), 'artifact compilation discovers the portable preview (' . $preview_strategy . '): ' . ( is_wp_error( $preview_compiled ) ? $preview_compiled->get_error_code() . ' ' . $preview_compiled->get_error_message() : 'missing preview' ) );
	$register_plan_blocks( $preview_compiled['plan'] );
	$preview_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $preview_compiled['plan'], $preview_compiled['args'] );
	$preview_theme   = $GLOBALS['ssi_plan_root'] . '/preview-' . $preview_strategy;
	$assert( 'completed' === $preview_receipt['status'] && file_get_contents( $preview_theme . '/screenshot.png' ) === $preview_png, 'generated theme contains the exact producer PNG (' . $preview_strategy . ')' );
	$preview_files = array_filter( $preview_receipt['completed']['files'], static fn( array $file ): bool => 'screenshot.png' === $file['target_path'] );
	$assert( 1 === count( $preview_files ), 'thumbnail has a canonical completed-file receipt (' . $preview_strategy . ')' );
	ssi_plan_mark_theme_owned( 'preview-' . $preview_strategy );
	$preview_retry = Static_Site_Importer_Site_Plan_Persistence::materialize( $preview_compiled['plan'], $preview_compiled['args'] );
	$assert( 'completed' === $preview_retry['status'], 'byte-identical thumbnail reconciles on retry (' . $preview_strategy . ')' );
	if ( getenv( 'SSI_THEME_PREVIEW' ) ) {
		echo 'Generated preview theme: ' . $preview_theme . "\n";
	}
}
$missing_preview = $preview_artifact;
unset( $missing_preview['files'][1] );
$assert( null === Static_Site_Importer_Theme_Screenshot::from_artifact( $missing_preview ), 'legacy artifacts without previews remain supported' );
$invalid_preview                               = $preview_artifact;
$invalid_preview['files'][1]['content_base64'] = base64_encode( 'not a PNG' );
$assert( null === Static_Site_Importer_Theme_Screenshot::from_artifact( $invalid_preview ), 'invalid optional previews are ignored' );
$existing_preview = Static_Site_Importer_Theme_Screenshot::with_write( array( 'writes' => array() ), array( 'destination' => 'existing_theme', 'theme_screenshot' => $preview_compiled['args']['theme_screenshot'] ) );
$assert( array() === $existing_preview['writes'], 'existing-theme imports do not replace the host theme thumbnail' );

// The canonical scaffold consumption must apply the consumer-resolved site
// identity through the canonical scaffold contract: the producer's generic
// placeholder style.css header may never reach a generated theme (issue 1970).
$identity_artifact   = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'      => '<!doctype html><html><head><title>Dana Whitfield &mdash; Home</title><link rel="stylesheet" href="/assets/site.css"></head><body><main><h1>Home</h1></main></body></html>',
		'about.html'      => '<main><h1>About</h1></main>',
		'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
		'assets/site.css' => 'main { background: url(assets/logo.svg); }',
	),
);
$identity_plan       = ( new ArtifactCompiler() )->compile( $identity_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $identity_plan );
$identity_receipt    = Static_Site_Importer_Site_Plan_Persistence::materialize( $identity_plan, array( 'slug' => 'identity-scaffold' ) );
$identity_style_path = $GLOBALS['ssi_plan_root'] . '/identity-scaffold/style.css';
$identity_style      = is_file( $identity_style_path ) ? (string) file_get_contents( $identity_style_path ) : '';
$assert( 'completed' === $identity_receipt['status'] && '' !== $identity_style, 'identity scaffold plan materializes a generated block theme' );
$assert( 'Dana Whitfield' === ( $identity_receipt['theme']['name'] ?? '' ), 'the materialization receipt carries the resolved consumer identity name', (string) wp_json_encode( $identity_receipt['theme'] ?? array() ) );
$assert( str_starts_with( $identity_style, "/*\nTheme Name: Dana Whitfield\n" ), 'generated block theme header carries the source-backed site name resolved from the plan entrypoint', $identity_style );
$assert( str_contains( $identity_style, "\nText Domain: identity-scaffold\n" ), 'generated block theme header carries the generated theme text domain', $identity_style );
$assert( str_contains( $identity_style, "\nAuthor: Static Site Importer\n" ) && str_contains( $identity_style, "\nDescription: Materialized from a compiled website artifact.\n" ), 'generated block theme header carries generator attribution and description', $identity_style );
$assert( ! str_contains( $identity_style, 'Blocks Engine Site' ), 'the producer placeholder header never reaches the generated theme', $identity_style );
$named_receipt        = Static_Site_Importer_Site_Plan_Persistence::materialize( $identity_plan, array( 'slug' => 'identity-named', 'name' => 'Whitfield Atelier' ) );
$identity_named_style = (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/identity-named/style.css' );
$assert( 'completed' === $named_receipt['status'] && str_starts_with( $identity_named_style, "/*\nTheme Name: Whitfield Atelier\n" ), 'an explicit identity name wins over the extracted source title', $identity_named_style );
$identity_provenance = array(
	'schema'         => 'blocks-engine/generated-artifact-provenance/v1',
	'generator'      => 'blocks-engine/php-transformer',
	'engine_version' => '9.9.9',
	'artifact_hash'  => str_repeat( 'cafe', 8 ),
);
Static_Site_Importer_Site_Plan_Persistence::materialize( $identity_plan, array( 'slug' => 'identity-provenance', 'artifact_provenance' => $identity_provenance ) );
$identity_provenance_style = (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/identity-provenance/style.css' );
$identity_version          = array();
$identity_update_uri       = array();
$assert( 1 === preg_match( '/^Version: [0-9][0-9A-Za-z.\-]*\+cafecafe$/m', $identity_provenance_style, $identity_version ) && 1 === preg_match( '/^Update URI: (\S+)$/m', $identity_provenance_style, $identity_update_uri ) && 'static-site-importer.invalid' === ( parse_url( (string) $identity_update_uri[1], PHP_URL_HOST ) ?? '' ) && 'identity-provenance' === trim( (string) parse_url( (string) $identity_update_uri[1], PHP_URL_PATH ), '/' ), 'provenance-carrying scaffold headers keep the producing-build version and parseable artifact Update URI', $identity_provenance_style );
ssi_plan_mark_theme_owned( 'identity-scaffold' );
$identity_retry = Static_Site_Importer_Site_Plan_Persistence::materialize( $identity_plan, array( 'slug' => 'identity-scaffold' ) );
$assert( 'completed' === $identity_retry['status'] && file_get_contents( $identity_style_path ) === $identity_style, 'identity scaffold reconciles byte-identically on retry' );
$classic_identity_artifact = array(
	'entrypoint' => $identity_artifact['entrypoint'],
	'files'      => array_map(
		static fn( string $path, string $content ): array => array( 'path' => $path, 'content' => $content ),
		array_keys( $identity_artifact['files'] ),
		array_values( $identity_artifact['files'] )
	),
);
$classic_identity_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $classic_identity_artifact, array( 'slug' => 'identity-classic', 'theme_materialization' => 'classic' ) );
$assert( ! is_wp_error( $classic_identity_compiled ), 'classic identity compilation prepares: ' . ( is_wp_error( $classic_identity_compiled ) ? $classic_identity_compiled->get_error_message() : '' ) );
$classic_identity_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $classic_identity_compiled['plan'], array( 'slug' => 'identity-classic', 'theme_materialization' => 'classic', 'classic_theme_projection' => $classic_identity_compiled['args']['classic_theme_projection'] ) );
$classic_identity_style   = (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/identity-classic/style.css' );
$assert( 'completed' === $classic_identity_receipt['status'] && str_starts_with( $classic_identity_style, "/*\nTheme Name: Dana Whitfield\nText Domain: static-site-importer\n" ), 'classic scaffold resolves the source-backed identity when no explicit name is supplied', $classic_identity_style );
$classic_named_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $classic_identity_artifact, array( 'slug' => 'identity-classic-named', 'name' => 'Whitfield Atelier', 'theme_materialization' => 'classic' ) );
$classic_named_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize( $classic_named_compiled['plan'], array( 'slug' => 'identity-classic-named', 'name' => 'Whitfield Atelier', 'theme_materialization' => 'classic', 'classic_theme_projection' => $classic_named_compiled['args']['classic_theme_projection'] ) );
$assert( 'completed' === $classic_named_receipt['status'] && str_starts_with( (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/identity-classic-named/style.css' ), "/*\nTheme Name: Whitfield Atelier\n" ), 'classic scaffold keeps an explicit identity name', (string) file_get_contents( $GLOBALS['ssi_plan_root'] . '/identity-classic-named/style.css' ) );
// Preview omission is diagnosable through one bounded evidence vocabulary: a
// closed status set projected into the import report, never a silent null.
$bounded_statuses = array(
	Static_Site_Importer_Theme_Screenshot::STATUS_ABSENT,
	Static_Site_Importer_Theme_Screenshot::STATUS_INVALID,
	Static_Site_Importer_Theme_Screenshot::STATUS_UNAVAILABLE,
	Static_Site_Importer_Theme_Screenshot::STATUS_MATERIALIZED,
);
$evidence_assert  = static function ( array $evidence, string $status, string $label ) use ( $assert, $bounded_statuses ): void {
	$assert(
		'static-site-importer/theme-preview-evidence/v1' === ( $evidence['schema'] ?? '' )
		&& in_array( $status, $bounded_statuses, true )
		&& $status === ( $evidence['status'] ?? '' )
		&& '' !== (string) ( $evidence['source_path'] ?? '' ),
		$label . ' carries the bounded evidence record (' . $status . ')',
		wp_json_encode( $evidence )
	);
};
$inline_evidence  = Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $preview_artifact );
$evidence_assert( $inline_evidence, 'materialized', 'inline content transport' );
$assert(
	'content' === $inline_evidence['transport'] && 'website/site-preview.png' === $inline_evidence['source_path']
	&& strlen( $preview_png ) === $inline_evidence['bytes'] && hash( 'sha256', $preview_png ) === $inline_evidence['sha256'],
	'materialized evidence records the resolved preview bytes and digest'
);
$absent_evidence = Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $missing_preview );
$evidence_assert( $absent_evidence, 'absent', 'legacy artifact' );
$invalid_evidence = Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $invalid_preview );
$evidence_assert( $invalid_evidence, 'invalid', 'non-PNG preview bytes' );
$assert(
	'content' === $invalid_evidence['transport'] && hash( 'sha256', 'not a PNG' ) === $invalid_evidence['sha256'],
	'invalid evidence digests the rejected preview bytes for lineage comparison'
);
$orphan_reference     = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array( 'path' => 'website/index.html', 'content' => '<!doctype html><title>Preview</title><main><h1>Preview homepage</h1></main>' ),
		array(
			'path'              => 'website/site-preview.png',
			'payload_reference' => array(
				'schema' => 'blocks-engine/payload-reference/v1',
				'id'     => 'zip-entry:site-preview.png',
				'bytes'  => strlen( $preview_png ),
				'sha256' => hash( 'sha256', $preview_png ),
			),
		),
	),
);
$unavailable_evidence = Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $orphan_reference );
$evidence_assert( $unavailable_evidence, 'unavailable', 'reference transport without a reader' );
$assert( 'payload_reference' === $unavailable_evidence['transport'], 'unavailable evidence names the declared transport' );

// A staged ZIP-style payload reference resolves through the existing reader at
// the compile boundary, without adding a second archive-reading path.
$reference_reader   = new class( $preview_png ) implements Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader {
	public function __construct( private string $bytes ) {}
	public function read( array $reference ): string {
		if ( hash( 'sha256', $this->bytes ) !== ( $reference['sha256'] ?? '' ) ) {
			throw new RuntimeException( 'The declared payload reference changed.' );
		}
		return $this->bytes;
	}
};
$reference_evidence = Static_Site_Importer_Theme_Screenshot::evidence_from_artifact( $orphan_reference, $reference_reader );
$evidence_assert( $reference_evidence, 'materialized', 'payload-reference transport with a reader' );
$assert( hash( 'sha256', $preview_png ) === $reference_evidence['sha256'], 'reference-backed discovery resolves the exact staged bytes' );
$reference_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact(
	$orphan_reference,
	array(
		'slug'                 => 'preview-reference',
		'theme_materialization' => 'block',
		'_static_site_importer_payload_reader' => $reference_reader,
	)
);
$assert(
	! is_wp_error( $reference_compiled ) && isset( $reference_compiled['args']['theme_screenshot'] ),
	'compile discovers a reference-backed preview through the existing payload reader' . ( is_wp_error( $reference_compiled ) ? ' [' . $reference_compiled->get_error_code() . ' ' . $reference_compiled->get_error_message() . ']' : ( isset( $reference_compiled['args']['theme_screenshot'] ) ? '' : ' [evidence=' . wp_json_encode( $reference_compiled['args']['theme_screenshot_evidence'] ?? null ) . ']' ) )
);
if ( ! is_wp_error( $reference_compiled ) ) {
	$reference_write_evidence = $reference_compiled['args']['theme_screenshot_evidence'];
	$evidence_assert( $reference_write_evidence, 'materialized', 'compile-level evidence' );
	$assert( 'payload_reference' === $reference_write_evidence['transport'], 'compile-level evidence records the payload-reference transport' );
	$register_plan_blocks( $reference_compiled['plan'] );
	$reference_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $reference_compiled['plan'], $reference_compiled['args'] );
	$assert(
		'completed' === $reference_receipt['status'] && file_get_contents( $GLOBALS['ssi_plan_root'] . '/preview-reference/screenshot.png' ) === $preview_png,
		'a staged-ZIP-equivalent preview materializes byte-identical PNG bytes'
	);
	$reference_report  = Static_Site_Importer_Receipt_Projection::compose(
		$reference_receipt,
		$reference_compiled['args'],
		array(),
		array(),
		array(),
		'00000000-0000-4000-8000-000000000000',
		array(),
		array()
	);
	$reference_section = $reference_report['report']->section( 'theme_preview' );
	$evidence_assert( $reference_section, 'materialized', 'import-report projection' );
	$reference_diagnostics = array_column( $reference_report['report']->section( 'diagnostics' ), 'code' );
	$assert( ! in_array( 'static_site_importer_theme_preview_materialized', $reference_diagnostics, true ), 'materialized previews raise no anomaly diagnostic' );
}
$unavailable_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact(
	$orphan_reference,
	array(
		'slug'                  => 'preview-unavailable',
		'theme_materialization' => 'block',
		'_static_site_importer_payload_reader' => new class() implements Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader {
			public function read( array $reference ): string {
				throw new RuntimeException( 'The staged payload is unavailable.' );
			}
		},
	)
);
$assert( ! is_wp_error( $unavailable_compiled ), 'an unreadable optional preview does not fail the import' );
if ( ! is_wp_error( $unavailable_compiled ) ) {
	$evidence_assert( $unavailable_compiled['args']['theme_screenshot_evidence'], 'unavailable', 'compile without a payload reader' );
	$assert( ! isset( $unavailable_compiled['args']['theme_screenshot'] ), 'unavailable previews attach no theme write payload' );
	$register_plan_blocks( $unavailable_compiled['plan'] );
	$unavailable_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $unavailable_compiled['plan'], $unavailable_compiled['args'] );
	$assert( 'completed' === $unavailable_receipt['status'] && ! file_exists( $GLOBALS['ssi_plan_root'] . '/preview-unavailable/screenshot.png' ), 'unavailable previews leave legacy imports with no partial thumbnail [' . $unavailable_receipt['status'] . ' ' . wp_json_encode( array_slice( $unavailable_receipt['errors'] ?? array(), 0, 2 ) ) . ']' );
	$unavailable_report  = Static_Site_Importer_Receipt_Projection::compose(
		$unavailable_receipt,
		$unavailable_compiled['args'],
		array(),
		array(),
		array(),
		'00000000-0000-4000-8000-000000000000',
		array(),
		array()
	);
	$unavailable_section = $unavailable_report['report']->section( 'theme_preview' );
	$evidence_assert( $unavailable_section, 'unavailable', 'import-report projection' );
	$unavailable_codes = array_column( $unavailable_report['report']->section( 'diagnostics' ), 'code' );
	$assert( in_array( 'static_site_importer_theme_preview_unavailable', $unavailable_codes, true ), 'unavailable previews report one bounded diagnostic instead of silent omission' );
}
$invalid_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact(
	$invalid_preview,
	array(
		'slug'                  => 'preview-invalid',
		'theme_materialization' => 'block',
	)
);
$assert( ! is_wp_error( $invalid_compiled ) && Static_Site_Importer_Theme_Screenshot::STATUS_INVALID === ( $invalid_compiled['args']['theme_screenshot_evidence']['status'] ?? '' ), 'non-PNG preview bytes stay invalid at the compile boundary' );
if ( ! is_wp_error( $invalid_compiled ) ) {
	$register_plan_blocks( $invalid_compiled['plan'] );
	$invalid_report = Static_Site_Importer_Receipt_Projection::compose(
		Static_Site_Importer_Site_Plan_Persistence::materialize( $invalid_compiled['plan'], $invalid_compiled['args'] ),
		$invalid_compiled['args'],
		array(),
		array(),
		array(),
		'00000000-0000-4000-8000-000000000000',
		array(),
		array()
	);
	$invalid_codes  = array_column( $invalid_report['report']->section( 'diagnostics' ), 'code' );
	$assert( in_array( 'static_site_importer_theme_preview_invalid', $invalid_codes, true ), 'invalid previews report one bounded diagnostic instead of silent omission' );
	$assert(
		Static_Site_Importer_Theme_Screenshot::STATUS_INVALID === ( $invalid_report['report']->section( 'theme_preview' )['status'] ?? '' ),
		'the import report keeps the invalid preview status for lineage diagnosis'
	);
}

// Route templates inline the entire page, not the rewritten header part.
$nav_artifact = array(
	'entrypoint' => 'index.html',
	'files' => array( 'index.html' => '<main><h1>Home</h1></main>', 'products/route.html' => '<main><h1>Route product</h1></main>' ),
	'runtime_declarations' => array( array(
		'kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'index.html',
		'payload' => array( 'schema' => 'generic/products/v1', 'entities' => array( array(
			'id' => 'navigation-route-product', 'name' => 'Route product', 'slug' => 'navigation-route', 'regular_price' => '24',
			'source_path' => 'products/route.html', 'source_route' => '/products/route', 'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1',
		) ) ),
	) ),
);
$nav_plan = ( new ArtifactCompiler() )->compile( $nav_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$nav_token = 'navigation-aaaaaaaaaaaaaaaa';
$nav_markup = '<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation {"ref":"{{wordpress-site-plan:navigation:' . $nav_token . '}}"} /--><!-- wp:paragraph --><p>Route body</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$nav_index = array_search( 'products/route.html', array_column( $nav_plan['pages'], 'source_path' ), true );
$nav_plan['pages'][ $nav_index ]['canonical_block_markup'] = $nav_markup;
$nav_plan['pages'][ $nav_index ]['content_hash'] = hash( 'sha256', $nav_markup );
$nav_candidate = $nav_plan['pages'][ $nav_index ]['whole_page_candidates'][0];
$nav_plan['menus'] = array( array(
	'kind' => 'menu', 'target_slug' => 'route-menu', 'source_relation' => 'navigation', 'order' => 0, 'items' => 1,
	'token' => $nav_token, 'source_path' => 'index.html', 'title' => 'Route menu',
	'block_markup' => '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->',
	'reconciliation_identity' => str_repeat( 'cd', 32 ),
) );
$nav_plan['reference_semantics']['navigation_entities'] = 'explicit_refs/v1';
$nav_bootstrap = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::functionsPhp( $nav_plan['assets'], array(), $nav_plan['template_parts'], $nav_plan['reference_tokens'], $nav_plan['templates'], $nav_plan['pages'], $nav_plan['menus'], 'wordpress' === ( $nav_plan['theme']['runtime_emoji'] ?? null ) );
foreach ( $nav_plan['writes'] as &$nav_write ) {
	if ( 'functions.php' === $nav_write['target_path'] ) {
		$nav_write['payload']['data'] = $nav_bootstrap;
		$nav_write['payload_hash'] = hash( 'sha256', $nav_bootstrap );
		if ( isset( $nav_write['canonical_payload'] ) ) {
			$nav_write['canonical_payload'] = $nav_bootstrap;
		}
	}
}
unset( $nav_write );
$nav_plan['plan_identity'] = WordPressSitePlan::planIdentity( $nav_plan );
$nav_product = wp_insert_post( array( 'post_type' => 'product', 'post_name' => 'navigation-route', 'post_status' => 'publish', 'post_content' => 'Product description' ), true );
$nav_result = array_diff_key( $nav_candidate, array( 'schema' => true ) ) + array(
	'schema' => Static_Site_Importer_Whole_Page_Handoff::SCHEMA,
	'status' => 'committed', 'destination_post_id' => $nav_product,
	'post_type' => 'product', 'document_destination' => 'template',
);
$register_document_blocks( $block_runtime->parseBlocks( $nav_markup ) );
$nav_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $nav_plan, array( 'slug' => 'navigation-route', 'whole_page_provider_results' => array( $nav_result ) ) );
$assert( 'completed' === $nav_receipt['status'], 'Navigation route materializes: ' . wp_json_encode( $nav_receipt['errors'] ?? array() ) );
$nav_post = Static_Site_Importer_Site_Plan_Persistence::reconciled_post( str_repeat( 'cd', 32 ), 'wp_navigation' );
$nav_id = (int) $nav_post->ID;
$nav_template = $GLOBALS['ssi_plan_root'] . '/navigation-route/templates/single-product-navigation-route.html';
$assert( str_contains( (string) file_get_contents( $nav_template ), '"ref":' . $nav_id ) && ! str_contains( (string) file_get_contents( $nav_template ), '{{wordpress-site-plan:' ), 'Inlined route header uses the persisted numeric navigation ref.' );
$invalid_write = Static_Site_Importer_Site_Plan_Persistence::write_file( $GLOBALS['ssi_plan_root'] . '/navigation-route', array( 'target_path' => 'templates/page-unresolvable.html', 'payload' => array( 'encoding' => 'utf8', 'data' => '{{wordpress-site-plan:unknown:missing}}' ) ) );
$assert( is_wp_error( $invalid_write ) && str_contains( $invalid_write->get_error_message(), 'templates/page-unresolvable.html' ), 'An unresolvable token fails loudly and names the template.' );
$GLOBALS['ssi_plan_posts'][ $nav_product ]['post_content'] = '{{wordpress-site-plan:unknown:missing}}';
$invalid_post = Static_Site_Importer_Site_Plan_Persistence::validate_output_references( array( 'applied' => array( 'posts' => array( array( 'id' => $nav_product ) ) ) ) );
$assert( is_wp_error( $invalid_post ) && str_contains( $invalid_post->get_error_message(), 'post:' . $nav_product ), 'The final invariant names a post containing an unresolved token.' );

// Runtime coverage comes from bootstrap inputs, not from scanning generated PHP.
$runtime_token = '{{wordpress-site-plan:asset:asset-covered}}';
$runtime_plan = array(
	'templates' => array( array( 'canonical_block_markup' => '<img src="' . $runtime_token . '">' ) ),
	'reference_tokens' => array( array( 'token' => 'asset-covered', 'target_path' => 'assets/logo.svg' ), array( 'token' => 'asset-stylesheet-only', 'target_path' => 'assets/hero.png' ) ),
);
$runtime_covered = Static_Site_Importer_Template_Writer::template_asset_tokens( $runtime_plan );
$assert( array( $runtime_token => true ) === $runtime_covered, 'The runtime map covers only tokens the documents reference.' );
foreach ( array(
	'covered-asset' => array( $runtime_token, false, false ),
	'navigation' => array( $runtime_token . '{{wordpress-site-plan:navigation:missing}}', false, true ),
	'uncovered-asset' => array( $runtime_token . '{{wordpress-site-plan:asset:missing}}', false, true ),
	'post-asset' => array( $runtime_token, true, true ),
	'post-navigation' => array( '{{wordpress-site-plan:navigation:missing}}', true, true ),
	'post-entity' => array( '{{wordpress-site-plan:entity:missing}}', true, true ),
) as $runtime_case => [ $runtime_content, $runtime_post, $runtime_fails ] ) {
	$runtime_target = 'templates/runtime-' . $runtime_case . '.html';
	// No plan is needed after coverage is computed: final validation must reuse it.
	$runtime_state = array( 'runtime_asset_tokens' => $runtime_covered, 'theme_dir' => $GLOBALS['ssi_plan_root'] . '/navigation-route' );
	if ( $runtime_post ) {
		$GLOBALS['ssi_plan_posts'][ $nav_product ]['post_content'] = $runtime_content;
		$runtime_target = 'post:' . $nav_product;
		$runtime_state['applied']['posts'] = array( array( 'id' => $nav_product ) );
	} else {
		$runtime_write = array( 'source_path' => $runtime_target, 'target_path' => $runtime_target, 'payload_hash' => hash( 'sha256', $runtime_content ), 'payload' => array( 'encoding' => 'utf8', 'data' => $runtime_content ) );
		$runtime_result = Static_Site_Importer_Site_Plan_Persistence::write_file( $runtime_state['theme_dir'], $runtime_write, null, null, $runtime_covered );
		$assert( $runtime_fails === is_wp_error( $runtime_result ), 'Theme write validates runtime coverage: ' . $runtime_case );
		// Also exercise hash-identical reconciliation and late mutations independently.
		file_put_contents( $runtime_state['theme_dir'] . '/' . $runtime_target, $runtime_content );
		$runtime_reconciled = Static_Site_Importer_Site_Plan_Persistence::write_file( $runtime_state['theme_dir'], $runtime_write, null, null, $runtime_covered );
		$assert( $runtime_fails === is_wp_error( $runtime_reconciled ), 'Reconciled theme write validates runtime coverage: ' . $runtime_case );
		$runtime_state['applied']['files'] = array( array( 'target_path' => $runtime_target ) );
	}
	$runtime_error = Static_Site_Importer_Site_Plan_Persistence::validate_output_references( $runtime_state );
	$assert( $runtime_fails === is_wp_error( $runtime_error ), 'Final output invariant validates runtime coverage: ' . $runtime_case );
	if ( $runtime_fails ) {
		$offending_token = $runtime_post ? $runtime_content : substr( $runtime_content, strlen( $runtime_token ) );
		$runtime_data = $runtime_error->get_error_data();
		$runtime_state_failed = Static_Site_Importer_Site_Plan_Receipt::with_error_diagnostics( $runtime_state, $runtime_error );
		$assert( $runtime_target === $runtime_data['target'] && $offending_token === $runtime_data['token'] && str_contains( Static_Site_Importer_Public_Error_Projection::project_public_error_message( 'materialization_reference_unresolved', Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( array_slice( $runtime_state_failed['diagnostics'], -1 ) ) ), $offending_token ) && str_contains( $runtime_error->get_error_message(), $runtime_target ) && str_contains( $runtime_error->get_error_message(), $offending_token ), 'Failure identifies target and first offending token: ' . $runtime_case );
	}
}
$runtime_plan['templates'] = array();
$assert( array() === Static_Site_Importer_Template_Writer::template_asset_tokens( $runtime_plan ), 'Reference rows alone do not activate the runtime map.' );
$runtime_plan['template_parts'] = array( array( 'canonical_block_markup' => $runtime_token ) );
$assert( $runtime_covered === Static_Site_Importer_Template_Writer::template_asset_tokens( $runtime_plan ), 'Template parts activate the same runtime map.' );

// #3119: functions.php resolves asset tokens referenced only by quality fallback readable blocks.
$fallback_token = '{{wordpress-site-plan:asset:asset-fallback-only}}';
$fallback_plan = array(
	'templates' => array( array( 'canonical_block_markup' => '<!-- wp:paragraph --><p>No assets</p><!-- /wp:paragraph -->' ) ),
	'reference_tokens' => array( array( 'token' => 'asset-fallback-only', 'target_path' => 'assets/fallback.png' ) ),
	'quality' => array( 'fallbacks' => array( array( 'readable_blocks' => array( array( 'blockName' => 'core/image', 'attrs' => array( 'url' => $fallback_token ), 'innerHTML' => '<img src="' . $fallback_token . '">' ) ) ) ) ),
);
$fallback_covered = Static_Site_Importer_Template_Writer::template_asset_tokens( $fallback_plan );
$assert( array( $fallback_token => true ) === $fallback_covered, 'Fallback readable blocks activate the runtime map.' );
$fallback_content = "<?php\n\$ssi_assets = array( '" . $fallback_token . "' => 'assets/fallback.png' );\n";
$fallback_write = Static_Site_Importer_Site_Plan_Persistence::write_file( $GLOBALS['ssi_plan_root'] . '/navigation-route', array( 'source_path' => 'functions.php', 'target_path' => 'functions.php', 'payload_hash' => hash( 'sha256', $fallback_content ), 'payload' => array( 'encoding' => 'utf8', 'data' => $fallback_content ) ), null, null, $fallback_covered );
$assert( ! is_wp_error( $fallback_write ), 'functions.php carrying a fallback-only asset resolver materializes: ' . ( is_wp_error( $fallback_write ) ? $fallback_write->get_error_code() : '' ) );

echo "Site plan materializer templates smoke passed.\n";
