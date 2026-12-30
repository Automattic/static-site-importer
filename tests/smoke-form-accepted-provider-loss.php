<?php
/**
 * Upload capability and unconditionally hidden controls are named, accepted losses.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression with WordPress/Jetpack stubs.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

// Normalized seeder input for the reduced quote form. The hidden control is
// unlabeled intentionally: its source name must still identify the dropped field.
$source = array(
	'selector' => 'form#quote',
	'controls' => array(
		array( 'tag' => 'input', 'type' => 'text', 'id' => 'n', 'name' => 'name', 'label' => 'Full Name' ),
		array( 'tag' => 'input', 'type' => 'email', 'id' => 'e', 'name' => 'email', 'label' => 'Email' ),
		array( 'tag' => 'textarea', 'type' => 'textarea', 'id' => 'd', 'name' => 'desc', 'label' => 'Project' ),
		array( 'tag' => 'input', 'type' => 'file', 'id' => 'f', 'name' => 'file', 'label' => 'Manuscript' ),
		array( 'tag' => 'input', 'type' => 'text', 'id' => 'h', 'name' => 'h', 'hidden' => array( 'property' => 'display', 'value' => 'none' ) ),
		array( 'tag' => 'button', 'type' => 'submit', 'label' => 'Submit' ),
	),
	'readable_blocks' => array(
		array(
			'blockName' => 'core/group',
			'attrs' => array( 'tagName' => 'form', 'anchor' => 'quote' ),
			'innerContent' => array( '<div id="quote">', null, null, null, null, null, null, '</div>' ),
			'innerBlocks' => array_map(
				static fn( int $index ): array => array( 'blockName' => 5 === $index ? 'core/button' : 'core/paragraph', 'attrs' => array(), 'form_control_index' => $index, 'form_field' => array( 'kind' => 'control', 'label' => array( 'Full Name', 'Email', 'Project', 'Manuscript', '', 'Submit' )[ $index ] ) ),
				range( 0, 5 )
			),
		),
	),
);
$row = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $source ) ) )['forms'][0];
$losses = array_column( $row['computed_layout_receipt']['losses'], null, 'name' );
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$assert( 'mapped' === $row['status'] && true === $row['runtime_mapped'], 'Reduced form must materialize.' );
$assert( 3 === $row['field_count'] && str_contains( $row['block_markup'], 'jetpack/contact-form' ), 'Representable fields must remain in Jetpack.' );
foreach ( array( 'Full Name', 'Email', 'Project' ) as $label ) {
	$assert( str_contains( $row['block_markup'], $label ), 'Missing field: ' . $label );
}
$assert( ! str_contains( $row['block_markup'], 'Manuscript' ) && ! str_contains( $row['block_markup'], 'authored-input' ) && ! str_contains( $row['block_markup'], 'type="file"' ), 'Dropped controls must not survive as inert inputs.' );
$assert( 2 === count( $losses ) && 'Manuscript' === $losses['file']['label'] && 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan' === $losses['file']['reason_code'], 'Receipt must name the upload and its capability obstacle.' );
$assert( 'unconditionally_hidden_control' === $losses['h']['reason_code'] && array_key_exists( 'label', $losses['h'] ), 'Receipt must identify even an unlabeled hidden field.' );
foreach ( $losses as $loss ) {
	$assert( 'accepted_reported_loss' === $loss['acceptability'] && 'omitted_unit' === $loss['loss_class'], 'Dropped field is not an accepted reported loss.' );
}
$assert( array() === $row['mapping_decision']['losses'], 'Accepted provider losses must not decline the form.' );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-import-report.php';
$report = Static_Site_Importer_Import_Report::from_array( array( 'entity_lifecycle' => array( 'entities' => array( 'quote' => array( 'forms' => array( $row ) ) ) ) ) );
$persisted = json_decode( wp_json_encode( $report ), true );
$assert( $row['computed_layout_receipt']['losses'] === $persisted['entity_lifecycle']['entities']['quote']['forms'][0]['computed_layout_receipt']['losses'], 'Import report must retain each accepted loss with its label and reason.' );

// A separate, unaccepted semantic loss must still refuse the same form.
$source['controls'][0]['description'] = 'Unrepresentable checkbox description';
$source['controls'][0]['type'] = 'checkbox';
$declined = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $source ) ) )['forms'][0];
$assert( 'skipped' === $declined['status'] && 'form_receipt_loss_unaccepted' === $declined['reason'] && false === $declined['runtime_mapped'], 'Other unaccepted losses must still refuse materialization.' );
// A site whose plan carries Jetpack's file field and that has a WordPress.com
// ID accepts the upload natively; any missing capability keeps the named loss.
class Jetpack_Gutenberg {
	public static bool $file_field = false;
	public static function get_cached_availability(): array {
		return array( 'field-file' => array( 'available' => self::$file_field ) );
	}
}
class Jetpack_Options {
	public static int $id = 0;
	public static function get_option( string $name ) {
		return 'id' === $name ? self::$id : null;
	}
}
$GLOBALS['ssi_jetpack_registered_form_blocks'][] = 'jetpack/field-file';
unset( $source['controls'][0]['description'] );
$source['controls'][0]['type'] = 'text';
foreach ( array(
	array( true, 0, false ),
	array( false, 123, false ),
	array( true, 123, true ),
) as [ $plan, $site_id, $uploads ] ) {
	Jetpack_Gutenberg::$file_field = $plan;
	Jetpack_Options::$id           = $site_id;
	$case   = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => array( $source ) ) )['forms'][0];
	$losses = array_column( $case['computed_layout_receipt']['losses'], 'reason_code', 'name' );
	$assert( 'mapped' === $case['status'], 'The form materializes whatever the upload capability.' );
	$assert( $uploads === str_contains( $case['block_markup'], '<!-- wp:jetpack/field-file' ) && $uploads === str_contains( $case['block_markup'], 'Manuscript' ), 'The upload maps to Jetpack\'s file field exactly when the site can accept it.' );
	$assert( $uploads === ! isset( $losses['file'] ), 'A mapped upload is not reported lost; an unmapped one is.' );
}
$assert( str_contains( $case['block_markup'], '<div class="wp-block-jetpack-dropzone">' ), 'The file field carries its dropzone saved markup.' );
// The provider's file picker accepts its own fixed types. Compile real source
// markup, because the producer's control facts do not carry `accept`: an
// optional restricted upload is left out and named, and only that field.
$compile = static function ( string $attributes ): array {
	$html        = '<!doctype html><html><body><main><form><input type="hidden" name="source" value="web"><label>Email<input type="email" name="email"></label><label>Manuscript<input type="file" name="file" ' . $attributes . '></label><button type="submit">Send</button></form></main></body></html>';
	$compiled    = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $compiled['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
};
$endpoint = 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan';
$types    = 'jetpack_file_field_accepts_fixed_types';
$gated    = 'unsupported_control_attribute';
foreach ( array(
	// Input attributes, uploads available, form status, picker emitted, upload loss reasons, types named to the owner.
	'restricted'                      => array( 'accept=".pdf"', true, 'mapped', false, array( $types ), '.pdf' ),
	'restricted, several files'       => array( 'accept=".pdf,.docx" multiple', true, 'mapped', false, array( $types ), '.pdf,.docx' ),
	'unrestricted'                    => array( '', true, 'mapped', true, array(), '' ),
	'empty accept'                    => array( 'accept=" "', true, 'mapped', true, array(), '' ),
	'any type'                        => array( 'accept="*/*"', true, 'mapped', true, array(), '' ),
	'several files of any type'       => array( 'multiple', true, 'skipped', false, array( $gated ), '' ),
	'required, unrestricted'          => array( 'required', true, 'mapped', true, array(), '' ),
	'required, restricted'            => array( 'accept=".pdf" required', true, 'skipped', false, array( $gated ), '' ),
	'aria-required, restricted'       => array( 'accept=".pdf" aria-required="true"', true, 'skipped', false, array( $gated ), '' ),
	'required, restricted, several'   => array( 'accept=".pdf" multiple required', true, 'skipped', false, array( $gated, $gated ), '' ),
	'restricted, uploads unavailable' => array( 'accept=".pdf" multiple', false, 'mapped', false, array( $endpoint ), '' ),
) as $name => [ $attributes, $available, $status, $picker, $reasons, $named_types ] ) {
	Jetpack_Gutenberg::$file_field = $available;
	$case                          = $compile( $attributes );
	$losses                        = array_values( array_filter( $case['computed_layout_receipt']['losses'], static fn( array $loss ): bool => in_array( $loss['reason_code'], array( $endpoint, $types, $gated ), true ) ) );
	$handoffs                      = array_values( array_filter( $case['handoff_items'], static fn( array $item ): bool => 'control' === $item['kind'] ) );
	$assert( $status === $case['status'], $name . ': form status is ' . $case['status'] . '.' );
	$assert( ( 'mapped' === $status ) === $case['runtime_mapped'] && str_contains( $case['block_markup'], 'wp:jetpack/field-email' ), $name . ': the email field is editable exactly when the form maps.' );
	// A declined row keeps its proposed markup as evidence; nothing of it is imported.
	$assert( 'mapped' !== $status || $picker === str_contains( $case['block_markup'], 'wp:jetpack/field-file' ), $name . ': the fixed-type picker stands in only for an unrestricted upload.' );
	$assert( $reasons === array_column( $losses, 'reason_code' ), $name . ': upload losses are ' . wp_json_encode( $losses ) . '.' );
	if ( '' !== $named_types ) {
		$assert( 'accepted_reported_loss' === $losses[0]['acceptability'] && 'file' === $losses[0]['name'] && 'Manuscript' === $losses[0]['label'], $name . ': the receipt names the omitted upload.' );
		$assert( 1 === count( $handoffs ) && 'file' === $handoffs[0]['name'] && $types === $handoffs[0]['reason_code'] && str_contains( $handoffs[0]['message'], 'limited to ' . $named_types . ',' ), $name . ': the owner is told which upload to check and its types.' );
	}
}
echo "form accepted provider loss passed\n";
