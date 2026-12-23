<?php
/**
 * A page keeps its source-route slug when a Media Library image shares its basename.
 *
 * Media resolves before pages materialize, and WordPress gives top-level pages
 * and attachments one slug namespace. The page owns the route: an attachment
 * yields it whether the attachment would take it directly or as the numeric
 * suffix core gives a same-titled image. The same holds for a post, which is
 * served at its source route.
 *
 * @package StaticSiteImporter
 */

require_once dirname( __DIR__ ) . '/static-site-importer.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-generator.php';

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion evidence.
	}
};
$pngs = array(
	base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAIAAAAC64paAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAG0lEQVQ4jWP8z0A+YKJA76jmUc2jmkc1U0EzACKcASfaaIZkAAAAAElFTkSuQmCC' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixture image bytes.
	base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAIAAAAC64paAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAHUlEQVQ4jWM8ISfHQC5gIlvnqOZRzaOaRzVTRTMAOhEBLFlDow0AAAAASUVORK5CYII=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixture image bytes.
);
// Each image is named `<stem>.png`, so its attachment slug starts from the stem
// and core suffixes it on collision. `{stem}` stands for the case's random stem.
$cases = array(
	'top-level page shares the image slug'          => array(
		'page'        => '{stem}',
		'images'      => 1,
		'attachments' => array( '{stem}-2' ),
	),
	// A nested route whose ancestors are not pages materializes top-level.
	'nested page without page ancestors'            => array(
		'page'        => 'collections/portfolio/{stem}',
		'images'      => 1,
		'attachments' => array( '{stem}-2' ),
	),
	// Same-titled images are suffixed -2, -3…; a suffix must skip the page slug.
	'page slug equals a suffixed image slug'        => array(
		'page'        => 'collections/portfolio/{stem}-2',
		'images'      => 2,
		'attachments' => array( '{stem}', '{stem}-3' ),
	),
	// A post is served at its source route, where an attachment page would answer first.
	'top-level post shares the image slug'          => array(
		'page'        => '{stem}',
		'post'        => true,
		'images'      => 2,
		'attachments' => array( '{stem}-2', '{stem}-3' ),
	),
	'percent-encoded top-level post'                => array(
		'page'        => 'ترجمة-{stem}',
		'post'        => true,
		'alt'         => 'ترجمة {stem}',
		'images'      => 1,
		'attachments' => array( 'ترجمة-{stem}-2' ),
	),
	// An attachment an earlier import or the owner left behind already holds the slug.
	'existing attachment holds the post slug'       => array(
		'page'        => '{stem}',
		'post'        => true,
		'occupied'    => true,
		'images'      => 1,
		'attachments' => array( '{stem}-2' ),
	),
);
foreach ( $cases as $label => $case ) {
	$stem    = 'photo-' . strtolower( wp_generate_password( 6, false, false ) );
	$route   = str_replace( '{stem}', $stem, $case['page'] );
	$slug    = basename( $route );
	$images  = array();
	$records = array();
	for ( $index = 0; $index < $case['images']; $index++ ) {
		$path      = "images/{$index}/{$stem}.png";
		$images[]  = array(
			'path'           => "website/{$path}",
			'content_base64' => base64_encode( $pngs[ $index ] ),
		);
		$records[] = array(
			'source_urls'       => array( "https://example.org/{$path}" ),
			'resolved_original' => "https://example.org/{$path}",
			'original'          => array( 'source_url' => "https://example.org/{$path}", 'content_type' => 'image/png', 'width' => 20, 'height' => 20, 'alpha' => false, 'sha256' => hash( 'sha256', $pngs[ $index ] ) ),
			'references'        => array( array( 'kind' => 'content', 'document_url' => "https://example.org/{$file}", 'location' => "img:{$index}", 'source_url' => "https://example.org/{$path}" ) ),
		);
	}
	$is_post  = ! empty( $case['post'] );
	$file     = $route . ( $is_post ? '/index.html' : '.html' );
	$existing = empty( $case['occupied'] ) ? 0 : (int) wp_insert_attachment( array( 'post_title' => $stem, 'post_mime_type' => 'image/png' ) );
	$dated    = $is_post ? '<meta property="article:published_time" content="2026-07-13T00:00:00+00:00">' : '';
	$alt      = str_replace( '{stem}', $stem, $case['alt'] ?? '' );
	$markup   = implode( '', array_map( static fn( array $image ): string => '<p><img src="/' . substr( $image['path'], strlen( 'website/' ) ) . '" width="120" height="160" alt="' . $alt . '"></p>', $images ) );
	$artifact = array(
		'entrypoint' => 'website/index.html',
		'files'      => array_merge(
			array(
				array( 'path' => 'website/index.html', 'content' => "<html><head><title>Home</title></head><body><main><h1>Home</h1><p><a href=\"/{$file}\">Photo</a></p></main></body></html>" ),
				array( 'path' => "website/{$file}", 'content' => "<html><head><title>Photo</title>{$dated}</head><body><main><h1>Photo</h1>{$markup}</main></body></html>" ),
				array( 'path' => 'image-assets.json', 'content' => wp_json_encode( array( 'version' => 1, 'images' => $records ) ) ),
			),
			$images
		),
	);
	$args     = array( 'slug' => 'ssi-slug-' . strtolower( wp_generate_password( 8, false, false ) ), 'name' => 'Slug collision fixture', 'activate' => false, 'defer_materialization_commit' => true );
	$compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $artifact, $args );
	$assert( ! is_wp_error( $compiled ), "{$label}: compilation failed: " . ( is_wp_error( $compiled ) ? $compiled->get_error_message() : '' ) );
	$receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $compiled['plan'], $compiled['args'] );
	try {
		$assert( 'completed' === $receipt['status'], "{$label}: import failed: " . wp_json_encode( $receipt ) );
		$state       = $receipt['transaction']->state;
		$page        = (int) ( $state['source_ids'][ "website/{$file}" ] ?? 0 );
		$attachments = $state['applied']['attachments'] ?? array();
		$assert( $case['images'] === count( $attachments ), "{$label}: each page image must still become one Media Library attachment." );
		$assert( 0 === (int) get_post_field( 'post_parent', $page ), "{$label}: the page must materialize top-level." );
		$assert( sanitize_title( $slug ) === get_post_field( 'post_name', $page ), "{$label}: the page must keep its source-route slug {$slug}, got " . get_post_field( 'post_name', $page ) . '.' );
		if ( $is_post ) {
			$assert( 'post' === get_post_type( $page ), "{$label}: the dated document must become a post." );
			$served = get_option( 'static_site_importer_post_routes', array() )[ $page ] ?? null;
			$assert( '/' . $slug === ( null === $served ? null : rawurldecode( $served ) ), "{$label}: the post must be served at its source route, got " . wp_json_encode( $served ) . '.' );
		}
		$expected = array_map( 'sanitize_title', str_replace( '{stem}', $stem, $case['attachments'] ) );
		$actual   = array_map( static fn( int $id ): string => (string) get_post_field( 'post_name', $id ), $attachments );
		sort( $actual );
		$assert( $expected === $actual, "{$label}: the attachments yield the page slug as they would to an existing page, got " . implode( ', ', $actual ) . '.' );
		foreach ( $attachments as $attachment ) {
			$assert( str_contains( get_post_field( 'post_content', $page ), 'wp-image-' . $attachment ), "{$label}: the page must reference each attachment." );
		}
	} finally {
		Static_Site_Importer_Persistence_Journal::rollback_receipt( $receipt, 'fixture_cleanup' );
		if ( $existing ) {
			wp_delete_attachment( $existing, true );
		}
	}
}
echo "Page slug media collision passed.\n";
