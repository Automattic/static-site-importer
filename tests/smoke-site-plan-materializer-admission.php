<?php
/**
 * Plan admission, canonical payloads and receipts.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require_once __DIR__ . '/fixtures/core-html-api.php';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

[ $artifact, $result, $plan ] = $compile_basic_plan();

$theme_generator_source      = file_get_contents( dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-generator.php' );
$prepared_application_source = file_get_contents( dirname( __DIR__ ) . '/includes/class-static-site-importer-prepared-plan-application.php' );
$assert( false === strpos( (string) $theme_generator_source, 'function import_compiled_website_artifact' ), 'canonical import has no legacy compiled-artifact execution path' );
$assert( false === strpos( (string) $prepared_application_source, 'Static_Site_Importer_Theme_Generator' ), 'prepared application has no theme generator dependency' );

$assert( 'blocks-engine/wordpress-site-plan/v3' === $plan['schema'], 'compiler emits the released v3 site plan' );
$assert( isset( $result['source_reports']['wordpress_site_plan']['reporting'] ), 'compiler exposes the plan in source reports' );

$editability_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'producer-editability-plan' ) );
$assert( 'completed' === $editability_receipt['status'] && 'passed' === ( $editability_receipt['editability_report']['status'] ?? '' ) && 'blocks-engine/php-transformer/editability-policy/v1' === ( $editability_receipt['editability_report']['policy_schema'] ?? '' ), 'a passed producer editability policy is honoured as the single decision' );

$finding_policy_plan = $plan;
$finding_policy_plan['quality']['editability_policy']['findings']       = array(
	array(
		'metric'      => 'empty_wrapper_count',
		'actual'      => 12,
		'maximum'     => 10,
		'source_path' => 'about.html',
		'message'     => 'empty_wrapper_count is 12; meaningful editability allows at most 10.',
	),
);
$finding_policy_plan['quality']['editability_policy']['finding_totals'] = array(
	'observed'  => 1,
	'reported'  => 1,
	'omitted'   => 0,
	'truncated' => false,
);
$finding_policy_plan['plan_identity']                                   = WordPressSitePlan::planIdentity( $finding_policy_plan );
$finding_policy_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $finding_policy_plan, array( 'slug' => 'producer-editability-findings' ) );
$assert( 'completed' === $finding_policy_receipt['status'] && 'passed' === ( $finding_policy_receipt['editability_report']['status'] ?? '' ) && 1 === ( $finding_policy_receipt['editability_report']['finding_count'] ?? 0 ) && 'about.html' === ( $finding_policy_receipt['editability_report']['findings'][0]['source_path'] ?? '' ), 'per-page producer editability findings are carried, not re-gated' );

$forged_identity_plan                          = $plan;
$forged_identity_plan['plan_identity']['hash'] = str_repeat( '0', 64 );
$insert_calls_before_forged_identity           = $GLOBALS['ssi_plan_insert_calls'];
$forged_identity_receipt                       = Static_Site_Importer_Site_Plan_Persistence::materialize( $forged_identity_plan, array( 'slug' => 'forged-plan-identity' ) );
$assert( 'rejected' === $forged_identity_receipt['status'] && 'WordPress site plan identity is stale.' === ( $forged_identity_receipt['errors'][0]['code'] ?? '' ) && $insert_calls_before_forged_identity === $GLOBALS['ssi_plan_insert_calls'], 'forged canonical plan identities reject before materialization' );

$failed_policy_plan                      = $plan;
$failed_policy_plan['quality']['status'] = 'failed';
$failed_policy_plan['quality']['pass']   = false;
$failed_policy_plan['quality']['editability_policy']['schema']      = 'blocks-engine/php-transformer/editability-policy/v1';
$failed_policy_plan['quality']['editability_policy']['enforcement'] = 'required';
$failed_policy_plan['quality']['editability_policy']['status']      = 'failed';
$failed_policy_plan['quality']['editability_policy']['failures']    = array( array( 'metric' => 'max_nesting_depth', 'actual' => 21, 'maximum' => 20, 'source_path' => 'about.html' ) );
$failed_policy_plan['plan_identity']                                = WordPressSitePlan::planIdentity( $failed_policy_plan );
$insert_calls_before_failed_policy                                  = $GLOBALS['ssi_plan_insert_calls'];
$failed_policy_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $failed_policy_plan, array( 'slug' => 'failed-editability-policy' ) );
$assert( 'rejected' === $failed_policy_receipt['status'] && $insert_calls_before_failed_policy === $GLOBALS['ssi_plan_insert_calls'] && empty( $failed_policy_receipt['wordpress'] ) && empty( $failed_policy_receipt['generated_files'] ) && 'failed' === ( $failed_policy_receipt['editability_report']['status'] ?? '' ) && 'editability_policy_failed' === ( $failed_policy_receipt['editability_report']['diagnostic']['reason_code'] ?? '' ) && 'about.html' === ( $failed_policy_receipt['editability_report']['diagnostic']['threshold_failures'][0]['source_path'] ?? '' ), 'failed required producer thresholds reject before materialization while retaining actionable evidence' );
$failed_policy_diagnostic = $failed_policy_receipt['editability_report']['diagnostic'] ?? array();
$assert( 'editability_policy_failed' === ( $failed_policy_diagnostic['code'] ?? '' ) && 'error' === ( $failed_policy_diagnostic['severity'] ?? '' ) && 'about.html' === ( $failed_policy_diagnostic['source_path'] ?? '' ) && 1 === ( $failed_policy_diagnostic['threshold_failure_count'] ?? 0 ), 'the admission diagnostic is a failing diagnostic the public projection can read, not a bare reason code' );
$assert( 'Materialization failed the editability policy: max_nesting_depth is 21 (max 20) in about.html.' === Static_Site_Importer_Public_Error_Projection::project_public_error_message( 'static_site_importer_quality_gate_failed', Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( $failed_policy_receipt['diagnostics'] ?? array() ) ), 'the rejection the user is shown states the gate and its measurement' );

// Gutenberg gaps are SSI receipt/report extensions and must never alter the
// compiler-owned plan, whose schema and hash are producer contracts.
$canonical_plan = $plan;
$project_gaps   = new ReflectionMethod( Static_Site_Importer_Receipt_Projection::class, 'project_gutenberg_gaps' );
$gaps           = $project_gaps->invoke(
	null,
	array(
		array(
			'id'          => 'gap-plan-contract',
			'block_name'  => 'example/gap',
			'references'  => array( 'file:./view.js' ),
			'source_path' => 'index.html',
		),
	),
	'installed_activated'
);
$assert( $canonical_plan === $plan && ! isset( $plan['gutenberg_gaps'] ), 'gutenberg-gap-projection-does-not-mutate-canonical-plan' );
$gap_contract    = Static_Site_Importer_Diagnostic_Contract::build(
	array(
		'success'       => true,
		'status'        => 'completed',
		'import_report' => array(
			'blocks_engine' => array(
				'wordpress_site_plan' => $plan,
				'gutenberg_gaps'      => $gaps,
			),
		),
	)
);
$gap_diagnostics = array_values( array_filter( $gap_contract['diagnostics'] ?? array(), static fn( array $diagnostic ): bool => 'gap-plan-contract' === ( $diagnostic['id'] ?? '' ) ) );
$assert( 'installed_activated' === ( $gap_diagnostics[0]['materialization_status'] ?? '' ) && array( 'file:./view.js' ) === ( $gap_diagnostics[0]['references'] ?? array() ), 'gutenberg-gap-diagnostics-retain-materialization-status-and-references' );

$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'site-plan' ) );
$assert( 'completed' === $receipt['status'], 'valid plan completes' );
$assert( 'static-site-importer/materialization-receipt/v2' === $receipt['schema'] && $plan['plan_identity'] === ( $receipt['plan_identity'] ?? null ), 'receipt binds the producer plan identity.' );
$assert( array() === array_diff( array_column( $plan['writes'], 'target_path' ), array_column( $receipt['generated_files'], 'target_path' ) ), 'all canonical writes are materialized alongside generated support assets' );
$assert( file_exists( $GLOBALS['ssi_plan_root'] . '/site-plan/templates/index.html' ), 'templates are materialized' );
$assert( str_contains( file_get_contents( $GLOBALS['ssi_plan_root'] . '/site-plan/assets/assets/site.css' ), 'url(logo.svg)' ), 'root-relative stylesheet references resolve relative to their declared theme asset' );
$assert( 'posts' === $GLOBALS['ssi_plan_options']['show_on_front'], 'plan-only materialization does not change reading settings by default' );
$assert( $receipt['plan']['pages'][0]['document_metadata']['links'][0]['resolved_url'] === 'https://example.test/wp-content/themes/site-plan/assets/assets/site.css', 'resolved metadata retains the declared stylesheet destination' );
$assert( array() === $receipt['completed']['runtime_declarations']['asset_publications'], 'plans without publication declarations retain an explicit empty receipt collection' );
$producer_page_markup = (string) ( $receipt['plan']['pages'][0]['resolved_block_markup'] ?? '' );
$page_source          = (string) ( $receipt['plan']['pages'][0]['source_path'] ?? '' );
$page_id              = (int) ( $receipt['completed']['pages'][ $page_source ] ?? 0 );
$persisted_page       = stripslashes( (string) ( $GLOBALS['ssi_plan_posts'][ $page_id ]['post_content'] ?? '' ) );
$assert( $producer_page_markup === $persisted_page, 'materializer-persists-producer-block-markup-without-html-recompilation' );
$imported_author = (int) ( $GLOBALS['ssi_plan_posts'][ $page_id ]['post_author'] ?? 0 );
$assert( $imported_author > 0 && false !== get_userdata( $imported_author ), 'imported page carries a resolvable author rather than 0' );

$short_write_target  = (string) ( $plan['writes'][0]['target_path'] ?? '' );
$short_write_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'                           => 'short-write-plan',
		'inject_materialization_failure' => 'theme_write_short',
	)
);
$short_write_path    = $GLOBALS['ssi_plan_root'] . '/short-write-plan/' . $short_write_target;
$assert( 'partial' === $short_write_receipt['status'] && 'theme_write_failed' === ( $short_write_receipt['errors'][0]['code'] ?? '' ) && array() === ( $short_write_receipt['completed']['files'] ?? null ) && array() === ( $short_write_receipt['wordpress'] ?? null ) && ! is_file( $short_write_path ) && empty( glob( dirname( $short_write_path ) . '/.ssi-plan-*' ) ), 'short canonical writes cannot publish a truncated destination and return a rolled-back error receipt' );
$write_payload_bytes = new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'write_payload_bytes' );
$referenced_write    = array(
	'payload'           => array(
		'encoding' => 'base64',
		'data'     => '',
	),
	'payload_reference' => array(
		'schema' => 'blocks-engine/payload-reference/v1',
		'id'     => 'binary-1',
		'bytes'  => 12,
		'sha256' => hash( 'sha256', 'binary-bytes' ),
	),
);
$reference_reads     = 0;

$reference_reader   = new class( $reference_reads ) {
	private $reads;
	public function __construct( int &$reads ) {
		$this->reads =& $reads; }
	public function read( array $reference ): string {
		++$this->reads;
		return 'binary-bytes'; }
};
$reference_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
	$plan,
	array(
		'slug'                                 => 'reference-ephemeral',
		'_static_site_importer_payload_reader' => $reference_reader,
	)
);
$assert( 'prepared' === ( $reference_prepared['status'] ?? '' ) && 0 === $reference_reads && ! isset( $reference_prepared['args']['_static_site_importer_payload_reader'] ) && isset( $reference_prepared['payload_reader'] ), 'prepared materialization retains payload readers ephemerally without dereferencing or serializing them in args' );
$reference_bytes = $write_payload_bytes->invoke( null, $referenced_write, $reference_reader );
$assert( 'binary-bytes' === $reference_bytes && 1 === $reference_reads, 'referenced binary writes resolve exactly once at their write boundary' );
$reference_write_file = new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'write_file' );
$reference_root       = $GLOBALS['ssi_plan_root'] . '/reference-ephemeral';
mkdir( $reference_root, 0777, true );
file_put_contents( $reference_root . '/existing.bin', 'binary-bytes' );
$referenced_write['target_path'] = 'existing.bin';
$referenced_write['source_path'] = 'existing.bin';
$reference_reconciled            = $reference_write_file->invoke( null, $reference_root, $referenced_write, $reference_reader );
$assert( ! is_wp_error( $reference_reconciled ) && 1 === $reference_reads, 'byte-identical referenced files reconcile from their declared hash without reading workspace bytes' );
$missing_reader = $write_payload_bytes->invoke( null, $referenced_write, null );
$assert( is_wp_error( $missing_reader ) && 'static_site_importer_payload_reader_missing' === $missing_reader->get_error_code(), 'referenced writes fail deterministically when no ephemeral reader is available' );
$mismatched_reference                                = $referenced_write;
$mismatched_reference['payload_reference']['sha256'] = str_repeat( '0', 64 );
$mismatch = $write_payload_bytes->invoke( null, $mismatched_reference, $reference_reader );
$assert( is_wp_error( $mismatch ) && 'static_site_importer_payload_reference_hash_mismatch' === $mismatch->get_error_code(), 'referenced writes reject hash mismatches before filesystem mutation' );

// Blocks Engine candidates retain the canonical inline payload and add an
// opaque reference for materialization. The reference remains authoritative.
$reference_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<main><h1>Reference</h1></main>',
			'asset.bin'  => 'canonical-reference-bytes',
		),
	)
)->toArray();
$reference_plan   = $reference_result['source_reports']['wordpress_site_plan'];
foreach ( $reference_plan['writes'] as &$write ) {
	if ( 'asset.bin' === $write['source_path'] ) {
		$write['payload_reference'] = array(
			'schema' => 'blocks-engine/payload-reference/v1',
			'id'     => 'canonical-reference',
			'bytes'  => strlen( 'canonical-reference-bytes' ),
			'sha256' => hash( 'sha256', 'canonical-reference-bytes' ),
		);
	}
}
unset( $write );
$reference_plan['plan_identity']    = WordPressSitePlan::planIdentity( $reference_plan );
$reference_target                   = 'assets/asset.bin';
$posts_before_reference_admission   = $GLOBALS['ssi_plan_posts'];
$inserts_before_reference_admission = $GLOBALS['ssi_plan_insert_calls'];
$throwing_reads                     = 0;
$throwing_reader                    = new class( $throwing_reads ) {
	private $reads;
	public function __construct( int &$reads ) {
		$this->reads =& $reads; }
	public function read( array $reference ): string {
		++$this->reads;
		throw new RuntimeException( 'workspace unavailable' ); }
};
$throwing_reference_receipt         = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$reference_plan,
	array(
		'slug'                                 => 'reference-admission-throwing',
		'_static_site_importer_payload_reader' => $throwing_reader,
	)
);
$assert( 'rejected' === $throwing_reference_receipt['status'] && 'static_site_importer_payload_reference_unavailable' === ( $throwing_reference_receipt['diagnostics'][0]['reason_code'] ?? '' ) && 1 === $throwing_reads && $posts_before_reference_admission === $GLOBALS['ssi_plan_posts'] && $inserts_before_reference_admission === $GLOBALS['ssi_plan_insert_calls'] && ! file_exists( $GLOBALS['ssi_plan_root'] . '/reference-admission-throwing' ), 'throwing canonical reference readers are admitted once before page or filesystem mutation' );
$assert( false === strpos( (string) $theme_generator_source, 'function materialize_compiled_website_artifact' ), 'theme generator has no parallel compiled-artifact materialization state machine' );
$mismatched_reader            = new class() {
	public function read( array $reference ): string {
		return 'corrupt-reference-bytes'; }
};
$mismatched_reference_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$reference_plan,
	array(
		'slug'                                 => 'reference-admission-mismatched',
		'_static_site_importer_payload_reader' => $mismatched_reader,
	)
);
$assert( 'rejected' === $mismatched_reference_receipt['status'] && 'static_site_importer_payload_reference_hash_mismatch' === ( $mismatched_reference_receipt['diagnostics'][0]['reason_code'] ?? '' ) && $posts_before_reference_admission === $GLOBALS['ssi_plan_posts'] && $inserts_before_reference_admission === $GLOBALS['ssi_plan_insert_calls'] && ! file_exists( $GLOBALS['ssi_plan_root'] . '/reference-admission-mismatched' ), 'mismatched canonical reference readers reject before page or filesystem mutation' );
$valid_reader            = new class() {
	public function read( array $reference ): string {
		return 'canonical-reference-bytes'; }
};
$valid_reference_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$reference_plan,
	array(
		'slug'                                 => 'reference-admission-valid',
		'_static_site_importer_payload_reader' => $valid_reader,
	)
);
$assert( 'completed' === $valid_reference_receipt['status'] && $inserts_before_reference_admission < $GLOBALS['ssi_plan_insert_calls'] && file_exists( $GLOBALS['ssi_plan_root'] . '/reference-admission-valid/' . $reference_target ) && 'canonical-reference-bytes' === file_get_contents( $GLOBALS['ssi_plan_root'] . '/reference-admission-valid/' . $reference_target ), 'valid canonical reference readers pass admission and materialize the declared write: ' . wp_json_encode( array( 'status' => $valid_reference_receipt['status'] ?? null, 'errors' => $valid_reference_receipt['errors'] ?? array(), 'diagnostics' => $valid_reference_receipt['diagnostics'] ?? array() ) ) );
$prepared_for_admission = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization(
	$reference_plan,
	array(
		'slug'                                 => 'reference-admission-prepared',
		'_static_site_importer_payload_reader' => $valid_reader,
	)
);
$admitted_prepared      = Static_Site_Importer_Site_Plan_Preparation::admit_prepared( $prepared_for_admission );
$assert( 'prepared' === ( $prepared_for_admission['status'] ?? '' ) && ! empty( $prepared_for_admission['payload_references_admitted'] ) && $prepared_for_admission === $admitted_prepared && ! str_contains( (string) wp_json_encode( $prepared_for_admission['plan'] ), 'payload_references_admitted' ) && ! str_contains( (string) wp_json_encode( Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared_for_admission ) ), 'payload_references_admitted' ), 'materializer lifecycle preparation admits referenced payloads once, before lifecycle work, without adding transient state to plans or receipts' );

$project_materialization_result = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'project_materialization_result' );

[ $classic_plan, $classic_projection ] = $compile_classic_projection();
$assert( ! is_wp_error( $classic_projection ), 'normalized artifact produces a render-neutral SSI classic projection without block reverse conversion' );
$classic_binding_preflight_inserts   = $GLOBALS['ssi_plan_insert_calls'];
$classic_binding_preflight_callbacks = 0;
$classic_binding_preflight           = Static_Site_Importer_Prepared_Plan_Application::materialize(
	array(
		'args' => array(
			'theme_materialization'    => 'classic',
			'classic_theme_projection' => $classic_projection,
		),
		'resolved' => $classic_plan,
	),
	array(
		'entities' => array(
			'first' => array( 'adapter' => array( 'classic_binding_callback' => static fn(): string => '', 'materializer' => static function () use ( &$classic_binding_preflight_callbacks ): array { ++$classic_binding_preflight_callbacks; return array(); } ), 'manifest' => array( 'products' => array( array( 'source_path' => 'index.html', 'selector' => 'h1' ) ) ) ),
			'second' => array( 'adapter' => array( 'classic_binding_callback' => static fn(): string => '', 'materializer' => static function () use ( &$classic_binding_preflight_callbacks ): array { ++$classic_binding_preflight_callbacks; return array(); } ), 'manifest' => array( 'products' => array( array( 'source_path' => 'index.html', 'selector' => 'h2.missing' ) ) ) ),
		),
	),
	null,
	array(),
	array()
);
$assert( is_wp_error( $classic_binding_preflight ) && 'static_site_importer_classic_html_binding_cardinality_mismatch' === $classic_binding_preflight->get_error_code() && 0 === $classic_binding_preflight_callbacks && $classic_binding_preflight_inserts === $GLOBALS['ssi_plan_insert_calls'], 'invalid classic bindings reject before companion, dependency, provider, or WordPress mutation' );
$woo_late_failure_lifecycle = array(
	'dependencies' => array(),
	'entities'     => array(
		'woo' => array(
			'adapter'  => array(
				'provider'                 => 'woocommerce',
				'id'                       => 'woo_product_fixture',
				'materializer'             => array( 'Static_Site_Importer_Woo_Product_Seeder', 'seed' ),
				'rollback_callback'        => array( 'Static_Site_Importer_Woo_Product_Seeder', 'rollback' ),
				'classic_binding_callback' => array( 'Static_Site_Importer_Woo_Product_Seeder', 'binding_classic_render' ),
			),
			'manifest' => array(
				'products' => array(
					array(
						'slug'        => 'residual-woo-product',
						'name'        => 'Residual Woo Product',
						'categories'  => array( 'Residual Woo Category' ),
						'source_path' => 'index.html',
						'selector'    => 'h1',
					),
				),
			),
		),
	),
);
foreach ( array(
	'block'   => array(
		'plan' => $plan,
		'args' => array(),
	),
	'classic' => array(
		'plan' => $classic_plan,
		'args' => array(
			'theme_materialization'    => 'classic',
			'classic_theme_projection' => $classic_projection,
		),
	),
) as $strategy => $fixture ) {
	$GLOBALS['ssi_plan_woo_cleanup_failures'] = true;
	$late_args                                = array_merge(
			array(
				'slug'                           => 'woo-late-' . $strategy,
				'font_materialization'           => array(),
				'inject_materialization_failure' => 'report_persistence',
			),
			$fixture['args']
		);
	$late_prepared                            = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization(
		$fixture['plan'],
		$late_args
	);
	$late_failure                             = Static_Site_Importer_Prepared_Plan_Application::materialize(
		$late_prepared,
		$woo_late_failure_lifecycle,
		null,
		array(),
		array()
	);
	$assert(
		'static-site-importer/entity-rollback/v1' === ( $late_failure['receipt']['rollback_contract'] ?? '' )
		&& 'woo_product_fixture' === ( $late_failure['receipt']['completed']['runtime_declarations']['entities']['woo']['adapter_id'] ?? '' ),
		'the materialization receipt records one core rollback contract and identifies the entity adapter'
	);
	$late_failure                             = $project_materialization_result->invoke( null, $late_failure, $late_prepared['args'] );
	$late_receipt                             = is_wp_error( $late_failure ) ? $late_failure->get_error_data() : array();
	$rollback                                 = $late_receipt['entity_compensation']['entities'][0] ?? array();
	$diagnostics                              = $late_receipt['diagnostics'] ?? array();
	$assert(
		is_wp_error( $late_failure )
		&& 'partial' === ( $late_receipt['status'] ?? '' )
		&& 'report_persistence' === ( $late_receipt['failure_context']['stage'] ?? '' )
		&& 'partial' === ( $late_receipt['entity_compensation']['status'] ?? '' )
		&& 'woo' === ( $rollback['entity_id'] ?? '' )
		&& 'woocommerce' === ( $rollback['adapter'] ?? '' )
		&& 'woo_product_fixture' === ( $rollback['adapter_id'] ?? '' )
		&& 'partial' === ( $rollback['status'] ?? '' )
		&& ! empty( $rollback['rollback']['product_cleanup_failures'] ?? array() )
		&& array( 9001 ) === ( $rollback['rollback']['term_cleanup_failures'] ?? array() )
		&& ! empty( $rollback['residual_state']['products'] ?? array() )
		&& array( 9001 ) === ( $rollback['residual_state']['terms'] ?? array() )
		&& array() !== array_filter( $diagnostics, static fn( array $diagnostic ): bool => 'static_site_importer_projection_write_failed' === ( $diagnostic['reason_code'] ?? '' ) && 'report_persistence' === ( $diagnostic['stage'] ?? '' ) )
		&& array() !== array_filter( $diagnostics, static fn( array $diagnostic ): bool => 'entity_compensation_partial' === ( $diagnostic['reason_code'] ?? '' ) && 'woo' === ( $diagnostic['entity_id'] ?? '' ) && 'woocommerce' === ( $diagnostic['adapter'] ?? '' ) )
		&& array() !== array_filter( Static_Site_Importer_Public_Error_Projection::project_public_diagnostics( $diagnostics ), static fn( array $diagnostic ): bool => 'entity_compensation_partial' === ( $diagnostic['reason_code'] ?? '' ) && 'woo_product_fixture' === ( $diagnostic['adapter_id'] ?? '' ) ),
		$strategy . ' late report persistence failure returns original stage and bounded Woo product/category residual compensation evidence'
	);
	$GLOBALS['ssi_plan_woo_cleanup_failures'] = false;
	foreach ( $GLOBALS['ssi_plan_posts'] as $id => $post ) {
		if ( 'product' === ( $post['post_type'] ?? '' ) ) {
			unset( $GLOBALS['ssi_plan_posts'][ $id ] ); }
	}
}
$compensated_failure_receipt = $late_receipt;

$unbound_provenance = $receipt['completed']['block_provenance'] ?? array();
$assert( count( $plan['pages'] ) === count( $unbound_provenance ) && count( $plan['pages'] ) === ( $receipt['completed']['block_provenance_count'] ?? 0 ), 'ordinary resolved pages receive receipt provenance without runtime bindings' );
$assert( 'blocks-engine/wordpress-site-plan-resolver' === ( $unbound_provenance[0]['stages'][0]['stage'] ?? '' ) && hash( 'sha256', $receipt['plan']['pages'][0]['resolved_block_markup'] ) === ( $unbound_provenance[0]['stages'][0]['output']['sha256'] ?? '' ), 'ordinary page provenance records the resolver output hash' );
$assert( false === ( $receipt['completed']['block_provenance_truncated'] ?? true ) && ! str_contains( (string) wp_json_encode( $unbound_provenance ), (string) $receipt['plan']['pages'][0]['resolved_block_markup'] ), 'provenance uses structural evidence without raw page markup' );

$conflict_root = $GLOBALS['ssi_plan_root'] . '/canonical-file-conflict';
ssi_plan_mark_theme_owned( 'canonical-file-conflict' );
file_put_contents( $conflict_root . '/theme.json', '{"conflict":true}' );
$canonical_conflict_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'canonical-file-conflict' ) );
$assert( 'rejected' === $canonical_conflict_receipt['status'] && 'file_conflict' === ( $canonical_conflict_receipt['diagnostics'][0]['reason_code'] ?? '' ) && '{"conflict":true}' === file_get_contents( $conflict_root . '/theme.json' ), 'unrelated canonical file conflicts remain rejected and unchanged' );

// Exercise the production result composition path with the partial compiler
// quality envelope that website-artifact imports supply.
$partial_quality_plan                = $receipt['plan'];
$partial_quality_plan['quality']     = array(
	'metrics' => array(
		'block_count'    => 1,
		'fallback_count' => 1,
	),
);
$partial_quality_plan['diagnostics'] = array(
	array(
		'type'     => 'unsupported_html_fallback',
		'severity' => 'warning',
	),
);
$partial_quality_receipt             = $receipt;
$partial_quality_receipt['plan']     = $partial_quality_plan;
$compose_partial_quality_result      = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'public_result_from_wordpress_site_plan_receipt' );
$partial_quality_warning_handler     = set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): never {
		throw new RuntimeException( sprintf( 'PHP warning/notice [%d] %s at %s:%d', $severity, $message, $file, $line ) );
	}
);
try {
	$partial_quality_result = $compose_partial_quality_result->invoke( null, $partial_quality_receipt, array( 'fail_on_quality' => true ) );
} finally {
	restore_error_handler();
}
$partial_quality          = $partial_quality_result['quality'] ?? array();
// The final count is whatever the materialized documents hold; derive it from
// the same receipt without the partial compiler envelope instead of pinning it.
$materialized_block_count = $compose_partial_quality_result->invoke( null, $receipt, array( 'fail_on_quality' => true ) )['quality']['block_count'] ?? null;
$partial_quality_counters = array(
	'fallback_count'                        => 1,
	'content_loss_count'                    => 0,
	'empty_conversion_count'                => 0,
	'core_html_block_count'                 => 0,
	'freeform_block_count'                  => 0,
	'invalid_block_count'                   => 0,
	'invalid_block_document_count'          => 0,
	'unsafe_svg_count'                      => 0,
	'svg_materialization_failure_count'     => 0,
	'svg_sprite_reference_failure_count'    => 0,
	'commerce_dependency_failures'          => 0,
	'companion_plugin_dependency_failures'  => 0,
	'interaction_candidate_count'           => 0,
	'runtime_dependency_parity_issue_count' => 0,
	'semantic_parity_failure_count'         => 0,
	'source_fallback_count'                 => 1,
);
$assert(
	$partial_quality_counters === array_intersect_key( $partial_quality, $partial_quality_counters ) && is_int( $materialized_block_count ) && 1 < $materialized_block_count && $materialized_block_count === ( $partial_quality['block_count'] ?? 0 ) && array(
		'block_count'    => 1,
		'fallback_count' => 1,
	) === ( $partial_quality['metrics'] ?? null ),
	'partial website-artifact result composition preserves supplied compiler metrics and reports final materialized block counts'
);
$assert( is_array( $partial_quality_result ) && false === ( $partial_quality['pass'] ?? true ) && false === ( $partial_quality['fail_import'] ?? true ) && in_array( 'unsupported_html_fallback', $partial_quality['failure_reasons'] ?? array(), true ), 'quality failures remain reported without replacing the materialization result with an error' );

$before_posts      = count( $GLOBALS['ssi_plan_posts'] );
$before_files      = count( glob( $GLOBALS['ssi_plan_root'] . '/reject/**/*' ) ?: array() );
$invalid           = $plan;
$invalid['schema'] = 'blocks-engine/wordpress-site-plan/v1';
$rejected          = Static_Site_Importer_Site_Plan_Persistence::materialize( $invalid, array( 'slug' => 'reject' ) );
$assert( 'rejected' === $rejected['status'], 'invalid plan is rejected' );
$assert( $before_posts === count( $GLOBALS['ssi_plan_posts'] ), 'invalid plan creates no posts' );
$assert( $before_files === count( glob( $GLOBALS['ssi_plan_root'] . '/reject/**/*' ) ?: array() ), 'invalid plan writes no files' );

