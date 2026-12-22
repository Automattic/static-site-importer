<?php
/** Indexed readable forms keep source wrappers rather than projecting topology. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files' => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-readable-shapes.html' ) ),
) )->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
$row = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
$checks = array(
	'validated tree reaches seeder' => empty( $validated['errors'] ) && ! empty( $validated['forms'][0]['readable_blocks'] ),
	'form maps with no gate losses' => 'mapped' === $row['status'] && empty( $row['mapping_decision']['losses'] ),
);
$anchor = $declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] ?? '';
$page = $result['serialized_blocks'];
// Apply the canonical binding to the actual compiled page, not a fabricated shell.
$checks['binding anchor is in page'] = '' !== $anchor && 1 === substr_count( $page, $anchor );
$page = str_replace( $anchor, $row['block_markup'], $page );
$checks['exactly one provider form'] = 1 === substr_count( $page, '<!-- wp:jetpack/contact-form ' );
$checks['no topology losses'] = ! array_filter( $row['computed_layout_receipt']['losses'] ?? array(), static fn( array $loss ): bool => in_array( $loss['reason_code'], array( 'provider_wrapper_layout_unrepresentable', 'unsupported_semantic_wrapper', 'layout_target_unrepresentable' ), true ) );
$approximations = array_filter( $row['computed_layout_receipt']['losses'] ?? array(), static fn( array $loss ): bool => 'semantic_wrapper_approximated' === $loss['reason_code'] );
$checks['one non-gating fieldset approximation'] = 1 === count( $approximations ) && ! Static_Site_Importer_Form_Mapping_Decision::requires_gate( current( $approximations ) );
foreach ( array( 'Topic', 'Booking', 'Days', 'Name', 'Email', 'Phone', 'Location', 'Date', 'Guests', 'Message', 'privacy policy', 'We reply within two working days.' ) as $text ) {
	$checks[ 'copy: ' . $text ] = str_contains( $page, $text );
}
$source = $entities[0]['readable_blocks'][0];
$provider = parse_blocks( $row['block_markup'] )[0];
// The provider block carries only the form scope; the readable root is its one child.
$checks['provider block carries only the scope'] = 'jetpack/contact-form' === $provider['blockName'] && array( 'className' ) === array_keys( $provider['attrs'] ) && 1 === count( $provider['innerBlocks'] );
$actual = $provider['innerBlocks'][0];
// Compare every unchanged block and every substituted leaf at its exact path.
$compare = static function( array $before, array $after, string $path = 'root' ) use ( &$compare, &$checks ): void {
	if ( isset( $before['form_control_index'] ) ) {
		$index = $before['form_control_index'];
		if ( 'core/buttons' === ( $after['blockName'] ?? '' ) ) {
			$checks[ 'button parent at ' . $path ] = 1 === count( $after['innerBlocks'] );
			$after = $after['innerBlocks'][0];
		}
		$checks[ 'control at ' . $path ] = 14 === $index ? 'core/button' === $after['blockName'] && 'submit' === ( $after['attrs']['type'] ?? '' ) && '' !== trim( wp_strip_all_tags( $after['innerHTML'] ) ) : ( in_array( $index, array( 0, 1, 2, 9, 10, 11 ), true ) ? 'core/button' === $after['blockName'] : str_starts_with( $after['blockName'], 'jetpack/field-' ) );
		return;
	}
	// A fieldset's legend is stated once, as its group label, and renders as the group's first child.
	if ( 'group' === ( $before['form_field']['kind'] ?? null ) ) {
		$legend = $after['innerBlocks'][0] ?? array();
		$checks[ 'legend at ' . $path ] = 'core/paragraph' === ( $legend['blockName'] ?? null ) && wp_strip_all_tags( $before['form_field']['label'] ) === trim( wp_strip_all_tags( $legend['innerHTML'] ) ) && $before['form_field']['label_attributes']['style'] === $legend['attrs']['style'];
		if ( $checks[ 'legend at ' . $path ] ) {
			array_shift( $after['innerBlocks'] );
			array_splice( $after['innerContent'], array_search( null, $after['innerContent'], true ), 1 );
		}
	}
	// The root keeps its saved frame (padding, border, layout classes); only the element becomes a div inside the provider's form.
	$root_markup = static fn( array $block ): string => implode( '', array_filter( $block['innerContent'], 'is_string' ) );
	$checks[ 'wrapper at ' . $path ] = 'root' === $path ? 'core/group' === $after['blockName'] && array_diff_key( $before['attrs'], array( 'tagName' => true ) ) === $after['attrs'] && str_replace( array( '<form ', '</form>' ), array( '<div ', '</div>' ), $root_markup( $before ) ) === $root_markup( $after ) && str_contains( $root_markup( $after ), 'padding-top:28px' ) : $before['blockName'] === $after['blockName'] && $before['attrs'] === $after['attrs'] && $before['innerContent'] === $after['innerContent'];
	$checks[ 'child count at ' . $path ] = count( $before['innerBlocks'] ) === count( $after['innerBlocks'] );
	foreach ( $before['innerBlocks'] as $i => $child ) {
		$compare( $child, $after['innerBlocks'][ $i ] ?? array(), $path . '/' . $i );
	}
};
$compare( $source, $actual );
$checks['field paint still compiles'] = str_contains( $row['provider_layout_overlay_css']['css'] ?? '', 'border-radius:12px' );
$checks['textarea rows still compile'] = str_contains( $page, 'ssi-textarea-rows-' );
// Captured shells replace their member buttons with one semantic choice field.
foreach ( array( false, true ) as $multiple ) {
	$captured = $validated['forms'][0];
	$captured['choice_groups'] = array( array(
		'group' => array( 'tag' => 'div' ),
		'choices' => array( array( 'label' => 'General', 'source_value' => 'general' ), array( 'label' => 'Bookings', 'source_value' => 'bookings' ), array( 'label' => 'Other', 'source_value' => 'other' ) ),
		'observed_transition' => array( 'selected_index' => $multiple ? null : 1, 'selected' => array( $multiple, true, false ) ),
	) );
	// A fieldset framing one captured choice group is that group's node.
	$captured['readable_blocks'][0]['innerBlocks'][1]['form_choice_group_index'] = 0;
	$choice_row = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $captured ) ) )['forms'][0];
	$choice_tree = parse_blocks( $choice_row['block_markup'] )[0]['innerBlocks'][0]['innerBlocks'][1];
	$checks['captured choice ' . (int) $multiple] = 'mapped' === $choice_row['status'] && ( $multiple ? 'jetpack/field-checkbox-multiple' : 'jetpack/field-radio' ) === $choice_tree['blockName'] && str_contains( $choice_tree['attrs']['className'], 'is-style-button' ) && array( 'General', 'Bookings', 'Other' ) === $choice_tree['attrs']['options'];
	// The fieldset's legend names the field, and the choice the source shows selected is its default.
	$checks['choice field named by its legend ' . (int) $multiple] = array( 'label' => 'Topic' ) === $choice_tree['innerBlocks'][0]['attrs'];
	$checks['choice default is the source selection ' . (int) $multiple] = ( $multiple ? null : 'Bookings' ) === ( $choice_tree['attrs']['defaultValue'] ?? null );
	// The source row lays out the options, each option takes its choice's paint,
	// and the selected paint follows the checked option.
	$options = $choice_tree['innerBlocks'][1];
	$overlay = $choice_row['provider_layout_overlay_css'];
	$option_class = $options['innerBlocks'][1]['attrs']['className'] ?? '';
	$other_class = $options['innerBlocks'][2]['attrs']['className'] ?? '';
	// The declarations of the rules whose selector names one class (with an optional suffix).
	$rule = static fn( string $css, string $selector ): string => implode( ';', preg_match_all( '/(?:(?<=\})|^)[^{}]*\.' . preg_quote( $selector, '/' ) . '(?=[,{])[^{}]*\{([^}]*)\}/', $css, $found ) ? $found[1] : array() );
	$lays_out = static fn( string $declarations ): bool => array() === array_diff( array( 'display:flex!important', 'flex-wrap:wrap!important', 'gap:8px!important' ), explode( ';', $declarations ) );
	$checks['choice row lays out the options ' . (int) $multiple] = $lays_out( $rule( $overlay['css'], $options['attrs']['className'] ?? '-' ) ) && $lays_out( $rule( $overlay['editor_css'], $options['attrs']['className'] ?? '-' ) );
	$checks['choice options take their paint ' . (int) $multiple] = str_contains( $rule( $overlay['css'], $other_class ), 'background:#fff!important;border:2px solid #ddd!important;border-radius:999px!important' )
		// A source button keeps its border-box sizing on the provider's label option.
		&& str_contains( $rule( $overlay['css'], $other_class ), 'box-sizing:border-box!important' );
	$checks['choice overlay is admitted ' . (int) $multiple] = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay );
	$checks['checked option takes the selected paint ' . (int) $multiple] = $multiple
		? ! str_contains( $overlay['css'], ':checked' )
		: 'background:#111!important;border:2px solid #111!important;color:#fff!important' === $rule( $overlay['css'], $option_class . ':has(> input:checked)' ) && str_contains( $rule( $overlay['editor_css'], $option_class ), 'background:#111!important;border:2px solid #111!important;color:#fff!important' ) && ! str_contains( $rule( $overlay['editor_css'], $other_class ), '#111' );
}
// Suppression removes the child and its null slot, not its source ancestors: the
// emptied wrapper is still an item of its row, as it is in the source.
$hidden = $validated['forms'][0];
$hidden['controls'][3]['type'] = 'hidden';
$hidden_row = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $hidden ) ) )['forms'][0];
$hidden_tree = parse_blocks( $hidden_row['block_markup'] )[0]['innerBlocks'][0];
$checks['hidden bookkeeping dropped without dropping row'] = 'mapped' === $hidden_row['status'] && 3 === count( $hidden_tree['innerBlocks'][2]['innerBlocks'] ) && array() === $hidden_tree['innerBlocks'][2]['innerBlocks'][0]['innerBlocks'];
// Incomplete producer trees are explicitly declined through the public seeder.
$partial = $validated['forms'][0];
unset( $partial['readable_blocks'][0]['innerBlocks'][2]['innerBlocks'][0]['innerBlocks'][0]['form_control_index'] );
$checks['partial trees are unsupported'] = ! Static_Site_Importer_Form_Readable_Substitution::supports( $partial );
// A formless pseudo-form's tree is rooted at its plain container group.
$pseudo = $validated['forms'][0];
unset( $pseudo['readable_blocks'][0]['attrs']['tagName'] );
$checks['pseudo-form container root is supported'] = Static_Site_Importer_Form_Readable_Substitution::supports( $pseudo );
$pseudo_row = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $pseudo ) ) )['forms'][0];
$checks['pseudo-form container root is mapped'] = 'mapped' === $pseudo_row['status'] && str_contains( (string) $pseudo_row['block_markup'], '<!-- wp:jetpack/contact-form ' );
$landmark = $validated['forms'][0];
$landmark['readable_blocks'][0]['attrs']['tagName'] = 'section';
$checks['other tagged roots are unsupported'] = ! Static_Site_Importer_Form_Readable_Substitution::supports( $landmark );
$legacy = $validated['forms'][0];
unset( $legacy['readable_blocks'] );
$empty = $validated['forms'][0];
$empty['readable_blocks'] = array();
foreach ( array( 'missing' => $legacy, 'empty' => $empty, 'partial' => $partial ) as $case => $unsupported ) {
	$declined = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $unsupported ) ) )['forms'][0];
	$checks[ $case . ' tree has gate-visible reason' ] = 'skipped' === $declined['status'] && 'incomplete_readable_form_tree' === $declined['reason'] && false === $declined['runtime_mapped'] && empty( $declined['block_markup'] );
}
$before = $declined;
$checks['root presentation retained'] = $source['attrs']['style'] === $actual['attrs']['style'] && ( $source['attrs']['layout'] ?? null ) === ( $actual['attrs']['layout'] ?? null ) && ! isset( $actual['attrs']['tagName'] );
$checks['indices never serialize'] = ! str_contains( $page, 'form_control_index' ) && ! str_contains( $page, 'form_choice_group_index' );
echo 'Before: ' . ( $before['mapping_decision']['status'] ?? $before['status'] ) . ', gate losses=' . count( $before['mapping_decision']['losses'] ?? array() ) . "\n";
echo 'After: ' . $row['status'] . ', gate losses=' . count( $row['mapping_decision']['losses'] ) . ', fields=' . $row['field_count'] . "\n";
// Exercise both presentation facts on a neutral, fully indexed producer tree.
$boxes_result = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-readable-boxes.html' ) ),
	)
)->toArray();
$boxes_plan        = $boxes_result['source_reports']['wordpress_site_plan'];
$boxes_declaration = current( array_filter( $boxes_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$boxes_entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $boxes_declaration['payload']['entities'], $boxes_plan );
$boxes_validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $boxes_entities ) );
$boxes_row         = Static_Site_Importer_Form_Seeder::seed( $boxes_validated )['forms'][0];
$checks['box fixture uses readable substitution'] = empty( $boxes_validated['errors'] ) && Static_Site_Importer_Form_Readable_Substitution::supports( $boxes_validated['forms'][0] ) && 'mapped' === $boxes_row['status'];
$boxes_css = $boxes_row['provider_layout_overlay_css']['css'] ?? '';
$checks['readable checkbox wrap has source gap'] = 1 === preg_match( '/[^{}]*-wrap \\.contact-form__checkbox-wrap\\{[^{}]*gap:8px/', $boxes_css );
$checks['readable editor checkbox option has source gap'] = 1 === preg_match( '/[^{}]* > \\.wp-block-jetpack-option\\{[^{}]*gap:8px/', $boxes_row['provider_layout_overlay_css']['editor_css'] ?? '' );
$checks['readable submit wrapper has no padding'] = 1 === preg_match( '/[^{}]* \\.ssi-form__[a-z][a-z0-9-]*_[0-9]+__(?:field|submit|control|label)-[0-9]+\\{[^{}]*padding:0!important(?:;|\\})/', $boxes_css ) && ! preg_match( '/[^{}]* \\.ssi-form__[a-z][a-z0-9-]*_[0-9]+__(?:field|submit|control|label)-[0-9]+\\{[^{}]*padding:5px 10px/', $boxes_css );
// A form with no captured presentation still gets the provider base rules; the
// overlay it contributes must be admitted, or the whole import is rejected.
$plain_result = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files' => array( 'index.html' => '<main><form><label>Email <input type="email" name="email" required></label><button type="submit">Contact me</button></form></main>' ),
) )->toArray();
$plain_plan = $plain_result['source_reports']['wordpress_site_plan'];
$plain_declaration = current( array_filter( $plain_plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$plain_row = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $plain_declaration['payload']['entities'], $plain_plan ) ) ) )['forms'][0];
$plain_overlays = Static_Site_Importer_Entity_Materializer_Registry::provider_layout_overlays( array( array( 'forms' => array( $plain_row ) ) ) );
$checks['unstyled form overlay is admitted'] = 'mapped' === $plain_row['status'] && 1 === count( $plain_overlays ) && null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $plain_overlays[0] );
// A label in a sibling layout cell names its control by `for`: the provider
// field that renders that control's label consumes it, so each field renders
// one label. A label naming no control stays authored copy.
$cells_result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-sibling-cell-labels.html' ) ),
) )->toArray();
$cells_plan        = $cells_result['source_reports']['wordpress_site_plan'];
$cells_declaration = current( array_filter( $cells_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$cells_row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $cells_declaration['payload']['entities'], $cells_plan ) ) ) )['forms'][0];
$cells_labels      = array();
$collect_labels    = static function ( array $blocks ) use ( &$collect_labels, &$cells_labels ): void {
	foreach ( $blocks as $block ) {
		if ( 'jetpack/label' === $block['blockName'] ) {
			$cells_labels[] = $block['attrs']['label'] ?? '';
		} elseif ( str_ends_with( (string) $block['blockName'], '/authored-label' ) ) {
			$cells_labels[] = trim( wp_strip_all_tags( $block['attrs']['content'] ?? '' ) );
		}
		$collect_labels( $block['innerBlocks'] );
	}
};
$collect_labels( parse_blocks( $cells_row['block_markup'] ?? '' ) );
$checks['sibling cell labels: form maps'] = 'mapped' === $cells_row['status'];
$checks['sibling cell labels: one label per field'] = array( 'First name', 'Last name', 'Fields marked * are required' ) === $cells_labels;
$checks['sibling cell labels: unowned label stays authored'] = 1 === preg_match( '/authored-label \{"htmlFor":"nowhere"/', $cells_row['block_markup'] ?? '' );
// A captured text-entry control lowers to a core block, so the producer
// lowers its sibling-cell label to a core paragraph that records the control
// it names (`metadata.blocksEngineLabelFor`). The provider field still renders
// that label, so it consumes the paragraph exactly like an authored label.
$captured_result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-sibling-cell-labels-captured.html' ) ),
) )->toArray();
$captured_plan        = $captured_result['source_reports']['wordpress_site_plan'];
$captured_declaration = current( array_filter( $captured_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$captured_entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $captured_declaration['payload']['entities'], $captured_plan );
$captured_tree        = wp_json_encode( $captured_entities[0]['readable_blocks'] ?? array() );
$captured_row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $captured_entities ) ) )['forms'][0];
$captured_markup      = $captured_row['block_markup'] ?? '';
$cells_labels         = array();
$collect_labels( parse_blocks( $captured_markup ) );
$checks['captured sibling cell labels: producer lowers them to labelling paragraphs'] = 2 === substr_count( $captured_tree, '"blocksEngineLabelFor"' );
$checks['captured sibling cell labels: form maps'] = 'mapped' === $captured_row['status'];
$checks['captured sibling cell labels: one label per field'] = array( 'Name', 'Email', 'Fields marked * are required' ) === $cells_labels;
$checks['captured sibling cell labels: no paragraph copy of a field label'] = ! str_contains( $captured_markup, 'blocksEngineLabelFor' ) && ! str_contains( $captured_markup, 'id="name-label"' ) && ! str_contains( $captured_markup, 'id="email-label"' );
// The label moves into its provider field, but its cell is still an item of
// the row's layout: its own box (here a per-device margin that spaces the
// stacked rows on a phone) keeps applying, so the emptied cell stays.
$label_box_result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-sibling-cell-label-box.html' ) ),
) )->toArray();
$label_box_plan        = $label_box_result['source_reports']['wordpress_site_plan'];
$label_box_declaration = current( array_filter( $label_box_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$label_box_row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $label_box_declaration['payload']['entities'], $label_box_plan ) ) ) )['forms'][0];
$label_box_blocks      = parse_blocks( $label_box_row['block_markup'] ?? '' );
$cells_labels          = array();
$collect_labels( $label_box_blocks );
$label_box_cells = array();
$collect_cells   = static function ( array $blocks ) use ( &$collect_cells, &$label_box_cells ): void {
	foreach ( $blocks as $block ) {
		$device = $block['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-blocks-engine-capture-device-inline'] ?? '';
		if ( 'core/group' === $block['blockName'] && str_contains( $device, 'grid-row:3 / span 1' ) ) {
			$label_box_cells[] = $block;
		}
		$collect_cells( $block['innerBlocks'] );
	}
};
$collect_cells( $label_box_blocks );
$checks['label cell box: form maps'] = 'mapped' === $label_box_row['status'];
$checks['label cell box: one label per field'] = array( 'First name', 'Last name' ) === $cells_labels;
$checks['label cell box: emptied label cell keeps its per-device row spacing'] = 1 === count( $label_box_cells )
	&& str_contains( $label_box_cells[0]['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-blocks-engine-capture-device-inline'], 'margin-top:var(--row-spacing,24px)' )
	&& array() === $label_box_cells[0]['innerBlocks'];
// A provider phone field renders its own country selector: the captured
// listbox trigger it consumes takes the captured listbox panel it opens with
// it, so the hidden option rows never replay as form copy.
$phone_result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-phone-listbox-popup.html' ) ),
) )->toArray();
$phone_plan        = $phone_result['source_reports']['wordpress_site_plan'];
$phone_declaration = current( array_filter( $phone_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$phone_row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $phone_declaration['payload']['entities'], $phone_plan ) ) ) )['forms'][0];
$phone_markup      = $phone_row['block_markup'] ?? '';
$phone_fields      = array();
$collect_phone     = static function ( array $blocks ) use ( &$collect_phone, &$phone_fields ): void {
	foreach ( $blocks as $block ) {
		if ( 'jetpack/field-telephone' === $block['blockName'] ) {
			$phone_fields[] = $block;
		}
		$collect_phone( $block['innerBlocks'] );
	}
};
$collect_phone( parse_blocks( $phone_markup ) );
$checks['phone popup: form maps'] = 'mapped' === $phone_row['status'] && 1 === count( $phone_fields );
$checks['phone popup: field shows its country selector'] = true === ( $phone_fields[0]['attrs']['showCountrySelector'] ?? null ) && 'US' === ( $phone_fields[0]['attrs']['default'] ?? null );
$checks['phone popup: captured listbox panel is dropped'] = ! str_contains( $phone_markup, 'data-blocks-engine-capture-listbox-panel' ) && ! str_contains( $phone_markup, 'country-panel' ) && ! str_contains( $phone_markup, '_option-' );
$checks['phone popup: no option rows replay'] = ! str_contains( $phone_markup, 'Andorra' ) && ! str_contains( $phone_markup, '+376' ) && ! str_contains( $phone_markup, 'flags/ad.svg' );
$checks['phone popup: field box stays'] = str_contains( $phone_markup, 'phone-box' );

// The same picker painting only an icon (no country, no dial code) has no
// selection to carry: the provider field shows its selector without a default
// country rather than inventing one the source does not show.
$icon_result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-phone-listbox-icon-trigger.html' ) ),
) )->toArray();
$icon_plan        = $icon_result['source_reports']['wordpress_site_plan'];
$icon_declaration = current( array_filter( $icon_plan['runtime_declarations'], static fn( array $entry ): bool => 'forms' === ( $entry['type'] ?? null ) ) );
$icon_row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $icon_declaration['payload']['entities'], $icon_plan ) ) ) )['forms'][0];
$phone_fields     = array();
$collect_phone( parse_blocks( $icon_row['block_markup'] ?? '' ) );
$checks['icon-only phone picker: form maps'] = 'mapped' === $icon_row['status'] && 1 === count( $phone_fields );
$checks['icon-only phone picker: selector without an invented country'] = true === ( $phone_fields[0]['attrs']['showCountrySelector'] ?? null ) && ! array_key_exists( 'default', $phone_fields[0]['attrs'] ?? array() );
$checks['icon-only phone picker: captured listbox panel is dropped'] = ! str_contains( $icon_row['block_markup'] ?? '', 'data-blocks-engine-capture-listbox-panel' ) && ! str_contains( $icon_row['block_markup'] ?? '', '_option-' );
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
