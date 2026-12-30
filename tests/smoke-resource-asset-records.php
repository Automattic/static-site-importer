<?php
/**
 * Capture resource record intake, destination ownership and native editor output contract.
 *
 * Documents and video become attachment-bound plan assets with every
 * reference rewritten; captured fonts stay theme-owned behind theme.json
 * fontFace and verified theme writes.
 *
 * @package StaticSiteImporter
 */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-image-assets.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-public-error-projection.php';
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code, public string $message = '', public mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};

// The committed export was produced with real Chromium by captureWebsite.
$captured  = json_decode( file_get_contents( __DIR__ . '/fixtures/resource-asset-capture/artifact.json' ), true );
$extracted = Static_Site_Importer_Image_Assets::extract( $captured );
$assert( is_array( $extracted ) && 8 === count( $extracted['records'] ), 'The capture receipt must identify eight resources.' );
$kinds = array();
foreach ( $extracted['records'] as $record ) {
	$kinds[ Static_Site_Importer_Image_Assets::kind( $record ) ] = ( $kinds[ Static_Site_Importer_Image_Assets::kind( $record ) ] ?? 0 ) + 1;
}
$assert( 4 === ( $kinds['font'] ?? 0 ) && 2 === ( $kinds['document'] ?? 0 ) && 1 === ( $kinds['video'] ?? 0 ) && 1 === ( $kinds['image'] ?? 0 ), 'Capture kinds must survive intake: ' . json_encode( $kinds ) );
$attachment_bound = array_filter( $extracted['records'], static fn( array $record ): bool => 'media-library' === Static_Site_Importer_Image_Assets::destination_owner( $record ) );
$assert( 4 === count( $attachment_bound ), 'Documents, video and images are attachment-bound.' );
$fonts = array_filter( $extracted['records'], static fn( array $record ): bool => 'font' === Static_Site_Importer_Image_Assets::kind( $record ) );

$compiled  = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $extracted['artifact'] )->toArray();
$plan      = $compiled['source_reports']['wordpress_site_plan'];
$by_source = array_column( $plan['assets'], null, 'source_path' );
foreach ( $extracted['records'] as $source => $record ) {
	$asset = $by_source[ $source ] ?? null;
	$assert( is_array( $asset ), 'The plan must declare every recorded resource: ' . $source );
	$assert( Static_Site_Importer_Image_Assets::plan_destination( $record, $asset ) === ( $asset['destination'] ?? '' ), 'The compiler must honor the capture-owned destination: ' . $source );
}
$image = current( array_filter( $extracted['records'], static fn( array $record ): bool => 'image' === Static_Site_Importer_Image_Assets::kind( $record ) ) );
$font  = current( $fonts );

// Exercise refusal messages at the same entry point the importer uses.
$source_url = 'https://source.example/poster.png?token=demo-credential';
$original   = array_replace( $image['original'], array( 'source_url' => $source_url ) );
$record     = array_replace( $image, array( 'original' => $original, 'source_urls' => array( $source_url ), 'references' => array() ) );
$present    = array_values( array_filter( $captured['files'], static fn( array $file ): bool => $file['path'] === $record['path'] ) );
$long_path  = 'website/media/' . str_repeat( 'a', 512 ) . '.png';
$bad_type   = array_replace( $original, array( 'content_type' => 'image/unknown' ) );
$no_size    = array_diff_key( $original, array( 'width' => true, 'height' => true ) );
foreach ( array(
	'duplicate source URL'  => array( array( 'path' => 'website/media/duplicate.png' ), 'record_invalid', 'source_urls', 'website/media/duplicate.png' ),
	'unknown content type'  => array( array( 'original' => $bad_type ), 'record_invalid', 'original_content_type', $record['path'] ),
	'missing dimensions'    => array( array( 'original' => $no_size ), 'record_invalid', 'original_width', $record['path'] ),
	'original not captured' => array( array( 'path' => 'website/media/missing.png' ), 'original_not_in_artifact', null, 'website/media/missing.png' ),
	'URL-shaped path'       => array( array( 'path' => $source_url ), 'original_not_in_artifact', null, null ),
	'long path'             => array( array( 'path' => $long_path ), 'original_not_in_artifact', null, substr( $long_path, 0, 80 ) ),
) as $case => [ $overrides, $reason, $field, $path ] ) {
	$duplicate = 'duplicate source URL' === $case;
	$invalid   = array_replace( $record, $overrides );
	$records   = $duplicate ? array( $record, $invalid ) : array( $invalid );
	$report    = array( 'path' => 'image-assets.json', 'content' => json_encode( array( 'version' => 1, 'images' => $records ) ) );
	$refused   = Static_Site_Importer_Image_Assets::extract( array( 'files' => array_merge( $present, array( $report ) ) ) );
	$assert( $refused instanceof WP_Error && 'image_resource_unresolved' === $refused->get_error_code(), $case . ': must fail intake with the existing code.' );
	$message = $refused->get_error_message();
	$assert( str_contains( $message, $reason ) && ( null === $path || str_contains( $message, $path ) ), $case . ': the message must name the check and the safe path when known.' );
	$assert( null === $field || str_contains( $message, $field ), $case . ': the message must identify the refused field.' );
	$assert( ! $duplicate || str_contains( $message, 'already used' ), $case . ': the message must explain a duplicate alias.' );
	$assert( ! str_contains( $message, 'source.example' ) && ! str_contains( $message, 'demo-credential' ) && strlen( $message ) < 512, $case . ': the message must be bounded and not disclose URLs.' );
	$data   = $refused->get_error_data();
	$public = Static_Site_Importer_Public_Error_Projection::project_public_error_data( $data, $refused->get_error_code() );
	$assert( $reason === ( $data['reason'] ?? null ) && $field === ( $data['field'] ?? null ) && $field === ( $public['field'] ?? null ), $case . ': error data must retain the reason and expose only a field token.' );
	$assert( ! isset( $public['record']['source_url'] ), $case . ': public data must not expose the source URL.' );
}

