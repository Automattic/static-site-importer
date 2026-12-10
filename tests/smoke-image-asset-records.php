<?php
/**
 * Capture record intake, verification and native editor output contract.
 *
 * @package StaticSiteImporter
 */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api-attribute-stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-image-assets.php';
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code, public string $message = '' ) {}
	}
}
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAIAAAAC64paAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAG0lEQVQ4jWP8z0A+YKJA76jmUc2jmkc1U0EzACKcASfaaIZkAAAAAElFTkSuQmCC' );
$record = array(
	'source_urls' => array( 'https://example.org/photo.png', 'https://example.org/photo-small.png' ),
	'resolved_original' => 'https://example.org/photo.png',
	'original' => array( 'source_url' => 'https://example.org/photo.png', 'content_type' => 'image/png', 'width' => 20, 'height' => 20, 'alpha' => false, 'sha256' => hash( 'sha256', $bytes ) ),
	'references' => array( array( 'kind' => 'content', 'document_url' => 'https://example.org/', 'location' => 'img:0', 'source_url' => 'https://example.org/photo-small.png' ) ),
);
$photo_image = '<img src="photo.png" width="20" height="20" srcset="photo.png 10w, photo.png 20w" sizes="100vw" alt="Garden photo">';
$artifact = array(
	'entrypoint' => 'website/index.html',
	'files' => array(
		array( 'path' => 'website/index.html', 'content' => '<html><head><title>Record fixture</title></head><body><main><h1>Record fixture</h1><a href="photo.png">' . $photo_image . '</a></main></body></html>' ),
		array( 'path' => 'website/photo.png', 'content_base64' => base64_encode( $bytes ) ),
		array( 'path' => 'image-assets.json', 'content' => json_encode( array( 'version' => 1, 'images' => array( $record ) ) ) ),
	),
);
$extracted = Static_Site_Importer_Image_Assets::extract( $artifact );
// Ineligible SVG bytes retain capture identity without becoming attachments.
$svg_bytes  = '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28"><animateTransform attributeName="transform" type="rotate"/></svg>';
$svg_record = array_merge( $record, array( 'original' => array_merge( $record['original'], array( 'content_type' => 'image/svg+xml', 'width' => 28, 'height' => 28, 'sha256' => hash( 'sha256', $svg_bytes ) ) ) ) );
$svg_file   = tempnam( sys_get_temp_dir(), 'ssi-svg-' );
try {
	file_put_contents( $svg_file, $svg_bytes );
	$assert( Static_Site_Importer_Image_Assets::verify( $svg_file, $svg_record ), 'Intact unsupported SVG must pass staged integrity verification.' );
	$assert( Static_Site_Importer_Image_Assets::verify_bytes( $svg_bytes, $svg_record ), 'Intact unsupported SVG must pass theme byte verification.' );
	$assert( 'unsupported_svg_content' === Static_Site_Importer_Image_Assets::media_library_unavailable_reason( $svg_file, $svg_record ), 'Eligibility must retain the specific SVG refusal reason.' );
	$assert( ! Static_Site_Importer_Image_Assets::verify_bytes( $svg_bytes . ' ', $svg_record ), 'A changed SVG digest must fail theme verification.' );
	file_put_contents( $svg_file, $svg_bytes . ' ' );
	$assert( ! Static_Site_Importer_Image_Assets::verify( $svg_file, $svg_record ), 'A changed SVG digest must fail staged verification.' );
} finally {
	unlink( $svg_file );
}
$document_cases = array(
	'.txt citation'       => array( "A citation from a source document.\n", 'https://example.org/citation.txt', 'text/plain' ),
	'same bytes as .pdf'  => array( "A citation from a source document.\n", 'https://example.org/citation.pdf', null ),
	'HTML at .txt'        => array( '<!doctype html><html>content</html>', 'https://example.org/error.txt', null ),
	'NUL at .txt'         => array( "citation\0text", 'https://example.org/citation.txt', null ),
	'empty .txt'          => array( '', 'https://example.org/empty.txt', null ),
);
$document_type = new ReflectionMethod( Static_Site_Importer_Image_Assets::class, 'document_content_type' );
$document_type->setAccessible( true );
foreach ( $document_cases as $label => $case ) {
	$assert( $case[2] === $document_type->invoke( null, $case[0], $case[1] ), "Document verification must handle {$label}." );
}
$assert( is_array( $extracted ), 'Valid record must be consumed.' );
$assert( 2 === count( $extracted['artifact']['files'] ), 'Evidence must not become a theme asset.' );
$assert( $record === $extracted['records']['website/photo.png'], 'Source aliases and provenance must survive.' );
$assert( ! str_contains( $extracted['artifact']['files'][0]['content'], 'srcset' ) && ! str_contains( $extracted['artifact']['files'][0]['content'], 'sizes=' ), 'Destination WordPress owns responsive sizes for an explicitly sized image.' );
$compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $extracted['artifact'] )->toArray();
$plan = $compiled['source_reports']['wordpress_site_plan'];
$asset = array_values( array_filter( $plan['assets'], static fn( array $candidate ): bool => 'website/photo.png' === $candidate['source_path'] ) )[0];
$assert( 'media_library' === $asset['destination'], 'Recorded inline images must route to native media.' );
$resolved = ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $plan, array( 'theme_uri' => 'https://destination.example/themes/fixture', 'attachment_resolutions' => array( $asset['token'] => array( 'id' => 73, 'url' => 'https://destination.example/uploads/garden-photo.png' ) ) ) );
$markup = $resolved['pages'][0]['resolved_block_markup'];
$assert( str_contains( $markup, '"id":73' ) && str_contains( $markup, 'wp-image-73' ), 'Compiler output must be an attachment-bound native image.' );
$assert( ! str_contains( $markup, 'srcset' ) && ! str_contains( $markup, 'sizes=' ), 'Generated markup must not carry the captured same-resource srcset.' );
// A box-tree sidecar binds capture evidence to the exact document bytes. Image
// intake still drops the captured descriptors from a bound document, and the
// sidecar moves its binding to the bytes Blocks Engine receives.
$box_tree_document = str_replace( array( '<main>', '<h1>', '<a href' ), array( '<main data-blocks-engine-node-id="n1">', '<h1 data-blocks-engine-node-id="n2">', '<a data-blocks-engine-node-id="n3" href' ), $artifact['files'][0]['content'] );
$box_tree_node     = static fn( array $children ): array => array( 'children' => $children, 'viewports' => array( 'desktop' => array( 'border_box' => array( 'x' => 0, 'y' => 0, 'width' => 20, 'height' => 20 ), 'used_styles' => array_fill_keys( Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::PROPERTIES, 'normal' ) ) ) );
$box_tree          = array( 'schema' => Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::SCHEMA, 'source_path' => 'website/index.html', 'source_hash' => hash( 'sha256', $box_tree_document ), 'viewports' => array( 'desktop' => array( 'width' => 1280, 'height' => 800 ) ), 'nodes' => array( 'n1' => $box_tree_node( array( 'n2', 'n3' ) ), 'n2' => $box_tree_node( array() ), 'n3' => $box_tree_node( array() ) ) );
$box_tree_sidecar  = array( 'path' => 'website/box-tree/index.json', 'content' => json_encode( $box_tree ) );
$bound             = $artifact;
$bound['files'][0]['content'] = $box_tree_document;
$bound['files'][] = $box_tree_sidecar;
$bound_extracted  = Static_Site_Importer_Image_Assets::extract( $bound );
$bound_files      = is_array( $bound_extracted ) ? array_column( $bound_extracted['artifact']['files'], null, 'path' ) : array();
$bound_html       = (string) ( $bound_files['website/index.html']['content'] ?? '' );
$assert( ! str_contains( $bound_html, 'srcset' ) && str_contains( $bound_html, 'data-blocks-engine-node-id="n2"' ), 'A box-tree bound document drops captured descriptors and keeps its node ids.' );
$rebound = json_decode( (string) ( $bound_files['website/box-tree/index.json']['content'] ?? '' ), true );
$assert( hash( 'sha256', $bound_html ) === ( $rebound['source_hash'] ?? null ) && array_diff_key( $box_tree, array( 'source_hash' => true ) ) === array_diff_key( $rebound, array( 'source_hash' => true ) ), 'The sidecar binds the rewritten document and keeps its evidence.' );
$assert( $record === ( $bound_extracted['records']['website/photo.png'] ?? null ), 'A bound document must still bind its image record.' );
$bound_compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $bound_extracted['artifact'] )->toArray();
$assert( ! str_contains( json_encode( $bound_compiled['diagnostics'] ?? array() ), 'box_tree_' ), 'Blocks Engine must accept the bound box-tree evidence.' );
// Blogger header: data-original-* is capture metadata, not a declared layout size.
// At 1440px the 800w candidate gives 224 * 1440 / 800 ≈ 403px, not 224px.
$logo_bytes  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAOAAAADgAQAAAAAyVldMAAAAHUlEQVR42u3BMQEAAADCoPVPbQZ/oAAAAAAAAHgMGWAAAQrTbh4AAAAASUVORK5CYII=' );
$logo_source = 'https://example.org/media/388028.png';
$logo_record = array(
	'source_urls' => array( $logo_source ),
	'original'    => array( 'source_url' => $logo_source, 'content_type' => 'image/png', 'width' => 224, 'height' => 224, 'alpha' => false, 'sha256' => hash( 'sha256', $logo_bytes ) ),
	'references'  => array( array( 'kind' => 'content', 'document_url' => 'https://example.org/', 'location' => 'img:0', 'source_url' => $logo_source ) ),
);
$logo_srcset = '/media/388028.png 120w, /media/388028.png 240w, /media/388028.png 480w, /media/388028.png 640w, /media/388028.png 800w';
$logo_image  = '<img alt="TrendKatha" data-original-height="224" data-original-width="224" src="/media/388028.png" srcset="' . $logo_srcset . '">';
$logo_html   = str_replace( array( 'href="photo.png"', $photo_image ), array( 'href="/"', $logo_image ), $box_tree_document );
$logo_artifact = $bound;
$logo_artifact['files'][0]['content'] = $logo_html;
$logo_artifact['files'][1] = array( 'path' => 'website/media/388028.png', 'content_base64' => base64_encode( $logo_bytes ) );
$logo_artifact['files'][2]['content'] = json_encode( array( 'version' => 1, 'images' => array( $logo_record ) ) );
$logo_tree = array_merge( $box_tree, array( 'source_hash' => hash( 'sha256', $logo_html ) ) );
$logo_artifact['files'][3]['content'] = json_encode( $logo_tree );
$logo_extracted = Static_Site_Importer_Image_Assets::extract( $logo_artifact );
$assert( $logo_artifact['files'][0] === $logo_extracted['artifact']['files'][0], 'An unsized image must keep the exact source descriptors when its candidate URLs already match src.' );
$assert( $logo_artifact['files'][3] === $logo_extracted['artifact']['files'][2], 'An unchanged document must keep its exact box-tree binding.' );

