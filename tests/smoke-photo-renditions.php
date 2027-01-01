<?php
/**
 * The sizes a page shows one photo in are sizes of one attachment.
 *
 * WordPress lists every size of the attachment's own ratio in `srcset`, so a
 * visitor gets the source's own file where it has the size the page needs. A
 * file cut to another shape is a size of that shape. The
 * page's sharing image does not replace the photo its product has.
 *
 * Run: php tests/smoke-photo-renditions.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone smoke stubs WordPress.

define( 'ABSPATH', __DIR__ . '/' );
$uploads = sys_get_temp_dir() . '/ssi-photo-renditions-' . bin2hex( random_bytes( 6 ) );
mkdir( $uploads );
$GLOBALS['uploads']  = $uploads;
$GLOBALS['metadata'] = array();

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
function wp_check_filetype(): array {
	return array( 'type' => 'image/png' ); }
function wp_getimagesize( string $file ): array|false {
	return getimagesize( $file ); }
function sanitize_file_name( string $name ): string {
	return $name; }
function wp_strip_all_tags( string $text ): string {
	return $text; }
function is_wp_error(): bool {
	return false; }
function get_posts(): array {
	return array(); }
function update_post_meta(): void {}
function wp_upload_bits( string $name, mixed $unused, string $bytes ): array {
	file_put_contents( $GLOBALS['uploads'] . '/' . $name, $bytes );
	return array( 'file' => $GLOBALS['uploads'] . '/' . $name ); }
function wp_insert_attachment(): int {
	return 7; }
function wp_generate_attachment_metadata( int $id, string $file ): array {
	list( $width, $height ) = getimagesize( $file );
	return array(
		'width'  => $width,
		'height' => $height,
		'file'   => basename( $file ),
		'sizes'  => array(
			'medium' => array(
				'file'   => 'made-by-core.png',
				'width'  => 300,
				'height' => 200,
			),
		),
	); }
function wp_update_attachment_metadata( int $id, array $metadata ): void {
	$GLOBALS['metadata'][ $id ] = $metadata; }
function wp_get_attachment_metadata( int $id ): array {
	return $GLOBALS['metadata'][ $id ]; }
function wp_image_matches_ratio( int $width, int $height, int $other_width, int $other_height ): bool {
	return abs( $height * $other_width / $width - $other_height ) <= 1; }
function get_attached_file(): string {
	return $GLOBALS['uploads'] . '/large.png'; }
function wp_get_original_image_path(): string {
	return get_attached_file(); }
function wp_get_attachment_url(): string {
	return 'https://example.test/uploads/large.png'; }
function trailingslashit( string $path ): string {
	return rtrim( $path, '/' ) . '/'; }
function wp_unique_filename( string $dir, string $name ): string {
	return $name; }

function get_post_thumbnail_id( int $id ): int {
	return $GLOBALS['thumbnails'][ $id ] ?? 0; }
function set_post_thumbnail( int $id, int $image ): void {
	$GLOBALS['thumbnails'][ $id ] = $image; }
function attachment_url_to_postid(): int {
	return 9; }
function parse_blocks(): array {
	return array(); }

require dirname( __DIR__ ) . '/includes/class-static-site-importer-media-library-materializer.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-route-head-metadata.php';

$assert = static function ( bool $ok, string $message, mixed $actual = null ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message . ' ' . var_export( $actual, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test failure detail.
	}
};
$png    = static function ( int $width, int $height ): string {
	ob_start();
	imagepng( imagecreatetruecolor( $width, $height ) );
	return (string) ob_get_clean();
};
$large  = $png( 900, 600 );
$phone  = $png( 480, 320 );
$result = Static_Site_Importer_Media_Library_Materializer::plan_image_attachment(
	'/themes/shop',
	'assets/large.png',
	$large,
	'',
	null,
	array(
		'assets/phone.png'  => $phone,
		'assets/square.png' => $png( 320, 320 ),
		'assets/large.png'  => $large,
	)
);
$assert( 7 === $result['id'], 'The photo is one attachment.', $result );
$sizes = $GLOBALS['metadata'][7]['sizes'];
$assert( array( 300, 480, 320 ) === array_column( $sizes, 'width' ), 'The attachment keeps its own sizes and gains the source sizes; the original is no extra size.', $sizes );
$assert( array( 'square.png', 320, 320 ) === array( $sizes['ssi-source-320x320']['file'] ?? '', $sizes['ssi-source-320x320']['width'] ?? 0, $sizes['ssi-source-320x320']['height'] ?? 0 ), 'A file cut to another shape is named after both its sides.', $sizes );
$added = $sizes['ssi-source-480'];
$assert( 'assets/phone.png' === ( $added['ssi-source'] ?? '' ) && 'assets/square.png' === ( $sizes['ssi-source-320x320']['ssi-source'] ?? '' ), 'Each source size names the file it is.', $sizes );
$assert( 'phone.png' === $added['file'] && 320 === $added['height'] && file_get_contents( $uploads . '/phone.png' ) === $phone, 'The size is the source file itself.', $added );
$assert( array() === glob( sys_get_temp_dir() . '/ssi-media-*/shop/assets/*' ), 'Staged files are removed.' );

$GLOBALS['thumbnails'] = array( 21 => 7 );
$page  = array(
	'document_metadata' => array(
		'meta' => array(
			array(
				'property' => 'og:image',
				'content'  => 'https://example.test/share.jpg',
			),
		),
	),
);
$state = array(
	'theme'         => array( 'uri' => 'https://example.test/theme' ),
	'theme_dir'     => $uploads,
	'args'          => array( 'native_site_identity_evidence' => array( 'icon' => true ) ),
	'resolved'      => array( 'pages' => array() ),
	'source_ids'    => array(
		'mug.html'  => 21,
		'news.html' => 22,
	),
	'ordered_pages' => array(
		array(
			'source_path'  => 'mug.html',
			'product_data' => array( 'name' => 'Clay mug' ),
		) + $page,
		array( 'source_path' => 'news.html' ) + $page,
	),
);
Static_Site_Importer_Media_Library_Materializer::materialize( $state );
$assert( 7 === $GLOBALS['thumbnails'][21], 'A sharing image does not replace the product photo.', $GLOBALS['thumbnails'] );
$assert( 9 === ( $GLOBALS['thumbnails'][22] ?? 0 ), 'An ordinary page still takes its sharing image.', $GLOBALS['thumbnails'] );
array_map( 'unlink', glob( $uploads . '/*' ) );
rmdir( $uploads );
echo "Photo renditions smoke passed.\n";