foreach ( array(
	array( $image, array( 'destination' => 'none', 'consumers' => array() ), 'none' ),
	// A resource the compiler refuses to carry, such as an animated SVG, has no plan row.
	array( $image, array(), 'none' ),
	array( $font, array(), 'theme' ),
	array( $image, array( 'destination' => 'none', 'consumers' => array( array( 'kind' => 'stylesheet' ) ) ), 'theme' ),
	array( $font, array( 'destination' => 'none', 'consumers' => array() ), 'theme' ),
) as [ $record, $asset, $expected ] ) {
	$assert( $expected === Static_Site_Importer_Image_Assets::plan_destination( $record, $asset ), 'Only an unconsumed non-font resource accepts the compiler-proven unwritten destination: ' . json_encode( $asset ) );
}
$theme_json_write = null;
foreach ( $plan['writes'] as $write ) {
	if ( 'theme.json' === $write['target_path'] ) {
		$theme_json_write = $write;
	}
}
$assert( is_array( $theme_json_write ), 'Captured fonts must produce theme.json.' );
$faces = json_decode( (string) ( $theme_json_write['canonical_payload'] ?? $theme_json_write['payload']['data'] ), true )['settings']['typography']['fontFamilies'][0]['fontFace'] ?? array();
$assert( 2 === count( $faces ) && 'Garden Sans' === $faces[0]['family'], 'theme.json fontFace must own the captured family.' );
foreach ( $faces as $face ) {
	$assert( str_starts_with( (string) $face['src'], 'file:./assets/website/media/' ), 'Each fontFace src must be a theme-relative file.' );
}

