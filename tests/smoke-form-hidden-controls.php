<?php
/**
 * Regression for #2412: a required control the source keeps hidden (a
 * conditional field that only script reveals) is left out of the Jetpack form
 * and handed off with its reason. A file input is handed off as an upload, and
 * the receipt names every control it does not map.
 *
 * #4364: a handed-off file input whose row keeps the button that opens it
 * leaves its caption as a paragraph before that button.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression, using filesystem and output without WordPress.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$form        = '<form action="/contact" method="post">'
	. '<label for="n">Name</label><input id="n" name="name" required>'
	. '<label for="svc">Service</label><select id="svc" name="service"><option value="a">A</option><option value="onsite">On site</option></select>'
	. '<div class="cond" hidden data-show-when-service="onsite"><label for="addr">Intervention address</label><input id="addr" name="service_address" required></div>'
	. '<div class="cond" hidden><label for="extra">Extra</label><input id="extra" name="extra"></div>'
	. '<label for="photo">Photo</label><input id="photo" name="photo" type="file" accept="image/*" required>'
	. '<input type="hidden" name="upload_token" value="t1"><button type="submit">Send</button></form>';
$seed        = static function ( string $form, string $css = '' ): array {
	$html        = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $form . '</main></body></html>';
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	return array( Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0], $validated );
};
list( $row, $validated ) = $seed( $form );
$decisions   = array();
foreach ( $row['field_contract'] as $entry ) {
	$decisions[ $entry['source']['name'] ?: $entry['source']['type'] ] = $entry['decision'] . ':' . ( $entry['capability'] ?? $entry['reason_code'] ?? $entry['provider_block'] ?? '' );
}
$handoffs = array_column( array_filter( $row['handoff_items'], static fn( array $item ): bool => 'control' === $item['kind'] ), 'capability', 'name' );

// The reduced page of #4364, with its upload row replaceable.
$upload_css  = 'body{margin:0;font-family:Arial;line-height:24px;font-size:16px}form{max-width:500px;padding:20px;display:grid;gap:20px}'
	. 'label{font-size:14px;line-height:1;font-weight:600}input,textarea{display:block;width:100%;box-sizing:border-box;margin-top:8px;height:36px;border:1px solid #999}'
	. '.hidden{display:none}.opt{font-weight:400;color:#666}.add{display:inline-flex;align-items:center;height:32px;padding:0 12px;border:1px solid #999;background:#eee;font-size:12px;margin-top:8px}.note{margin:6px 0 0;font-size:12px}';
$upload_seed = static fn( string $row ): array => $seed(
	'<form novalidate aria-label="Contact form"><div><label for="name">Name <span aria-hidden="true">*</span></label><input id="name" name="name"></div>'
	. '<div><label for="msg">Message</label><textarea id="msg" name="msg"></textarea></div>' . $row . '<button type="submit">Send</button></form>',
	$upload_css
)[0];
$file        = '<input type="file" accept=".pdf" class="hidden" aria-hidden="true" tabindex="-1">';
$add         = '<button class="add" type="button">Add attachment</button>';
$label       = '<label>Attachments <span class="opt">(optional, max. 4)</span></label>';
$note        = '<p class="note">Pdf, Word or image</p>';
$upload      = $upload_seed( '<div>' . $label . $file . $add . $note . '</div>' );
$captions    = static function ( array $row ): array {
	preg_match_all( '#<!-- wp:core/paragraph [^>]*__label-[^>]*--><p class="[^"]*?(ssi-form__\S+__label-\d+)">(.*?)</p>#s', $row['block_markup'], $matches, PREG_SET_ORDER );
	return $matches;
};
$rule        = static fn( array $row ): string => preg_match( '/\.' . preg_quote( $captions( $row )[0][1] ?? 'none', '/' ) . '\{([^}]*)\}/', $row['provider_layout_overlay_css']['css'], $match ) ? $match[1] : '';
$in_order    = static function ( array $row, string ...$texts ): bool {
	$text = wp_strip_all_tags( $row['block_markup'] );
	$at   = array_map( static fn( string $needle ) => strpos( $text, $needle ), $texts );
	$sort = $at;
	sort( $sort );
	return ! in_array( false, $at, true ) && $sort === $at;
};
$handoff     = current( array_filter( $upload['handoff_items'], static fn( array $item ): bool => 'control' === $item['kind'] ) );
$button_first = $upload_seed( '<div>' . $label . $note . $add . $file . '</div>' );
$block_label  = $upload_seed( '<div>' . str_replace( '<label>', '<label style="display:block">', $label ) . $file . $add . '</div>' );
$separate_row = $upload_seed( '<div><div>' . $label . '</div>' . $file . $add . '</div>' );
$own_block    = $upload_seed( '<div><label for="up">Attachments</label><div><input id="up" type="file" class="hidden">' . $add . '</div></div>' );
$unsafe       = $upload_seed( '<div><label>Attachments <b onclick="x()">now</b></label>' . $file . $add . '</div>' );

$checks = array(
	'caption stays with its inline markup'     => 1 === count( $captions( $upload ) ) && str_starts_with( $captions( $upload )[0][2], 'Attachments <span class="opt"' ) && 'Attachments (optional, max. 4)' === wp_strip_all_tags( $captions( $upload )[0][2] ),
	'caption precedes its button and note'     => $in_order( $upload, 'Attachments (optional', 'Add attachment', 'Pdf, Word or image' ),
	'inline caption shares the button line'    => str_contains( $rule( $upload ), 'display:inline;' ) && str_contains( $rule( $upload ), 'font-weight:600' ),
	'upload hand-off is unchanged'             => array( 'file' ) === $upload['skipped_types'] && 'file_upload' === $handoff['capability'] && 'Attachments (optional, max. 4)' === $handoff['label'] && 'file_upload' === $upload['unsupported_capabilities'][0]['capability'],
	'caption keeps its place before the note'  => $in_order( $button_first, 'Attachments (optional', 'Pdf, Word or image', 'Add attachment' ),
	'block caption keeps its own line'         => str_contains( $rule( $block_label ), 'display:block' ),
	'caption in its own wrapper stays stacked' => str_contains( $rule( $separate_row ), 'display:block' ),
	'caption with its own block is not copied' => 1 === substr_count( wp_strip_all_tags( $own_block['block_markup'] ), 'Attachments' ),
	'caption drops event handlers'             => 1 === count( $captions( $unsafe ) ) && str_contains( $captions( $unsafe )[0][2], 'now</b>' ) && ! str_contains( $captions( $unsafe )[0][2], 'onclick' ),
	'row without a button leaves no caption'   => array() === $captions( $upload_seed( '<div>' . $label . '<input type="file"></div>' ) ),
	'hidden button leaves no caption'          => array() === $captions( $upload_seed( '<div>' . $label . '<input type="file"><button class="hidden" type="button">Add</button></div>' ) ),
	'hidden row leaves no caption'             => array() === $captions( $upload_seed( '<div class="hidden">' . $label . $file . $add . '</div>' ) ) && array() === $captions( $upload_seed( '<div hidden>' . $label . $file . $add . '</div>' ) ),
	'hidden caption leaves no caption'         => array() === $captions( $upload_seed( '<div><label class="hidden">Attachments</label>' . $file . $add . '</div>' ) ) && array() === $captions( $upload_seed( '<div><label hidden>Attachments</label>' . $file . $add . '</div>' ) ),
	'suppressed control leaves no caption'     => array() === $captions( $upload_seed( '<div><label for="x">Extra</label><input id="x" name="x" class="hidden">' . $add . '</div>' ) ),
	'fixture maps'                            => 'mapped' === $row['status'] && empty( $validated['errors'] ),
	'every control has a decision'            => 7 === count( $row['field_contract'] ),
	'hidden required field is handed off'     => 'handoff:conditional_visibility' === ( $decisions['service_address'] ?? '' ) && 'conditional_visibility' === ( $handoffs['service_address'] ?? '' ),
	'hidden optional field is suppressed'     => 'suppressed:unconditionally_hidden_control' === ( $decisions['extra'] ?? '' ),
	'file input is handed off as an upload'   => 'handoff:file_upload' === ( $decisions['photo'] ?? '' ) && 'file_upload' === ( $handoffs['photo'] ?? '' ),
	'conditional fields are not seeded'            => ! str_contains( $row['block_markup'], 'Intervention address' ) && ! str_contains( $row['block_markup'], '"label":"Extra"' ),
	'valued hidden input is mapped'           => 'mapped:jetpack/field-hidden' === ( $decisions['upload_token'] ?? '' ),
	'visible fields are seeded'               => 'mapped:jetpack/field-text' === ( $decisions['name'] ?? '' ) && 'mapped:jetpack/field-select' === ( $decisions['service'] ?? '' ),
);
$failed = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
if ( $failed ) {
	fwrite( STDERR, 'FAIL: ' . implode( ', ', $failed ) . "\n" . wp_json_encode( $decisions ) . "\n" );
	exit( 1 );
}
echo "form hidden controls passed\n";