$missing_identity = $plan;
unset( $missing_identity['plan_identity'] );
$missing_identity_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $missing_identity, array( 'slug' => 'missing-plan-identity' ) );
$assert( 'rejected' === $missing_identity_receipt['status'] && 'WordPress site plan plan_identity must be an array.' === ( $missing_identity_receipt['errors'][0]['code'] ?? '' ), 'the Blocks Engine resolver rejects a plan without a versioned producer identity before materialization' );

$tampered_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
	$plan,
	array(
		'slug'      => 'tampered-prepared',
		'overwrite' => true,
	)
);
$tampered_prepared['base_resolved']['pages'][0]['resolved_block_markup'] .= '<p>tampered</p>';
$tampered_result = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $tampered_prepared );
$assert( 'rejected' === $tampered_result['status'] && 'prepared_projection_changed' === ( $tampered_result['diagnostics'][0]['reason_code'] ?? '' ), 'changed immutable prepared projections are rejected before mutation' );

$destination_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
	$plan,
	array(
		'slug'      => 'changed-prepared-destination',
		'overwrite' => true,
	)
);
symlink( sys_get_temp_dir(), $GLOBALS['ssi_plan_root'] . '/changed-prepared-destination' );
$destination_changed = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $destination_prepared );
unlink( $GLOBALS['ssi_plan_root'] . '/changed-prepared-destination' );
$assert( 'rejected' === $destination_changed['status'] && 'unsafe_theme_destination' === ( $destination_changed['diagnostics'][0]['reason_code'] ?? '' ), 'mutable destination safety is rechecked immediately before writes' );

