<?php
/**
 * Working state shared by the phases of provider form mapping.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One form plan's normalized inputs and accumulators.
 *
 * The provider runs a fixed sequence of
 * phases; each reads and extends this state instead of sharing one function
 * scope. Values keep the shapes the phases produce.
 */
final class Static_Site_Importer_Form_Plan_State {
	// Normalized source form.
	/** @var array<string,mixed> */
	public array $form;
	/** @var array<int,mixed> */
	public array $controls;
	/** @var array<int,mixed> */
	public array $textareas;
	public string $selector;
	public string $source_path;

	// Control groupings and presentation sources.
	public string $scope;
	public array $presentation_roles;
	public array $control_presentations;
	public array $radio_groups;
	/** @var array<int,bool> */
	public array $suppressed_controls;
	/** @var array<int,int> Trigger control index => hidden native carrier index. */
	public array $choice_pairs;
	/** @var array<int,array{controls:array<int,int>,row:?string,selected:array<int,?bool>}> Substituted captured choice groups. */
	public array $choice_groups = array();
	/** @var array<int,array{controls:array<int,int>,row:?string,boxed:bool,fieldset:?string,fieldset_box:array<string,string>,wrapper?:bool,fieldset_wrapper?:bool}> Native radio groups materialized as one provider radio field; `boxed` when each option sits in its source element; `fieldset` is the source fieldset the provider fieldset stands for, `fieldset_box` its reported box; `wrapper` and `fieldset_wrapper` once the preserved row and fieldset wrappers are marked. */
	public array $radio_option_groups = array();
	public array $submit_presentation;
	public string $submit_text = 'Submit';

	// Control mapping results.
	public array $presentation_descriptors = array();
	/** @var array<int,array<string,mixed>> */
	public array $field_blocks = array();
	/** @var array<int,string> */
	public array $mapped_types             = array();
	public array $skipped                  = array();
	public array $unsupported_capabilities = array();
	public array $control_attribute_losses = array();
	/** @var array<int,array{facts:array<string,string>,wrap:bool,container?:array{container:array<string,mixed>,variants:array<int,array<string,mixed>>}|null}> Box facts each substituted control's control-box shell stated, and whether the runtime renders them on a real box around the control (facts land on the control itself when it does not), with the painted frame of a phone control that shares it with its country trigger. */
	public array $control_box_frames = array();
	/** @var array<int,array{before:int,after:int,height:string}> Painted source frames kept around a control and its decoration, by control index: the decorations before and after the control, and the frame's stated height. */
	public array $control_frames = array();
	/** @var array<int,bool> Captions kept for handed-off file inputs, by control index: whether the source label shares its button's container. */
	public array $handoff_captions = array();
	/** @var array<int,array<int,string>> Presentation roles per control index whose text colour the provider block saves natively, so the overlay no longer states it. */
	public array $native_text_colors = array();

	/**
	 * Source country trigger icons, by the generated prefix hook of their phone field.
	 *
	 * @var array<string,array{trigger:int,icon:array{width:string,height:string,color:string,image:string,arrow:string,gap:string,arrow_icon:array{width:string,height:string,color:string,image:string}|null}}>
	 */
	public array $phone_country_icons = array();
	/** @var array<string,string|bool> Provider form attributes of a multi-step form; empty when the form has one page. */
	public array $step_form_attributes = array();
	/** @var array<int,array<string,string>> Declared step facts the provider form does not carry. */
	public array $step_losses = array();
	/** @var array<int,mixed> Planned theme palette entries a saved text colour may name by slug. */
	public array $palette = array();

	// Field-contract surfaces: every control decides, and nothing decides silently.
	/**
	 * Per-control contract decision keyed by control index.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $field_contract = array();
	/**
	 * Explicit owner-handoff items naming what the provider cannot represent.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $handoff_items = array();
	/**
	 * Recovered recipient, or the explicit handoff when none was recovered.
	 *
	 * @var array<string,mixed>
	 */
	public array $recipient = array();

	// Readable presentation receipt.
	/** @var array<string,mixed> Presentation receipt consumed by the quality gate. */
	public array $layout = array();

	/**
	 * Record that a control materialized as the named provider block.
	 *
	 * @param int                      $index          Source control index.
	 * @param string|array<int,string> $provider_block One block name, or the
	 *                                                 list of provider blocks a
	 *                                                 substituted group materialized as.
	 */
	public function record_mapped( int $index, string|array $provider_block ): void {
		$this->field_contract[ $index ] = array(
			'index'          => $index,
			'decision'       => 'mapped',
			'source'         => $this->source_facts( $index ),
			'provider_block' => is_string( $provider_block ) ? $provider_block : array_values( array_filter( $provider_block ) ),
		);
	}

