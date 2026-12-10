<?php
/**
 * Editorial entities, post classification and template assignment.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';

// Section terms have membership evidence without claiming an archive route.
{
	$section_files = array( 'index.html' => '<main><h1>Sections</h1></main>' );
	foreach ( array( 'journal', 'podcast' ) as $section ) {
		foreach ( range( 1, 2 ) as $number ) {
			$section_files[] = array( 'path' => $section . '/post-' . $number . '.html', 'content' => '<article><h1>Post ' . $number . '</h1><p>Section body.</p></article>', 'metadata' => array( 'post_type' => 'post' ) );
		}
	}
	$section_plan = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => $section_files ) )->toArray()['source_reports']['wordpress_site_plan'];
	$section_plan['taxonomy_entities'] = array();
	foreach ( array( 'journal', 'podcast' ) as $section ) {
		$section_plan['taxonomy_entities'][] = array( 'kind' => 'taxonomy_term', 'taxonomy' => 'category', 'slug' => $section, 'name' => ucfirst( $section ), 'evidence' => array( 'membership' => true, 'name' => true ), 'membership_source_paths' => array( $section . '/post-1.html', $section . '/post-2.html' ) );
	}
	$section_markup = '<!-- wp:query {"query":{"postType":"post","inherit":false,"taxQuery":{"category":["{{wordpress-site-plan:term:category:journal}}"]}}} /-->';
	foreach ( $section_plan['pages'] as &$section_page ) {
		if ( 'index.html' === $section_page['source_path'] ) {
			$section_page['canonical_block_markup'] = $section_markup;
			$section_page['content_hash'] = hash( 'sha256', $section_markup );
		}
	}
	unset( $section_page );
	// The pinned producer still requires archives at its resolver boundary;
	// exercise the consumer persistence contract on the prepared state.
	$section_entities = $section_plan['taxonomy_entities'];
	$section_plan['taxonomy_entities'] = array();
	foreach ( array_merge( $section_plan['pages'], $section_plan['templates'], $section_plan['template_parts'] ) as $section_document ) {
		$register_document_blocks( $block_runtime->parseBlocks( (string) ( $section_document['canonical_block_markup'] ?? '' ) ) );
	}
	$section_plan['plan_identity'] = WordPressSitePlan::planIdentity( $section_plan );
	$section_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare( $section_plan, array( 'slug' => 'section-terms', 'defer_materialization_commit' => true ) );
	$section_prepared['plan']['taxonomy_entities'] = $section_entities;
	$section_receipt = ( new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'materialize_prepared_state' ) )->invoke( null, $section_prepared );
	$assert( 'completed' === ( $section_receipt['status'] ?? '' ), 'Archive-less section terms materialize: ' . wp_json_encode( $section_receipt['errors'] ?? array() ) );
	foreach ( array( 'journal', 'podcast' ) as $section ) {
		$section_term = (int) ( term_exists( $section, 'category' )['term_id'] ?? 0 );
		foreach ( range( 1, 2 ) as $number ) {
			$section_post = (int) ( $section_receipt['completed']['pages'][ $section . '/post-' . $number . '.html' ] ?? 0 );
			$assert( $section_term > 0 && array( $section_term ) === ( $GLOBALS['ssi_plan_term_memberships'][ $section_post ]['category'] ?? array() ), 'Each section post belongs to its proven category.' );
		}
	}
	// Re-import with Core's default-category placeholder and destination-owned terms.
	{
		$saved_default = get_option( 'default_category' );
		$default_id = (int) wp_insert_term( 'Site default', 'category' )['term_id'];
		$owner_id = (int) wp_insert_term( 'Destination category', 'category' )['term_id'];
		update_option( 'default_category', $default_id );
		$membership_state = array( 'plan' => array( 'taxonomy_entities' => $section_entities ), 'ordered_pages' => array(), 'source_ids' => $section_receipt['completed']['pages'], 'rollback' => array() );
		$before_memberships = array();
		foreach ( $section_entities as $entity ) {
			foreach ( $entity['membership_source_paths'] as $path ) {
				$id = (int) $membership_state['source_ids'][ $path ];
				$membership_state['ordered_pages'][] = array( 'source_path' => $path );
				$before_memberships[ $id ] = array( $default_id );
				if ( 'journal/post-1.html' === $path ) {
					$before_memberships[ $id ][] = $owner_id;
				}
				wp_set_object_terms( $id, $before_memberships[ $id ], 'category' );
			}
		}
		foreach ( array( 'unproven', 'explicit-default' ) as $path ) {
			$id = wp_insert_post( array( 'post_type' => 'post' ), true );
			$membership_state['source_ids'][ $path ] = $id;
			$membership_state['ordered_pages'][] = array( 'source_path' => $path );
			wp_set_object_terms( $id, array( $default_id ), 'category' );
		}
		$membership_state['plan']['taxonomy_entities'][] = array( 'kind' => 'taxonomy_term', 'taxonomy' => 'category', 'slug' => 'site-default', 'name' => 'Site default', 'evidence' => array( 'membership' => true, 'name' => true ), 'membership_source_paths' => array( 'explicit-default', 'podcast/post-2.html' ) );
		$membership_result = Static_Site_Importer_Editorial_Entity_Materializer::materialize_taxonomy_entities( $membership_state );
		$assert( ! is_wp_error( $membership_result ), 'Default-category membership re-import succeeds.' );
		foreach ( $section_entities as $entity ) {
			foreach ( $entity['membership_source_paths'] as $path ) {
				$id = (int) $membership_state['source_ids'][ $path ];
				$expected = array( (int) term_exists( $entity['slug'], 'category' )['term_id'] );
				if ( 'journal/post-1.html' === $path ) $expected[] = $owner_id;
				if ( 'podcast/post-2.html' === $path ) $expected[] = $default_id;
				$actual = wp_get_object_terms( $id, 'category' );
				sort( $expected );
				sort( $actual );
				$assert( $expected === $actual, 'Section categories replace only an unassigned default, preserving destination-owned categories and explicitly assigned defaults.' );
				$assert( $before_memberships[ $id ] === $membership_state['rollback']['term_memberships'][ $id . ':category' ]['term_ids'], 'Rollback journals the full original category set, including the default.' );
			}
		}
		foreach ( array( 'unproven', 'explicit-default' ) as $path ) {
			$id = (int) $membership_state['source_ids'][ $path ];
			$assert( array( $default_id ) === wp_get_object_terms( $id, 'category' ), 'Posts without another proven category keep the default.' );
			wp_delete_post( $id, true );
		}
		update_option( 'default_category', $saved_default );
		wp_delete_term( $default_id, 'category' );
		wp_delete_term( $owner_id, 'category' );
	}
	$section_content = (string) get_post_field( 'post_content', (int) ( $section_receipt['completed']['pages']['index.html'] ?? 0 ) );
	$assert( str_contains( $section_content, '"category":[' . term_exists( 'journal', 'category' )['term_id'] . ']' ) && ! str_contains( $section_content, '{{wordpress-site-plan:term:' ), 'Section Query Loop persists a bare integer term ID.' );
	Static_Site_Importer_Persistence_Journal::rollback_receipt( $section_receipt, 'section_terms_smoke' );
	$section_plan['taxonomy_entities'] = array();
	$section_plan['plan_identity'] = WordPressSitePlan::planIdentity( $section_plan );
	$section_failure_prepared = Static_Site_Importer_Site_Plan_Preparation::prepare( $section_plan, array( 'slug' => 'unresolved-section-term' ) );
	$section_failure = ( new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'materialize_prepared_state' ) )->invoke( null, $section_failure_prepared );
	$assert( 'completed' !== ( $section_failure['status'] ?? '' ) && str_contains( wp_json_encode( $section_failure ), 'taxonomy_term_reference_unresolved' ), 'Undeclared term references fail import instead of persisting dangling tokens.' );
}

// A non-ASCII term keeps WordPress's percent-encoded slug from the producer.
{
	$files = array( 'index.html' => '<main><h1>Sections</h1></main>' );
	foreach ( array( 'journal', 'चेकलिस्ट' ) as $section ) {
		foreach ( range( 1, 2 ) as $number ) {
			$files[] = array( 'path' => $section . '/post-' . $number . '.html', 'content' => '<article><h1>Post ' . $number . '</h1><p>Section body.</p></article>', 'metadata' => array( 'post_type' => 'post' ) );
		}
	}
	$plan     = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => $files ) )->toArray()['source_reports']['wordpress_site_plan'];
	$entities = array_column( $plan['taxonomy_entities'] ?? array(), null, 'slug' );
	$slug     = strtolower( rawurlencode( 'चेकलिस्ट' ) );
	$assert( isset( $entities[ $slug ] ), 'The producer projects the non-ASCII section as a percent-encoded term slug: ' . wp_json_encode( array_keys( $entities ) ) );
	$state    = array( 'plan' => array( 'taxonomy_entities' => array( array( 'membership_source_paths' => array() ) + $entities[ $slug ] ) ), 'ordered_pages' => array(), 'source_ids' => array(), 'rollback' => array() );
	$result   = Static_Site_Importer_Editorial_Entity_Materializer::materialize_taxonomy_entities( $state );
	$assert( ! is_wp_error( $result ) && term_exists( $slug, 'category' ), 'A percent-encoded term slug materializes: ' . ( is_wp_error( $result ) ? $result->get_error_code() : 'ok' ) );
}

$taxonomy_source_for = static function ( bool $recategorized ): array {
	$members = $recategorized
		? array( 'personal' => array( 1, 3 ), 'work' => array( 2, 3, 4 ) )
		: array( 'personal' => array( 1, 2, 3 ), 'work' => array( 2, 3, 4 ) );
	$files = array( 'index.html' => '<main><h1>Taxonomy test</h1></main>' );
	foreach ( array( 'personal' => 'Personal', 'work' => 'Work' ) as $slug => $name ) {
		$cards = '';
		foreach ( $members[ $slug ] as $index ) {
			$cards .= '<article><h2><a href="/stories/story-' . $index . '">Story ' . $index . '</a></h2><p>Summary ' . $index . '.</p></article>';
		}
		$files[] = array( 'path' => 'archives/' . $slug . '.html', 'content' => '<main><h1>' . $name . '</h1>' . $cards . '</main>', 'metadata' => array( 'route_path' => '/writing/category/' . $slug ) );
	}
	foreach ( range( 1, 4 ) as $index ) {
		$term_links = array();
		foreach ( $members as $slug => $indexes ) if ( in_array( $index, $indexes, true ) ) {
			if ( $recategorized && 2 === $index && 'personal' === $slug ) continue;
			$term_links[] = '<a href="/writing/category/' . $slug . '">' . ucfirst( $slug ) . '</a>';
		}
		$files[] = array( 'path' => 'stories/story-' . $index . '.html', 'content' => '<article><h1>Story ' . $index . '</h1><p>Full story body.</p>' . implode( '', $term_links ) . '</article>', 'metadata' => array( 'post_type' => 'post' ) );
	}
	return array( 'entrypoint' => 'index.html', 'files' => $files );
};
$taxonomy_source = $taxonomy_source_for( false );
$taxonomy_plan = ( new ArtifactCompiler() )->compile( $taxonomy_source )->toArray()['source_reports']['wordpress_site_plan'];
$taxonomy_contract_available = array_key_exists( 'taxonomy_entities', $taxonomy_plan );
if ( $taxonomy_contract_available ) {
$taxonomy_entities = array_column( $taxonomy_plan['taxonomy_entities'], null, 'slug' );
$taxonomy_template = array_values( array_filter( $taxonomy_plan['templates'], static fn( array $row ): bool => 'category-personal' === ( $row['slug'] ?? '' ) ) )[0] ?? array();
foreach ( array_merge( $taxonomy_plan['pages'] ?? array(), $taxonomy_plan['templates'] ?? array(), $taxonomy_plan['template_parts'] ?? array() ) as $taxonomy_document ) {
	if ( ! is_array( $taxonomy_document ) ) {
		continue;
	}
	$register_document_blocks( $block_runtime->parseBlocks( (string) ( $taxonomy_document['canonical_block_markup'] ?? '' ) ) );
}
$assert( 2 === count( $taxonomy_entities ) && array( 'stories/story-1.html', 'stories/story-2.html', 'stories/story-3.html' ) === ( $taxonomy_entities['personal']['membership_source_paths'] ?? null ), 'canonical source analysis emits reciprocal category memberships for both collections' );
$assert( str_contains( (string) ( $taxonomy_template['canonical_block_markup'] ?? '' ), '"inherit":true' ) && str_contains( (string) ( $taxonomy_template['canonical_block_markup'] ?? '' ), '<!-- wp:query-pagination ' ), 'the archive template inherits category query scope and keeps native pagination' );
$taxonomy_saved = array( 'posts' => $GLOBALS['ssi_plan_posts'], 'meta' => $GLOBALS['ssi_plan_meta'], 'options' => $GLOBALS['ssi_plan_options'], 'terms' => $GLOBALS['ssi_plan_terms'], 'memberships' => $GLOBALS['ssi_plan_term_memberships'], 'rewrite_rules' => $GLOBALS['ssi_plan_rewrite_rules'] );
$taxonomy_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $taxonomy_plan, array( 'slug' => 'taxonomy-archive-contract' ) );
$taxonomy_pages = $taxonomy_receipt['completed']['pages'] ?? array();
$taxonomy_first = (int) ( $taxonomy_pages['stories/story-1.html'] ?? 0 );
$taxonomy_second = (int) ( $taxonomy_pages['stories/story-2.html'] ?? 0 );
$personal_term = $GLOBALS['ssi_plan_terms']['category:personal']['term_id'] ?? 0;
$work_term = $GLOBALS['ssi_plan_terms']['category:work']['term_id'] ?? 0;
$assert( 'completed' === ( $taxonomy_receipt['status'] ?? '' ) && ! isset( $taxonomy_pages['archives/personal.html'], $taxonomy_pages['archives/work.html'] ), 'SSI materializes native terms without writing either captured archive as a frozen page: ' . wp_json_encode( array( 'status' => $taxonomy_receipt['status'] ?? null, 'errors' => $taxonomy_receipt['errors'] ?? array(), 'pages' => $taxonomy_pages ) ) );
$assert( $personal_term > 0 && $work_term > 0 && in_array( $personal_term, $GLOBALS['ssi_plan_term_memberships'][ $taxonomy_first ]['category'] ?? array(), true ) && in_array( $work_term, $GLOBALS['ssi_plan_term_memberships'][ $taxonomy_second ]['category'] ?? array(), true ), 'SSI assigns only source-proven memberships to canonical imported posts' );
$assert( '' === (string) ( $GLOBALS['ssi_plan_options']['category_base'] ?? '' ) && array() === $GLOBALS['ssi_plan_rewrite_rules'] && ! isset( $taxonomy_receipt['rollback']['options']['rewrite_rules'] ), 'Taxonomy persistence neither registers nor journals archive rewrites or changes the category base.' );
// The pinned producer may lift a shared article into a dedicated single
// template and assign individual posts to it through `_wp_page_template`.
// The planned page-templates wrapper registers exactly those shipped-and-
// assigned templates for the materialization window; persistence must keep
// every assignment so the incoming theme renders the post through it.
$assigned_templates = array();
foreach ( is_array( $taxonomy_plan['pages'] ?? null ) ? $taxonomy_plan['pages'] : array() as $assigned_page ) {
	$template_slug = is_array( $assigned_page ) ? ( $assigned_page['metadata']['post_meta']['_wp_page_template'] ?? null ) : null;
	if ( is_string( $template_slug ) && '' !== $template_slug && is_string( $assigned_page['source_path'] ?? null ) ) {
		$assigned_templates[ $assigned_page['source_path'] ] = $template_slug;
	}
}
$assigned_templates_persisted = array() !== $assigned_templates;
foreach ( $assigned_templates as $assigned_source => $assigned_slug ) {
	$assigned_post_id = (int) ( $taxonomy_pages[ $assigned_source ] ?? 0 );
	$assigned_templates_persisted = $assigned_templates_persisted && $assigned_post_id > 0
		&& $assigned_slug === ( $GLOBALS['ssi_plan_posts'][ $assigned_post_id ]['meta_input']['_wp_page_template'] ?? null );
}
$assert( $assigned_templates_persisted, 'plan pages assigned a shipped custom template keep their _wp_page_template assignment through materialization' );

// Re-import a post whose old custom template has been retired. Keep
// another shipped assignment in the same plan to exercise both update paths.
$template_reset_plan = $taxonomy_plan;
$template_reset_ids  = array();
foreach ( $template_reset_plan['pages'] as &$template_reset_page ) {
	if ( ! isset( $template_reset_page['metadata']['post_meta']['_wp_page_template'] ) ) {
		continue;
	}
	$template_reset_id = (int) $taxonomy_pages[ $template_reset_page['source_path'] ];
	$template_reset_ids[ $template_reset_id ]                           = $template_reset_page['source_path'];
	$GLOBALS['ssi_plan_meta'][ $template_reset_id ]['_wp_page_template'] = array( 'single-post-article-x' );
	unset( $template_reset_page['metadata']['post_meta']['_wp_page_template'] );
	// One post is enough; leave the other shipped assignments intact.
	break;
}
unset( $template_reset_page );
$template_reset_plan['plan_identity'] = WordPressSitePlan::planIdentity( $template_reset_plan );
$template_reset_receipt               = Static_Site_Importer_Site_Plan_Persistence::materialize( $template_reset_plan, array( 'slug' => 'taxonomy-archive-contract', 'overwrite' => true, 'defer_materialization_commit' => true ) );
$assert( 'completed' === ( $template_reset_receipt['status'] ?? '' ) && array() !== $template_reset_ids, 'Re-import with a retired article template completes: ' . wp_json_encode( $template_reset_receipt['errors'] ?? $template_reset_receipt ) );
foreach ( $template_reset_ids as $template_reset_id => $template_reset_source ) {
	$assert( $template_reset_id === ( $template_reset_receipt['completed']['pages'][ $template_reset_source ] ?? 0 ) && 'default' === ( $GLOBALS['ssi_plan_posts'][ $template_reset_id ]['meta_input']['_wp_page_template'] ?? null ) && 'default' === ( $GLOBALS['ssi_plan_posts'][ $template_reset_id ]['page_template'] ?? null ), 'Re-import updates the existing post with an explicit default template instead of its stale assignment.' );
}
foreach ( $assigned_templates as $assigned_source => $assigned_slug ) {
	$assigned_post_id = (int) ( $template_reset_receipt['completed']['pages'][ $assigned_source ] ?? 0 );
	if ( ! isset( $template_reset_ids[ $assigned_post_id ] ) ) {
		$assert( $assigned_slug === ( $GLOBALS['ssi_plan_posts'][ $assigned_post_id ]['meta_input']['_wp_page_template'] ?? null ), 'Re-import retains an explicitly assigned shipped template.' );
	}
}
$template_reset_rollback = Static_Site_Importer_Persistence_Journal::rollback_receipt( $template_reset_receipt, 'template_reset_smoke' );
foreach ( $template_reset_ids as $template_reset_id => $template_reset_source ) {
	$assert( array( 'single-post-article-x' ) === get_post_meta( $template_reset_id, '_wp_page_template', false ), 'Rollback restores the previous template assignment.' );
}
$owner_term = wp_insert_term( 'Owner selected', 'category', array( 'slug' => 'owner-selected' ) );
wp_set_object_terms( $taxonomy_second, array( $personal_term, $work_term, (int) $owner_term['term_id'] ), 'category', false );
$recategorized_plan = ( new ArtifactCompiler() )->compile( $taxonomy_source_for( true ) )->toArray()['source_reports']['wordpress_site_plan'];
$recategorized_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $recategorized_plan, array( 'slug' => 'taxonomy-archive-contract', 'overwrite' => true ) );
$personal_after = wp_get_object_terms( $taxonomy_second, 'category', array( 'fields' => 'ids' ) );
$assert( 'completed' === ( $recategorized_receipt['status'] ?? '' ) && ! in_array( $personal_term, $personal_after, true ) && in_array( $work_term, $personal_after, true ) && in_array( (int) $owner_term['term_id'], $personal_after, true ), 'Reimport recategorization moves only importer-owned membership and preserves a destination-owned category.' );
$GLOBALS['ssi_plan_posts'][ 99001 ] = array( 'post_type' => 'page', 'post_name' => 'writing/category/personal', 'post_status' => 'publish' );
$before_conflict_inserts = $GLOBALS['ssi_plan_insert_calls'];
$archive_conflict = Static_Site_Importer_Site_Plan_Preparation::prepare( $recategorized_plan, array( 'slug' => 'taxonomy-archive-owner-conflict' ) );
$assert( 'rejected' === ( $archive_conflict['status'] ?? '' ) && 'taxonomy_archive_route_conflict' === ( $archive_conflict['receipt']['diagnostics'][0]['reason_code'] ?? '' ) && $before_conflict_inserts === $GLOBALS['ssi_plan_insert_calls'], 'A destination-owned page route blocks archive takeover before post writes.' );
unset( $GLOBALS['ssi_plan_posts'][ 99001 ] );
// Current plans carry no page for a native archive document; the entity alone
// drives conflict checks and retirement of a page left by an earlier import.
$plan_page_sources = array_column( $recategorized_plan['pages'] ?? array(), 'source_path' );
$assert( ! in_array( 'archives/personal.html', $plan_page_sources, true ) && 'archives/personal.html' === ( array_column( $recategorized_plan['taxonomy_entities'], null, 'slug' )['personal']['archive']['source_path'] ?? '' ), 'The pinned producer emits the archive as a taxonomy entity without a plan page.' );
$earlier_archive_identity = WordPressSitePlan::identity( 'page', 'archives/personal.html', '/writing/category/personal' );
$GLOBALS['ssi_plan_posts'][ 99002 ] = array( 'post_type' => 'page', 'post_name' => 'writing/category/personal', 'post_status' => 'publish' );
$GLOBALS['ssi_plan_meta'][ 99002 ] = array( '_static_site_importer_reconciliation_identity' => $earlier_archive_identity, '_blocks_engine_reconciliation_identity' => $earlier_archive_identity );
$retirement_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $recategorized_plan, array( 'slug' => 'taxonomy-archive-contract', 'overwrite' => true ) );
$retirement_skips = array_values( array_filter( $retirement_receipt['skipped_targets'] ?? array(), static fn( $row ): bool => is_array( $row ) && 'native_taxonomy_archive' === ( $row['reason'] ?? '' ) && 'archives/personal.html' === ( $row['source_path'] ?? '' ) ) );
$assert( 'completed' === ( $retirement_receipt['status'] ?? '' ) && 'draft' === get_post_status( 99002 ) && ! metadata_exists( 'post', 99002, '_static_site_importer_reconciliation_identity' ) && ! metadata_exists( 'post', 99002, '_blocks_engine_reconciliation_identity' ) && 1 === count( $retirement_skips ) && in_array( 99002, array_column( $retirement_receipt['wordpress'] ?? array(), 'id' ), true ), 'Re-import retires an earlier archive page found by entity identity to draft and records the native archive skip: ' . wp_json_encode( array( 'status' => $retirement_receipt['status'] ?? null, 'errors' => $retirement_receipt['errors'] ?? array(), 'skipped' => $retirement_receipt['skipped_targets'] ?? null, 'post' => $GLOBALS['ssi_plan_posts'][ 99002 ] ) ) );
$assert( '/category/personal/' === ( $retirement_skips[0]['wordpress_route'] ?? null ), 'The native taxonomy archive skip records the WordPress link path with its trailing slash.' );
unset( $GLOBALS['ssi_plan_posts'][ 99002 ], $GLOBALS['ssi_plan_meta'][ 99002 ] );
$author_source = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html' => '<main><h1>Author test</h1></main>',
		array( 'path' => 'author/jane.html', 'content' => '<main><h1>Jane Doe</h1><article><h2><a href="/stories/jane-story">Jane story</a></h2></article></main>', 'metadata' => array( 'route_path' => '/author/jane' ) ),
		array( 'path' => 'stories/jane-story.html', 'content' => '<article><h1>Jane story</h1><p>Body.</p><a href="/author/jane">Jane Doe</a></article>', 'metadata' => array( 'post_type' => 'post' ) ),
	),
);
$author_plan = ( new ArtifactCompiler() )->compile( $author_source )->toArray()['source_reports']['wordpress_site_plan'];
foreach ( array_merge( $author_plan['pages'] ?? array(), $author_plan['templates'] ?? array(), $author_plan['template_parts'] ?? array() ) as $author_document ) {
	if ( is_array( $author_document ) ) {
		$register_document_blocks( $block_runtime->parseBlocks( (string) ( $author_document['canonical_block_markup'] ?? '' ) ) );
	}
}
$author_entity = $author_plan['author_entities'][0] ?? array();
$assert( '/author/jane' === ( $author_entity['archive']['source_route'] ?? '' ) && ! in_array( (string) ( $author_entity['archive']['source_path'] ?? '' ), array_column( $author_plan['pages'] ?? array(), 'source_path' ), true ), 'The pinned producer emits the author archive as an entity without a plan page: ' . wp_json_encode( array( 'authors' => $author_plan['author_entities'] ?? null, 'pages' => array_column( $author_plan['pages'] ?? array(), 'source_path' ) ) ) );
$GLOBALS['ssi_plan_posts'][ 99003 ] = array( 'post_type' => 'page', 'post_name' => 'author/jane', 'post_status' => 'publish' );
$before_author_conflict_inserts = $GLOBALS['ssi_plan_insert_calls'];
$author_conflict = Static_Site_Importer_Site_Plan_Preparation::prepare( $author_plan, array( 'slug' => 'author-archive-owner-conflict' ) );
$assert( 'rejected' === ( $author_conflict['status'] ?? '' ) && 'author_archive_route_conflict' === ( $author_conflict['receipt']['diagnostics'][0]['reason_code'] ?? '' ) && $before_author_conflict_inserts === $GLOBALS['ssi_plan_insert_calls'], 'A destination-owned page at an author archive route rejects the import before post writes: ' . wp_json_encode( $author_conflict['receipt']['diagnostics'] ?? $author_conflict ) );
unset( $GLOBALS['ssi_plan_posts'][ 99003 ] );
foreach ( array_diff( array_keys( $GLOBALS['ssi_plan_posts'] ), array_keys( $taxonomy_saved['posts'] ) ) as $created_id ) wp_delete_post( (int) $created_id, true );
$GLOBALS['ssi_plan_posts'] = $taxonomy_saved['posts'];
$GLOBALS['ssi_plan_meta'] = $taxonomy_saved['meta'];
$GLOBALS['ssi_plan_options'] = $taxonomy_saved['options'];
$GLOBALS['ssi_plan_terms'] = $taxonomy_saved['terms'];
$GLOBALS['ssi_plan_term_memberships'] = $taxonomy_saved['memberships'];
$GLOBALS['ssi_plan_rewrite_rules'] = $taxonomy_saved['rewrite_rules'];
$rollback_taxonomy_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $taxonomy_plan, array( 'slug' => 'taxonomy-archive-rollback', 'defer_materialization_commit' => true ) );
$rollback_taxonomy_term_ids = array_column( $rollback_taxonomy_receipt['completed']['taxonomy_entities'] ?? array(), 'term_id' );
$rollback_taxonomy_result = Static_Site_Importer_Persistence_Journal::rollback_receipt( $rollback_taxonomy_receipt, 'taxonomy_rollback_smoke' );
$taxonomy_terms_remaining = array_filter( $GLOBALS['ssi_plan_terms'], static fn( array $term ): bool => in_array( $term['term_id'], $rollback_taxonomy_term_ids, true ) );
$assert( 'completed' === ( $rollback_taxonomy_receipt['status'] ?? '' ) && 'rolled_back' === ( $rollback_taxonomy_result['rollback']['status'] ?? '' ) && array() === $taxonomy_terms_remaining && array() === $GLOBALS['ssi_plan_rewrite_rules'] && ! is_file( $GLOBALS['ssi_plan_root'] . '/taxonomy-archive-rollback/templates/category-personal.html' ), 'Rollback removes transaction-owned terms, memberships, posts, and files without introducing archive rules.' );
} else {
	fwrite( STDERR, "SKIP paired taxonomy consumer smoke: installed Blocks Engine release does not expose taxonomy_entities; run with BLOCKS_ENGINE_PHP_TRANSFORMER_ROOT pointing at the linked producer candidate.\n" );
}

$GLOBALS['ssi_plan_user_id'] = 23;
$importer_plan               = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => '<main><h1>Importer authored</h1></main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$importer_receipt            = Static_Site_Importer_Site_Plan_Persistence::materialize( $importer_plan, array( 'slug' => 'importer-author-plan' ) );
$importer_id                 = (int) ( ( $importer_receipt['completed']['pages'] ?? array() )['index.html'] ?? 0 );
$assert( 'completed' === ( $importer_receipt['status'] ?? '' ) && 23 === (int) ( $GLOBALS['ssi_plan_posts'][ $importer_id ]['post_author'] ?? 0 ) && false !== get_userdata( 23 ), 'imported page is authored by the user performing the import' );

$GLOBALS['ssi_plan_user_id'] = 0;
$anonymous_plan              = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => '<main><h1>Anonymous import</h1></main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$anonymous_receipt           = Static_Site_Importer_Site_Plan_Persistence::materialize( $anonymous_plan, array( 'slug' => 'anonymous-author-plan' ) );
$anonymous_id                = (int) ( ( $anonymous_receipt['completed']['pages'] ?? array() )['index.html'] ?? 0 );
$anonymous_author            = (int) ( $GLOBALS['ssi_plan_posts'][ $anonymous_id ]['post_author'] ?? 0 );
$assert( 'completed' === ( $anonymous_receipt['status'] ?? '' ) && $anonymous_author > 0 && false !== get_userdata( $anonymous_author ), 'import without a current user still stores a resolvable author rather than 0' );
$GLOBALS['ssi_plan_user_id'] = 1;

$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$classify_artifact         = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'               => '<main><h1>Home</h1></main>',
		'blog/hello.html'          => '<html><head><meta property="article:published_time" content="2024-03-12T10:00:00Z"></head><body><main><h1>Hello</h1></main></body></html>',
		'2024/03/dated-post.html'  => '<main><h1>Dated by URL</h1></main>',
		'blog/about-the-blog.html' => '<main><h1>About the blog</h1></main>',
	),
);
$classify_plan             = ( new ArtifactCompiler() )->compile( $classify_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$classify_receipt          = Static_Site_Importer_Site_Plan_Persistence::materialize( $classify_plan, array( 'slug' => 'classify-plan' ) );
$classify_ids              = $classify_receipt['completed']['pages'] ?? array();
$home_id                   = (int) ( $classify_ids['index.html'] ?? 0 );
$post_id                   = (int) ( $classify_ids['blog/hello.html'] ?? 0 );
$url_dated_id              = (int) ( $classify_ids['2024/03/dated-post.html'] ?? 0 );
$blog_about_id             = (int) ( $classify_ids['blog/about-the-blog.html'] ?? 0 );
$assert( 'page' === ( $GLOBALS['ssi_plan_posts'][ $home_id ]['post_type'] ?? null ), 'undated entrypoint stays a page by default' );
$assert( 'post' === ( $GLOBALS['ssi_plan_posts'][ $post_id ]['post_type'] ?? null ) && '2024-03-12 10:00:00' === ( $GLOBALS['ssi_plan_posts'][ $post_id ]['post_date_gmt'] ?? null ), 'dated article meta classifies a document as a post with its publish date stored as GMT' );
$assert( 'post' === ( $GLOBALS['ssi_plan_posts'][ $url_dated_id ]['post_type'] ?? null ), 'hierarchical YYYY/MM route classifies a document as a post' );
$assert( 'page' === ( $GLOBALS['ssi_plan_posts'][ $blog_about_id ]['post_type'] ?? null ), 'a post-like URL without date evidence stays a page' );
$assert( 0 === ( $GLOBALS['ssi_plan_posts'][ $post_id ]['post_parent'] ?? -1 ), 'a dated post does not inherit the synthetic page ancestor as post_parent' );

// Re-import the same plan without resetting the post store: reconciliation
// must reuse existing rows and keep both count and post types stable.
$classify_repeat = Static_Site_Importer_Site_Plan_Persistence::materialize( $classify_plan, array( 'slug' => 'classify-plan' ) );
$assert( 'completed' === $classify_repeat['status'] && count( $classify_ids ) === count( $classify_repeat['completed']['pages'] ?? array() ), 'classification re-import completes with the same page count' );
foreach ( array( 'index.html', 'blog/hello.html', '2024/03/dated-post.html', 'blog/about-the-blog.html' ) as $real_source ) {
	$id            = (int) ( $classify_ids[ $real_source ] ?? 0 );
	$expected_type = in_array( $real_source, array( 'blog/hello.html', '2024/03/dated-post.html' ), true ) ? 'post' : 'page';
	$repeat_id     = (int) ( $classify_repeat['completed']['pages'][ $real_source ] ?? 0 );
	// Synthetic compiler route pages are recreated on re-import; only the
	// real source documents must reuse the same post id.
	$assert( $id === $repeat_id && $expected_type === ( $GLOBALS['ssi_plan_posts'][ $id ]['post_type'] ?? null ), 'classification re-import reuses real document post ids with stable post types' );
}

// The classifier emits UTC, so a non-UTC PHP timezone must not shift the
// value written to post_date_gmt. Run the same dated meta through a non-UTC
// timezone and restore it before the next scenario.
$previous_tz = date_default_timezone_get();
date_default_timezone_set( 'America/New_York' );
$tz_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'        => '<main><h1>Home</h1></main>',
		'essays/dated.html' => '<html><head><meta property="article:published_time" content="2024-03-12T10:00:00Z"></head><body><main><h1>Dated</h1></main></body></html>',
	),
);
$tz_plan     = ( new ArtifactCompiler() )->compile( $tz_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$tz_receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize( $tz_plan, array( 'slug' => 'tz-plan' ) );
$tz_id       = (int) ( ( $tz_receipt['completed']['pages'] ?? array() )['essays/dated.html'] ?? 0 );
// post_date is site-local and wp_insert_post derives it from post_date_gmt;
// the standalone stub stores the array verbatim, so only the UTC storage value
// is asserted here. The runtime smoke covers the local-time derivation.
$assert( '2024-03-12 10:00:00' === ( $GLOBALS['ssi_plan_posts'][ $tz_id ]['post_date_gmt'] ?? null ), 'non-UTC timezone does not shift the detected publish date stored as GMT' );
date_default_timezone_set( $previous_tz );

// Authored excerpts are a distinct native field and never a clipped copy of
// post_content. The stub retains slashed insertion bytes; runtime proof also
// checks WordPress's persisted field and the actual core/post-excerpt render.
$source_excerpt = "Author's description " . str_repeat( 'complete summary ', 70 );
$excerpt_page   = array(
	'post_type' => 'post',
	'parent_source_path' => '',
	'title' => 'Excerpt ownership',
	'slug' => 'excerpt-ownership',
	'resolved_block_markup' => '<!-- wp:paragraph --><p>Entire independent article.</p><!-- /wp:paragraph -->',
	'metadata' => array( 'excerpt' => $source_excerpt, 'post_meta' => array( 'blocks_engine_listing_labels_test' => '<a href="/topic/">Owner\'s topic</a>' ) ),
);
$excerpt_id     = Static_Site_Importer_Site_Plan_Persistence::materialize_page( $excerpt_page, array() );
$assert( is_int( $excerpt_id ) && wp_slash( $source_excerpt ) === ( $GLOBALS['ssi_plan_posts'][ $excerpt_id ]['post_excerpt'] ?? null ), 'source-backed excerpt persists in its native field without a character or word truncation' );
$assert( str_contains( $GLOBALS['ssi_plan_posts'][ $excerpt_id ]['post_content'] ?? '', 'Entire independent article.' ), 'excerpt persistence retains independent full article content' );
$assert( wp_slash( '<a href="/topic/">Owner\'s topic</a>' ) === ( $GLOBALS['ssi_plan_posts'][ $excerpt_id ]['meta_input']['blocks_engine_listing_labels_test'] ?? null ), 'source-backed binding fields use native post metadata insertion with correct slashing' );
$excerpt_page['metadata']['excerpt'] = array( 'invalid' );
$excerpt_error                       = Static_Site_Importer_Site_Plan_Persistence::materialize_page( $excerpt_page, array() );
$assert( is_wp_error( $excerpt_error ) && 'invalid_source_excerpt' === $excerpt_error->get_error_code(), 'malformed source excerpt is rejected before insertion' );

// A page first imported undated, then re-imported with a date signal: the
// reconciliation identity is stable across post types, so the existing row is
// reused and reclassified as a post rather than duplicated.
$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$reclassify_artifact       = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'      => '<main><h1>Home</h1></main>',
		'notes/post.html' => '<main><h1>Essay</h1></main>',
	),
);
$reclassify_plan           = ( new ArtifactCompiler() )->compile( $reclassify_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$reclassify_first          = Static_Site_Importer_Site_Plan_Persistence::materialize( $reclassify_plan, array( 'slug' => 'reclassify-plan' ) );
$first_id                  = (int) ( ( $reclassify_first['completed']['pages'] ?? array() )['notes/post.html'] ?? 0 );
$assert( 'page' === ( $GLOBALS['ssi_plan_posts'][ $first_id ]['post_type'] ?? null ), 'undated document imports as a page before reclassification' );
$reclassify_plan['pages']         = array_map(
	static function ( array $page ): array {
		if ( 'notes/post.html' === $page['source_path'] ) {
			// The plan validator requires each meta row order to match its index.
			$page['document_metadata']['meta'][] = array(
				'order'     => count( $page['document_metadata']['meta'] ),
				'placement' => 'head',
				'property'  => 'article:published_time',
				'content'   => '2024-06-01T08:00:00Z',
			);
		}
		return $page;
	},
	$reclassify_plan['pages']
);
$reclassify_plan['plan_identity'] = WordPressSitePlan::planIdentity( $reclassify_plan );
$reclassify_second                = Static_Site_Importer_Site_Plan_Persistence::materialize( $reclassify_plan, array( 'slug' => 'reclassify-plan' ) );
$second_id                        = (int) ( ( $reclassify_second['completed']['pages'] ?? array() )['notes/post.html'] ?? 0 );
$assert( $first_id === $second_id && 'post' === ( $GLOBALS['ssi_plan_posts'][ $second_id ]['post_type'] ?? null ) && '2024-06-01 08:00:00' === ( $GLOBALS['ssi_plan_posts'][ $second_id ]['post_date_gmt'] ?? null ), 'page-to-post reclassification reuses the existing post and updates its type and date' );

$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$parented_artifact         = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'            => '<main><h1>Home</h1></main>',
		'about/index.html'      => '<main><h1>About</h1></main>',
		'about/blog/index.html' => '<html><head><meta property="article:published_time" content="2024-01-05T08:00:00Z"></head><body><main><h1>Blog</h1></main></body></html>',
	),
);
$parented_plan             = ( new ArtifactCompiler() )->compile( $parented_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$parented_receipt          = Static_Site_Importer_Site_Plan_Persistence::materialize( $parented_plan, array( 'slug' => 'parented-plan' ) );
$parented_ids              = $parented_receipt['completed']['pages'] ?? array();
$parented_blog_id          = (int) ( $parented_ids['about/blog/index.html'] ?? 0 );
$assert( 'post' === ( $GLOBALS['ssi_plan_posts'][ $parented_blog_id ]['post_type'] ?? null ), 'a dated article nested under a page hierarchy still classifies as a post' );

$GLOBALS['ssi_plan_posts'] = array();
$GLOBALS['ssi_plan_meta']  = array();
$explicit_artifact         = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'     => '<main><h1>Home</h1></main>',
		'notes/ideas.md' => "---\ntitle: Ideas\ntype: post\n---\n\n# Ideas\nBody",
	),
);
$explicit_plan             = ( new ArtifactCompiler() )->compile( $explicit_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$explicit_receipt          = Static_Site_Importer_Site_Plan_Persistence::materialize( $explicit_plan, array( 'slug' => 'explicit-plan' ) );
$explicit_ids              = $explicit_receipt['completed']['pages'] ?? array();
$ideas_id                  = (int) ( $explicit_ids['notes/ideas.md'] ?? 0 );
$assert( 'post' === ( $GLOBALS['ssi_plan_posts'][ $ideas_id ]['post_type'] ?? null ), 'explicit markdown frontmatter post_type overrides signal-free detection' );

$declared_page = Static_Site_Importer_Document_Type_Classifier::classify(
	array(
		'post_type'         => 'page',
		'content_decision'  => array(
			'schema'     => 'blocks-engine/content-decision/v1',
			'state'      => 'declared',
			'post_type'  => 'page',
			'provenance' => 'frontmatter:type',
			'evidence'   => array(),
		),
		'document_metadata' => array(
			'meta' => array(
				array(
					'property' => 'article:published_time',
					'content'  => '2024-03-12T10:00:00Z',
				),
			),
		),
		'route'             => array( 'path' => '/2024/03/stays-page' ),
	)
);
$assert( 'page' === $declared_page['post_type'] && 'producer_declared' === $declared_page['signal'], 'declared producer page wins over dated consumer inference' );

$inferred_post = Static_Site_Importer_Document_Type_Classifier::classify(
	array(
		'post_type'             => 'post',
		'publication_timestamp' => '2024-03-12T10:00:00Z',
		'content_decision'      => array(
			'schema'    => 'blocks-engine/content-decision/v1',
			'state'     => 'inferred',
			'post_type' => 'post',
			'evidence'  => array(
				array(
					'source'                => 'meta:article:published_time',
					'publication_timestamp' => '2024-03-12T10:00:00Z',
				),
			),
		),
		'route'                 => array( 'path' => '/blog/hello' ),
	)
);
$assert( 'post' === $inferred_post['post_type'] && 'producer_inferred' === $inferred_post['signal'] && '2024-03-12 10:00:00' === $inferred_post['date'], 'inferred producer post_type and publication timestamp win' );

$defaulted_dated = Static_Site_Importer_Document_Type_Classifier::classify(
	array(
		'post_type'         => 'page',
		'content_decision'  => array(
			'schema'    => 'blocks-engine/content-decision/v1',
			'state'     => 'defaulted',
			'post_type' => 'page',
			'evidence'  => array(),
		),
		'document_metadata' => array(
			'meta' => array(
				array(
					'property' => 'article:published_time',
					'content'  => '2024-03-12T10:00:00Z',
				),
			),
		),
		'route'             => array( 'path' => '/notes/hello' ),
	)
);
$assert( 'post' === $defaulted_dated['post_type'] && 'dated_meta' === $defaulted_dated['signal'] && '2024-03-12 10:00:00' === $defaulted_dated['date'], 'defaulted producer page still infers dated meta as a post' );

$defaulted_route = Static_Site_Importer_Document_Type_Classifier::classify(
	array(
		'post_type'        => 'page',
		'content_decision' => array(
			'schema'    => 'blocks-engine/content-decision/v1',
			'state'     => 'defaulted',
			'post_type' => 'page',
			'evidence'  => array(),
		),
		'route'            => array( 'path' => '/2024/03/dated-post' ),
	)
);
$assert( 'post' === $defaulted_route['post_type'] && 'dated_route' === $defaulted_route['signal'], 'defaulted producer page still infers a dated route as a post' );

// Author attribution never refuses an import: memberships that did not
// materialize as a post or page, or that another author already owns, are
// dropped with a diagnostic, and an entity that breaks the contract is skipped.
{
	if ( ! function_exists( 'get_users' ) ) {
		function get_users( array $args ): array {
			$found = array_keys( $GLOBALS['ssi_author_user_meta'] ?? array(), $args['meta_value'] ?? null, true );
			return array_slice( $found, 0, (int) ( $args['number'] ?? 1 ) );
		}
		function wp_insert_user( array $data ) {
			$GLOBALS['ssi_author_next_user'] = ( $GLOBALS['ssi_author_next_user'] ?? 500 ) + 1;
			$GLOBALS['ssi_author_inserted'][ $GLOBALS['ssi_author_next_user'] ] = $data;
			return $GLOBALS['ssi_author_next_user'];
		}
		function add_user_meta( int $user_id, string $key, $value, bool $unique = false ): bool {
			$GLOBALS['ssi_author_user_meta'][ $user_id ] = $value;
			return true;
		}
		function wp_generate_password(): string {
			return 'generated-password';
		}
		function sanitize_user( string $login, bool $strict = false ): string {
			return $login;
		}
	}
	function get_author_posts_url( int $user_id ): string {
		return home_url( '/contributors/' . $GLOBALS['ssi_author_inserted'][ $user_id ]['user_nicename'] . '/' );
	}
	if ( $taxonomy_contract_available ) {
		$author_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $author_plan, array( 'slug' => 'author-archive-contract' ) );
		$author_skip    = array_column( $author_receipt['skipped_targets'] ?? array(), null, 'source_path' )['author/jane.html'] ?? array();
		$assert( 'completed' === ( $author_receipt['status'] ?? '' ) && 'native_author_archive' === ( $author_skip['reason'] ?? '' ) && '/contributors/jane/' === ( $author_skip['wordpress_route'] ?? null ), 'The native author archive skip records the WordPress link path, including the destination author base: ' . wp_json_encode( $author_receipt['errors'] ?? array() ) );
	}
	$byline = static fn( string $slug, array $paths ): array => array(
		'kind'                    => 'author',
		'slug'                    => $slug,
		'name'                    => ucfirst( $slug ),
		'membership_source_paths' => $paths,
		'evidence'                => array( 'membership' => true, 'name' => true ),
	);
	$author_pages = array(
		array( 'source_path' => 'blog/story.html', 'post_type' => 'post' ),
		array( 'source_path' => 'about.html', 'post_type' => 'page' ),
		array( 'source_path' => 'products/hat.html', 'post_type' => 'product' ),
		array( 'source_path' => 'shop.html', 'post_type' => 'page', 'skip_materialization' => true, 'provider_owned' => true ),
	);
	$author_cases = array(
		'unmaterialized'  => array(
			'entities'    => array( $byline( 'ada', array( 'about.html', 'blog/story.html', 'products/hat.html', 'shop.html' ) ) ),
			'mapping'     => array( 'about.html' => 'ada', 'blog/story.html' => 'ada' ),
			'diagnostics' => array(
				array( 'author_membership_unmaterialized', 'ada', 'products/hat.html', 'post_type_product' ),
				array( 'author_membership_unmaterialized', 'ada', 'shop.html', 'provider_owned' ),
			),
			'applied'     => array( 'ada' => array( 'about.html', 'blog/story.html' ) ),
		),
		'duplicate'       => array(
			'entities'    => array( $byline( 'ada', array( 'blog/story.html' ) ), $byline( 'grace', array( 'about.html', 'blog/story.html' ) ) ),
			'mapping'     => array( 'blog/story.html' => 'ada', 'about.html' => 'grace' ),
			'diagnostics' => array( array( 'author_membership_duplicate', 'grace', 'blog/story.html', null ) ),
			'applied'     => array( 'ada' => array( 'blog/story.html' ), 'grace' => array( 'about.html' ) ),
		),
		'contract'        => array(
			'entities'    => array( array_merge( $byline( 'ada', array( 'blog/story.html' ) ), array( 'evidence' => array( 'name' => true ) ) ), $byline( 'grace', array( 'about.html' ) ) ),
			'mapping'     => array( 'about.html' => 'grace' ),
			'diagnostics' => array( array( 'author_entity_contract_invalid', 'ada', null, null ) ),
			'applied'     => array( 'grace' => array( 'about.html' ) ),
		),
		'nothing_remains' => array(
			'entities'    => array( $byline( 'ada', array( 'products/hat.html' ) ) ),
			'mapping'     => array(),
			'diagnostics' => array( array( 'author_membership_unmaterialized', 'ada', 'products/hat.html', 'post_type_product' ) ),
			'applied'     => array(),
		),
	);
	foreach ( $author_cases as $case_name => $case ) {
		$GLOBALS['ssi_author_user_meta'] = array();
		$GLOBALS['ssi_author_inserted']  = array();
		$author_state                    = array(
			'plan'          => array( 'author_entities' => $case['entities'] ),
			'ordered_pages' => $author_pages,
			'diagnostics'   => array(),
			'rollback'      => array(),
			'args'          => array( 'artifact_provenance' => array( 'source_url' => 'https://source.example/' ) ),
		);
		$author_mapping = Static_Site_Importer_Editorial_Entity_Materializer::materialize_author_entities( $author_state );
		$assert( ! is_wp_error( $author_mapping ), 'Author case ' . $case_name . ' never fails the import: ' . ( is_wp_error( $author_mapping ) ? $author_mapping->get_error_code() : '' ) );
		$slugs_by_user = array_column( $author_state['applied']['author_entities'] ?? array(), 'slug', 'user_id' );
		$assert( $case['mapping'] === array_map( static fn( $user_id ) => $slugs_by_user[ $user_id ] ?? '', $author_mapping ), 'Author case ' . $case_name . ' keeps valid memberships: ' . wp_json_encode( $author_mapping ) );
		$diagnostics = array_map( static fn( array $row ): array => array( $row['reason_code'], $row['slug'], $row['source_path'] ?? null, $row['reason'] ?? null ), $author_state['diagnostics'] );
		$assert( $case['diagnostics'] === $diagnostics, 'Author case ' . $case_name . ' reports each dropped membership: ' . wp_json_encode( $author_state['diagnostics'] ) );
		$applied = array_column( $author_state['applied']['author_entities'] ?? array(), 'membership_source_paths', 'slug' );
		$assert( $case['applied'] === $applied && count( $case['applied'] ) === count( $GLOBALS['ssi_author_inserted'] ) && array( 'created' ) === array_values( array_unique( array_column( $author_state['applied']['author_entities'] ?? array( array( 'status' => 'created' ) ), 'status' ) ) ), 'Author case ' . $case_name . ' still creates its users: ' . wp_json_encode( $author_state['applied'] ?? array() ) );
	}
}

echo "Site plan materializer editorial smoke passed.\n";
