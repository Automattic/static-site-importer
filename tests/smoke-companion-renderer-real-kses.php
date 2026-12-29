<?php
/**
 * The generated companion render template keeps var()-driven color functions
 * through WordPress core wp_kses()/safecss_filter_attr() (#2623), while values
 * core rejects stay dropped.
 *
 * STATIC_SITE_IMPORTER_WP_ROOT=/path/to/wordpress php tests/smoke-companion-renderer-real-kses.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	$root = rtrim( (string) getenv( 'STATIC_SITE_IMPORTER_WP_ROOT' ), '/\\' );
	if ( '' === $root || ! is_readable( $root . '/wp-load.php' ) ) {
		fwrite( STDERR, "FAIL: Set STATIC_SITE_IMPORTER_WP_ROOT to a WordPress install.\n" );
		exit( 1 );
	}
	$GLOBALS['wp_filter'] = array( 'option_active_plugins' => array( 10 => array( 'ssi_skip_installed_importer' => array( 'function' => static fn ( $plugins ): array => array_values( array_filter( (array) $plugins, static fn ( $plugin ): bool => ! str_starts_with( (string) $plugin, 'static-site-importer/' ) ) ), 'accepted_args' => 1 ) ) ) );
	$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
	$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
	require $root . '/wp-load.php';
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-companion-plugin.php';
// A site title's underscores and accents still yield a valid companion slug (#BGM).
foreach ( array( 'BoardgameMonkeys_Brettspielrezensionen' => 'ssi-boardgamemonkeys-brettspielrezensionen', 'Café Crème' => 'ssi-cafe-creme' ) as $site_slug => $expected ) {
	$valid = Static_Site_Importer_Companion_Plugin::validate_payload( array( 'schema' => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA, 'site_slug' => $site_slug, 'blocks' => array(), 'runtime_features' => array() ) );
	$slug  = Static_Site_Importer_Companion_Plugin::plugin_slug( array( 'site_slug' => $site_slug ) );
	if ( true !== $valid || $expected !== $slug ) {
		fwrite( STDERR, sprintf( "FAIL: site_slug %s => %s (%s)\n", $site_slug, $slug, is_wp_error( $valid ) ? $valid->get_error_code() : 'valid' ) );
		exit( 1 );
	}
}
$method = new ReflectionMethod( Static_Site_Importer_Companion_Plugin::class, 'editable_content_renderer' );
$method->setAccessible( true );
$renderer = $method->invoke( null );
$render = static function ( string $content ) use ( $renderer ): string {
	$attributes = array( 'content' => $content );
	$block      = null;
	ob_start();
	eval( '?>' . $renderer );
	return (string) ob_get_clean();
};

$cases = array(
	'custom-property-var-color-survives' => array( '<div style="--link-color: rgb(var(--accent-rgb)); --t: var(--accent-rgb)"><p>x</p></div>', '--link-color: rgb(var(--accent-rgb))', true ),
	'rgba-var-color-survives'            => array( '<div style="color: rgba(var(--a), 0.5)">x</div>', 'rgba(var(--a), 0.5)', true ),
	'calc-color-is-dropped'              => array( '<div style="color: rgb(calc(1 + 2), 0, 0)">x</div>', 'style=', false ),
	'url-bearing-color-is-dropped'       => array( '<div style="color: rgb(var(--a)) url(x)">x</div>', 'style=', false ),
	'literal-rgb-is-lowered-to-hex'      => array( '<div style="color: rgb(255, 255, 255)">x</div>', '#ffffff', true ),
	// Capture runtimes store HTML in JSON data attributes; style= inside that
	// value is text, not an attribute, and must pass through byte-for-byte.
	'json-data-attribute-survives'       => array( '<div data-state="{&quot;html&quot;:&quot;&lt;ul style=\\&quot;left: auto;\\&quot;&gt;&quot;}" style="color: rgb(255, 255, 255)">x</div>', 'data-state="{&quot;html&quot;:&quot;&lt;ul style=\\&quot;left: auto;\\&quot;&gt;&quot;}" style="color: #ffffff"', true ),
	'underscore-svg-references-survive' => array( '<svg><defs><clipPath id="__c"><path d="M0,0"></path></clipPath><mask id="__m"><path d="M0,0"></path></mask></defs><path clip-path="url(#__c)" mask="url(#__m)"></path><path clip-path="var(--x, url(#__c))"></path></svg>', '<path clip-path="url(#__c)" mask="url(#__m)"></path><path clip-path="var(--x, url(#__c))"></path>', true ),
	'non-scaling-svg-stroke-survives'    => array( '<svg viewBox="0 0 1 1" preserveAspectRatio="none"><path d="M0,1 L1,1" vector-effect="non-scaling-stroke" stroke-dasharray="576" stroke-dashoffset="1152"></path></svg>', 'vector-effect="non-scaling-stroke" stroke-dasharray="576" stroke-dashoffset="1152"', true ),
	// Core KSES keeps a disallowed element's children: losing the closed <dialog>
	// wrapper would paint its hidden, fixed-position contents over the page.
	'closed-dialog-wrapper-survives'    => array( '<div><source-viewer><dialog class="viewer"><div class="rail" style="position: fixed; right: 0">t</div></dialog></source-viewer></div>', '<dialog class="viewer"><div class="rail" style="position: fixed;right: 0">t</div></dialog>', true ),
);
foreach ( $cases as $label => [ $markup, $expected, $present ] ) {
	$output = $render( $markup );
	if ( str_contains( $output, $expected ) !== $present ) {
		fwrite( STDERR, 'FAIL [' . $label . ']: ' . $output . "\n" );
		exit( 1 );
	}
}
// Exercise the typed svg-artwork renderer with real core KSES, not a stub.
$svg_method = new ReflectionMethod( Static_Site_Importer_Companion_Plugin::class, 'typed_renderer' );
$svg_method->setAccessible( true );
$renderer   = $svg_method->invoke( null, 'blocks-engine/svg-artwork/v1' );
$filter     = '<filter id="tone" color-interpolation-filters="sRGB"><feColorMatrix in="SourceGraphic" type="matrix" values="1 0 0 0 0 0 1 0 0 0 0 0 1 0 0 0 0 0 1 0" result="matrix"></feColorMatrix><feColorMatrix in="matrix" type="saturate" values="0" result="gray"></feColorMatrix><feComponentTransfer in="gray" result="tint"><feFuncR type="table" tableValues="0.1 0.9"></feFuncR><feFuncG type="linear" slope="0.8" intercept="0.1"></feFuncG><feFuncB type="gamma" amplitude="0.9" exponent="1.2" offset="0.1"></feFuncB></feComponentTransfer></filter>';
// HTML serializers may lowercase SVG names; values must remain untouched.
$lowercase_filter = preg_replace_callback( '/(?<=<|\/)[a-z]+|[a-z]+(?==)/i', static fn ( array $name ): string => strtolower( $name[0] ), $filter );
foreach ( array( $filter, $lowercase_filter ) as $filter_input ) {
	$attributes = array( 'svg' => '<svg viewBox="0 0 10 10" onload="alert(1)"><script>alert(2)</script><defs>' . $filter_input . '<feImage href="https://example.com/external.svg" /></defs><rect width="10" height="10" filter="url(#tone)" onclick="alert(3)"></rect></svg>' );
	$block      = null;
	ob_start();
	eval( '?>' . $renderer );
	$output = (string) ob_get_clean();
	if ( ! str_contains( $output, $filter ) || ! str_contains( $output, 'filter="url(#tone)"' ) || preg_match( '/onload|onclick|<script|alert\(|feimage|external\.svg/i', $output ) ) {
		fwrite( STDERR, 'FAIL [svg-artwork-passive-filter]: ' . $output . "\n" );
		exit( 1 );
	}
}
// Paint servers and markers keep the element and the attributes that place
// them: a lost <pattern> leaves its fill unresolved and the artwork blank.
$paint_servers = array(
	'<pattern id="stars" width="440" height="600" patternUnits="userSpaceOnUse" patternTransform="rotate(9)" patternContentUnits="userSpaceOnUse" viewBox="0 0 4 6" x="1" y="2"><circle cx="19" cy="31" r="1.15" opacity="0.3"></circle></pattern>',
	'<linearGradient id="base" gradientUnits="userSpaceOnUse" gradientTransform="rotate(45)" spreadMethod="reflect" x1="0" x2="1" y1="0" y2="1"><stop offset="0" stop-color="#fff"></stop></linearGradient>',
	'<radialGradient id="glow" href="#base" gradientUnits="userSpaceOnUse" gradientTransform="scale(2)" spreadMethod="pad" cx="5" cy="5" r="5" fx="4" fy="4" fr="1"></radialGradient>',
	'<marker id="tip" markerWidth="4" markerHeight="4" markerUnits="strokeWidth" orient="auto" refX="2" refY="2" viewBox="0 0 4 4" preserveAspectRatio="none"><path d="M0,0"></path></marker>',
);
$attributes    = array( 'svg' => '<svg viewBox="0 0 10 10"><defs>' . implode( '', $paint_servers ) . '<pattern id="remote" href="https://example.com/external.svg#p" onclick="alert(1)"></pattern></defs><rect width="100%" height="100%" fill="url(#stars)"></rect><path d="M0,0" marker-start="url(#tip)" marker-mid="url(#tip)" marker-end="url(#tip)"></path></svg>' );
$block         = null;
ob_start();
eval( '?>' . $renderer );
$output = (string) ob_get_clean();
// Attribute order differs between core versions, and an HTML parser restores
// SVG's mixed-case names itself: compare parsed, lowercased attributes.
$facts = static function ( string $markup ): array {
	$document = new DOMDocument();
	$document->loadHTML( '<?xml encoding="utf-8"?>' . $markup, LIBXML_NOERROR );
	$found = array();
	foreach ( $document->getElementsByTagName( '*' ) as $element ) {
		$row = array();
		foreach ( $element->attributes as $attribute ) {
			$row[ strtolower( $attribute->name ) ] = $attribute->value;
		}
		ksort( $row );
		$found[] = strtolower( $element->tagName ) . ' ' . json_encode( $row );
	}
	return $found;
};
$expected = $facts( implode( '', $paint_servers ) . '<rect width="100%" height="100%" fill="url(#stars)"></rect><path d="M0,0" marker-start="url(#tip)" marker-mid="url(#tip)" marker-end="url(#tip)"></path>' );
$missing  = array_diff( $expected, $facts( $output ) );
if ( $missing || preg_match( '/onclick|external\.svg/i', $output ) ) {
	fwrite( STDERR, 'FAIL [svg-artwork-paint-servers]: missing ' . json_encode( array_values( $missing ) ) . ' in ' . $output . "\n" );
	exit( 1 );
}
echo 'PASS smoke-companion-renderer-real-kses.php (' . ( count( $cases ) + 3 ) . " cases)\n";
