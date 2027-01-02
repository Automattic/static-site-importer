<?php
/**
 * Jetpack contact-form materialization for preserved form runtime islands.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-fallback-contract.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation-overlay.php';
}
require_once __DIR__ . '/class-static-site-importer-provider-form-runtime.php';
if ( ! class_exists( 'Static_Site_Importer_Jetpack_Forms_Runtime' ) ) {
	require_once __DIR__ . '/class-static-site-importer-jetpack-forms-runtime.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Textarea_Rows' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-textarea-rows.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Field_Markup' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-field-markup.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation.php';
}
require_once __DIR__ . '/class-static-site-importer-jetpack-form-presentation.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-form-descriptor.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-submission.php';
if ( ! class_exists( 'Static_Site_Importer_Form_Mapping_Plan' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-mapping-plan.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Plan_State' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-plan-state.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Readable_Substitution' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-readable-substitution.php';
}
require_once __DIR__ . '/class-static-site-importer-form-step-projection.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-donations.php';

/**
 * Turns preserved <form> fallback metadata into working Jetpack Form blocks.
 *
 * The registry owns the manifest
 * contract; this provider seeder only consumes the normalized shape after the
 * adapter validator has succeeded and emits real form-provider block markup so a
 * detected form gains submission handling, email notifications, and spam control
 * instead of staying a dead html_form_fallback runtime island.
 */
class Static_Site_Importer_Form_Seeder {
	/** Form materialization emits provider block data only; no persistent provider entity exists to undo. */
	public static function rollback( array $report ): array {
		unset( $report );
		return array(
			'status' => 'rolled_back',
			'reason' => 'no_persistent_entity',
		); }

	/** Return the provider block emitted for one mapped form binding. */
	public static function binding_block_markup( array $entity, array $result ): string {
		unset( $entity );
		return ! empty( $result['runtime_mapped'] ) && is_string( $result['block_markup'] ?? null ) ? $result['block_markup'] : '';
	}

	/** Return adapter-owned Jetpack block data for classic server rendering. */
	public static function binding_classic_render( array $entity, array $result ): array {
		unset( $entity );
		return ! empty( $result['runtime_mapped'] ) && is_string( $result['block_markup'] ?? null ) && '' !== trim( $result['block_markup'] ) ? array(
			'kind'    => 'blocks',
			'content' => $result['block_markup'],
		) : array();
	}

	/**
	 * Provider id this seeder materializes for.
	 */
	public const PROVIDER_ID = 'jetpack';

	private const ENVIRONMENT_CAPABILITIES = array( Static_Site_Importer_Jetpack_Forms_Runtime::class, 'environment_capabilities' );