$unsafe = $GLOBALS['ssi_plan_root'] . '/unsafe';
ssi_plan_mark_theme_owned( 'unsafe' );
symlink( sys_get_temp_dir(), $unsafe . '/assets' );
$unsafe_result = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'      => 'unsafe',
		'overwrite' => true,
	)
);
$assert( 'rejected' === $unsafe_result['status'], 'unsafe destination is rejected' );
$assert( 'unsafe_destination_path' === $unsafe_result['diagnostics'][0]['reason_code'], 'unsafe destination is diagnosed' );

$external_dynamic_artifact                         = $artifact;
$external_dynamic_artifact['files']['index.html'] .= '<script src="https://cdn.example.test/runtime.js"></script>';
$external_dynamic_plan                             = ( new ArtifactCompiler() )->compile( $external_dynamic_artifact )->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid( $external_dynamic_plan );
$assert( 'not_proven' === $external_dynamic_plan['reference_semantics']['dynamic_client_assets']['status'], 'compiler marks external dynamic scripts as not proven' );

$dynamic_before_posts   = $GLOBALS['ssi_plan_posts'];
$dynamic_before_meta    = $GLOBALS['ssi_plan_meta'];
$dynamic_before_options = $GLOBALS['ssi_plan_options'];
$dynamic_prepared       = Static_Site_Importer_Site_Plan_Preparation::prepare( $external_dynamic_plan, array( 'slug' => 'external-dynamic-plan' ) );
$assert( 'rejected' === $dynamic_prepared['status'], 'external dynamic scripts reject during preparation' );
$assert( 'WordPress site plan cannot prove dynamic client asset references.' === $dynamic_prepared['receipt']['diagnostics'][0]['reason_code'], 'preparation preserves the canonical destination rejection reason' );
$assert( $dynamic_before_posts === $GLOBALS['ssi_plan_posts'] && $dynamic_before_meta === $GLOBALS['ssi_plan_meta'] && $dynamic_before_options === $GLOBALS['ssi_plan_options'], 'preparation rejects external dynamic scripts before page or option mutation' );
$assert( ! is_dir( $GLOBALS['ssi_plan_root'] . '/external-dynamic-plan' ), 'preparation rejects external dynamic scripts before file mutation' );

