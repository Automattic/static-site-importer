<?php
/**
 * Under the default inert policy, nothing an import publishes on the site origin is an active document.
 *
 * Covers SVG files (inline, base64 and reference-backed) admitted with their
 * active content removed, XML documents left out, capture records following a
 * sanitized SVG, the write boundary for theme and companion files, inline SVG
 * icons on form buttons, reference-backed HTML through the client-script
 * policy, and a clean logo whose artwork must survive unchanged.
 *
 * Run from the repository root:
 * php tests/smoke-inert-active-documents.php
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI smoke using filesystem and output without WordPress.
require_once __DIR__ . '/fixtures/core-html-api.php';

// Real KSES for the generated companion renderer, without booting a site.
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
define( 'ABSPATH', $wp_root . '/' );
define( 'WPINC', 'wp-includes' );
foreach ( array( 'plugin.php', 'compat.php', 'utf8.php', 'formatting.php', 'functions.php', 'kses.php', 'class-wp-error.php', 'load.php' ) as $file ) {
	require_once $wp_root . '/wp-includes/' . $file;
}
add_filter( 'pre_option', static fn( $value, $name ) => 'blog_charset' === $name ? 'UTF-8' : ( $GLOBALS['ssi_test_options'][ $name ] ?? '' ), 10, 2 );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-image-assets.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-request-bundle.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures   = array();
$assertions = 0;
$assert     = static function ( bool $condition, string $label ) use ( &$failures, &$assertions ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

$hostile_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" onload="window.ran=1"><script>window.ran=2</script><foreignObject width="10" height="10"><div xmlns="http://www.w3.org/1999/xhtml"><img src="x" onerror="window.ran=3"/></div></foreignObject><a href="javascript:window.ran=4"><rect width="10" height="10" fill="#c00"/></a></svg>';
$active      = static function ( string $svg ): bool {
	return (bool) preg_match( '/<script|onload|onerror|javascript:|foreignObject/i', $svg );
};
$reader_for  = static function ( array $payloads ): object {
	return new class( $payloads ) {
		public function __construct( private array $payloads ) {}
		public function read( array $reference ): string {
			if ( ! isset( $this->payloads[ $reference['id'] ] ) ) {
				throw new RuntimeException( 'Missing test payload.' );
			}
			return $this->payloads[ $reference['id'] ];
		}
	};
};
$reference   = static fn( string $id, string $bytes ): array => array(
	'schema' => 'blocks-engine/payload-reference/v1',
	'id'     => $id,
	'bytes'  => strlen( $bytes ),
	'sha256' => hash( 'sha256', $bytes ),
);
$admitted_file = static function ( array $result, string $path ): ?array {
	foreach ( is_array( $result ) ? $result['artifact']['files'] : array() as $file ) {
		if ( $path === $file['path'] ) {
			return $file;
		}
	}
	return null;
};
$finding_for = static function ( array $result, string $path ): ?array {
	foreach ( is_array( $result ) ? $result['findings'] : array() as $finding ) {
		if ( $path === ( $finding['path'] ?? '' ) ) {
			return $finding;
		}
	}
	return null;
};
$file_text = static function ( ?array $file ): string {
	if ( null === $file ) {
		return '';
	}
	return isset( $file['content'] ) ? (string) $file['content'] : (string) base64_decode( (string) ( $file['content_base64'] ?? '' ), true );
};

// 1. An SVG carrying script is admitted only as inert artwork, in every encoding.
$svg_reference = $reference( 'assets/hostile.svg', $hostile_svg );
$admission     = Static_Site_Importer_Content_Policy::admit_artifact(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			array( 'path' => 'website/index.html', 'content' => '<main><img src="assets/inline.svg"></main>' ),
			array( 'path' => 'website/assets/inline.svg', 'content' => $hostile_svg ),
			array( 'path' => 'website/assets/encoded.svg', 'content_base64' => base64_encode( $hostile_svg ) ),
			array( 'path' => 'website/assets/referenced.svg', 'payload_reference' => $svg_reference ),
			array( 'path' => 'website/assets/broken.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg"><script>' ),
			array( 'path' => 'website/sitemap.xml', 'content' => '<?xml version="1.0"?><x:script xmlns:x="http://www.w3.org/1999/xhtml">window.ran=5</x:script>' ),
		),
	),
	$reader_for( array( 'assets/hostile.svg' => $hostile_svg ) )
);
$assert( is_array( $admission ), 'svg-admission-succeeds' );
foreach ( array( 'website/assets/inline.svg' => 'content', 'website/assets/encoded.svg' => 'content_base64', 'website/assets/referenced.svg' => 'content' ) as $path => $encoding ) {
	$file = $admitted_file( $admission, $path );
	$text = $file_text( $file );
	$assert( null !== $file && isset( $file[ $encoding ] ), 'svg-kept-in-its-encoding:' . $path );
	$assert( '' !== $text && ! $active( $text ) && str_contains( $text, '<rect' ) && str_contains( $text, 'fill="#c00"' ), 'svg-sanitized-keeps-artwork:' . $path );
	$assert( ! isset( $file['payload_reference'] ), 'svg-sanitized-bytes-replace-reference:' . $path );
	$assert( hash( 'sha256', $hostile_svg ) === ( $file['sanitized_from_sha256'] ?? '' ), 'svg-sanitized-keeps-source-digest:' . $path );
	$finding = $finding_for( $admission, $path );
	$assert( Static_Site_Importer_Content_Policy::SVG_SANITIZED === ( $finding['code'] ?? '' ) && 'svg_active_content_removed' === ( $finding['reason_code'] ?? '' ), 'svg-sanitized-is-reported:' . $path );
}
$broken = $finding_for( $admission, 'website/assets/broken.svg' );
$assert( null === $admitted_file( $admission, 'website/assets/broken.svg' ), 'unparseable-svg-not-published' );
$assert( Static_Site_Importer_Content_Policy::FILE_SKIPPED === ( $broken['code'] ?? '' ) && 'svg_unsanitizable' === ( $broken['reason_code'] ?? '' ), 'unparseable-svg-is-reported' );

// 2. An XML document is never published.
$xml = $finding_for( $admission, 'website/sitemap.xml' );
$assert( null === $admitted_file( $admission, 'website/sitemap.xml' ), 'xml-not-published' );
$assert( Static_Site_Importer_Content_Policy::FILE_SKIPPED === ( $xml['code'] ?? '' ) && Static_Site_Importer_Content_Policy::ACTIVE_MARKUP === ( $xml['reason_code'] ?? '' ), 'xml-is-reported' );

// 3. A clean logo keeps its exact bytes and every shape, paint and reference.
$logo = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Exported logo -->\n<svg xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\" viewBox=\"0 0 120 40\" width=\"120\" height=\"40\">\n"
	. "  <defs><linearGradient id=\"brand\" x1=\"0\" y1=\"0\" x2=\"1\" y2=\"0\"><stop offset=\"0\" stop-color=\"#0a84ff\"/><stop offset=\"1\" stop-color=\"#30d158\"/></linearGradient><path id=\"mark\" d=\"M0 0h12v12H0z\"/></defs>\n"
	. "  <path d=\"M10 30 L30 5 L50 30 Z\" fill=\"url(#brand)\"/>\n  <circle cx=\"70\" cy=\"18\" r=\"8\" fill=\"currentColor\"/>\n  <use xlink:href=\"#mark\" x=\"90\" y=\"10\"/>\n"
	. "  <text x=\"4\" y=\"38\" style=\"font-size:6px;fill:currentColor\"><tspan>Acme</tspan><tspan>Co</tspan></text>\n</svg>\n";
$clean = Static_Site_Importer_Content_Policy::admit_artifact(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			array( 'path' => 'website/index.html', 'content' => '<main>Logo</main>' ),
			array( 'path' => 'website/assets/logo.svg', 'content' => $logo ),
		),
	)
);
$assert( is_array( $clean ) && array() === $clean['findings'], 'clean-logo-not-reported' );
$assert( $logo === $file_text( $admitted_file( $clean, 'website/assets/logo.svg' ) ), 'clean-logo-keeps-exact-bytes' );
$sanitized_logo = (string) Static_Site_Importer_Svg_Sanitizer::sanitized( $logo );
foreach ( array( '<linearGradient id="brand"', '<stop offset="1" stop-color="#30d158"/>', 'fill="url(#brand)"', 'fill="currentColor"', 'viewBox="0 0 120 40"', 'xlink:href="#mark"', '<tspan>Acme</tspan><tspan>Co</tspan>' ) as $shape ) {
	$assert( str_contains( $sanitized_logo, $shape ), 'clean-logo-sanitization-keeps:' . $shape );
}
$assert( $sanitized_logo === Static_Site_Importer_Svg_Sanitizer::sanitized( $sanitized_logo ), 'sanitization-is-idempotent' );

// A drop shadow is artwork: without its effect the filter is empty and the shape is not painted.
$shadow = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 90"><defs><filter id="s"><feDropShadow in="SourceGraphic" dx="2" dy="4" stdDeviation="3" flood-color="#123" flood-opacity="0.4" result="r"/></filter></defs><rect x="20" y="20" width="120" height="50" fill="#c63" filter="url(#s)"/></svg>';
$shadow_result = Static_Site_Importer_Svg_Sanitizer::sanitize( $shadow );
$assert( ! $shadow_result['removed'] && $shadow === $shadow_result['svg'], 'drop-shadow-survives-unchanged' );
$hostile_shadow = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><filter id="s"><feDropShadow dx="2" flood-color="url(https://example.test/a)" style="flood-color:url(https://example.test/b)" href="https://example.test/c" xlink:href="javascript:window.ran=1" onload="window.ran=2" class="kept"><script>window.ran=3</script><foreignObject/><animate attributeName="href" to="javascript:window.ran=4"/></feDropShadow><feImage href="https://example.test/d"/></filter></svg>';
$assert( '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><filter id="s"><feDropShadow dx="2" class="kept"/></filter></svg>' === Static_Site_Importer_Svg_Sanitizer::sanitized( $hostile_shadow ), 'drop-shadow-carries-nothing-active' );
$curve = '<svg xmlns="http://www.w3.org/2000/svg"><path id="c" d="M0 50a50 50 0 0 1 100 0"/><text text-anchor="middle"><textPath href="#c" startOffset="50%">Round</textPath></text></svg>';
$assert( $curve === Static_Site_Importer_Svg_Sanitizer::sanitized( $curve ), 'svg-text-on-a-curve-keeps-its-start' );
$assert( ! $active( (string) Static_Site_Importer_Inert_Asset_Policy::published_bytes( $hostile_shadow, 'assets/shadow.svg' ) ), 'published-drop-shadow-carries-nothing-active' );

// Curved text, inline pictures and placed copies use the same vocabulary in
// the generated renderer and in standalone SVG files (#4723).
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-companion-plugin.php';
$descriptor = Static_Site_Importer_Companion_Plugin::scaffold(
	array(
		'schema'           => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
		'site_slug'        => 'drawing-regression',
		'runtime_features' => array(),
		'blocks'           => array(
			array(
				'name'       => 'artwork',
				'renderer'   => 'blocks-engine/svg-artwork/v1',
				'block_json' => array(
					'apiVersion' => 3,
					'name'       => 'ssi-drawing-regression/artwork',
					'attributes' => array( 'svg' => array( 'type' => 'string' ) ),
				),
			),
		),
	)
);
$renderer = $descriptor['files']['ssi-drawing-regression/blocks/artwork/render.php'] ?? '';
$assert( '' !== $renderer, 'drawing-renderer-scaffolded' );
$render_svg = static function ( string $svg ) use ( $renderer ): string {
	$attributes = array( 'svg' => $svg );
	ob_start();
	eval( '?>' . $renderer );
	return (string) ob_get_clean();
};
$wrap_svg = static fn( string $drawing ): string => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><path id="ring" d="M0 0H10"/>' . $drawing . '</svg>';
$font = 'font-family="serif" font-size="12" font-weight="700" font-style="italic" letter-spacing="3" text-anchor="middle"';
$box = 'x="100" y="10" width="60" height="60"';
$raster = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jg1sAAAAASUVORK5CYII=';
$artwork = array(
	'curve'            => '<text><textPath href="#ring" startOffset="25%" text-anchor="middle">Curve</textPath></text>',
	'rotated-text'     => '<text transform="rotate(-30)">Road</text>',
	'picture'          => '<image href="mark.png"/>',
	'moved-copy'       => '<use href="#ring" x="100"/>',
	'group-font'       => '<g font-size="12" font-weight="700" letter-spacing="3"><text>SEA</text></g>',
	'outline'          => '<text stroke="#ff0" stroke-width="4" paint-order="stroke">Outlined</text>',
	'legacy-curve'     => '<text><textPath xlink:href="#ring" startOffset="50%">Curve</textPath></text>',
	'transforms'       => '<text transform="translate(2)"><tspan transform="rotate(10)">Label</tspan></text><use href="#ring" transform="translate(3)"/>',
	'fonts'            => "<g $font><text $font><tspan $font>Label</tspan></text></g>",
	'geometry'         => "<use href=\"#ring\" $box/><image href=\"../mark.webp\" $box/>",
	'inline-raster'    => '<image href="' . $raster . '"/>',
	'legacy-picture'   => '<image xlink:href="/wp-content/uploads/mark.jpg"/>',
	'whole-drawing'    => '<text transform="rotate(-30)" stroke="gold" paint-order="stroke"><textPath startOffset="25%" href="#ring">HELLO</textPath></text><image href="mark.png"/><use href="#ring" x="100"/>',
);
foreach ( $artwork as $label => $drawing ) {
	$svg = $wrap_svg( $drawing );
	$inline = $render_svg( $svg );
	// The renderer already canonicalizes xlink:href to href for SVG references.
	$assert( str_replace( 'xlink:href=', 'href=', $svg ) === str_replace( ' />', '/>', $inline ), 'inline-drawing:' . $label );
	$assert( $svg === Static_Site_Importer_Svg_Sanitizer::inert_document( $svg )['svg'], 'file-drawing:' . $label );
	$assert( $svg === Static_Site_Importer_Inert_Asset_Policy::published_bytes( $svg, 'assets/drawing.svg' ), 'published-file-drawing:' . $label );
}
// Use core's existing self-closing spacing so this checks exact renderer bytes.
$unchanged = str_replace( '/>', ' />', $wrap_svg( '<text x="4" fill="red"><tspan x="4">Plain</tspan></text><use href="#ring"/>' ) );
$assert( $unchanged === $render_svg( $unchanged ), 'inline-working-drawing-keeps-exact-bytes' );
$assert( $unchanged === Static_Site_Importer_Svg_Sanitizer::inert_document( $unchanged )['svg'], 'file-working-drawing-keeps-exact-bytes' );
$unsafe_artwork = array(
	'outside-image'     => array( '<image width="2" href="https://other.example/x.png"/>', 'other.example' ),
	'network-image'     => array( '<image xlink:href="//other.example/x.png"/>', 'other.example' ),
	'non-raster-data'   => array( '<image href="data:image/svg+xml;base64,PHN2Zy8+"/>', 'PHN2Zy8+' ),
	'outside-use'       => array( '<use href="https://other.example/x.svg#ring"/>', 'other.example' ),
	'outside-text-path' => array( '<text><textPath href="other.svg#ring">Text</textPath></text>', 'other.svg' ),
	'outside-legacy-path' => array( '<text><textPath xlink:href="https://other.example/x.svg#ring">Text</textPath></text>', 'other.example' ),
	'absent-text-path'  => array( '<text><textPath href="#missing">Text</textPath></text>', '#missing' ),
	'handler'           => array( '<text><textPath href="#ring" onclick="bad()">Text</textPath></text>', 'onclick' ),
	'script-element'    => array( '<image href="mark.png"/><script>bad()</script>', 'bad()' ),
	'foreign-object'    => array( '<foreignObject><image href="other.png"/></foreignObject>', 'other.png' ),
	'misplaced-offset'  => array( '<rect startOffset="10%"/>', 'startOffset' ),
);
foreach ( array( 'image', 'use', 'textPath' ) as $element ) {
	foreach ( array( 'href', 'xlink:href' ) as $attribute ) {
		$unsafe_artwork[ "$element-$attribute-script-scheme" ] = array( "<$element $attribute=\" &#x6a;ava&#x09;script&#58;bad()\"/>", 'bad()' );
	}
}
foreach ( $unsafe_artwork as $label => [ $drawing, $forbidden ] ) {
	$svg = $wrap_svg( $drawing );
	foreach ( array( 'inline' => $render_svg( $svg ), 'file' => Static_Site_Importer_Svg_Sanitizer::inert_document( $svg )['svg'], 'published-file' => Static_Site_Importer_Inert_Asset_Policy::published_bytes( $svg, 'assets/drawing.svg' ) ) as $mode => $output ) {
		$assert( is_string( $output ) && str_contains( $output, 'id="ring"' ) && ! str_contains( $output, $forbidden ) && ! $active( $output ), "$mode-drawing-rejects:$label" );
	}
}

$styled = $wrap_svg( '<text><textPath href="#ring" style="fill:url(https://other.example/paint.svg#p)">Text</textPath></text>' );
$assert( ! str_contains( $render_svg( $styled ), 'other.example' ), 'inline-drawing-still-filters-style-urls' );
$assert( ! str_contains( (string) Static_Site_Importer_Svg_Sanitizer::inert_document( $styled )['svg'], 'other.example' ), 'file-drawing-still-filters-style-urls' );

// 4. Capture records that name a sanitized SVG's source bytes follow the sanitized file.
$records = array(
	'version' => 1,
	'images'  => array(
		array(
			'original'    => array(
				'source_url'   => 'https://example.test/assets/inline.svg',
				'sha256'       => hash( 'sha256', $hostile_svg ),
				'content_type' => 'image/svg+xml',
				'width'        => 10,
				'height'       => 10,
				'alpha'        => true,
			),
			'path'        => 'website/assets/inline.svg',
			'source_urls' => array( 'https://example.test/assets/inline.svg' ),
			'references'  => array(),
		),
	),
);
$captured = Static_Site_Importer_Content_Policy::admit_artifact(
	array(
		'entrypoint' => 'website/index.html',
		'files'      => array(
			array( 'path' => 'website/index.html', 'content' => '<main><img src="assets/inline.svg"></main>' ),
			array( 'path' => 'website/assets/inline.svg', 'content' => $hostile_svg ),
			array( 'path' => 'website/image-assets.json', 'content' => json_encode( $records ) ),
		),
	)
);
$images = is_array( $captured ) ? Static_Site_Importer_Image_Assets::extract( $captured['artifact'] ) : null;
$record = is_array( $images ) ? ( $images['records']['website/assets/inline.svg'] ?? null ) : null;
$bytes  = $file_text( $admitted_file( $captured, 'website/assets/inline.svg' ) );
$assert( is_array( $record ) && hash( 'sha256', $bytes ) === $record['original']['sha256'], 'capture-record-follows-sanitized-svg' );
$assert( is_array( $record ) && Static_Site_Importer_Image_Assets::verify_bytes( $bytes, $record ), 'capture-record-verifies-sanitized-bytes' );

// 5. The write boundary publishes only inert SVG and never an XML document.
$theme = sys_get_temp_dir() . '/ssi-inert-' . bin2hex( random_bytes( 6 ) );
$write = static fn( string $target, string $data ): array => array(
	'target_path' => $target,
	'source_path' => 'website/' . $target,
	'payload'     => array(
		'encoding' => 'utf8',
		'data'     => $data,
	),
);
$written = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'assets/hostile.svg', $hostile_svg ) );
$on_disk = is_file( $theme . '/assets/hostile.svg' ) ? (string) file_get_contents( $theme . '/assets/hostile.svg' ) : '';
$assert( is_array( $written ) && '' !== $on_disk && ! $active( $on_disk ) && str_contains( $on_disk, '<rect' ), 'theme-write-publishes-sanitized-svg' );
$assert( is_array( $written ) && hash( 'sha256', $on_disk ) === $written['hash'], 'theme-write-receipt-hashes-published-bytes' );
$file_hash = hash( 'sha256', $on_disk );
$again     = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'assets/hostile.svg', $hostile_svg ) );
$assert( is_array( $again ) && hash( 'sha256', (string) file_get_contents( $theme . '/assets/hostile.svg' ) ) === $file_hash, 'theme-rewrite-is-stable' );
// A file left at the declared hash by an earlier write is not reused while it is active.
file_put_contents( $theme . '/assets/stale.svg', $hostile_svg );
$stale = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'assets/stale.svg', $hostile_svg ) + array( 'payload_hash' => hash( 'sha256', $hostile_svg ) ) );
$assert( is_array( $stale ) && ! $active( (string) file_get_contents( $theme . '/assets/stale.svg' ) ), 'reconciled-active-svg-is-rewritten' );
$logo_write = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'assets/logo.svg', $logo ) );
$assert( is_array( $logo_write ) && $logo === file_get_contents( $theme . '/assets/logo.svg' ) && hash( 'sha256', $logo ) === $logo_write['payload_hash'], 'clean-logo-write-keeps-bytes-and-hash' );
$xml_write = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'feed.xml', '<rss/>' ) );
$assert( is_wp_error( $xml_write ) && 'static_site_importer_active_markup_write_refused' === $xml_write->get_error_code() && ! is_file( $theme . '/feed.xml' ), 'xml-write-refused' );
$broken_write = Static_Site_Importer_Site_Plan_Persistence::write_file( $theme, $write( 'assets/broken.svg', '<svg><script>' ) );
$assert( is_wp_error( $broken_write ) && 'static_site_importer_svg_unsanitizable' === $broken_write->get_error_code() && ! is_file( $theme . '/assets/broken.svg' ), 'unsanitizable-svg-write-refused' );
$companion = Static_Site_Importer_Inert_Asset_Policy::published_bytes( $hostile_svg, 'assets/icon.svg' );
$assert( is_string( $companion ) && ! $active( $companion ), 'companion-asset-bytes-sanitized' );
foreach ( array( 'assets/hostile.svg', 'assets/stale.svg', 'assets/logo.svg' ) as $path ) {
	@unlink( $theme . '/' . $path );
}
@rmdir( $theme . '/assets' );
@rmdir( $theme );

// 6. Inline SVG icons on form buttons reach saved markup only as inert SVG, and are reported.
$form        = '<form action="/contact" method="post"><div><label for="n">Name</label><input id="n" name="n" type="text"></div><button type="submit"><svg viewBox="0 0 24 24" width="16" height="16"><path d="M12 5v14M5 12h14"/></svg>Send</button></form>';
$compiled    = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => '<!doctype html><html><body><main>' . $form . '</main></body></html>' ) ) )->toArray();
$plan        = $compiled['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$seed_icon   = static function ( string $markup ) use ( $validated ): array {
	$forms = $validated['forms'];
	foreach ( $forms[0]['presentation_graph']['visual_parts'] as $index => $part ) {
		if ( 'inline_svg' === ( $part['kind'] ?? '' ) ) {
			$forms[0]['presentation_graph']['visual_parts'][ $index ]['markup'] = $markup;
		}
	}
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $forms ) )['forms'][0];
};
$icon_losses = static fn( array $row ): array => array_values( array_filter( $row['computed_layout_receipt']['losses'] ?? array(), static fn( array $loss ): bool => 'icon' === ( $loss['attribute'] ?? '' ) ) );
$button      = static function ( string $markup ): string {
	return preg_match( '#<button type="submit"[^>]*>(.*?)</button>#s', $markup, $match ) ? $match[1] : '';
};

$plain = $seed_icon( '<svg viewBox="0 0 24 24" width="16" height="16"><path d="M12 5v14M5 12h14"></path></svg>' );
$assert( 'mapped' === $plain['status'] && str_contains( $button( $plain['block_markup'] ), '<svg viewBox="0 0 24 24" width="16" height="16"><path d="M12 5v14M5 12h14"></path></svg>' ) && array() === $icon_losses( $plain ), 'clean-button-icon-kept-unchanged' );

$cdata      = $seed_icon( '<svg viewBox="0 0 24 24"><desc><![CDATA[><img src=x onerror=window.ran=6>]]></desc><path d="M12 5v14"/></svg>' );
$cdata_html = $button( $cdata['block_markup'] );
$assert( 'mapped' === $cdata['status'] && str_contains( $cdata_html, '<path d="M12 5v14"/>' ) && ! str_contains( $cdata_html, '<img' ) && ! str_contains( $cdata_html, '<![CDATA[' ), 'cdata-button-icon-emitted-escaped' );
$assert( 'inline_svg_icon_sanitized' === ( $icon_losses( $cdata )[0]['reason_code'] ?? '' ), 'cdata-button-icon-is-reported' );

$scripted      = $seed_icon( '<svg viewBox="0 0 24 24" onload="window.ran=7"><script>window.ran=8</script><path d="M12 5v14"/></svg>' );
$scripted_html = $button( $scripted['block_markup'] );
$assert( 'mapped' === $scripted['status'] && ! str_contains( $scripted_html, '<svg' ) && ! $active( $scripted_html ), 'scripted-button-icon-not-published' );
$assert( 'inline_svg_icon_dropped' === ( $icon_losses( $scripted )[0]['reason_code'] ?? '' ), 'scripted-button-icon-is-reported' );
$assert( array() === Static_Site_Importer_Provider_Form_Runtime_V1::valid_icon_parts( array( '<svg><script>window.ran=9</script></svg>' ) ), 'runtime-icon-parts-refuse-script' );

// An icon-font glyph beside the submit caption (`<i class="fa-solid fa-paper-plane">`)
// is kept on its side as an empty, class-only element; any other markup is refused.
$seed_glyph = static function ( array $glyph ) use ( $validated ): array {
	$forms = $validated['forms'];
	foreach ( $forms[0]['controls'] as $index => $control ) {
		if ( 'submit' === ( $control['type'] ?? '' ) ) {
			$forms[0]['controls'][ $index ]['icon_glyphs'] = array( $glyph );
		}
	}
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $forms ) )['forms'][0];
};
$glyph = $seed_glyph( array( 'side' => 'after', 'tag' => 'i', 'classes' => 'icon icon-plane' ) );
$assert( 'mapped' === $glyph['status'] && str_ends_with( $button( $glyph['block_markup'] ), 'Send<i class="icon icon-plane" aria-hidden="true"></i>' ), 'button-icon-glyph-kept-after-caption' );
$hostile = $seed_glyph( array( 'side' => 'after', 'tag' => 'i', 'classes' => 'icon" onclick="window.ran=11' ) );
$assert( 'mapped' === $hostile['status'] && ! str_contains( $button( $hostile['block_markup'] ), '<i' ) && ! $active( $hostile['block_markup'] ), 'button-icon-glyph-refuses-attribute-injection' );
$assert( array() === Static_Site_Importer_Provider_Form_Runtime_V1::valid_icon_parts( array( '<i class="icon" aria-hidden="true">x</i>' ) ), 'runtime-icon-parts-refuse-glyph-with-content' );

// 7. Reference-backed HTML goes through the inert client-script policy.
$page      = '<main>Referenced page</main><script>window.ran=10</script><script src="https://cdn.example.test/app.js"></script>';
$page_ref  = $reference( 'pages/index.html', $page );
$artifact  = array(
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array( 'path' => 'website/index.html', 'mime_type' => 'text/html', 'payload_reference' => $page_ref ),
		array( 'path' => 'website/about.html', 'mime_type' => 'text/html', 'payload' => array( 'reference' => $reference( 'pages/missing.html', 'gone' ) ) ),
	),
);
$policy    = Static_Site_Importer_Client_Script_Policy::apply( $artifact, array(), $reader_for( array( 'pages/index.html' => $page ) ) );
$entry     = $policy['artifact']['files'][0] ?? array();
$paths     = array_column( $policy['artifact']['files'], 'path' );
$dropped   = array_column( $policy['report']['dropped'], 'class', 'path' );
$assert( 'website/index.html' === ( $entry['path'] ?? '' ) && ! isset( $entry['payload_reference'] ) && str_contains( (string) ( $entry['content'] ?? '' ), 'Referenced page' ) && ! str_contains( (string) ( $entry['content'] ?? '' ), '<script' ), 'reference-backed-html-scripts-removed' );
$assert( 2 === count( array_filter( $policy['report']['dropped'], static fn( array $row ): bool => 'website/index.html' === $row['path'] ) ), 'reference-backed-html-scripts-reported' );
$assert( ! in_array( 'website/about.html', $paths, true ) && 'unreadable_document' === ( $dropped['website/about.html'] ?? '' ), 'unreadable-reference-backed-html-dropped-and-reported' );
$via_args = Static_Site_Importer_Client_Script_Policy::apply( $artifact, array( '_static_site_importer_payload_reader' => $reader_for( array( 'pages/index.html' => $page ) ) ) );
$assert( ! str_contains( (string) ( $via_args['artifact']['files'][0]['content'] ?? '<script' ), '<script' ), 'reference-backed-html-uses-args-reader' );
$clean_page = '<main>No scripts</main>';
$untouched  = Static_Site_Importer_Client_Script_Policy::apply(
	array( 'files' => array( array( 'path' => 'index.html', 'payload_reference' => $reference( 'pages/clean.html', $clean_page ) ) ) ),
	array(),
	$reader_for( array( 'pages/clean.html' => $clean_page ) )
);
$assert( isset( $untouched['artifact']['files'][0]['payload_reference'] ) && ! isset( $untouched['artifact']['files'][0]['content'] ), 'script-free-reference-backed-html-keeps-reference' );

// 8. A captured frame document keeps its scripts because Blocks Engine isolates it.
$framed      = "<!doctype html>\r\n<script>window.count=100</script><p>\xE9</p>";
$framed_hash = hash( 'sha256', $framed );
$framed_path = 'website/embedded-documents/' . $framed_hash . '.html';
$other_path  = 'website/embedded-documents/' . str_repeat( '0', 64 ) . '.html';
$apply       = static fn( array $file ): array => Static_Site_Importer_Client_Script_Policy::apply( array( 'files' => array( $file ) ), array(), $reader_for( array( 'framed' => $framed ) ) );
$assert( ! Static_Site_Importer_Request_Bundle::is_read_source( substr( $framed_path, 8 ) ), 'frame-document-budgeted-as-opaque-media' );
$assert( Static_Site_Importer_Request_Bundle::is_read_source( 'index.html' ), 'page-budgeted-as-a-read-source' );
$inline = array( 'path' => $framed_path, 'content' => $framed );
$kept   = $apply( $inline );
$assert( array( $inline ) === $kept['artifact']['files'] && array() === $kept['report']['dropped'], 'frame-document-kept-byte-for-byte' );
$backed = array( 'path' => $framed_path, 'payload_reference' => $reference( 'framed', $framed ) );
$assert( array( $backed ) === $apply( $backed )['artifact']['files'], 'reference-backed-frame-document-kept' );
$assert( ! str_contains( $apply( array( 'path' => $other_path, 'content' => $framed ) )['artifact']['files'][0]['content'], '<script' ), 'frame-document-with-wrong-hash-filtered' );
$assert( ! str_contains( $apply( array( 'path' => 'website/' . $framed_hash . '.html', 'content' => $framed ) )['artifact']['files'][0]['content'], '<script' ), 'page-named-like-a-frame-document-filtered' );

if ( array() !== $failures ) {
	fwrite( STDERR, implode( "\n", array_map( static fn( string $label ): string => 'FAIL [' . $label . ']', $failures ) ) . "\n" );
	exit( 1 );
}
echo 'OK: inert active documents smoke passed (' . $assertions . " assertions)\n";
