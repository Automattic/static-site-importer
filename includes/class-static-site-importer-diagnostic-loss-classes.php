<?php
/**
 * Product-facing diagnostic loss classes.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionFindingContract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classifies existing diagnostics into stable product readiness buckets.
 *
 * Two kinds of row arrive here:
 *
 *  1. Producer findings emitted by blocks-engine's php-transformer. These conform
 *     to {@see ConversionFindingContract} (schema
 *     `blocks-engine/php-transformer/conversion-finding/v1`) and already carry an
 *     authoritative `reason_code` / `pattern_family` / `repair_bucket` triplet.
 *     They are classified by mapping the contract's `repair_bucket` remediation
 *     lane onto a product bucket — never by inspecting strings.
 *  2. Importer-side rows raised by this plugin (materialization failures, gating,
 *     document routing). These are not producer findings, carry no contract
 *     identifier, and are classified by the legacy heuristic below.
 *
 * Exception to both paths: the transformer's artifact normalizer drops files at
 * a declared limit (`file_limit_exceeded`, `artifact_file_too_large`,
 * `artifact_total_too_large`) and reports each drop as a warning. Those rows do
 * carry a code, so the contract accepts them, but they name no remediation lane
 * and land in the generic review bucket -- still an acceptable conversion, even
 * though the files are gone. Consumers re-own them first via
 * {@see reown_compiler_file_drop()} and stamp the loss class explicitly.
 *
 * Degrade codes are classified by code before either path runs. A producer
 * that hits a representability limit confined to one unit drops or degrades
 * that unit, keeps going, and names the loss once. Those rows are accepted,
 * reported losses: the import completes, and the loss is counted rather than
 * filed as a clean conversion or as an imported-output defect. Each code in
 * {@see REPORTED_LOSS_CODES} names its loss class, unit and owning layer, and
 * consumers stamp that finding shape via {@see reown_reported_loss()}. A
 * `page_compile_omitted` row is the page-unit case: a non-entrypoint page
 * Blocks Engine could not represent is absent from the plan.
 *
 * The registry holds only codes this importer and Blocks Engine own. Rows
 * from any other producer describe themselves: a source finding
 * ({@see Static_Site_Importer_Source_Findings}) carries its own `loss_class`,
 * `unit` and `owning_layer` and is classified by its explicit loss class.
 *
 * Keeping those two paths distinct is the point: previously every row went
 * through the heuristic, so an upstream vocabulary change silently rerouted
 * findings into the wrong product bucket instead of failing.
 *
 * Producer rows may already carry `loss_class`. Known aliases are rewritten
 * to the canonical constant before either path runs, so every downstream
 * consumer sees one vocabulary. An unrecognized explicit value is not
 * evidence of an importer bug; it is recorded as vocabulary drift and
 * classified {@see UNRECOGNIZED_LOSS_CLASS} rather than falling through.
 */
class Static_Site_Importer_Diagnostic_Loss_Classes {

	public const NATIVE_CONVERSION            = 'native_conversion';
	public const EDITABLE_APPROXIMATION       = 'editable_approximation';
	public const PRESERVED_RUNTIME_ISLAND     = 'preserved_runtime_island';
	public const PAGE_COMPILE_OMITTED         = 'page_compile_omitted';
	public const DEGRADED_UNIT                = 'degraded_unit';
	public const OMITTED_UNIT                 = 'omitted_unit';
	public const UNSUPPORTED_LOSS             = 'unsupported_loss';
	public const IMPORTER_MATERIALIZATION_BUG = 'importer_materialization_bug';

	/**
	 * Acceptability of a loss class, stamped on every normalized row.
	 *
	 * `accepted_reported_loss` means the import completes and the loss is
	 * reported: the unit is degraded or omitted by design at a representability
	 * limit, so it is neither a clean conversion nor an imported-output defect.
	 */
	public const ACCEPTABLE_PRESERVATION             = 'acceptable_preservation';
	public const ACCEPTABLE_CONVERSION               = 'acceptable_conversion';
	public const ACCEPTED_REPORTED_LOSS              = 'accepted_reported_loss';
	public const UNACCEPTABLE_IMPORTED_OUTPUT_DEFECT = 'unacceptable_imported_output_defect';

	/** Owning layers named on reported-loss rows. */
	public const OWNING_LAYER_BLOCKS_ENGINE        = 'blocks-engine';
	public const OWNING_LAYER_STATIC_SITE_IMPORTER = 'static-site-importer';

	/**
	 * Producer sent a `loss_class` this plugin does not recognize.
	 *
	 * Not a product-readiness bucket and not a member of {@see classes()}.
	 * Counted separately so vocabulary drift cannot inflate
	 * {@see IMPORTER_MATERIALIZATION_BUG}.
	 */
	public const UNRECOGNIZED_LOSS_CLASS = 'unrecognized_loss_class';