// Keep an explicit sizes attr and exercise URL normalization and sidecar rebinding.
$logo_image_with_sizes = str_replace( array( '/media/388028.png 120w', '">' ), array( 'media/388028.png 120w', '" sizes="100vw">' ), $logo_image );
$logo_artifact['files'][0]['content'] = str_replace( $logo_image, $logo_image_with_sizes, $logo_html );
$logo_tree['source_hash'] = hash( 'sha256', $logo_artifact['files'][0]['content'] );
$logo_artifact['files'][3]['content'] = json_encode( $logo_tree );
$logo_extracted = Static_Site_Importer_Image_Assets::extract( $logo_artifact );
$rewritten_logo_html = $logo_extracted['artifact']['files'][0]['content'];
$assert( str_contains( $rewritten_logo_html, 'srcset="' . $logo_srcset . '" sizes="100vw"' ), 'Candidate URLs must normalize to src without changing descriptors or sizes.' );
$logo_tree['source_hash'] = hash( 'sha256', $rewritten_logo_html );
$assert( $logo_tree === json_decode( $logo_extracted['artifact']['files'][2]['content'], true ), 'A candidate URL rewrite must rebind the box tree without changing its evidence.' );
$logo_compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $logo_extracted['artifact'] )->toArray();
$assert( ! str_contains( json_encode( $logo_compiled['diagnostics'] ?? array() ), 'box_tree_' ), 'Blocks Engine must accept the rebound box-tree evidence.' );
$logo_plan = $logo_compiled['source_reports']['wordpress_site_plan'];
$logo_assets = array_column( $logo_plan['assets'], null, 'source_path' );
$logo_asset = $logo_assets['website/media/388028.png'];
$assert( 'media_library' === $logo_asset['destination'], 'Retained candidates must still bind to the recorded attachment.' );
$logo_url = 'https://destination.example/uploads/388028.png';
$logo_resolved = ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $logo_plan, array( 'theme_uri' => 'https://destination.example/themes/fixture', 'attachment_resolutions' => array( $logo_asset['token'] => array( 'id' => 74, 'url' => $logo_url ) ) ) );
$logo_markup = $logo_resolved['pages'][0]['resolved_block_markup'];
// Responsive-media is dynamic: its saved image HTML lives in the content attribute.
$assert( str_contains( $logo_markup, '<!-- wp:image ' ) || str_contains( $logo_markup, '<!-- wp:custom/responsive-media ' ), 'The responsive logo must survive in a saved image block.' );
if ( preg_match( '/<!-- wp:custom\/responsive-media (\{.*?\})\s*\/-->/s', $logo_markup, $logo_block ) ) {
	$logo_markup = json_decode( $logo_block[1], true )['content'] ?? '';
}
// A native image carries its source selection as block metadata the front end replays.
$logo_selection = array();
if ( preg_match( '/<!-- wp:image (\{.*?\}) -->/s', $logo_markup, $logo_block ) ) {
	$logo_selection = json_decode( $logo_block[1], true )['metadata']['blocksEngineImageSelection'] ?? array();
}
$logo_tags = new WP_HTML_Tag_Processor( $logo_markup );
$assert( $logo_tags->next_tag( array( 'tag_name' => 'IMG' ) ), 'The bound block must contain an image.' );
$logo_attr = static fn( string $name ): ?string => $logo_selection[ $name ] ?? $logo_tags->get_attribute( $name );
$assert( $logo_url === $logo_tags->get_attribute( 'src' ) && $logo_url === $logo_attr( 'src' ) && str_replace( '/media/388028.png', $logo_url, $logo_srcset ) === $logo_attr( 'srcset' ), 'The saved image and all its candidates must use the attachment URL and retain the source descriptors.' );
$assert( '100vw' === $logo_attr( 'sizes' ) && null === $logo_tags->get_attribute( 'width' ) && null === $logo_tags->get_attribute( 'height' ), 'The saved image must keep its source size without pinning its dimensions.' );

