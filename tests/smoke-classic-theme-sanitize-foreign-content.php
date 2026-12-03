<?php
/**
 * Check the final classic theme fragments with the Core HTML tokenizer.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Squiz.Commenting.FileComment.Missing -- Standalone CLI smoke, not a runtime entry point.

require_once __DIR__ . '/fixtures/core-html-api.php';

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

/**
 * Standalone substitute for Core's JSON encoder.
 *
 * @param mixed $value Value to encode.
 * @param int   $options JSON encoding flags.
 */
function wp_json_encode( mixed $value, int $options = 0 ): string|false {
	return json_encode( $value, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone Core stub.
}

require_once ABSPATH . 'includes/class-static-site-importer-classic-theme-projection.php';
require_once ABSPATH . 'includes/class-static-site-importer-theme-materialization-strategy.php';
require_once ABSPATH . 'includes/class-static-site-importer-stylesheet-materializer.php';

$project = static function ( string $header, string $body, array $route = array() ): array {
	$plan       = array( 'pages' => array( array( 'source_path' => 'index.html' ) ) );
	$projection = Static_Site_Importer_Classic_Theme_Projection::build(
		array(
			'entrypoint' => 'index.html',
			'files'      => array( 'index.html' => '<!doctype html><html><body>' . $header . '<main>' . $body . '</main></body></html>' ),
		),
		$plan
	);

	$plan['pages'][0]['route'] = $route;

	$writes = Static_Site_Importer_Classic_Theme_Projection::writes( $projection, $plan, 'https://example.test/theme', 'Theme' );
	$files  = array_column( $writes, 'payload', 'target_path' );
	$chrome = json_decode( $files['classic-chrome.json']['data'], true, 512, JSON_THROW_ON_ERROR );
	$pages  = json_decode( $files['classic-pages.json']['data'], true, 512, JSON_THROW_ON_ERROR );

	return array(
		'header' => $chrome['header'],
		'page'   => $pages['pages']['index.html']['html'],
	);
};

$wrappers = array(
	array( 'svg', 'style' ),
	array( 'svg', 'noscript' ),
	array( 'svg', 'title' ),
	array( 'svg', 'textarea' ),
	array( 'math', 'style' ),
	array( 'svg', 'xmp' ),
	array( 'svg', 'noembed' ),
	array( 'svg', 'noframes' ),
);
foreach ( $wrappers as list( $container, $wrapper ) ) {
	$markup = "<{$container}><{$wrapper}><img src=x onerror=0></{$wrapper}></{$container}>";
	foreach ( $project( '<header>Site header' . $markup . '</header>', 'Page content' . $markup ) as $surface => $html ) {
		// The standalone tokenizer skips HTML raw text, so also check that
		// the foreign wrapper's raw-text element did not survive serialization.
		$expected_text = 'header' === $surface ? 'Site header' : 'Page content';
		if ( ! str_contains( $html, $expected_text ) || str_contains( $html, '<' . $wrapper ) ) {
			throw new RuntimeException( "Unexpected {$surface} output for {$container}/{$wrapper}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI fixture labels.
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			if ( $processor->get_attribute_names_with_prefix( 'on' ) ) {
				throw new RuntimeException( "Unexpected event attribute in {$surface} for {$container}/{$wrapper}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI fixture labels.
			}
		}
	}
}

$header = '<header><style>.logo{fill:green}</style><svg class="logo" viewbox="0 0 8 8"><path d="M0 0h8v8z"></path></svg><span>Site header</span></header>';
if ( $header !== $project( $header, 'Page content' )['header'] ) {
	throw new RuntimeException( 'Ordinary header markup, inline SVG, and HTML style must be preserved.' );
}

$rewritten = $project( '<header>Site header</header>', '<a href="index.html">Home</a>', array( 'path' => 'javascript:void(0)' ) );
$processor = new WP_HTML_Tag_Processor( $rewritten['page'] );
if ( ! $processor->next_tag( 'A' ) || null !== $processor->get_attribute( 'href' ) ) {
	throw new RuntimeException( 'Unsafe URL schemes must be removed even when introduced by URL rewriting.' );
}

echo "Classic theme foreign content sanitization smoke passed.\n";
