<?php
/**
 * Product images an import also places in page content share one attachment.
 *
 * A product whose images are an SVG and a WebP, both shown on a page, seeds
 * through the real lifecycle before pages materialize. Page media resolution
 * then binds the same attachments, and no image loss is reported. A photo the
 * page shows in several sizes is one attachment of its largest file.
 *
 * Run: php tests/smoke-woo-product-shared-media-attachments.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone smoke stubs WordPress.

require __DIR__ . '/smoke-woo-variable-product.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-index.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-prepared-plan-application.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-media-library-materializer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone stub.
function wp_getimagesize( string $file ): array|false {
	return @getimagesize( $file ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Core also stays silent on a missing file.
function get_temp_dir(): string {
	return sys_get_temp_dir() . '/'; }
function wp_generate_uuid4(): string {
	return bin2hex( random_bytes( 8 ) ); }
function wp_mkdir_p( string $dir ): bool {
	return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function wp_delete_file( string $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	} }
function wp_check_filetype( string $file ): array {
	$types = array(
		'webp' => 'image/webp',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
	);
	return array( 'type' => $types[ strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ] ?? false ); }
function _wp_relative_upload_path( string $file ): string {
	return ltrim( $file, '/' ); }
function remove_filter( string $hook ): void {
	array_pop( $GLOBALS['ssi_integration_test_filters'][ $hook ][10] ); }
function wp_image_matches_ratio( int $width, int $height, int $other_width, int $other_height ): bool {
	return abs( $height * min( 1, $other_width / $width ) - $other_height * min( 1, $width / $other_width ) ) <= 1; }
function wp_get_attachment_metadata(): array {
	return array(); }
function wp_get_attachment_url( int $id ): string {
	return 'https://example.test/uploads/' . $id; }

$reset();
$GLOBALS['saved_products'] = array();
$svg     = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10" viewBox="0 0 20 10"><rect width="20" height="10" fill="#c00"/></svg>';
$webp    = base64_decode( 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=' );
$photo   = static function ( int $width, int $height, int $quality, bool $other = false ): string {
	$scene = imagecreatetruecolor( 800, 600 );
	imagefilledrectangle( $scene, 0, 0, 799, 599, (int) imagecolorallocate( $scene, 210, 200, 180 ) );
	imagefilledellipse( $scene, $other ? 560 : 300, 320, 380, 300, (int) imagecolorallocate( $scene, 90, 120, 60 ) );
	imagefilledrectangle( $scene, 500, 60, 700, $other ? 540 : 260, (int) imagecolorallocate( $scene, 160, 40, 50 ) );
	$file = imagecreatetruecolor( $width, $height );
	imagecopyresampled( $file, $scene, 0, 0, 0, 0, $width, $height, 800, 600 );
	ob_start();
	imagejpeg( $file, null, $quality );
	return (string) ob_get_clean();
};
// The same scene cut to a square, around its center or from its left edge.
$cut     = static function ( int $side, bool $centered = true ) use ( $photo ): string {
	$square = imagecreatetruecolor( $side, $side );
	imagecopyresampled( $square, imagecreatefromstring( $photo( 800, 600, 95 ) ), 0, 0, $centered ? 100 : 0, 0, $side, $side, 600, 600 );
	ob_start();
	imagejpeg( $square, null, 85 );
	return (string) ob_get_clean();
};
$photos  = array(
	'card.jpg'    => $cut( 275 ),
	'card-2x.jpg' => $cut( 550 ),
	'edge.jpg'    => $cut( 300, false ),
	'share.jpg'   => $photo( 400, 300, 60 ),
	'social.jpg'  => $photo( 420, 315, 60 ),
	'phone.jpg'   => $photo( 480, 360, 80 ),
	'tablet.jpg'  => $photo( 800, 600, 85 ),
	'desktop.jpg' => $photo( 498, 374, 80 ),
	'back.jpg'    => $photo( 640, 480, 85, true ),
);
$catalog = array(
	array(
		'name'          => 'Clay mug set',
		'slug'          => 'clay-mug-set',
		'regular_price' => '40.00',
		'source_route'  => '/mug',
		'image'         => 'media/social.jpg',
		'images'        => array(
			array(
				'src' => 'media/social.jpg',
				'alt' => 'Clay mug',
			),
		),
	),
	array(
		'name'          => 'Clay mug',
		'slug'          => 'clay-mug',
		'regular_price' => '12.00',
		'image'         => 'media/share.jpg',
		'images'        => array_map(
			static fn( string $name ): array => array(
				'src' => 'media/' . $name,
				'alt' => 'Clay mug',
			),
			array( 'share.jpg', 'phone.jpg', 'desktop.jpg', 'back.jpg' )
		),
	),
	array(
		'name'          => 'Tier program',
		'slug'          => 'tier-program',
		'regular_price' => '30.00',
		'image'         => 'media/tier.svg',
		'images'        => array(
			array(
				'src' => 'media/tier.svg',
				'alt' => 'Tier system',
			),
			array(
				'src' => 'media/hip-2.webp',
				'alt' => 'Hip mobility',
			),
		),
	),
);
$artifact  = array(
	'entrypoint' => 'index.html',
	'files'      => array(
		array(
			'path'    => 'index.html',
			'content' => '<main><h1>Store</h1><img src="media/tier.svg" alt="Tier system"><img src="media/hip-2.webp" alt="Hip mobility"></main>',
		),
		array(
			'path'    => 'mug/index.html',
			'content' => '<main><h1>Clay mug</h1><img src="../media/phone.jpg" alt="Clay mug"><img src="../media/tablet.jpg" alt="Clay mug"><img src="../media/desktop.jpg" alt="Clay mug"><img src="../media/back.jpg" alt="Back"></main>',
		),
		array(
			'path'    => 'shop/index.html',
			'content' => '<main><h1>Shop</h1><picture><source media="(max-width:320px)" srcset="../media/card-2x.jpg"><img src="../media/card.jpg" alt="Clay mug"></picture><img src="../media/edge.jpg" alt="Detail"><img src="../media/back.jpg" alt="Back"></main>',
		),
		array(
			'path'      => 'media/tier.svg',
			'content'   => $svg,
			'mime_type' => 'image/svg+xml',
		),
		array(
			'path'           => 'media/hip-2.webp',
			'content_base64' => base64_encode( $webp ),
			'mime_type'      => 'image/webp',
		),
		array(
			'path'    => 'content-index.json',
			'content' => json_encode(
				array(
					'schema'   => 'capture/content-index/v1',
					'products' => $catalog,
				)
			),
		),
	),
);
foreach ( $photos as $name => $bytes ) {
	$artifact['files'][] = array(
		'path'           => 'media/' . $name,
		'content_base64' => base64_encode( $bytes ),
		'mime_type'      => 'image/jpeg',
	);
}
$extracted = Static_Site_Importer_Content_Index::extract( $artifact );
$plan      = ( new ArtifactCompiler() )->compile( $extracted['artifact'] )->toArray()['source_reports']['wordpress_site_plan'];
$theme_uri = 'https://example.test/theme';
$resolved  = ( new WordPressSitePlanResolver() )->resolve(
	$plan,
	array(
		'theme_uri'            => $theme_uri,
		'runtime_capabilities' => array( 'products' ),
	)
);
$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::plan_runtime_lifecycle( $plan, array( 'runtime_lifecycle_phase' => 'prepare' ) );
$lifecycle = Static_Site_Importer_Entity_Materializer_Registry::with_resolved_binding_manifests( $lifecycle, $resolved );
$prepared  = array(
	'plan'        => $plan,
	'resolved'    => $resolved,
	'theme_dir'   => sys_get_temp_dir() . '/ssi-shared-media-theme',
	'theme'       => array( 'uri' => $theme_uri ),
	'destination' => array( 'mode' => 'new_theme' ),
	'args'        => array(),
);

// Products seed before pages, through the production image resolver.
$resolver = new ReflectionMethod( Static_Site_Importer_Prepared_Plan_Application::class, 'resolve_product_image_references' );
$images   = $resolver->invoke( null, $lifecycle, $prepared );
$result   = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( $lifecycle, array( 'resolved_product_images' => $images ) );
$assert( null === $result['error'], 'Product materializes.', $result['error'] );
$product = null;
$mug     = null;
$set     = null;
foreach ( $GLOBALS['saved_products'] as $saved ) {
	if ( 'tier-program' === ( $saved->data['set_slug'] ?? '' ) ) {
		$product = $saved;
	} elseif ( 'clay-mug-set' === ( $saved->data['set_slug'] ?? '' ) ) {
		$set = $saved;
	} elseif ( 'clay-mug' === ( $saved->data['set_slug'] ?? '' ) ) {
		$mug = $saved;
	}
}
$assert( null !== $product, 'Product persists.' );
$assert( ! str_contains( json_encode( $result['reports'] ), 'unsupported_control_attribute' ), 'No product image loss is reported.', $result['reports'] );

// Pages then resolve their media through the import's Media Library path.
$state       = $prepared;
$resolutions = Static_Site_Importer_Media_Library_Materializer::resolve_plan_assets( $state );
$assert( is_array( $resolutions ), 'Page media resolves.', $resolutions );
$page_ids = array();
foreach ( $plan['assets'] as $asset ) {
	if ( isset( $resolutions[ $asset['token'] ] ) ) {
		$page_ids[ basename( $asset['source_path'] ) ] = $resolutions[ $asset['token'] ]['id'];
	}
}
$assert( isset( $page_ids['tier.svg'], $page_ids['hip-2.webp'] ), 'Page content binds both images as attachments.', $page_ids );
$assert( $page_ids['tier.svg'] === $product->data['set_image_id'], 'The SVG product image is the attachment page content uses.', array( $page_ids, $product->data ) );
$assert( array( $page_ids['hip-2.webp'] ) === $product->data['set_gallery_image_ids'], 'The WebP gallery image is the attachment page content uses.', array( $page_ids, $product->data ) );
$assert( $page_ids['tablet.jpg'] === $mug->data['set_image_id'], 'The product photo is the largest file the page shows of it, not the small one its data names.', array( $page_ids, $mug->data ) );
$assert( $page_ids['tablet.jpg'] === $set->data['set_image_id'], 'A product that names only a file no page shows takes the photo of its own page.', array( $page_ids, $set->data ) );
$assert( array( $page_ids['back.jpg'] ) === $mug->data['set_gallery_image_ids'], 'Other sizes of the photo are not gallery slides; another photo is.', array( $page_ids, $mug->data ) );
$assert( array( 'phone.jpg', 'desktop.jpg', 'tablet.jpg' ) === array_map( 'basename', array_keys( $images['media/share.jpg']['renditions'] ) ), 'The photo knows every size its page shows.', array_keys( $images['media/share.jpg']['renditions'] ?? array() ) );

// A listing shows the photo cut to its cards' square, in files the product's own page does not show.
$listed = $lifecycle;

$listed['entities'][]['manifest'] = array(
	'product_grids' => array(
		array(
			'source_path' => 'shop/index.html',
			'items'       => array( array( 'product' => 'clay-mug' ) ),
		),
	),
);
// The product's data also spells the photo as a root path, and names a route no page has.
foreach ( $listed['entities'] as $index => $entity ) {
	if ( 'products' === ( $entity['adapter']['entity_collection'] ?? '' ) ) {
		$listed['entities'][ $index ]['manifest']['products'][] = array(
			'slug'         => 'clay-mug',
			'image'        => '/media/share.jpg',
			'source_route' => '/no-such-page',
		);
	}
}
$images = $resolver->invoke( null, $listed, $prepared );
$assert( 'tablet.jpg' === basename( $images['/media/share.jpg']['target_path'] ), 'Card files do not stand in for the photo itself.', $images['/media/share.jpg']['target_path'] );
$assert( array( 'phone.jpg', 'desktop.jpg', 'tablet.jpg', 'card.jpg', 'card-2x.jpg' ) === array_map( 'basename', array_keys( $images['media/share.jpg']['renditions'] ) ), 'The photo of a listed product also knows its cards\' files; another cut and another photo are none. A phone\'s file stands in a picture\'s source.', array_keys( $images['media/share.jpg']['renditions'] ) );
$assert( ! array_filter( array_keys( $images['media/social.jpg']['renditions'] ?? array() ), static fn( string $path ): bool => str_contains( $path, 'card' ) ), 'A product the listing does not show has no card files.', array_keys( $images['media/social.jpg']['renditions'] ?? array() ) );
// The page's own product data spells the same file from the site root and names a route no page has.
$twice = $lifecycle;
foreach ( $twice['entities'] as $index => $entity ) {
	$collection = $entity['adapter']['entity_collection'] ?? '';
	if ( isset( $entity['manifest'][ $collection ] ) ) {
		$twice['entities'][ $index ]['manifest'][ $collection ][] = array(
			'image'        => '/media/share.jpg',
			'source_route' => '/no-such-page',
		);
	}
}
$twice = $resolver->invoke( null, $twice, $prepared );
$assert( isset( $twice['/media/share.jpg'] ) && $twice['/media/share.jpg'] === $twice['media/share.jpg'], 'One file named two ways is one photo.', array_map( static fn( array $image ): string => $image['target_path'], $twice ) );
echo "Woo product shared media attachments smoke passed.\n";
