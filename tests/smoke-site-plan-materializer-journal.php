<?php
/**
 * Journaled writes, report publication and rollback.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

$plan = $compile_basic_plan()[2];

$canonical_plan = $plan;

WP_Block_Type_Registry::get_instance()->register( 'core/paragraph', array() );
$initial_meta_failure_plan              = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'metadata-failure/index.html',
		'files'      => array( 'metadata-failure/index.html' => '<main>Metadata failure</main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$posts_before_initial_meta_failure      = $GLOBALS['ssi_plan_posts'];
$meta_before_initial_meta_failure       = $GLOBALS['ssi_plan_meta'];
$GLOBALS['ssi_plan_meta_write_counts']  = array();
$GLOBALS['ssi_plan_meta_write_failure'] = array(
	'key'        => '_static_site_importer_provenance',
	'occurrence' => 1,
);
$initial_meta_failure_receipt           = Static_Site_Importer_Site_Plan_Persistence::materialize( $initial_meta_failure_plan, array( 'slug' => 'initial-metadata-failure-plan' ) );
$GLOBALS['ssi_plan_meta_write_failure'] = null;
$assert( 'partial' === ( $initial_meta_failure_receipt['status'] ?? '' ) && 'materialization_provenance_metadata_write_failed' === ( $initial_meta_failure_receipt['errors'][0]['code'] ?? '' ) && $posts_before_initial_meta_failure === $GLOBALS['ssi_plan_posts'] && $meta_before_initial_meta_failure === $GLOBALS['ssi_plan_meta'], 'initial provenance metadata failure rolls back the inserted page and metadata' );

$rollback_order                 = array();
$block_lifecycle                = array(
	'dependencies' => array(),
	'entities'     => array(
		'woo'  => array(
			'adapter'  => array(
				'id'                => 'woo-fixture',
				'provider'          => 'woocommerce',
				'materializer'      => static fn( array $manifest ): array => array(
					'status'   => 'completed',
					'counts'   => array( 'created' => 1 ),
					'products' => array( array( 'slug' => $manifest['products'][0]['slug'], 'status' => 'created' ) ),
				),
				'rollback_callback' => static function ( array $report ) use ( &$rollback_order ): array {
					$rollback_order[] = 'woo';
					return array( 'status' => 'rolled_back' ); },
			),
			'manifest' => array( 'products' => array( array( 'slug' => 'late-rollback-product' ) ) ),
		),
		'form' => array(
			'adapter'  => array(
				'provider'          => 'jetpack',
				'materializer'      => static fn( array $manifest ): array => array(
					'status' => 'completed',
					'counts' => array( 'created' => 1 ),
					'forms'  => array(
						array(
							'source_path' => $manifest['forms'][0]['source_path'],
							'selector'    => '',
							'status'      => 'mapped',
						),
					),
				),
				'rollback_callback' => static function ( array $report ) use ( &$rollback_order ): array {
					$rollback_order[] = 'form';
					return array( 'status' => 'rolled_back' ); },
			),
			'manifest' => array( 'forms' => array( array( 'source_path' => 'index.html' ) ) ),
		),
	),
);
$block_prepared                 = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization(
	$plan,
	array(
		'slug'                           => 'block-entity-late-failure',
		'font_materialization'           => array(),
		'inject_materialization_failure' => 'report_persistence',
	)
);
$block_late_failure             = Static_Site_Importer_Prepared_Plan_Application::materialize(
	$block_prepared,
	$block_lifecycle,
	null,
	array(),
	array()
);
$project_materialization_result = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'project_materialization_result' );
$block_late_failure             = $project_materialization_result->invoke( null, $block_late_failure, $block_prepared['args'] );
$assert( is_wp_error( $block_late_failure ) && 'static_site_importer_projection_write_failed' === $block_late_failure->get_error_code() && array( 'form', 'woo' ) === $rollback_order, 'block-mode Woo and form entities compensate in reverse order when report persistence fails after materialization' );
$deferred_rollback_order                    = array();
$woo_snapshot_restored                      = false;
$deferred_quality_plan                      = $plan;
$deferred_quality_plan['quality']['status'] = 'failed';
$deferred_quality_plan['quality']['pass']   = false;
$deferred_quality_plan['quality']['metrics']['fallback_count']      = 1;
$deferred_quality_plan['quality']['fallbacks']                      = array( array( 'reason' => 'unsupported_html_fallback' ) );
$deferred_quality_plan['quality']['editability_policy']['status']   = 'failed';
$deferred_quality_plan['quality']['editability_policy']['failures'] = array();
$deferred_quality_plan['diagnostics']                               = array( array( 'code' => 'unsupported_html_fallback' ) );
$deferred_quality_plan['reporting']['diagnostic_codes'][]           = 'unsupported_html_fallback';
$deferred_quality_plan['plan_identity']                             = WordPressSitePlan::planIdentity( $deferred_quality_plan );
$deferred_quality_lifecycle    = array(
	'dependencies' => array(),
	'entities'     => array(
		'woo' => array(
			'adapter'  => array(
				'provider'          => 'woocommerce-like',
				'materializer'      => static fn( array $manifest ): array => array( 'status' => 'completed', 'counts' => array( 'created' => 1 ), 'products' => array_map( static fn( array $product ): array => array_merge( $product, array( 'status' => 'created' ) ), $manifest['products'] ), 'rollback' => array( 'existing_product' => array( 'id' => 77, 'name' => 'Before import' ) ) ),
				'rollback_callback' => static function ( array $report ) use ( &$deferred_rollback_order, &$woo_snapshot_restored ): array {
					$deferred_rollback_order[] = 'woo';
					$woo_snapshot_restored = array( 'id' => 77, 'name' => 'Before import' ) === ( $report['rollback']['existing_product'] ?? null );
					return array( 'status' => 'rolled_back', 'reason' => 'restored_existing_product' );
				},
			),
			'manifest' => array( 'products' => array( array( 'slug' => 'existing-product' ) ) ),
		),
		'form' => array(
			'adapter'  => array(
				'provider'          => 'jetpack-like',
				'materializer'      => static fn( array $manifest ): array => array( 'status' => 'completed', 'counts' => array( 'created' => 1 ), 'forms' => array_map( static fn( array $form ): array => array_merge( $form, array( 'status' => 'mapped' ) ), $manifest['forms'] ) ),
				'rollback_callback' => static function ( array $report ) use ( &$deferred_rollback_order ): array {
					$deferred_rollback_order[] = 'form';
					return array( 'status' => 'rolled_back' );
				},
			),
			'manifest' => array( 'forms' => array( array( 'source_path' => 'index.html', 'selector' => 'form.newsletter' ) ) ),
		),
	),
);
$posts_before_deferred_quality = $GLOBALS['ssi_plan_posts'];
$deferred_quality_prepared     = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization(
	$deferred_quality_plan,
	array( 'slug' => 'deferred-quality-compensation', 'font_materialization' => array(), 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
);
$assert( 'rejected' === ( $deferred_quality_prepared['status'] ?? '' ) && 'failed' === ( $deferred_quality_prepared['receipt']['editability_report']['status'] ?? '' ) && 'editability_policy_failed' === ( $deferred_quality_prepared['receipt']['editability_report']['diagnostic']['reason_code'] ?? '' ) && array() === $deferred_rollback_order && ! $woo_snapshot_restored && $posts_before_deferred_quality === $GLOBALS['ssi_plan_posts'], 'failed canonical editability policy rejects before provider or WordPress materialization' );

$compensation_calls     = array();
$compensation_lifecycle = array(
	'entities' => array(
		'first'  => array(
			'adapter'  => array(
				'id'                => 'first-adapter',
				'provider'          => 'first-provider',
				'rollback_callback' => static function () use ( &$compensation_calls ): array {
					$compensation_calls[] = 'first';
					return array( 'status' => 'rolled_back' );
				},
			),
			'manifest' => array( 'entities' => array( array( 'id' => 'first' ) ) ),
		),
		'second' => array(
			'adapter'  => array(
				'id'                => 'second-adapter',
				'provider'          => 'second-provider',
				'rollback_callback' => static function () use ( &$compensation_calls ): array {
					$compensation_calls[] = 'second';
					return array( 'status' => 'rolled_back' );
				},
			),
			'manifest' => array( 'entities' => array( array( 'id' => 'second' ) ) ),
		),
	),
);
$compensation_reports   = array(
	'first'  => array( 'status' => 'mutated', 'mutations' => array( array( 'status' => 'mutated' ) ) ),
	'second' => array( 'status' => 'mutated', 'mutations' => array( array( 'status' => 'mutated' ) ) ),
);
$compensation_receipt   = array(
	'schema'              => 'static-site-importer/materialization-receipt/v2',
	'status'              => 'partial',
	'receipt_instance_id' => str_repeat( 'c', 64 ),
	'plan_identity'       => array( 'schema' => 'test/plan-identity/v1', 'hash' => hash( 'sha256', 'compensation-plan' ) ),
	'theme'               => array( 'slug' => 'compensation-theme' ),
	'completed'           => array( 'materialized_pages' => array( array( 'id' => 1 ) ) ),
	'transaction'         => (object) array( 'state' => array( 'args' => array( 'import_run_id' => 'compensation-run' ), 'applied' => array( 'posts' => array( array( 'id' => 1 ) ) ) ) ),
);
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$matching_compensation_calls                 = $compensation_calls;
$compensation_receipt['receipt_instance_id'] = str_repeat( 'd', 64 );
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$compensation_receipt['transaction']->state['applied']['posts'][] = array( 'id' => 2 );
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$compensation_reports['second']['mutations'][0]['status'] = 'updated';
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$compensation_lifecycle['entities']['second']['manifest']['entities'][0]['id'] = 'second-changed';
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$compensation_receipt['rollback_contract'] = 'test/unknown-contract/v1';
Static_Site_Importer_Entity_Compensation::append( $compensation_receipt, $compensation_lifecycle, $compensation_reports, 'test', 'test_failure' );
$assert(
	array( 'second', 'first' ) === $matching_compensation_calls
	&& array( 'second', 'first', 'second', 'first', 'second', 'first', 'second', 'first', 'second', 'first', 'second', 'first' ) === $compensation_calls
	&& true === ( $compensation_receipt['entity_compensation']['superseded_binding_mismatch'] ?? false )
	&& 'static-site-importer/entity-rollback/v1' === ( $compensation_receipt['rollback_contract'] ?? '' )
	&& array( 'second-adapter', 'first-adapter' ) === array_column( $compensation_receipt['entity_compensation']['entities'] ?? array(), 'adapter_id' ),
	'exact provider compensation bindings suppress duplicate rollback while changed receipt, transaction, report, lifecycle manifest, and rollback contract identities rerun callbacks in reverse order'
);
$partial_rollback_plan                  = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'partial-rollback/index.html',
		'files'      => array( 'partial-rollback/index.html' => '<main><h1>Partial rollback</h1></main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$partial_rollback_receipt               = Static_Site_Importer_Site_Plan_Persistence::materialize( $partial_rollback_plan, array( 'slug' => 'partial-rollback-journal', 'defer_materialization_commit' => true ) );
$partial_rollback_file                  = array_key_last( $partial_rollback_receipt['transaction']->state['rollback']['files'] ?? array() );
$GLOBALS['ssi_plan_rollback_fail_file'] = true;
$partial_rollback_result                = Static_Site_Importer_Persistence_Journal::rollback_receipt( $partial_rollback_receipt, 'injected_rollback_failure' );
$partial_rollback_failures              = $partial_rollback_result['rollback']['failures'] ?? array();
$GLOBALS['ssi_plan_rollback_fail_file'] = false;
$partial_rollback_retry                 = Static_Site_Importer_Persistence_Journal::rollback_receipt( $partial_rollback_result, 'injected_rollback_retry' );
$assert( 'partial' === ( $partial_rollback_result['rollback']['status'] ?? '' ) && 'file' === ( $partial_rollback_failures[0]['kind'] ?? '' ) && $partial_rollback_file === ( $partial_rollback_failures[0]['target'] ?? '' ) && ! empty( $partial_rollback_result['transaction']->state['rollback']['done'] ) && $partial_rollback_failures === ( $partial_rollback_retry['rollback']['failures'] ?? array() ) && is_file( $partial_rollback_file ), 'injected rollback failures retain partial journal evidence and do not replay destructive operations on retry' );

ssi_plan_mark_theme_owned( 'site-plan' );
// Every runtime mutation boundary restores the exact option snapshot on failure.
foreach ( array( 'after_activation', 'after_show_on_front', 'after_page_on_front', 'after_use_smilies', 'after_blogname' ) as $stage ) {
	$before_options              = array(
		'stylesheet'    => 'before-theme',
		'template'      => 'before-theme',
		'show_on_front' => 'posts',
		'page_on_front' => 71,
		'blogname'      => 'Before',
		'use_smilies'   => true,
	);
	$GLOBALS['ssi_plan_options'] = $before_options;
	$failed_runtime              = Static_Site_Importer_Site_Plan_Persistence::materialize(
		$plan,
		array(
			'slug'                           => 'site-plan',
			'overwrite'                      => true,
			'activate'                       => true,
			'site_title'                     => 'After',
			'inject_materialization_failure' => $stage,
		)
	);
	$assert( 'partial' === $failed_runtime['status'], 'injected runtime failure returns a partial receipt: ' . $stage );
	$assert( $before_options === $GLOBALS['ssi_plan_options'], 'injected runtime failure restores every option and active theme: ' . $stage );
}

$GLOBALS['ssi_plan_posts']      = array();
$GLOBALS['ssi_plan_meta']       = array();
$GLOBALS['ssi_plan_fail_after'] = 1;
$partial                        = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'partial-plan' ) );
$assert( 'partial' === $partial['status'], 'runtime mutation failure returns partial receipt' );
$assert( 'simulated_post_failure' === $partial['diagnostics'][0]['reason_code'], 'partial receipt keeps mutation failure identity' );

$GLOBALS['ssi_plan_fail_after'] = 0;

$projection_cases          = array();
$GLOBALS['ssi_plan_posts'] = array(
	900 => array(
		'post_name'   => 'stale-owned-page',
		'post_type'   => 'page',
		'post_status' => 'publish',
	),
	901 => array(
		'post_name'   => 'protected-stale-page',
		'post_type'   => 'page',
		'post_status' => 'publish',
	),
	902 => array(
		'post_name'   => 'unowned-stale-page',
		'post_type'   => 'page',
		'post_status' => 'publish',
	),
);
$GLOBALS['ssi_plan_meta']  = array(
	900 => array(
		'_static_site_importer_provenance' => wp_json_encode( array( 'schema' => 'static-site-importer/page-provenance/v1' ) ),
	),
	901 => array(
		'_static_site_importer_provenance' => wp_json_encode( array( 'schema' => 'static-site-importer/page-provenance/v1' ) ),
	),
);
$GLOBALS['ssi_plan_options']['static_site_importer_protected_pages'] = array( 'protected-stale-page' );
$GLOBALS['ssi_plan_post_status_transitions']                         = array();
$draft_rollback_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$canonical_plan,
	array(
		'slug'                       => 'draft-rollback-reconciliation',
		'defer_materialization_commit' => true,
	)
);
$draft_rollback_dir     = $draft_rollback_receipt['theme']['dir'];
$draft_stale_file       = $draft_rollback_dir . '/prior-owned.txt';
file_put_contents( $draft_stale_file, 'previous import bytes' );
file_put_contents(
	$draft_rollback_dir . '/static-site-importer-manifest.json',
	wp_json_encode(
		array(
			'schema'  => 'static-site-importer/source-of-truth-manifest/v1',
			'desired' => array(
				'pages'  => array(
					array( 'source_path' => 'stale.html', 'materialized_post_id' => 900 ),
					array( 'source_path' => 'protected.html', 'materialized_post_id' => 901 ),
					array( 'source_path' => 'unowned.html', 'materialized_post_id' => 902 ),
				),
				'files'  => array( array( 'path' => 'prior-owned.txt' ) ),
				'assets' => array(),
			),
		)
	)
);
$draft_rollback_result    = $project_materialization_result->invoke(
	null,
	array(
		'receipt'      => $draft_rollback_receipt,
		'lifecycle'    => array(),
		'dependencies' => array(),
		'entities'     => array(),
	),
	array(
		'inject_materialization_failure' => 'report_persistence',
		'stale_page_action'              => 'draft',
	)
);
$draft_rollback_receipt   = $draft_rollback_result->get_error_data();
$draft_status_transitions = array_values( array_filter( $GLOBALS['ssi_plan_post_status_transitions'], static fn( array $transition ): bool => 900 === $transition['id'] ) );
$assert(
	is_wp_error( $draft_rollback_result ) &&
	'static_site_importer_projection_write_failed' === $draft_rollback_result->get_error_code() &&
	'report_persistence' === ( $draft_rollback_receipt['failure_context']['stage'] ?? '' ) &&
	'static_site_importer_projection_write_failed' === ( $draft_rollback_receipt['failure_context']['code'] ?? '' ) &&
	array( array( 'id' => 900, 'before' => 'publish', 'after' => 'draft' ), array( 'id' => 900, 'before' => 'draft', 'after' => 'publish' ) ) === $draft_status_transitions &&
	'publish' === ( $GLOBALS['ssi_plan_posts'][900]['post_status'] ?? '' ) &&
	'publish' === ( $GLOBALS['ssi_plan_posts'][901]['post_status'] ?? '' ) &&
	'publish' === ( $GLOBALS['ssi_plan_posts'][902]['post_status'] ?? '' ) &&
	is_file( $draft_stale_file ) &&
	'previous import bytes' === file_get_contents( $draft_stale_file ) &&
	! empty( $draft_rollback_receipt['transaction']->state['rollback']['done'] ?? false ),
	'late report persistence failure observes the publish-to-draft transition, restores the eligible page and owned file, and excludes protected and unowned pages: ' . wp_json_encode( array( 'code' => is_wp_error( $draft_rollback_result ) ? $draft_rollback_result->get_error_code() : '', 'stage' => $draft_rollback_receipt['failure_context']['stage'] ?? '', 'transitions' => $draft_status_transitions, 'after' => $GLOBALS['ssi_plan_posts'][900]['post_status'] ?? '', 'file' => is_file( $draft_stale_file ), 'rollback' => $draft_rollback_receipt['transaction']->state['rollback'] ?? array() ) )
);
$report_only_root = $GLOBALS['ssi_plan_root'] . '/report-only-reconciliation';
mkdir( $report_only_root, 0777, true );
file_put_contents( $report_only_root . '/current-owned.txt', 'current bytes' );
file_put_contents( $report_only_root . '/unowned.txt', 'unowned bytes' );
file_put_contents(
	$report_only_root . '/static-site-importer-manifest.json',
	wp_json_encode(
		array(
			'schema'  => 'static-site-importer/source-of-truth-manifest/v1',
			'desired' => array(
				'pages'  => array(
					array( 'source_path' => 'stale.html', 'materialized_post_id' => 900 ),
					array( 'source_path' => 'protected.html', 'materialized_post_id' => 901 ),
					array( 'source_path' => 'unowned.html', 'materialized_post_id' => 902 ),
				),
				'files'  => array( array( 'path' => 'current-owned.txt' ) ),
				'assets' => array(),
			)
		)
	)
);
$report_only_cleanup = Static_Site_Importer_Generated_State_Reconciliation::cleanup_stale_generated_theme_files(
	$report_only_root,
	array(
		'desired' => array(
			'pages'  => array(),
			'files'  => array( array( 'path' => 'current-owned.txt' ) ),
			'assets' => array(),
		),
	),
	array( 'stale_page_action' => 'report_only' )
);
$report_only_skips   = array_column( $report_only_cleanup['pages']['skipped'] ?? array(), 'reason' );
$assert( array( 900 ) === array_column( $report_only_cleanup['pages']['stale_pages'], 'post_id' ) && 0 === $report_only_cleanup['pages']['counts']['pages_drafted'], 'report-only retains an eligible stale page without drafting it' );
$assert( ! is_wp_error( $report_only_cleanup ) && 'report_only' === ( $report_only_cleanup['pages']['action'] ?? '' ) && 'publish' === ( $GLOBALS['ssi_plan_posts'][900]['post_status'] ?? '' ) && 'publish' === ( $GLOBALS['ssi_plan_posts'][901]['post_status'] ?? '' ) && 'publish' === ( $GLOBALS['ssi_plan_posts'][902]['post_status'] ?? '' ) && in_array( 'protected_page', $report_only_skips, true ) && in_array( 'missing_static_site_importer_provenance', $report_only_skips, true ) && is_file( $report_only_root . '/current-owned.txt' ) && is_file( $report_only_root . '/unowned.txt' ), 'report-only reconciliation reports eligible stale pages without mutation and preserves protected, missing-provenance, current, and unowned state' );
if ( in_array( '--late-rollback-proof', $argv, true ) ) {
	print 'late-rollback-proof=' . wp_json_encode( array( 'result_code' => $draft_rollback_result->get_error_code(), 'failure_context' => $draft_rollback_receipt['failure_context'] ?? array(), 'transitions' => $draft_status_transitions, 'final_status' => $GLOBALS['ssi_plan_posts'][900]['post_status'] ?? '' ) ) . "\n";
}
$projection_files = static function ( string $directory ): array {
	$files = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() ) {
			$files[ substr( $file->getPathname(), strlen( $directory ) + 1 ) ] = file_get_contents( $file->getPathname() );
		}
	}
	ksort( $files );
	return $files;
};
foreach ( array( 'success', 'batch', 'stale_cleanup', 'report_persistence', 'external_destination' ) as $projection_case ) {
	$GLOBALS['ssi_plan_posts']           = array();
	$GLOBALS['ssi_plan_meta']            = array();
	$GLOBALS['ssi_plan_options']         = array( 'show_on_front' => 'posts', 'page_on_front' => 0, 'blogname' => 'Before', 'use_smilies' => true, 'stylesheet' => 'before-theme', 'template' => 'before-theme' );
	$GLOBALS['ssi_plan_rollback_events'] = array();
	$rollback_order                      = array();
	$case_slug                           = 'projection-proof-' . $projection_case;
	$case_root                           = $GLOBALS['ssi_plan_root'] . '/' . $case_slug;
	mkdir( $case_root, 0777, true );
	$prior_manifest = array(
		'schema' => 'static-site-importer/source-of-truth-manifest/v1',
		'desired' => array(
			'pages' => array( array( 'source_path' => 'later.html', 'materialized_post_id' => 0 ) ),
			'files' => array( array( 'path' => 'prior-owned.txt', 'kind' => 'fixture' ) ),
			'assets' => array( array( 'source_path' => 'prior-owned.txt', 'theme_path' => 'prior-owned.txt' ) ),
		),
	);
	file_put_contents( $case_root . '/prior-owned.txt', 'previous import bytes' );
	file_put_contents( $case_root . '/static-site-importer-manifest.json', wp_json_encode( $prior_manifest ) );
	$files_before_projection   = $projection_files( $case_root );
	$options_before_projection = $GLOBALS['ssi_plan_options'];
	$case_args                 = array(
		'slug' => $case_slug,
		'overwrite' => true,
		'activate' => true,
		'font_materialization' => array(),
		'import_run_id' => 'projection-equivalence',
		'write_theme_report_artifacts' => true,
		'batch_import' => 'batch' === $projection_case,
	);
	if ( in_array( $projection_case, array( 'stale_cleanup', 'report_persistence' ), true ) ) {
		$case_args['inject_materialization_failure'] = $projection_case;
	}
	if ( 'external_destination' === $projection_case ) {
		// Runner TMPDIR may be an alias; this fixture starts with a valid physical
		// destination and changes it only after preflight has accepted it.
		$external_parent = realpath( $GLOBALS['ssi_plan_root'] );
		$assert( false !== $external_parent, 'external projection fixture has a physical parent directory' );
		$case_args['report'] = $external_parent . '/late-external-report.json';
	}
	$register_plan_blocks( $canonical_plan );
	$case_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $canonical_plan, $case_args );
	$assert( 'prepared' === ( $case_prepared['status'] ?? '' ), $projection_case . ' projection fixture prepares a real write plan' );
	$case_materialized = Static_Site_Importer_Prepared_Plan_Application::materialize( $case_prepared, $block_lifecycle, null, array(), array() );
	$assert( isset( $case_materialized['receipt']['transaction'] ), $projection_case . ' retains the deferred transaction until projection' );
	if ( 'external_destination' === $projection_case ) {
		mkdir( $case_args['report'] );
	}
	$case_result = $project_materialization_result->invoke( null, $case_materialized, $case_prepared['args'] );
	$case_failed = ! in_array( $projection_case, array( 'success', 'batch' ), true );
	$assert( $case_failed === is_wp_error( $case_result ), $projection_case . ' retains its success/failure outcome' );
	$case_receipt = $case_failed ? $case_result->get_error_data() : $case_result['materialization_receipt'];
	$case_files   = $projection_files( $case_root );
	if ( $case_failed ) {
		$assert( $files_before_projection === $case_files && array() === $GLOBALS['ssi_plan_posts'] && $options_before_projection === $GLOBALS['ssi_plan_options'], $projection_case . ' restores prior files, pages, and options: ' . wp_json_encode( array( 'before_files' => array_keys( $files_before_projection ), 'after_files' => array_keys( $case_files ), 'posts' => $GLOBALS['ssi_plan_posts'], 'before_options' => $options_before_projection, 'after_options' => $GLOBALS['ssi_plan_options'], 'errors' => $case_receipt['errors'] ?? array() ) ) );
		$assert( array( 'form', 'woo' ) === $rollback_order && ! empty( $case_receipt['transaction']->state['rollback']['done'] ), $projection_case . ' compensates providers in reverse order and rolls back the transaction' );
	} else {
		$assert( ! isset( $case_receipt['transaction'] ) && count( $GLOBALS['ssi_plan_posts'] ) > 0 && array() === $rollback_order, $projection_case . ' commits only after successful projection without compensating providers' );
		$assert( ( 'batch' === $projection_case ) === is_file( $case_root . '/prior-owned.txt' ), $projection_case . ' preserves the batch manifest or cleans stale owned files' );
		$assert( ( 'batch' === $projection_case ) === in_array( 'later.html', array_column( $case_result['source_of_truth']['desired']['pages'], 'source_path' ), true ) && ( 'batch' === $projection_case ) === in_array( 'prior-owned.txt', array_column( $case_result['source_of_truth']['desired']['assets'], 'source_path' ), true ), $projection_case . ' preserves prior batch page and asset declarations only for partial imports' );
		$report_receipt = $case_result['import_report']['materialization_receipt'];
		$assert(
			'static-site-importer/entity-rollback/v1' === ( $report_receipt['rollback_contract'] ?? '' )
			&& 'woo-fixture' === ( $report_receipt['completed']['runtime_declarations']['entities']['woo']['adapter_id'] ?? '' )
			&& 1 === substr_count( (string) wp_json_encode( $report_receipt ), 'rollback_contract' ),
			$projection_case . ' projects the core rollback contract once and preserves the entity adapter identity'
		);
		$assert( $case_result['import_report']['owner_handoff_evidence']['materialization_receipt_sha256'] === $case_receipt['receipt_instance_id'], $projection_case . ' binds owner handoff evidence to the exact receipt instance' );
	}
	$projection_cases[ $projection_case ] = array(
		'result' => $case_failed ? array( 'error' => $case_result->get_error_code(), 'receipt' => $case_receipt ) : $case_result,
		'files' => $case_files,
		'posts' => $GLOBALS['ssi_plan_posts'],
		'meta' => $GLOBALS['ssi_plan_meta'],
		'options' => $GLOBALS['ssi_plan_options'],
		'provider_rollback_order' => $rollback_order,
		'mutation_events' => $GLOBALS['ssi_plan_rollback_events'],
	);
}

if ( in_array( '--projection-snapshot', $argv, true ) ) {
	// Preserve data/order and transaction state, normalizing only per-run identity
	// and paths. Apply the same normalization inside persisted JSON file bytes.
	$normalize_projection = static function ( mixed $value ) use ( &$normalize_projection ): mixed {
		if ( is_string( $value ) ) {
			$value = str_replace( $GLOBALS['ssi_plan_root'], '[temporary-theme-root]', $value );
			if ( str_starts_with( $value, '{' ) || str_starts_with( $value, '[' ) ) {
				$decoded = json_decode( $value, true );
				if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) {
					return wp_json_encode( $normalize_projection( $decoded ), JSON_UNESCAPED_SLASHES );
				}
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$normalized = array();
		foreach ( $value as $key => $item ) {
			$key                = is_string( $key ) ? str_replace( $GLOBALS['ssi_plan_root'], '[temporary-theme-root]', $key ) : $key;
			$normalized[ $key ] = in_array( $key, array( 'receipt_instance_id', 'request_id', 'receipt_identity', 'transaction_identity', 'materialization_receipt_sha256', 'imported_at' ), true )
				? '[volatile-' . $key . ']'
				: $normalize_projection( $item );
		}
		return $normalized;
	};
	echo wp_json_encode( $normalize_projection( $projection_cases ) ) . "\n";
	return;
}

echo "Site plan materializer journal smoke passed.\n";
