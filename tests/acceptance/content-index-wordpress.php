<?php
/**
 * Real WordPress store acceptance for a data-liberation-agent content index:
 * declared slugs, post_date/post_modified, label terms, no label-listing
 * posts, source label archives, and redirects from old post permalinks.
 *
 * Runs inside a disposable WordPress with this plugin mounted at
 * wp-content/plugins/static-site-importer, with Redirection active and initialized.
 * Paired candidate mode also mounts a Blocks Engine php-transformer checkout
 * at wp-content/plugins/blocks-engine-candidate.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'SSI_CONTENT_INDEX_DISPOSABLE_TEST' ) || true !== SSI_CONTENT_INDEX_DISPOSABLE_TEST ) {
	throw new RuntimeException( 'Run content index acceptance only in the declared disposable runtime.' );
}
wp_set_current_user( 1 );

$ssi_plugin     = WP_CONTENT_DIR . '/plugins/static-site-importer';
$ssi_autoloader = require_once $ssi_plugin . '/vendor/autoload.php';
$ssi_candidate  = WP_CONTENT_DIR . '/plugins/blocks-engine-candidate';
if ( is_dir( $ssi_candidate . '/src' ) ) {
	$ssi_autoloader->setPsr4( 'Automattic\\BlocksEngine\\PhpTransformer\\', $ssi_candidate . '/src/', true );
}
require_once $ssi_plugin . '/static-site-importer.php';
require_once $ssi_plugin . '/includes/class-static-site-importer-compilation-preparation.php';
require_once $ssi_plugin . '/includes/class-static-site-importer-site-plan-persistence.php';

$ssi_assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion text.
	}
};

update_option( 'timezone_string', 'UTC' );
update_option( 'permalink_structure', '/%year%/%monthnum%/%postname%/' );
// An exact route already owned by another rewrite must not be replaced.
$occupied_page = wp_insert_post(
	array(
		'post_title'  => 'Existing destination page',
		'post_type'   => 'page',
		'post_status' => 'publish',
	),
	true
);
$ssi_assert( is_int( $occupied_page ) && $occupied_page > 0, 'The destination page must exist.' );
add_rewrite_rule( '^search/label/Food/?$', 'index.php?page_id=' . $occupied_page, 'top' );
flush_rewrite_rules( false );

$travel_path = '/blog/tags/tr%C3%A1vel/index.html';
$fixture     = require $ssi_plugin . '/tests/fixtures/content-index-artifact.php';
$compiled    = Static_Site_Importer_Compilation_Preparation::compile_website_artifact(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => $fixture['files'],
	),
	array(
		'slug'     => 'content-index-acceptance',
		'activate' => true,
	)
);
$ssi_assert( ! is_wp_error( $compiled ), 'The DLA artifact must compile: ' . ( is_wp_error( $compiled ) ? $compiled->get_error_message() : '' ) );
$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $compiled['plan'], $compiled['args'] );
$ssi_assert( ! is_wp_error( $lifecycle ), 'The plan runtime lifecycle must resolve.' );
$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $compiled['plan'], $compiled['args'] );
$ssi_assert( 'prepared' === ( $prepared['status'] ?? '' ), 'The content index plan must prepare: ' . wp_json_encode( $prepared['receipt']['errors'] ?? array() ) );
$applied = Static_Site_Importer_Prepared_Plan_Application::materialize( $prepared, $lifecycle, $compiled['companion_payload'], $compiled['gutenberg_gaps'], $compiled['theme_materialization'] );
$ssi_assert( ! is_wp_error( $applied ), 'The content index plan must apply: ' . ( is_wp_error( $applied ) ? $applied->get_error_message() : '' ) );
$receipt = $applied['receipt'];
Static_Site_Importer_Persistence_Journal::commit_receipt( $receipt );
$ssi_assert( 'completed' === ( $receipt['status'] ?? '' ), 'The import must complete: ' . wp_json_encode( $receipt['errors'] ?? $receipt['status'] ?? null ) );
$ids = $receipt['completed']['pages'] ?? array();

$expected = array(
	'website/2025/01/post-0.html' => array( 'post-0', '2025-01-10 17:00:00', '2025-02-01 12:00:00', array( 'food', 'travel' ) ),
	'website/2025/02/post-1.html' => array( 'post-1', '2025-02-11 10:30:00', '2025-03-01 08:00:00', array( 'travel' ) ),
	'website/2025/03/post-2.html' => array( 'post-2', '2025-03-12 00:00:00', '2025-03-13 00:00:00', array( 'food' ) ),
);
foreach ( $expected as $source => [ $slug, $published, $modified, $tags ] ) {
	$ssi_post = get_post( (int) ( $ids[ $source ] ?? 0 ) );
	$ssi_assert( $ssi_post instanceof WP_Post && 'post' === $ssi_post->post_type && 'publish' === $ssi_post->post_status, 'Declared posts are published posts: ' . $source );
	$ssi_assert( $slug === $ssi_post->post_name, 'Declared slug: ' . $source . ' => ' . $ssi_post->post_name );
	$ssi_assert( $published === $ssi_post->post_date_gmt, 'Declared publication date: ' . $source . ' => ' . $ssi_post->post_date_gmt );
	$ssi_assert( $modified === $ssi_post->post_modified_gmt && $modified === $ssi_post->post_modified, 'Declared modification date: ' . $source . ' => ' . $ssi_post->post_modified_gmt . ' / ' . $ssi_post->post_modified );
	$assigned = wp_get_post_terms( $ssi_post->ID, 'post_tag', array( 'fields' => 'slugs' ) );
	sort( $assigned );
	$ssi_assert( $tags === $assigned, 'Label terms: ' . $source . ' => ' . wp_json_encode( $assigned ) );
}
foreach ( array(
	'travel' => 'Travel',
	'food'   => 'Food',
) as $slug => $name ) {
	$ssi_term = get_term_by( 'slug', $slug, 'post_tag' );
	$ssi_assert( $ssi_term instanceof WP_Term && $name === $ssi_term->name, 'Label term exists with its source name: ' . $slug );
}
$listing_sources = array( 'website' . $travel_path, 'website/' . $fixture['food_path'] );
foreach ( $listing_sources as $source ) {
	$ssi_assert( ! isset( $ids[ $source ] ), 'A label listing is not a post or page: ' . $source );
}
$listing_posts = get_posts(
	array(
		'post_type'   => array( 'post', 'page' ),
		'post_status' => 'any',
		'title'       => 'Travel',
		'numberposts' => -1,
	)
);
$ssi_assert( array() === $listing_posts, 'No post or page carries a label listing.' );

$redirects = Static_Site_Importer_Redirection_Materializer::routes( $receipt, $compiled['args'] );
$ssi_assert( is_array( $redirects ), 'Redirect routes must bind: ' . ( is_wp_error( $redirects ) ? $redirects->get_error_code() : '' ) );
foreach ( array_keys( $expected ) as $source ) {
	$from   = '/' . substr( $source, strlen( 'website/' ) );
	$target = get_permalink( (int) $ids[ $source ] );
	$ssi_assert( home_url( $from ) === $target || ( $redirects[ $from ] ?? null ) === $target, 'Old permalink is served directly or redirects to its post: ' . $from );
}
foreach ( array(
	'Travel' => 'travel',
	'Food'   => 'food',
) as $label => $slug ) {
	$ssi_assert( ! is_wp_error( get_term_link( $slug, 'post_tag' ) ), 'The native label archive remains available: ' . $label );
	$ssi_assert( ! isset( $redirects[ '/search/label/' . $label ] ), 'Label redirects cannot claim the WordPress search base: ' . $label );
}
$reported_conflict = false;
foreach ( $receipt['diagnostics'] as $diagnostic ) {
	if ( 'source_route_occupied' === ( $diagnostic['reason_code'] ?? '' ) && '/search/label/Food' === ( $diagnostic['target_path'] ?? '' ) ) {
		$reported_conflict = true;
		break;
	}
}

// Replay front-end requests using the persisted rewrite table and core's main query.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Disposable request replay.
$ssi_request = static function ( string $path ): void {
	$_SERVER['REQUEST_URI']  = wp_parse_url( home_url( $path ), PHP_URL_PATH );
	$_SERVER['PHP_SELF']     = '/index.php';
	$GLOBALS['wp']           = new WP();
	$GLOBALS['wp_the_query'] = new WP_Query();
	$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
	$GLOBALS['wp']->main();
};
// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

$ssi_request( '/search/label/Travel' );
$ssi_assert( is_tag( 'travel' ) && 'travel' === get_queried_object()->slug, 'The declared source route must query the travel tag, not search.' );
$ssi_assert( ! redirect_canonical( home_url( '/search/label/Travel' ), false ), 'The source route must not redirect to its native tag URL.' );

$ssi_request( '/blog/tags/tr%C3%A1vel/' );
$ssi_assert( ! is_404() && is_tag( 'travel' ), 'The captured UTF-8 route must query the travel tag without a declared alias.' );
$ssi_assert( ! redirect_canonical( home_url( '/blog/tags/tr%C3%A1vel/' ), false ), 'The captured UTF-8 route must not redirect to its native tag URL.' );

add_action(
	'pre_get_posts',
	static function ( WP_Query $query ): void {
		if ( $query->is_main_query() && $query->is_tag( 'travel' ) ) {
			$query->set( 'posts_per_archive_page', 1 );
		}
	},
	20
);
$ssi_request( '/search/label/Travel/page/2/' );
$ssi_assert( is_tag( 'travel' ) && is_paged() && 2 === (int) get_query_var( 'paged' ) && ! is_404(), 'The paginated source route must query page two of the travel tag.' );
$ssi_assert( ! redirect_canonical( home_url( '/search/label/Travel/page/2/' ), false ), 'Pagination must stay on the source archive.' );

$ssi_request( '/search/label/Food' );
$ssi_assert( $reported_conflict && is_page( $occupied_page ), 'An occupied source route must keep its owner and report the conflict.' );

$ssi_request( '/search/Travel/' );
$ssi_assert( is_search() && 'Travel' === get_query_var( 's' ), 'An ordinary search must still work.' );
$ssi_request( '/search/label/Undeclared/' );
$ssi_assert( is_search() && 'label/Undeclared' === get_query_var( 's' ), 'Undeclared paths under the same prefix must still be searches.' );
echo 'Content index WordPress store acceptance passed.' . "\n";
