<?php
/**
 * Regression coverage for server-code checks at static asset admission.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI smoke using filesystem and output without WordPress.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';

$png = file_get_contents( __DIR__ . '/fixtures/shared-image-background/shared.png' );
if ( false === $png ) {
	fwrite( STDERR, "Could not read the PNG fixture.\n" );
	exit( 1 );
}

// Embed incidental bytes in a private ancillary chunk before IEND, keeping the PNG intact.
$chunk_data = "<?php\x00<?=\xff<? \x03";
$chunk      = 'ssIt' . $chunk_data;
$dotted_png = substr( $png, 0, -12 ) . pack( 'N', strlen( $chunk_data ) ) . $chunk . pack( 'N', crc32( $chunk ) ) . substr( $png, -12 );

// A 5×1 grayscale PNG. A stored DEFLATE block keeps the pixel bytes literal in IDAT.
$png_chunk = static function ( string $type, string $data ): string {
	return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
};
$echo_png = "\x89PNG\r\n\x1a\n"
	. $png_chunk( 'IHDR', pack( 'NNCCCCC', 5, 1, 8, 0, 0, 0, 0 ) )
	. $png_chunk( 'IDAT', gzcompress( "\0<?=?>", 0 ) )
	. $png_chunk( 'IEND', '' );

$cases = array(
	array( 'x.php.png', array( 'content' => $png ), 'non_static_extension' ),
	array( 'x.phtml.jpg', array( 'content' => 'fixture' ), 'non_static_extension' ),
	array( 'x.PHP.gif', array( 'content' => 'fixture' ), 'non_static_extension' ),
	array( 'x.phar.svg', array( 'content' => '<svg/>' ), 'non_static_extension' ),
	array( 'x.php6.v2.png', array( 'content' => $png ), 'non_static_extension' ),
	array( 'x.pht.png', array( 'content' => $png ), 'non_static_extension' ),
	array( 'x.phps.png', array( 'content' => $png ), 'non_static_extension' ),
	array( 'x.cgi.png', array( 'content' => $png ), 'non_static_extension' ),
	array( 'echo-pixels.PNG', array( 'content_base64' => base64_encode( $echo_png ) ), '' ),
	array( 'echo-pixels.php.png', array( 'content' => $echo_png ), 'non_static_extension' ),
	array( 'wrong-extension.jpg', array( 'content' => $echo_png ), 'server_side_code' ),
	array( 'not-an-image.png', array( 'content' => 'not PNG <?=?>' ), 'server_side_code' ),
	array( 'marker.png', array( 'content' => $echo_png . '<?php echo 1; ?>' ), 'server_side_code' ),
	array( 'leading-short.png', array( 'content' => ' <?= 1 ' . $png ), 'server_side_code' ),
	array( 'short-marker.woff2', array( 'content' => "wOF2\x00<? /* fixture */ ?>" ), 'server_side_code' ),
	array( 'logo.png', array( 'content' => $png ), '' ),
	array( 'logo.v2.png', array( 'content_base64' => base64_encode( $png ) ), '' ),
	array( 'logo.9f1abcd.png', array( 'content' => $dotted_png ), '' ),
	array( 'font.woff2', array( 'content' => "wOF2\x00<?phpExtra<?\t\x00" ), '' ),
	array( 'jquery.min.js', array( 'content' => 'void 0;' ), '' ),
	array( 'folder.php/logo.png', array( 'content' => $png ), '' ),
);

$failed = false;
foreach ( $cases as list( $name, $payload, $reason ) ) {
	$file   = array( 'path' => 'website/assets/' . $name ) + $payload;
	$result = Static_Site_Importer_Content_Policy::admit_artifact( array( 'files' => array( $file ) ) );
	if ( '' === $reason ) {
		$valid = is_array( $result ) && array( $file ) === $result['artifact']['files'] && array() === $result['findings'];
	} else {
		$valid = is_array( $result ) && array() === $result['artifact']['files'] && 1 === count( $result['findings'] )
			&& Static_Site_Importer_Content_Policy::FILE_SKIPPED === $result['findings'][0]['code']
			&& $file['path'] === $result['findings'][0]['source_path']
			&& $reason === $result['findings'][0]['reason_code'];
	}
	if ( ! $valid || ( 'non_static_extension' !== $reason ) !== Static_Site_Importer_Content_Policy::is_companion_asset_path( $file['path'] ) ) {
		fwrite( STDERR, "Unexpected asset policy decision for $name.\n" );
		$failed = true;
	}
}

if ( $failed ) {
	exit( 1 );
}
echo "Static asset filename and byte checks passed.\n";