	/** Importer-owned type for files truncated at the compiler's file-count limit. */
	public const OMITTED_ARTIFACT_FILES_TYPE = 'omitted_artifact_files';

	/** A runtime control omitted because another binding owns its source range. */
	public const OVERLAPPING_PROVIDER_BINDING = 'overlapping_provider_binding';

	/** Importer-owned type for a single file dropped at a byte limit. */
	public const OMITTED_ARTIFACT_FILE_TYPE = 'omitted_artifact_file';

	/**
	 * Compiler artifact drop code => importer-owned diagnostic type.
	 *
	 * @var array<string,string>
	 */
	private const COMPILER_FILE_DROP_TYPES = array(
		'file_limit_exceeded'      => self::OMITTED_ARTIFACT_FILES_TYPE,
		'artifact_file_too_large'  => self::OMITTED_ARTIFACT_FILE_TYPE,
		'artifact_total_too_large' => self::OMITTED_ARTIFACT_FILE_TYPE,
	);

	/**
	 * Degrade code => accepted, reported loss.
	 *
	 * Each producer code that degrades or omits one unit at a representability
	 * limit is classified here by code, never by the contract's generic
	 * `review_generic_mapping` lane (an acceptable conversion) or the heuristic
	 * (which files runtime targets and form graphs as importer bugs).
	 *
	 * - {@see DEGRADED_UNIT}: the unit stays, with reduced fidelity.
	 * - {@see OMITTED_UNIT}: the unit is gone from the import.
	 * - {@see PAGE_COMPILE_OMITTED}: the omitted unit is a whole page.
	 *
	 * `unit` is the default when the producer row names none.
	 *
	 * Set affects_page to false only for losses that don't affect the imported
	 * page as seen by a visitor or editor. This does not change classification.
	 *
	 * @var array<string,array{loss_class:string,unit:string,owning_layer:string,affects_page?:bool}>
	 */
	private const REPORTED_LOSS_CODES = array(
		'page_compile_omitted'                            => array(
			'loss_class'   => self::PAGE_COMPILE_OMITTED,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'editability_policy_degraded'                     => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'html_include_budget_exceeded'                    => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'html_include_directive_ignored'                  => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'glyph_color_undecodable'                         => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'wordpress_site_plan_unresolved_navigation_link'  => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'runtime_dependency_target_missing'               => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'block',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'wordpress_site_plan_colliding_asset_target'      => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'asset',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'wordpress_site_plan_omitted_link_declaration'    => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'runtime_entity_dropped'                          => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'runtime_declaration_dropped'                     => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'declaration',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'runtime_entity_binding_unanchored'               => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'binding',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'runtime_form_graph_rejected'                     => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		// A runtime entity declaration the importer's provider validation rejected
		// (a layout graph, presentation graph or control topology that breaks the
		// Blocks Engine producer contract). The declaration is dropped, its element
		// keeps the compiled static markup, and its bindings are ignored.
		'runtime_declaration_rejected'                    => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		// Unrendered head declarations are ledger losses, not damage to the page content.
		'document_head_element_dropped'                   => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
			'affects_page' => false,
		),
		// Static-content admission: an asset skipped or a non-entry page
		// dropped because it is not static content.
		'static_site_importer_non_static_file_skipped'    => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'file',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		'static_site_importer_non_static_page_dropped'    => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// Static-content admission: an SVG kept as inert artwork after its
		// script or other active content was removed.
		'static_site_importer_svg_active_content_removed' => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'file',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// A dropped inline script changed page elements, which import without its changes.
		'static_site_importer_script_content_dropped'     => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'block',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// An archive entry skipped unread at a per-entry size or ratio limit.
		'static_site_importer_archive_entry_skipped'      => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'file',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// Optional capture evidence was skipped before the bundle was read.
		'static_site_importer_capture_report_skipped'     => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'report',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
			'affects_page' => false,
		),
		// A non-entry URL route that could not be collected.
		'static_site_importer_url_route_omitted'          => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'route',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// A web font face that could not be fetched or resolved is dropped, or
		// its remote stylesheet import is kept instead of a local copy.
		'font_face_unavailable'                           => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'asset',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// The font producer could not declare a face for this source.
		'font_producer_source_unavailable'                => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'asset',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// An image the Media Library would not hold is served from its theme
		// destination instead.
		'media_library_asset_unavailable'                 => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'asset',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// A provider's native block replaced a source region without one of its
		// controls, such as a direct-checkout button beside the cart action.
		'provider_purchase_action_omitted'                => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'control',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		self::OVERLAPPING_PROVIDER_BINDING                => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'control',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		// Source files the compiler dropped at a declared file-count or byte
		// limit, re-owned by {@see reown_compiler_file_drop()}.
		self::OMITTED_ARTIFACT_FILES_TYPE                 => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'file',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		self::OMITTED_ARTIFACT_FILE_TYPE                  => array(
			'loss_class'   => self::OMITTED_UNIT,
			'unit'         => 'file',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		// The conversion that keeps a design's HTML: what works differently from the
		// design, or was left for someone to decide. Its other codes report no loss.
		'original_html_article_lists_fixed'               => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'site',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_article_unclear'                   => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_articles_undated'                  => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_base_address_ignored'              => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_fields_without_form'               => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_form_left_alone'                   => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_form_notice_to_check'              => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_form_own_ending_left_out'          => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_form_server_missing'               => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_form_with_upload_not_sent'         => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'original_html_page_drawn_by_script'              => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_BLOCKS_ENGINE,
		),
		'static_site_importer_original_html_article_kept_as_page' => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'page',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		'static_site_importer_original_html_forms_not_connected' => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'item',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		'static_site_importer_original_html_icon_only_in_theme' => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'asset',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
		'static_site_importer_original_html_unavailable'  => array(
			'loss_class'   => self::DEGRADED_UNIT,
			'unit'         => 'site',
			'owning_layer' => self::OWNING_LAYER_STATIC_SITE_IMPORTER,
		),
	);

	/**
	 * Classification provenance markers, returned by {@see classify_with_provenance()}.
	 */
	public const SOURCE_CODE         = 'code';
	public const SOURCE_EXPLICIT     = 'explicit';
	public const SOURCE_CONTRACT     = 'contract';
	public const SOURCE_HEURISTIC    = 'heuristic';
	public const SOURCE_UNRECOGNIZED = 'unrecognized';

	/**
	 * Producer spellings that mean a canonical SSI class.
	 *
	 * Blocks Engine's responsive-image fallback keeps the source markup, so
	 * it is an approximation, not missing content. Unsupported-loss aliases
	 * indicate content or behavior that did not survive.
	 *
	 * @var array<string,string>
	 */
	private const CLASS_ALIASES = array(
		'runtime_island_preserved'   => self::PRESERVED_RUNTIME_ISLAND,
		'native_block_gap_preserved' => self::EDITABLE_APPROXIMATION,
		'capability_gap'             => self::UNSUPPORTED_LOSS,
		'content_loss'               => self::UNSUPPORTED_LOSS,
		'interactive_behavior_loss'  => self::UNSUPPORTED_LOSS,
		'missing_functional_content' => self::UNSUPPORTED_LOSS,
		'unsupported_element_loss'   => self::UNSUPPORTED_LOSS,
	);

	/**
	 * Upstream contract `repair_bucket` remediation lane => product-facing bucket.
	 *
	 * This is the entire cross-repo coupling, stated once and explicitly. Every
	 * lane {@see ConversionFindingContract::classify()} can emit appears here; an
	 * upstream rename or addition surfaces as an unmapped lane rather than as a
	 * silent reclassification.
	 *
	 * @var array<string,string>
	 */
	private const REPAIR_BUCKET_CLASSES = array(
		// Nothing to repair — the conversion landed natively, or the finding is
		// informational rather than a loss.
		'no_repair_needed'                            => self::NATIVE_CONVERSION,
		'drop_empty_html_block'                       => self::NATIVE_CONVERSION,
		'informational_var_density'                   => self::NATIVE_CONVERSION,
		'runtime_behavior_superseded_by_native_block' => self::NATIVE_CONVERSION,

		// A compiled site document lacks a safe identity or block markup: the
		// plan is not self-contained, so its content did not survive.
		'restore_compiled_document_identity'          => self::UNSUPPORTED_LOSS,

		// Source behavior deliberately preserved as a bounded runtime island.
		'preserve_runtime_island'                     => self::PRESERVED_RUNTIME_ISLAND,
		'runtime_canvas_target_preservation'          => self::PRESERVED_RUNTIME_ISLAND,
		'preserve_static_metadata'                    => self::PRESERVED_RUNTIME_ISLAND,

		// The importer failed to materialize something it is responsible for.
		'block_serialization_validity_repair'         => self::IMPORTER_MATERIALIZATION_BUG,
		'runtime_dom_target_preservation'             => self::IMPORTER_MATERIALIZATION_BUG,
		'runtime_script_materialization'              => self::IMPORTER_MATERIALIZATION_BUG,
		'materialize_static_asset'                    => self::IMPORTER_MATERIALIZATION_BUG,
		'materialize_commerce_products'               => self::IMPORTER_MATERIALIZATION_BUG,
		'materialize_commerce_runtime'                => self::IMPORTER_MATERIALIZATION_BUG,
		'materialize_form_provider'                   => self::IMPORTER_MATERIALIZATION_BUG,
		'richtext_invalid_content_risk'               => self::IMPORTER_MATERIALIZATION_BUG,

		// No native mapping exists yet, or source content did not survive.
		'add_generic_pattern_recognizer'              => self::UNSUPPORTED_LOSS,
		'svg_content_lost'                            => self::UNSUPPORTED_LOSS,

		// Converted, editable, but not a faithful native equivalent.
		'semantic_structure_parity_restoration'       => self::EDITABLE_APPROXIMATION,
		'typography_parity_restoration'               => self::EDITABLE_APPROXIMATION,
		'runtime_interactive_behavior_restoration'    => self::EDITABLE_APPROXIMATION,
		'restore_interactive_behavior'                => self::EDITABLE_APPROXIMATION,
		'review_generic_mapping'                      => self::EDITABLE_APPROXIMATION,
		'native_block_recognition'                    => self::EDITABLE_APPROXIMATION,
		'preserve_responsive_image_markup'            => self::EDITABLE_APPROXIMATION,
		'layout_direction_misrecognition'             => self::EDITABLE_APPROXIMATION,
		'cover_gate_rejection'                        => self::EDITABLE_APPROXIMATION,
		// An author selector projection binds no emitted element: the content
		// converted, but that styling does not apply.
		'restore_projected_selector_binding'          => self::EDITABLE_APPROXIMATION,
	);

	/**
	 * Contract repair buckets seen at runtime with no entry in the map above.
	 *
	 * Upstream is free to add remediation lanes. When it does, the finding still
	 * classifies (via the heuristic) but the lane is recorded here so drift is
	 * observable instead of silent. `tests/smoke-diagnostic-loss-classes.php`
	 * fails when the fixture corpus produces any unmapped lane.
	 *
	 * @var array<string,int>
	 */
	private static $unmapped_repair_buckets = array();

	/**
	 * Explicit `loss_class` tokens seen at runtime with no canonical mapping.
	 *
	 * @var array<string,int>
	 */
	private static $unmapped_loss_classes = array();

	/**
	 * Contract repair buckets encountered that this plugin does not map.
	 *
	 * @return array<string,int> Bucket name => occurrence count.
	 */
	public static function unmapped_repair_buckets(): array {
		return self::$unmapped_repair_buckets;
	}

	/**
	 * Reset recorded drift. Intended for test isolation.
	 */
	public static function reset_unmapped_repair_buckets(): void {
		self::$unmapped_repair_buckets = array();
	}

	/**
	 * Producer `loss_class` tokens this plugin does not recognize.
	 *
	 * @return array<string,int> Token => occurrence count.
	 */
	public static function unmapped_loss_classes(): array {
		return self::$unmapped_loss_classes;
	}

	/**
	 * Reset recorded vocabulary drift. Intended for test isolation.
	 */
	public static function reset_unmapped_loss_classes(): void {
		self::$unmapped_loss_classes = array();
	}

	/**
	 * Map a producer or consumer loss-class token onto the canonical vocabulary.
	 *
	 * Known aliases become the SSI constant. Unknown tokens return '' so
	 * callers can distinguish "not a class" from a real bucket.
	 *
	 * @param string $value Raw loss_class / diagnostic_class token.
	 * @return string Canonical class, or '' when unrecognized.
	 */
	public static function canonicalize( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( isset( self::CLASS_ALIASES[ $value ] ) ) {
			return self::CLASS_ALIASES[ $value ];
		}
		if ( in_array( $value, self::classes(), true ) || self::UNRECOGNIZED_LOSS_CLASS === $value ) {
			return $value;
		}

		return '';
	}

	/**
	 * Stamp canonical `loss_class` / `diagnostic_class` onto a diagnostic row.
	 *
	 * This is the ingest boundary: every downstream consumer (summary
	 * bucketing, repair buckets, quality gates) must see one vocabulary.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return array<string,mixed>
	 */
	public static function apply( array $diagnostic ): array {
		$class                          = self::classify( $diagnostic );
		$diagnostic['loss_class']       = $class;
		$diagnostic['diagnostic_class'] = $class;

		return $diagnostic;
	}

	/**
	 * Return the stable product-facing loss class for an existing diagnostic row.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string
	 */
	public static function classify( array $diagnostic ): string {
		return self::classify_with_provenance( $diagnostic )['class'];
	}

	/**
	 * Map a compiler artifact drop code onto the importer-owned diagnostic type.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string Importer-owned type, or '' when the row is not a file drop.
	 */
	public static function compiler_file_drop_type( array $diagnostic ): string {
		foreach ( array( 'code', 'diagnostic_code' ) as $key ) {
			if ( isset( $diagnostic[ $key ] ) && is_scalar( $diagnostic[ $key ] ) ) {
				$code = sanitize_key( (string) $diagnostic[ $key ] );
				if ( isset( self::COMPILER_FILE_DROP_TYPES[ $code ] ) ) {
					return self::COMPILER_FILE_DROP_TYPES[ $code ];
				}
			}
		}
		// The compiler dedupes per-file drop rows into one aggregate
		// `artifact_inputs_rejected` row whose context counts them by code.
		$dropped = self::rejected_drop_counts( $diagnostic );
		if ( array() !== $dropped ) {
			return isset( $dropped['file_limit_exceeded'] ) ? self::OMITTED_ARTIFACT_FILES_TYPE : self::OMITTED_ARTIFACT_FILE_TYPE;
		}

		return '';
	}

	/**
	 * Count artifact files a set of compiler diagnostics reports as omitted.
	 *
	 * @param array<int,mixed> $diagnostics Raw or normalized diagnostic rows.
	 * @return int
	 */
	public static function omitted_artifact_file_count( array $diagnostics ): int {
		$count = 0;
		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$dropped = self::rejected_drop_counts( $diagnostic );
			if ( array() !== $dropped ) {
				$count += array_sum( $dropped );
			} elseif ( '' !== self::compiler_file_drop_type( $diagnostic ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Drop counts by code from an aggregate `artifact_inputs_rejected` row.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return array<string,int>
	 */
	private static function rejected_drop_counts( array $diagnostic ): array {
		$code = (string) ( $diagnostic['original_code'] ?? $diagnostic['code'] ?? $diagnostic['diagnostic_code'] ?? '' );
		if ( 'artifact_inputs_rejected' !== $code || ! is_array( $diagnostic['context']['rejected_by_code'] ?? null ) ) {
			return array();
		}

		return array_filter(
			array_map( 'intval', array_intersect_key( $diagnostic['context']['rejected_by_code'], self::COMPILER_FILE_DROP_TYPES ) ),
			static fn( int $count ): bool => $count > 0
		);
	}

	/**
	 * Rewrite a compiler file-drop row under an importer-owned identity.
	 *
	 * Returns the row unchanged when it is not a file drop. Left as-is, these
	 * warnings classify as acceptable conversion even though the omitted files
	 * are gone from the import. The rewrite keeps the producer code as
	 * `original_code` / `reason_code` and stamps it as an accepted, reported
	 * {@see OMITTED_UNIT} loss: the rest of the site imports, and the dropped
	 * files are counted.
	 *
	 * @param array<string,mixed> $diagnostic Raw diagnostic row.
	 * @return array<string,mixed>
	 */
	public static function reown_compiler_file_drop( array $diagnostic ): array {
		$type = self::compiler_file_drop_type( $diagnostic );
		if ( '' === $type ) {
			return $diagnostic;
		}

		$original_code                        = sanitize_key( (string) ( $diagnostic['code'] ?? $diagnostic['diagnostic_code'] ?? '' ) );
		$diagnostic['original_code']          = $diagnostic['original_code'] ?? $original_code;
		$diagnostic['code']                   = $type;
		$diagnostic['diagnostic_code']        = $type;
		$diagnostic['kind']                   = $type;
		$diagnostic['type']                   = $type;
		$diagnostic['reason_code']            = $original_code;
		$diagnostic['materialization_status'] = 'not_materialized';

		return self::reown_reported_loss( $diagnostic );
	}

	/**
	 * Pages Blocks Engine omitted from a compiled site plan.
	 *
	 * Blocks Engine drops a non-entrypoint page whose conversion hits a
	 * representability limit and names it once, as a `page_compile_omitted`
	 * row in the plan diagnostics. The plan no longer contains that page.
	 *
	 * @param array<int,mixed> $diagnostics Plan diagnostic rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function omitted_pages( array $diagnostics ): array {
		return array_values(
			array_filter(
				$diagnostics,
				static fn( $diagnostic ): bool => is_array( $diagnostic ) && self::PAGE_COMPILE_OMITTED === ( $diagnostic['code'] ?? null )
			)
		);
	}

	/**
	 * Distinct source paths of pages omitted from a compiled site plan.
	 *
	 * An omitted page is still a source document: it existed in the artifact
	 * and is absent from the import. Paths the plan still compiled are
	 * excluded so a page is never counted twice.
	 *
	 * @param array<int,mixed>  $diagnostics    Plan diagnostic rows.
	 * @param array<int,string> $compiled_paths Source paths present in the plan.
	 * @return array<int,string>
	 */
	public static function omitted_page_paths( array $diagnostics, array $compiled_paths = array() ): array {
		$paths = array();
		foreach ( self::omitted_pages( $diagnostics ) as $diagnostic ) {
			$path = (string) ( $diagnostic['source_path'] ?? $diagnostic['location'] ?? '' );
			if ( '' !== $path && ! in_array( $path, $compiled_paths, true ) ) {
				$paths[ $path ] = true;
			}
		}

		return array_keys( $paths );
	}

	/**
	 * Count distinct affected source pages and findings not attributable to a page.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics      Full report findings.
	 * @param array<string,mixed>           $source_documents Report source document inventory.
	 * @return array{affected_page_count:int,unattributed_loss_count:int}
	 */
	public static function page_impact_counts( array $diagnostics, array $source_documents ): array {
		$documents    = $source_documents['blocks_engine_documents'] ?? null;
		$omitted      = $source_documents['omitted_documents'] ?? array();
		$page_paths   = array_fill_keys( array_merge( array_column( is_array( $documents ) ? $documents : array(), 'source_path' ), is_array( $omitted ) ? $omitted : array() ), true );
		$affected     = array();
		$unattributed = 0;
		foreach ( $diagnostics as $diagnostic ) {
			if ( false === ( self::reported_loss( $diagnostic )['affects_page'] ?? true ) ) {
				continue;
			}

			$loss_class = $diagnostic['loss_class'] ?? self::classify( $diagnostic );
			if ( in_array( self::finding_acceptability( $loss_class, $diagnostic ), array( self::ACCEPTABLE_CONVERSION, self::ACCEPTABLE_PRESERVATION ), true ) ) {
				continue;
			}

			$path = $diagnostic['location'] ?? Static_Site_Importer_Diagnostic_Normalizer::with_canonical_finding_fields( $diagnostic )['location'];
			// Without a document inventory, use only explicit page evidence.
			$is_page_finding = 'page' === ( $diagnostic['unit'] ?? '' ) || self::PAGE_COMPILE_OMITTED === $loss_class;
			if ( is_string( $path ) && '' !== $path && ( isset( $page_paths[ $path ] ) || ( ! is_array( $documents ) && $is_page_finding ) ) ) {
				$affected[ $path ] = true;
			} else {
				++$unattributed;
			}
		}

		return array(
			'affected_page_count'     => count( $affected ),
			'unattributed_loss_count' => $unattributed,
		);
	}

	/**
	 * The reported-loss registry entry for a degrade code.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return array{loss_class:string,unit:string,owning_layer:string,affects_page?:bool}|array{}
	 */
	public static function reported_loss( array $diagnostic ): array {
		// Some report sections carry the producer code as `type`.
		foreach ( array( 'code', 'diagnostic_code', 'type' ) as $key ) {
			if ( isset( $diagnostic[ $key ] ) && is_string( $diagnostic[ $key ] ) && isset( self::REPORTED_LOSS_CODES[ $diagnostic[ $key ] ] ) ) {
				return self::REPORTED_LOSS_CODES[ $diagnostic[ $key ] ];
			}
		}

		return array();
	}

	/**
	 * Degrade codes classified as accepted, reported losses.
	 *
	 * @return array<string,array{loss_class:string,unit:string,owning_layer:string,affects_page?:bool}>
	 */
	public static function reported_loss_codes(): array {
		return self::REPORTED_LOSS_CODES;
	}

	/**
	 * Stamp a degrade-code row as an accepted, reported loss finding.
	 *
	 * The producer's own `unit` and `owning_layer` win; the registry fills
	 * them when absent. Returns the row unchanged when it is not a degrade code.
	 *
	 * @param array<string,mixed> $diagnostic Raw diagnostic row.
	 * @return array<string,mixed>
	 */
	public static function reown_reported_loss( array $diagnostic ): array {
		$loss = self::reported_loss( $diagnostic );
		if ( array() === $loss ) {
			return $diagnostic;
		}

		foreach ( array( 'unit', 'owning_layer' ) as $field ) {
			if ( ! isset( $diagnostic[ $field ] ) || ! is_string( $diagnostic[ $field ] ) || '' === $diagnostic[ $field ] ) {
				$diagnostic[ $field ] = $loss[ $field ];
			}
		}
		$diagnostic['loss_class']       = $loss['loss_class'];
		$diagnostic['diagnostic_class'] = $loss['loss_class'];
		$diagnostic['acceptability']    = self::acceptability( $loss['loss_class'] );

		return $diagnostic;
	}

	/**
	 * Classify a diagnostic and report which path produced the answer.
	 *
	 * Provenance is what makes the remaining heuristic auditable: a producer
	 * finding that reports `heuristic` is a finding the contract failed to cover.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return array{class:string,source:string,repair_bucket:string}
	 */
	public static function classify_with_provenance( array $diagnostic ): array {
		// A degrade code is identified by its code on every consumer path,
		// stamped or not, like the compiler file drops.
		$reported = self::reported_loss( $diagnostic );
		if ( array() !== $reported ) {
			return array(
				'class'         => $reported['loss_class'],
				'source'        => self::SOURCE_CODE,
				'repair_bucket' => '',
			);
		}
		$explicit  = self::scalar( $diagnostic, array( 'loss_class', 'diagnostic_class' ) );
		$canonical = self::canonicalize( $explicit );
		if ( '' !== $canonical ) {
			return array(
				'class'         => $canonical,
				'source'        => self::SOURCE_EXPLICIT,
				'repair_bucket' => '',
			);
		}

		if ( '' !== $explicit ) {
			self::$unmapped_loss_classes[ $explicit ] = ( self::$unmapped_loss_classes[ $explicit ] ?? 0 ) + 1;

			return array(
				'class'         => self::UNRECOGNIZED_LOSS_CLASS,
				'source'        => self::SOURCE_UNRECOGNIZED,
				'repair_bucket' => '',
			);
		}

		$contract_bucket = self::contract_repair_bucket( $diagnostic );
		if ( '' !== $contract_bucket && isset( self::REPAIR_BUCKET_CLASSES[ $contract_bucket ] ) ) {
			return array(
				'class'         => self::REPAIR_BUCKET_CLASSES[ $contract_bucket ],
				'source'        => self::SOURCE_CONTRACT,
				'repair_bucket' => $contract_bucket,
			);
		}

		if ( '' !== $contract_bucket ) {
			self::$unmapped_repair_buckets[ $contract_bucket ] = ( self::$unmapped_repair_buckets[ $contract_bucket ] ?? 0 ) + 1;
		}

		return array(
			'class'         => self::classify_by_heuristic( $diagnostic ),
			'source'        => self::SOURCE_HEURISTIC,
			'repair_bucket' => $contract_bucket,
		);
	}

	/**
	 * Resolve the upstream contract's remediation lane for a diagnostic row.
	 *
	 * Returns '' when the transformer contract is unavailable (the vendored
	 * package is an optional autoload in this plugin) or when the row is not a
	 * producer finding — i.e. it carries no `code` / `diagnostic_code` identifier.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string
	 */
	private static function contract_repair_bucket( array $diagnostic ): string {
		if ( ! class_exists( ConversionFindingContract::class ) ) {
			return '';
		}

		if ( ! ConversionFindingContract::isFinding( $diagnostic ) ) {
			return '';
		}

		$classification = ConversionFindingContract::classify( $diagnostic );

		return $classification['repair_bucket'] ?? '';
	}

	/**
	 * Legacy string-matching classification.
	 *
	 * Retained for importer-side diagnostics, which are raised by this plugin and
	 * never pass through the transformer's finding contract. Producer findings
	 * should not reach this method; when they do it means the contract map above
	 * is missing a lane.
	 *
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string
	 */
	private static function classify_by_heuristic( array $diagnostic ): string {
		$type       = sanitize_key( self::scalar( $diagnostic, array( 'type', 'kind', 'code' ) ) );
		$category   = sanitize_key( self::scalar( $diagnostic, array( 'category' ) ) );
		$repair     = sanitize_key( self::scalar( $diagnostic, array( 'suggested_repair_class', 'repair_bucket', 'group_key' ) ) );
		$reason     = sanitize_key( self::scalar( $diagnostic, array( 'reason_code', 'reason', 'error_code' ) ) );
		$stage      = sanitize_key( self::scalar( $diagnostic, array( 'stage' ) ) );
		$block_name = self::scalar( $diagnostic, array( 'block_name', 'observed_block_name' ) );
		$element    = self::scalar( $diagnostic, array( 'element', 'tag_name', 'tag' ) );
		$selector   = self::scalar( $diagnostic, array( 'selector', 'target_selector', 'runtime_target_selector' ) );
		$haystack   = strtolower( implode( ' ', array( $type, $category, $repair, $reason, $stage, $block_name, $element, $selector ) ) );

		if (
			self::contains_any(
				$haystack,
				array( 'runtime_dependency_vendor_telemetry_script', 'interaction_candidate', 'runtime_island', 'preserved_runtime' )
			)
			|| self::is_preserved_runtime_element( $element, $selector )
		) {
			return self::PRESERVED_RUNTIME_ISLAND;
		}

		if (
			self::contains_any(
				$haystack,
				array(
					'local_asset_not_materialized',
					'materialization_failure',
					'sprite_reference_failure',
					'invalid_block',
					'block_validation',
					'missing_dom_target',
					'runtime_dependency_target',
					'runtime_dependency_parity_issue',
					'commerce_dependency_failure',
					'visual_parity',
					'deadline_exhausted',
				)
			)
		) {
			return self::IMPORTER_MATERIALIZATION_BUG;
		}

		if (
			self::contains_any(
				$haystack,
				array(
					'content_loss',
					'empty_conversion',
					'unsupported_source_document',
					'unsafe_inline_svg',
					'unsupported_element_reference',
					'dropped_image',
					'missing_asset',
				)
			)
		) {
			return self::UNSUPPORTED_LOSS;
		}

		if (
			self::contains_any(
				$haystack,
				array(
					'unsupported_html_fallback',
					'core_html',
					'freeform',
					'fallback_block',
					'presentation',
					'style_loss',
					'semantic_parity',
					'navigation_',
					'landmark_',
					'preservedasaboundedruntimeisland',
				)
			)
		) {
			return self::EDITABLE_APPROXIMATION;
		}

		return self::NATIVE_CONVERSION;
	}

	/**
	 * Count diagnostics by loss class, including zeroes for every stable class.
	 *
	 * Unrecognized producer tokens appear as an extra key rather than being
	 * folded into {@see IMPORTER_MATERIALIZATION_BUG}.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Diagnostics.
	 * @return array<string,int>
	 */
	public static function counts( array $diagnostics ): array {
		$counts = array_fill_keys( self::classes(), 0 );
		foreach ( $diagnostics as $diagnostic ) {
			$class            = self::classify( $diagnostic );
			$counts[ $class ] = ( $counts[ $class ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Count loss rows by loss class, including zeroes for every loss class.
	 *
	 * A loss is any row whose class is not an acceptable conversion or
	 * preservation: accepted, reported losses and imported-output defects.
	 *
	 * @param array<int,array<string,mixed>> $diagnostics Diagnostics.
	 * @return array<string,int>
	 */
	public static function loss_counts( array $diagnostics ): array {
		return array_filter(
			self::counts( $diagnostics ),
			static fn( string $loss_class ): bool => self::is_loss( $loss_class ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Whether a loss class records a loss rather than a conversion.
	 *
	 * @param string $loss_class Canonical loss class.
	 * @return bool
	 */
	public static function is_loss( string $loss_class ): bool {
		return ! in_array( self::acceptability( $loss_class ), array( self::ACCEPTABLE_CONVERSION, self::ACCEPTABLE_PRESERVATION ), true );
	}

	/**
	 * Acceptability of a loss class.
	 *
	 * @param string $loss_class Canonical loss class.
	 * @return string
	 */
	public static function acceptability( string $loss_class ): string {
		if ( self::PRESERVED_RUNTIME_ISLAND === $loss_class ) {
			return self::ACCEPTABLE_PRESERVATION;
		}
		if ( in_array( $loss_class, array( self::NATIVE_CONVERSION, self::EDITABLE_APPROXIMATION ), true ) ) {
			return self::ACCEPTABLE_CONVERSION;
		}
		if ( in_array( $loss_class, array( self::PAGE_COMPILE_OMITTED, self::DEGRADED_UNIT, self::OMITTED_UNIT ), true ) ) {
			return self::ACCEPTED_REPORTED_LOSS;
		}

		return self::UNACCEPTABLE_IMPORTED_OUTPUT_DEFECT;
	}

	/**
	 * Acceptability of one finding, agreeing with the quality gate's verdict.
	 *
	 * A fallback the gate counts as unsupported is not acceptable, whatever its
	 * loss class; one the gate admits as a preserved runtime island is.
	 *
	 * @param string              $loss_class Loss class of the finding.
	 * @param array<string,mixed> $diagnostic Diagnostic row.
	 * @return string
	 */
	public static function finding_acceptability( string $loss_class, array $diagnostic ): string {
		$acceptability = self::acceptability( $loss_class );
		$admission     = is_array( $diagnostic['fallback_resolution'] ?? null ) ? ( $diagnostic['fallback_resolution']['gate_admission'] ?? '' ) : '';
		if ( 'unsupported' === $admission && in_array( $acceptability, array( self::ACCEPTABLE_CONVERSION, self::ACCEPTABLE_PRESERVATION ), true ) ) {
			return self::UNACCEPTABLE_IMPORTED_OUTPUT_DEFECT;
		}
		if ( 'accepted_preserved_runtime_island' === $admission ) {
			return self::ACCEPTABLE_PRESERVATION;
		}

		return $acceptability;
	}

	/**
	 * Stable class names.
	 *
	 * @return array<int,string>
	 */
	public static function classes(): array {
		return array(
			self::NATIVE_CONVERSION,
			self::EDITABLE_APPROXIMATION,
			self::PRESERVED_RUNTIME_ISLAND,
			self::PAGE_COMPILE_OMITTED,
			self::DEGRADED_UNIT,
			self::OMITTED_UNIT,
			self::UNSUPPORTED_LOSS,
			self::IMPORTER_MATERIALIZATION_BUG,
		);
	}

	/**
	 * Return the first non-empty scalar value.
	 *
	 * @param array<string,mixed> $row    Source row.
	 * @param array<int,string>   $fields Candidate fields.
	 * @return string
	 */
	private static function scalar( array $row, array $fields ): string {
		foreach ( $fields as $field ) {
			if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) && '' !== trim( (string) $row[ $field ] ) ) {
				return (string) $row[ $field ];
			}
		}

		return '';
	}

	/**
	 * Determine whether a string contains any candidate fragment.
	 *
	 * @param string            $value   Value to inspect.
	 * @param array<int,string> $needles Candidate fragments.
	 * @return bool
	 */
	private static function contains_any( string $value, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( str_contains( $value, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether a fallback row preserves a runtime-only element.
	 *
	 * @param string $element  Element or tag field.
	 * @param string $selector Selector field.
	 * @return bool
	 */
	private static function is_preserved_runtime_element( string $element, string $selector ): bool {
		$element = strtolower( trim( $element ) );
		if ( in_array( $element, array( 'canvas', 'script' ), true ) ) {
			return true;
		}

		return 1 === preg_match( '/^(?:canvas|script)(?:$|[\s.#:[>+~])/', strtolower( trim( $selector ) ) );
	}
}
