<?php
/**
 * Smoke test: site-identity primitive priority chain.
 *
 * Run from the repository root:
 * php tests/smoke-site-identity.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string {
		return $text;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $text ): string {
		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		// Match WordPress's underscore preservation, dash collapsing and trimming.
		$title = strtolower( strtr( $title, array( 'é' => 'e' ) ) );
		// Like WordPress, keep characters it does not transliterate as percent-encoded octets.
		$title = (string) preg_replace_callback( '/[\x80-\xff]+/', static fn( array $octets ): string => strtolower( rawurlencode( $octets[0] ) ), $title );
		$title = (string) preg_replace( '/[^%a-z0-9_\-]+/', '-', $title );
		return trim( (string) preg_replace( '/-+/', '-', $title ), '-' );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text ): string {
		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		return isset( $GLOBALS['ssi_identity_filters'][ $hook ] ) ? $GLOBALS['ssi_identity_filters'][ $hook ]( $value, ...$args ) : $value;
	}
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-identity.php';

$assertions = 0;
$failures   = array();

$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

// Underscore-adjacent names must produce runtime-safe slugs on every identity path.
foreach ( array(
	array( 'Photo _ Studio', 'photo-_-studio', 'photo-studio' ),
	array( 'My__Site', 'my__site', 'my-site' ),
	array( 'Studio_', 'studio_', 'studio' ),
	array( 'émile_ photo', 'emile_-photo', 'emile-photo' ),
	array( 'my_theme', 'my_theme', 'my_theme' ),
) as list( $name, $wordpress_slug, $expected ) ) {
	$assert( $wordpress_slug === sanitize_title( $name ), 'wordpress-keeps-underscores: ' . $name );
	foreach ( array(
		array( 'name' => $name ),
		array( 'slug' => $name ),
		array( 'url' => 'https://' . $wordpress_slug . '/' ),
	) as $context ) {
		$resolved = Static_Site_Importer_Site_Identity::resolve( $context );
		$assert( $expected === $resolved['slug'], 'normalized-identity: ' . $name, $resolved['slug'] );
		$assert( 1 === preg_match( '/\A[a-z0-9]+(?:[-_][a-z0-9]+)*\z/', $resolved['slug'] ), 'runtime-owner-alphabet: ' . $name );
	}
	$unique = Static_Site_Importer_Site_Identity::unique_slug( $name, static fn( string $slug ): bool => $expected === $slug );
	$assert( $expected . '-2' === $unique, 'normalized-unique-slug: ' . $name, $unique );
}

// 1. Explicit site_title wins over everything.
$identity = Static_Site_Importer_Site_Identity::resolve(
	array(
		'site_title' => 'Explicit Brand',
		'html'       => '<title>Document Title</title>',
		'url'        => 'https://maya-devon.example/',
	)
);
$assert( 'Explicit Brand' === $identity['name'], 'explicit-site-title-wins-name', $identity['name'] );
$assert( 'explicit-brand' === $identity['slug'], 'explicit-site-title-derives-slug', $identity['slug'] );
$assert( $identity['title'] === $identity['name'], 'title-mirrors-name' );

// 2. Document title (suffix stripped) used when no explicit name.
$identity = Static_Site_Importer_Site_Identity::resolve(
	array(
		'html' => '<!doctype html><head><title>Maya &amp; Devon &#8212; Home</title></head>',
		'url'  => 'https://fallback.example/',
	)
);
$assert( 'Maya & Devon' === $identity['name'], 'document-title-strips-suffix-and-decodes', $identity['name'] );
$assert( 'maya-devon' === $identity['slug'], 'document-title-derives-slug', $identity['slug'] );

// 3. Website-artifact entrypoint title resolves identically to raw HTML.
$identity = Static_Site_Importer_Site_Identity::resolve(
	array(
		'artifact' => array(
			'entrypoint' => 'website/index.html',
			'files'      => array(
				array(
					'path'    => 'website/index.html',
					'content' => '<html><head><title>Northline Plumbing | Grand Rapids</title></head></html>',
				),
			),
		),
	)
);
$assert( 'Northline Plumbing' === $identity['name'], 'artifact-entrypoint-title-strips-pipe-suffix', $identity['name'] );
$encoded = Static_Site_Importer_Site_Identity::resolve( array( 'artifact' => array( 'entrypoint' => 'website/index.html', 'files' => array( array( 'path' => 'website/index.html', 'content_base64' => base64_encode( '<title>Northstar Pantry — Real Dinners</title>' ) ) ) ) ) );
$assert( 'northstar-pantry' === $encoded['slug'], 'zip-base64-entrypoint-retains-source-identity', $encoded['slug'] );
$planned = Static_Site_Importer_Site_Identity::resolve( array( 'plan' => array( 'pages' => array( array( 'entrypoint' => false, 'title' => 'About' ), array( 'entrypoint' => true, 'document_metadata' => array( 'title' => 'The Golden Awards — Home' ) ) ) ) ) );
$assert( 'the-golden-awards' === $planned['slug'], 'approved-plan-uses-entrypoint-title', $planned['slug'] );

// 4. Artifact paths normalize consistently for matching and export callers.
$route_paths = array(
	'website/index.html?cache=1'              => 'website/index.html',
	'/website\\nested\\..\\Index.HTML'       => 'website/Index.HTML',
	'website/./nested/../Case/Keep.HTML'      => 'website/Case/Keep.HTML',
	'../../website/index.html'                 => 'website/index.html',
	''                                        => '',
	'/'                                       => '',
);
foreach ( $route_paths as $path => $expected ) {
	$assert( $expected === Static_Site_Importer_Site_Identity::normalize_route_path( $path ), 'normalize-route-path-' . md5( $path ), $path );
}

// 5. URL host fallback (minus www.) when no title is available.
$identity = Static_Site_Importer_Site_Identity::resolve(
	array(
		'url' => 'https://www.Acme-Co.example/path?x=1',
	)
);
$assert( 'acme-co.example' === $identity['name'], 'host-fallback-drops-www-and-lowercases', $identity['name'] );

// 6. Generic constant only as a last resort.
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'html' => '<main>No title here</main>' ) );
$assert( Static_Site_Importer_Site_Identity::DEFAULT_NAME === $identity['name'], 'constant-last-resort-name', $identity['name'] );
$assert( Static_Site_Importer_Site_Identity::DEFAULT_SLUG === $identity['slug'], 'constant-last-resort-slug', $identity['slug'] );

// 7. Explicit slug override wins over the name-derived slug.
$identity = Static_Site_Importer_Site_Identity::resolve(
	array(
		'name' => 'Maya & Devon',
		'slug' => 'Custom Slug Override',
	)
);
$assert( 'custom-slug-override' === $identity['slug'], 'explicit-slug-override-wins', $identity['slug'] );
$assert( 'Maya & Devon' === $identity['name'], 'explicit-name-preserved-with-slug-override', $identity['name'] );

// 8. Shared suffix-strip handles em-dash, en-dash, pipe, and hyphen separators.
$assert( 'Maya & Devon' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'Maya & Devon — Home' ), 'strip-em-dash' );
$assert( 'Maya & Devon' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'Maya & Devon – Home' ), 'strip-en-dash' );
$assert( 'Maya & Devon' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'Maya & Devon | Home' ), 'strip-pipe' );
$assert( 'Maya & Devon' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'Maya & Devon - Home' ), 'strip-hyphen' );
$assert( 'Single' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'Single' ), 'strip-no-separator-keeps-title' );
$assert( 'co-op' === Static_Site_Importer_Site_Identity::strip_title_suffix( 'co-op' ), 'strip-keeps-intra-word-hyphen' );

// 9. Uniqueness suffix appends -2, -3, ... against a taken-check.
$taken     = array( 'maya-devon' => true, 'maya-devon-2' => true );
$is_taken  = static fn ( string $slug ): bool => isset( $taken[ $slug ] );
$assert( 'maya-devon-3' === Static_Site_Importer_Site_Identity::unique_slug( 'maya-devon', $is_taken ), 'unique-slug-appends-next-free-suffix' );
$assert( 'fresh-slug' === Static_Site_Importer_Site_Identity::unique_slug( 'fresh-slug', $is_taken ), 'unique-slug-returns-desired-when-free' );
$assert( Static_Site_Importer_Site_Identity::DEFAULT_SLUG === Static_Site_Importer_Site_Identity::unique_slug( '', static fn ( string $slug ): bool => false ), 'unique-slug-falls-back-to-constant-when-empty' );

// 10. Developers can customize generated theme metadata without replacing identity resolution.
$GLOBALS['ssi_identity_filters']['static_site_importer_theme_name'] = static fn ( string $name ): string => $name . ' Custom Theme';
$GLOBALS['ssi_identity_filters']['static_site_importer_theme_slug'] = static fn ( string $slug ): string => 'custom-' . $slug;
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Inherited Site Name' ) );
$assert( 'Inherited Site Name Custom Theme' === $identity['name'], 'theme-name-filter' );
$assert( 'custom-inherited-site-name-custom-theme' === $identity['slug'], 'theme-slug-filter-sees-filtered-name' );
unset( $GLOBALS['ssi_identity_filters'] );

$branding = Static_Site_Importer_Site_Identity::evidence_from_website_artifact(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			array(
				'path'    => 'index.html',
				'content' => '<script type="application/ld+json">{"@type":"Organization","logo":{"url":"brand.png"},"slogan":"Explicit slogan"}</script><link rel="icon" href="mark.png"><link rel="manifest" href="manifest.webmanifest"><meta name="description" content="Not a tagline"><h1>Not a tagline</h1>',
			),
		),
	)
);
$assert( 'Explicit slogan' === $branding['tagline'], 'explicit-jsonld-slogan' );
$assert( 'brand.png' === $branding['logo'], 'explicit-jsonld-logo' );
$assert( 'mark.png' === $branding['icon'], 'explicit-icon-link' );
$assert( 'manifest.webmanifest' === $branding['manifest'], 'explicit-manifest-link' );
$assert( 'Caller tagline' === Static_Site_Importer_Site_Identity::evidence_from_website_artifact( array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => '<meta name="description" content="No">' ) ) ), null, 'Caller tagline' )['tagline'], 'caller-tagline-only' );
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'name' => 'Custom Theme Name', 'site_title' => 'Inherited Site Name' ) );
$assert( 'Custom Theme Name' === $identity['name'], 'explicit-theme-name-overrides-inherited-site-name' );

// 11. Block namespace defaults to ssi-<slug> and is filterable, sanitized, and never `core`.
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Acme Group' ) );
$assert( 'ssi-acme-group' === $identity['block_namespace'], 'block-namespace-defaults-to-ssi-slug', (string) $identity['block_namespace'] );
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Acme Group', 'slug' => 'acme' ) );
$assert( 'ssi-acme' === $identity['block_namespace'], 'block-namespace-follows-explicit-slug', (string) $identity['block_namespace'] );

$GLOBALS['ssi_identity_filters']['static_site_importer_block_namespace'] = static fn ( string $namespace, string $slug ): string => 'acme-blocks-' . $slug;
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Acme Group' ) );
$assert( 'acme-blocks-acme-group' === $identity['block_namespace'], 'block-namespace-filter-reaches-identity', (string) $identity['block_namespace'] );

$GLOBALS['ssi_identity_filters']['static_site_importer_block_namespace'] = static fn (): string => 'My Preferred NS!';
$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Acme Group' ) );
$assert( 'my-preferred-ns' === $identity['block_namespace'], 'block-namespace-filter-is-sanitized-to-valid-namespace', (string) $identity['block_namespace'] );

foreach ( array(
	'core'            => 'ssi-acme-group',
	'CORE'            => 'ssi-acme-group',
	'9starts-digit'   => 'ssi-acme-group',
	''                => 'ssi-acme-group',
	'https://evil.co' => 'https-evil-co',
) as $filtered => $expected ) {
	$GLOBALS['ssi_identity_filters']['static_site_importer_block_namespace'] = static fn (): string => $filtered;
	$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => 'Acme Group' ) );
	$assert( $expected === $identity['block_namespace'], 'block-namespace-fallback-' . md5( $filtered ), (string) $identity['block_namespace'] );
}
unset( $GLOBALS['ssi_identity_filters'] );

// Non-ASCII punctuation separates words like ASCII punctuation; other
// characters WordPress leaves encoded keep their octets.
foreach ( array(
	'Café Lumen · Lakeside rooms' => 'cafe-lumen-lakeside-rooms',
	'Café Lumen ｜ Lakeside rooms' => 'cafe-lumen-lakeside-rooms',
	'Café 日本'                   => 'cafe-ri-ben',
) as $name => $expected ) {
	$identity = Static_Site_Importer_Site_Identity::resolve( array( 'site_title' => $name ) );
	$assert( $expected === $identity['slug'], 'unicode-punctuation-slug: ' . $name, $identity['slug'] );
}

// A capture's recorded title is trimmed only to the one segment the entry title
// repeats. One that only repeats the entry title is no separate evidence.
foreach ( array(
	array( 'Café Lumen · Lakeside rooms', 'Café Lumen · Rooms by the lake', 'Café Lumen' ),
	array( 'Lakeside rooms | Café Lumen', 'Café Lumen - Rooms by the lake', 'Café Lumen' ),
	array( 'Café Lumen', 'Café Lumen · Rooms by the lake', 'Café Lumen' ),
	array( 'Café Lumen · Lakeside rooms', 'Welcome', 'Café Lumen · Lakeside rooms' ),
	array( 'Café Lumen · Lakeside rooms', 'Café Lumen | Lakeside rooms', 'Café Lumen · Lakeside rooms' ),
	array( 'Café Lumen · Lakeside rooms', 'Café Lumen · Lakeside rooms', '' ),
	array( 'Juniper & Vale | Garden design', "\n  Juniper &amp; Vale |\n  Garden&nbsp;design ", '' ),
	array( 'Welcome', 'Welcome', '' ),
	array( 'Welcome', '', 'Welcome' ),
) as list( $recorded, $document, $expected ) ) {
	$actual = Static_Site_Importer_Site_Identity::site_title_from_capture_title( $recorded, '<title>' . $document . '</title>' );
	$assert( $expected === $actual, 'capture-title-brand: ' . $recorded . ' / ' . $document, $actual );
}

// Non-Latin names are spelled in Latin letters, never as escaped octets.
foreach ( array(
	'Маникюр'        => 'manikyur',
	'Большая школа'  => 'bolshaya-shkola',
	'Объект · Дом 2' => 'obyekt-dom-2',
	'美甲沙龙'           => 'mei-jia-sha-long',
	'Αθήνα'          => 'athena',
) as $name => $expected ) {
	$actual = Static_Site_Importer_Site_Identity::resolve( array( 'name' => (string) $name ) )['slug'];
	$assert( $expected === $actual, 'romanized-slug: ' . $name, $actual );
	$assert( $expected === Static_Site_Importer_Site_Identity::sanitize_slug( $actual ), 'romanized-slug-stable: ' . $name );
}

// A site imported before romanized slugs keeps its theme when imported again.
$theme_root = sys_get_temp_dir() . '/ssi-identity-' . uniqid( '', true );
mkdir( $theme_root );
if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root(): string {
		return $GLOBALS['theme_root'];
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $path ): string {
		return rtrim( $path, '/' ) . '/';
	}
}
$slug_for = static fn( array $context ): string => Static_Site_Importer_Site_Identity::resolve( $context, true )['slug'];
$escaped  = 'd0-bc-d0-b0-d0-bd-d0-b8-d0-ba-d1-8e-d1-80';
$assert( 'manikyur' === $slug_for( array( 'name' => 'маникюр' ) ), 'fresh-import-romanized' );
mkdir( $theme_root . '/' . $escaped );
$assert( 'manikyur' === $slug_for( array( 'name' => 'маникюр' ) ), 'unowned-escaped-theme-ignored' );
file_put_contents( $theme_root . '/' . $escaped . '/' . Static_Site_Importer_Import_Destination::MANIFEST_FILE, json_encode( array( 'schema' => Static_Site_Importer_Import_Destination::MANIFEST_SCHEMA ) ) );
$assert( $escaped === $slug_for( array( 'name' => 'маникюр' ) ), 'reimport-keeps-escaped-theme', $slug_for( array( 'name' => 'маникюр' ) ) );
$assert( 'chosen' === $slug_for( array( 'name' => 'маникюр', 'slug' => 'chosen' ) ), 'explicit-slug-wins' );
$assert( 'plain-name' === $slug_for( array( 'name' => 'Plain Name' ) ), 'latin-name-unaffected' );
unlink( $theme_root . '/' . $escaped . '/' . Static_Site_Importer_Import_Destination::MANIFEST_FILE );
rmdir( $theme_root . '/' . $escaped );
rmdir( $theme_root );

if ( empty( $failures ) ) {
	echo 'OK: site identity smoke passed (' . (int) $assertions . " assertions)\n";
	exit( 0 );
}

echo "FAIL: site identity smoke\n";
foreach ( $failures as $failure ) {
	echo $failure . "\n";
}
exit( 1 );
