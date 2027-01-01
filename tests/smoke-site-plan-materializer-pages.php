<?php
/**
 * Page materialization, routing and front-page policy.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

$plan = $compile_basic_plan()[2];

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-compilation-preparation.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-exporter.php';

// A route whose declared source body renders nothing (content withheld behind
// a login overlay the capture removed) arrives with empty content and Blocks
// Engine's empty_source_body proof. It materializes as an empty page; the same
// empty content without the proof still fails closed.
$empty_body_shell = static fn( string $main ): string => '<html><body><header><nav><a href="index.html">Home</a> <a href="members.html">Members</a></nav></header><main>' . $main . '</main><footer><p>Footer</p></footer></body></html>';
$empty_body_plan  = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'   => $empty_body_shell( '<h1>Home</h1>' ),
			'about.html'   => $empty_body_shell( '<h1>About</h1>' ),
			'members.html' => '<html><body class="blocked"><svg style="display:none"><defs></defs></svg><div id="root"></div></body></html>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$empty_body_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $empty_body_plan, array( 'slug' => 'empty-source-body-plan' ) );
$empty_body_page_id = (int) ( ( $empty_body_receipt['completed']['pages'] ?? array() )['members.html'] ?? 0 );
$assert( 'completed' === ( $empty_body_receipt['status'] ?? '' ) && $empty_body_page_id > 0 && '' === (string) ( $GLOBALS['ssi_plan_posts'][ $empty_body_page_id ]['post_content'] ?? 'missing' ), 'a page with a proven empty source body materializes as an empty page' );
$unproven_empty_plan = $empty_body_plan;
foreach ( $unproven_empty_plan['pages'] as &$unproven_empty_page ) {
	unset( $unproven_empty_page['empty_source_body'] );
}
unset( $unproven_empty_page );
$unproven_empty_plan['plan_identity'] = WordPressSitePlan::planIdentity( $unproven_empty_plan );
$unproven_empty_receipt               = Static_Site_Importer_Site_Plan_Persistence::materialize( $unproven_empty_plan, array( 'slug' => 'unproven-empty-body-plan' ) );
$assert( 'completed' !== ( $unproven_empty_receipt['status'] ?? '' ), 'empty page content without the empty-source-body proof still fails closed' );

$unicode_title_plan = $plan;
$unicode_title_plan['pages'][0]['document_metadata']['title'] = 'Services – Southern Multi Product ltd';
$unicode_title_plan['plan_identity']                          = WordPressSitePlan::planIdentity( $unicode_title_plan );
$unicode_title_receipt                                        = Static_Site_Importer_Site_Plan_Persistence::materialize( $unicode_title_plan, array( 'slug' => 'unicode-title-plan' ) );
$unicode_title_source     = (string) ( $unicode_title_receipt['plan']['pages'][0]['source_path'] ?? '' );
$unicode_title_page_id    = (int) ( $unicode_title_receipt['completed']['pages'][ $unicode_title_source ] ?? 0 );
$unicode_title_provenance = json_decode( (string) get_post_meta( $unicode_title_page_id, '_static_site_importer_provenance', true ), true );
$assert( 'completed' === ( $unicode_title_receipt['status'] ?? '' ) && 'Services – Southern Multi Product ltd' === ( $unicode_title_provenance['document_title'] ?? '' ), 'provenance JSON survives the WordPress metadata unslash round trip' );

$nested_route_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/api/index.html'       => '<main><h1>API</h1></main>',
			'website/lifecycle/index.html' => '<main><h1>Lifecycle</h1></main>',
			'website/index.html'           => '<main><h1>Home</h1></main>',
		),
	)
)->toArray();
$nested_routes       = array_column( $nested_route_result['source_reports']['wordpress_site_plan']['routes'], 'target_path', 'source_path' );
$assert( 3 === count( $nested_routes ) && '/' === ( $nested_routes['website/index.html'] ?? '' ) && '/api' === ( $nested_routes['website/api/index.html'] ?? '' ) && '/lifecycle' === ( $nested_routes['website/lifecycle/index.html'] ?? '' ), 'nested index documents retain distinct routes when the declared root entrypoint is ordered last' );

$front_page_links_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'       => '<main><h1>Home</h1></main>',
			'website/about.html'       => '<main><a href="/index.html?view=home#top">HOME</a><a href="/index/index.html?view=route#section">Index route</a></main>',
			'website/index/index.html' => '<main><h1>Index route</h1></main>',
		),
	)
)->toArray();
$front_page_links_plan   = $front_page_links_result['source_reports']['wordpress_site_plan'];
foreach ( $front_page_links_plan['pages'] as $page ) {
	$register_document_blocks( $block_runtime->parseBlocks( (string) ( $page['canonical_block_markup'] ?? '' ) ) );
}
$GLOBALS['ssi_plan_options'] = array(
	'show_on_front' => 'posts',
	'page_on_front' => 0,
	'blogname'      => 'Before',
	'use_smilies'   => true,
);
$front_page_links_receipt    = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$front_page_links_plan,
	array(
		'slug'      => 'front-page-links',
		'overwrite' => true,
		'activate'  => true,
	)
);
$front_page_links_pages      = $front_page_links_receipt['completed']['pages'] ?? array();
$front_page_id               = (int) ( $front_page_links_pages['website/index.html'] ?? 0 );
$about_page_id               = (int) ( $front_page_links_pages['website/about.html'] ?? 0 );
$about_page_content          = get_post_field( 'post_content', $about_page_id );
$about_page_rendered         = $about_page_content;
$assert( 'completed' === $front_page_links_receipt['status'] && $front_page_id === (int) $GLOBALS['ssi_plan_options']['page_on_front'] && 'page' === $GLOBALS['ssi_plan_options']['show_on_front'] && 'https://example.test/' === get_permalink( $front_page_id ), 'the declared website entrypoint becomes the static front page with the root permalink' );
$assert( str_contains( $about_page_rendered, '/?view=home#top' ) && str_contains( $about_page_rendered, '/index/?view=route#section' ) && ! str_contains( $about_page_rendered, '/index.html' ), 'front-page aliases resolve to home while the distinct nested index route retains its native navigation URL and suffix' );

$GLOBALS['ssi_plan_options'] = array(
	'show_on_front' => 'posts',
	'page_on_front' => 0,
	'blogname'      => 'Before',
	'use_smilies'   => true,
);
$preview                     = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'      => 'site-plan',
		'overwrite' => true,
	)
);
$assert( 'completed' === $preview['status'], 'preview materialization completes' );
$assert(
	array(
		'canonical_validations'       => 1,
		'plan_resolutions'            => 1,
		'destination_preflights'      => 2,
		'immutable_projection_reused' => true,
	) === ( $preview['preparation'] ?? array() ),
	'materialization reuses one immutable projection while repeating destination preflight'
);
$assert( 'posts' === $GLOBALS['ssi_plan_options']['show_on_front'] && ! isset( $GLOBALS['ssi_plan_options']['stylesheet'] ), 'activate=false preserves runtime options' );
ssi_plan_mark_theme_owned( 'site-plan' );
$activated = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'       => 'site-plan',
		'overwrite'  => true,
		'activate'   => true,
		'site_title' => 'Activated Plan',
	)
);
$assert( 'site-plan' === $GLOBALS['ssi_plan_options']['stylesheet'] && 'page' === $GLOBALS['ssi_plan_options']['show_on_front'] && 'Activated Plan' === $GLOBALS['ssi_plan_options']['blogname'], 'activate=true applies theme title and reading policy' );

// A site title WordPress escapes on write is still applied: the read-back check must compare against the stored value.
$escaped_title = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'       => 'site-plan',
		'overwrite'  => true,
		'activate'   => true,
		'site_title' => 'Aagam & Aayushi',
	)
);
$assert( 'completed' === $escaped_title['status'], 'site title containing an ampersand completes materialization' );
$assert( 'Aagam &amp; Aayushi' === $GLOBALS['ssi_plan_options']['blogname'], 'escaped site title is stored as WordPress sanitizes it' );
$repeat_escaped_title = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'       => 'site-plan',
		'overwrite'  => true,
		'activate'   => true,
		'site_title' => 'Aagam & Aayushi',
	)
);
$assert( 'completed' === $repeat_escaped_title['status'], 'reapplying the same escaped site title stays idempotent' );

// disable_smilies (issue #780): non-activating import must not touch the global option.
$GLOBALS['ssi_plan_options'] = array(
	'show_on_front' => 'posts',
	'page_on_front' => 0,
	'blogname'      => 'Before',
	'use_smilies'   => true,
);
$receipt_default             = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'      => 'site-plan',
		'overwrite' => true,
	)
);
$assert( true === ( $receipt_default['completed']['runtime_policy']['disable_smilies']['requested'] ?? null ), 'disable-smilies-defaults-requested-true' );
$assert( false === ( $receipt_default['completed']['runtime_policy']['disable_smilies']['applied'] ?? null ), 'disable-smilies-not-applied-without-activate' );
$assert( true === $GLOBALS['ssi_plan_options']['use_smilies'] && ! isset( $GLOBALS['ssi_plan_options']['sharing-options'], $GLOBALS['ssi_plan_options']['disabled_likes'] ), 'non-activating-import-preserves-runtime-options' );

// Explicit opt-out, non-activating: requested and applied both false.
$receipt_off = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'            => 'site-plan',
		'overwrite'       => true,
		'disable_smilies' => false,
	)
);
$assert( false === ( $receipt_off['completed']['runtime_policy']['disable_smilies']['requested'] ?? null ) && false === ( $receipt_off['completed']['runtime_policy']['disable_smilies']['applied'] ?? null ), 'disable-smilies-false-requested-and-applied-false' );

// Activating import with default policy flips the option so literal :) stays text.
$activated_smilies = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'       => 'site-plan',
		'overwrite'  => true,
		'activate'   => true,
		'site_title' => 'Activated Plan',
	)
);
$assert( false === $GLOBALS['ssi_plan_options']['use_smilies'], 'activating-import-sets-use-smilies-false' );
$assert( 'Hello :)' === convert_smilies( 'Hello :)' ), 'convert-smilies-output-unchanged-when-disabled' );
$assert( true === ( $activated_smilies['completed']['runtime_policy']['disable_smilies']['requested'] ?? null ) && true === ( $activated_smilies['completed']['runtime_policy']['disable_smilies']['applied'] ?? null ), 'activating-import-records-requested-and-applied' );

// Explicit opt-out, activating: option untouched, policy not applied.
$GLOBALS['ssi_plan_options'] = array(
	'show_on_front' => 'posts',
	'page_on_front' => 0,
	'blogname'      => 'Before',
	'use_smilies'   => true,
);
$activated_off               = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'            => 'site-plan',
		'overwrite'       => true,
		'activate'        => true,
		'disable_smilies' => false,
		'site_title'      => 'Activated Off',
	)
);
$assert( true === $GLOBALS['ssi_plan_options']['use_smilies'], 'activate-with-disable-smilies-false-keeps-smilies' );
$assert( false === ( $activated_off['completed']['runtime_policy']['disable_smilies']['requested'] ?? null ) && false === ( $activated_off['completed']['runtime_policy']['disable_smilies']['applied'] ?? null ), 'disable-smilies-false-not-applied-on-activate' );

// Repeated activating import: use_smilies already false, update_option returns false (unchanged value).
$GLOBALS['ssi_plan_options']['use_smilies'] = false;
$receipt_repeat_policy                      = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'       => 'site-plan',
		'overwrite'  => true,
		'activate'   => true,
		'site_title' => 'Repeat Policy',
	)
);
$assert( 'completed' === $receipt_repeat_policy['status'], 'repeated-activating-import-completes' );
$assert( true === ( $receipt_repeat_policy['completed']['runtime_policy']['disable_smilies']['requested'] ?? null ) && true === ( $receipt_repeat_policy['completed']['runtime_policy']['disable_smilies']['applied'] ?? null ), 'repeated-activating-import-records-requested-and-applied' );
$assert( false === $GLOBALS['ssi_plan_options']['use_smilies'], 'repeated-activating-import-keeps-use-smilies-false' );

// Engagement policy hides Like/Share everywhere, keeps other sharing settings, and journals missing options too.
$sharing_before = array(
	'global' => array( 'show' => array( 'post', 'page', 'product' ), 'sharing_label' => 'Pass it on', 'custom' => array( 'custom-service' ) ),
	'other'  => array( 'enabled' => true ),
);
foreach ( array( 'missing', 'existing', 'opt_out' ) as $sharing_case ) {
	unset( $GLOBALS['ssi_plan_options']['sharing-options'], $GLOBALS['ssi_plan_options']['disabled_likes'] );
	if ( 'missing' !== $sharing_case ) {
		$GLOBALS['ssi_plan_options']['sharing-options'] = $sharing_before;
	}
	$sharing_snapshot = $GLOBALS['ssi_plan_options'];
	$sharing_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize(
		$plan,
		array_merge(
			array(
				'slug'                         => 'site-plan',
				'overwrite'                    => true,
				'activate'                     => true,
				'defer_materialization_commit' => true,
			),
			'opt_out' === $sharing_case ? array( 'disable_engagement_buttons' => false ) : array()
		)
	);
	$sharing_expected = $sharing_before;
	if ( 'missing' === $sharing_case ) {
		$sharing_expected = array( 'global' => array( 'button_style' => 'icon-text', 'sharing_label' => 'Share this:', 'open_links' => 'same', 'custom' => array(), 'show' => array() ) );
	} elseif ( 'existing' === $sharing_case ) {
		$sharing_expected['global']['show'] = array();
	}
	$sharing_actual = $GLOBALS['ssi_plan_options']['sharing-options'] ?? null;
	$likes_actual   = $GLOBALS['ssi_plan_options']['disabled_likes'] ?? null;
	$sharing_result = Static_Site_Importer_Persistence_Journal::rollback_receipt( $sharing_receipt, 'sharing_policy_smoke' );
	$assert(
		'completed' === $sharing_receipt['status']
		&& $sharing_expected === $sharing_actual
		&& ( 'opt_out' === $sharing_case ? null === $likes_actual : 1 === (int) $likes_actual )
		&& ( 'opt_out' !== $sharing_case ) === ( $sharing_receipt['completed']['runtime_policy']['disable_engagement_buttons']['applied'] ?? null )
		&& 'rolled_back' === ( $sharing_result['rollback']['status'] ?? '' )
		&& $sharing_snapshot === $GLOBALS['ssi_plan_options'],
		'engagement policy applies only when requested and rollback restores existing or missing sharing and likes options: ' . $sharing_case
	);
}

$repeat = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'site-plan', 'site_title' => 'Repeat Policy' ) );
$assert( 'completed' === $repeat['status'], 'reconciliation repeat completes' );
$plan_page_identities  = array_column( $plan['pages'], 'reconciliation_identity' );
$reconciled_plan_posts = array_filter(
	$GLOBALS['ssi_plan_meta'],
	static fn( array $meta ): bool => in_array( $meta['_static_site_importer_reconciliation_identity'] ?? '', $plan_page_identities, true )
);
$assert( count( $reconciled_plan_posts ) === count( $plan['pages'] ), 'reconciliation preserves source page identity' );

$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$nested_index_artifact     = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		'website/index.html'            => '<main><h1>Home</h1></main>',
		'website/about/index.html'      => '<main><h1>About</h1></main>',
		'website/about/team/index.html' => '<main><h1>Team</h1></main>',
	),
);
$nested_index_plan         = ( new ArtifactCompiler() )->compile( $nested_index_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$nested_index_receipt      = Static_Site_Importer_Site_Plan_Persistence::materialize( $nested_index_plan, array( 'slug' => 'nested-index-plan' ) );
$nested_index_ids          = $nested_index_receipt['completed']['pages'] ?? array();
$home_id                   = (int) ( $nested_index_ids['website/index.html'] ?? 0 );
$about_id                  = (int) ( $nested_index_ids['website/about/index.html'] ?? 0 );
$team_id                   = (int) ( $nested_index_ids['website/about/team/index.html'] ?? 0 );
$assert( 'completed' === $nested_index_receipt['status'] && 3 === count( array_unique( array( $home_id, $about_id, $team_id ) ) ), 'wrapper-root nested index pages materialize as distinct WordPress posts' );
$assert( 'home' === ( $GLOBALS['ssi_plan_posts'][ $home_id ]['post_name'] ?? null ) && 0 === ( $GLOBALS['ssi_plan_posts'][ $home_id ]['post_parent'] ?? null ), 'wrapper entrypoint preserves its root page identity' );
$assert( 'about' === ( $GLOBALS['ssi_plan_posts'][ $about_id ]['post_name'] ?? null ) && 0 === ( $GLOBALS['ssi_plan_posts'][ $about_id ]['post_parent'] ?? null ), 'nested index page slug matches its top-level canonical route' );
$assert( 'team' === ( $GLOBALS['ssi_plan_posts'][ $team_id ]['post_name'] ?? null ) && $about_id === ( $GLOBALS['ssi_plan_posts'][ $team_id ]['post_parent'] ?? null ), 'deeper nested index page preserves canonical slug and WordPress parent identity' );

// A synthetic hierarchy parent no source document backs is not materialized:
// its captured child becomes top-level and keeps its exact source route.
$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$synthetic_parent_source   = 'wordpress-site-plan/routes/parent.html';
$synthetic_parent_plan     = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'              => '<main><h1>Home</h1></main>',
			'website/parent/child/index.html' => '<main><h1>Child</h1></main>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$synthetic_parent_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize( $synthetic_parent_plan, array( 'slug' => 'synthetic-parent-plan' ) );
$synthetic_child_id        = (int) ( $synthetic_parent_receipt['completed']['pages']['website/parent/child/index.html'] ?? 0 );
$assert( 'completed' === $synthetic_parent_receipt['status'] && ! isset( $synthetic_parent_receipt['completed']['pages'][ $synthetic_parent_source ] ), 'a synthetic parent without a source document is not materialized' );
$assert( 'publish' === ( $GLOBALS['ssi_plan_posts'][ $synthetic_child_id ]['post_status'] ?? null ) && 0 === ( $GLOBALS['ssi_plan_posts'][ $synthetic_child_id ]['post_parent'] ?? null ), 'the published child is a top-level page' );
$assert( '/parent/child' === ( get_option( 'static_site_importer_post_routes' )[ $synthetic_child_id ] ?? null ), 'the flattened child keeps its exact source route' );

// Core suffixes a page slug pagination rewrites would capture (`1031`,
// `page480698109`) to `1031-2`; such a page is served at its exact source route.
$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$reserved_slug_plan        = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'         => '<main><h1>Home</h1><a href="/1031/">Numeric</a> <a href="page480698109.html">Prices</a> <a href="about.html">About</a></main>',
			'website/1031/index.html'    => '<main><h1>Numeric</h1></main>',
			'website/page480698109.html' => '<main><h1>Prices</h1></main>',
			'website/about.html'         => '<main><h1>About</h1></main>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$reserved_slug_receipt     = Static_Site_Importer_Site_Plan_Persistence::materialize( $reserved_slug_plan, array( 'slug' => 'reserved-slug-plan' ) );
$reserved_slug_ids         = $reserved_slug_receipt['completed']['pages'] ?? array();
$reserved_slug_routes      = (array) get_option( 'static_site_importer_post_routes' );
$assert( 'completed' === $reserved_slug_receipt['status'], 'a plan with core-reserved page slugs completes: ' . wp_json_encode( $reserved_slug_receipt['errors'] ?? array() ) );
$assert( '/1031' === ( $reserved_slug_routes[ (int) ( $reserved_slug_ids['website/1031/index.html'] ?? 0 ) ] ?? null ), 'an all-numeric page slug is served at its source route: ' . wp_json_encode( $reserved_slug_routes ) );
$assert( '/page480698109.html' === ( $reserved_slug_routes[ (int) ( $reserved_slug_ids['website/page480698109.html'] ?? 0 ) ] ?? null ), 'a pagination-base page slug is served at its exact file source route: ' . wp_json_encode( $reserved_slug_routes ) );
$assert( ! isset( $reserved_slug_routes[ (int) ( $reserved_slug_ids['website/about.html'] ?? 0 ) ] ) && ! isset( $reserved_slug_routes[ (int) ( $reserved_slug_ids['website/index.html'] ?? 0 ) ] ), 'pages whose slugs core keeps use their native permalinks: ' . wp_json_encode( $reserved_slug_routes ) );

$GLOBALS['ssi_plan_posts']      = array();
$GLOBALS['ssi_plan_meta']       = array();
$GLOBALS['ssi_plan_fail_after'] = 0;
$parent_plan                    = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'       => '<main>Home</main>',
			'website/about/index.html' => '<main>About</main>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$child_plan                     = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			'website/index.html'            => '<main>Home</main>',
			'website/about/team/index.html' => '<main>Team</main>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $parent_plan );
$register_plan_blocks( $child_plan );
$parent_batch = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$parent_plan,
	array(
		'slug'          => 'batch-parent-plan',
		'import_run_id' => 'batch-parent-run',
	)
);
Static_Site_Importer_Journaled_Report_Writer::write(
	$GLOBALS['ssi_plan_root'] . '/batch-parent-plan/static-site-importer-manifest.json',
	array(
		'schema'          => 'static-site-importer/source-of-truth-manifest/v1',
		'import_run_hash' => hash( 'sha256', 'batch-parent-run' ),
	)
);
$child_batch = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$child_plan,
	array(
		'slug'                              => 'batch-parent-plan',
		'import_run_id'                     => 'batch-parent-run',
		'preserve_existing_theme_bootstrap' => true,
		'overwrite'                         => true,
	)
);
$about_id    = (int) ( $parent_batch['completed']['pages']['website/about/index.html'] ?? 0 );
$team_id     = (int) ( $child_batch['completed']['pages']['website/about/team/index.html'] ?? 0 );
$assert( 'completed' === $child_batch['status'] && $about_id > 0 && $about_id === (int) ( $GLOBALS['ssi_plan_posts'][ $team_id ]['post_parent'] ?? 0 ), 'later batch resolves an existing parent only through matching run provenance' );
$parent_order                   = new ReflectionMethod( Static_Site_Importer_Site_Plan_Preparation::class, 'parent_ordered_pages' );
$GLOBALS['ssi_plan_posts'][999] = array( 'post_name' => 'external-parent' );
$GLOBALS['ssi_plan_meta'][999]['_static_site_importer_provenance'] = json_encode(
	array(
		'import_run_id' => 'batch-parent-run',
		'source_path'   => 'website/external/index.html',
	)
);
$descendant_only = $parent_order->invoke(
	null,
	array(
		array(
			'source_path'        => 'website/external/child/index.html',
			'parent_source_path' => 'website/external/index.html',
		),
	),
	'batch-parent-run'
);
$assert( is_array( $descendant_only ) && 1 === count( $descendant_only ) && 'website/external/child/index.html' === ( $descendant_only[0]['source_path'] ?? '' ), 'external provenance parent satisfies ordering without being emitted as a page' );

$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$GLOBALS['ssi_plan_options']['show_on_front'] = 'posts';
$GLOBALS['ssi_plan_options']['page_on_front'] = 0;
$route_artifact            = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		'website/index.html'         => '<main><a href="contact/index.html">Contact</a><a href="post/news/index.html">News</a></main>',
		'website/contact/index.html' => '<main>Contact</main>',
		array( 'path' => 'website/post/news/index.html', 'content' => '<article><time datetime="2024-03-01">March 1</time><h1>News</h1></article>', 'metadata' => array( 'post_type' => 'post' ) ),
	),
);
$route_plan                = ( new ArtifactCompiler() )->compile( $route_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $route_plan );
$posts_before_route_meta_failure        = $GLOBALS['ssi_plan_posts'];
$meta_before_route_meta_failure         = $GLOBALS['ssi_plan_meta'];
$GLOBALS['ssi_plan_meta_write_counts']  = array();
$GLOBALS['ssi_plan_meta_write_failure'] = array(
	'key'        => '_static_site_importer_provenance',
	'occurrence' => count( $route_plan['pages'] ) + 1,
);
$route_meta_failure_receipt             = Static_Site_Importer_Site_Plan_Persistence::materialize( $route_plan, array( 'slug' => 'route-link-metadata-failure-plan' ) );
$GLOBALS['ssi_plan_meta_write_failure'] = null;
$assert( 'partial' === ( $route_meta_failure_receipt['status'] ?? '' ) && 'route_link_rewrite_failed' === ( $route_meta_failure_receipt['errors'][0]['code'] ?? '' ) && $posts_before_route_meta_failure === $GLOBALS['ssi_plan_posts'] && $meta_before_route_meta_failure === $GLOBALS['ssi_plan_meta'], 'route-link provenance metadata failure rolls back all inserted pages and metadata' );
$route_receipt     = Static_Site_Importer_Site_Plan_Persistence::materialize( $route_plan, array( 'slug' => 'route-link-plan' ) );
$route_home        = current( array_filter( $GLOBALS['ssi_plan_posts'], static fn( array $post ): bool => 'home' === ( $post['post_name'] ?? '' ) ) );
$route_content     = is_array( $route_home ) ? stripslashes( (string) ( $route_home['post_content'] ?? '' ) ) : '';
$route_rendered    = $route_content;
$contact_source_id = (int) ( $route_receipt['completed']['pages']['website/contact/index.html'] ?? 0 );
$assert( 'completed' === ( $route_receipt['status'] ?? '' ) && str_contains( $route_rendered, 'href="/contact/"' ) && str_contains( $route_rendered, 'href="/2024/03/news/"' ), 'canonical routes resolve to actual WordPress page and dated-post permalinks after materialization' );
$assert( 'contact/index.html' === get_post_meta( $contact_source_id, Static_Site_Importer_Source_Route::META_KEY, true ), 'source file routes are persisted as plain metadata for export and manifests' );
$rewrite_route_references = new ReflectionMethod( Static_Site_Importer_Route_Link_Rewriter::class, 'rewrite_route_references' );
$pin_route_content        = $rewrite_route_references->invoke( null, 'data-pin-url=\\u0022/post/news\\u0022', array( '/post/news' => 'https://example.test/2024/03/news/' ) );
$assert( 'data-pin-url=\\u0022https://example.test/2024/03/news/\\u0022' === $pin_route_content, 'escaped route-bearing data URL attributes resolve to the materialized WordPress permalink' );
$index_route_content = $rewrite_route_references->invoke( null, '<a href="/comms-&-use-cases/index.html?study=1#scope">Cases</a>', array( '/comms-&-use-cases' => 'https://example.test/comms-use-cases/' ) );
$assert( '<a href="https://example.test/comms-use-cases/?study=1#scope">Cases</a>' === $index_route_content, 'index-document links resolve to their materialized WordPress route while retaining query and fragment' );
$root_index_route_content = $rewrite_route_references->invoke( null, '<a href="/index.htm">Home</a>', array( '/' => 'https://example.test/' ) );
$assert( '<a href="https://example.test/">Home</a>' === $root_index_route_content, 'root index-document links resolve to the front-page permalink' );
$unresolved_routes  = array();
$dead_route_content = Static_Site_Importer_Route_Link_Rewriter::rewrite_route_references( '<a href="/missing-page">Gone</a><img src="/media/hero.jpg">', array( '/contact' => '/?page_id=5' ), $unresolved_routes );
$assert( '<a href="/missing-page">Gone</a><img src="/media/hero.jpg">' === $dead_route_content && array( '/missing-page' ) === $unresolved_routes, 'unknown document routes are reported without rewriting asset paths' );

$GLOBALS['ssi_plan_posts']               = array();
$GLOBALS['ssi_plan_meta']                = array();
$GLOBALS['ssi_plan_permalink_structure'] = 'postname';
$destination_plan                        = ( new ArtifactCompiler() )->compile( $route_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $destination_plan );
$destination_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $destination_plan, array( 'slug' => 'route-link-destination-plan' ) );
$destination_home    = current( array_filter( $GLOBALS['ssi_plan_posts'], static fn( array $post ): bool => 'home' === ( $post['post_name'] ?? '' ) ) );
$destination_stored  = is_array( $destination_home ) ? stripslashes( (string) ( $destination_home['post_content'] ?? '' ) ) : '';
$assert( 'completed' === ( $destination_receipt['status'] ?? '' ) && str_contains( $destination_stored, '/news/' ) && ! str_contains( $destination_stored, '/2024/03/news/' ), 'internal links store the destination permalink structure at import' );
$assert( str_contains( $destination_stored, 'href="/contact/"' ) && ! str_contains( $destination_stored, '?page_id=' ) && ! str_contains( $destination_stored, '?p=' ), 'stored links need no render-time resolver' );
unset( $GLOBALS['ssi_plan_permalink_structure'] );

// Exercise the ordinary artifact conversion and native WordPress handoff.
$title_html = file_get_contents( __DIR__ . '/fixtures/front-page-title.html' );
foreach ( array( 'source-title' => $title_html, 'meta-description' => str_replace( '<title>Example Site | Example tagline</title>', '<title>Example Site</title><meta name="description" content="Example description.">', $title_html ), 'no-title' => str_replace( '<title>Example Site | Example tagline</title>', '', $title_html ) ) as $title_case => $html ) {
	$GLOBALS['ssi_plan_options']['blogdescription'] = '';
	$title_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => $html ) ) ), array( 'slug' => $title_case, 'activate' => true ) );
	$assert( ! is_wp_error( $title_compiled ), $title_case . ' compiles' );
	$title_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $title_compiled['plan'], $title_compiled['args'] );
	$title_page_id = $title_receipt['completed']['pages']['index.html'] ?? 0;
	$expected_title = 'Home';
	$assert( 'completed' === $title_receipt['status'] && $expected_title === ( $GLOBALS['ssi_plan_posts'][ $title_page_id ]['post_title'] ?? '' ), $title_case . ' uses the segmented plan title or Home, not heading spans or site identity' );
	$expected_tagline = 'source-title' === $title_case ? 'Example tagline' : ( 'meta-description' === $title_case ? 'Example description.' : '' );
	$assert( $expected_tagline === get_option( 'blogdescription', '' ), $title_case . ' native tagline' );
	if ( 'source-title' === $title_case ) {
		$bootstrap = Static_Site_Importer_Theme_Bootstrap_Files::source( $GLOBALS['ssi_plan_root'] . '/' . $title_case );
		$assert( str_contains( $bootstrap, "add_filter( 'document_title_separator', static fn() => '|' )" ), 'imported theme declares the source separator' );
		preg_match( "/add_filter\\( 'document_title_separator', static fn\\(\\) => '[^']+' \\);/", $bootstrap, $separator_filter );
		eval( $separator_filter[0] );
		$separator = $GLOBALS['ssi_plan_filters']['document_title_separator'][10][0]['callback']( '–' );
		$assert( 'Example Site | Example tagline' === get_option( 'blogname' ) . ' ' . $separator . ' ' . get_option( 'blogdescription' ), 'core front-page title composition with the imported filter reproduces the source exactly' );
	}
}

$segmented_saved_posts = $GLOBALS['ssi_plan_posts'];
$GLOBALS['ssi_plan_posts'] = array();
$segmented_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array_map(
		static fn( string $path ): array => array( 'path' => $path, 'content' => file_get_contents( __DIR__ . '/fixtures/segmented-front-page/' . $path ) ),
		array( 'index.html', 'about/index.html' )
	),
);
$segmented_compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $segmented_artifact, array( 'slug' => 'segmented-front-page', 'activate' => true ) );
$assert( ! is_wp_error( $segmented_compiled ), 'segmented front-page artifact compiles' );
$segmented_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $segmented_compiled['plan'], $segmented_compiled['args'] );
$assert( 'completed' === $segmented_receipt['status'], 'segmented front-page import completes: ' . wp_json_encode( $segmented_receipt['errors'] ?? $segmented_receipt ) );
foreach ( array( 'index.html' => 'Home', 'about/index.html' => 'About' ) as $source_path => $expected_title ) {
	$page_id = $segmented_receipt['completed']['pages'][ $source_path ] ?? 0;
	$assert( $expected_title === ( $GLOBALS['ssi_plan_posts'][ $page_id ]['post_title'] ?? '' ), $source_path . ' keeps its segmented plan title' );
}
$GLOBALS['ssi_plan_posts'] = $segmented_saved_posts;

echo "Site plan materializer pages smoke passed.\n";
