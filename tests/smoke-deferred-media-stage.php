<?php
/**
 * Capture intake and resumable media stage end-to-end smoke.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require_once dirname( __DIR__ ) . '/static-site-importer.php';
require_once dirname( __DIR__ ) . '/includes/cli.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$assert = static function ( $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$root = realpath( sys_get_temp_dir() ) . '/ssi-deferred-' . wp_generate_password( 8, false, false );
$slug = strtolower( basename( $root ) );
wp_mkdir_p( $root . '/website' );
$entries = array();
$html = '<html><body><main><h1>Deferred capture</h1>';
$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAIAAAAC64paAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAG0lEQVQ4jWP8z0A+YKJA76jmUc2jmkc1U0EzACKcASfaaIZkAAAAAElFTkSuQmCC' );
foreach ( array( 'a', 'b', 'c', 'missing' ) as $name ) {
	$path = 'deferred-media/' . $name . '/image.png';
	$entries[] = array( 'path' => $path, 'status' => 'missing' === $name ? 'failed' : 'done', 'url' => 'https://source.example/' . $name . '.png', 'originalUrl' => 'https://source.example/' . $name . '.png' );
	$html .= '<img src="' . $path . '" alt="' . $name . '">';
	if ( 'missing' !== $name ) {
		wp_mkdir_p( dirname( $root . '/website/' . $path ) );
		file_put_contents( $root . '/website/' . $path, $png . str_repeat( "\0", 4096 ) );
	}
}

$invalid_urls    = array(
	'https://source.example/a.png" alt=',
	"https://source.example/a'.png",
	'https://source.example/a<.png',
	'https://source.example/a>.png',
	'https://source.example/a`.png',
	"https://source.example/a\t.png",
	'https://source.example/a .png',
	'https:///a.png',
	'https://invalid..example/a.png',
	'ftp://source.example/a.png',
);
$invalid_entries = array();
foreach ( $invalid_urls as $index => $url ) {
	$invalid_path                     = 'deferred-media/invalid-' . $index . '/image.png';
	$invalid_entries[ $invalid_path ] = array(
		'path'   => $invalid_path,
		'status' => 'done',
		'url'    => $url,
	);
}
$entries = array_merge( $entries, array_values( $invalid_entries ) );
$html .= '</main></body></html>';
file_put_contents( $root . '/media-queue.json', wp_json_encode( array( 'schema' => 'data-liberation-agent/media-queue/v1', 'entries' => $entries ) ) );
file_put_contents( $root . '/website/index.html', $html );
$receipt = null;
try {
	$queue = Static_Site_Importer_Deferred_Media_Stage::queue( $root );
	$assert( 4 === count( $queue ), 'Only entries with valid HTTP(S) URLs enter the queue.' );
	foreach ( $invalid_entries as $invalid_path => $entry ) {
		$reference = '<img src="' . $invalid_path . '" alt="Unchanged">';
		$assert( Static_Site_Importer_Deferred_Media_Stage::source_references( $reference, array( $invalid_path => $entry ) ) === $reference, 'Invalid source URLs leave the original reference intact.' );
	}
	$limit_filter = static function ( array $limits ): array {
		$limits['max_media_total_bytes'] = 1024;
		return $limits;
	};
	add_filter( 'static_site_importer_cli_request_bundle_limits', $limit_filter );
	$bundle = Static_Site_Importer_Request_Bundle::files( $root . '/website' );
	remove_filter( 'static_site_importer_cli_request_bundle_limits', $limit_filter );
	$assert( ! is_wp_error( $bundle ), 'Deferred files must not exhaust intake limits.' );
	$assert( array( 'index.html' ) === array_column( $bundle['files'], 'path' ), 'Deferred media must never enter compilation or theme copying.' );
	// Each page hands off one featured image by its source URL: a queued file, a
	// queued file that arrives after the import, a failed entry and an unqueued URL.
	$featured = array(
		'b'       => 'https://source.example/b.png',
		'c'       => 'https://source.example/c.png',
		'missing' => 'https://source.example/missing.png',
		'remote'  => 'https://cdn.example/photo.jpg?w=1&h=2',
	);
	$alt      = 'A "quoted" <lead> photo';
	$files    = array( array( 'path' => 'index.html', 'content' => $bundle['files'][0]['content'] ) );
	foreach ( $featured as $name => $url ) {
		$files[] = array( 'path' => 'lead-' . $name . '.html', 'content' => '<html><head><title>Lead ' . $name . '</title></head><body><main><h1>Lead ' . $name . '</h1><p>Body ' . $name . '.</p></main></body></html>' );
	}
	// Pages that only declare a share image: one queued, one not.
	foreach ( array( 'a', 'remote' ) as $name ) {
		$files[] = array( 'path' => 'share-' . $name . '.html', 'content' => '<html><head><title>Share ' . $name . '</title><meta property="og:image" content="https://source.example/' . $name . '.png"></head><body><main><h1>Share ' . $name . '</h1></main></body></html>' );
	}
	$plan      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => $files ) )->toArray()['source_reports']['wordpress_site_plan'];
	$late_file = $root . '/website/deferred-media/c/image.png';
	rename( $late_file, $late_file . '.late' );
	$before = (int) wp_count_posts( 'attachment' )->inherit;
	$args = array( 'slug' => $slug, 'name' => 'Deferred capture', 'activate' => false, 'source_metadata' => array( 'deferred_media' => array( 'root' => $root ) ) );
	$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization( $plan, $args );
	$assert( 'prepared' === $prepared['status'], 'Content preparation succeeds.' );
	// The pinned Blocks Engine plan validator does not admit the source URL form
	// yet, so it joins the prepared projection after validation.
	foreach ( $prepared['base_resolved']['pages'] as &$page ) {
		$name = preg_replace( '/^lead-|\.html$/', '', basename( $page['source_path'] ) );
		if ( isset( $featured[ $name ] ) ) {
			$page['metadata']['featured_image'] = array( 'source_url' => $featured[ $name ], 'alt' => $alt );
		}
	}
	unset( $page );
	$prepared['prepared_resolved_projection_hash'] = Static_Site_Importer_Site_Plan_Preparation::prepared_resolved_projection_hash( $prepared['base_resolved'] );
	$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared );
	$assert( 'completed' === $receipt['status'], 'Content import succeeds.' );
	$assert( 4 === $receipt['media']['pending'], 'Import receipt counts deferred entries.' );
	$post_ids         = array();
	foreach ( $receipt['wordpress'] as $post ) {
		$post_ids[ basename( $post['source_path'], '.html' ) ] = $post['id'];
	}
	$imported_post_id = $post_ids['index'];
	$lead_image       = static function ( string $name ) use ( $post_ids ): array {
		$block = parse_blocks( (string) get_post_field( 'post_content', $post_ids[ 'lead-' . $name ] ) )[0];
		$tags  = new WP_HTML_Tag_Processor( $block['innerHTML'] );
		return 'core/image' === $block['blockName'] && $tags->next_tag( 'IMG' ) ? array( $tags->get_attribute( 'src' ), $tags->get_attribute( 'alt' ), $block['attrs']['id'] ?? 0 ) : array();
	};
	$thumbnail_id = (int) get_post_thumbnail_id( $post_ids['lead-b'] );
	$assert( $thumbnail_id > 0 && $alt === get_post_meta( $thumbnail_id, '_wp_attachment_image_alt', true ), 'A queued featured image becomes the post thumbnail with its alt text.' );
	$assert( array() === $lead_image( 'b' ), 'An imported featured image adds no content block.' );
	foreach ( array( 'c' => 'file_missing', 'missing' => 'source_failed', 'remote' => 'source_not_queued' ) as $name => $reason ) {
		$assert( 0 === (int) get_post_thumbnail_id( $post_ids[ 'lead-' . $name ] ), 'An unavailable featured image sets no thumbnail: ' . $name );
		$assert( array( $featured[ $name ], $alt, 0 ) === $lead_image( $name ), 'An unavailable featured image leads the content from its source URL: ' . $name );
		$assert( str_contains( (string) get_post_field( 'post_content', $post_ids[ 'lead-' . $name ] ), 'Body ' . $name ), 'The fallback keeps the post content: ' . $name );
		$findings = array_filter( $receipt['completed']['media_library_findings'], static fn( array $row ): bool => 'lead-' . $name . '.html' === basename( $row['source_path'] ) );
		$assert( array( $reason ) === array_column( $findings, 'reason' ), 'The receipt reports the fallback once, with its reason: ' . $name );
	}
	$share_id = (int) get_post_thumbnail_id( $post_ids['share-a'] );
	$assert( $share_id > 0, 'A queued share image becomes the post thumbnail.' );
	$assert( 0 === (int) get_post_thumbnail_id( $post_ids['share-remote'] ), 'A share image outside the queue sets no thumbnail.' );
	rename( $late_file . '.late', $late_file );
	$original         = (string) get_post_field( 'post_content', $imported_post_id );
	$assert( str_contains( $original, 'https://source.example/a.png' ), 'Before the media stage, content shows the source image.' );
	$fixture  = '<img class="rewrite-fixture" src="https://source.example/a.png" alt=" data-note=plain" srcset="https://source.example/a.png 1x, https://source.example/a.png?other=1 2x">';
	$fixture .= '<!-- wp:fixture/links {"links":["https://source.example/a.png","https://source.example/a.png?other=1"]} /-->';
	$assert(
		0 < wp_update_post(
			wp_slash(
				array(
					'ID'           => $imported_post_id,
					'post_content' => $original . "\n" . $fixture,
				)
			)
		),
		'The post contains the rewrite fixture.'
	);
	wp_mkdir_p( $root . '/website/deferred-media/invalid-0' );
	file_put_contents( $root . '/website/deferred-media/invalid-0/image.png', $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local smoke-test fixture.

	$ref = $receipt['media']['ref'];
	$first = Static_Site_Importer_Deferred_Media_Stage::run( array( 'ref' => $ref, 'batch' => 1 ) );
	$assert( 3 === $first['pending'], 'A bounded first batch can stop safely.' );
	// Simulate interruption after attachment and post writes but before journal publication.
	$journal = get_option( $ref );
	$journal['entries'] = array();
	update_option( $ref, $journal, false );
	$second = Static_Site_Importer_Deferred_Media_Stage::run( array( 'ref' => $ref, 'batch' => 20 ) );
	$assert( 0 === $second['pending'], 'Resume drains the queue.' );
	$again = Static_Site_Importer_Deferred_Media_Stage::run( array( 'ref' => $ref ) );
	wp_cache_delete( _count_posts_cache_key( 'attachment', '' ), 'counts' );
	$assert( $again === $second && $before + 3 === (int) wp_count_posts( 'attachment' )->inherit, 'Resume and replay create no duplicate attachments.' );
	$assert( 3 === $second['imported'] && array( 'deferred-media/missing/image.png' ) === array_keys( $second['failed'] ), 'The receipt counts imports and names each failure once.' );
	$assert( 'source_failed' === $second['failed']['deferred-media/missing/image.png']['reason'], 'A source failure keeps its reason.' );
	$content        = (string) get_post_field( 'post_content', $imported_post_id );
	$attachment_url = get_option( $ref )['entries']['deferred-media/a/image.png']['url'];
	$tags           = new WP_HTML_Tag_Processor( $content );
	$assert( $tags->next_tag( array( 'class_name' => 'rewrite-fixture' ) ), 'The rewrite fixture is present.' );
	$assert( ' data-note=plain' === $tags->get_attribute( 'alt' ) && null === $tags->get_attribute( 'data-note' ) && null === $tags->get_attribute( 'onerror' ), 'Alt text stays unchanged and does not become an attribute.' );
	$assert( $attachment_url === $tags->get_attribute( 'src' ), 'An exact src value is replaced.' );
	$assert( $attachment_url . ' 1x, https://source.example/a.png?other=1 2x' === $tags->get_attribute( 'srcset' ), 'Only exact srcset candidates are replaced.' );
	$blocks = array_column( parse_blocks( $content ), 'attrs', 'blockName' );
	$assert( array( $attachment_url, 'https://source.example/a.png?other=1' ) === $blocks['fixture/links']['links'], 'Only exact decoded block attribute values are replaced.' );
	$assert( ! str_contains( $content, 'deferred-media/' ), 'No deferred path reaches imported content.' );
	foreach ( get_option( $ref )['entries'] as $path => $entry ) {
		$assert( str_contains( $content, $entry['url'] ), 'Content uses the attachment URL, or the original URL for a failure: ' . $path );
		if ( $entry['attachment_id'] ) {
			$assert( str_contains( $content, '"id":' . $entry['attachment_id'] ) && str_contains( $content, 'wp-image-' . $entry['attachment_id'] ), 'Image block binds the attachment ID in attributes and markup.' );
		}
	}
	$assert( str_contains( $content, 'https://source.example/missing.png' ), 'A failed entry keeps its source URL.' );
	$entries = get_option( $ref )['entries'];
	$assert( $thumbnail_id === $entries['deferred-media/b/image.png']['attachment_id'], 'The media stage reuses the featured image attachment.' );
	$assert( $share_id === $entries['deferred-media/a/image.png']['attachment_id'], 'The media stage reuses the share image attachment.' );
	$late = $entries['deferred-media/c/image.png'];
	$assert( array( $late['url'], $alt, $late['attachment_id'] ) === $lead_image( 'c' ), 'The media stage binds a fallback image once its file arrives.' );
	echo "Deferred media stage smoke passed.\n";
} finally {
	if ( isset( $ref ) ) {
		$journal = get_option( $ref, array() );
		foreach ( $journal['entries'] ?? array() as $entry ) {
			if ( $entry['attachment_id'] ) {
				wp_delete_attachment( $entry['attachment_id'], true );
			}
		}
		delete_option( $ref );
	}
	foreach ( $receipt['wordpress'] ?? array() as $post ) {
		wp_delete_post( $post['id'], true );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	global $wp_filesystem;
	$wp_filesystem->delete( $root, true );
	$wp_filesystem->delete( get_theme_root() . '/' . $slug, true );
}
