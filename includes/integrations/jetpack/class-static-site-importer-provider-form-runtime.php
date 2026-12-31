<?php
/**
 * Runtime presentation projection for materialized provider forms.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Generated companions inline the shared constants and have no importer dependency.
if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) && is_file( dirname( __DIR__, 2 ) . '/class-static-site-importer-form-fallback-contract.php' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-fallback-contract.php';
}

/** Keeps source form presentation attached to provider-rendered controls. */
final class Static_Site_Importer_Provider_Form_Runtime_V1 {
	/** Block metadata key carrying a button's accessible name apart from its caption. */
	public const ACCESSIBLE_NAME_METADATA = 'staticSiteImporterAccessibleName';

	/** CSS class grammars shared by materialization and the packaged runtime. */
	public const SCOPE_PATTERN = Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN;
	public const NODE_PATTERN  = Static_Site_Importer_Form_Fallback_Contract::NODE_PATTERN;

	/** Whether hooks have already been registered in this request. */
	private static bool $registered = false;

	/** Marks a control, or the label of a choice, that the source disables. */
	public const DISABLED_CLASS = 'ssi-disabled-control';

	/** Prefix of a source class of the element around each choice of a group. */
	public const OPTION_BOX_MARKER = 'ssi-option-box--';

	/** Marks a source group framing one provider control and its decoration. */
	public const CONTROL_FRAME_CLASS = Static_Site_Importer_Form_Fallback_Contract::CONTROL_FRAME_CLASS;