$dynamic_rejected = Static_Site_Importer_Site_Plan_Persistence::materialize( $external_dynamic_plan, array( 'slug' => 'external-dynamic-plan' ) );
$assert( 'rejected' === $dynamic_rejected['status'], 'external dynamic scripts reject during materialization' );
$assert( 'WordPress site plan cannot prove dynamic client asset references.' === $dynamic_rejected['diagnostics'][0]['reason_code'], 'materialization preserves the canonical destination rejection reason' );
$assert( $dynamic_before_posts === $GLOBALS['ssi_plan_posts'] && $dynamic_before_meta === $GLOBALS['ssi_plan_meta'] && $dynamic_before_options === $GLOBALS['ssi_plan_options'], 'materialization rejects external dynamic scripts before page or option mutation' );
$assert( ! is_dir( $GLOBALS['ssi_plan_root'] . '/external-dynamic-plan' ), 'materialization rejects external dynamic scripts before file mutation' );

$dynamic_allowed = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$external_dynamic_plan,
	array(
		'slug'                                 => 'allowed-external-dynamic-plan',
		'require_proven_dynamic_client_assets' => false,
	)
);
$assert( 'completed' === $dynamic_allowed['status'], 'explicit policy can preserve unproven dynamic client scripts' );

$dynamic_artifact                            = $artifact;
$dynamic_artifact['files']['index.html']    .= '<script src="assets/site.js"></script>';
$dynamic_artifact['files']['assets/site.js'] = 'window.sitePlan = true;';
$dynamic_plan                                = ( new ArtifactCompiler() )->compile( $dynamic_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$dynamic_completed                           = Static_Site_Importer_Site_Plan_Persistence::materialize( $dynamic_plan, array( 'slug' => 'dynamic-plan' ) );
$assert( 'completed' === $dynamic_completed['status'], 'declared static local scripts are proven and materialize' );

$many_files = array( 'index.html' => '<main><h1>Index</h1></main>' );
for ( $index = 1; $index <= 50; ++$index ) {
	$many_files[ 'page-' . $index . '.html' ] = '<main><h1>Page ' . $index . '</h1></main>';
}
$many_plan    = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => $many_files,
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$many_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $many_plan, array( 'slug' => 'many-pages-plan' ) );
$assert( 51 === ( $many_receipt['completed']['block_provenance_count'] ?? 0 ) && 50 === count( $many_receipt['completed']['block_provenance'] ?? array() ) && true === ( $many_receipt['completed']['block_provenance_truncated'] ?? false ), 'receipt enforces the provenance cap before downstream projection' );

