<?php
/**
 * Provider-neutral form fallback contract operations.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns operational form normalization, presentation, and reconciliation facts.
 */
class Static_Site_Importer_Form_Fallback_Contract {
	/** CSS class grammars shared by materialization and the packaged runtime. */
	public const SCOPE_PATTERN = 'ssi-form-(?:[a-z][a-z0-9-]{0,39}--[0-9]+|[a-f0-9]{12})';
	public const NODE_PATTERN  = '(?:ssi-node-[a-f0-9]{12}|ssi-form__[a-z][a-z0-9-]{0,39}_[0-9]+__(?:field|submit|wrapper|context|spacer|label|control|option)-[0-9]+(?:--(?:box|shell|carrier|prefix|primary))?)';

	public const CONTROL_FRAME_CLASS = 'ssi-control-frame';

	/** Read a source control label or text value. */
	public static function control_text( array $control ): string {
		foreach ( array( 'text', 'label', 'value', 'placeholder', 'name' ) as $key ) {
			if ( isset( $control[ $key ] ) && is_scalar( $control[ $key ] ) && '' !== trim( (string) $control[ $key ] ) ) {
				$text = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $control[ $key ] ) : strip_tags( (string) $control[ $key ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback only for runtime-free smoke tests.
				return substr( $text, 0, 200 );
			}
		}

		return '';
	}



	/** Read the producer's intent; older findings require unknown-intent evidence. */
	public static function intent( array $finding ): string {
		$intent = $finding['form_intent'] ?? null;
		return is_string( $intent ) && '' !== $intent ? $intent : 'unknown';
	}

	/** Identify purchase forms and explicitly bound formless purchase regions. */
	public static function is_add_to_cart_fallback( array $finding ): bool {
		return 'commerce_add_to_cart' === self::intent( $finding )
			|| ( in_array( 'html_commerce_controls_fallback', array( $finding['diagnostic_code'] ?? '', $finding['code'] ?? '', $finding['reason_code'] ?? '' ), true )
				&& 'commerce_add_to_cart_form' === ( $finding['binding']['role'] ?? '' ) );
	}

	/** The owning provider boundary for a form fallback or its declared entity. */
	public static function route( array $finding ): string {
		return match ( self::intent( $finding ) ) {
			'contact', 'newsletter', 'donation' => 'form',
			'unknown' => self::has_contact_evidence( $finding ) ? 'form' : 'runtime',
			'commerce_add_to_cart' => 'commerce',
			default => 'runtime',
		};
	}

	/**
	 * Unknown forms require a value the visitor types (free text, email,
	 * phone, link or date), not just choices or a lone quantity.
	 */
	private static function has_contact_evidence( array $finding ): bool {
		foreach ( self::manifest_from_metadata( $finding )['controls'] as $control ) {
			if ( 'textarea' === $control['tag'] || ( 'input' === $control['tag'] && in_array( $control['type'], array( 'email', 'text', 'tel', 'url', 'date' ), true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Project bounded presentation facts from producer form metadata.
	 *
	 * @param array<string,mixed> $metadata Producer form entity or finding.
	 * @return array<string,mixed>
	 */
	public static function presentation_from_metadata( array $metadata, string $selector = '', int $occurrence = 0 ): array {
		return self::analysis_from_metadata( $metadata, $selector, $occurrence )['presentation'];
	}

	/**
	 * Analyze one fallback binding from producer form metadata.
	 *
	 * @param array<string,mixed> $metadata Producer form entity or finding.
	 * @return array{manifest:array{form:array<string,string>,controls:array<int,array<string,mixed>>},presentation:array<string,mixed>}
	 */
	public static function analysis_from_metadata( array $metadata, string $selector = '', int $occurrence = 0 ): array {
		$manifest = self::manifest_from_metadata( $metadata );
		$form     = isset( $metadata['form'] ) && is_array( $metadata['form'] ) ? $metadata['form'] : array();
		$controls = $manifest['controls'];
		$before   = self::context_items( $form['context_before'] ?? ( $metadata['form_presentation']['context_before'] ?? array() ) );
		$after    = self::context_items( $form['context_after'] ?? ( $metadata['form_presentation']['context_after'] ?? array() ) );
		$heights  = array();
		foreach ( $controls as $index => $control ) {
			if ( isset( $control['height'] ) && is_string( $control['height'] ) && '' !== $control['height'] ) {
				$heights[ $index ] = $control['height'];
			}
		}
		$declared_heights = $metadata['form_presentation']['textarea_heights'] ?? ( $form['textarea_heights'] ?? array() );
		if ( is_array( $declared_heights ) && array() !== $declared_heights ) {
			$heights = array();
			foreach ( $declared_heights as $index => $height ) {
				if ( is_string( $height ) && '' !== $height ) {
					$heights[ (int) $index ] = $height;
				}
			}
		}
		$submit              = $form['submit_presentation'] ?? ( $metadata['form_presentation']['submit_presentation'] ?? null );
		$submit              = is_array( $submit ) ? self::submit_presentation( $submit ) : null;
		$unrepresented       = $form['unrepresented_context'] ?? ( $metadata['form_presentation']['unrepresented_context'] ?? null );
		$unrepresented_count = is_array( $unrepresented ) ? count( $unrepresented ) : (int) ( $form['unrepresented_context_count'] ?? ( $metadata['form_presentation']['unrepresented_context_count'] ?? 0 ) );
		$fingerprint         = array(
			'class'               => $manifest['form']['class'] ?? '',
			'action'              => $manifest['form']['action'] ?? '',
			'method'              => $manifest['form']['method'] ?? '',
			'controls'            => array_map( static fn ( array $control ): array => array_intersect_key( $control, array_flip( array( 'tag', 'type', 'name', 'id', 'label' ) ) ), $manifest['controls'] ),
			'submit_text'         => is_array( $submit ) ? ( $submit['text'] ?? '' ) : '',
			'context_before_hash' => hash( 'sha256', (string) wp_json_encode( $before ) ),
			'context_after_hash'  => hash( 'sha256', (string) wp_json_encode( $after ) ),
		);
		$stored_heights      = array_slice( $heights, 0, 16, true );
		$omitted             = isset( $form['textarea_height_omitted_count'] ) && is_int( $form['textarea_height_omitted_count'] )
			? $form['textarea_height_omitted_count']
			: ( isset( $metadata['form_presentation']['textarea_height_omitted_count'] ) && is_int( $metadata['form_presentation']['textarea_height_omitted_count'] ) ? $metadata['form_presentation']['textarea_height_omitted_count'] : max( 0, count( $heights ) - count( $stored_heights ) ) );
		$interleaved         = ! empty( $form['interleaved_context'] ) || ! empty( $metadata['form_presentation']['interleaved_context'] );
		$presentation        = array_filter(
			array(
				'schema'                        => 'generic/form-presentation/v1',
				'selector'                      => $selector,
				'document_ordinal'              => $occurrence > 0 ? $occurrence : null,
				'fingerprint'                   => hash( 'sha256', (string) wp_json_encode( $fingerprint ) ),
				'context_before'                => array_slice( $before, 0, 8 ),
				'context_after'                 => array_slice( $after, 0, 8 ),
				'unrepresented_context_count'   => max( 0, min( 8, $unrepresented_count ) ),
				'interleaved_context'           => $interleaved,
				'submit_presentation'           => $submit,
				'textarea_heights'              => $stored_heights,
				'textarea_height_omitted_count' => $omitted,
			)
		);
		if ( isset( $metadata['form_presentation'] ) && is_array( $metadata['form_presentation'] ) && 'generic/form-presentation/v1' === ( $metadata['form_presentation']['schema'] ?? null ) ) {
			$declared = $metadata['form_presentation'];
			if ( '' !== $selector ) {
				$declared['selector'] = $selector;
			}
			if ( $occurrence > 0 ) {
				$declared['document_ordinal'] = $occurrence;
			}
			$presentation = array_filter( $declared );
		}
		return array(
			'manifest'     => $manifest,
			'presentation' => $presentation,
		);
	}

	/**
	 * Extract a provider-neutral form manifest from producer metadata.
	 *
	 * @param array<string,mixed> $metadata Producer form entity or finding.
	 * @return array{form:array<string,string>,controls:array<int,array<string,mixed>>}
	 */
	public static function manifest_from_metadata( array $metadata ): array {
		$form     = isset( $metadata['form'] ) && is_array( $metadata['form'] ) ? $metadata['form'] : array();
		$controls = isset( $metadata['controls'] ) && is_array( $metadata['controls'] ) ? $metadata['controls'] : array();
		$manifest = array(
			'form'     => array(),
			'controls' => array(),
		);
		foreach ( array( 'class', 'action', 'method' ) as $attribute ) {
			$value = isset( $form[ $attribute ] ) && is_scalar( $form[ $attribute ] ) ? trim( (string) $form[ $attribute ] ) : '';
			if ( '' !== $value ) {
				$manifest['form'][ $attribute ] = $value;
			}
		}
		foreach ( $controls as $control ) {
			if ( ! is_array( $control ) ) {
				continue;
			}
			$row = array(
				'tag'  => strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ),
				'type' => strtolower( trim( (string) ( $control['type'] ?? '' ) ) ),
			);
			if ( 'button' === $row['tag'] && '' === $row['type'] ) {
				$row['type'] = 'submit';
			}
			if ( 'input' === $row['tag'] && '' === $row['type'] ) {
				$row['type'] = 'text';
			}
			foreach ( array( 'id', 'name', 'placeholder', 'label', 'height', 'aria-required' ) as $attribute ) {
				$value = isset( $control[ $attribute ] ) && is_scalar( $control[ $attribute ] ) ? trim( (string) $control[ $attribute ] ) : '';
				if ( '' !== $value ) {
					$row[ $attribute ] = $value;
				}
			}
			if ( ! empty( $control['required'] ) ) {
				$row['required'] = true;
			}
			if ( '' !== $row['tag'] ) {
				$manifest['controls'][] = $row;
			}
		}
		return $manifest;
	}

	/** @param array<string,mixed> $fallback */
	public static function reconciliation_hash( array $fallback ): string {
		$source = isset( $fallback['form'] ) || isset( $fallback['controls'] )
			? wp_json_encode(
				self::canonical_value(
					self::normalize_form_metadata( $fallback )
				)
			)
			: self::first_scalar( $fallback, array( 'source_html_preview', 'html_excerpt', 'excerpt' ) );
		return hash( 'sha256', (string) $source );
	}

	/**
	 * Apply this contract's normalized presentation facts to producer form metadata.
	 *
	 * This is the single normalization both reconciliation sides hash: a source
	 * finding's raw producer `form`/`controls` and a materialized provider
	 * entity normalize to the same representation, so a field the contract
	 * normalizes can never by itself leave a provider-materialized form
	 * unresolved.
	 *
	 * @param array<string,mixed> $metadata Producer form entity or finding.
	 * @return array{form:array<string,mixed>,controls:array<int,array<string,mixed>>}
	 */
	public static function normalize_form_metadata( array $metadata ): array {
		$form     = isset( $metadata['form'] ) && is_array( $metadata['form'] ) ? $metadata['form'] : array();
		$controls = isset( $metadata['controls'] ) && is_array( $metadata['controls'] ) ? $metadata['controls'] : array();
		foreach ( array( 'form', 'controls' ) as $key ) {
			if ( isset( $metadata[ $key ] ) && ! is_array( $metadata[ $key ] ) ) {
				return array(
					'form'     => array(),
					'controls' => array(),
				);
			}
		}
		$presentation = self::presentation_from_metadata( $metadata );
		if ( 'generic/form-presentation/v1' !== ( $presentation['schema'] ?? null ) ) {
			return array(
				'form'     => $form,
				'controls' => $controls,
			);
		}
		foreach ( array( 'context_before', 'context_after', 'submit_presentation', 'unrepresented_context_count' ) as $key ) {
			if ( isset( $presentation[ $key ] ) ) {
				$form[ $key ] = $presentation[ $key ];
			}
		}
		if ( ! empty( $presentation['interleaved_context'] ) ) {
			$form['interleaved_context'] = true;
		}
		if ( ! empty( $presentation['textarea_height_omitted_count'] ) ) {
			$form['textarea_height_omitted_count'] = (int) $presentation['textarea_height_omitted_count'];
		}
		foreach ( $presentation['textarea_heights'] ?? array() as $index => $height ) {
			if ( isset( $controls[ $index ] ) && is_string( $height ) ) {
				$controls[ $index ]['height'] = $height;
			}
		}
		return array(
			'form'     => $form,
			'controls' => $controls,
		);
	}

	/** Canonicalize associative metadata while retaining authored list order. */
	private static function canonical_value( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $child ) {
			$value[ $key ] = self::canonical_value( $child );
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/** @param array<string,mixed> $fallback */
	public static function reconciliation_identity( array $fallback ): string {
		foreach ( array( 'source_fallback_identity', 'fallback_reconciliation_identity', 'fallback_identity' ) as $field ) {
			$identity = $fallback[ $field ] ?? null;
			if ( is_string( $identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $identity ) ) {
				return $identity;
			}
		}

		return hash( 'sha256', "static-site-importer/fallback-reconciliation/v1\n" . self::first_scalar( $fallback, array( 'source_path', 'source' ) ) . "\n" . self::first_scalar( $fallback, array( 'selector' ) ) . "\n" . self::reconciliation_hash( $fallback ) );
	}

	/** @param mixed $value */
	private static function context_class( mixed $value ): string {
		// The producer bounds context class hooks at 64 and reports exhaustion
		// itself; a smaller consumer bound silently dropped late responsive hooks.
		return implode( ' ', self::class_tokens( is_string( $value ) ? preg_split( '/\s+/', trim( $value ) ) : $value, 64, false ) );
	}

	/**
	 * Valid class tokens from a token list, in source order and deduplicated.
	 *
	 * With $unique_before_cap false the first $cap valid tokens are kept and
	 * repeats count toward the cap; with it true repeats are skipped so the cap
	 * applies to distinct tokens.
	 *
	 * @param mixed $value @return array<int,string>
	 */
	private static function class_tokens( mixed $value, int $cap, bool $unique_before_cap ): array {
		$classes = array();
		foreach ( is_array( $value ) ? $value : array() as $class_name ) {
			if ( is_string( $class_name ) && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,79}$/D', $class_name ) && ( ! $unique_before_cap || ! in_array( $class_name, $classes, true ) ) ) {
				$classes[] = $class_name;
			}
			if ( $cap <= count( $classes ) ) {
				break;
			}
		}
		return array_values( array_unique( $classes ) );
	}

	/**
	 * The resolved typography a producer may record on an in-form context item,
	 * in the same flat computed-presentation vocabulary controls use. Each key
	 * maps onto a block style attribute (`style.typography.*`, `style.color.text`)
	 * that core's own save serializes back onto the element.
	 */
	private const CONTEXT_STYLE_KEYS = array( 'font_size', 'font_family', 'font_weight', 'font_style', 'color', 'line_height', 'letter_spacing', 'text_transform' );

	/** @param mixed $value @return array<string,string> */
	private static function context_styles( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$styles = array();
		foreach ( self::CONTEXT_STYLE_KEYS as $key ) {
			$style = isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ? trim( (string) $value[ $key ] ) : '';
			// A keyword that resolves against no element's own box would render the
			// captured value differently here than at the source; drop it rather
			// than keep an invalid inline declaration.
			if ( '' === $style || in_array( $style, array( 'unset', 'initial', 'inherit' ), true ) || ! Static_Site_Importer_Form_Presentation_Overlay::safe_presentation_value( $style ) ) {
				continue;
			}
			$styles[ $key ] = $style;
		}
		return $styles;
	}

	/** @param mixed $items @return array<int,array<string,mixed>> */
	private static function context_items( mixed $items ): array {
		if ( ! is_array( $items ) ) {
			return array();
		}
		$context = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['text'] ?? null ) || '' === trim( $item['text'] ) ) {
				continue;
			}
			$text  = substr( preg_replace( '/\s+/', ' ', trim( $item['text'] ) ) ?? '', 0, 200 );
			$class = self::context_class( $item['class'] ?? null );
			// Retain both classes and resolved facts. The materializer chooses their
			// cascade placement without inferring ownership from a class token.
			$styles = self::context_styles( $item['styles'] ?? null );
			// The source element identity joins this copy to its source graph node.
			$selector = is_string( $item['source_selector'] ?? null ) && '' !== trim( $item['source_selector'] ) && strlen( $item['source_selector'] ) <= 2048 && ! preg_match( '/[\x00-\x1f{};]/', $item['source_selector'] ) ? $item['source_selector'] : '';
			// The producer reports copy the source hides unconditionally (status
			// text a form builder shows only after submission) with the deciding
			// declaration; it is carried so the materializer can leave it out.
			$hidden = self::context_hidden( $item['hidden'] ?? null );
			if ( 'heading' === ( $item['type'] ?? '' ) ) {
				$context[] = self::context_row(
					array(
						'type'  => 'heading',
						'level' => min( 6, max( 1, (int) ( $item['level'] ?? 2 ) ) ),
						'text'  => $text,
					),
					$class,
					$styles,
					$selector,
					$hidden
				);
			} elseif ( 'paragraph' === ( $item['type'] ?? '' ) ) {
				$context[] = self::context_row(
					array(
						'type' => 'paragraph',
						'text' => $text,
					),
					$class,
					$styles,
					$selector,
					$hidden
				);
			}
		}
		return $context;
	}

	/**
	 * A context row with its optional facts appended only when present.
	 *
	 * @param array<string,mixed> $row @param array<string,string> $styles @param array<string,string>|null $hidden
	 * @return array<string,mixed>
	 */
	private static function context_row( array $row, string $class_name, array $styles, string $selector, ?array $hidden ): array {
		if ( '' !== $class_name ) {
			$row['class'] = $class_name;
		}
		if ( array() !== $styles ) {
			$row['styles'] = $styles;
		}
		if ( '' !== $selector ) {
			$row['source_selector'] = $selector;
		}
		if ( null !== $hidden ) {
			$row['hidden'] = $hidden;
		}
		return $row;
	}

	/**
	 * A producer `hidden` fact: the `display: none` or `visibility: hidden|collapse`
	 * declaration that hides a context item in every source condition.
	 *
	 * @return array{property:string,value:string,selector?:string,source_path?:string}|null
	 */
	public static function context_hidden( mixed $hidden ): ?array {
		if ( ! is_array( $hidden ) ) {
			return null;
		}
		$property = $hidden['property'] ?? null;
		$value    = $hidden['value'] ?? null;
		if ( ! ( 'display' === $property && 'none' === $value ) && ! ( 'visibility' === $property && in_array( $value, array( 'hidden', 'collapse' ), true ) ) ) {
			return null;
		}
		$fact = array(
			'property' => $property,
			'value'    => $value,
		);
		foreach ( array( 'selector', 'source_path' ) as $key ) {
			if ( is_string( $hidden[ $key ] ?? null ) && '' !== trim( $hidden[ $key ] ) && strlen( $hidden[ $key ] ) <= 2048 && ! preg_match( '/[\x00-\x1f{}]/', $hidden[ $key ] ) ) {
				$fact[ $key ] = $hidden[ $key ];
			}
		}
		return $fact;
	}

	/** @param array<string,mixed> $presentation @return array{text:string,classes:array<int,string>}|null */
	private static function submit_presentation( array $presentation ): ?array {
		$text = isset( $presentation['text'] ) && is_scalar( $presentation['text'] ) ? trim( (string) $presentation['text'] ) : '';
		if ( '' === $text ) {
			return null;
		}
		$row           = array(
			'text'    => substr( $text, 0, 200 ),
			'classes' => self::class_tokens( $presentation['classes'] ?? null, 16, true ),
		);
		$label_classes = self::class_tokens( $presentation['label_classes'] ?? null, 16, true );
		if ( array() !== $label_classes ) {
			$row['label_classes'] = $label_classes;
		}
		return $row;
	}

	/** @param array<string,mixed> $row @param array<int,string> $keys */
	private static function first_scalar( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				return (string) $row[ $key ];
			}
		}
		return '';
	}
}