	/**
	 * Return the Jetpack contact-form adapter definition.
	 *
	 * @return array<string,mixed>
	 */
	public static function adapter(): array {
		return array(
			'id'                       => 'jetpack_contact_form',
			'entity_type'              => 'form',
			'entity_collection'        => 'forms',
			'rejected_rows_degrade'    => true,
			'capability'               => 'form',
			'provider'                 => 'jetpack',
			'runtime_features'         => array( 'forms' ),
			'runtime'                  => array(
				'class'     => Static_Site_Importer_Jetpack_Forms_Runtime::class,
				'phase'     => 'before_layout',
				'companion' => array(
					'feature' => 'forms',
					'order'   => 10,
					'files'   => array(
						'includes/provider-form-runtime-v1.php' => array(
							'source'    => __DIR__ . '/class-static-site-importer-provider-form-runtime.php',
							'classes'   => array( Static_Site_Importer_Provider_Form_Runtime_V1::class => '_Provider_Form_Runtime_V1' ),
							'register'  => '_Provider_Form_Runtime_V1',
							'constants' => array(
								Static_Site_Importer_Form_Fallback_Contract::class . '::SCOPE_PATTERN',
								Static_Site_Importer_Form_Fallback_Contract::class . '::NODE_PATTERN',
								Static_Site_Importer_Form_Fallback_Contract::class . '::CONTROL_FRAME_CLASS',
							),
						),
					),
				),
			),
			'label'                    => 'Jetpack contact form',
			'report_key'               => 'form_seeding',
			'waiver_arg'               => 'allow_missing_jetpack',
			'validator'                => array( 'Static_Site_Importer_Form_Manifest_Validator', 'validate_forms_manifest' ),
			'materializer'             => array( self::class, 'seed' ),
			'rollback_callback'        => array( self::class, 'rollback' ),
			'binding_callback'         => array( self::class, 'binding_block_markup' ),
			'classic_binding_callback' => array( self::class, 'binding_classic_render' ),
			'scope_allocator'          => array( self::class, 'scope_allocator' ),
			'environment_capabilities' => self::ENVIRONMENT_CAPABILITIES,
			'report_callback'          => array( self::class, 'new_report' ),
			'submission_evidence'      => array(
				'can_accept_callback' => array( Static_Site_Importer_Jetpack_Submission::class, 'jetpack_can_accept' ),
				'submit'              => array( Static_Site_Importer_Jetpack_Submission::class, 'submit_jetpack' ),
				'version'             => array( Static_Site_Importer_Jetpack_Submission::class, 'version' ),
				'cleanup'             => array( Static_Site_Importer_Jetpack_Submission::class, 'cleanup_feedback' ),
			),
			'dependencies'             => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'jetpack',
					'plugin_file'           => 'jetpack/jetpack.php',
					'availability_callback' => array( Static_Site_Importer_Jetpack_Forms_Runtime::class, 'jetpack_forms_available' ),
					'preparation_callback'  => array( Static_Site_Importer_Jetpack_Forms_Runtime::class, 'prepare_jetpack_forms_runtime' ),
					'provider_readiness'    => array(
						'required_block_types' => Static_Site_Importer_Jetpack_Forms_Runtime::required_block_types(),
						'required_classes'     => Static_Site_Importer_Jetpack_Forms_Runtime::required_runtime_apis(),
					),
					'missing_apis'          => array(
						'Automattic\\Jetpack\\Forms\\ContactForm\\Contact_Form',
						'jetpack/contact-form',
						'jetpack/field-text',
						'jetpack/field-number',
						'jetpack/field-email',
						'jetpack/field-url',
						'jetpack/field-date',
						'jetpack/field-textarea',
						'jetpack/field-select',
						'jetpack/field-checkbox',
						'jetpack/field-radio',
						'jetpack/label',
						'jetpack/input',
						'jetpack/options',
						'jetpack/option',
						Static_Site_Importer_Jetpack_Donations::BLOCK_NAME,
					),
				),
			),
		);
	}

	/**
	 * Materialize Jetpack contact forms from a validated forms manifest.
	 *
	 * @param array<string, mixed> $manifest Validated forms manifest.
	 * @param array<string, mixed> $args     Internal materialization options.
	 * @return array<string, mixed>
	 */
	public static function seed( array $manifest, array $args = array() ): array {
		$forms  = self::manifest_forms( $manifest );
		$report = self::new_report( 'not_run' );

		if ( empty( $forms ) ) {
			$report['status'] = 'skipped';
			$report['reason'] = 'empty_validated_manifest';
			return $report;
		}

		$availability                   = Static_Site_Importer_Jetpack_Forms_Runtime::jetpack_forms_availability_details();
		$available                      = ! empty( $availability['available'] );
		$report['provider']             = self::PROVIDER_ID;
		$report['available']            = $available;
		$report['availability_details'] = $availability;
		$report['status']               = $available ? 'completed' : 'failed';
		if ( ! $available ) {
			$report['code']   = 'static_site_importer_form_provider_unavailable';
			$report['reason'] = 'provider_unavailable';
		}

		$allocate_scope = $args['allocate_form_scope'] ?? self::scope_allocator();
		$palette        = is_array( $args['theme_palette'] ?? null ) ? $args['theme_palette'] : array();
		foreach ( $forms as $form ) {
			$row               = $available ? self::seed_form( $form, true, $allocate_scope, $palette ) : self::unavailable_form_row( $form );
			$fallback_identity = $form['fallback_identity'] ?? '';
			if ( is_string( $fallback_identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $fallback_identity ) ) {
				$row['fallback_identity'] = $fallback_identity;
			}
			$report['forms'][] = $row;

			$status = $row['status'] ?? 'error';
			if ( isset( $report['counts'][ $status ] ) ) {
				++$report['counts'][ $status ];
			} else {
				++$report['counts']['error'];
			}
		}

		return $report;
	}

	/**
	 * Report a form that cannot be materialized until its configured provider is active.
	 *
	 * @param array<string, mixed> $form Validated form row.
	 * @return array<string, mixed>
	 */
	private static function unavailable_form_row( array $form ): array {
		return array(
			'selector'          => isset( $form['selector'] ) && is_scalar( $form['selector'] ) ? (string) $form['selector'] : '',
			'source_path'       => isset( $form['source_path'] ) && is_scalar( $form['source_path'] ) ? (string) $form['source_path'] : '',
			'provider'          => self::PROVIDER_ID,
			'block_name'        => 'jetpack/contact-form',
			'status'            => 'skipped',
			'reason'            => 'provider_unavailable',
			'runtime_mapped'    => false,
			'runtime_readiness' => array(
				'status'                   => 'missing_capability',
				'reason_code'              => 'provider_unavailable',
				'required_block_types'     => Static_Site_Importer_Jetpack_Forms_Runtime::required_block_types(),
				'unregistered_block_types' => array_keys( array_filter( (array) ( Static_Site_Importer_Jetpack_Forms_Runtime::jetpack_forms_availability_details()['required_blocks'] ?? array() ), static fn ( bool $registered ): bool => ! $registered ) ),
			),
			'complete'          => false,
		);
	}

	/**
	 * Build an initial report shape.
	 *
	 * @param string $status Report status.
	 * @return array<string, mixed>
	 */
	public static function new_report( string $status = 'skipped' ): array {
		return array(
			'status'               => $status,
			'reason'               => '',
			'provider'             => self::PROVIDER_ID,
			'available'            => Static_Site_Importer_Jetpack_Forms_Runtime::jetpack_forms_available(),
			'availability_details' => Static_Site_Importer_Jetpack_Forms_Runtime::jetpack_forms_availability_details(),
			'counts'               => array(
				'mapped'  => 0,
				'skipped' => 0,
				'error'   => 0,
			),
			'forms'                => array(),
		);
	}

	/**
	 * Extract the validator-owned forms list from a manifest.
	 *
	 * @param array<string, mixed> $manifest Validated forms manifest.
	 * @return array<int, array<string, mixed>>
	 */
	private static function manifest_forms( array $manifest ): array {
		$forms = isset( $manifest['forms'] ) && is_array( $manifest['forms'] ) ? $manifest['forms'] : $manifest;

		return array_values(
			array_filter(
				$forms,
				static fn ( $form ): bool => is_array( $form ) && 'form' === Static_Site_Importer_Form_Fallback_Contract::route( $form )
			)
		);
	}

	/**
	 * Map one source form into Jetpack contact-form block markup.
	 *
	 * @param array<string, mixed> $form           Validated form row.
	 * @param bool                 $available      Whether the Jetpack runtime is active.
	 * @param Closure              $allocate_scope Import-scoped presentation class allocator.
	 * @param array<int, mixed>    $palette        Planned theme palette (`settings.color.palette`).
	 * @return array<string, mixed>
	 */
	private static function seed_form( array $form, bool $available, Closure $allocate_scope, array $palette = array() ): array {
		if ( 'donation' === Static_Site_Importer_Form_Fallback_Contract::intent( $form ) ) {
			return Static_Site_Importer_Jetpack_Donations::seed_form( $form, $available );
		}
		$report = self::plan_form( $form, $available, $palette )->to_report();
		if ( empty( $report['runtime_mapped'] ) || ! is_string( $report['block_markup'] ?? null ) ) {
			return $report;
		}
		$identity = self::presentation_identity( $report, Static_Site_Importer_Form_Presentation::layout_scope( $form ) );
		$authored = $form['form']['id'] ?? '';
		$slug     = is_string( $authored ) ? (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $authored ) ) : '';
		$slug     = ltrim( $slug, '-0123456789' );
		// Every overlay selector repeats this name, so a long source ID would use up
		// the CSS budget. Keep whole words where they fit; the allocator adds a number.
		$slug = rtrim( preg_match( '/^.{1,20}(?=-|$)/', $slug, $words ) ? $words[0] : substr( $slug, 0, 20 ), '-' );

		$form['layout_scope'] = $allocate_scope( $identity, '' === $slug ? 'contact' : $slug );
		return self::plan_form( $form, $available, $palette )->to_report();
	}

	/** Allocate readable, collision-free scopes across all form declarations in one import. */
	public static function scope_allocator(): Closure {
		$scopes = array();
		$counts = array();
		return static function ( string $identity, string $slug ) use ( &$scopes, &$counts ): string {
			if ( ! isset( $scopes[ $identity ] ) ) {
				$counts[ $slug ]     = ( $counts[ $slug ] ?? 0 ) + 1;
				$scopes[ $identity ] = 'ssi-form-' . $slug . '--' . $counts[ $slug ];
			}
			return $scopes[ $identity ];
		};
	}

	/**
	 * Fingerprint a form's generated CSS for deduplication, never for a CSS class.
	 *
	 * The scope only selects these rules, so forms with equal rules can share it
	 * whatever else their markup holds: other wording, or the classes the engine
	 * gives a control for its place in the page.
	 */
	private static function presentation_identity( array $report, string $scope ): string {
		$overlay = $report['provider_layout_overlay_css'] ?? null;
		$overlay = is_array( $overlay ) ? $overlay : array();
		// Digests and labels are derived from the scoped rules; leave them out.
		foreach ( array_keys( $overlay ) as $key ) {
			if ( preg_match( '/(?:sha256|_hash)$/', (string) $key ) ) {
				unset( $overlay[ $key ] );
			}
		}
		$output = str_replace( $scope, 'ssi-form', (string) json_encode( $overlay, JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic standalone contract.
		$output = (string) preg_replace( '#/\*.*?\*/#s', '', $output );

		return hash( 'sha256', $output );
	}

	/** Prepare readable fields, presentation destinations and the support decision. */
	private static function plan_form( array $form, bool $available, array $palette = array() ): Static_Site_Importer_Form_Mapping_Plan {
		$form = Static_Site_Importer_Form_Field_Markup::with_hidden_controls( $form );
		if ( ! Static_Site_Importer_Form_Readable_Substitution::supports( $form ) ) {
			return self::skipped_plan( $form, (string) ( $form['selector'] ?? '' ), (string) ( $form['source_path'] ?? '' ), 'incomplete_readable_form_tree' );
		}
		$state          = self::normalized_plan_state( $form );
		$state->palette = $palette;
		self::group_controls( $state );
		foreach ( $state->controls as $control_index => $control ) {
			if ( is_array( $control ) ) {
				if ( Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $control_index ) ) {
					// The field-box shell carries the wrapping label's classes. The
					// producer's line marker addresses the caption the provider prints.
					preg_match( '/(?<!\S)blocks-engine-form-label-strut-[a-f0-9]{12}(?!\S)/', (string) ( $control['label_class'] ?? '' ), $line_marker );
					$control['label_class'] = $line_marker[0] ?? '';
				}
				// A block marker creates a text boundary in the source. The
				// provider nests the marker inline, so carry that boundary as
				// space. The marker sits inside the label, so the label's own
				// display wraps both and creates no boundary between them.
				foreach ( $state->form['presentation_graph']['controls'] ?? array() as $presentation ) {
					$presentation_index = $presentation['index'] ?? null;
					if ( $presentation_index !== $control_index || empty( $control['required_text'] ) ) {
						continue;
					}
					if ( in_array( $presentation['required_marker']['styles']['display'] ?? '', array( 'block', 'flex', 'grid', 'table' ), true ) ) {
						$control['label'] = rtrim( (string) ( $control['label'] ?? '' ) ) . ' ';
					}
				}
				self::map_control( $state, $control_index, $control );
			}
		}

		Static_Site_Importer_Form_Step_Projection::prepare( $state, $available );

		return self::readable_plan( $state, $available );
	}

	/** Keep native topology and compile only the existing field-presentation surfaces. */
	private static function readable_plan( Static_Site_Importer_Form_Plan_State $state, bool $available ): Static_Site_Importer_Form_Mapping_Plan {
		// The source form's own box stays a native group: Jetpack lays its form
		// body out as a wrapping flex row and gives a group child the full row,
		// so the group keeps the source form's layout around its children.
		// The source form's classes live on that group, so the provider block
		// carries only the layout scope.
		$root      = self::form_root_as_group( Static_Site_Importer_Form_Readable_Substitution::substitute( $state->form['readable_blocks'][0], $state ) );
		$root      = Static_Site_Importer_Form_Step_Projection::project( $root, $state );
		$is_steps  = array() !== $state->step_form_attributes;
		$slot      = $is_steps ? null : Static_Site_Importer_Form_Readable_Substitution::control_slot( $state->form );
		$slot_hook = '';
		if ( null !== $slot && 1 === count( $root['innerBlocks'] ) ) {
			$slot_hook = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, $slot['id'] );
			$root      = Static_Site_Importer_Form_Readable_Substitution::with_control_slot_hook( $root, $slot_hook );
		}
		$kept_slots = $is_steps ? array() : Static_Site_Importer_Form_Readable_Substitution::kept_form_slots( $state->form, $root );
		if ( array() !== $kept_slots ) {
			// The page keeps the form's own box and the provider replaces what the
			// box holds, so storing the box here would store it twice.
			$root = $root['innerBlocks'][0];
		} elseif ( '' === $slot_hook ) {
			$root = self::without_id_only_root( $root, $state->form['layout_graph'] ?? null );
		}
		$choice_labels = array();
		$bare_labels   = array();
		foreach ( $state->field_blocks as $control_index => $field_block ) {
			$choice_label = 'jetpack/field-checkbox' === $field_block['name'] ? Static_Site_Importer_Form_Presentation_Descriptor::source_choice_label( $state->form, $control_index ) : null;
			if ( 'label' === ( $choice_label['tag'] ?? null ) && Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $control_index ) ) {
				$choice_labels[ $control_index ] = true;
				if ( Static_Site_Importer_Form_Readable_Substitution::is_bare_choice_label( $state->form, $control_index, $choice_label ) ) {
					$bare_labels[ $control_index ] = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'field-' . $control_index );
				}
			}
		}
		list( $root, $bare_labels ) = Static_Site_Importer_Form_Readable_Substitution::without_bare_choice_labels( $root, $bare_labels );
		$form_attrs                 = Static_Site_Importer_Form_Field_Markup::contact_form_attributes( $state->form, $state->scope );
		$form_attrs                 = array_merge( $form_attrs, $state->step_form_attributes );
		$form_attrs['className']    = $state->scope;
		// Jetpack otherwise constructs a legacy Submit button for a buttonless form.
		// A step form always submits from the provider's own navigation.
		$has_submit = $is_steps;
		foreach ( $state->field_blocks as $field ) {
			$has_submit = $has_submit || ( 'core/button' === $field['name'] && 'submit' === ( $field['attrs']['type'] ?? '' ) );
		}
		if ( ! $has_submit ) {
			$form_attrs['className'] .= ' ssi-source-no-submit';
			// The HTML hook runs before block wrapper classes are applied.
			$root['attrs']['className'] = trim( (string) ( $root['attrs']['className'] ?? '' ) . ' ssi-source-no-submit' );
		}
		$state->recipient = self::form_recipient( $form_attrs, $state );
		$block            = array(
			'name'        => 'jetpack/contact-form',
			'attrs'       => $form_attrs,
			'innerBlocks' => array( $root ),
		);

		// No wrapper/layout facts enter the overlay except the item sizing of
		// the element the provider container replaces (the form, or the wrapper
		// around its controls): the container holds its old slot in the source
		// parent's layout now. A form the page keeps still holds its own slot,
		// and the container is a plain block in it. The presentation
		// destinations still own label paint, input sizing and the textarea
		// rows policy.
		$presentation_form                 = $state->form;
		$presentation_form['layout_graph'] = array(
			'nodes' => array(
				array(
					'id'     => 'form',
					'layout' => array(),
				),
			),
		);
		if ( '' !== $slot_hook ) {
			$presentation_form['layout_graph'] = Static_Site_Importer_Form_Presentation::slot_item_layout_graph( $state->form['layout_graph'], $slot, ' .' . $slot_hook );
		} elseif ( array() === $kept_slots ) {
			$presentation_form['layout_graph'] = Static_Site_Importer_Form_Presentation::form_item_layout_graph( $state->form['layout_graph'] ?? null );
		}
		$presentation_form['presentation_graph'] = Static_Site_Importer_Form_Readable_Substitution::with_control_item_placement( $state->form, $state->presentation_descriptors );
		$state->presentation_descriptors         = array_intersect_key( $state->presentation_descriptors, $state->field_blocks );
		$field_box_labels                        = array();
		$checkbox_layouts                        = array_diff_key( Static_Site_Importer_Form_Readable_Substitution::checkbox_layouts( $state->form ), $state->radio_groups['groups'] );
		$choice_proxies                          = array();
		foreach ( $state->field_blocks as $control_index => $field_block ) {
			if ( isset( $checkbox_layouts[ $control_index ], $state->presentation_descriptors[ $control_index ] ) ) {
				$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_checkbox_layout( $state->presentation_descriptors[ $control_index ], $state->scope, $control_index, $checkbox_layouts[ $control_index ] );
			}
			if ( 'jetpack/field-checkbox' === $field_block['name'] && isset( $state->presentation_descriptors[ $control_index ] ) ) {
				// A wrapping source `<label>` is the checkbox's field box: the
				// producer's shell paints it, the provider choice wrap only arranges it.
				if ( isset( $bare_labels[ $control_index ] ) ) {
					$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_bare_choice_label( $state->presentation_descriptors[ $control_index ], $state->scope, $control_index );
				} elseif ( isset( $choice_labels[ $control_index ] ) ) {
					$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_choice_box_label( $state->presentation_descriptors[ $control_index ] );
					$field_box_labels[ $control_index ]                = true;
				}
				// A source that hides the input behind a drawn box: the provider input is that box.
				if ( isset( Static_Site_Importer_Form_Readable_Substitution::choice_proxies( $presentation_form['presentation_graph'] )[ $control_index ] ) ) {
					$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_choice_proxy( $state->presentation_descriptors[ $control_index ] );
					$choice_proxies[ $control_index ]                  = true;
				}
			}
			if ( 'core/button' === $field_block['name'] && isset( $state->presentation_descriptors[ $control_index ] ) ) {
				$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_source_box_submit_wrapper( $state->presentation_descriptors[ $control_index ], Static_Site_Importer_Form_Presentation_Descriptor::source_button_shrinks_to_content( $state->form, $control_index ) );
				continue;
			}
			// A field's own caption arrangement applies where the provider renders
			// that caption before its control. Choice fields order their option
			// labels natively, and an option group's caption is its legend.
			if ( ! isset( $state->presentation_descriptors[ $control_index ] ) || null !== Static_Site_Importer_Form_Presentation_Descriptor::source_choice_label( $state->form, $control_index ) || in_array( $field_block['name'], array( 'jetpack/field-checkbox', 'jetpack/field-checkbox-multiple', 'jetpack/field-radio' ), true ) ) {
				continue;
			}
			if ( Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $control_index ) ) {
				$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_field_box_label( $state->presentation_descriptors[ $control_index ], $state->scope, $control_index );
				$field_box_labels[ $control_index ]                = true;
			}
			if ( true === ( $state->form['controls'][ $control_index ]['label_after_control'] ?? null ) ) {
				$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Form_Readable_Substitution::with_caption_after_control( $state->presentation_descriptors[ $control_index ], $state->scope, $control_index, isset( $field_box_labels[ $control_index ] ) );
			}
		}
		$choice_proxies += self::proxied_options( $state );
		// A control box frame's box renders around the provider control now
		// (control_box_field()): a wrapped field gives the frame a destination
		// of its own, and its facts rest on that box's row before the field-box
		// label trims the graph. A field the provider wraps in no box keeps the
		// facts on the control row, as when the box was flat.
		$state->presentation_descriptors                     = Static_Site_Importer_Form_Readable_Substitution::with_control_box_destinations( $state->presentation_descriptors, $state->scope, $state->control_box_frames );
		$state->presentation_descriptors                     = Static_Site_Importer_Form_Readable_Substitution::with_control_frame_destinations( $state->presentation_descriptors, $state->scope, $state->control_frames );
		$presentation_form['presentation_graph']             = Static_Site_Importer_Form_Readable_Substitution::with_control_box_frames( $presentation_form['presentation_graph'], $state->control_box_frames );
		$presentation_form['presentation_graph']             = Static_Site_Importer_Form_Readable_Substitution::with_boxed_frame_padding( $presentation_form['presentation_graph'], $state->presentation_descriptors );
		$presentation_form['presentation_graph']             = Static_Site_Importer_Form_Readable_Substitution::with_checkbox_layout_rows( Static_Site_Importer_Form_Readable_Substitution::field_box_presentation( $presentation_form['presentation_graph'], $field_box_labels ), array_intersect_key( $checkbox_layouts, $state->field_blocks ) );
		$presentation_form['presentation_graph']             = Static_Site_Importer_Form_Readable_Substitution::choice_proxy_presentation( $presentation_form['presentation_graph'], $choice_proxies );
		$presentation_form['presentation_graph']['controls'] = array_values( array_filter( $presentation_form['presentation_graph']['controls'] ?? array(), static fn( array $control ): bool => isset( $state->field_blocks[ $control['index'] ] ) ) );
		// Substituted choice groups paint their options and lay out their option list.
		$choices                         = Static_Site_Importer_Form_Readable_Substitution::choice_presentation( $state, $presentation_form['presentation_graph'] );
		$state->presentation_descriptors = array_replace( $state->presentation_descriptors, $choices['descriptors'] );
		$presentation_form['presentation_graph']['controls']           = array_merge(
			array_values( array_filter( $presentation_form['presentation_graph']['controls'], static fn( array $control ): bool => ! isset( $choices['descriptors'][ $control['index'] ] ) ) ),
			$choices['controls']
		);
		$presentation_form['presentation_graph']['variants']           = array_merge( $presentation_form['presentation_graph']['variants'] ?? array(), $choices['variants'] );
		$presentation_form['presentation_graph']['control_containers'] = array_merge(
			array_values( array_filter( $presentation_form['presentation_graph']['control_containers'] ?? array(), static fn( array $container ): bool => ! isset( $choices['descriptors'][ $container['index'] ] ) ) ),
			$choices['control_containers']
		);
		// Native radio groups paint their options, and their row lays out the option list.
		$radios                                  = self::radio_group_presentation( $state );
		$state->presentation_descriptors         = array_replace( $state->presentation_descriptors, $radios['descriptors'] );
		$presentation_form['presentation_graph'] = self::with_option_boxes( $presentation_form['presentation_graph'], array_merge( array(), ...array_column( $state->radio_option_groups, 'controls' ) ), $state->form['layout_graph'] ?? array() );
		$presentation_form['presentation_graph']['controls']           = array_merge(
			array_values( array_filter( $presentation_form['presentation_graph']['controls'], static fn( array $control ): bool => ! isset( $radios['descriptors'][ $control['index'] ] ) ) ),
			$radios['controls']
		);
		$presentation_form['presentation_graph']['variants']           = array_merge( $presentation_form['presentation_graph']['variants'], $radios['variants'] );
		$presentation_form['presentation_graph']['control_containers'] = array_merge(
			array_values( array_filter( $presentation_form['presentation_graph']['control_containers'], static fn( array $container ): bool => ! isset( $radios['descriptors'][ $container['index'] ] ) ) ),
			$radios['control_containers']
		);
		// The caption of a choice group that became one field takes its source presentation.
		$group_captions = Static_Site_Importer_Form_Readable_Substitution::group_caption_presentation( $state );
		foreach ( $group_captions['destinations'] as $index => $destination ) {
			$descriptor                     = $state->presentation_descriptors[ $index ] ?? array(
				'control_class'      => '',
				'label_class'        => '',
				'phone_destinations' => array(),
				'destinations'       => array(),
			);
			$descriptor['has_presentation'] = true;
			$descriptor['destinations'][]   = $destination;

			$state->presentation_descriptors[ $index ]             = $descriptor;
			$presentation_form['presentation_graph']['controls'][] = array(
				'index'         => $index,
				'group_caption' => $group_captions['rows'][ $index ],
			);
		}
		$captions                        = Static_Site_Importer_Form_Readable_Substitution::handoff_caption_presentation( $state, $state->form['presentation_graph'] ?? array() );
		$state->presentation_descriptors = array_replace( $state->presentation_descriptors, $captions['descriptors'] );
		$presentation_form['presentation_graph']['controls'] = array_merge( $presentation_form['presentation_graph']['controls'], $captions['controls'] );
		// A colour the provider block saves natively is the editor's to change;
		// neither surface restates it (Form_Presentation::native_text_color()).
		$presentation_form['presentation_graph'] = Static_Site_Importer_Form_Presentation::without_native_text_colors( $presentation_form['presentation_graph'], $state->native_text_colors );
		$maps                                    = self::target_maps( $state, $presentation_form );
		$overlay                                 = Static_Site_Importer_Jetpack_Form_Presentation::collapse_inactive_field_errors(
			// Core's editor does not run the server-side source-class transfer hook,
			// so only the front end leaves class-owned submit colours to the live source rules.
			Static_Site_Importer_Form_Presentation_Overlay::compile_surfaces( $presentation_form['layout_graph'], $maps['target'], $maps['editor'], Static_Site_Importer_Form_Readable_Substitution::with_editor_control_box_margins( $presentation_form['presentation_graph'], $state->presentation_descriptors ), Static_Site_Importer_Form_Presentation::without_class_carried_submit_colors( $presentation_form['presentation_graph'], $state->controls ) ),
			$state->scope,
			$is_steps,
			! $is_steps && ( '' !== $slot_hook || array() !== array_filter( array() === $kept_slots ? array( 'form' ) : $kept_slots, static fn( string $id ): bool => Static_Site_Importer_Form_Presentation::fills_its_box( $state->form['layout_graph'] ?? null, $id ) ) )
		);
		$overlay = Static_Site_Importer_Jetpack_Form_Presentation::with_confirmation( $overlay, $state->scope, $state->form );
		foreach ( $state->phone_country_icons as $hook => $source ) {
			$drawn = Static_Site_Importer_Jetpack_Form_Presentation::with_phone_country_icon( $overlay, $state->scope, $hook, $source['icon'] );
			if ( null === $drawn ) {
				$state->control_attribute_losses[] = array(
					'dimension'     => 'control',
					'reason_code'   => 'inline_svg_icon_dropped',
					'attribute'     => 'icon',
					'control_index' => $source['trigger'],
				);
				continue;
			}
			$overlay = $drawn;
		}
		$overlay['overlay'] = Static_Site_Importer_Form_Presentation_Overlay::with_control_frames( $overlay['overlay'], $state->scope, Static_Site_Importer_Form_Readable_Substitution::editor_control_frames( $state->presentation_descriptors, $state->scope, $state->control_frames ) );
		$receipt            = array();
		Static_Site_Importer_Form_Mapping_Decision::append_receipt_entries( $receipt, 'operations', array_merge( Static_Site_Importer_Form_Step_Projection::operations( $state ), $overlay['operations'] ) );
		Static_Site_Importer_Form_Mapping_Decision::append_receipt_entries( $receipt, 'losses', array_merge( $overlay['losses'], $state->control_attribute_losses, $state->step_losses ) );
		// Accepted omissions still belong in the persisted form receipt. Never
		// mistake an omitted control for a successfully submitted provider field.
		foreach ( $state->field_contract as $contract ) {
			$reason = $contract['reason_code'] ?? '';
			if ( ! in_array( $reason, array( 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan', 'jetpack_file_field_accepts_fixed_types', 'unconditionally_hidden_control' ), true ) ) {
				continue;
			}
			Static_Site_Importer_Form_Mapping_Decision::append_receipt_entries(
				$receipt,
				'losses',
				array(
					array(
						'dimension'     => 'semantic',
						'reason_code'   => $reason,
						'loss_class'    => 'omitted_unit',
						'unit'          => 'control',
						'acceptability' => 'accepted_reported_loss',
						'control_index' => $contract['index'],
						'label'         => $contract['source']['label'],
						'name'          => $contract['source']['name'],
						'capability'    => $contract['capability'] ?? '',
					),
				)
			);
		}
		foreach ( $state->form['control_topology']['nodes'] ?? array() as $node ) {
			if ( 'fieldset' === ( $node['tag'] ?? '' ) ) {
				Static_Site_Importer_Form_Mapping_Decision::append_receipt_entries(
					$receipt,
					'losses',
					array(
						array(
							'dimension'   => 'presentation',
							'reason_code' => 'semantic_wrapper_approximated',
						),
					)
				);
				break;
			}
		}
		$receipt['status'] = 'applied';
		$state->layout     = array( 'receipt' => $receipt );
		return Static_Site_Importer_Form_Mapping_Plan::prepared( $state->form, $state->field_blocks, $block, self::mapped_report_row( $state, $available, $maps['target'], $overlay ), Static_Site_Importer_Form_Field_Markup::serialize_block( ... ) );
	}

	/**
	 * The source form's group as a `div` inside the provider's form.
	 *
	 * The producer saved the group with its own markup: its frame (padding,
	 * border, radius, paint) and its layout classes. Only the element changes,
	 * since the provider renders the one `form`; everything else stays the
	 * markup the producer saved.
	 *
	 * @param array<string,mixed> $root Substituted readable root block.
	 * @return array<string,mixed>
	 */
	private static function form_root_as_group( array $root ): array {
		if ( 'form' !== ( $root['attrs']['tagName'] ?? '' ) ) {
			return $root;
		}
		unset( $root['attrs']['tagName'] );
		$slots = array_keys( array_filter( $root['innerContent'], 'is_string' ) );
		if ( array() !== $slots ) {
			$first = reset( $slots );
			$last  = end( $slots );
			$open  = $root['innerContent'][ $first ];
			$tags  = new WP_HTML_Tag_Processor( $open );
			$start = strlen( $open ) - strlen( ltrim( $open ) );
			if ( $tags->next_tag() && 'FORM' === $tags->get_tag() && 0 === strncasecmp( ltrim( $open ), '<form', 5 ) ) {
				$root['innerContent'][ $first ] = substr_replace( $open, '<div', $start, 5 );
			}
			$close          = $root['innerContent'][ $last ];
			$tags           = new WP_HTML_Tag_Processor( $close );
			$is_form_closer = false;
			while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
				$is_form_closer = $tags->is_tag_closer() && 'FORM' === $tags->get_tag();
			}
			$end = strlen( rtrim( $close ) );
			if ( $is_form_closer && $end >= 7 && 0 === strcasecmp( substr( $close, $end - 7, 7 ), '</form>' ) ) {
				$root['innerContent'][ $last ] = substr_replace( $close, '</div>', $end - 7, 7 );
			}
		}
		$root['innerHTML'] = implode( '', array_filter( $root['innerContent'], 'is_string' ) );
		return $root;
	}

	/**
	 * The form's one inner group in place of a form group that states nothing
	 * but the form's id, which the inner group takes: the group would only add
	 * a level to the editor's tree. The provider gives either group the full
	 * row, so the inner group keeps its box when it has no size, margin or
	 * item placement of its own, at any width. A rule that names the id keeps
	 * the form group, since it could reach the inner group through it.
	 *
	 * @param array<string,mixed> $root  Form group ({@see self::form_root_as_group()}).
	 * @param mixed               $graph Producer layout graph.
	 * @return array<string,mixed>
	 */
	private static function without_id_only_root( array $root, mixed $graph ): array {
		$inner  = $root['innerBlocks'][0] ?? array();
		$anchor = $root['attrs']['anchor'] ?? '';
		if ( ! is_string( $anchor ) || array() !== array_diff_key( $root['attrs'], array( 'anchor' => true ) )
			|| 1 !== count( $root['innerBlocks'] ) || 'core/group' !== ( $inner['blockName'] ?? '' )
			|| isset( $inner['attrs']['anchor'] ) || isset( $inner['attrs']['tagName'] ) || isset( $inner['attrs']['style'] ) || ! is_string( $inner['innerContent'][0] ?? null ) ) {
			return $root;
		}
		// The group's markup is its wrapper and nothing else.
		if ( 1 !== preg_match( '/^\s*<div(?: id="[^"]*")? class="wp-block-group"(?: id="[^"]*")?>\s*<\/div>\s*$/', implode( '', array_filter( $root['innerContent'], 'is_string' ) ) ) ) {
			return $root;
		}
		$classes = array_filter( explode( ' ', (string) ( $inner['attrs']['className'] ?? '' ) ) );
		$form    = array();
		$boxes   = array();
		foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : array() as $node ) {
			$source = $node['source']['classes'] ?? array();
			if ( 'form' === ( $node['id'] ?? null ) ) {
				$form[] = $node;
			} elseif ( 'form' === ( $node['parent'] ?? null ) && array() !== $source && array() === array_diff( $source, $classes ) ) {
				$boxes[] = $node;
			}
		}
		if ( 1 !== count( $form ) || 1 !== count( $boxes ) ) {
			return $root;
		}
		$form_facts = self::layout_node_facts( $form[0], $graph );
		$box_facts  = self::layout_node_facts( $boxes[0], $graph );
		foreach ( array_merge( $form_facts['selectors'], $box_facts['selectors'] ) as $selector ) {
			if ( '' !== $anchor && str_contains( $selector, $anchor ) ) {
				return $root;
			}
		}
		// A gap changes nothing on a block box; a rule for every element reaches the inner group itself.
		if ( array() !== array_diff( $form_facts['layout'], array( 'gap', 'row_gap', 'column_gap' ) ) || array() !== array_diff( $form_facts['presentation_selectors'], array( '*' ) ) ) {
			return $root;
		}
		$own_box = '/^(?:margin|padding|border|width$|height$|(?:min|max)_|flex(?:_(?:grow|shrink|basis))?$|(?:align|justify)_self$|order$|position$|inset|top$|right$|bottom$|left$|float$|clear$|grid_(?:column|row|area)(?:$|_(?:start|end)$))/';
		if ( array() !== preg_grep( $own_box, array_merge( $box_facts['layout'], $box_facts['presentation'] ) )
			|| array() !== array_diff( $box_facts['displays'], array( 'block', 'flex', 'grid' ) ) ) {
			return $root;
		}
		if ( '' !== $anchor ) {
			$tags = new WP_HTML_Tag_Processor( $inner['innerContent'][0] );
			if ( ! $tags->next_tag() || 'DIV' !== $tags->get_tag() || null !== $tags->get_attribute( 'id' ) ) {
				return $root;
			}
			$tags->set_attribute( 'id', $anchor );
			$inner['innerContent'][0] = $tags->get_updated_html();
			$inner['innerHTML']       = implode( '', array_filter( $inner['innerContent'], 'is_string' ) );
			$inner['attrs']['anchor'] = $anchor;
		}
		return $inner;
	}

	/**
	 * What a layout node states at any width: its fact names, the displays
	 * among them, and the selectors they come from.
	 *
	 * @param array<string,mixed> $node  Layout node.
	 * @param array<string,mixed> $graph Producer layout graph.
	 * @return array{layout:list<string>,presentation:list<string>,displays:list<string>,selectors:list<string>,presentation_selectors:list<string>}
	 */
	private static function layout_node_facts( array $node, array $graph ): array {
		$presentation = is_array( $node['presentation'] ?? null ) ? $node['presentation'] : array();
		$sets         = array(
			'layout'       => array( $node['layout'] ?? array() ),
			'presentation' => array( $presentation['styles'] ?? array() ),
		);
		$sources      = array(
			'layout'       => $node['provenance'] ?? array(),
			'presentation' => $presentation['provenance'] ?? array(),
		);
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( ( $variant['node'] ?? null ) === $node['id'] ) {
				$sets['layout'][]  = $variant['layout_patch'] ?? array();
				$sources['layout'] = array_merge( $sources['layout'], $variant['provenance'] ?? array() );
			}
		}
		foreach ( $presentation['variants'] ?? array() as $variant ) {
			$sets['presentation'][]  = $variant['styles'] ?? array();
			$sources['presentation'] = array_merge( $sources['presentation'], $variant['provenance'] ?? array() );
		}
		$displays = array();
		foreach ( array_merge( $sets['layout'], $sets['presentation'] ) as $set ) {
			if ( isset( $set['display'] ) ) {
				$displays[] = (string) $set['display'];
			}
		}
		$names     = static fn ( array $facts ): array => array_map( 'strval', array_values( array_unique( array_merge( array(), ...array_map( 'array_keys', $facts ) ) ) ) );
		$selectors = static fn ( array $provenance ): array => array_values( array_filter( array_column( $provenance, 'selector' ), 'is_string' ) );
		return array(
			'layout'                 => $names( $sets['layout'] ),
			'presentation'           => $names( $sets['presentation'] ),
			'displays'               => $displays,
			'selectors'              => array_merge( $selectors( $sources['layout'] ), $selectors( $sources['presentation'] ) ),
			'presentation_selectors' => $selectors( $sources['presentation'] ),
		);
	}

	/** Normalize the producer form and release the controls the provider will map. */
	private static function normalized_plan_state( array $form ): Static_Site_Importer_Form_Plan_State {
		$state    = new Static_Site_Importer_Form_Plan_State();
		$form     = Static_Site_Importer_Form_Presentation::normalize_unconditional_layout_variants( $form );
		$controls = isset( $form['controls'] ) && is_array( $form['controls'] ) ? $form['controls'] : array();
		$controls = self::with_file_type_restrictions( $form, $controls );
		$counts   = self::intrinsic_width_counts( $form, $controls );
		$form     = self::with_labels_on_their_own_line( $form, $controls, array_keys( $counts ) );
		foreach ( $counts as $index => $count ) {
			$controls[ $index ]['intrinsic_width_count'] = $count;
			$widths                                      = self::authored_control_widths( $form, $index );
			if ( isset( $widths['base'] ) && array() === array_filter( $widths, static fn ( string $width ): bool => ! self::is_definite_length( $width ) ) ) {
				// Every authored width is definite, so the native width is never used.
				continue;
			}
			$form = self::with_control_styles(
				$form,
				$index,
				// Native width depends on the control's font metrics. Release
				// Jetpack's inherited size unless the source specified one, and
				// its width unless the source authored one.
				static fn ( array $styles ): array => $styles + ( isset( $styles['font'] ) ? array() : array( 'font_size' => 'revert' ) ) + array( 'width' => $widths['base'] ?? 'auto' )
			);
		}
		$form               = self::project_submit_style_into_presentation_graph( $form, $controls );
		$state->textareas   = Static_Site_Importer_Form_Textarea_Rows::resolve_form( $form, $controls );
		$form               = self::project_textarea_rows_into_presentation_graph( $form, $state->textareas );
		$released           = self::release_visually_hidden_native_controls( $form, $controls );
		$state->form        = $released['form'];
		$state->controls    = $released['controls'];
		$state->selector    = isset( $state->form['selector'] ) && is_scalar( $state->form['selector'] ) ? (string) $state->form['selector'] : '';
		$state->source_path = isset( $state->form['source_path'] ) && is_scalar( $state->form['source_path'] ) ? (string) $state->form['source_path'] : '';
		return $state;
	}

	/**
	 * State the file types each upload control is limited to. The producer's
	 * control facts omit `accept`, so it is read from the source form as the
	 * native width attributes are. A control that takes any type carries none.
	 *
	 * @param array<string,mixed>            $form     Provider form manifest row.
	 * @param array<int,array<string,mixed>> $controls Source control metadata.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_file_type_restrictions( array $form, array $controls ): array {
		$source = null;
		foreach ( $controls as $index => $control ) {
			if ( 'input' !== ( $control['tag'] ?? '' ) || 'file' !== ( $control['type'] ?? '' ) ) {
				continue;
			}
			$source ??= self::source_accepted_file_types( $form );
			$accept   = $control['accept'] ?? $source[ trim( (string) ( $control['name'] ?? '' ) ) . "\n" . trim( (string) ( $control['id'] ?? '' ) ) ] ?? '';
			$accept   = is_string( $accept ) ? trim( $accept ) : '';
			unset( $controls[ $index ]['accept'] );
			if ( '' !== $accept && ! in_array( '*/*', array_map( 'trim', explode( ',', $accept ) ), true ) ) {
				$controls[ $index ]['accept'] = $accept;
			}
		}
		return $controls;
	}

	/**
	 * The `accept` value of each source file input that declares one, keyed by
	 * its name and ID. Hidden controls move in the manifest, so position is no identity.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @return array<string,string>
	 */
	private static function source_accepted_file_types( array $form ): array {
		$types = array();
		foreach ( class_exists( 'DOMDocument' ) ? self::source_form_markup( $form ) : array() as $html ) {
			if ( ! preg_match( '/\baccept\s*=/i', $html ) ) {
				continue;
			}
			$document = new DOMDocument();
			$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			foreach ( $document->getElementsByTagName( 'input' ) as $input ) {
				$accept = trim( $input->getAttribute( 'accept' ) );
				if ( '' !== $accept && 'file' === strtolower( trim( $input->getAttribute( 'type' ) ) ) ) {
					$types += array( trim( $input->getAttribute( 'name' ) ) . "\n" . trim( $input->getAttribute( 'id' ) ) => $accept );
				}
			}
		}
		return $types;
	}

	/**
	 * The markup the source form is known by: its replacement anchors, which are
	 * complete, then the bounded fallback HTML.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @return list<string>
	 */
	private static function source_form_markup( array $form ): array {
		$markup = array();
		foreach ( $form['bindings'] ?? array() as $binding ) {
			if ( 'form' === ( $binding['role'] ?? null ) ) {
				$markup[] = $binding['search_block_markup'] ?? null;
			}
		}
		$markup[] = $form['html'] ?? null;
		return array_values( array_filter( $markup, 'is_string' ) );
	}

	/**
	 * Recover native width attributes from the form's replacement anchor. Unlike
	 * the diagnostic fallback HTML, the binding contains the complete markup.
	 * Manifests without a matching binding can still use their fallback HTML.
	 *
	 * An authored width does not retire the attributes: under a percentage they
	 * still set the control's contribution to a shrink-to-fit parent, and under
	 * a definite width they have no effect.
	 *
	 * @param array<string,mixed>            $form     Provider form manifest row.
	 * @param array<int,array<string,mixed>> $controls Source control metadata in document order.
	 * @return array<int,string> Attribute counts keyed by control index, empty for the browser default count.
	 */
	private static function intrinsic_width_counts( array $form, array $controls ): array {
		$source = self::intrinsic_width_source_controls( $form, $controls );
		if ( null === $source ) {
			return array();
		}
		$counts = array();
		foreach ( $source as $index => $element ) {
			$control   = $controls[ $index ];
			$tag       = $element->tagName;
			$attribute = match ( true ) {
				'textarea' === $tag => 'cols',
				'input' === $tag && in_array( $control['type'] ?? 'text', array( 'text', 'email', 'password', 'search', 'tel', 'url' ), true ) => 'size',
				default            => '',
			};
			if ( '' !== $attribute && preg_match( '/^0*([1-9][0-9]{0,8})$/D', trim( $element->getAttribute( $attribute ) ), $match ) ) {
				$counts[ $index ] = $match[1];
			} elseif ( '' !== $attribute && self::sits_in_flow( $form, $index ) ) {
				// Without the attribute the browser draws its default count.
				$counts[ $index ] = '';
			}
		}
		return $counts;
	}

	/**
	 * Keep each label above its control where a source `<br>` put it there. The
	 * provider field has no line break: a control that fills the field wraps
	 * below its label by itself, but one at its native width would sit beside it.
	 *
	 * @param array<string,mixed>            $form     Provider form manifest row.
	 * @param array<int,array<string,mixed>> $controls Source control metadata.
	 * @param array<int,int>                 $indexes  Controls at their native width.
	 * @return array<string,mixed>
	 */
	private static function with_labels_on_their_own_line( array $form, array $controls, array $indexes ): array {
		$source = array() === $indexes ? null : self::intrinsic_width_source_controls( $form, $controls );
		$broken = array();
		foreach ( $indexes as $index ) {
			$break = $source[ $index ]->previousElementSibling ?? null;
			$label = $break->previousElementSibling ?? null;
			if ( 'br' === ( $break->tagName ?? '' ) && 'label' === ( $label->tagName ?? '' ) ) {
				$broken[ $index ] = true;
			}
		}
		foreach ( $form['presentation_graph']['controls'] ?? array() as $row_index => $row ) {
			if ( isset( $broken[ $row['index'] ?? -1 ] ) ) {
				$form['presentation_graph']['controls'][ $row_index ]['label']['styles'] = ( $row['label']['styles'] ?? array() ) + array( 'display' => 'block' );
				unset( $broken[ $row['index'] ] );
			}
		}
		foreach ( array_keys( $broken ) as $index ) {
			$form['presentation_graph']['controls'][] = array(
				'index' => $index,
				'label' => array( 'styles' => array( 'display' => 'block' ) ),
			);
		}
		return $form;
	}

	/**
	 * Whether a control sits in normal flow, where an automatic width is its
	 * native one. A flex or grid parent can stretch or grow the control. The
	 * graph leaves out boxes without styles: a control it does not place counts
	 * as in flow only when no box in the form is flex or grid.
	 *
	 * @param array<string,mixed> $form          Provider form manifest row.
	 * @param int                 $control_index Control index.
	 */
	private static function sits_in_flow( array $form, int $control_index ): bool {
		$nodes   = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$parent  = $nodes[ 'control-' . $control_index ]['parent'] ?? null;
		$parents = null === $parent ? $nodes : array_intersect_key( $nodes, array( $parent => true ) );
		$layouts = array_column( $parents, 'layout' );
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( isset( $parents[ $variant['node'] ?? '' ] ) ) {
				$layouts[] = $variant['layout_patch'] ?? array();
			}
		}
		foreach ( $layouts as $layout ) {
			if ( 1 === preg_match( '/flex|grid|box/', (string) ( $layout['display'] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every width the source authored for one control: its unconditional width
	 * under `base`, then each conditional one (media query or state).
	 *
	 * @param array<string,mixed> $form          Provider form manifest row.
	 * @param int                 $control_index Control index.
	 * @return array<int|string,string>
	 */
	private static function authored_control_widths( array $form, int $control_index ): array {
		$node_id = 'control-' . $control_index;
		$widths  = array();
		foreach ( $form['presentation_graph']['controls'] ?? array() as $row ) {
			if ( ( $row['index'] ?? null ) === $control_index && isset( $row['control']['styles']['width'] ) ) {
				$widths['base'] = (string) $row['control']['styles']['width'];
			}
		}
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( ( $node['id'] ?? null ) === $node_id && isset( $node['layout']['width'] ) ) {
				$widths['base'] ??= (string) $node['layout']['width'];
			}
		}
		foreach ( $form['presentation_graph']['variants'] ?? array() as $variant ) {
			if ( 'control' === ( $variant['role'] ?? null ) && ( $variant['index'] ?? null ) === $control_index && isset( $variant['style_patch']['width'] ) ) {
				$widths[] = (string) $variant['style_patch']['width'];
			}
		}
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( ( $variant['node'] ?? null ) === $node_id && isset( $variant['layout_patch']['width'] ) ) {
				$widths[] = (string) $variant['layout_patch']['width'];
			}
		}
		return $widths;
	}

	/** Whether a CSS width is a plain length, which neither its container nor its content can change. */
	private static function is_definite_length( string $width ): bool {
		return 1 === preg_match( '/^\+?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[a-z]+)?$/iD', trim( $width ) );
	}

	/**
	 * Pair the manifest with a single source form, never with a fragment whose
	 * parsed control count or identity differs from the manifest.
	 *
	 * @param array<string,mixed>            $form     Provider form manifest row.
	 * @param array<int,array<string,mixed>> $controls Source control metadata in document order.
	 * @return array<int,DOMElement>|null Visible controls keyed by control index.
	 */
	private static function intrinsic_width_source_controls( array $form, array $controls ): ?array {
		if ( ! class_exists( 'DOMDocument' ) || empty( $controls ) ) {
			return null;
		}
		// Hidden inputs have no width, and the plan lists them after the visible
		// controls wherever the source put them: match the others in order.
		$visible = array_filter( $controls, static fn ( array $control ): bool => 'input' !== ( $control['tag'] ?? '' ) || 'hidden' !== strtolower( trim( (string) ( $control['type'] ?? '' ) ) ) );
		// A diagnostic copy can lack the attributes, so markup that states them goes first.
		$markup = self::source_form_markup( $form );
		$stated = array_filter( $markup, static fn ( string $html ): bool => 1 === preg_match( '/\b(?:size|cols)\s*=/i', $html ) );
		foreach ( array_merge( $stated, array_diff_key( $markup, $stated ) ) as $html ) {
			$document = new DOMDocument();
			$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath  = new DOMXPath( $document );
			$source = $xpath->query( '//form[count(//form) = 1]//*[self::input or self::textarea or self::button or self::select]' );
			$source = array_values( array_filter(
				false === $source ? array() : iterator_to_array( $source, false ),
				static fn ( $element ): bool => $element instanceof DOMElement && ( 'input' !== $element->tagName || 'hidden' !== strtolower( trim( $element->getAttribute( 'type' ) ) ) )
			) );
			if ( count( $visible ) !== count( $source ) ) {
				continue;
			}
			$matched = array();
			foreach ( array_keys( $visible ) as $position => $index ) {
				$control = $visible[ $index ];
				$element = $source[ $position ];
				if ( ( $control['tag'] ?? '' ) !== $element->tagName || ( $control['name'] ?? '' ) !== $element->getAttribute( 'name' ) || ( $control['id'] ?? '' ) !== $element->getAttribute( 'id' ) ) {
					continue 2;
				}
				$matched[ $index ] = $element;
			}
			return $matched;
		}
		return null;
	}

	/** Resolve layout scope, presentation sources, radio groups, linked choices and submit defaults. */
	private static function group_controls( Static_Site_Importer_Form_Plan_State $state ): void {
		$form                         = $state->form;
		$state->scope                 = Static_Site_Importer_Form_Presentation::layout_scope( $form );
		$state->presentation_roles    = Static_Site_Importer_Form_Presentation_Descriptor::presentation_roles( is_array( $form['presentation_graph'] ?? null ) ? $form['presentation_graph'] : array() );
		$state->control_presentations = array_column( $form['presentation_graph']['controls'] ?? array(), null, 'index' );
		$state->radio_groups          = Static_Site_Importer_Form_Field_Markup::labelled_radio_groups( $form, $state->controls );
		$state->suppressed_controls   = $state->radio_groups['suppressed_controls'];
		$state->choice_pairs          = self::linked_choice_pairs( $state->controls, $form );
		foreach ( $state->choice_pairs as $trigger => $carrier ) {
			$state->suppressed_controls[ $carrier ] = true;
		}
		// Context is editable content, not a reason to decline the provider form.
		// Keep supported fields in Jetpack and project bounded before/after copy
		// as editable core blocks within the provider form (see context_blocks).
		$state->submit_presentation = isset( $form['form']['submit_presentation'] ) && is_array( $form['form']['submit_presentation'] ) ? $form['form']['submit_presentation'] : array();
		if ( is_string( $state->submit_presentation['text'] ?? null ) && '' !== trim( $state->submit_presentation['text'] ) ) {
			$state->submit_text = trim( $state->submit_presentation['text'] );
		}
	}

	/** Map one source control into a provider field, submit, native button, handoff or reported skip. */
	private static function map_control( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $control ): void {
		$form = $state->form;
		if ( isset( $state->choice_pairs[ $control_index ] ) ) {
			$carrier            = $state->controls[ $state->choice_pairs[ $control_index ] ];
			$control            = array_merge( $carrier, array_intersect_key( $control, array_flip( array( 'label', 'label_class', 'required_text', 'required_indicator', 'description' ) ) ) );
			$control['tag']     = 'select';
			$control['type']    = 'select';
			$control['options'] = self::shown_choice_options( $carrier['options'], $state->controls[ $control_index ] );
			// The source carrier was hidden; its class cannot follow the new
			// visitor-facing provider input.
			unset( $control['class'] );
		} elseif ( 'button' === ( $control['tag'] ?? null ) && 'combobox' === ( $control['role'] ?? null ) && ! isset( $control['choice_source_selector'] ) && ! empty( $control['options'] ) && is_array( $control['options'] ) ) {
			// A script-drawn dropdown with no native select behind it: the
			// producer read its choices from its own popup.
			$control['options'] = self::shown_choice_options( $control['options'], $control );
			$control['tag']     = 'select';
			$control['type']    = 'select';
		}
		// The producer names the declaration that hides a control the reader
		// never sees (a honeypot, or a conditional field only script reveals).
		// The provider has no conditional fields, and a visible copy, or a
		// hidden required one, would block every submission. A required value
		// is the owner's call, so it is handed off; an optional one is suppressed.
		$type = strtolower( trim( (string) ( $control['type'] ?? '' ) ) );
		$tag  = strtolower( trim( (string) ( $control['tag'] ?? '' ) ) );
		if ( 'hidden' !== $type && is_array( $control['hidden'] ?? null ) ) {
			$state->suppressed_controls[ $control_index ] = true;
			$state->skipped[]                             = 'unconditionally_hidden_control';
			if ( ! empty( $control['required'] ) ) {
				$state->record_handoff( $control_index, 'conditional_visibility', 'source_hides_required_control' );
			} else {
				$state->record_suppressed( $control_index, 'unconditionally_hidden_control' );
			}
			return;
		}
		if ( 'input' === $tag && 'hidden' === $type && '' !== trim( (string) ( $control['name'] ?? '' ) ) && is_scalar( $control['value'] ?? null ) && '' !== (string) $control['value'] ) {
			$state->field_blocks[ $control_index ] = Static_Site_Importer_Form_Field_Markup::hidden_field_block( $control );
			$state->mapped_types[]                 = 'jetpack/field-hidden';
			$state->record_mapped( $control_index, 'jetpack/field-hidden' );
			return;
		}
		if ( ( 'input' === $tag && 'hidden' === $type ) || self::is_hidden_bookkeeping_control( $form, $control_index, $control, $tag, $type ) ) {
			$state->suppressed_controls[ $control_index ] = true;
			$state->skipped[]                             = 'hidden_bookkeeping';
			$state->record_suppressed( $control_index, 'hidden_bookkeeping' );
			return;
		}
		$choice_box                                        = null !== Static_Site_Importer_Form_Presentation_Descriptor::source_choice_label( $form, $control_index );
		$state->presentation_descriptors[ $control_index ] = Static_Site_Importer_Jetpack_Form_Descriptor::presentation_descriptor( $state->scope, $control_index, $type, $state->presentation_roles[ $control_index ] ?? array(), isset( $control['label_classes'] ) || isset( $control['label_marker'] ), $choice_box, Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $form, $control_index ), Static_Site_Importer_Form_Presentation_Descriptor::source_label_row_carried_margins( $form, $control_index ), Static_Site_Importer_Form_Presentation_Descriptor::source_label_text_display( $form, $control_index ), $tag, Static_Site_Importer_Form_Presentation_Descriptor::source_inline_link_margin_block( $form, $control_index ), Static_Site_Importer_Form_Presentation_Descriptor::source_label_is_inline_line( $form, $control_index ) );
		if ( isset( $state->suppressed_controls[ $control_index ] ) ) {
			$state->record_suppressed( $control_index, isset( $state->choice_pairs[ $control_index ] ) ? 'choice_carrier' : 'radio_group_member' );
			return;
		}
		if ( isset( $state->radio_groups['groups'][ $control_index ] ) ) {
			$control = $state->radio_groups['groups'][ $control_index ];
		}

		$presentation_descriptor = $state->presentation_descriptors[ $control_index ];
		$is_auxiliary_button     = 'button' === $tag && Static_Site_Importer_Form_Field_Markup::is_provider_auxiliary_button( $state->controls, $control_index );
		if ( $is_auxiliary_button ) {
			// The provider owns this control as part of a field rather than as an action.
			$state->record_suppressed( $control_index, 'provider_auxiliary_button' );
			return;
		}

		if ( 'submit' === $type ) {
			self::map_submit_control( $state, $control_index, $control, $presentation_descriptor );
			$state->record_submit( $control_index );
			return;
		}
		if ( 'button' === $tag && 'button' === $type ) {
			// Mode and filter controls remain native buttons; they are not submits.
			$state->field_blocks[ $control_index ] = Static_Site_Importer_Form_Field_Markup::button_block(
				Static_Site_Importer_Form_Field_Markup::control_caption( $control ),
				trim( (string) ( $control['class'] ?? '' ) . ' ' . Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $control_index ) . ' ' . $presentation_descriptor['control_class'] ),
				self::control_icons( $state, $control_index ),
				Static_Site_Importer_Form_Field_Markup::control_label( $control ),
				Static_Site_Importer_Form_Field_Markup::control_accessible_name( $control )
			);
			$state->record_mapped( $control_index, 'core/button' );
			return;
		}

		if ( 'file' === $type && 'input' === $tag && empty( ( self::ENVIRONMENT_CAPABILITIES )()['file_upload'] ) ) {
			// Without the plan feature and a WordPress.com site ID Jetpack cannot
			// accept the upload; it is never downgraded to text or dropped without a name.
			$state->skipped[]                  = 'file';
			$state->unsupported_capabilities[] = array(
				'capability'    => 'file_upload',
				'reason_code'   => 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan',
				'control_index' => $control_index,
			);
			$state->record_handoff( $control_index, 'file_upload', 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan' );
			return;
		}
		if ( 'file' === $type && 'input' === $tag && ! empty( $control['accept'] ) && empty( $control['required'] ) && 'true' !== strtolower( trim( (string) ( $control['aria-required'] ?? $control['aria_required'] ?? '' ) ) ) ) {
			// Jetpack's picker takes its own fixed types, so it would accept files the
			// source refuses. The visitor can submit without an optional upload: leave
			// it out by name. A required one still declines the form with its losses.
			$state->skipped[]                  = 'file';
			$state->unsupported_capabilities[] = array(
				'capability'    => 'file_type_restriction',
				'reason_code'   => 'jetpack_file_field_accepts_fixed_types',
				'control_index' => $control_index,
			);
			$state->record_handoff( $control_index, 'file_type_restriction', 'jetpack_file_field_accepts_fixed_types' );
			return;
		}
		if ( 'select' === $tag && ( in_array( $type, array( 'select-multiple', 'multiple' ), true ) || ! empty( $control['multiple'] ) ) ) {
			// A multi-select narrowed to the provider's single dropdown would drop
			// the source's multiple-selection behavior; that is an owner decision.
			$state->skipped[] = 'select-multiple';
			$state->record_handoff( $control_index, 'multiple_selection' );
			return;
		}
		self::map_field_control( $state, $control_index, $control, $tag, $type, $presentation_descriptor, $choice_box );
	}

	/** Map the indexed source submit and its presentation. */
	private static function map_submit_control( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $control, array $presentation_descriptor ): void {
		$state->submit_presentation['control_carrier_classes'] = $control['control_carrier_classes'] ?? array();
		// The caption is what the source button paints; a separately declared
		// accessible name stays the button's name, not its visible text.
		// An icon-only button paints no caption and is named apart from it, so
		// its empty caption replaces the default rather than falling back to it.
		$text               = Static_Site_Importer_Form_Field_Markup::control_caption( $control );
		$accessible_name    = Static_Site_Importer_Form_Field_Markup::control_accessible_name( $control );
		$state->submit_text = '' !== $text || '' !== $accessible_name ? $text : $state->submit_text;
		if ( '' !== $accessible_name ) {
			$state->submit_presentation['accessible_name'] = $accessible_name;
		}
		if ( isset( $control['presentation']['style'] ) && is_array( $control['presentation']['style'] ) ) {
			$state->submit_presentation['block_attrs']['style'] = $control['presentation']['style'];
		}
		if ( empty( $state->submit_presentation['classes'] ) && isset( $control['class'] ) && is_scalar( $control['class'] ) ) {
			$submit_classes                        = preg_split( '/\s+/', trim( (string) $control['class'] ) );
			$state->submit_presentation['classes'] = false === $submit_classes ? array() : $submit_classes;
		}
		// The compiler reports the label element a source button owns, including
		// when it declares no classes, because authored rules address it as a
		// descendant of the button.
		if ( ! isset( $state->submit_presentation['label_classes'] ) && isset( $control['label_classes'] ) && is_scalar( $control['label_classes'] ) ) {
			$label_classes                               = preg_split( '/\s+/', trim( (string) $control['label_classes'] ) );
			$state->submit_presentation['label_classes'] = false === $label_classes ? array() : array_values( array_filter( $label_classes ) );
		}
		if ( ! isset( $state->submit_presentation['label_marker'] ) && isset( $control['label_marker'] ) && is_scalar( $control['label_marker'] ) ) {
			$state->submit_presentation['label_marker'] = trim( (string) $control['label_marker'] );
		}
		$label = Static_Site_Importer_Form_Field_Markup::control_label( $control );
		if ( ! isset( $state->submit_presentation['label_classes'] ) && ! isset( $state->submit_presentation['label_parts'] ) && isset( $label['parts'] ) ) {
			$state->submit_presentation['label_parts'] = $label['parts'];
		}
		unset( $state->submit_presentation['label_image'] );
		if ( isset( $label['image'] ) ) {
			$state->submit_presentation['label_image'] = $label['image'];
		}
		// The provider emits every submit as a `<button>`; a retagged control
		// carries the marker the projected stylesheet excludes with its tag.
		$state->submit_presentation['source_tag']        = strtolower( trim( (string) ( $control['tag'] ?? '' ) ) );
		$state->submit_presentation['source_tag_marker'] = isset( $control['source_tag_marker'] ) && is_string( $control['source_tag_marker'] ) ? trim( $control['source_tag_marker'] ) : '';
		foreach ( self::control_icons( $state, $control_index ) as $key => $parts ) {
			if ( ! isset( $state->submit_presentation[ $key ] ) && ! empty( $parts ) ) {
				$state->submit_presentation[ $key ] = $parts;
			}
		}
		// The caption's colour is the button's own, so the source classes of
		// both the button and its caption element decide whether a state rule
		// still paints it.
		$tokens = preg_split( '/\s+/', trim( ( is_scalar( $control['class'] ?? null ) ? (string) $control['class'] : '' ) . ' ' . implode( ' ', $state->submit_presentation['label_classes'] ?? array() ) ) );
		$color  = Static_Site_Importer_Form_Presentation::native_text_color( is_array( $state->form['presentation_graph'] ?? null ) ? $state->form['presentation_graph'] : array(), $control_index, 'control', false === $tokens ? array() : $tokens );
		unset( $state->submit_presentation['text_color'] );
		if ( null !== $color ) {
			$state->submit_presentation['text_color']    = $color;
			$state->native_text_colors[ $control_index ] = array( 'control' );
		}
		$presentation_class                    = $presentation_descriptor['control_class'];
		$state->field_blocks[ $control_index ] = Static_Site_Importer_Form_Field_Markup::submit_button_block( $state->submit_text, trim( Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'submit-' . $control_index ) . ' ' . $presentation_class ), $state->submit_presentation );
	}

	/**
	 * Hook each provider option of a native radio group to its source radio, and
	 * the option list to the source row that lays the radios out, so the
	 * group's presentation reaches the editable options (radio_group_presentation()).
	 *
	 * @param array<string,mixed> $field_block Provider radio field block.
	 * @param array<int,int>      $members     Source radio control indexes, in option order.
	 */
	private static function hook_radio_options( Static_Site_Importer_Form_Plan_State $state, array &$field_block, array $members ): void {
		$row = self::radio_group_row( $state->form, $members );
		foreach ( $field_block['innerBlocks'] as &$inner ) {
			if ( 'jetpack/options' !== ( $inner['name'] ?? '' ) || count( $inner['innerBlocks'] ?? array() ) !== count( $members ) ) {
				continue;
			}
			$boxes = null === $row ? array() : self::option_box_classes( $state->form, $row, $members );
			if ( null !== $row ) {
				$inner['attrs']['className'] = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, $row );
				foreach ( $boxes as $class ) {
					$inner['attrs']['className'] .= ' ' . Static_Site_Importer_Provider_Form_Runtime_V1::OPTION_BOX_MARKER . $class;
				}
			}
			foreach ( $inner['innerBlocks'] as $position => &$option ) {
				$option['attrs']['className'] = Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $state->scope, $members[ $position ], 'option' );
				if ( ! empty( $state->controls[ $members[ $position ] ]['disabled'] ) ) {
					$option['attrs']['className'] .= ' ' . Static_Site_Importer_Provider_Form_Runtime_V1::DISABLED_CLASS;
				}
				$option['attrs'] = self::with_picture_text_color( $state, $members[ $position ], self::with_native_caption_color( $state, $members[ $position ], $state->form['controls'][ $members[ $position ] ] ?? array(), $option['attrs'] ) );
			}
			unset( $option );
			$fieldset                     = self::radio_group_fieldset( $state->form, $members );
			$state->radio_option_groups[] = array(
				'controls'     => $members,
				'row'          => $row,
				'boxed'        => array() !== $boxes,
				'fieldset'     => $fieldset,
				'fieldset_box' => null === $fieldset ? array() : self::radio_fieldset_box( $state->form, $fieldset ),
			);
		}
		unset( $inner );
	}

	/**
	 * Source classes of the element that holds each choice's label in a grid.
	 *
	 * The provider option stands for the label. A source can hold every label in
	 * an element of its own that is the grid's item and cuts off what the label
	 * draws; the runtime gives the option that element back, and the source
	 * stylesheet styles it. In a flex row the option takes the item's own size.
	 *
	 * @param array<string,mixed> $form    Producer form.
	 * @param string              $row     Layout node of the row that holds the choices.
	 * @param array<int,int>      $members Source control indexes, in option order.
	 * @return list<string> No classes when the choices have no such element, or not one alike.
	 */
	private static function option_box_classes( array $form, string $row, array $members ): array {
		$nodes = array_column( $form['layout_graph']['nodes'] ?? array(), null, 'id' );
		if ( 'grid' !== ( $nodes[ $row ]['layout']['display'] ?? null ) ) {
			return array();
		}
		$found = array();
		foreach ( $members as $index ) {
			$label = $nodes[ $nodes[ 'control-' . $index ]['parent'] ?? '' ] ?? array();
			$box   = $nodes[ $label['parent'] ?? '' ] ?? array();
			if ( 'label' !== ( $label['source']['tag'] ?? null ) || ( $box['parent'] ?? null ) !== $row || 1 !== ( $box['in_flow_children'] ?? null ) ) {
				return array();
			}
			$classes = array_filter(
				$box['source']['classes'] ?? array(),
				static fn( mixed $name ): bool => is_string( $name ) && ! str_starts_with( $name, 'blocks-engine-' ) && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $name )
			);
			sort( $classes );
			$found[ implode( ' ', $classes ) ] = $classes;
		}
		return 1 === count( $found ) ? current( $found ) : array();
	}

	/**
	 * The group options whose source hides the input behind a drawn box.
	 *
	 * @return array<int,true>
	 */
	private static function proxied_options( Static_Site_Importer_Form_Plan_State $state ): array {
		$members = array_flip( array_merge( array(), ...array_column( $state->radio_option_groups, 'controls' ) ) );
		return array_intersect_key( Static_Site_Importer_Form_Readable_Substitution::choice_proxies( $state->form['presentation_graph'] ?? array() ), $members );
	}

	/**
	 * An option's width and flex in a source flex row, where the row's item can
	 * be a wrapper around the label. The provider option takes that item's place.
	 *
	 * @param array<string,array<string,mixed>> $nodes Layout nodes by id.
	 * @return array<string,string>|null Null when the label is the item itself.
	 */
	private static function option_item_size( array $nodes, ?string $row, int $index ): ?array {
		if ( null === $row || 'flex' !== ( $nodes[ $row ]['layout']['display'] ?? null ) ) {
			return null;
		}
		$item  = $nodes[ 'control-' . $index ]['parent'] ?? null;
		$depth = 0;
		while ( is_string( $item ) && ( $nodes[ $item ]['parent'] ?? null ) !== $row && $depth < 64 ) {
			$item = $nodes[ $item ]['parent'] ?? null;
			++$depth;
		}
		if ( ! is_string( $item ) || 'label' === ( $nodes[ $item ]['source']['tag'] ?? null ) ) {
			return null;
		}
		$size = array_filter( array_intersect_key( $nodes[ $item ]['layout'] ?? array(), array_flip( array( 'width', 'flex' ) ) ), 'is_string' );
		return $size + array(
			'width' => 'auto',
			'flex'  => '0 1 auto',
		);
	}

	/**
	 * Whether the source leaves a choice's input unseen, collapsed or transparent.
	 *
	 * @param array<string,mixed> $styles Control presentation facts.
	 */
	private static function hides_choice_input( array $styles ): bool {
		$opacity = $styles['opacity'] ?? null;
		return self::is_visually_hidden_control_declaration( $styles ) || ( is_numeric( $opacity ) && 0.0 === (float) $opacity );
	}

	/**
	 * State each radio's own source box as its label's.
	 *
	 * The producer reports the painted box around one radio and its text as that
	 * control's container, at every width. The provider field stands for the
	 * whole group, and its option is the one element around a radio and its
	 * text, so the box and its responsive patches present the option. A fact the
	 * label states itself stands, except how a flex box arranges the pair: the
	 * label's own display only concerned its text.
	 *
	 * @param array<string,mixed> $graph   Presentation graph.
	 * @param array<int,int>      $members Radio control indexes of every provider radio group.
	 * @param array<string,mixed> $layout  Producer layout graph.
	 * @return array<string,mixed>
	 */
	private static function with_option_boxes( array $graph, array $members, array $layout ): array {
		$nodes    = array_column( $layout['nodes'] ?? array(), null, 'id' );
		$arranged = array();
		foreach ( array_intersect( array_column( $graph['control_containers'] ?? array(), 'index' ), $members ) as $index ) {
			$box   = $nodes[ $nodes[ 'control-' . $index ]['parent'] ?? '' ] ?? array();
			$facts = $box['layout'] ?? array();
			if ( 'label' !== ( $box['source']['tag'] ?? 'label' ) && 'flex' === ( $facts['display'] ?? null ) ) {
				$arranged[ $index ] = array(
					'display'        => 'flex',
					'flex_direction' => $facts['direction'] ?? 'row',
				) + array_intersect_key( $facts, array_flip( array( 'align_items', 'justify_content', 'gap' ) ) );
			}
		}
		foreach ( $graph['controls'] ?? array() as $key => $control ) {
			if ( isset( $arranged[ $control['index'] ] ) ) {
				$graph['controls'][ $key ]['label']['styles'] = $arranged[ $control['index'] ] + ( $control['label']['styles'] ?? array() );
			}
		}
		foreach ( $graph['variants'] ?? array() as $key => $variant ) {
			if ( 'label' === ( $variant['role'] ?? null ) && isset( $arranged[ $variant['index'] ] ) ) {
				$graph['variants'][ $key ]['style_patch'] = array_diff_key( $variant['style_patch'], $arranged[ $variant['index'] ] );
			}
		}
		$own = array();
		foreach ( $graph['controls'] ?? array() as $control ) {
			$own[ $control['index'] ] = $control['label']['styles'] ?? array();
		}
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( 'label' === ( $variant['role'] ?? null ) ) {
				$own[ $variant['index'] ] = ( $own[ $variant['index'] ] ?? array() ) + $variant['style_patch'];
			}
		}
		$boxes = array();
		foreach ( $graph['control_containers'] ?? array() as $key => $container ) {
			if ( in_array( $container['index'], $members, true ) ) {
				$boxes[ $container['index'] ] = $container;
				unset( $graph['control_containers'][ $key ] );
			}
		}
		foreach ( $graph['controls'] ?? array() as $key => $control ) {
			$box = $boxes[ $control['index'] ] ?? null;
			if ( null !== $box ) {
				$graph['controls'][ $key ]['label'] = array(
					'styles'     => ( $control['label']['styles'] ?? array() ) + $box['styles'],
					'provenance' => array_merge( $box['provenance'] ?? array(), $control['label']['provenance'] ?? array() ),
				);
			}
		}
		foreach ( $graph['variants'] ?? array() as $key => $variant ) {
			if ( 'control_container' !== ( $variant['role'] ?? null ) || ! in_array( $variant['index'], $members, true ) ) {
				continue;
			}
			$variant['role']        = 'label';
			$variant['style_patch'] = array_diff_key( $variant['style_patch'], $own[ $variant['index'] ] ?? array() );
			if ( array() === $variant['style_patch'] ) {
				unset( $graph['variants'][ $key ] );
			} else {
				$graph['variants'][ $key ] = $variant;
			}
		}
		foreach ( array( 'control_containers', 'variants' ) as $list ) {
			if ( isset( $graph[ $list ] ) ) {
				$graph[ $list ] = array_values( $graph[ $list ] );
			}
		}
		return $graph;
	}

	/**
	 * The presentation of each native radio group on its provider options.
	 *
	 * The producer reports each source radio's own facts (its control role,
	 * including paint visibility such as `opacity:0`) and the facts of the label
	 * that paints the option (its label role, with the text carrier's
	 * typography). The provider option holds the same input-then-text pair, so
	 * the control role reaches the option's native input and the label role the
	 * option itself; the row that laid the radios out lays out the option list.
	 *
	 * @return array{descriptors:array<int,array<string,mixed>>,controls:array<int,array<string,mixed>>,variants:array<int,array<string,mixed>>,control_containers:array<int,array<string,mixed>>}
	 */
	private static function radio_group_presentation( Static_Site_Importer_Form_Plan_State $state ): array {
		$out     = array(
			'descriptors'        => array(),
			'controls'           => array(),
			'variants'           => array(),
			'control_containers' => array(),
		);
		$rows    = array();
		$boxed   = array_flip( array_merge( array(), ...array_column( array_filter( $state->radio_option_groups, static fn( array $group ): bool => $group['boxed'] ), 'controls' ) ) );
		$proxied = self::proxied_options( $state );
		$graph   = self::with_option_boxes( $state->form['presentation_graph'] ?? array(), array_merge( array(), ...array_column( $state->radio_option_groups, 'controls' ) ), $state->form['layout_graph'] ?? array() );
		$graph   = Static_Site_Importer_Form_Readable_Substitution::choice_proxy_presentation( $graph, $proxied );
		foreach ( $graph['controls'] ?? array() as $row ) {
			if ( is_array( $row ) && is_int( $row['index'] ?? null ) ) {
				$rows[ $row['index'] ] = $row;
			}
		}
		$checked = array();
		$spaced  = array();
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( 'label' === ( $variant['role'] ?? null ) && self::states_option_width( $variant['style_patch'] ) ) {
				$spaced[ $variant['index'] ] = true;
			}
			if ( 'control' === ( $variant['role'] ?? null ) && 'checked' === ( $variant['condition']['state'] ?? null ) ) {
				$checked[ $variant['index'] ] = true;
			}
		}
		$nodes      = array_column( $state->form['layout_graph']['nodes'] ?? array(), null, 'id' );
		$layouts    = array_map( static fn( array $node ): mixed => $node['layout'] ?? null, $nodes );
		$properties = array_keys( Static_Site_Importer_Form_Presentation_Overlay::positioned_control_presentation_property_keys() );
		$descriptor = static fn(): array => array(
			'has_presentation'   => true,
			'control_class'      => '',
			'label_class'        => '',
			'phone_destinations' => array(),
			'destinations'       => array(),
		);
		foreach ( $state->radio_option_groups as $group ) {
			$first  = $group['controls'][0];
			$source = null === $group['row'] ? null : self::radio_control_row( $state->form, $group['controls'] );
			$list   = null === $group['row'] ? null : Static_Site_Importer_Form_Readable_Substitution::choice_row_presentation( $state, $layouts[ $group['row'] ] ?? null, $group['row'], $source );
			$box    = $group['fieldset_box'];
			if ( array() === preg_grep( '/^padding/', array_keys( $box ) ) && array() !== Static_Site_Importer_Form_Readable_Substitution::legend_spacing( $state->form, $group['fieldset'] ?? null ) ) {
				// The source legend's own padding stands for the provider's space under its legend.
				$box['padding_top'] = '0';
			}
			$gap = null === $list || empty( $group['wrapper'] ) || null === $group['fieldset'] ? null : self::caption_gap( $state->form, $group['row'] );
			if ( null !== $gap ) {
				$list['styles']['margin_top']        = $gap;
				$list['destination']['properties'][] = 'margin_top';
			}
			$container = array_merge( null === $list ? array() : $list['styles'], $box );
			foreach ( null === $source || null === $list ? array() : $graph['variants'] ?? array() as $variant ) {
				$patch = 'control_row' === ( $variant['role'] ?? null ) && $source['index'] === $variant['index'] ? array_intersect_key( $variant['style_patch'], array_flip( $list['destination']['properties'] ) ) : array();
				if ( array() !== $patch ) {
					$out['variants'][] = array_merge(
						$variant,
						array(
							'index'       => $first,
							'role'        => 'control_container',
							'style_patch' => $patch,
						)
					);
				}
			}
			if ( array() !== $container ) {
				$out['control_containers'][]  = array(
					'index'  => $first,
					'styles' => $container,
				);
				$out['descriptors'][ $first ] = $descriptor();
			}
			if ( array() !== $box ) {
				// The provider fieldset is the source fieldset: it takes the source box,
				// explicit zeros included, over the provider's own fieldset defaults.
				// The editor renders the field as one box with no fieldset.
				$field = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $first );

				$out['descriptors'][ $first ]['destinations'][] = array(
					'part'       => 'radio_fieldset',
					'role'       => 'control_container',
					'selector'   => '.' . $state->scope . ' .' . $field . '-wrap > .jetpack-field-multiple__fieldset',
					'properties' => array_keys( $box ),
					'resets'     => array(),
					'priority'   => 'important',
					'editor'     => array( 'selector' => '{scope} .' . $field . '.jetpack-field-multiple' ),
				);
			}
			if ( null !== $list ) {
				// Choices that fill their box in the source fill it through the
				// provider field, which puts its own elements in between.
				$fills  = ! empty( $group['wrapper'] ) && Static_Site_Importer_Form_Presentation::fills_its_box( $state->form['layout_graph'] ?? null, $group['row'] );
				$column = array(
					'display'        => 'flex',
					'flex-direction' => 'column',
				);
				if ( $fills ) {
					$list['destination']['resets'] = array( 'flex' => '1 1 auto' );

					$field = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $first );
					foreach ( array(
						' .' . $field . '-wrap' => array( 'selector' => '{scope} .' . $field . '.jetpack-field-multiple' ),
						' .' . $field . '-wrap > .jetpack-field-multiple__fieldset' => array( 'drop' => true ),
					) as $selector => $editor ) {
						$out['descriptors'][ $first ]['destinations'][] = array(
							'part'       => 'choice_row_fill',
							'role'       => 'control_container',
							'selector'   => '.' . $state->scope . $selector,
							'properties' => array(),
							'resets'     => $column + array( 'flex' => '1 1 auto' ),
							'priority'   => 'important',
							'editor'     => $editor,
						);
					}
				}
				$out['descriptors'][ $first ]['destinations'][] = $list['destination'];
				if ( ! empty( $group['wrapper'] ) ) {
					// The preserved row wrapper now holds the whole field: its source
					// row layout would make the field one track, so it lays out nothing.
					$wrapper = Static_Site_Importer_Form_Readable_Substitution::radio_row_wrapper_class( $state->scope, $group['row'] );

					$out['descriptors'][ $first ]['destinations'][] = array(
						'part'       => 'choice_row_wrapper',
						'role'       => 'control_container',
						'selector'   => '.' . $state->scope . ' .' . $wrapper,
						'properties' => array(),
						'resets'     => ( $fills ? $column : array( 'display' => 'block' ) ) + ( null === $gap ? array() : array( 'margin-top' => '0' ) ),
						'priority'   => 'important',
						'editor'     => array( 'selector' => '{scope} .' . $wrapper ),
					);
				}
			}
			$inline = null === $source ? array() : self::inline_option_resets( $source );
			foreach ( $group['controls'] as $index ) {
				$row = array_intersect_key( $rows[ $index ] ?? array(), array_flip( array( 'index', 'control', 'label' ) ) );
				if ( array() !== $inline && ! isset( $row['label'] ) ) {
					$row = array( 'index' => $index ) + $row + array( 'label' => array( 'styles' => array() ) );
				}
				if ( ! isset( $row['control'] ) && ! isset( $row['label'] ) ) {
					continue;
				}
				$hook                         = Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $state->scope, $index, 'option' );
				$out['descriptors'][ $index ] = $out['descriptors'][ $index ] ?? $descriptor();
				$item                         = self::option_item_size( $nodes, $group['row'], $index );
				if ( null !== $item && isset( $row['label'] ) ) {
					$row['label']['styles'] = $item + array_diff_key( $row['label']['styles'], array_flip( array( 'flex_basis', 'flex_grow', 'flex_shrink' ) ) );
				}
				if ( isset( $row['control'] ) ) {
					$input = array(
						'part'       => 'radio_option_input',
						'role'       => 'control',
						'selector'   => '.' . $state->scope . ' .' . $hook . ' > input',
						'properties' => $properties,
						'resets'     => array(),
						'priority'   => 'important',
						// The editor option renders its stand-in radio first, as the front end does.
						'editor'     => array( 'selector' => '{scope} .' . $hook . ' > input.jetpack-option__type' ),
					);
					$out['descriptors'][ $index ]['destinations'][] = isset( $proxied[ $index ] ) ? Static_Site_Importer_Form_Readable_Substitution::choice_proxy_destination( $input ) : $input;
				}
				// The option states the selection its source shows by other means
				// than the input, and the focus a hidden input cannot show.
				$option = '.' . $state->scope . ' .' . $hook;
				$states = array();
				if ( isset( $proxied[ $index ] ) && 'radio' === ( $state->form['controls'][ $index ]['type'] ?? null ) ) {
					// The provider draws its own ring over the radio, on top of the source's.
					$states[ $option . ' > input::before' ] = array( 'display' => 'none' );
				}
				$is_proxied = isset( $proxied[ $index ] );
				$pictured   = $is_proxied && isset( $row['control']['styles']['background_image'] );
				if ( $pictured && ! isset( $checked[ $index ] ) ) {
					// The picture is the same in both states, so the option marks the chosen one.
					$states[ $option . ':has(> input:checked)' ] = array( 'box-shadow' => 'inset 0 0 0 2px currentcolor' );
				} elseif ( $is_proxied && ! isset( $checked[ $index ] ) ) {
					$states[ $option . ' > input:checked' ] = array( 'background' => 'currentcolor' );
				} elseif ( Static_Site_Importer_Form_Readable_Substitution::paints_a_frame( $row['label']['styles'] ?? array() ) && self::hides_choice_input( $row['control']['styles'] ?? array() ) ) {
					$states[ $option . ':has(> input:checked)' ] = array( 'box-shadow' => 'inset 0 0 0 2px currentcolor' );
					// A box around the option can cut off a ring drawn outside of it.
					$states[ $option . ':has(> input:focus-visible)' ] = array( 'outline' => '2px solid currentcolor' ) + ( isset( $boxed[ $index ] ) ? array( 'outline-offset' => '-2px' ) : array() );
				}
				if ( $pictured && false === ( $state->form['controls'][ $index ]['choice_text_visible'] ?? null ) ) {
					// The source shows the picture alone. The text stays the option's name.
					$states[ $option ] = array( 'font-size' => '0' );
				}
				if ( ! empty( $state->form['controls'][ $index ]['choice_text_clipped'] ) && in_array( $row['label']['styles']['display'] ?? null, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true ) ) {
					// The provider prints the text in one element, which is a box of its own here.
					$states[ $option . ' > span' ] = array( 'overflow' => 'hidden' );
				}
				foreach ( $states as $selector => $resets ) {
					$out['descriptors'][ $index ]['destinations'][] = array(
						'part'       => 'choice_option_state',
						'role'       => $is_proxied ? 'control' : 'label',
						'selector'   => $selector,
						'properties' => array(),
						'resets'     => $resets,
						'priority'   => 'important',
						// The editor loads this rule too, and shows the text it edits.
						'editor'     => $selector !== $option ? array( 'drop' => true ) : array(
							'selector'   => '{scope} .' . $hook,
							'add_resets' => array( 'font-size' => 'inherit' ),
						),
					);
				}
				if ( isset( $row['label'] ) ) {
					$editor_display = match ( $row['label']['styles']['display'] ?? null ) {
						'block'                  => 'flex',
						'inline', 'inline-block' => 'inline-flex',
						default                  => null,
					};
					$out['descriptors'][ $index ]['destinations'][] = array(
						'part'       => 'radio_option',
						'role'       => 'label',
						'selector'   => '.' . $state->scope . ' .' . $hook,
						'checked'    => $option . ':has(> input:checked)',
						'properties' => array_values( array_diff( $properties, Static_Site_Importer_Form_Presentation_Overlay::choice_paint_property_keys() ) ),
						// The provider bolds every label; the source option inherits its weight.
						'resets'     => array( 'font-weight' => 'inherit' ) + ( isset( $spaced[ $index ] ) || self::states_option_width( $row['label']['styles'] ) ? array_diff_key( $inline, array( 'margin-inline-end' => true ) ) : $inline ),
						'priority'   => 'important',
						// The editor option is the option block, which carries the same class. Its
						// caption is a block, which only a flex box sets beside the input.
						'editor'     => array(
							'selector' => '{scope} .' . $hook,
							'checked'  => ! empty( $state->form['controls'][ $index ]['checked'] ),
						) + ( null === $editor_display ? array() : array( 'forced' => array( 'display' => $editor_display ) ) ),
					);
				}
				$out['controls'][] = $row;
			}
		}
		return $out;
	}

	/**
	 * The space a source row of choices keeps from the caption above it. The
	 * row's own wrapper holds the provider's whole field, caption included, so
	 * the space belongs on the option list. A width that changes it leaves it
	 * with the source's own rules.
	 *
	 * @param array<string,mixed> $form Producer form.
	 * @param string              $row  Layout node of the row.
	 */
	private static function caption_gap( array $form, string $row ): ?string {
		foreach ( $form['layout_graph']['variants'] ?? array() as $variant ) {
			if ( $row === ( $variant['node'] ?? null ) && array_intersect_key( $variant['layout_patch'] ?? array(), array( 'margin_top' => true ) ) ) {
				return null;
			}
		}
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			$margin = $row === ( $node['id'] ?? null ) ? ( $node['layout']['margin_top'] ?? null ) : null;
			if ( is_string( $margin ) && 1 === preg_match( '/^(?:\d+|\d*\.\d+)(?:px|r?em)$/D', $margin ) && 0.0 < (float) $margin ) {
				return $margin;
			}
		}
		return null;
	}

	/**
	 * The source fieldset the provider choice field stands for: the named
	 * fieldset (its legend or accessible name is the field's label) whose only
	 * controls are the group's choices. The provider renders that fieldset itself, so its box
	 * belongs on the provider fieldset (radio_fieldset_box()).
	 *
	 * @param array<string,mixed> $form    Producer form.
	 * @param array<int,int>      $members Source radio control indexes.
	 */
	private static function radio_group_fieldset( array $form, array $members ): ?string {
		$nodes    = is_array( $form['control_topology']['nodes'] ?? null ) ? $form['control_topology']['nodes'] : array();
		$parents  = array();
		$controls = array();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && is_string( $node['id'] ?? null ) ) {
				$parents[ $node['id'] ] = is_string( $node['parent'] ?? null ) ? $node['parent'] : null;
				if ( 'control' === ( $node['kind'] ?? null ) && is_int( $node['control'] ?? null ) ) {
					$controls[ $node['id'] ] = $node['control'];
				}
			}
		}
		$expected = $members;
		sort( $expected );
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || 'wrapper' !== ( $node['kind'] ?? null ) || 'fieldset' !== ( $node['tag'] ?? null ) || ( 'labelled_group' !== ( $node['fieldset_semantics'] ?? null ) && ! Static_Site_Importer_Form_Field_Markup::is_named_group( $node ) ) || ! is_string( $node['id'] ?? null ) ) {
				continue;
			}
			$held = array();
			foreach ( $controls as $id => $index ) {
				// Bounded walk: a malformed graph with a parent cycle cannot loop forever.
				for ( $ancestor = $parents[ $id ] ?? null, $depth = 0; null !== $ancestor && $depth < 64; $ancestor = $parents[ $ancestor ] ?? null, $depth++ ) {
					if ( $ancestor === $node['id'] ) {
						$held[] = $index;
						break;
					}
				}
			}
			sort( $held );
			if ( $held === $expected ) {
				return $node['id'];
			}
		}
		return null;
	}

	/**
	 * The box (margin, padding, border) the producer reports for a source
	 * fieldset, explicit zeros included: they override the provider fieldset's
	 * own defaults.
	 *
	 * @param array<string,mixed> $form     Producer form.
	 * @param string              $fieldset Layout node id of the source fieldset.
	 * @return array<string,string>
	 */
	private static function radio_fieldset_box( array $form, string $fieldset ): array {
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( ! is_array( $node ) || ( $node['id'] ?? null ) !== $fieldset || 'fieldset' !== ( $node['source']['tag'] ?? null ) ) {
				continue;
			}
			// The element's presentation states the box as authored; the layout
			// facts carry its margins and padding when no presentation was captured.
			foreach ( array( $node['presentation']['styles'] ?? null, $node['layout'] ?? null ) as $facts ) {
				$box = array();
				foreach ( is_array( $facts ) ? $facts : array() as $property => $value ) {
					if ( is_string( $property ) && is_string( $value ) && '' !== trim( $value ) && 1 === preg_match( '/^(?:margin|padding|border)(?:_[a-z_]+)?$/D', $property ) ) {
						$box[ $property ] = trim( $value );
					}
				}
				$box = array_intersect_key( $box, Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map() );
				if ( array() !== $box ) {
					return $box;
				}
			}
		}
		return array();
	}

	/**
	 * The layout node that lays out every radio of a group: the lowest node the
	 * producer's layout graph places above each radio. Each radio usually sits in
	 * its own option label, so the row is their shared ancestor, not a parent.
	 *
	 * @param array<string,mixed> $form    Producer form.
	 * @param array<int,int>      $members Source radio control indexes.
	 */
	private static function radio_group_row( array $form, array $members ): ?string {
		$parents = array();
		// The layout graph leaves out elements with no layout of their own. The
		// topology names every one by the same id, but only a row the producer
		// reports is known to set its choices side by side.
		$graph = null === self::radio_control_row( $form, $members ) ? 'layout_graph' : 'control_topology';
		foreach ( $form[ $graph ]['nodes'] ?? array() as $node ) {
			if ( is_array( $node ) && is_string( $node['id'] ?? null ) ) {
				$parents[ $node['id'] ] = is_string( $node['parent'] ?? null ) ? $node['parent'] : null;
			}
		}
		$shared = null;
		foreach ( $members as $index ) {
			$id = 'control-' . $index;
			if ( ! array_key_exists( $id, $parents ) ) {
				return null;
			}
			$chain = array();
			// Bounded walk: a malformed graph with a parent cycle cannot loop forever.
			for ( $ancestor = $parents[ $id ], $depth = 0; null !== $ancestor && $depth < 64; $ancestor = $parents[ $ancestor ] ?? null, $depth++ ) {
				$chain[] = $ancestor;
			}
			$shared = null === $shared ? $chain : array_values( array_intersect( $shared, $chain ) );
		}
		return is_array( $shared ) && isset( $shared[0] ) && 'form' !== $shared[0] ? $shared[0] : null;
	}

	/**
	 * The source row the producer reports around exactly a group's radios, when
	 * it can set them side by side. A stacked row is the provider's own default,
	 * and stays so where the source can stack the choices under a condition the
	 * overlay cannot state.
	 *
	 * @param array<string,mixed> $form    Producer form.
	 * @param array<int,int>      $members Source radio control indexes.
	 * @return array<string,mixed>|null
	 */
	private static function radio_control_row( array $form, array $members ): ?array {
		foreach ( $form['presentation_graph']['control_rows'] ?? array() as $row ) {
			if ( array_column( $row['members'], 'index' ) === $members ) {
				return 'stacked' === ( $row['flow'] ?? null ) || self::row_loses_a_layout( $form['presentation_graph']['variants'] ?? array(), $row['index'], $members ) ? null : $row;
			}
		}
		return null;
	}

	/**
	 * Whether the overlay drops a conditional fact that decides if a source row's
	 * choices share a line: any the producer reports for the row or its items, or
	 * a display that takes a choice off the line.
	 *
	 * @param array<int,array<string,mixed>> $variants Conditional facts.
	 * @param int                            $row      Source row index.
	 * @param array<int,int>                 $members  Source radio control indexes.
	 */
	private static function row_loses_a_layout( array $variants, int $row, array $members ): bool {
		foreach ( $variants as $variant ) {
			$applies = match ( $variant['role'] ?? null ) {
				'control_row', 'control_row_item' => $row === $variant['index'],
				'label', 'control'                => in_array( $variant['index'], $members, true ) && ! str_starts_with( (string) ( $variant['style_patch']['display'] ?? 'inline' ), 'inline' ),
				default                           => false,
			};
			if ( $applies && ! Static_Site_Importer_Form_Presentation_Overlay::emits_condition( $variant['condition'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a source choice states its own width or margins, which an added
	 * space between two choices would break.
	 *
	 * @param array<string,mixed> $styles Label facts.
	 */
	private static function states_option_width( array $styles ): bool {
		return array() !== preg_grep( '/^(?:margin|width|min_width)/', array_keys( $styles ) );
	}

	/**
	 * The provider makes each option a box on a line of its own. An inline
	 * source choice shares its line; the option keeps arranging its own input and
	 * caption. The provider's markup drops the space between two inline choices,
	 * so it is stated here, except where the source sizes or spaces the choice
	 * itself (see the caller).
	 *
	 * @param array<string,mixed> $row Source row (radio_control_row()).
	 * @return array<string,string>
	 */
	private static function inline_option_resets( array $row ): array {
		if ( ! isset( $row['flow'] ) ) {
			// A flex or grid row makes its choices boxes. Where a width drops
			// that layout, a label or input is inline again.
			foreach ( $row['members'] as $member ) {
				if ( 1 !== preg_match( '/(?:^| > )(?:label|input)(?::[^ >]*)?$/D', $member['source_selector'] ) ) {
					return array();
				}
			}
		}
		return array( 'display' => 'inline-flex' ) + ( isset( $row['flow'] ) ? array( 'margin-inline-end' => '0.25em' ) : array() );
	}

	/**
	 * Save a visible field caption's unconditional colour on the block that
	 * shows it: the field's `jetpack/label`, or a standalone checkbox's
	 * `jetpack/option`.
	 *
	 * @param array<string,mixed> $field_block Provider field block.
	 * @return array<string,mixed>
	 */
	private static function with_native_label_color( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $control, array $field_block ): array {
		foreach ( $field_block['innerBlocks'] ?? array() as $offset => $inner_block ) {
			if ( ! in_array( $inner_block['name'] ?? '', array( 'jetpack/label', 'jetpack/option' ), true ) || false === ( $inner_block['attrs']['metadata']['blockVisibility'] ?? null ) ) {
				continue;
			}
			$field_block['innerBlocks'][ $offset ]['attrs'] = self::with_native_caption_color( $state, $control_index, $control, $inner_block['attrs'] ?? array() );
		}
		return $field_block;
	}

	/**
	 * Save a source label's unconditional colour on the provider block that
	 * shows its text, so the editor's colour control owns it, and record that
	 * the overlay no longer states it (Form_Presentation::native_text_color()).
	 *
	 * @param array<string,mixed> $control Source control the label names.
	 * @param array<string,mixed> $attrs   Provider block attributes.
	 * @return array<string,mixed>
	 */
	private static function with_native_caption_color( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $control, array $attrs ): array {
		$tokens = preg_split( '/\s+/', trim( (string) ( is_scalar( $control['label_class'] ?? null ) ? $control['label_class'] : '' ) ) );
		$color  = Static_Site_Importer_Form_Presentation::native_text_color( is_array( $state->form['presentation_graph'] ?? null ) ? $state->form['presentation_graph'] : array(), $control_index, 'label', false === $tokens ? array() : $tokens );
		if ( null === $color ) {
			return $attrs;
		}
		$state->native_text_colors[ $control_index ][] = 'label';
		return Static_Site_Importer_Form_Presentation::with_text_color( $state->palette, $attrs, $color );
	}

	/**
	 * Save the colour of a choice's picture on an option whose source shows the
	 * picture alone. That text has no colour of its own to read in the editor,
	 * which shows it on the box the picture is drawn on.
	 *
	 * @param array<string,mixed> $attrs Provider option attributes.
	 * @return array<string,mixed>
	 */
	private static function with_picture_text_color( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $attrs ): array {
		if ( false !== ( $state->form['controls'][ $control_index ]['choice_text_visible'] ?? null ) || isset( $attrs['textColor'] ) || isset( $attrs['style']['color']['text'] ) ) {
			return $attrs;
		}
		$rows   = array_column( $state->form['presentation_graph']['controls'] ?? array(), null, 'index' );
		$markup = $rows[ $control_index ]['control_proxy']['glyph']['markup'] ?? null;
		preg_match_all( '/\s(?:fill|stroke)="(?!none")([^"]*)"/i', is_string( $markup ) ? $markup : '', $paints );
		$colors = array_unique( array_map( 'strtolower', $paints[1] ) );
		// A picture in several colours names none for the text.
		return 1 === count( $colors ) && preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/D', $colors[0] )
			? Static_Site_Importer_Form_Presentation::with_text_color( $state->palette, $attrs, $colors[0] )
			: $attrs;
	}

	/**
	 * Save a country-selector phone field's unconditional text colour on its
	 * `jetpack/phone-input` block, and record that the overlay no longer states
	 * it (Form_Presentation::native_text_color()).
	 *
	 * Jetpack renders that block's colour setting on the phone shell, and the
	 * shell's country trigger and number input inherit it, so the editor's
	 * colour control repaints the whole field, prefix included.
	 *
	 * No source class is offered for the interaction-state test: every phone
	 * destination states its paint with `!important` and receives no state
	 * patch, so a source `:hover`/`:focus` colour never painted the imported
	 * field, and an inline colour outranks it exactly as the overlay did.
	 *
	 * @param array<string,mixed> $field_block Provider field block.
	 * @return array<string,mixed>
	 */
	private static function with_native_phone_color( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $field_block ): array {
		$color = Static_Site_Importer_Form_Presentation::native_text_color( is_array( $state->form['presentation_graph'] ?? null ) ? $state->form['presentation_graph'] : array(), $control_index, 'control', array() );
		if ( null === $color ) {
			return $field_block;
		}
		foreach ( $field_block['innerBlocks'] ?? array() as $offset => $inner_block ) {
			if ( 'jetpack/phone-input' !== ( $inner_block['name'] ?? '' ) ) {
				continue;
			}
			$field_block['innerBlocks'][ $offset ]['attrs'] = Static_Site_Importer_Form_Presentation::with_text_color( $state->palette, $inner_block['attrs'] ?? array(), $color );
			$state->native_text_colors[ $control_index ][]  = 'control';
		}
		return $field_block;
	}

	/** Whether a control variant owns any border property, so inline block styles cannot mask it. */
	private static function control_has_responsive_border( array $variants, int $control_index ): bool {
		foreach ( $variants as $variant ) {
			if ( ! is_array( $variant ) || ( $variant['index'] ?? null ) !== $control_index || 'control' !== ( $variant['role'] ?? null ) || ! is_array( $variant['style_patch'] ?? null ) ) {
				continue;
			}
			foreach ( array_keys( $variant['style_patch'] ) as $property ) {
				if ( 'border' === $property || str_starts_with( (string) $property, 'border_' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Build a provider field block and carry its source class, layout hook, help and choice tokens. */
	private static function map_field_control( Static_Site_Importer_Form_Plan_State $state, int $control_index, array $control, string $tag, string $type, array $presentation_descriptor, bool $choice_box ): void {
		$control_phone_destinations = $presentation_descriptor['phone_destinations'];
		$field_block                = Static_Site_Importer_Form_Field_Markup::field_block_from_control(
			$tag,
			$type,
			$control,
			empty( $control_phone_destinations ) ? $presentation_descriptor['control_class'] : '',
			// A radio group's caption is its legend; the first option's label
			// presentation paints that option (radio_group_presentation()).
			isset( $control['radio_members'] ) ? '' : ( $choice_box && '' !== $presentation_descriptor['label_class'] ? 'ssi-source-choice-label--' . $presentation_descriptor['label_class'] : $presentation_descriptor['label_class'] ),
			$state->control_presentations[ $control_index ]['control']['styles'] ?? array(),
			self::control_has_responsive_border( $state->form['presentation_graph']['variants'] ?? array(), $control_index )
		);
		if ( null === $field_block ) {
			if ( 'radio' === $type ) {
				$state->control_attribute_losses[] = array(
					'dimension'     => 'control',
					'reason_code'   => 'radio_group_without_options',
					'control_index' => $control_index,
				);
			}
			$state->skipped[] = '' !== $type ? $type : $tag;
			// No provider field exists for this control type. That is an explicit
			// owner handoff, never a silent removal or downgrade.
			$state->record_handoff( $control_index, 'control_type:' . ( '' !== $type ? $type : $tag ) );
			return;
		}
		if ( ! empty( $control_phone_destinations ) ) {
			foreach ( $field_block['innerBlocks'] as &$inner_block ) {
				if ( 'jetpack/phone-input' === ( $inner_block['name'] ?? '' ) ) {
					$inner_block['attrs']['className'] = trim( (string) ( $inner_block['attrs']['className'] ?? '' ) . ' ' . implode( ' ', array_column( $control_phone_destinations, 'class' ) ) );
				}
			}
			unset( $inner_block );
			$field_block = self::with_native_phone_color( $state, $control_index, $field_block );
		}
		// A standalone checkbox's option states its own caption even when the
		// source label wraps the input.
		if ( 'jetpack/field-checkbox' === $field_block['name'] || ( ! $choice_box && ! isset( $control['radio_members'] ) && ! Static_Site_Importer_Form_Presentation_Descriptor::source_label_wraps_control( $state->form, $control_index ) ) ) {
			$field_block = self::with_native_label_color( $state, $control_index, $control, $field_block );
		}
		foreach ( $field_block['losses'] ?? array() as $loss ) {
			$state->control_attribute_losses[] = $loss + array( 'control_index' => $control_index );
		}
		unset( $field_block['losses'] );
		if ( isset( $control['radio_members'] ) && is_array( $control['radio_members'] ) ) {
			self::hook_radio_options( $state, $field_block, array_values( $control['radio_members'] ) );
		}

		$source_class = isset( $control['class'] ) && is_scalar( $control['class'] ) ? trim( (string) $control['class'] ) : '';
		$opacity      = $state->control_presentations[ $control_index ]['control']['styles']['opacity'] ?? null;
		if ( isset( $control['radio_members'] ) && is_numeric( $opacity ) && 0.0 === (float) $opacity ) {
			// A transparent radio sits behind its drawn choice. The option styles
			// already state that; on the field, the class would hide the whole
			// question in the editor.
			$source_class = '';
		}
		$has_provider_input                = (bool) array_filter( $field_block['innerBlocks'] ?? array(), static fn ( array $block ): bool => in_array( $block['name'] ?? '', array( 'jetpack/input', 'jetpack/phone-input' ), true ) );
		$field_source_class                = $has_provider_input ? '' : $source_class;
		$layout_hook                       = Static_Site_Importer_Form_Presentation::layout_node_class( $state->scope, 'control-' . $control_index );
		$help_classes                      = isset( $field_block['attrs']['helpText'] ) ? Static_Site_Importer_Form_Field_Markup::help_class_markers( $state->form, $control ) : '';
		$field_block['attrs']['className'] = trim( $field_source_class . ' ' . $layout_hook . ' ' . $help_classes );
		if ( 'jetpack/field-select' === ( $field_block['name'] ?? '' ) ) {
			// A provider select whose own options would submit something else
			// carries the source's option values and selected state through the
			// runtime's persisted choice token, so a submitted choice is the
			// value the source would have submitted.
			$choice_token = '';
			if ( ! Static_Site_Importer_Form_Field_Markup::provider_renders_choices( $control['options'], $field_block['attrs'] ) ) {
				$choice_token = Static_Site_Importer_Provider_Form_Runtime_V1::choice_token( $control['options'] );
				if ( '' === $choice_token && self::options_carry_values( $control['options'] ?? null ) ) {
					$state->control_attribute_losses[] = array(
						'dimension'     => 'control',
						'reason_code'   => 'unsupported_control_attribute',
						'attribute'     => 'choice_values',
						'control_index' => $control_index,
					);
				}
			}
			if ( '' !== $choice_token ) {
				$field_block['attrs']['className'] .= ' ' . $choice_token;
			}
		}
		// Jetpack replaces a date field's class with `jp-contact-form-date`
		// before deriving wrap classes, so the field-level layout hook never
		// reaches the shell. Keep that hook on the inner input, which Jetpack
		// still copies onto the wrap after the replacement.
		if ( 'jetpack/field-date' === ( $field_block['name'] ?? '' ) ) {
			foreach ( $field_block['innerBlocks'] as &$inner_block ) {
				if ( 'jetpack/input' === ( $inner_block['name'] ?? '' ) ) {
					$inner_block['attrs']['className'] = trim( (string) ( $inner_block['attrs']['className'] ?? '' ) . ' ' . $layout_hook );
				}
			}
			unset( $inner_block );
		}
		$country_triggers = 'jetpack/field-telephone' === ( $field_block['name'] ?? '' ) ? Static_Site_Importer_Form_Field_Markup::country_triggers( $state->controls, $control_index ) : array();
		if ( array() !== $country_triggers ) {
			$country_trigger      = $country_triggers[0];
			$field_block['attrs'] = Static_Site_Importer_Form_Field_Markup::with_country_selector( $field_block['attrs'], $state->controls[ $country_trigger ] );
			// A field with a default country shows its flag from the start.
			$icon = isset( $field_block['attrs']['default'] ) ? null : Static_Site_Importer_Jetpack_Form_Presentation::phone_country_icon( is_array( $state->form['presentation_graph'] ?? null ) ? $state->form['presentation_graph'] : array(), $country_trigger );
			$hook = array_values( array_filter( array_column( $control_phone_destinations, 'class' ), static fn( string $class_name ): bool => str_ends_with( $class_name, '-destination-prefix' ) ) );
			if ( null !== $icon && array() !== $hook ) {
				$state->phone_country_icons[ $hook[0] ] = array(
					'trigger' => $country_trigger,
					'icon'    => $icon,
				);
			}
		}
		$state->field_blocks[ $control_index ] = $field_block;
		$state->mapped_types[]                 = $field_block['name'];
		$state->record_mapped( $control_index, $field_block['name'] );
	}

	/**
	 * Whether captured select options carry values or selected states worth preserving.
	 *
	 * @param mixed $options Captured select options.
	 * @return bool
	 */
	private static function options_carry_values( mixed $options ): bool {
		if ( ! is_array( $options ) ) {
			return false;
		}
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$value = isset( $option['value'] ) && is_scalar( $option['value'] ) ? trim( (string) $option['value'] ) : '';
			$label = isset( $option['label'] ) && is_scalar( $option['label'] ) ? trim( (string) $option['label'] ) : '';
			if ( '' !== $value && $value !== $label ) {
				return true;
			}
			if ( ! empty( $option['selected'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Derive the canonical provider target map and the editor target map.
	 *
	 * @return array{target:array<string,mixed>,editor:array<string,mixed>}
	 */
	private static function target_maps( Static_Site_Importer_Form_Plan_State $state, array $overlay_form ): array {
		// The declared part of every target and destination drives the editor
		// derivation only; the canonical map that is validated, compiled, and
		// recorded carries none.
		$part_map           = Static_Site_Importer_Jetpack_Form_Presentation::provider_layout_target_map( $overlay_form, $state->scope, $state->presentation_descriptors );
		$target_map         = Static_Site_Importer_Form_Presentation_Descriptor::without_parts( $part_map );
		$presentation_graph = is_array( $overlay_form['presentation_graph'] ?? null ) ? $overlay_form['presentation_graph'] : array();
		// The editor sizes a textarea from its resolved policy; a control whose
		// presentation row the overlay withdrew has no editor box to size.
		$editor_textareas = array();
		foreach ( is_array( $presentation_graph['controls'] ?? null ) ? $presentation_graph['controls'] : array() as $row ) {
			if ( is_array( $row ) && is_int( $row['index'] ?? null ) && is_array( $row['control']['styles'] ?? null ) && isset( $state->textareas[ $row['index'] ] ) ) {
				$editor_textareas[ $row['index'] ] = $state->textareas[ $row['index'] ];
			}
		}
		return array(
			'target' => $target_map,
			'editor' => Static_Site_Importer_Jetpack_Form_Descriptor::editor_layout_target_map( $part_map, $state->scope, $editor_textareas ),
		);
	}

	/** The mapped report row: fields, submit, layout receipt, target map, overlay CSS and visual state. */
	private static function mapped_report_row( Static_Site_Importer_Form_Plan_State $state, bool $available, array $target_map, array $overlay ): array {
		$readiness = self::runtime_readiness( $state, $available );
		$row       = array(
			'selector'                    => $state->selector,
			'source_path'                 => $state->source_path,
			'provider'                    => self::PROVIDER_ID,
			'block_name'                  => 'jetpack/contact-form',
			'status'                      => 'mapped',
			'field_count'                 => count( $state->mapped_types ),
			'field_blocks'                => $state->mapped_types,
			'skipped_types'               => array_values( array_unique( array_filter( $state->skipped ) ) ),
			'submit_text'                 => $state->submit_text,
			'runtime_mapped'              => true,
			'runtime_carried'             => $available,
			// The form-materialization contract surfaces: every control decided,
			// the recipient named, and the runtime capability proven.
			'field_contract'              => array_values( self::contract_rows_in_source_order( $state->field_contract ) ),
			'handoff_items'               => $state->handoff_items,
			'recipient'                   => $state->recipient,
			// The provider's own confirmation surface, shown only after it accepts a submission.
			'success_selector'            => '.contact-form-submission',
			'runtime_readiness'           => $readiness,
			'complete'                    => $available && 'ready' === $readiness['status'],
			'block_markup'                => '',
			'computed_layout_receipt'     => $state->layout['receipt'],
			'provider_layout_target_map'  => $target_map,
			'provider_layout_overlay_css' => $overlay['overlay'],
		);
		if ( ! empty( $state->unsupported_capabilities ) ) {
			$row['unsupported_capabilities'] = $state->unsupported_capabilities;
		}
		return $row;
	}

	/**
	 * The recovered recipient, or the explicit handoff when none was recovered.
	 *
	 * A recipient is recovered only from the source's own facts (its mailto
	 * action). Without one, the provider's own fallback (the site admin's
	 * address) must not be inherited silently: the row carries an explicit
	 * owner-handoff item naming the missing fact.
	 *
	 * @param array<string,mixed>                  $form_attrs Provider contact-form attributes.
	 * @param Static_Site_Importer_Form_Plan_State $state      Plan state.
	 * @return array{status:string,value?:string,reason_code?:string}
	 */
	private static function form_recipient( array $form_attrs, Static_Site_Importer_Form_Plan_State $state ): array {
		$recipient = isset( $form_attrs['to'] ) && is_string( $form_attrs['to'] ) && '' !== trim( $form_attrs['to'] ) ? trim( $form_attrs['to'] ) : '';
		if ( '' !== $recipient ) {
			return array(
				'status' => 'recovered',
				'value'  => $recipient,
			);
		}
		$state->handoff_items[] = array(
			'kind'        => 'recipient',
			'reason_code' => 'no_recovered_recipient',
			'selector'    => $state->selector,
			'source_path' => $state->source_path,
			'message'     => 'No recipient or submission backend was recovered from the source form. Mail delivery is unset until the owner sets a recipient; the provider will not silently inherit one.',
		);
		return array(
			'status'      => 'handoff',
			'reason_code' => 'no_recovered_recipient',
		);
	}

	/**
	 * Prove the provider blocks this form materializes are registered.
	 *
	 * A form is ready only when every provider block type it uses is registered
	 * in this runtime; a saved field whose block type is unregistered would not
	 * render. Core blocks the provider composes (buttons, text) are not provider
	 * capabilities and are not checked here.
	 *
	 * @param Static_Site_Importer_Form_Plan_State $state     Plan state.
	 * @param bool                                 $available Whether the provider runtime is active.
	 * @return array{status:string,reason_code:string,required_block_types:array<int,string>,unregistered_block_types:array<int,string>}
	 */
	private static function runtime_readiness( Static_Site_Importer_Form_Plan_State $state, bool $available ): array {
		$used = array( 'jetpack/contact-form' );
		foreach ( $state->field_blocks as $block ) {
			self::collect_provider_blocks( $block, $used );
		}
		$used         = array_values( array_unique( $used ) );
		$unregistered = array();
		if ( class_exists( 'WP_Block_Type_Registry' ) ) {
			$registry = WP_Block_Type_Registry::get_instance();
			foreach ( $used as $block_name ) {
				if ( ! $registry->is_registered( $block_name ) ) {
					$unregistered[] = $block_name;
				}
			}
		}
		if ( ! $available ) {
			return array(
				'status'                   => 'missing_capability',
				'reason_code'              => 'provider_unavailable',
				'required_block_types'     => $used,
				'unregistered_block_types' => $unregistered,
			);
		}
		return array(
			'status'                   => empty( $unregistered ) ? 'ready' : 'missing_capability',
			'reason_code'              => empty( $unregistered ) ? '' : 'provider_blocks_not_registered',
			'required_block_types'     => $used,
			'unregistered_block_types' => $unregistered,
		);
	}

	/**
	 * Collect the provider block names one emitted field block tree uses.
	 *
	 * @param mixed             $block Emitted field block tree.
	 * @param array<int,string> $used  Provider block names collected so far.
	 */
	private static function collect_provider_blocks( mixed $block, array &$used ): void {
		if ( ! is_array( $block ) ) {
			return;
		}
		$name = $block['name'] ?? '';
		if ( is_string( $name ) && str_starts_with( $name, 'jetpack/' ) && ! in_array( $name, $used, true ) ) {
			$used[] = $name;
		}
		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $inner ) {
			self::collect_provider_blocks( $inner, $used );
		}
	}

	/**
	 * The per-control contract decisions in source control order.
	 *
	 * @param array<int,array<string,mixed>> $field_contract Contract decisions keyed by control index.
	 * @return array<int,array<string,mixed>>
	 */
	private static function contract_rows_in_source_order( array $field_contract ): array {
		$rows = $field_contract;
		ksort( $rows );
		return $rows;
	}

	/** Build the skipped mapping plan for a form the provider cannot represent. */
	private static function skipped_plan( array $form, string $selector, string $source_path, string $reason, array $extra = array() ): Static_Site_Importer_Form_Mapping_Plan {
		return Static_Site_Importer_Form_Mapping_Plan::skipped(
			$form,
			array_merge(
				array(
					'selector'       => $selector,
					'source_path'    => $source_path,
					'provider'       => self::PROVIDER_ID,
					'block_name'     => 'jetpack/contact-form',
					'status'         => 'skipped',
					'reason'         => $reason,
					'runtime_mapped' => false,
					'complete'       => false,
				),
				$extra
			)
		);
	}

	/**
	 * Split a button control's captured inline SVGs by the producer's label side.
	 *
	 * The producer captures every drawable inline SVG descendant of a control
	 * as a bounded visual part (see the presentation graph's `visual_parts`,
	 * the same capture the empty-country visual state consumes). A submit or
	 * plain button with an authored inline icon therefore arrives with that
	 * icon attached to its control index, while the control only carries the
	 * button text — so the icon, and the authored gap beside it, would vanish.
	 * Only parts that pass the portable inline-SVG admission and the same
	 * bounded sizes the producer enforced are carried, in source order.
	 *
	 * Each part is emitted as inert markup (see
	 * Static_Site_Importer_Provider_Form_Runtime_V1::sanitized_inline_svg());
	 * a part that is sanitized or dropped is recorded as a control loss.
	 *
	 * @param Static_Site_Importer_Form_Plan_State $state         Form plan state.
	 * @param int                                  $control_index Button control index.
	 * @return array<string,array<int,string>> Validated SVGs per side, source order.
	 */
	private static function control_icons( Static_Site_Importer_Form_Plan_State $state, int $control_index ): array {
		$form  = $state->form;
		$parts = is_array( $form['presentation_graph']['visual_parts'] ?? null ) ? $form['presentation_graph']['visual_parts'] : array();
		$owned = array();
		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) || ( $part['index'] ?? null ) !== $control_index || 'inline_svg' !== ( $part['kind'] ?? null ) ) {
				continue;
			}
			$id = is_string( $part['id'] ?? null ) ? $part['id'] : '';
			if ( '' === $id || isset( $owned[ $id ] ) || ! preg_match( '/-svg-([0-9]{1,3})$/D', $id, $ordinal ) ) {
				continue;
			}
			$markup = is_string( $part['markup'] ?? null ) ? trim( $part['markup'] ) : '';
			$clean  = '' !== $markup && strlen( $markup ) <= 12288 ? Static_Site_Importer_Provider_Form_Runtime_V1::sanitized_inline_svg( $markup ) : null;
			if ( null === $clean ) {
				if ( '' !== $markup ) {
					// Saved markup carries only inert, portable SVG; the icon is a reported loss.
					$state->control_attribute_losses[] = array(
						'dimension'     => 'control',
						'reason_code'   => 'inline_svg_icon_dropped',
						'attribute'     => 'icon',
						'control_index' => $control_index,
					);
				}
				continue;
			}
			if ( $clean !== $markup ) {
				$state->control_attribute_losses[] = array(
					'dimension'     => 'control',
					'reason_code'   => 'inline_svg_icon_sanitized',
					'attribute'     => 'icon',
					'control_index' => $control_index,
				);
			}
			$markup = $clean;
			$side   = $part['label_side'] ?? null;
			if ( ! in_array( $side, array( 'before', 'after' ), true ) ) {
				continue;
			}
			$owned[ (int) $ordinal[1] ] = array(
				'side'   => $side,
				'markup' => $markup,
			);
		}
		ksort( $owned );
		$owned = array_values( $owned );
		// Icon-font glyphs the producer reports on the control itself: empty
		// elements whose class rules paint the icon.
		$control = $state->controls[ $control_index ] ?? array();
		foreach ( is_array( $control['icon_glyphs'] ?? null ) ? $control['icon_glyphs'] : array() as $glyph ) {
			$markup = is_array( $glyph ) ? Static_Site_Importer_Provider_Form_Runtime_V1::icon_glyph_markup( $glyph['tag'] ?? null, $glyph['classes'] ?? null ) : null;
			if ( null !== $markup && in_array( $glyph['side'] ?? null, array( 'before', 'after' ), true ) ) {
				$owned[] = array(
					'side'   => $glyph['side'],
					'markup' => $markup,
				);
			}
		}
		$icons = array(
			'icon'       => array(),
			'icon_after' => array(),
		);
		foreach ( array_slice( $owned, 0, 4 ) as $part ) {
			$icons[ 'before' === $part['side'] ? 'icon' : 'icon_after' ][] = $part['markup'];
		}
		return $icons;
	}

	/**
	 * Pair only a producer-linked visible choice trigger with its native select in
	 * the same field shell. The carrier is suppressed only after the trigger can
	 * stand in for the complete option list as a provider select.
	 *
	 * @return array<int,int> Trigger index to carrier index.
	 */
	private static function linked_choice_pairs( array $controls, array $form ): array {
		$parents = array();
		foreach ( $form['control_topology']['nodes'] ?? array() as $node ) {
			if ( is_array( $node ) && 'control' === ( $node['kind'] ?? null ) && is_int( $node['control'] ?? null ) ) {
				$parents[ $node['control'] ] = $node['parent'] ?? null;
			}
		}
		$pairs = array();
		$used  = array();
		foreach ( $controls as $index => $trigger ) {
			if ( ! is_array( $trigger ) || 'button' !== ( $trigger['tag'] ?? null ) || 'combobox' !== ( $trigger['role'] ?? null ) || ! is_string( $trigger['choice_source_selector'] ?? null ) || '' === trim( $trigger['choice_source_selector'] ) || ! isset( $parents[ $index ] ) ) {
				continue;
			}
			$carrier_index = $index + 1;
			$carrier       = $controls[ $carrier_index ] ?? null;
			if ( ! is_array( $carrier ) || 'select' !== ( $carrier['tag'] ?? null ) || ( $carrier['selector'] ?? null ) !== $trigger['choice_source_selector'] || ( $parents[ $carrier_index ] ?? null ) !== $parents[ $index ] || isset( $used[ $carrier_index ] ) || empty( $carrier['options'] ) || ! isset( $trigger['options'] ) || self::unselected_options( $carrier['options'] ) !== self::unselected_options( $trigger['options'] ) ) {
				continue;
			}
			$pairs[ $index ]        = $carrier_index;
			$used[ $carrier_index ] = true;
		}
		return $pairs;
	}

	/**
	 * A choice list without its selection. A hidden carrier with no authored
	 * selection reports its first option as selected; its trigger does not.
	 *
	 * @param array<int,mixed> $options Producer option rows.
	 * @return array<int,mixed>
	 */
	private static function unselected_options( array $options ): array {
		return array_map( static fn( $option ) => is_array( $option ) ? array_diff_key( $option, array( 'selected' => true ) ) : $option, $options );
	}

	/**
	 * The carrier's options with the selection its visible trigger shows: the
	 * option the trigger names, or the trigger's own text as an unanswered prompt,
	 * blank when the trigger shows nothing.
	 *
	 * @param array<int,mixed>    $options Carrier option rows.
	 * @param array<string,mixed> $trigger Visible choice trigger.
	 * @return array<int,mixed>
	 */
	private static function shown_choice_options( array $options, array $trigger ): array {
		// `text` is the accessible name; the producer adds `visible_text` when the trigger shows something else.
		$text = $trigger['visible_text'] ?? $trigger['text'] ?? '';
		$text = is_string( $text ) ? trim( $text ) : '';
		// An empty `visible_text` is a trigger that shows nothing, so its prompt is blank.
		$blank = '' === $text && isset( $trigger['visible_text'] );
		if ( ( '' === $text && ! $blank ) || array() !== array_filter( $trigger['options'], static fn( $option ): bool => is_array( $option ) && ! empty( $option['selected'] ) ) ) {
			return $options;
		}
		$options = self::unselected_options( $options );
		$shown   = $blank ? false : array_search( $text, array_map( static fn( $option ): string => is_array( $option ) ? trim( (string) ( $option['label'] ?? '' ) ) : '', $options ), true );
		if ( false !== $shown ) {
			$options[ $shown ]['selected'] = true;
			return $options;
		}
		array_unshift(
			$options,
			array(
				'label'       => $text,
				'value'       => '',
				'selected'    => true,
				'placeholder' => true,
			)
		);
		return $options;
	}

	/**
	 * Drop source visually-hidden presentation before provider destinations are built.
	 *
	 * A source hides its native input (absolute or fixed, a 1px-or-smaller box, and
	 * either a collapsing clip or a -1px margin) because a sibling paints the visible
	 * box. The provider emits its own native control and does not reproduce that
	 * sibling, so those declarations would hide the only remaining control. Detection
	 * reads declared styles only; a measured box is not evidence. Label roles stay.
	 *
	 * An option of a provider choice group keeps its place under the source row,
	 * so the row still lays the options out. It also stays hidden when its label
	 * paints the choice itself: the provider option takes that label's paint.
	 *
	 * @param array<string,mixed> $form     Provider form manifest row.
	 * @param array<int,mixed>    $controls Normalized controls list.
	 * @return array{form:array<string,mixed>,controls:array<int,mixed>}
	 */
	private static function release_visually_hidden_native_controls( array $form, array $controls ): array {
		$hidden      = array();
		$base_styles = array();
		foreach ( $form['presentation_graph']['controls'] ?? array() as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['index'] ?? null ) || ! is_array( $row['control']['styles'] ?? null ) ) {
				continue;
			}
			$base_styles[ $row['index'] ] = $row['control']['styles'];
			if ( self::is_visually_hidden_control_declaration( $row['control']['styles'] ) ) {
				$hidden[ $row['index'] ] = true;
			}
		}
		foreach ( $form['presentation_graph']['variants'] ?? array() as $variant ) {
			if ( ! is_array( $variant ) || 'control' !== ( $variant['role'] ?? null ) || ! is_int( $variant['index'] ?? null ) || ! is_array( $variant['style_patch'] ?? null ) ) {
				continue;
			}
			$styles = array_replace( $base_styles[ $variant['index'] ] ?? array(), $variant['style_patch'] );
			if ( self::is_visually_hidden_control_declaration( $styles ) ) {
				$hidden[ $variant['index'] ] = true;
			}
		}
		if ( empty( $hidden ) ) {
			return array(
				'form'     => $form,
				'controls' => $controls,
			);
		}
		$options = array();
		foreach ( Static_Site_Importer_Form_Field_Markup::labelled_radio_groups( $form, $controls )['groups'] as $group ) {
			$options += array_flip( $group['radio_members'] );
		}
		$painted = array();
		foreach ( $form['presentation_graph']['controls'] ?? array() as $row ) {
			if ( isset( $row['index'], $options[ $row['index'] ] ) && ! isset( $row['control_proxy'] ) && Static_Site_Importer_Form_Readable_Substitution::paints_a_frame( $row['label']['styles'] ?? array() ) ) {
				$painted[ $row['index'] ] = true;
			}
		}
		foreach ( array_keys( $hidden ) as $index ) {
			if ( isset( $controls[ $index ] ) && is_array( $controls[ $index ] ) ) {
				unset( $controls[ $index ]['class'] );
			}
			if ( isset( $form['controls'][ $index ] ) && is_array( $form['controls'][ $index ] ) ) {
				unset( $form['controls'][ $index ]['class'] );
			}
		}
		if ( is_array( $form['presentation_graph']['controls'] ?? null ) ) {
			$kept_controls = array();
			foreach ( $form['presentation_graph']['controls'] as $row ) {
				if ( ! is_array( $row ) || ! isset( $hidden[ $row['index'] ?? null ] ) || isset( $painted[ $row['index'] ] ) ) {
					$kept_controls[] = $row;
					continue;
				}
				unset( $row['control'] );
				if ( isset( $row['control_proxy'] ) && ( isset( $options[ $row['index'] ] ) || 'checkbox' === ( $form['controls'][ $row['index'] ]['type'] ?? null ) ) ) {
					// The producer reports the box that sibling paints: the provider
					// checkbox or option keeps a control role and is drawn as that box instead.
					$row['control'] = array(
						'styles'     => array(),
						'provenance' => array(),
					);
				}
				if ( isset( $row['label'] ) || isset( $row['required_marker'] ) || isset( $row['control'] ) ) {
					$kept_controls[] = $row;
				}
			}
			$form['presentation_graph']['controls'] = $kept_controls;
		}
		if ( is_array( $form['presentation_graph']['variants'] ?? null ) ) {
			$form['presentation_graph']['variants'] = array_values(
				array_filter(
					$form['presentation_graph']['variants'],
					static fn ( $variant ): bool => ! is_array( $variant ) || 'control' !== ( $variant['role'] ?? null ) || ! isset( $hidden[ $variant['index'] ?? null ] ) || isset( $painted[ $variant['index'] ] )
				)
			);
		}
		if ( is_array( $form['layout_graph']['nodes'] ?? null ) ) {
			foreach ( $form['layout_graph']['nodes'] as &$node ) {
				// The option keeps its place only; the hidden box is not the field's.
				if ( is_array( $node ) && 1 === preg_match( '/^control-([0-9]+)$/D', (string) ( $node['id'] ?? '' ), $match ) && isset( $hidden[ (int) $match[1] ], $options[ (int) $match[1] ] ) ) {
					$node['layout'] = array();
				}
			}
			unset( $node );
			$form['layout_graph']['nodes'] = array_values(
				array_filter(
					$form['layout_graph']['nodes'],
					static function ( $node ) use ( $hidden, $options ): bool {
						if ( ! is_array( $node ) || ! is_string( $node['id'] ?? null ) || 1 !== preg_match( '/^control-([0-9]+)$/D', $node['id'], $match ) ) {
							return true;
						}
						return ! isset( $hidden[ (int) $match[1] ] ) || isset( $options[ (int) $match[1] ] );
					}
				)
			);
		}
		if ( is_array( $form['layout_graph']['variants'] ?? null ) ) {
			$form['layout_graph']['variants'] = array_values(
				array_filter(
					$form['layout_graph']['variants'],
					static function ( $variant ) use ( $hidden ): bool {
						if ( ! is_array( $variant ) || ! is_string( $variant['node'] ?? null ) || 1 !== preg_match( '/^control-([0-9]+)$/D', $variant['node'], $match ) ) {
							return true;
						}
						return ! isset( $hidden[ (int) $match[1] ] );
					}
				)
			);
		}
		return array(
			'form'     => $form,
			'controls' => $controls,
		);
	}

	/**
	 * Whether declared styles hide a native control that a sibling box was painting.
	 *
	 * @param array<string,mixed> $styles Control presentation declarations.
	 */
	private static function is_visually_hidden_control_declaration( array $styles ): bool {
		$position = strtolower( trim( (string) ( $styles['position'] ?? '' ) ) );
		if ( ! in_array( $position, array( 'absolute', 'fixed' ), true ) || ! self::is_collapsed_declared_box( $styles['width'] ?? null ) || ! self::is_collapsed_declared_box( $styles['height'] ?? null ) ) {
			return false;
		}
		return self::declaration_has_collapsing_clip( $styles ) || self::declaration_has_negative_pixel_margin( $styles );
	}

	/** @param mixed $value Declared box length. */
	private static function is_collapsed_declared_box( mixed $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[0-9]+(?:\.[0-9]+)?)(?:px)?$/D', strtolower( trim( $value ) ) ) ) {
			return false;
		}
		return (float) $value <= 1.0;
	}

	/** @param array<string,mixed> $styles */
	private static function declaration_has_negative_pixel_margin( array $styles ): bool {
		foreach ( array( 'margin', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left', 'margin_block', 'margin_block_start', 'margin_block_end', 'margin_inline', 'margin_inline_start', 'margin_inline_end' ) as $key ) {
			if ( ! is_string( $styles[ $key ] ?? null ) ) {
				continue;
			}
			$tokens = preg_split( '/\s+/', strtolower( trim( $styles[ $key ] ) ) );
			if ( is_array( $tokens ) && array() !== $tokens && array() === array_diff( $tokens, array( '-1px' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,mixed> $styles */
	private static function declaration_has_collapsing_clip( array $styles ): bool {
		$clip = strtolower( trim( (string) ( $styles['clip'] ?? '' ) ) );
		if ( '' !== $clip && 1 === preg_match( '/^rect\(\s*(?:0|0px|1px)(?:\s*,\s*|\s+)(?:0|0px|1px)(?:\s*,\s*|\s+)(?:0|0px|1px)(?:\s*,\s*|\s+)(?:0|0px|1px)\s*\)$/D', $clip ) ) {
			return true;
		}
		$clip_path = strtolower( trim( (string) ( $styles['clip_path'] ?? $styles['clip-path'] ?? '' ) ) );
		return '' !== $clip_path && 1 === preg_match( '/^inset\(\s*(?:50%|100%)(?:\s+(?:50%|100%)){0,3}\s*\)$/D', $clip_path );
	}

	/**
	 * Provider forms omit source-only bookkeeping controls that cannot receive input.
	 *
	 * Some site builders use a visually hidden text field instead of type="hidden".
	 * Treat it as bookkeeping only when its private name and absent user-facing affordances
	 * prove it is not an authored field the provider must reproduce.
	 */
	private static function is_hidden_bookkeeping_control( array $form, int $control_index, array $control, string $tag, string $type ): bool {
		if ( 'input' !== $tag || ! in_array( $type, array( '', 'text', 'hidden' ), true ) || '' !== trim( (string) ( $control['label'] ?? '' ) ) || '' !== trim( (string) ( $control['placeholder'] ?? '' ) ) ) {
			return false;
		}
		// Permanently collapsed, out-of-flow inputs with no visitor-facing
		// affordance are source bookkeeping even when their name is not private.
		// Conditional/revealed controls retain the existing provider mapping.
		if ( empty( $control['required'] ) && empty( $control['value'] ) ) {
			foreach ( $form['presentation_graph']['controls'] ?? array() as $row ) {
				$part = $row['control'] ?? array();
				if ( ( $row['index'] ?? null ) !== $control_index || 'absolute' !== ( $part['styles']['position'] ?? null ) || ! in_array( $part['styles']['transform'] ?? null, array( 'scale(0)', 'scale(0,0)', 'scale(0, 0)' ), true ) ) {
					continue;
				}
				$proven = array();
				foreach ( $part['provenance'] ?? array() as $fact ) {
					if ( null === ( $fact['condition'] ?? null ) && ! empty( $fact['source_sha256'] ) ) {
						$proven = array_merge( $proven, $fact['properties'] ?? array() );
					}
				}
				$conditional = array_filter( $form['presentation_graph']['variants'] ?? array(), static function ( array $variant ) use ( $control_index, $part ): bool {
					if ( ( $variant['index'] ?? null ) !== $control_index || 'control' !== ( $variant['role'] ?? null ) ) {
						return false;
					}
					$styles = array_replace( $part['styles'], $variant['style_patch'] ?? array() );
					return 'absolute' !== ( $styles['position'] ?? null ) || ! in_array( $styles['transform'] ?? null, array( 'scale(0)', 'scale(0,0)', 'scale(0, 0)' ), true );
				} );
				if ( empty( $conditional ) && empty( array_diff( array( 'position', 'transform' ), $proven ) ) ) {
					return true;
				}
			}
		}
		if ( ! preg_match( '/^_[a-z0-9_-]+$/iD', (string) ( $control['name'] ?? '' ) ) ) {
			return false;
		}
		if ( 'hidden' === $type ) {
			return true;
		}
		$presentation = $form['presentation_graph']['controls'][ $control_index ]['control'] ?? null;
		if ( is_array( $presentation ) && 'none' === ( $presentation['styles']['display'] ?? null ) && ! empty( $presentation['provenance'] ) ) {
			return true;
		}

		// Some captured builders use a text input for private bookkeeping and hide
		// it inline. The computed layout graph is the canonical evidence when no
		// separate presentation graph was emitted.
		foreach ( $form['layout_graph']['nodes'] ?? array() as $node ) {
			if ( ! is_array( $node ) || ( $node['id'] ?? null ) !== 'control-' . $control_index || 'none' !== ( $node['layout']['display'] ?? null ) ) {
				continue;
			}
			foreach ( $node['provenance'] ?? array() as $fact ) {
				if ( is_array( $fact ) && null === ( $fact['condition'] ?? null ) && 'inline-style' === ( $fact['source_path'] ?? null ) && in_array( 'display', $fact['properties'] ?? array(), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Route a submit control's captured presentation style onto the same
	 * computed-presentation graph every other control already resolves through.
	 *
	 * A producer can capture a submit button's presentation as a bounded
	 * per-control style (see `flatten_submit_style()`) without running it
	 * through the full source-CSS-cascade `presentation_graph` compiler. Left
	 * alone, that capture only flagged the button with the
	 * `ssi-provider-submit-presentation` marker class; nothing ever resolved
	 * it into paint. Merging it into `presentation_graph.controls` lets the
	 * existing `Form_Presentation_Overlay` pipeline - already proven for labels,
	 * inputs, and this exact `.wp-block-button__link` destination - emit the
	 * real, specificity-safe CSS instead of relying on carried source class
	 * names a WordPress stylesheet does not define.
	 *
	 * @param array<string,mixed> $form Provider form manifest row.
	 * @param array<int,mixed>    $controls Normalized controls list.
	 * @return array<string,mixed>
	 */
	private static function project_submit_style_into_presentation_graph( array $form, array $controls ): array {
		foreach ( $controls as $control_index => $control ) {
			if ( ! is_array( $control ) ) {
				continue;
			}
			$type = strtolower( trim( (string) ( $control['type'] ?? '' ) ) );
			if ( 'submit' !== $type ) {
				continue;
			}
			$style = isset( $control['presentation']['style'] ) && is_array( $control['presentation']['style'] ) ? $control['presentation']['style'] : array();
			$flat  = self::flatten_submit_style( $style );
			if ( empty( $flat ) ) {
				continue;
			}
			$form = self::with_control_styles(
				$form,
				$control_index,
				static function ( array $existing_styles ) use ( $flat ): array {
					// The source-cascade graph is authoritative for every property it
					// resolved. The per-control capture fills only what the graph omits;
					// a box family the graph resolved (any padding or margin side) stays
					// whole so a captured longhand cannot split it.
					$family   = static fn ( string $key ): ?string => preg_match( '/^(padding|margin)(?:_|$)/', $key, $match ) ? $match[1] : null;
					$resolved = array_filter( array_map( $family, array_keys( $existing_styles ) ) );
					$fill     = array_filter( $flat, static fn ( string $key ): bool => ! array_key_exists( $key, $existing_styles ) && ! in_array( $family( $key ), $resolved, true ), ARRAY_FILTER_USE_KEY );
					return array_merge( $existing_styles, $fill );
				}
			);
		}
		return $form;
	}

	/**
	 * Project each textarea's resolved display and provider height release
	 * into the presentation graph.
	 *
	 * `Static_Site_Importer_Form_Textarea_Rows` owns both decisions; this only
	 * writes the resolved styles onto the control's presentation row, adding
	 * the row when the control had none.
	 *
	 * @param array<string,mixed>                                $form      Provider form manifest row.
	 * @param array<int,Static_Site_Importer_Form_Textarea_Rows> $textareas Resolved textarea policies keyed by control index.
	 * @return array<string,mixed>
	 */
	private static function project_textarea_rows_into_presentation_graph( array $form, array $textareas ): array {
		foreach ( $textareas as $control_index => $textarea ) {
			if ( null === $textarea->display && ! $textarea->release_height ) {
				continue;
			}
			$form = self::with_control_styles( $form, $control_index, array( $textarea, 'presentation_styles' ) );
		}
		return $form;
	}

	/**
	 * Replace one control's presentation-graph styles with `$styles( $existing )`,
	 * adding the control row when the graph has none.
	 *
	 * @param array<string,mixed> $form          Provider form manifest row.
	 * @param int|string          $control_index Control index the row is keyed by.
	 * @param callable            $styles        Maps the row's existing styles (empty when absent) to its new styles.
	 * @return array<string,mixed>
	 */
	private static function with_control_styles( array $form, int|string $control_index, callable $styles ): array {
		$controls_graph = isset( $form['presentation_graph']['controls'] ) && is_array( $form['presentation_graph']['controls'] ) ? $form['presentation_graph']['controls'] : array();
		foreach ( $controls_graph as $graph_index => $row ) {
			if ( is_array( $row ) && ( $row['index'] ?? null ) === $control_index ) {
				$existing = isset( $row['control']['styles'] ) && is_array( $row['control']['styles'] ) ? $row['control']['styles'] : array();
				$controls_graph[ $graph_index ]['control']['styles'] = $styles( $existing );
				$form['presentation_graph']['controls']              = $controls_graph;
				return $form;
			}
		}
		$controls_graph[]                       = array(
			'index'   => $control_index,
			'control' => array( 'styles' => $styles( array() ) ),
		);
		$form['presentation_graph']['controls'] = $controls_graph;
		return $form;
	}

	/**
	 * Translate a captured submit presentation style into the flat property
	 * vocabulary `Form_Presentation_Overlay::presentation_property_map()`
	 * resolves into scoped CSS.
	 *
	 * Accepts a WP block-style-object shape (`color.background`,
	 * `typography.fontWeight`, `spacing.padding.top`, ...), the same shape a
	 * source submit button's resolved presentation was previously baked into
	 * saved block attributes as, before that produced saved markup that
	 * disagreed with core/button's own save() output. It also passes through
	 * already-flat computed-presentation keys unchanged, so a producer that
	 * captures this presentation directly in the overlay's own vocabulary
	 * (background_color, font_size, width, ...) does not need translation.
	 *
	 * @param array<string,mixed> $style
	 * @return array<string,string>
	 */
	private static function flatten_submit_style( array $style ): array {
		$flat         = array();
		$property_map = Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map();
		foreach ( $style as $key => $value ) {
			if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				continue;
			}
			$snake = str_replace( '-', '_', $key );
			if ( isset( $property_map[ $snake ] ) ) {
				$flat[ $snake ] = trim( (string) $value );
			}
		}
		$color = isset( $style['color'] ) && is_array( $style['color'] ) ? $style['color'] : array();
		if ( isset( $color['background'] ) && is_scalar( $color['background'] ) && '' !== trim( (string) $color['background'] ) ) {
			$flat['background_color'] = trim( (string) $color['background'] );
		}
		if ( isset( $color['text'] ) && is_scalar( $color['text'] ) && '' !== trim( (string) $color['text'] ) ) {
			$flat['color'] = trim( (string) $color['text'] );
		}
		$typography     = isset( $style['typography'] ) && is_array( $style['typography'] ) ? $style['typography'] : array();
		$typography_map = array(
			'fontFamily'     => 'font_family',
			'fontSize'       => 'font_size',
			'fontStyle'      => 'font_style',
			'fontWeight'     => 'font_weight',
			'letterSpacing'  => 'letter_spacing',
			'lineHeight'     => 'line_height',
			'textDecoration' => 'text_decoration',
			'textTransform'  => 'text_transform',
		);
		foreach ( $typography_map as $attribute => $property ) {
			if ( isset( $typography[ $attribute ] ) && is_scalar( $typography[ $attribute ] ) && '' !== trim( (string) $typography[ $attribute ] ) ) {
				$flat[ $property ] = trim( (string) $typography[ $attribute ] );
			}
		}
		$border     = isset( $style['border'] ) && is_array( $style['border'] ) ? $style['border'] : array();
		$border_map = array(
			'radius' => 'border_radius',
			'color'  => 'border_color',
			'style'  => 'border_style',
			'width'  => 'border_width',
		);
		foreach ( $border_map as $attribute => $property ) {
			if ( isset( $border[ $attribute ] ) && is_scalar( $border[ $attribute ] ) && '' !== trim( (string) $border[ $attribute ] ) ) {
				$flat[ $property ] = trim( (string) $border[ $attribute ] );
			}
		}
		$spacing = isset( $style['spacing'] ) && is_array( $style['spacing'] ) ? $style['spacing'] : array();
		foreach ( array( 'margin', 'padding' ) as $box ) {
			if ( isset( $spacing[ $box ] ) && is_scalar( $spacing[ $box ] ) && '' !== trim( (string) $spacing[ $box ] ) ) {
				$flat[ $box ] = trim( (string) $spacing[ $box ] );
				continue;
			}
			$values = isset( $spacing[ $box ] ) && is_array( $spacing[ $box ] ) ? $spacing[ $box ] : array();
			foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
				if ( isset( $values[ $side ] ) && is_scalar( $values[ $side ] ) && '' !== trim( (string) $values[ $side ] ) ) {
					$flat[ $box . '_' . $side ] = trim( (string) $values[ $side ] );
				}
			}
		}
		return $flat;
	}
}