	/**
	 * Record that a control is the form's submit action.
	 *
	 * @param int $index Source control index.
	 */
	public function record_submit( int $index ): void {
		$this->field_contract[ $index ] = array(
			'index'          => $index,
			'decision'       => 'submit',
			'source'         => $this->source_facts( $index ),
			'provider_block' => 'core/button',
		);
	}

	/**
	 * Record that a control is represented by the provider without its own field.
	 *
	 * @param int    $index       Source control index.
	 * @param string $reason_code Why the provider represents it without a field.
	 */
	public function record_suppressed( int $index, string $reason_code ): void {
		$this->field_contract[ $index ] = array(
			'index'       => $index,
			'decision'    => 'suppressed',
			'source'      => $this->source_facts( $index ),
			'reason_code' => $reason_code,
		);
	}

	/**
	 * Record the owner handoff for a control the provider cannot represent.
	 *
	 * The item names the captured control and the capability that cannot be
	 * carried, so the gap is an explicit decision for the site's owner instead
	 * of a silent downgrade to a control the provider does have.
	 *
	 * @param int    $index       Source control index.
	 * @param string $capability  The capability that cannot be carried.
	 * @param string $reason_code Why the provider cannot carry it.
	 */
	public function record_handoff( int $index, string $capability, string $reason_code = 'provider_cannot_represent_control' ): void {
		$source                         = $this->source_facts( $index );
		$this->field_contract[ $index ] = array(
			'index'       => $index,
			'decision'    => 'handoff',
			'source'      => $source,
			'reason_code' => $reason_code,
			'capability'  => $capability,
		);
		$this->handoff_items[]          = array(
			'kind'          => 'control',
			'reason_code'   => $reason_code,
			'capability'    => $capability,
			'control_index' => $index,
			'tag'           => $source['tag'],
			'type'          => $source['type'],
			'name'          => $source['name'],
			'label'         => $source['label'],
			'message'       => self::handoff_message( $source, $capability, substr( (string) ( $this->controls[ $index ]['accept'] ?? '' ), 0, 200 ) ),
		);
	}

	/**
	 * The bounded source identity every contract decision names.
	 *
	 * @param int $index Source control index.
	 * @return array{tag:string,type:string,name:string,label:string}
	 */
	private function source_facts( int $index ): array {
		$control = $this->controls[ $index ] ?? null;
		$facts   = array(
			'tag'   => '',
			'type'  => '',
			'name'  => '',
			'label' => '',
		);
		if ( ! is_array( $control ) ) {
			return $facts;
		}
		foreach ( array( 'tag', 'type', 'name' ) as $key ) {
			$value = isset( $control[ $key ] ) && is_scalar( $control[ $key ] ) ? trim( (string) $control[ $key ] ) : '';
			if ( '' !== $value ) {
				$facts[ $key ] = substr( $value, 0, 200 );
			}
		}
		$facts['label'] = Static_Site_Importer_Form_Fallback_Contract::control_text( $control );
		return $facts;
	}

	/**
	 * The one-line owner instruction a handoff item carries.
	 *
	 * @param array{tag:string,type:string,name:string,label:string} $source     Bounded source identity.
	 * @param string                                                 $capability The capability that cannot be carried.
	 * @param string                                                 $accept     File types the source upload is limited to.
	 * @return string
	 */
	private static function handoff_message( array $source, string $capability, string $accept ): string {
		$named = '' !== $source['name'] ? 'name "' . $source['name'] . '"' : ( '' !== $source['label'] ? 'label "' . $source['label'] . '"' : $source['type'] . ' control' );
		$kind  = '' !== $source['type'] ? $source['type'] : $source['tag'];
		if ( str_starts_with( $capability, 'control_type:' ) ) {
			return 'The source ' . $kind . ' control (' . $named . ') has no provider field for its type (' . substr( $capability, strlen( 'control_type:' ) ) . '); add an equivalent field by hand or accept the loss.';
		}
		$captions = array(
			'file_upload'        => 'a working file upload',
			'multiple_selection' => 'choosing several options at once',
		);
		if ( 'conditional_visibility' === $capability ) {
			return 'The source ' . $kind . ' control (' . $named . ') is required but hidden until a script reveals it, which the provider cannot represent; it was left out so the form can still be submitted. Add it by hand or accept the loss.';
		}
		if ( 'file_type_restriction' === $capability ) {
			return 'The source ' . $kind . ' control (' . $named . ') needs a file upload limited to ' . $accept . ', which the provider cannot represent; add it by hand or accept the loss.';
		}
		$caption = $captions[ $capability ] ?? str_replace( '_', ' ', $capability );
		return 'The source ' . $kind . ' control (' . $named . ') needs ' . $caption . ', which the provider cannot represent; add it by hand or accept the loss.';
	}
}