// Attachment-bound documents and video resolve every content, menu and head
// reference to the one attachment URL; fonts resolve to their theme files.
$resolutions = array();
foreach ( $plan['assets'] as $asset ) {
	if ( 'media_library' === ( $asset['destination'] ?? '' ) ) {
		$resolutions[ $asset['token'] ] = array( 'id' => 73 + count( $resolutions ), 'url' => 'https://destination.example/uploads/' . basename( $asset['source_path'] ) );
	}
}
$assert( 4 === count( $resolutions ), 'Exactly the attachment-bound assets may carry resolutions.' );
$resolved = ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $plan, array( 'theme_uri' => 'https://destination.example/themes/fixture', 'attachment_resolutions' => $resolutions ) );
$markup   = $resolved['pages'][0]['resolved_block_markup'];
foreach ( $resolutions as $attachment ) {
	$assert( substr_count( $markup, $attachment['url'] ) >= 1, 'Materialized markup must reference the attachment URL for ' . $attachment['url'] );
}
$assert( ! str_contains( $markup, 'wordpress-site-plan:asset' ) && ! str_contains( $markup, '/media/terms.pdf' ) && ! str_contains( $markup, '/media/download.zip' ), 'No token or source path may survive in materialized markup.' );
$assert( str_contains( $markup, '<!-- wp:file' ) && str_contains( $markup, '<!-- wp:video' ), 'Documents and video must remain native blocks.' );
$nav = $resolved['menus'][0]['resolved_block_markup'] ?? '';
$assert( '' !== $nav && str_contains( $nav, $resolutions[ $by_source['website/media/terms.pdf']['token'] ]['url'] ), 'The navigation link must resolve to the document attachment.' );
$fonts_css = null;
$written_targets = array();
foreach ( $resolved['writes'] as $write ) {
	$written_targets[] = $write['target_path'];
	if ( str_ends_with( $write['target_path'], 'fonts.css' ) ) {
		$fonts_css = $write['payload']['data'];
	}
}
$assert( is_string( $fonts_css ) && ! str_contains( $fonts_css, 'wordpress-site-plan:asset' ) && 2 === substr_count( $fonts_css, '@font-face' ), 'Imported @font-face rules must resolve their sources.' );
foreach ( $fonts as $source => $font ) {
	$assert( in_array( 'assets/' . $source, $written_targets, true ), 'Theme-owned fonts must keep their theme write: ' . $source );
	$assert( str_contains( $fonts_css, "media/$source" ) || str_contains( $fonts_css, basename( $source ) ), 'The @font-face rules must reference the theme-owned file: ' . basename( $source ) );
}
foreach ( $attachment_bound as $source => $record ) {
	$assert( ! in_array( 'assets/' . $source, $written_targets, true ), 'Attachment-bound resources must not keep a theme copy: ' . $source );
}

// Conflicting destination ownership fails explicitly, never placeholder:
// a font claiming the Media Library and a document claiming the theme.
foreach ( array( 4 => 'media-library', 0 => 'theme' ) as $conflicting_asset => $conflicting_owner ) {
	$lying = $captured;
	foreach ( $lying['files'] as $index => $file ) {
		if ( 'capture-receipt.json' !== basename( (string) ( $file['path'] ?? '' ) ) ) {
			continue;
		}
		$data                                   = json_decode( (string) $file['content'], true );
		$data['assets'][ $conflicting_asset ]['destination_owner'] = $conflicting_owner;
		$lying['files'][ $index ]['content']     = json_encode( $data );
	}
	$refused = Static_Site_Importer_Image_Assets::extract( $lying );
	$assert( $refused instanceof WP_Error, 'An asset claiming ' . $conflicting_owner . ' ownership against its kind must fail intake.' );
	// The refusal names the record, so a failed import says which resource to fix.
	$named = $refused->get_error_data();
	$assert( 'record_invalid' === ( $named['reason'] ?? null ) && $data['assets'][ $conflicting_asset ]['source_urls'][0] === ( $named['record']['source_url'] ?? null ), 'A refused record must be named in the error data.' );
}