$stale = $bound;
$stale['files'][ count( $stale['files'] ) - 1 ]['content'] = json_encode( array_merge( $box_tree, array( 'source_hash' => str_repeat( '0', 64 ) ) ) );
$assert( ! str_contains( Static_Site_Importer_Image_Assets::extract( $stale )['artifact']['files'][0]['content'], 'srcset' ), 'An unbound document still yields responsive sizes to WordPress.' );
foreach ( array( null, array_merge( $record['original'], array( 'sha256' => str_repeat( '0', 64 ) ) ) ) as $invalid ) {
	$bad = $artifact;
	$bad['files'][2]['content'] = json_encode( array( 'version' => 1, 'images' => array( array_merge( $record, array( 'original' => $invalid ) ) ) ) );
	$assert( Static_Site_Importer_Image_Assets::extract( $bad ) instanceof WP_Error, 'An unresolved original must fail instead of substituting a rendition.' );
}
$bad = $artifact;
$bad['files'][2]['content'] = json_encode( array( 'version' => 1, 'images' => array( $record, $record ) ) );
$assert( Static_Site_Importer_Image_Assets::extract( $bad ) instanceof WP_Error, 'Ambiguous duplicate source identities must be rejected.' );
$legacy = $artifact;
array_pop( $legacy['files'] );
$assert( $legacy === Static_Site_Importer_Image_Assets::extract( $legacy )['artifact'], 'Record-free captures retain their exact image selection.' );
// The committed export was produced with real Chromium by captureWebsite.
$captured = json_decode( file_get_contents( __DIR__ . '/fixtures/image-asset-capture/artifact.json' ), true );
$captured = Static_Site_Importer_Image_Assets::extract( $captured );
$assert( is_array( $captured ) && 1 === count( $captured['records'] ), 'Real capture receipt must identify one original.' );
$compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $captured['artifact'] )->toArray();
$plan = $compiled['source_reports']['wordpress_site_plan'];
$asset = array_values( array_filter( $plan['assets'], static fn( array $candidate ): bool => isset( $captured['records'][ $candidate['source_path'] ] ) ) )[0];
$resolved = ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $plan, array( 'theme_uri' => 'https://destination.example/themes/fixture', 'attachment_resolutions' => array( $asset['token'] => array( 'id' => 73, 'url' => 'https://destination.example/uploads/transparent-garden-logo.webp' ) ) ) );
$markup = $resolved['pages'][0]['resolved_block_markup'];
$assert( str_contains( $markup, '"id":73' ) && str_contains( $markup, '"lightbox":{"enabled":true}' ), 'Captured lightbox must be a native attachment-bound image.' );
$assert( ! str_contains( $markup, 'srcset' ) && ! str_contains( $markup, 'responsive-media' ), 'Captured inline srcset must not retain a raw picture owner.' );
$assert( str_contains( json_encode( $resolved['pages'][0]['document_metadata'] ), 'transparent-garden-logo.webp' ), 'Captured head icon must use the attachment resolution.' );
if ( getenv( 'SSI_IMAGE_RECORD_MARKUP' ) ) {
	file_put_contents( getenv( 'SSI_IMAGE_RECORD_MARKUP' ), $markup );
}
echo "Capture image asset record contract passed.\n";
