<?php
/**
 * Seed the reduced option-group grid page from #3619 and export what
 * tests/form-radio-option-grid.test.mjs renders: the source page, the front
 * end (a model of Jetpack's server render of the seeded block markup through
 * the provider runtime filters) and the editor canvas.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI fixture: stubs Jetpack and WordPress symbols outside a WordPress runtime.

require_once __DIR__ . '/form-seeder-cli-stubs.php';
require_once __DIR__ . '/form-jetpack-render.php';
$transformer_root = getenv( 'STATIC_SITE_IMPORTER_BLOCKS_ENGINE_PATH' ) ?: dirname( __DIR__, 2 ) . '/vendor/automattic/blocks-engine-php-transformer';
$transformer      = rtrim( (string) $transformer_root, '/\\' ) . '/php-transformer.php';
if ( ! is_readable( $transformer ) ) {
	fwrite( STDERR, "blocks engine transformer is unavailable\n" );
	exit( 1 );
}
require_once $transformer;

// The reduced page, verbatim: a two-track option group whose labels are the choice
// tiles. `boxed` gives the fieldset a box of its own (#3624): the provider fieldset
// takes the source fieldset's box, so the tiles sit inside it once.
$fieldset_box = 'boxed' === ( $argv[1] ?? '' ) ? 'border:3px solid #658363;margin:0 0 6px;padding:14px' : 'border:0;margin:0;padding:0';
$css          = 'body{margin:0;font-family:Arial,sans-serif;font-size:16px;line-height:1.5}input,button{font:inherit}'
	. '.fs{' . $fieldset_box . '}.fs legend{font-size:14px;margin-bottom:10px}'
	. '.opts{display:grid;grid-template-columns:1fr 1fr;gap:9px}'
	. '.opts label{display:flex;align-items:center;gap:9px;min-height:49px;padding:10px 12px;border:1px solid #d1dacc;border-radius:9px;position:relative;color:#53634f}'
	. '.opts label span{flex:1}.opts label.selected{background:#eaf1e5;border-color:#658363;color:#244e37}'
	. '.opts input{opacity:0;width:1px;height:1px;position:absolute;top:50%;left:8px}';
$form = '<form action="" method="post"><fieldset class="fs"><legend>Pick one</legend><div class="opts">'
	. '<label class="selected"><input type="radio" name="pick" value="a" checked><span>Option A</span></label>'
	. '<label><input type="radio" name="pick" value="b"><span>Option B</span></label>'
	. '</div></fieldset><label>Your name<input type="text" name="n" required></label><button type="submit">Send</button></form>';
// `checkboxes`: checkbox groups whose options each sit in their own wrapper, which sets
// the option font. Two hide the input and draw the label as a chip (a grid and a
// wrapping row); the third draws its box on a sibling of the hidden input.
if ( 'checkboxes' === ( $argv[1] ?? '' ) ) {
	$css    = 'body{margin:0;font-family:Arial,sans-serif;font-size:16px;line-height:1.5}button{font:inherit}fieldset{border:0;margin:0;padding:0}'
		. '.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}.row{display:flex;flex-wrap:wrap;row-gap:12px;column-gap:8px}.list{display:flex;flex-direction:column;gap:8px}'
		. '.choice{font-family:Georgia,serif;font-size:14px;color:#624c40}'
		. '.choice input{position:absolute;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;clip:rect(1px,1px,1px,1px);clip-path:inset(50%)}'
		. '.chip{display:flex;box-sizing:border-box;width:100%;align-items:center;justify-content:center;padding:8px 12px;border:1px solid #a9825b;border-radius:100px;background-color:#e8dcc8}'
		. '.plain{display:flex;align-items:center}.box{box-sizing:content-box;flex-shrink:0;width:14px;height:14px;margin-inline-end:12px;border:1px solid #a9825b}';
	$group  = static function ( string $layout, string $label_class, string $box, array $options ): string {
		$html = '<fieldset aria-label="' . ucfirst( $layout ) . ' choices"><div class="' . $layout . '">';
		foreach ( $options as $option ) {
			$html .= '<div class="choice"><label class="' . $label_class . '"><input type="checkbox" name="' . $layout . '[]" value="' . $option . '">' . $box . '<span>' . $option . '</span></label></div>';
		}
		return $html . '</div></fieldset>';
	};
	$form   = '<form action="" method="post">'
		. $group( 'grid', 'chip', '', array( 'Monday 10h', 'Monday 14h', 'Tuesday 10h', 'Tuesday 14h' ) )
		. $group( 'row', 'chip', '', array( 'Morning', 'Early afternoon', 'Late evening' ) )
		. $group( 'list', 'plain', '<span class="box"></span>', array( 'Drawing', 'Painting' ) )
		. '<label>Your name<input type="text" name="n" required></label><button type="submit">Send</button></form>';
}
// `rows`: radio groups the source sets side by side without a frame of their
// own (#4569), in every way a row can come about, and three it does not.
if ( 'rows' === ( $argv[1] ?? '' ) ) {
	$css   = 'body{margin:0;font-family:Arial,sans-serif;font-size:16px;line-height:1.5}fieldset:not(.bare){border:0;margin:0 0 20px;padding:0}'
		. '.halves label{display:inline-block;width:50%}.inline-flex label{display:inline-flex;align-items:center;gap:8px;margin-right:24px}.inline-block label{display:inline-block}'
		. '.flex-fieldset{display:flex;gap:20px}.flex{display:flex;gap:20px}.wrap{display:flex;flex-wrap:wrap;gap:8px 20px}.grid{display:grid;grid-template-columns:1fr 1fr}'
		. '.narrow-column{display:flex;gap:20px}.wide-row label{margin-right:9px}.block label{display:block}.column{display:flex;flex-direction:column;gap:6px}'
		. '@media (max-width:600px){.narrow-column{flex-direction:column}.narrow-label label{display:block}}.wide-halves label{display:inline-block}@media (min-width:700px){.wide-halves label{width:50%}.wide-grid{display:grid;grid-template-columns:1fr 1fr}}.wide-grid label{display:block}.set-inline label{display:inline}.three{display:flex;flex-wrap:wrap;gap:8px}.three label{min-width:150px}'
		. '@media only screen and (max-width:5000px){.only-screen label{display:block}}@media screen{.screen label{display:block}.screen-inline label{display:inline-block}}@supports (display:grid){.supports label{display:block}}@media only screen{.screen-grid{display:grid}}'
		. '.screen-column{display:flex}.screen-track{display:grid;grid-template-columns:1fr 1fr}.screen-full label{display:inline-block}@media screen{.screen-column{flex-direction:column}.screen-track{grid-template-columns:1fr}.screen-full label{width:100%}}';
	$form  = '<form action="" method="post">';
	$radio = static fn( string $name ): string => '<label><input type="radio" name="' . $name . '" value="room" checked> A room</label><label><input type="radio" name="' . $name . '" value="table"> A table</label>';
	foreach ( array( 'inline-flex', 'inline-block', 'plain', 'flex-fieldset', 'wide-row', 'narrow-label', 'block' ) as $name ) {
		$form .= '<fieldset class="' . $name . '"><legend>What?</legend>' . $radio( $name ) . '</fieldset>';
	}
	foreach ( array( 'flex', 'wrap', 'grid', 'narrow-column', 'wide-grid', 'column' ) as $name ) {
		$form .= '<fieldset><legend>What?</legend><div class="' . $name . '">' . $radio( $name ) . '</div></fieldset>';
	}
	// No layout of any kind, white space between the choices, two halves at every width or only a wide one, a third choice that wraps.
	$form .= '<fieldset class="bare"><legend>What?</legend>' . $radio( 'bare' ) . '</fieldset>'
		. '<fieldset><legend>What?</legend>' . str_replace( '</label><label>', "</label>\n<label>", $radio( 'spaced' ) ) . '</fieldset>'
		. '<fieldset class="set-inline"><legend>What?</legend>' . $radio( 'set-inline' ) . '</fieldset>'
		. '<fieldset class="halves"><legend>What?</legend>' . $radio( 'halves' ) . '</fieldset>'
		. '<fieldset class="wide-halves"><legend>What?</legend>' . $radio( 'wide-halves' ) . '</fieldset>'
		. '<fieldset><legend>What?</legend><div class="three">' . $radio( 'three' ) . '<label><input type="radio" name="three" value="hall"> A hall</label></div></fieldset>';
	// A condition the importer cannot state: the choices stack rather than share a line the source breaks.
	foreach ( array( 'only-screen', 'screen', 'supports', 'screen-grid', 'screen-inline', 'screen-column', 'screen-track', 'screen-full' ) as $name ) {
		$form .= '<fieldset><legend>What?</legend><div class="' . $name . '">' . $radio( $name ) . '</div></fieldset>';
	}
	$form .= '<fieldset><legend>What?</legend><div><label><input type="radio" name="own" value="room"> A room</label></div><div><label><input type="radio" name="own" value="table"> A table</label></div></fieldset>'
		. '<label>Your name<input type="text" name="n" required></label><button type="submit">Send</button></form>';
}
// The form sits in a 576px column, as on the page the issue measured.
$wrap   = 'rows' === ( $argv[1] ?? '' ) ? '<div style="max-width:576px">' : '<div style="width:576px">';
$source = '<style>' . $css . '</style><main>' . $wrap . $form . '</div></main>';

$compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $source ) ) )->toArray();
$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ?? array() ) ) );
$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
if ( 'mapped' !== ( $row['status'] ?? null ) ) {
	fwrite( STDERR, 'option group form did not map: ' . wp_json_encode( array( 'status' => $row['status'] ?? null, 'reason' => $row['reason'] ?? null ) ) . "\n" );
	exit( 1 );
}
// The imported theme serves the stylesheets the compile emits, then the form overlay.
$page_css = implode( "\n", array_map( static fn ( array $asset ): string => (string) $asset['content'], array_filter( $compiled['assets'] ?? array(), static fn ( array $asset ): bool => 'css' === ( $asset['kind'] ?? null ) ) ) );
$writes   = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Option Group Grid', $page_css, array(), array(), array( $row['provider_layout_overlay_css'] ) );
$blocks   = ssi_role_box_parse_blocks( (string) $row['block_markup'] );
echo (string) wp_json_encode(
	array(
		'sourceHtml' => $source,
		'blocks'     => $blocks,
		'frontHtml'  => ssi_role_box_render_form( $blocks[0] ),
		'outerWrap'  => $wrap,
		'css'        => implode( "\n", array_diff_key( $writes, array( '/theme/assets/css/editor-style.css' => true ) ) ),
		'editorCss'  => $writes['/theme/assets/css/editor-style.css'],
	),
	JSON_UNESCAPED_SLASHES
);