$provider_receipt_diagnostics  = Static_Site_Importer_Diagnostic_Contract::build(
	array(
		'materialization_receipt' => array(
			'schema'        => 'static-site-importer/materialization-receipt/v2',
			'status'        => 'completed',
			'plan_identity' => array(
				'schema' => 'blocks-engine/wordpress-site-plan-identity/v1',
				'hash'   => str_repeat( 'a', 64 ),
			),
			'completed'     => array(
				'block_provenance_count' => 1,
				'block_provenance'       => array(
					array(
						'source'          => array(
							'schema'                  => 'static-site-importer/page-provenance/v1',
							'source_path'             => 'index.html',
							'reconciliation_identity' => 'page-index',
							'raw_source_html'         => '<main>provider source markup</main>',
							'unknown_source_key'      => 'provider payload',
						),
						'stages'          => array(
							array(
								'stage'         => 'blocks-engine/wordpress-site-plan-resolver',
								'output'        => array(
									'sha256'  => 'resolved-hash',
									'bytes'   => 18,
									'preview' => '<p>provider preview</p>',
								),
								'provider_html' => '<p>provider HTML</p>',
							),
							array(
								'stage'             => 'static-site-importer/runtime-entity-bindings',
								'input_sha256'      => 'resolved-hash',
								'output'            => array(
									'sha256'     => 'bound-hash',
									'bytes'      => 21,
									'count'      => 1,
									'raw_markup' => '<p>bound markup</p>',
								),
								'unknown_stage_key' => 'provider value',
							),
							array(
								'stage'  => 'provider-extra-stage',
								'output' => array( 'sha256' => 'must-not-survive' ),
							),
						),
						'unknown_row_key' => array( 'provider' => 'payload' ),
					),
				),
			),
		),
	)
);
$projected_provider_provenance = $provider_receipt_diagnostics['materialization_receipt']['block_provenance'] ?? array();
$projected_provider_json       = (string) wp_json_encode( $projected_provider_provenance );
$assert(
	array(
		array(
			'source' => array(
				'schema'                  => 'static-site-importer/page-provenance/v1',
				'source_path'             => 'index.html',
				'reconciliation_identity' => 'page-index',
			),
			'stages' => array(
				array(
					'stage'  => 'blocks-engine/wordpress-site-plan-resolver',
					'output' => array(
						'sha256' => 'resolved-hash',
						'bytes'  => 18,
					),
				),
				array(
					'stage'        => 'static-site-importer/runtime-entity-bindings',
					'input_sha256' => 'resolved-hash',
					'output'       => array(
						'sha256' => 'bound-hash',
						'bytes'  => 21,
						'count'  => 1,
					),
				),
			),
		),
	) === $projected_provider_provenance,
	'fixture diagnostics project only bounded provenance identity and stage metadata'
);
$assert( ! str_contains( $projected_provider_json, 'provider source markup' ) && ! str_contains( $projected_provider_json, 'provider HTML' ) && ! str_contains( $projected_provider_json, 'provider preview' ) && ! str_contains( $projected_provider_json, 'unknown_source_key' ) && ! str_contains( $projected_provider_json, 'unknown_row_key' ) && ! str_contains( $projected_provider_json, 'unknown_stage_key' ) && ! str_contains( $projected_provider_json, 'provider-extra-stage' ), 'fixture diagnostics reject provider markup, previews, nested payloads, and unknown provenance keys' );

