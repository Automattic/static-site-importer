<?php
/**
 * End-to-end import fixture: a provider submit whose source typography differs
 * from the theme's projected `styles.elements.button` default.
 */
// phpcs:ignoreFile -- Standalone CLI fixture.
require_once __DIR__ . '/core-html-api.php';
require_once __DIR__ . '/form-seeder-cli-stubs.php';
require_once __DIR__ . '/form-jetpack-render.php';

$source   = (string) file_get_contents( __DIR__ . '/submit-element-default-typography.html' );
// `--plain`: a submit that authors no case, weight or corners at all.
if ( in_array( '--plain', $argv, true ) ) {
	$source = str_replace( 'class="signup-button"', 'class="plain-submit"', $source );
}
// `--link`: a link that submits, which no browser button look ever dressed. It
// is inline, so its vertical padding adds nothing to the height of its line.
if ( in_array( '--link', $argv, true ) ) {
	$source = preg_replace( '#<button class="signup-button".*?</button>#s', '<div class="actions"><a class="submit-btn" href="#">Sign Up</a></div>', $source );
	$source = str_replace( '</style>', '.submit-btn{color:#262626;text-decoration:none;padding:6px 0 24px}</style>', $source );
}
$compiled = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $source ) ) )->toArray();
$plan     = $compiled['source_reports']['wordpress_site_plan'];
$theme    = array();
foreach ( $plan['writes'] as $write ) {
	$data = (string) ( $write['payload']['data'] ?? '' );
	if ( str_starts_with( $data, '{"version"' ) ) {
		$theme = json_decode( $data, true );
	}
}
// Global Styles' element rule for the projected button default, as WordPress
// prints it: presets as custom properties, then `elements.button` at zero
// specificity on every core/button link.
$preset   = static fn( string $value ): string => preg_replace_callback( '/^var:preset\|([a-z-]+)\|([a-z0-9-]+)$/', static fn( array $m ): string => 'var(--wp--preset--' . $m[1] . '--' . $m[2] . ')', $value );
$root     = array();
foreach ( array( 'fontSizes' => array( 'font-size', 'size' ), 'fontFamilies' => array( 'font-family', 'fontFamily' ) ) as $key => [ $type, $field ] ) {
	foreach ( $theme['settings']['typography'][ $key ] ?? array() as $entry ) {
		$root[] = '--wp--preset--' . $type . '--' . $entry['slug'] . ':' . $entry[ $field ];
	}
}
$button   = $theme['styles']['elements']['button'] ?? array();
$element  = array();
foreach ( array( 'fontFamily' => 'font-family', 'fontSize' => 'font-size', 'fontWeight' => 'font-weight', 'letterSpacing' => 'letter-spacing', 'textTransform' => 'text-transform' ) as $key => $property ) {
	if ( isset( $button['typography'][ $key ] ) ) {
		$element[] = $property . ':' . $preset( (string) $button['typography'][ $key ] );
	}
}
if ( isset( $button['border']['radius'] ) ) {
	$element[] = 'border-radius:' . $button['border']['radius'];
}
$global_styles = ':root{' . implode( ';', $root ) . '}:root :where(.wp-element-button, .wp-block-button__link){' . implode( ';', $element ) . '}';

$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$row         = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
if ( 'mapped' !== $row['status'] || ! empty( $validated['errors'] ) ) {
	throw new RuntimeException( 'Fixture did not map.' );
}
$css    = implode( "\n", array_map( static fn( array $asset ): string => $asset['content'], array_filter( $compiled['assets'], static fn( array $asset ): bool => 'css' === $asset['kind'] ) ) );
$writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Submit element default', $css, array(), array(), array( $row['provider_layout_overlay_css'] ) );
$form   = ssi_role_box_render_form( ssi_role_box_parse_blocks( $row['block_markup'] )[0] );
// The engine keeps the source form as one raw block the provider replaces.
$source_form = static function ( array $blocks ) use ( &$source_form ): string {
	foreach ( $blocks as $block ) {
		if ( 'core/html' === $block['blockName'] && str_contains( (string) $block['innerHTML'], '<form' ) ) {
			return (string) $block['innerHTML'];
		}
		$inner = $source_form( $block['innerBlocks'] ?? array() );
		if ( '' !== $inner ) {
			return $inner;
		}
	}
	return '';
};
$html = str_replace( $source_form( $compiled['blocks'] ), $form, $compiled['serialized_blocks'] );
echo json_encode(
	array(
		'source'        => $source,
		'html'          => $html,
		'element'       => $button,
		'global_styles' => $global_styles,
		'css'           => implode( "\n", array_diff_key( $writes, array( '/theme/assets/css/editor-style.css' => true ) ) ),
		'editor_css'    => (string) ( $writes['/theme/assets/css/editor-style.css'] ?? '' ),
	),
	JSON_UNESCAPED_SLASHES
);