// Verification is digest- and signature-bound for every non-image kind.
$bytes_by_source = array();
foreach ( $captured['files'] as $file ) {
	if ( isset( $file['content_base64'] ) ) {
		$bytes_by_source[ $file['path'] ] = base64_decode( $file['content_base64'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixture transport.
	}
}
foreach ( $extracted['records'] as $source => $record ) {
	if ( 'image' === Static_Site_Importer_Image_Assets::kind( $record ) ) {
		continue;
	}
	$assert( Static_Site_Importer_Image_Assets::verify_bytes( $bytes_by_source[ $source ], $record ), 'Captured bytes must verify against the record: ' . $source );
	$wrong_digest           = $record;
	$wrong_digest['original'] = array_merge( $record['original'], array( 'sha256' => str_repeat( '0', 64 ) ) );
	$assert( ! Static_Site_Importer_Image_Assets::verify_bytes( $bytes_by_source[ $source ], $wrong_digest ), 'A wrong digest must fail: ' . $source );
	$served_mime           = $record;
	$served_mime['original'] = array_merge( $record['original'], array( 'content_type' => 'application/octet-stream' ) );
	$assert( ! Static_Site_Importer_Image_Assets::verify_bytes( $bytes_by_source[ $source ], $served_mime ), 'The served MIME must never substitute the byte signature: ' . $source );
}

// Exercise the real media resolution, theme verification and write helpers with
// only the WordPress upload/database boundary stubbed below.
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-media-library-materializer.php';
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function wp_delete_file( $file ) { unlink( $file ); }
function wp_getimagesize( $file ) { return getimagesize( $file ); }
function get_posts( $args ) { return array(); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function sanitize_title( $title ) { return $title; }
function sanitize_file_name( $name ) { return $name; }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function wp_upload_bits( $name, $unused, $bytes ) {
	$file = $GLOBALS['ssi_record_test_dir'] . '/' . $name;
	file_put_contents( $file, $bytes );
	return array( 'file' => $file, 'error' => false );
}
function wp_check_filetype( $file ) { return array( 'type' => 'image/png' ); }
function wp_insert_attachment( ...$args ) { return ++$GLOBALS['ssi_record_test_attachments']; }
function wp_get_attachment_url( $id ) { return 'https://destination.example/uploads/' . $id . '.png'; }
function wp_generate_attachment_metadata( ...$args ) { return array(); }
function wp_update_attachment_metadata( ...$args ) {}
function update_post_meta( ...$args ) {}
function _wp_relative_upload_path( $path ) { return basename( $path ); }
function add_filter( ...$args ) {}
function remove_filter( ...$args ) {}

$test_dir = get_temp_dir() . 'ssi-record-test-' . wp_generate_uuid4();
wp_mkdir_p( $test_dir );
$GLOBALS['ssi_record_test_dir'] = $test_dir;
try {
	foreach ( array( 'head-only', 'block-consumed', 'head-wrong-digest', 'head-wrong-mime', 'block-wrong-digest' ) as $case ) {
		$block = str_starts_with( $case, 'block-' );
		$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAABQAAAAUCAIAAAAC64paAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAG0lEQVQ4jWP8z0A+YKJA76jmUc2jmkc1U0EzACKcASfaaIZkAAAAAElFTkSuQmCC' );
		$artifact = array(
			'entrypoint' => 'index.html',
			'files' => array(
				array( 'path' => 'index.html', 'content' => '<html><head><link rel="apple-touch-icon" href="/media/apple-touch-icon.png"></head><body><main><h1>Recorded icon</h1>' . ( $block ? '<img src="/media/apple-touch-icon.png" alt="Icon">' : '' ) . '</main></body></html>' ),
				array( 'path' => 'media/apple-touch-icon.png', 'content_base64' => base64_encode( $png ) ),
			),
		);
		$record = array( 'kind' => 'image', 'original' => array( 'source_url' => 'https://source.example/media/apple-touch-icon.png', 'sha256' => hash( 'sha256', $png ), 'content_type' => 'image/png', 'width' => 20, 'height' => 20, 'alpha' => false ) );
		if ( str_ends_with( $case, 'wrong-digest' ) ) {
			$record['original']['sha256'] = str_repeat( '0', 64 );
		}
		if ( str_ends_with( $case, 'wrong-mime' ) ) {
			$record['original']['content_type'] = 'image/jpeg';
		}
		$case_plan = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $artifact )->toArray()['source_reports']['wordpress_site_plan'];
		$icon = array_column( $case_plan['assets'], null, 'source_path' )['media/apple-touch-icon.png'];
		$assert( ( $block ? 'media_library' : 'theme' ) === $icon['destination'], $case . ': destination must follow block consumers.' );
		$state = array(
			'plan' => $case_plan,
			'args' => array( 'image_asset_records' => array( 'media/apple-touch-icon.png' => $record ) ),
			'theme_dir' => $test_dir . '/theme',
			'resolved' => ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $case_plan, array( 'theme_uri' => 'https://destination.example/themes/fixture' ) ),
			'applied' => array( 'attachments' => array() ),
		);
		$GLOBALS['ssi_record_test_attachments'] = 0;
		$media = Static_Site_Importer_Media_Library_Materializer::resolve_plan_assets( $state );
		if ( 'block-wrong-digest' === $case ) {
			$assert( is_wp_error( $media ) && 'image_resource_unresolved' === $media->code && 'assets/media/apple-touch-icon.png' === ( $media->get_error_data()['source_path'] ?? null ), $case . ': recorded upload must still verify, naming its source.' );
			continue;
		}
		$assert( ! is_wp_error( $media ), $case . ': media resolution must succeed.' );
		$verified = Static_Site_Importer_Media_Library_Materializer::verify_record_theme_writes( $state );
		if ( str_contains( $case, 'wrong-' ) ) {
			$assert( is_wp_error( $verified ) && 'image_resource_unresolved' === $verified->code, $case . ': unverified theme bytes must fail.' );
			$assert( 0 === $GLOBALS['ssi_record_test_attachments'], $case . ': no attachment may be created.' );
			continue;
		}
		$assert( true === $verified, $case . ': theme writes must verify.' );
		$assert( ( $block ? 1 : 0 ) === $GLOBALS['ssi_record_test_attachments'] && ( $block ? 1 : 0 ) === count( $state['applied']['attachments'] ), $case . ': exactly one attachment only for a block consumer.' );
		$final = ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $case_plan, array( 'theme_uri' => 'https://destination.example/themes/fixture', 'attachment_resolutions' => $media ) );
		foreach ( $final['writes'] as $write ) {
			if ( $icon['target_path'] === $write['target_path'] ) {
				$result = Static_Site_Importer_Site_Plan_Persistence::write_file( $state['theme_dir'], $write );
				$assert( ! is_wp_error( $result ) && $png === file_get_contents( $state['theme_dir'] . '/' . $icon['target_path'] ), $case . ': verified icon bytes must land in the theme.' );
			}
		}
		$assert( $block ? ! file_exists( $state['theme_dir'] . '/' . $icon['target_path'] ) : is_file( $state['theme_dir'] . '/' . $icon['target_path'] ), $case . ': only head-owned artwork keeps a theme file.' );
		if ( ! $block ) {
			unlink( $state['theme_dir'] . '/' . $icon['target_path'] );
		}
	}

	// A two-source video: the block-consumed MP4 goes to the media library, the <source>-only WebM stays in the theme.
	$mp4  = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom";
	$webm = "\x1a\x45\xdf\xa3\x01\0\0\0\0\0\0\x1fB\x82\x84webm";
	$video_artifact = array(
		'entrypoint' => 'index.html',
		'files' => array(
			array( 'path' => 'index.html', 'content' => '<html><body><main><h1>Clip</h1><video autoplay loop muted playsinline src="/media/clip.mp4"><source src="/media/clip.mp4"><source src="/media/clip.webm"></video></main></body></html>' ),
			array( 'path' => 'media/clip.mp4', 'content_base64' => base64_encode( $mp4 ) ),
			array( 'path' => 'media/clip.webm', 'content_base64' => base64_encode( $webm ) ),
		),
	);
	$video_records = array(
		'media/clip.mp4' => array( 'kind' => 'video', 'original' => array( 'source_url' => 'https://source.example/media/clip.mp4', 'sha256' => hash( 'sha256', $mp4 ), 'content_type' => 'video/mp4' ) ),
		'media/clip.webm' => array( 'kind' => 'video', 'original' => array( 'source_url' => 'https://source.example/media/clip.webm', 'sha256' => hash( 'sha256', $webm ), 'content_type' => 'video/webm' ) ),
	);
	$video_plan = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( $video_artifact )->toArray()['source_reports']['wordpress_site_plan'];
	$video_assets = array_column( $video_plan['assets'], null, 'source_path' );
	$assert( 'media_library' === ( $video_assets['media/clip.mp4']['destination'] ?? null ), 'video: block-consumed MP4 must go to the media library.' );
	$assert( 'theme' === ( $video_assets['media/clip.webm']['destination'] ?? null ), 'video: source-only WebM must stay in the theme.' );
	$video_state = array(
		'plan' => $video_plan,
		'args' => array( 'image_asset_records' => $video_records ),
		'theme_dir' => $test_dir . '/video-theme',
		'resolved' => ( new Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver() )->resolve( $video_plan, array( 'theme_uri' => 'https://destination.example/themes/fixture' ) ),
		'applied' => array( 'attachments' => array() ),
	);
	$GLOBALS['ssi_record_test_attachments'] = 0;
	$video_media = Static_Site_Importer_Media_Library_Materializer::resolve_plan_assets( $video_state );
	$assert( ! is_wp_error( $video_media ), 'video: media resolution must succeed. ' . ( is_wp_error( $video_media ) ? $video_media->code . ' ' . $video_media->message : '' ) );
	$assert( 1 === $GLOBALS['ssi_record_test_attachments'] && 1 === count( $video_state['applied']['attachments'] ), 'video: exactly one attachment must be created.' );
	$assert( true === Static_Site_Importer_Media_Library_Materializer::verify_record_theme_writes( $video_state ), 'video: theme writes must verify.' );
} finally {
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $test_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $files as $file ) {
		$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
	}
	rmdir( $test_dir );
}

echo "Capture resource asset record contract passed.\n";