$hash_plan                                   = array(
	'schema' => 'test/plan/v1',
	'escaped' => "quote:\" slash:/ backslash:\\ control:\n\t\x01",
	'unicode' => json_decode( '"\\u00e9 \\u6f22 \\ud83d\\ude80"' ),
	'large' => array_fill( 0, 256, str_repeat( 'plan-token/', 1024 ) ),
);
$GLOBALS['ssi_plan_count_aggregate_encodes'] = true;
$legacy_hash                                 = hash( 'sha256', (string) wp_json_encode( $hash_plan, JSON_UNESCAPED_SLASHES ) );
$GLOBALS['ssi_plan_json_array_calls']        = 0;
$plan_hash_method                            = new ReflectionMethod( Static_Site_Importer_Site_Plan_Preparation::class, 'hash' );
$streamed_hash                               = $plan_hash_method->invoke( null, $hash_plan );
$GLOBALS['ssi_plan_count_aggregate_encodes'] = false;
$assert( $legacy_hash === $streamed_hash && 0 === $GLOBALS['ssi_plan_json_array_calls'], 'streamed plan hashing preserves canonical JSON SHA-256 identity without materializing the full plan JSON' );

$normalize_receipt = static function ( mixed $value ) use ( &$normalize_receipt ): mixed {
	if ( is_string( $value ) ) {
		return str_replace( $GLOBALS['ssi_plan_root'], '[temporary-theme-root]', $value );
	}
	if ( is_float( $value ) && floor( $value ) === $value ) {
		return (int) $value;
	}
	if ( ! is_array( $value ) ) {
		return $value;
	}
	foreach ( array( 'receipt_instance_id', 'request_id', 'receipt_identity', 'transaction_identity', 'transaction' ) as $volatile_key ) {
		unset( $value[ $volatile_key ] );
	}
	foreach ( $value as $key => $item ) {
		$value[ $key ] = $normalize_receipt( $item );
	}
	if ( ! array_is_list( $value ) ) {
		ksort( $value );
	}
	return $value;
};

if ( in_array( '--receipt-snapshot', $argv, true ) ) {
	echo wp_json_encode(
		array(
			'success'              => $normalize_receipt( $valid_reference_receipt ),
			'failed_compensation'  => $normalize_receipt( $compensated_failure_receipt ),
		)
	) . "\n";
	return;
}

echo "Site plan materializer admission smoke passed.\n";
