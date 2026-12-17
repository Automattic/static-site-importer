<?php
/**
 * A dropped inline script that names an element the source leaves empty is a reported loss.
 *
 * Run from the repository root:
 * php tests/smoke-inert-script-content-loss.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-loss-classes.php';

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ' ' . $detail : '' );
	}
};

$apply        = static fn( string $html ): array => Static_Site_Importer_Client_Script_Policy::apply(
	array(
		'files' => array(
			array(
				'path'      => 'website/index.html',
				'mime_type' => 'text/html',
				'content'   => $html,
			),
		),
	),
	array()
);
$findings_for = static fn( string $html ): array => Static_Site_Importer_Client_Script_Policy_Report::content_loss_findings( $apply( $html )['report'] );
$selectors    = static fn( array $findings ): array => array_column( $findings, 'selector' );
$fixture      = static fn( string $name ): string => (string) file_get_contents( __DIR__ . '/fixtures/inert-script-content/' . $name );

// Catches: a gallery whose images exist only in a script array imports as an empty grid with no finding.
$gallery = $findings_for( $fixture( 'gallery-from-script.html' ) );
$finding = $gallery[0] ?? array();
$assert( array( '#gallery-grid' ) === $selectors( $gallery ), 'gallery-names-the-empty-grid', (string) json_encode( $gallery ) );
$assert( 'warning' === ( $finding['severity'] ?? '' ) && 'website/index.html' === ( $finding['source_path'] ?? '' ), 'gallery-finding-is-a-warning-on-the-page' );
$assert( str_contains( (string) ( $finding['message'] ?? '' ), '#gallery-grid' ), 'gallery-message-names-the-element' );
$assert( array() !== $finding && 'degraded_unit' === Static_Site_Importer_Diagnostic_Loss_Classes::classify( $finding ), 'gallery-finding-is-a-degraded-unit' );

// Catches: the sprite gallery's script-set hero and counter go unreported. Tiles without an id are not named.
$sprite = $findings_for( $fixture( 'sprite-gallery.html' ) );
$assert( array( '#hero', '#count' ) === $selectors( $sprite ), 'sprite-names-its-empty-hero-and-counter', (string) json_encode( $selectors( $sprite ) ) );

// Catches: an analytics script warns about an empty element it never names.
$analytics = $findings_for( '<main><div id="chat-widget"></div><p>Hi</p></main><script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("js",new Date());gtag("config","G-TEST");</script>' );
$assert( array() === $analytics, 'analytics-script-is-silent', (string) json_encode( $analytics ) );

// Catches: a variable that shares an id's name counts as naming the element.
$variable = $findings_for( '<span id="count"></span><script>var count=0;count++;</script>' );
$assert( array() === $variable, 'bare-variable-name-is-not-a-reference', (string) json_encode( $variable ) );

// Catches: an image with a src, a form field, or an element with content counts as empty.
$filled = $findings_for( '<img id="lb" src="a.jpg" alt=""><input id="email"><div id="full"><p>Hi</p></div><script>document.getElementById("lb").alt="";document.getElementById("email").value="";document.getElementById("full").innerHTML="x";</script>' );
$assert( array() === $filled, 'elements-with-content-or-src-are-silent', (string) json_encode( $filled ) );

// Catches: a module script or a #id selector is missed, or two scripts on one element give two findings.
$twice = $findings_for( '<section id="feed"></section><script type="module">document.querySelector("#feed").innerHTML="<article>Post</article>";</script><script>document.getElementById("feed").hidden=false;</script>' );
$assert( array( '#feed' ) === $selectors( $twice ), 'module-selector-names-the-element-once', (string) json_encode( $twice ) );

// Catches: a JSON data script gets content targets.
$json = $apply( '<div id="demo"></div><script type="application/ld+json">{"name":"demo"}</script>' );
$assert( 1 === count( $json['report']['quarantined'] ?? array() ) && ! isset( $json['report']['quarantined'][0]['content_targets'] ), 'data-script-row-is-unchanged', (string) json_encode( $json['report']['quarantined'] ?? null ) );

if ( array() !== $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo 'Inert script content loss smoke passed (' . $assertions . " assertions).\n";
