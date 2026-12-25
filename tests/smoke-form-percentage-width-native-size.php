<?php
/**
 * A control with a percentage width keeps its source `size`/`cols`.
 *
 * Under a percentage the attributes still set the control's natural width,
 * which decides how wide a shrink-to-fit parent becomes. The form sits in a
 * flex item without a width. Each case authors the control width differently
 * and checks what a browser reads: the attributes on the rendered controls and
 * the width and font size that win the cascade, on the front end and in the
 * editor canvas.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $css, string $hidden = '' ): array {
	$html        = '<!doctype html><html><head><style>*{margin:0;box-sizing:border-box}.row{display:flex;flex-wrap:wrap;width:360px}' . $css . '</style></head><body>'
		. '<div class="row"><div class="col"><form action="/contact" method="post">' . $hidden
		. '<label>Name <input type="text" name="n" size="40"></label>'
		. '<label>Message <textarea name="m" cols="40"></textarea></label>'
		. '<button>Send</button></form></div></div></body></html>';
	$result      = ( new ArtifactCompiler() )->compile( array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => $html ),
	) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
	return Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
};

// Whether a `min-width`/`max-width` media query matches a viewport.
$media_matches = static function ( string $query, int $viewport ): bool {
	preg_match_all( '/\((min|max)-width:\s*([0-9.]+)px\)/', $query, $limits, PREG_SET_ORDER );
	foreach ( $limits as $limit ) {
		if ( 'min' === $limit[1] ? $viewport < (float) $limit[2] : $viewport > (float) $limit[2] ) {
			return false;
		}
	}
	return array() !== $limits;
};

// The declaration that wins on a control with these classes at a viewport:
// importance, then the selector's class count, then source order.
$winning = static function ( string $css, array $classes, string $property, int $viewport ) use ( $media_matches ): ?string {
	$winner = null;
	$rank   = array( -1, -1 );
	$query  = '';
	preg_match_all( '/@media\s*([^{]*)\{|([^{}]+)\{([^{}]*)\}|\}/', $css, $tokens, PREG_SET_ORDER );
	foreach ( $tokens as $token ) {
		if ( '' === ( $token[2] ?? '' ) ) {
			$query = trim( $token[1] ?? '' );
			continue;
		}
		if ( '' !== $query && ! $media_matches( $query, $viewport ) ) {
			continue;
		}
		foreach ( explode( ',', $token[2] ) as $selector ) {
			// The subject must be the control itself, in no state.
			$compound = preg_split( '/[\s>+~]+/', trim( $selector ) );
			$subject  = (string) end( $compound );
			if ( 1 !== preg_match( '/^(?:\.[A-Za-z0-9_-]+)+$/D', $subject ) || array() !== array_diff( explode( '.', ltrim( $subject, '.' ) ), $classes ) ) {
				continue;
			}
			preg_match_all( '/(?:^|;)\s*' . preg_quote( $property, '/' ) . '\s*:\s*([^;]+)/', $token[3], $values );
			foreach ( $values[1] as $value ) {
				$candidate = array( (int) str_contains( $value, '!important' ), substr_count( $selector, '.' ) );
				if ( $candidate >= $rank ) {
					$rank   = $candidate;
					$winner = trim( str_replace( '!important', '', $value ) );
				}
			}
		}
	}
	return $winner;
};

$control = 'input[type=text],textarea';
// Per case: the source CSS, then the expected width at 390px and at 1024px and the expected font size.
$cases   = array(
	'percentage'                    => array( "$control{display:block;width:100%;font-size:20px;padding:12px 30px}", '100%', '100%', '20px' ),
	// The natural width follows the font, so Jetpack's own size is released.
	'percentage without a font'     => array( "$control{width:100%}", '100%', '100%', 'revert' ),
	'percentage calc'               => array( "$control{width:calc(100% - 10px);font-size:20px}", 'calc(100% - 10px)', 'calc(100% - 10px)', '20px' ),
	'percentage in a media query'   => array( "$control{font-size:20px}@media (max-width:600px){{$control}{width:100%}}", '100%', 'auto', '20px' ),
	'length, then media percentage' => array( "$control{width:240px;font-size:20px}@media (max-width:600px){{$control}{width:100%}}", '100%', '240px', '20px' ),
	'percentage, then media length' => array( "$control{width:100%;font-size:20px}@media (min-width:600px){{$control}{width:240px}}", '100%', '240px', '20px' ),
	'length, then media percentage, without a font' => array( "$control{width:240px}@media (max-width:600px){{$control}{width:100%}}", '100%', '240px', 'revert' ),
	'percentage, then focus length' => array( "$control{width:100%;font-size:20px}input:focus,textarea:focus{width:240px}", '100%', '100%', '20px' ),
	// The producer reports no width for a state, so only the attributes can show it.
	'length, then focus percentage' => array( "$control{width:240px;font-size:20px}input:focus,textarea:focus{width:100%}", '240px', '240px', '20px' ),
	'media length only'             => array( "$control{font-size:20px}@media (max-width:600px){{$control}{width:240px}}", '240px', 'auto', '20px' ),
	'no width'                      => array( "$control{font-size:20px}", 'auto', 'auto', '20px' ),
	// A definite width never uses the natural width: its styles stay as they were.
	'length without a font'         => array( "$control{width:240px}", '240px', '240px', null ),
);

$failures = array();
$checks   = 0;
$expect   = static function ( string $name, mixed $actual, mixed $expected ) use ( &$failures, &$checks ): void {
	++$checks;
	if ( $actual !== $expected ) {
		$failures[] = $name . ': expected ' . json_encode( $expected ) . ', got ' . json_encode( $actual );
	}
};
// The plan lists hidden inputs after the visible controls, wherever the source put them.
$cases['percentage beside hidden inputs'] = array_merge( $cases['percentage'], array( '<fieldset style="display:none"><input type="hidden" name="form_id" value="65"><input type="HIDDEN" name="form_version" value="6"></fieldset>' ) );
foreach ( $cases as $name => $case ) {
	list( $css, $phone, $desktop, $font_size ) = $case;

	$row     = $seed( $css, $case[4] ?? '' );
	$overlay = $row['provider_layout_overlay_css'];
	$expect( "$name: form maps without losses", array( $row['status'], $row['mapping_decision']['losses'] ?? array() ), array( 'mapped', array() ) );
	$expect( "$name: overlay admitted", null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay ), true );

	$blocks   = ssi_role_box_parse_blocks( (string) $row['block_markup'] );
	$document = new DOMDocument();
	$document->loadHTML( '<?xml encoding="UTF-8">' . ssi_role_box_render_form( $blocks[0] ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $document );
	// The class names the editor puts on each saved input block.
	$saved = array();
	$walk  = static function ( array $blocks ) use ( &$walk, &$saved ): void {
		foreach ( $blocks as $block ) {
			if ( 'jetpack/input' === ( $block['name'] ?? null ) ) {
				$saved[] = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) );
			}
			$walk( $block['innerBlocks'] ?? array() );
		}
	};
	$walk( $blocks );
	foreach ( array( array( 'input[@type="text" and not(contains(concat(" ", @class, " "), " hidden "))]', 'size' ), array( 'textarea', 'cols' ) ) as $index => list( $query, $attribute ) ) {
		$node = $xpath->query( '//' . $query )->item( 0 );
		$expect( "$name: rendered $attribute", $node instanceof DOMElement ? $node->getAttribute( $attribute ) : null, '40' );
		$classes = $node instanceof DOMElement ? preg_split( '/\s+/', trim( $node->getAttribute( 'class' ) ) ) : array();
		$expect( "$name: rendered $attribute leaves no marker class", preg_grep( '/^ssi-intrinsic-width-/', $classes ), array() );
		$expect( "$name: saved field carries $attribute", in_array( 'ssi-intrinsic-width-40', $saved[ $index ] ?? array(), true ), true );
		foreach ( array( 'front' => array( $overlay['css'], $classes ), 'editor' => array( $overlay['editor_css'], $saved[ $index ] ?? array() ) ) as $surface => list( $sheet, $surface_classes ) ) {
			$expect( "$name: $surface $attribute width at 390px", $winning( (string) $sheet, $surface_classes, 'width', 390 ), $phone );
			$expect( "$name: $surface $attribute width at 1024px", $winning( (string) $sheet, $surface_classes, 'width', 1024 ), $desktop );
			$expect( "$name: $surface $attribute font size", $winning( (string) $sheet, $surface_classes, 'font-size', 390 ), $font_size );
		}
	}
}

foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo $checks . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
