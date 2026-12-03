<?php
/**
 * Plan page types and protected post metadata at the materialization boundary.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PlanWrites;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

$GLOBALS['ssi_plan_extra_post_types'] = array( 'wp_block', 'wp_navigation', 'customize_changeset' );

$cases = array(
	'block.html'      => array( 'wp_block', 'declared', 'page' ),
	'navigation.html' => array( 'wp_navigation', 'inferred', 'page' ),
	'changeset.html'  => array( 'customize_changeset', null, 'page' ),
	'about.html'      => array( 'page', null, 'page' ),
	'article.html'    => array( 'page', null, 'post' ),
);

$files = array( 'index.html' => '<main><h1>Home</h1></main>' );
foreach ( array_keys( $cases ) as $source_path ) {
	$files[ $source_path ] = '<main><h1>' . $source_path . '</h1></main>';
}
$plan = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => $files,
	)
)->toArray()['source_reports']['wordpress_site_plan'];

$allowed_meta = array(
	'_wp_page_template'                      => 'page',
	'_static_site_importer_test_field'       => 'importer metadata',
	'_blocks_engine_reconciliation_identity' => 'producer identity',
	'listing_label'                          => 'Editor\'s pick',
);
$dropped_meta = array(
	'_thumbnail_id' => '42',
	'_ssi_probe'    => 'ignored',
	'_price'        => '10',
);
foreach ( $plan['pages'] as &$document ) {
	$source_path = $document['source_path'];
	if ( ! isset( $cases[ $source_path ] ) ) {
		continue;
	}
	list( $declared, $state ) = $cases[ $source_path ];
	$document['post_type']    = $declared;
	unset( $document['content_decision'] );
	if ( null !== $state ) {
		$document['content_decision'] = array(
			'schema'    => 'blocks-engine/content-decision/v1',
			'state'     => $state,
			'post_type' => $declared,
			'evidence'  => 'inferred' === $state ? array( array( 'source' => 'test' ) ) : array(),
		);
		if ( 'declared' === $state ) {
			$document['content_decision']['provenance'] = 'metadata:post_type';
		}
	}
	if ( 'about.html' !== $source_path ) {
		$document['metadata']['date'] = '2024-03-12T10:00:00Z';
	}
	$document['metadata']['post_meta'] = $allowed_meta + $dropped_meta;
}
unset( $document );
foreach ( $plan['operations'] as &$operation ) {
	if ( 'create_page' === $operation['kind'] && isset( $cases[ $operation['source_path'] ] ) ) {
		$operation['post_type'] = $cases[ $operation['source_path'] ][0];
	}
}
unset( $operation );
// Refresh the bootstrap derived from the plan's custom fields.
$bootstrap = ThemeBootstrap::functionsPhp( $plan['assets'], array(), $plan['template_parts'], $plan['reference_tokens'], $plan['templates'], $plan['pages'], $plan['menus'], false, $plan['theme']['document_roots'] ?? array() );
foreach ( $plan['writes'] as &$write ) {
	if ( 'functions.php' === $write['target_path'] ) {
		$write = PlanWrites::inline( 'theme_bootstrap', 'functions.php', $bootstrap );
	}
}
unset( $write );
$plan['plan_identity'] = WordPressSitePlan::planIdentity( $plan );
$register_plan_blocks( $plan );

$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'page-type-meta-allowlist' ) );
$assert( 'completed' === $receipt['status'], 'plan materializes' );
foreach ( $cases as $source_path => list( $declared, , $expected ) ) {
	$stored_id   = (int) ( $receipt['completed']['pages'][ $source_path ] ?? 0 );
	$actual_type = get_post_type( $stored_id );
	$assert( $expected === $actual_type, $source_path . ' materializes as ' . $expected );
	$stored = $GLOBALS['ssi_plan_posts'][ $stored_id ];
	$assert( ( 'post' === $expected ? '2024-03-12 10:00:00' : '' ) === ( $stored['post_date_gmt'] ?? '' ), $source_path . ' only retains the inferred date on the post' );
	$actual_meta = wp_unslash( $stored['meta_input'] );
	$assert( $allowed_meta === $actual_meta, $source_path . ' passes only allowed metadata to WordPress' );
	$diagnostics = array_filter( $receipt['diagnostics'], static fn( array $row ): bool => ( $row['source_path'] ?? '' ) === $source_path );
	$types       = array_filter( $diagnostics, static fn( array $row ): bool => 'unsupported_plan_page_type' === $row['reason_code'] );
	$fields      = array_filter( $diagnostics, static fn( array $row ): bool => 'protected_plan_post_meta_dropped' === $row['reason_code'] );
	$assert( ( 'page' === $declared ? array() : array( $declared ) ) === array_column( $types, 'post_type' ), $source_path . ' reports unsupported type fallback' );
	$assert( array_keys( $dropped_meta ) === array_column( $fields, 'post_meta_key' ), $source_path . ' reports dropped protected metadata' );
}

echo "Plan page type and meta allowlist smoke passed.\n";
