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

$apply        = static fn( string $html, array $args = array(), array $paths = array( 'website/index.html' ) ): array => Static_Site_Importer_Client_Script_Policy::apply(
	array(
		'files' => array_map(
			static fn( string $path ): array => array(
				'path'      => $path,
				'mime_type' => 'text/html',
				'content'   => $html,
			),
			$paths
		),
	),
	$args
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

// Catches: an element that shows media, a form field, a link target, a break or an element with content counts as empty.
$filled = $findings_for( '<img id="lb" src="a.jpg" alt=""><img id="set" srcset="a.jpg 1x" alt=""><video id="clip" poster="p.jpg"></video><iframe id="frame" srcdoc="<p>Hi</p>"></iframe><input id="email"><a id="top"></a><hr id="rule"><div id="full"><p>Hi</p></div><script>document.getElementById("lb");document.getElementById("set");document.getElementById("clip");document.getElementById("frame");document.getElementById("email");document.getElementById("top");document.getElementById("rule");document.getElementById("full").innerHTML="x";</script>' );
$assert( array() === $filled, 'elements-with-content-or-media-are-silent', (string) json_encode( $filled ) );

// Catches: an id in a plain string, a link hash, an event name or a comment counts as a selection.
$loose = $findings_for( '<div id="search"></div><div id="back"></div><div id="old-grid"></div><div id="legacy"></div><script>gtag("event","search");location.hash="#back";/* document.getElementById("old-grid").innerHTML = "x"; */
// document.querySelector("#legacy").innerHTML = "x";
</script>' );
$assert( array() === $loose, 'strings-hashes-and-comments-are-not-selections', (string) json_encode( $loose ) );

// Catches: a `#id` in an attribute value counts, or dropping it also drops the ids outside it, in the same or a later selector.
$attribute = $findings_for( '<div id="top"></div><div id="list"></div><div id="tabs"></div><div id="menu"></div><div id="grid"></div><script>document.querySelectorAll(\'a[href="#top"]\');document.querySelector(\'a[title="[1] #top"]\');$("#list[data-on] a[href=\'#top\']");$(\'[data-on="1"]#tabs [data-b="2"]\');document.querySelector(`${small?"#menu":"#nav"}`);document.querySelector(\'a[href="#top\'+n+\'"]\');document.querySelector("#grid");document.querySelector(\'a[rel="x"]\');</script>' );
$assert( array( '#list', '#tabs', '#menu', '#grid' ) === $selectors( $attribute ), 'attribute-values-are-not-selections', (string) json_encode( $selectors( $attribute ) ) );

// Catches: cutting a line at `//` hides a real selection after a URL. The cost is the documented limit: a trailing comment (#nav) is read too.
$one_line = $findings_for( '<div id="grid"></div><div id="nav"></div><script>function esc(s){return s.replace(/[&<>"\']/g,"")}var u="//example.com/a.jpg";document.getElementById("grid").innerHTML=esc(u); // document.querySelector("#nav")</script>' );
$assert( array( '#grid', '#nav' ) === $selectors( $one_line ), 'slashes-in-a-line-do-not-hide-a-selection', (string) json_encode( $selectors( $one_line ) ) );

// Catches: an id matched by prefix, or single-quoted, backtick, jQuery or querySelectorAll selections missed.
$quoting = $findings_for( '<nav id="nav"></nav><div id="nav-toggle"></div><ul id="list"></ul><p id="note"></p><span id="badge"></span><script>document.getElementById(`nav-toggle`).hidden=false;document.querySelector(\'main #list > li\');$("#note").text("x");document.querySelectorAll("#badge, .other");</script>' );
$assert( array( '#nav-toggle', '#list', '#note', '#badge' ) === $selectors( $quoting ), 'each-selection-form-names-exactly-its-id', (string) json_encode( $selectors( $quoting ) ) );

// Catches: an app script that also loads analytics is skipped. script_class() calls it telemetry.
$telemetry_html = '<div id="grid"></div><script>gtag("config","G-TEST");document.getElementById("grid").innerHTML="<img src=a.jpg>";</script>';
$telemetry      = $findings_for( $telemetry_html );
$assert( 'telemetry' === ( $apply( $telemetry_html )['report']['dropped'][0]['class'] ?? '' ) && array( '#grid' ) === $selectors( $telemetry ), 'telemetry-class-script-that-selects-an-empty-element-is-reported', (string) json_encode( $telemetry ) );

// Catches: the same script on two pages reported once, or under the wrong page.
$two_pages = Static_Site_Importer_Client_Script_Policy_Report::content_loss_findings( $apply( '<div id="grid"></div><script>document.getElementById("grid").innerHTML="x";</script>', array(), array( 'website/index.html', 'website/work.html' ) )['report'] );
$assert( array( 'website/index.html', 'website/work.html' ) === array_column( $two_pages, 'source_path' ), 'same-script-on-two-pages-is-one-finding-per-page', (string) json_encode( $two_pages ) );

// Catches: duplicate ids, or one script selecting an element two ways, repeat in the persisted dropped row.
$duplicate = $apply( '<div id="grid"></div><div id="grid"></div><script>var g=document.getElementById("grid");document.querySelector("#grid").innerHTML="x";</script>' );
$assert( array( '#grid' ) === ( $duplicate['report']['dropped'][0]['content_targets'] ?? null ), 'duplicate-ids-are-one-content-target', (string) json_encode( $duplicate['report']['dropped'] ?? null ) );

// Catches: a preserved script (isolated preview) reported as dropped content.
$preview = $apply(
	'<div id="grid"></div><script>document.getElementById("grid").innerHTML="x";</script>',
	array(
		'client_script_policy'     => 'isolated_preview',
		'client_script_isolated'   => true,
		'client_script_provenance' => array( 'ref' => 'upload:sha256:abc123' ),
	)
);
$assert( 'isolated_preview' === ( $preview['report']['policy'] ?? '' ) && array() === Static_Site_Importer_Client_Script_Policy_Report::content_loss_findings( $preview['report'] ), 'isolated-preview-has-no-findings', (string) json_encode( $preview['report'] ?? null ) );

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
