<?php
/**
 * Jetpack form DOM vocabulary and overlay selector grammar.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Jetpack_Form_DOM {
	private const SCOPE = Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN;
	private const NODE  = Static_Site_Importer_Form_Fallback_Contract::NODE_PATTERN;

	/** A captured icon length: one dimension, or one math function of plain numbers and lengths. */
	public const ICON_LENGTH = '(?:[0-9]*\.?[0-9]+(?:px|r?em)|(?:calc|min|max|clamp)\((?:[0-9.]++(?:px|r?em)?+|calc|min|max|clamp|[()*\/+, -])+\))';

	/** The confirmation Jetpack shows in place of a sent form. */
	public const CONFIRMATION = '.jetpack-contact-form-container .contact-form-submission';

	/** The confirmation's parts, sized from its own text rather than the root font size. */
	public const CONFIRMATION_PARTS = array(
		' h4{margin:.5em 0 .75em;font-size:1.5em}',
		' :is(.link,.field-name,.field-value,.field-url,.field-file__name){font-size:1em}',
		' .jetpack_forms_contact-form-success-summary{padding:.75em 0}',
		' .field-name-wrapper{margin-bottom:.25em}',
	);

	/** The confirmation's text takes the form's look over the theme's headings and links, and stays legible. */
	public const CONFIRMATION_TEXT = array(
		' :is(h4,.field-url){color:inherit;font-family:inherit}',
		' :is(.field-type-icon,.field-name){opacity:.9}',
	);

	/** DOM names used when substituting native blocks into a readable form. */
	public static function markup( array $markup ): array {
		return $markup + array(
			'field_telephone'         => 'jetpack/field-telephone',
			'field_phone'             => 'jetpack/field-phone',
			'input'                   => 'jetpack/input',
			'phone_input'             => 'jetpack/phone-input',
			'option'                  => 'jetpack/option',
			'label'                   => 'jetpack/label',
			'field_'                  => 'jetpack/field-',
			'field_radio'             => 'jetpack/field-radio',
			'field_checkbox_multiple' => 'jetpack/field-checkbox-multiple',
			'options'                 => 'jetpack/options',
			'editor_control'          => ' > div.jetpack-field__control',
			'editor_label'            => ' > div.jetpack-field__control > .wp-block-jetpack-label',
			'checkbox_wrap'           => ' .contact-form__checkbox-wrap',
		);
	}

	/** Extend the portable overlay grammar with bounded provider selectors. */
	public static function grammar( array $grammar ): array {
		$element = '[a-z][a-z0-9-]*(?:\.[a-zA-Z][a-zA-Z0-9_-]{0,79})*';
		$button  = '\.(' . self::SCOPE . ')\.\1 \.' . self::NODE . '-destination-prefix \.jetpack-combobox-trigger';
		$empty   = ':has\(> \.jetpack-combobox-selected:last-child:empty\)';
		$flag    = $empty . ' > \.jetpack-combobox-selected:not\(:last-child\)';
		$arrow   = ' > \.jetpack-combobox-trigger-arrow';
		$sent    = array_map( static fn( string $rule ): string => preg_quote( $rule, '/' ), array_merge( self::CONFIRMATION_PARTS, self::CONFIRMATION_TEXT ) );
		return $grammar + array(
			// The confirmation of a sent form, in the form's own text.
			'confirmation'       => '/^\.' . self::SCOPE . preg_quote( self::CONFIRMATION, '/' ) . '(?:\{position:relative(?:;color:(?<color>[^;{}]+))?(?:;font-family:(?<family>[^;{}]+))?(?:;margin-bottom:0;font-size:(?<size>[^;{}]+))?\}|\{font-size:max\((?<phone>[^;{}]+),16px\)\}|' . implode( '|', $sent ) . ')$/D',
			// A phone field's source trigger icon, drawn while no country is selected, and its arrow.
			'phone_country_icon' => '/^' . $button . '(?:' . $empty . '\{gap:0\}|' . $empty . $arrow . '\{margin:0 calc\(\((?<length>' . self::ICON_LENGTH . ') - 0\.6em\) \/ 2\) 0 calc\((?&length) \+ \((?&length) - 0\.6em\) \/ 2\)\}|' . $flag . '\{display:flex;align-items:center\}|' . $arrow . ' > svg\{display:none\}|(?:' . $flag . '|' . $arrow . ')::before\{content:"";flex:none;width:(?&length);height:(?&length);background-color:(?<color>[^;{}]+);mask-image:(?<image>[^;{}]+);mask-position:center;mask-size:contain;mask-repeat:no-repeat\})$/D',
			'label_reset'        => '/^\.' . self::SCOPE . ' label:where\(\[class\*="grunion-"\],\[class\*="jetpack-field"\],:not\(\[class\]\)\)\{font-weight:inherit;margin-bottom:0\}$/D',
			'text_reset'         => '/^\.(' . self::SCOPE . ')\.\1 span:where\(\.grunion-label-text,\.grunion-radio-label,\.grunion-field-text\)\{font:inherit;letter-spacing:inherit;text-transform:inherit\}$/D',
			'select_reset'       => '/^\.' . self::SCOPE . ' \.contact-form__select-wrapper\{font-size:inherit\}$/D',
			'form_body_flow'     => '/^\.(' . self::SCOPE . ')\.\1:where\(:has\(> \.wp-block-group:first-child\)\)\{display:block\}$/D',
			// The elements that hand the provider container's height down to the source form's box.
			'form_fill'          => '/^\.(' . self::SCOPE . ')(?:\.jetpack-contact-form-container(?: > form:not\(\.submission-success\)(?: > \.wp-block-jetpack-contact-form\.\1(?: > \.wp-block-group)?)?)?|\.\1(?: > div\.jetpack-contact-form(?: > \.wp-block-group)?)?)\{(?:display:flex;flex-direction:column(?:;flex-wrap:nowrap;align-items:stretch)?(?:;flex:1 1 auto)?|flex:1 1 auto)\}$/D',
			'dropdown_reset'     => '/^\.(' . self::SCOPE . ')(?:\.\1)? \.' . self::NODE . ' \.jetpack-field-dropdown__icon\{display:none\}$/D',
			'compiled_selector'  => '\.' . self::SCOPE . '(?:\.' . self::SCOPE . ')?(?:\.jetpack-contact-form-container)?(?: > [a-z][a-z0-9-]*(?:\.[a-zA-Z][a-zA-Z0-9_-]{0,79})*(?::not\(:has\(\.wp-block-jetpack-contact-form\)\))?| \.ssi-source-field-list| \.ssi-context-[a-f0-9]{12}| (?:input)?\.' . self::NODE . '(?:-(?:wrap|destination-[a-z][a-z0-9-]{0,31}))?(?: > \.wp-block-button__link(?: > span)?|:has\(> input:(?:checked|focus-visible)\)|:checked| > span| > \.grunion-label-required| > label > \.grunion-label-required| \.contact-form__checkbox-wrap| > \.wp-block-jetpack-option| > label| > input\.jetpack-field-option__checkbox(?::checked)?| > input(?:\.jetpack-option__type)?(?::checked|::before)?| > div\.jetpack-field__control > \.wp-block-jetpack-label| > \.jetpack-field-multiple__fieldset|\.jetpack-field-multiple| select)?| \.ssi-source-choice-label--' . self::NODE . '(?: > \.jetpack-field-option__label-wrapper(?: > (?:\.rich-text|\.required))?)?| \.grunion-field-wrap \.contact-form__input-error:not\(\.has-errors\)| \.grunion-field-wrap \.contact-form__field-hints| \.grunion-field-wrap \.contact-form__field-format| \.ssi-field-row > (?:label|\.' . self::NODE . ')| div\.form-button-submit| \.grunion-field-wrap > \.ssi-field-row| \.grunion-field-wrap \.grunion-field::placeholder| \.wp-block-jetpack-form-step-navigation \.wp-block-button\.is-hidden|:not\(:has\(> [a-z][a-z0-9-]*(?:\.[a-zA-Z][a-zA-Z0-9_-]{0,79})*\)\)(?::not\(form\.jetpack-contact-form__form \*\))?)?',
			'native_suffixes'    => array( '', '.jetpack-contact-form-container', ' form.jetpack-contact-form__form', '.wp-block-jetpack-contact-form:not(:has(form.jetpack-contact-form__form)):not(form.jetpack-contact-form__form *)', ' > div.jetpack-contact-form', '.wp-block-jetpack-contact-form:has(form.jetpack-contact-form__form)', '.wp-block-jetpack-contact-form:where(form.jetpack-contact-form__form *)', ' form.jetpack-contact-form__form.submission-success', ' :where(.wp-block-button.form-button-submit) > .wp-block-button__link' ),
			'target_suffix'      => '(?:\.jetpack-contact-form-container)?(?: > ' . $element . '(?::not\(:has\(\.wp-block-jetpack-contact-form\)\))?| \.ssi-source-field-list| \.ssi-context-[a-f0-9]{12}| (?:input)?\.' . self::NODE . '(?:-(?:wrap|destination-[a-z][a-z0-9-]{0,31}))?(?: > \.wp-block-button__link| > \.grunion-label-required| > label > \.grunion-label-required| \.contact-form__checkbox-wrap| > \.wp-block-jetpack-option| > label| > input\.jetpack-field-option__checkbox| > input(?:\.jetpack-option__type)?| > div\.jetpack-field__control > \.wp-block-jetpack-label| > \.jetpack-field-multiple__fieldset|\.jetpack-field-multiple)?| \.ssi-source-choice-label--' . self::NODE . '(?: > \.jetpack-field-option__label-wrapper(?: > (?:\.rich-text|\.required))?)?|:not\(:has\(> ' . $element . '\)\)(?::not\(form\.jetpack-contact-form__form \*\))?)?',
			'subject_roles'      => array(
				'/ \.ssi-source-choice-label--[A-Za-z_][A-Za-z0-9_-]*$/D' => array( 'div', 'option' ),
				'/ \.ssi-source-choice-label--[A-Za-z_][A-Za-z0-9_-]* > \.jetpack-field-option__label-wrapper$/D' => array( 'div', 'option_label_wrapper' ),
				'/ \.ssi-source-choice-label--[A-Za-z_][A-Za-z0-9_-]* > \.jetpack-field-option__label-wrapper > \.rich-text$/D' => array( 'div', 'option_label' ),
				'/ \.ssi-source-choice-label--[A-Za-z_][A-Za-z0-9_-]* > \.jetpack-field-option__label-wrapper > \.required$/D' => array( 'span', 'option_required' ),
			),
			'node_selector'      => '/^(?:\.editor-styles-wrapper )?\.' . self::SCOPE . '(?:\.' . self::SCOPE . ')? (?:input)?\.(' . self::NODE . ')(?:-(?:wrap|destination-[a-z][a-z0-9-]{0,31})| > \.wp-block-button__link| > label(?: > \.grunion-label-required)?| > \.grunion-label-required| > input(?:\.jetpack-option__type)?(?::checked|::before)?| > span|:has\(> input:(?:checked|focus-visible)\)| select| \.jetpack-field-dropdown__icon)?(?:::placeholder)?$/D',
			'dropdown_icon_rule' => ' .jetpack-field-dropdown__icon{display:none}',
			'reset_properties'   => array( '--jetpack--contact-form--input-height' ),
			'native_passthrough' => array( ' .ssi-native-control-shell-wrap', ' .wp-block-button.form-button-submit' ),
		);
	}

	/** Add the provider's form wrapper and editor control destinations. */
	public static function surface( array $surface, string $name ): array {
		if ( 'front_end' === $name ) {
			$surface['form_item']['suffix'] = '.jetpack-contact-form-container';
			return array_replace( $surface, array(
				'container_passthrough' => array(
					array(
						'suffix'       => '.jetpack-contact-form-container > form.jetpack-contact-form__form:has(> .wp-block-jetpack-contact-form):not(.submission-success)',
						'declarations' => 'display:contents',
						'strategy'     => 'provider_front_end_form_passthrough',
					),
				),
			) );
		}
		return array_replace( $surface, array(
			'form_passthrough' => array(
				array(
					'suffix'       => ' > div.jetpack-contact-form',
					'declarations' => 'display:contents',
					'strategy'     => 'provider_editor_inner_blocks_passthrough',
				),
			),
			'field_control'    => array(
				'suffix'     => ' > div.jetpack-field__control',
				'properties' => array( 'display', 'flex-direction', 'flex-wrap', 'gap', 'row-gap', 'column-gap', 'align-items', 'align-content', 'justify-content', 'grid-template-columns', 'grid-template-rows' ),
			),
		) );
	}
}