	/** Admit only the portable subset also enforced by Blocks Engine's SourceDom. */
	public static function valid_inline_svg( string $markup ): bool {
		if ( '' === trim( $markup ) || str_contains( $markup, '<?' ) || preg_match( '/<!\s*(?:doctype|entity)\b/i', $markup ) || preg_match( '/&(?!(?:amp|lt|gt|quot|apos);)/i', $markup ) ) {
			return false;
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadXML( $markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || ! $document->documentElement instanceof \DOMElement || 'svg' !== strtolower( $document->documentElement->tagName ) ) {
			return false;
		}
		$allowed = array_flip( array( 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'text', 'tspan', 'title', 'desc', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'marker', 'filter', 'feblend', 'fecolormatrix', 'fecomposite', 'fegaussianblur', 'femerge', 'femergenode', 'feoffset', 'feflood', 'feturbulence' ) );
		$blocked = array_flip( array( 'href', 'xlink:href', 'src', 'style' ) );
		$nodes   = array( $document->documentElement );
		while ( ! empty( $nodes ) ) {
			$element = array_pop( $nodes );
			if ( ! isset( $allowed[ strtolower( $element->tagName ) ] ) ) {
				return false;
			}
			foreach ( $element->attributes as $attribute ) {
				$name  = strtolower( $attribute->name );
				$value = trim( $attribute->value );
				if ( str_starts_with( $name, 'on' ) || isset( $blocked[ $name ] ) || ( str_contains( $name, ':' ) && ! in_array( $name, array( 'xmlns', 'xml:lang', 'xml:space' ), true ) ) || preg_match( '/(?:^|[^a-z])url\s*\(/i', $value ) ) {
					return false;
				}
			}
			foreach ( $element->childNodes as $child ) {
				if ( $child instanceof \DOMElement ) {
					$nodes[] = $child;
				}
			}
		}
		return true;
	}

	/**
	 * The inline SVG markup safe to emit into saved block markup, or null.
	 *
	 * The markup must pass the portable admission above (an element allowlist
	 * with no handlers, links or URLs) and the shared SVG sanitizer. The
	 * admission reads XML, but saved markup is parsed as HTML, and inside
	 * `title` or `desc` HTML does not honor CDATA sections, so text the XML
	 * reader saw as inert can become live HTML. The captured markup is kept
	 * only when it carries no comment, CDATA or other `<!` construct;
	 * otherwise its sanitized serialization, which writes that text escaped,
	 * is emitted.
	 *
	 * @param string $markup Captured inline SVG.
	 */
	public static function sanitized_inline_svg( string $markup ): ?string {
		if ( ! self::valid_inline_svg( $markup ) ) {
			return null;
		}
		if ( ! class_exists( 'Static_Site_Importer_Svg_Sanitizer' ) ) {
			require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-svg-sanitizer.php';
		}
		$result = Static_Site_Importer_Svg_Sanitizer::sanitize( $markup );
		if ( null === $result['svg'] || ! self::valid_inline_svg( $result['svg'] ) ) {
			return null;
		}
		return str_contains( $markup, '<!' ) ? $result['svg'] : $markup;
	}

	/**
	 * Admit a bounded list of captured inline SVG parts for a submit button.
	 *
	 * Every part must pass the portable inline-SVG admission on its own; the
	 * list is capped so one captured control cannot grow the saved markup
	 * without bound.
	 *
	 * An empty icon-font element (see icon_glyph_markup()) is admitted as is:
	 * it carries only class tokens, and its class rules paint the glyph.
	 *
	 * @param mixed $parts Candidate list of SVG markup strings.
	 * @return array<int,string>
	 */
	public static function valid_icon_parts( mixed $parts ): array {
		if ( ! is_array( $parts ) || ! array_is_list( $parts ) ) {
			return array();
		}
		$valid = array();
		foreach ( $parts as $part ) {
			$clean = is_string( $part ) && '' !== trim( $part ) && strlen( $part ) <= 12288 ? ( self::is_icon_glyph_markup( $part ) ? $part : self::sanitized_inline_svg( $part ) ) : null;
			if ( null === $clean ) {
				continue;
			}
			$valid[] = $clean;
			if ( 4 === count( $valid ) ) {
				break;
			}
		}
		return $valid;
	}



	/**
	 * Saved markup for an empty icon-font element (`<i class="fa-solid
	 * fa-paper-plane">`) the source places beside a button caption. Only the
	 * tag (`i` or `span`) and plain class tokens survive; anything else is
	 * refused.
	 *
	 * @param mixed $tag     Source tag name.
	 * @param mixed $classes Source class list.
	 * @return string|null
	 */
	public static function icon_glyph_markup( mixed $tag, mixed $classes ): ?string {
		if ( ! in_array( $tag, array( 'i', 'span' ), true ) || ! is_string( $classes ) ) {
			return null;
		}
		$tokens = preg_split( '/\s+/', trim( $classes ), -1, PREG_SPLIT_NO_EMPTY );
		if ( empty( $tokens ) || count( $tokens ) > 16 ) {
			return null;
		}
		$markup = '<' . $tag . ' class="' . implode( ' ', $tokens ) . '" aria-hidden="true"></' . $tag . '>';
		return self::is_icon_glyph_markup( $markup ) ? $markup : null;
	}

	/** Whether markup is exactly one empty, class-only icon-font element. */
	private static function is_icon_glyph_markup( string $markup ): bool {
		return 1 === preg_match( '#^<(i|span) class="[A-Za-z0-9_:./-]{1,64}(?: [A-Za-z0-9_:./-]{1,64}){0,15}" aria-hidden="true"></\1>$#D', $markup );
	}

	/** Register inert-unless-marked provider projection hooks. */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'add_filter' ) ) {
			return;
		}
		self::$registered = true;
		add_filter( 'grunion_contact_form_field_html', array( __CLASS__, 'project_wrapper_classes' ) );
		add_filter( 'grunion_contact_form_field_html', array( __CLASS__, 'project_choice_values' ), 30 );
		add_filter( 'grunion_contact_form_field_html', array( __CLASS__, 'project_disabled_controls' ), 30 );
		add_filter( 'jetpack_contact_form_html', array( __CLASS__, 'project_form_container_scope' ) );
		add_filter( 'jetpack_contact_form_html', array( __CLASS__, 'project_source_submit_controls' ) );
		add_filter( 'jetpack_contact_form_html', array( __CLASS__, 'project_control_frames' ) );
		add_filter( 'render_block_core/button', array( __CLASS__, 'project_submit_presentation' ), 10, 2 );
		add_filter( 'render_block_core/button', array( __CLASS__, 'project_button_accessible_name' ), 10, 2 );
		add_filter( 'shortcode_atts_contact-field', array( __CLASS__, 'project_help_text_attribute' ), 10, 3 );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'mark_editable_field_text' ) );
	}

	/**
	 * Keep a field's label and placeholder editable inside a `contentOnly` lock.
	 *
	 * The editor disables every block in such a section that declares no
	 * content attribute. Jetpack declares its choice text as content, but not
	 * its label or placeholder text, so neither could be selected. A role
	 * Jetpack declares itself is kept. This only describes the attribute to
	 * the editor: saved markup and the front end do not change.
	 */
	public static function mark_editable_field_text(): void {
		wp_add_inline_script(
			'wp-blocks',
			<<<'JS'
wp.hooks.addFilter( 'blocks.registerBlockType', 'static-site-importer/form-field-text', function ( settings, name ) {
	var key = { 'jetpack/label': 'label', 'jetpack/input': 'placeholder', 'jetpack/phone-input': 'placeholder' }[ name ];
	var attribute = key && settings.attributes && settings.attributes[ key ];
	if ( ! attribute || attribute.role ) {
		return settings;
	}
	var attributes = Object.assign( {}, settings.attributes );
	attributes[ key ] = Object.assign( {}, attribute, { role: 'content' } );
	return Object.assign( {}, settings, { attributes: attributes } );
} );
JS
		);
	}

	/**
	 * Move each marked control frame around its rendered provider control.
	 *
	 * A source frame that held one control and its decoration (a leading
	 * icon) stays a group in the saved form, holding the decoration and the
	 * provider field; the field renders the caption and the control together.
	 * The frame belongs around the control alone, as in the source: the field
	 * keeps its caption, and the frame (its element and its decoration) takes
	 * the control's place inside the field, so the decoration centres against
	 * the control and paints above it. The field wrapper generates no box of
	 * its own (`display:contents`), so its caption and the frame stand in the
	 * frame's former parent arrangement, as the source caption and frame did.
	 * Jetpack's conditional hiding stays `!important` and still applies.
	 * A control deeper in the frame keeps the elements between them, and an
	 * option list beside it stays beside it.
	 * A frame without exactly one field holding one bare control keeps its
	 * place; only its marker is dropped.
	 *
	 * @param string $html Jetpack's rendered contact form HTML.
	 * @return string
	 */
	public static function project_control_frames( string $html ): string {
		if ( ! str_contains( $html, self::CONTROL_FRAME_CLASS ) || strlen( $html ) > 1048576 ) {
			return $html;
		}
		$marker = '/<(div|span)\b[^>]*\bclass=("|\')(?:[^"\']*\s)?' . self::CONTROL_FRAME_CLASS . '(?:\s[^"\']*)?\2[^>]*>/i';
		$offset = 0;
		while ( preg_match( $marker, $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $match[0][1];
			$open  = self::without_class_token( $match[0][0], self::CONTROL_FRAME_CLASS );
			$tag   = strtolower( $match[1][0] );
			$close = '</' . $tag . '>';
			$end   = self::element_end( $html, $start, $tag );
			if ( null === $end ) {
				return $html;
			}
			$inner  = substr( $html, $start + strlen( $match[0][0] ), $end - $start - strlen( $match[0][0] ) - strlen( $close ) );
			$moved  = self::framed_field( $open, $inner, $close );
			$frame  = $moved ?? $open . $inner . $close;
			$html   = substr( $html, 0, $start ) . $frame . substr( $html, $end );
			$offset = $start + strlen( $frame );
		}
		return $html;
	}

	/**
	 * The provider field of a frame's content, with the frame around its control.
	 *
	 * @param string $open  The frame's opening tag, marker removed.
	 * @param string $inner The frame's content: decoration and one field.
	 * @param string $close The frame's closing tag.
	 * @return string|null
	 */
	private static function framed_field( string $open, string $inner, string $close ): ?string {
		if ( ! preg_match_all( '/<div\b[^>]*\bclass=("|\')(?:[^"\']*\s)?grunion-field-wrap(?:\s[^"\']*)?\1[^>]*>/i', $inner, $fields, PREG_OFFSET_CAPTURE ) || 1 !== count( $fields[0] ) ) {
			return null;
		}
		$field_start = $fields[0][0][1];
		$field_end   = self::element_end( $inner, $field_start );
		if ( null === $field_end ) {
			return null;
		}
		$field    = substr( $inner, $field_start, $field_end - $field_start );
		$controls = preg_match_all( '/<input\b(?![^>]*\btype\s*=\s*("|\')(?:checkbox|radio|hidden|file|submit|button|image|reset)\1)[^>]*>|<textarea\b[^>]*>.*?<\/textarea>/is', $field, $found, PREG_OFFSET_CAPTURE );
		if ( 1 !== $controls ) {
			return null;
		}
		$control = $found[0][0][0];
		$at      = $found[0][0][1];
		$before  = substr( $inner, 0, $field_start );
		$after   = substr( $inner, $field_end );
		$field   = substr( $field, 0, $at ) . $open . $before . $control . $after . $close . substr( $field, $at + strlen( $control ) );
		$opening = strpos( $field, '>' );
		if ( false === $opening ) {
			return null;
		}
		$tag = substr( $field, 0, $opening + 1 );
		if ( preg_match( '/\sstyle=("|\')(.*?)\1/is', $tag, $style, PREG_OFFSET_CAPTURE ) ) {
			$value = trim( $style[2][0] );
			$value = 'display:contents' . ( '' === $value ? '' : ';' . $value );
			$tag   = substr( $tag, 0, $style[2][1] ) . $value . substr( $tag, $style[2][1] + strlen( $style[2][0] ) );
		} else {
			$tag = substr( $tag, 0, 4 ) . ' style="display:contents"' . substr( $tag, 4 );
		}
		return $tag . substr( $field, $opening + 1 );
	}

	/** The offset just past the closing tag of the `$tag` element opened at `$start`. */
	private static function element_end( string $html, int $start, string $tag = 'div' ): ?int {
		$depth = 0;
		if ( preg_match_all( '/<(\/?)' . $tag . '\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $start ) ) {
			foreach ( $tags as $match ) {
				$depth += '' === $match[1][0] ? 1 : -1;
				if ( 0 === $depth ) {
					return $match[0][1] + strlen( $match[0][0] );
				}
			}
		}
		return null;
	}

	/** An opening tag without one class token. */
	private static function without_class_token( string $tag, string $token ): string {
		return (string) ( preg_replace_callback(
			'/\bclass=("|\')(.*?)\1/s',
			static function ( array $matches ) use ( $token ): string {
				$tokens = preg_split( '/\s+/', trim( $matches[2] ) );
				return 'class=' . $matches[1] . implode( ' ', array_diff( false === $tokens ? array() : $tokens, array( $token ) ) ) . $matches[1];
			},
			$tag,
			1
		) ?? $tag );
	}

	/**
	 * Stamp the form scope onto Jetpack's container wrapper.
	 *
	 * Jetpack renders the container div outside the saved block wrapper and
	 * keeps the block's CSS classes off it (they would confuse layout
	 * support). That container now holds the source form's slot in its
	 * parent's layout, so it carries the scope class and the provider overlay
	 * can size it like the source form. The scope class is inert without the
	 * overlay's container rule, and a rendered form without one carries no
	 * scope, so forms the importer did not seed stay untouched.
	 *
	 * @param string $html Jetpack's rendered contact form HTML.
	 * @return string
	 */
	public static function project_form_container_scope( string $html ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag(
			array(
				'tag_name'   => 'DIV',
				'class_name' => 'jetpack-contact-form-container',
			)
		) || ! $tags->set_bookmark( 'container' ) ) {
			return $html;
		}
		// Jetpack emits a DIV container. A confirmation or fallback without
		// a form block must not pick up a later or nested form's scope.
		$depth = 1;
		while ( $tags->next_tag(
			array(
				'tag_name'    => 'DIV',
				'tag_closers' => 'visit',
			)
		) ) {
			if ( $tags->is_tag_closer() ) {
				if ( 0 === --$depth ) {
					break;
				}
				continue;
			}
			++$depth;
			if ( $tags->has_class( 'jetpack-contact-form-container' ) ) {
				break;
			}
			if ( ! $tags->has_class( 'wp-block-jetpack-contact-form' ) ) {
				continue;
			}
			foreach ( $tags->class_list() as $class ) {
				if ( preg_match( '/^' . self::SCOPE_PATTERN . '$/D', $class ) && $tags->seek( 'container' ) ) {
					$tags->add_class( $class );
					// WordPress ignores a watch directive with a `--` suffix, so
					// Jetpack never brings a sent form's confirmation into view.
					// `---` is the name WordPress reads.
					$scroll = $tags->get_attribute( 'data-wp-watch--scroll-to-wrapper' );
					if ( is_string( $scroll ) ) {
						$tags->remove_attribute( 'data-wp-watch--scroll-to-wrapper' );
						$tags->set_attribute( 'data-wp-watch---scroll-to-wrapper', $scroll );
					}
					return $tags->get_updated_html();
				}
			}
			break;
		}
		return $html;
	}

	/** Remove only Jetpack's legacy fallback button from explicitly buttonless source forms. */
	public static function project_source_submit_controls( string $html ): string {
		if ( ! preg_match( '/\bclass=([\"\'])[^\"\']*\bssi-source-no-submit\b[^\"\']*\1/', $html ) ) {
			return $html;
		}
		// Keep the error wrapper and hidden submission/nonce inputs, but not
		// the legacy paragraph's margins (a buttonless form has no such box).
		$html = (string) preg_replace( '/<button\b(?=[^>]*\btype=([\"\'])submit\1)[^>]*>.*?<\/button>/is', '', $html );
		return (string) preg_replace( '/<p\b[^>]*\bclass=([\"\'])contact-submit\1[^>]*>(.*?)<\/p>/is', '$2', $html );
	}

	/** Carry source choices in className, referencing durable non-autoloaded data for large lists. */
	public static function choice_token( mixed $options ): string {
		if ( ! is_array( $options ) || ! array_is_list( $options ) || count( $options ) < 1 || count( $options ) > 500 ) {
			return '';
		}
		$values         = array();
		$selected_count = 0;
		$labels         = array();
		foreach ( $options as $option ) {
			if ( is_array( $option ) && ! empty( $option['placeholder'] ) ) {
				continue;
			}
			if ( ! is_array( $option ) || ! is_string( $option['label'] ?? null ) || ! is_string( $option['value'] ?? null ) || '' === trim( $option['label'] ) || strlen( $option['label'] ) > 200 || strlen( $option['value'] ) > 200 || isset( $labels[ $option['label'] ] ) ) {
				return '';
			}
			$labels[ $option['label'] ] = true;
			$selected_count            += ! empty( $option['selected'] ) ? 1 : 0;
			if ( $selected_count > 1 ) {
				return '';
			}
			$values[] = array_merge( array( $option['label'], $option['value'], ! empty( $option['selected'] ) ), empty( $option['disabled'] ) ? array() : array( true ) );
		}
		if ( array() === $values ) {
			return '';
		}
		$json = wp_json_encode( $values );
		if ( ! is_string( $json ) || strlen( $json ) > 262144 ) {
			return '';
		}
		$encoded = base64_encode( $json ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes bounded choice data for a persisted CSS-class transport token, not obfuscation.
		if ( count( $options ) <= 32 && strlen( $encoded ) <= 8192 ) {
			return 'ssi-choice-' . rtrim( strtr( $encoded, '+/', '-_' ), '=' );
		}
		$hash = hash( 'sha256', $json );
		$key  = 'ssi_choice_' . $hash;
		if ( get_option( $key ) !== $values ) {
			update_option( $key, $values, false );
		}
		// Do not claim preservation if persistence failed.
		return get_option( $key ) === $values ? 'ssi-choice-ref-' . $hash : '';
	}

	/** Disable the control of a field, or of one choice, that carries the disabled class. */
	public static function project_disabled_controls( string $html ): string {
		if ( ! str_contains( $html, self::DISABLED_CLASS ) ) {
			return $html;
		}
		// Jetpack repeats a field's input and checkbox classes on its wrapper, each with `-wrap`.
		$tags     = new WP_HTML_Tag_Processor( $html );
		$field    = false;
		$in_label = false;
		while ( $tags->next_tag() ) {
			if ( true === $tags->has_class( self::DISABLED_CLASS . '-wrap' ) ) {
				$field = true;
			} elseif ( 'LABEL' === $tags->get_tag() ) {
				$in_label = true === $tags->has_class( self::DISABLED_CLASS );
			} elseif ( ( $field || $in_label ) && in_array( $tags->get_tag(), array( 'BUTTON', 'INPUT', 'SELECT', 'TEXTAREA' ), true ) ) {
				$tags->set_attribute( 'disabled', true );
			}
		}
		return $tags->get_updated_html();
	}

	/** Apply the captured native option values and selected state to Jetpack's select. */
	public static function project_choice_values( string $html ): string {
		if ( strlen( $html ) > 262144 || ! preg_match( '/\bssi-choice-([A-Za-z0-9_-]{1,8192})\b/', $html, $matches ) ) {
			return $html;
		}
		$token = $matches[1];
		if ( preg_match( '/^ref-([a-f0-9]{64})(?:-wrap)?$/D', $token, $reference ) ) {
			$data = get_option( 'ssi_choice_' . $reference[1] );
			$json = wp_json_encode( $data );
			if ( ! self::valid_choice_data( $data, 500 ) || ! is_string( $json ) || strlen( $json ) > 262144 || hash( 'sha256', $json ) !== $reference[1] ) {
				return $html;
			}
		} else {
			$json = base64_decode( strtr( $matches[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the persisted choice-data transport token before validating its shape.
			$data = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( ! is_array( $data ) && str_ends_with( $matches[1], '-wrap' ) ) {
				$json = base64_decode( strtr( substr( $matches[1], 0, -5 ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the same token after removing Jetpack's appended wrapper suffix.
				$data = is_string( $json ) ? json_decode( $json, true ) : null;
			}
			if ( ! self::valid_choice_data( $data, 32 ) ) {
				return $html;
			}
		}
		if ( ! str_contains( $html, '<select' ) ) {
			return $html;
		}
		$tags    = self::editable_tags( $html );
		$edits   = array();
		$ordinal = 0;
		$option  = null;
		while ( isset( $data[ $ordinal ] ) && $tags->next_tag(
			array(
				'tag_name'    => 'OPTION',
				'tag_closers' => 'visit',
			)
		) ) {
			if ( ! $tags->is_tag_closer() ) {
				$option = $tags->span();
				continue;
			}
			if ( null === $option ) {
				continue;
			}
			[ $start, $length ]           = $option;
			$option                       = null;
			[ $close ]                    = $tags->span();
			[ $label, $value, $selected ] = $data[ $ordinal ];
			$body                         = substr( $html, $start + $length, $close - $start - $length );
			if ( html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $label ) {
				continue;
			}
			++$ordinal;
			$opening = self::editable_tags( substr( $html, $start, $length ) );
			$opening->next_tag();
			$opening->remove_with_space( 'value' );
			$opening->remove_with_space( 'selected' );
			// Keep the provider's other attributes first and the source pair last.
			$disabled = isset( $data[ $ordinal - 1 ][3] ) ? ' disabled="disabled"' : '';
			$attrs    = ' value="' . htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"' . ( $selected ? ' selected="selected"' : '' ) . $disabled;
			$edits[]  = array( $start, $length, substr( $opening->get_updated_html(), 0, -1 ) . $attrs . '>' );
		}
		if ( count( $data ) !== $ordinal ) {
			return $html;
		}
		foreach ( array_reverse( $edits ) as [ $start, $length, $opening ] ) {
			$html = substr_replace( $html, $opening, $start, $length );
		}
		return $html;
	}

	/** Validate inline and stored choices before projection: label, value, selected and, on a disabled one, true. */
	private static function valid_choice_data( mixed $data, int $limit ): bool {
		if ( ! is_array( $data ) || ! array_is_list( $data ) || empty( $data ) || count( $data ) > $limit ) {
			return false;
		}
		$labels   = array();
		$selected = 0;
		foreach ( $data as $option ) {
			if ( ! is_array( $option ) || ! array_is_list( $option ) || ! in_array( count( $option ), array( 3, 4 ), true ) || true !== ( $option[3] ?? true ) || ! is_string( $option[0] ) || ! is_string( $option[1] ) || ! is_bool( $option[2] ) || '' === trim( $option[0] ) || strlen( $option[0] ) > 200 || strlen( $option[1] ) > 200 || isset( $labels[ $option[0] ] ) ) {
				return false;
			}
			$labels[ $option[0] ] = true;
			$selected            += $option[2] ? 1 : 0;
			if ( $selected > 1 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Jetpack's field block stores help as `helpText`; the shortcode renderer
	 * reads `helptext`. Copy the block attribute onto the shortcode key so a
	 * source-authored description actually renders.
	 *
	 * @param array<string,mixed> $out   Shortcode attributes after defaults.
	 * @param array<string,mixed> $pairs Unused default pairs.
	 * @param array<string,mixed> $atts  Original block/shortcode attributes.
	 * @return array<string,mixed>
	 */
	public static function project_help_text_attribute( array $out, array $pairs, array $atts ): array {
		unset( $pairs );
		$help_text = $out['helptext'] ?? null;
		if ( is_string( $help_text ) && '' !== trim( $help_text ) ) {
			return $out;
		}
		$block_help = $atts['helpText'] ?? null;
		if ( is_string( $block_help ) && '' !== trim( $block_help ) ) {
			$out['helptext'] = $block_help;
		}
		return $out;
	}









	/**
	 * Apply a source button's accessible name to its rendered control. Core's
	 * button saves no `aria-label`, so the importer records the name in block
	 * metadata when it differs from the visible caption
	 * (`<button aria-label="Request email updates">↗</button>`).
	 *
	 * @param string              $html  Rendered button block.
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	public static function project_button_accessible_name( string $html, array $block = array() ): string {
		$name = $block['attrs']['metadata'][ self::ACCESSIBLE_NAME_METADATA ] ?? null;
		if ( ! is_string( $name ) || '' === trim( $name ) ) {
			return $html;
		}
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		// Parse the control's attributes, so an aria-label written inside
		// another attribute's value is neither mistaken for one nor split.
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			if ( ! in_array( $tags->get_tag(), array( 'BUTTON', 'A' ), true ) ) {
				continue;
			}
			if ( null === $tags->get_attribute( 'aria-label' ) ) {
				$tags->set_attribute( 'aria-label', trim( $name ) );
			}
			break;
		}
		return $tags->get_updated_html();
	}

	/** Move source submit presentation from Core's wrapper onto its button control. */
	public static function project_submit_presentation( string $html, array $block = array() ): string {
		$class_name = isset( $block['attrs']['className'] ) && is_string( $block['attrs']['className'] ) ? $block['attrs']['className'] : '';
		if ( ! str_contains( $class_name, 'ssi-source-submit--' ) && ! str_contains( $class_name, 'ssi-source-semantic-wrapper-' ) ) {
			return $html;
		}
		$tags = self::editable_tags( $html );
		while ( $tags->next_tag() ) {
			$classes = $tags->get_attribute( 'class' );
			if ( ! is_string( $classes ) ) {
				continue;
			}
			$source_classes = array();
			$output         = array();
			$tokens         = preg_split( '/\s+/', trim( $classes ) );
			foreach ( false === $tokens ? array() : $tokens as $candidate ) {
				if ( ! preg_match( '/^ssi-source-submit--([A-Za-z_][A-Za-z0-9_:-]{0,79})$/D', $candidate, $marker ) ) {
					$output[] = $candidate;
				} elseif ( preg_match( '/^m[trblxyse]?-/', $marker[1] ) ) {
					$output[] = $marker[1];
				} else {
					$source_classes[] = $marker[1];
				}
			}
			$tags->set_preserving_quote( 'class', implode( ' ', $output ) );
			if ( array() !== $source_classes && ( 'BUTTON' === $tags->get_tag() || $tags->next_tag( array( 'tag_name' => 'BUTTON' ) ) ) ) {
				$existing = $tags->get_attribute( 'class' );
				$tags->set_preserving_quote( 'class', ( is_string( $existing ) ? $existing . ' ' : '' ) . implode( ' ', array_unique( $source_classes ) ), true );
			}
			break;
		}
		return $tags->get_updated_html();
	}

	/**
	 * Move help presentation classes from the field shell to its description.
	 *
	 * @param string $html Provider field HTML.
	 * @return string
	 */
	private static function project_help_classes( string $html ): string {
		$classes = array();
		$html    = preg_replace_callback(
			'/\bclass=(["\'])(.*?)\1/s',
			static function ( array $matches ) use ( &$classes ): string {
				if ( ! preg_match( '/\bgrunion-field-[A-Za-z0-9_-]+-wrap\b/', $matches[2] ) ) {
					return $matches[0];
				}
				$output = array();
				$tokens = preg_split( '/\s+/', trim( $matches[2] ) );
				foreach ( false === $tokens ? array() : $tokens as $class_name ) {
					if ( preg_match( '/^ssi-source-help--([A-Za-z_][A-Za-z0-9_-]{0,79})-wrap$/D', $class_name, $marker ) ) {
						$classes[] = $marker[1];
					} else {
						$output[] = $class_name;
					}
				}
				return 'class=' . $matches[1] . implode( ' ', $output ) . $matches[1];
			},
			$html
		) ?? $html;
		if ( array() === $classes ) {
			return $html;
		}
		return preg_replace_callback(
			'/\bclass=(["\'])([^"\']*\bcontact-form__field-help\b[^"\']*)\1/',
			static fn ( array $matches ): string => 'class=' . $matches[1] . $matches[2] . ' ' . implode( ' ', array_unique( $classes ) ) . $matches[1],
			$html
		) ?? $html;
	}

	/**
	 * Put each choice of a group back into the source element that held it.
	 *
	 * Its classes travel on the option list as `ssi-option-box--` markers, once
	 * for all choices. They name the new element, so the source stylesheet
	 * styles it, such as cutting off what the choice draws beyond it.
	 */
	private static function with_option_boxes( string $html ): string {
		$marker = '/^' . self::OPTION_BOX_MARKER . '([A-Za-z_][A-Za-z0-9_-]{0,79})$/D';
		if ( ! preg_match( '/<div\b[^>]*\bclass=("|\')([^"\']*\b' . self::OPTION_BOX_MARKER . '[^"\']*)\1[^>]*>/i', $html, $list, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$start  = $list[0][1];
		$end    = self::element_end( $html, $start );
		$tokens = preg_split( '/\s+/', trim( $list[2][0] ) );
		$marked = false === $tokens ? false : preg_grep( $marker, $tokens );
		$kept   = false === $tokens ? false : preg_grep( $marker, $tokens, PREG_GREP_INVERT );
		if ( null === $end || false === $marked || false === $kept ) {
			return $html;
		}
		$classes = array_map( static fn( string $name ): string => substr( $name, strlen( self::OPTION_BOX_MARKER ) ), $marked );
		$open    = str_replace( $list[2][0], implode( ' ', $kept ), $list[0][0] );
		$choices = substr( $html, $start + strlen( $list[0][0] ), $end - $start - strlen( $list[0][0] ) );
		$boxed   = preg_replace( '/<label\b[^>]*>.*?<\/label>/is', '<div class="' . implode( ' ', $classes ) . '">$0</div>', $choices );
		return is_string( $boxed ) ? substr( $html, 0, $start ) . $open . $boxed . substr( $html, $end ) : $html;
	}

	/** Apply field help, choice label, phone destination and native sizing hooks. */
	public static function project_wrapper_classes( string $html ): string {
		$html = self::with_option_boxes( $html );
		// A telephone field without the country selector renders as a plain tel
		// input ($is_plain_tel). It has no shell, carrier, or prefix box for those
		// hooks to style.
		$html                      = self::project_help_classes( $html );
		$html                      = self::with_control_box( $html );
		$choice_label              = array();
		$phone_destination_classes = array();
		$textarea_rows             = null;
		$intrinsic_width           = null;
		$is_phone                  = (bool) preg_match( '/\bclass=(["\'])[^"\']*\bgrunion-field-(?:phone|telephone)-wrap\b[^"\']*\1/i', $html );
		$is_plain_tel              = $is_phone && ! str_contains( $html, 'jetpack-field__input-phone-wrapper' );
		$projected                 = preg_replace_callback(
			'/\bclass=(["\'])(.*?)\1/s',
			static function ( array $matches ) use ( $is_plain_tel, &$choice_label, &$phone_destination_classes, &$textarea_rows, &$intrinsic_width ): string {
				$classes        = preg_split( '/\s+/', trim( $matches[2] ) );
				$classes        = false === $classes ? array() : $classes;
				$is_wrapper     = (bool) array_filter( $classes, static fn ( string $class_name ): bool => 1 === preg_match( '/^grunion-field-[A-Za-z0-9_-]+-wrap$/D', $class_name ) );
				$is_phone_shell = in_array( 'jetpack-field__input-phone-wrapper', $classes, true );
				$output         = array();
				foreach ( $classes as $class_name ) {
					$transport = $is_wrapper && str_ends_with( $class_name, '-wrap' ) ? substr( $class_name, 0, -5 ) : $class_name;
					if ( preg_match( '/^ssi-source-choice-label--([A-Za-z_][A-Za-z0-9_-]{0,79})$/D', $transport, $marker ) ) {
						if ( $is_wrapper ) {
							$choice_label[] = $marker[1];
						}
						continue;
					}
					if ( preg_match( '/^ssi-textarea-rows-([1-9][0-9]{0,1})$/D', $class_name, $marker ) ) {
						$textarea_rows = $marker[1];
						continue;
					}
					if ( preg_match( '/^ssi-intrinsic-width-([1-9][0-9]{0,8})$/D', $class_name, $marker ) ) {
						$intrinsic_width = $marker[1];
						continue;
					}
					if ( $is_plain_tel && 1 === preg_match( '/^' . self::NODE_PATTERN . '-destination-(?:shell|carrier|prefix)$/D', $class_name ) ) {
						// Their resets (flex layout, zero padding and border) would
						// land on the input itself and override its captured box.
						continue;
					}
					if ( $is_phone_shell && 1 === preg_match( '/^' . self::NODE_PATTERN . '-destination-(?:primary|carrier|prefix)$/D', $class_name ) ) {
						$phone_destination_classes[] = $class_name;
						continue;
					}
					if ( $is_wrapper && 1 === preg_match( '/^' . self::NODE_PATTERN . '-wrap$/D', $class_name ) ) {
						$output[] = $class_name;
						continue;
					}
					$output[] = $class_name;
				}
				return 'class=' . $matches[1] . implode( ' ', array_values( array_unique( $output ) ) ) . $matches[1];
			},
			$html
		);
		if ( ! is_string( $projected ) ) {
			return $html;
		}
		$pattern                    = $is_phone
			? '/<input\b(?=[^>]*\btype\s*=\s*(["\'])tel\1)[^>]*>/is'
			: '/<input\b[^>]*>|<textarea\b[^>]*>.*?<\/textarea>|<select\b[^>]*>.*?<\/select>/is';
		$prefix_destination_classes = array_values( array_filter( $phone_destination_classes, static fn( string $class_name ): bool => str_ends_with( $class_name, '-destination-prefix' ) ) );
		$phone_destination_classes  = array_values( array_filter( $phone_destination_classes, static fn( string $class_name ): bool => ! str_ends_with( $class_name, '-destination-prefix' ) ) );
		$wrapped                    = preg_replace_callback(
			$pattern,
			static function ( array $control_match ) use ( $is_phone, $phone_destination_classes ): string {
				if ( ! $is_phone || empty( $phone_destination_classes ) ) {
					return $control_match[0];
				}
				$value_classes   = implode( ' ', array_filter( $phone_destination_classes, static fn( string $class_name ): bool => str_ends_with( $class_name, '-destination-primary' ) ) );
				$carrier_classes = implode( ' ', array_filter( $phone_destination_classes, static fn( string $class_name ): bool => str_ends_with( $class_name, '-destination-carrier' ) ) );
				if ( '' === $value_classes ) {
					return $control_match[0];
				}
				$input = preg_replace( '/\bclass=(["\'])(.*?)\1/is', 'class=$1$2 ' . $value_classes . '$1', $control_match[0], 1 ) ?? $control_match[0];
				if ( '' !== $carrier_classes ) {
					return '<div class="' . $carrier_classes . '">' . $input . '</div>';
				}
				return $input;
			},
			$projected,
			1
		);
		$wrapped                    = is_string( $wrapped ) ? $wrapped : $projected;
		if ( ! empty( $prefix_destination_classes ) ) {
			$prefix_classes = implode( ' ', array_unique( $prefix_destination_classes ) );
			$prefixed       = preg_replace_callback(
				'/<div\b([^>]*\bclass=("|\')([^"\']*\b(?:jetpack-field__input-prefix|jetpack-custom-combobox)\b[^"\']*)\2[^>]*)>/i',
				static function ( array $matches ) use ( $prefix_destination_classes, $prefix_classes ): string {
					$existing = preg_split( '/\s+/', trim( $matches[3] ) );
					$existing = false === $existing ? array() : $existing;
					if ( array() === array_diff( $prefix_destination_classes, $existing ) ) {
						return $matches[0];
					}
					return preg_replace( '/\bclass=("|\')(.*?)\1/is', 'class=$1$2 ' . $prefix_classes . '$1', $matches[0], 1 ) ?? $matches[0];
				},
				$wrapped
			);
			$wrapped        = is_string( $prefixed ) ? $prefixed : $wrapped;
		}
		return self::with_native_sizing( self::project_choice_label( self::without_choice_clearfix( $wrapped ), $choice_label ), $textarea_rows, $intrinsic_width );
	}

	/**
	 * The provider ends its checkbox wrap with an empty clearing `<div>`. Where
	 * an imported field lays that wrap out as the source's flex or grid row, the
	 * empty item takes a second gap and narrows the label, so drop it there.
	 */
	private static function without_choice_clearfix( string $html ): string {
		if ( 1 !== preg_match( '/\bclass=(["\'])(?:[^"\']*\s)?' . self::NODE_PATTERN . '(?:-wrap)?(?:\s[^"\']*)?\1/', $html ) ) {
			return $html;
		}
		return preg_replace( '/(<div\b[^>]*\bcontact-form__checkbox-wrap\b[^>]*>.*?)<div class=(["\'])clear-form\2>\s*<\/div>\s*/s', '$1', $html, 1 ) ?? $html;
	}

	/**
	 * Render a control box's frame as a real box around the provider control.
	 *
	 * A control box's source classes travel on the provider control as
	 * `ssi-source-box--` markers beside the box's own hook. The rendered input
	 * or textarea is a replaced element: it paints no pseudo-element and takes
	 * no padding, so the frame's paint cannot state itself there. This pass
	 * moves the markers and the hook onto a new element around the control;
	 * the frame's classes name it, so the source stylesheet paints the box
	 * whatever it draws. Jetpack's shell repeats every control class with its
	 * `-wrap` suffix, so the suffixed marker copies are dropped there; a source
	 * class may itself end in `-wrap`, so the control's own markers all stay. A
	 * frame without classes is a box too: its hook alone names it. A field whose
	 * rendered control carries the markers but is no bare input or textarea
	 * keeps its markers converted in place, which leaves the frame classes
	 * where the control itself is.
	 *
	 * @param string $html Provider field HTML.
	 * @return string
	 */
	private static function with_control_box( string $html ): string {
		if ( ! self::carries_control_box( $html ) || strlen( $html ) > 262144 ) {
			return $html;
		}
		// The shell's suffixed copies of the box classes and the box hook name no rule.
		$stripped = preg_replace_callback(
			'/\bclass=("|\')(.*?)\1/s',
			static function ( array $matches ): string {
				$tokens = preg_split( '/\s+/', trim( $matches[2] ) );
				if ( false === $tokens || array() === preg_grep( '/^grunion-field(?:-[A-Za-z0-9_-]+)?-wrap$/D', $tokens ) ) {
					return $matches[0];
				}
				$keep = array();
				foreach ( $tokens as $token ) {
					if ( preg_match( '/^(?:ssi-source-(?:box|prefix)--[A-Za-z_][A-Za-z0-9_-]{0,79}|' . self::NODE_PATTERN . '-destination-box)-wrap$/D', $token ) ) {
						continue;
					}
					$keep[] = $token;
				}
				return 'class=' . $matches[1] . implode( ' ', $keep ) . $matches[1];
			},
			$html
		);
		if ( ! is_string( $stripped ) ) {
			return $html;
		}
		$html    = $stripped;
		$classes = array();
		$hook    = '';
		$wrapped = preg_replace_callback(
			'/<input\b[^>]*>|<textarea\b[^>]*>.*?<\/textarea>/is',
			static function ( array $matches ) use ( &$classes, &$hook ): string {
				$element = $matches[0];
				if ( ! self::carries_control_box( $element ) || preg_match( '/\btype\s*=\s*("|\')(?:checkbox|radio|hidden|file|submit|button|image|reset)\1/i', $element ) ) {
					return $element;
				}
				$control = preg_replace_callback(
					'/\bclass=("|\')(.*?)\1/s',
					static function ( array $attr ) use ( &$classes, &$hook ): string {
						$tokens = preg_split( '/\s+/', trim( $attr[2] ) );
						$keep   = array();
						foreach ( false === $tokens ? array() : $tokens as $token ) {
							if ( preg_match( '/^ssi-source-box--([A-Za-z_][A-Za-z0-9_-]{0,79})$/D', $token, $marker ) ) {
								$classes[ $marker[1] ] = true;
								continue;
							}
							if ( 1 === preg_match( '/^' . self::NODE_PATTERN . '-destination-box$/D', $token ) ) {
								$hook = $token;
								continue;
							}
							$keep[] = $token;
						}
						return 'class=' . $attr[1] . implode( ' ', $keep ) . $attr[1];
					},
					$element
				);
				if ( ! is_string( $control ) || ( array() === $classes && '' === $hook ) ) {
					return $element;
				}
				// The box is the frame: its hook names the overlay's rule, and the
				// frame's classes keep the source stylesheet painting it.
				$box = '' !== $hook ? array( $hook ) : array();
				return '<div class="' . implode( ' ', array_merge( $box, array_keys( $classes ) ) ) . '">' . $control . '</div>';
			},
			$html
		);
		if ( ! is_string( $wrapped ) ) {
			return $html;
		}
		if ( ! self::carries_control_box( $wrapped ) ) {
			return $wrapped;
		}
		$wrapped = self::with_phone_shell_box( $wrapped );
		if ( ! str_contains( $wrapped, 'ssi-source-box--' ) ) {
			return $wrapped;
		}
		// No bare control carried the markers: keep the frame classes where the
		// control is rather than dropping them.
		$converted = preg_replace_callback(
			'/\bclass=("|\')(.*?)\1/s',
			static function ( array $matches ): string {
				$tokens = preg_split( '/\s+/', trim( $matches[2] ) );
				$keep   = array();
				foreach ( false === $tokens ? array() : $tokens as $token ) {
					if ( preg_match( '/^ssi-source-box--([A-Za-z_][A-Za-z0-9_-]{0,79})$/D', $token, $marker ) ) {
						$keep[] = $marker[1];
						continue;
					}
					$keep[] = $token;
				}
				return 'class=' . $matches[1] . implode( ' ', $keep ) . $matches[1];
			},
			$wrapped
		);
		return is_string( $converted ) ? $converted : $html;
	}

	/** Whether provider HTML still holds a control box's markers or its hook. */
	private static function carries_control_box( string $html ): bool {
		return str_contains( $html, 'ssi-source-box--' ) || 1 === preg_match( '/(?<![A-Za-z0-9_-])' . self::NODE_PATTERN . '-destination-box(?![A-Za-z0-9_-])/', $html );
	}

	/**
	 * Wrap a country-selector telephone's phone shell in its control box.
	 *
	 * The provider renders the country trigger and the tel input together
	 * inside one shell element, which the source frame held as one box. That
	 * shell is no bare control, so the box goes around the whole shell: the
	 * caption stays outside the frame, and the trigger and input share it.
	 * The shell keeps its own classes; its box markers and hook move to the
	 * new element. The source element that held the trigger inside the frame
	 * travels as `ssi-source-prefix--` markers, which become the provider
	 * prefix's classes: that prefix stands where the source element stood.
	 *
	 * @param string $html Provider field HTML.
	 */
	private static function with_phone_shell_box( string $html ): string {
		if ( ! preg_match( '/<div\b[^>]*\bclass=("|\')([^"\']*\bjetpack-field__input-phone-wrapper\b[^"\']*)\1[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE ) || ! self::carries_control_box( $match[2][0] ) ) {
			return $html;
		}
		$start = $match[0][1];
		$depth = 0;
		$end   = null;
		if ( preg_match_all( '/<(\/?)div\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $start ) ) {
			foreach ( $tags as $tag ) {
				$depth += '' === $tag[1][0] ? 1 : -1;
				if ( 0 === $depth ) {
					$end = $tag[0][1] + strlen( $tag[0][0] );
					break;
				}
			}
		}
		if ( null === $end ) {
			return $html;
		}
		$box    = array();
		$prefix = array();
		$hook   = array();
		$tokens = preg_split( '/\s+/', trim( $match[2][0] ) );
		$keep   = array();
		foreach ( false === $tokens ? array() : $tokens as $token ) {
			if ( preg_match( '/^ssi-source-box--([A-Za-z_][A-Za-z0-9_-]{0,79})$/D', $token, $marker ) ) {
				$box[ $marker[1] ] = true;
				continue;
			}
			if ( preg_match( '/^ssi-source-prefix--([A-Za-z_][A-Za-z0-9_-]{0,79})$/D', $token, $marker ) ) {
				$prefix[ $marker[1] ] = true;
				continue;
			}
			if ( 1 === preg_match( '/^' . self::NODE_PATTERN . '-destination-box$/D', $token ) ) {
				$hook = array( $token );
				continue;
			}
			$keep[] = $token;
		}
		$opening = substr( $match[0][0], 0, $match[2][1] - $start ) . implode( ' ', $keep ) . substr( $match[0][0], $match[2][1] - $start + strlen( $match[2][0] ) );
		$shell   = $opening . substr( $html, $start + strlen( $match[0][0] ), $end - $start - strlen( $match[0][0] ) );
		if ( array() !== $prefix ) {
			$prefixed = preg_replace( '/(<div\b[^>]*\bclass=("|\')[^"\']*\bjetpack-field__input-prefix\b[^"\']*)\2/i', '$1 ' . implode( ' ', array_keys( $prefix ) ) . '$2', $shell, 1 );
			$shell    = is_string( $prefixed ) ? $prefixed : $shell;
		}
		return substr( $html, 0, $start ) . '<div class="' . implode( ' ', array_merge( $hook, array_keys( $box ) ) ) . '">' . $shell . '</div>' . substr( $html, $end );
	}

	/** Carry the captured wrapping choice caption onto the native choice box. */
	private static function project_choice_label( string $html, array $choice_label ): string {
		if ( empty( $choice_label ) || strlen( $html ) > 262144 ) {
			return $html;
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return $html;
		}
		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body instanceof \DOMElement ) {
			return $html;
		}
		$field  = null;
		$choice = null;
		foreach ( $body->getElementsByTagName( 'div' ) as $element ) {
			$classes = preg_split( '/\s+/', trim( $element->getAttribute( 'class' ) ) );
			$classes = false === $classes ? array() : $classes;
			if ( in_array( 'grunion-field-wrap', $classes, true ) ) {
				$field ??= $element;
			}
			if ( in_array( 'contact-form__checkbox-wrap', $classes, true ) ) {
				$choice ??= $element;
			}
		}
		if ( ! $field instanceof \DOMElement || ! $choice instanceof \DOMElement ) {
			return $html;
		}
		$existing_classes = preg_split( '/\s+/', $choice->getAttribute( 'class' ) );
		$existing_classes = false === $existing_classes ? array() : $existing_classes;
		$choice->setAttribute( 'class', implode( ' ', array_unique( array_merge( $existing_classes, $choice_label ) ) ) );
		$output = '';
		foreach ( $body->childNodes as $child ) {
			$output .= $document->saveHTML( $child );
		}
		return $output;
	}


	/** Restore source sizing attributes on the provider's native control. */
	private static function with_native_sizing( string $html, ?string $rows, ?string $width ): string {
		if ( null === $rows && null === $width ) {
			return $html;
		}
		$tags = self::editable_tags( $html );
		while ( $tags->next_tag() ) {
			if ( 'TEXTAREA' === $tags->get_tag() ) {
				if ( null !== $rows ) {
					$tags->set_preserving_quote( 'rows', $rows );
				}
				if ( null !== $width ) {
					$tags->set_preserving_quote( 'cols', $width );
				}
				break;
			}
			if ( null !== $width && 'INPUT' === $tags->get_tag() && in_array( strtolower( (string) $tags->get_attribute( 'type' ) ), array( '', 'text', 'email', 'password', 'search', 'tel', 'url' ), true ) && ! $tags->has_class( 'jetpack-combobox-search' ) ) {
				$tags->set_preserving_quote( 'size', $width );
				break;
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Make localized attribute edits without changing provider quote/space conventions.
	 * The adapter stays in this file so generated companions remain self-contained.
	 *
	 * @param string $html Provider HTML.
	 */
	private static function editable_tags( string $html ): WP_HTML_Tag_Processor&Static_Site_Importer_Provider_Form_Runtime_V1_Tag_Edits {
		return new class( $html ) extends WP_HTML_Tag_Processor implements Static_Site_Importer_Provider_Form_Runtime_V1_Tag_Edits {
			/**
			 * Locate the current tag in the original markup.
			 *
			 * @return array{int,int} Byte offset and length.
			 */
			public function span(): array {
				$this->set_bookmark( 'ssi-current' );
				$span = $this->bookmarks['ssi-current'];
				return array( $span->start, $span->length );
			}

			/**
			 * Use Core's escaped value, keeping an existing single-quote delimiter.
			 *
			 * @param string $name   Attribute name.
			 * @param string $value  New attribute value.
			 * @param bool   $append Append a new attribute after existing ones.
			 */
			public function set_preserving_quote( string $name, string $value, bool $append = false ): void {
				if ( ! $this->set_attribute( $name, $value ) ) {
					return;
				}
				$edit = $this->lexical_updates[ $name ];
				if ( $edit->length > 0 && "'" === $this->html[ $edit->start + $edit->length - 1 ] ) {
					$edit->text = str_replace( '"', "'", $edit->text );
				} elseif ( 0 === $edit->length && $append ) {
					[ $start, $length ] = $this->span();
					$edit->start        = $start + $length - 1;
				}
			}

			/**
			 * Remove an option attribute and its preceding separator.
			 *
			 * @param string $name Attribute name.
			 */
			public function remove_with_space( string $name ): void {
				if ( ! $this->remove_attribute( $name ) ) {
					return;
				}
				$edit = $this->lexical_updates[ $name ];
				while ( $edit->start > 0 && str_contains( " \t\r\n\f", $this->html[ $edit->start - 1 ] ) ) {
					--$edit->start;
					++$edit->length;
				}
			}
		};
	}
}

/** Local attribute edits exposed by the runtime's lazy Tag Processor adapter. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.Files.FileName.InvalidClassFileName -- Shipped and renamed together with the provider runtime in generated companions.
interface Static_Site_Importer_Provider_Form_Runtime_V1_Tag_Edits {
	/**
	 * Locate the current tag in the original markup.
	 *
	 * @return array{int,int} Byte offset and length.
	 */
	public function span(): array;

	/**
	 * Set an attribute without changing the provider's quoting.
	 *
	 * @param string $name   Attribute name.
	 * @param string $value  New attribute value.
	 * @param bool   $append Append a new attribute after existing ones.
	 */
	public function set_preserving_quote( string $name, string $value, bool $append = false ): void;

	/**
	 * Remove an attribute and its preceding separator.
	 *
	 * @param string $name Attribute name.
	 */
	public function remove_with_space( string $name ): void;
}
