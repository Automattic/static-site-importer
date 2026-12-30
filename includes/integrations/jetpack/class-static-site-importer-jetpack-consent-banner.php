<?php
/**
 * Jetpack consent block and site-wide option owner.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Static_Site_Importer_Jetpack_Consent_Banner {
	private const CLOSE_CLASS = 'ssi-consent-banner__close';

	private const CLOSE_MARKER = '/* Static Site Importer consent banner close control. */';

	/** Declare the same plugin dependency lifecycle used by native form adapters. */
	public static function adapter(): array {
		return array(
			'id'                     => 'jetpack_cookie_consent',
			'capability'             => 'consent_banner',
			'intent_callback'        => array( self::class, 'has_intent' ),
			'provider'               => 'jetpack',
			'best_effort_dependency' => true,
			'waiver_arg'             => 'allow_missing_jetpack',
			// Consent uses native Jetpack Blocks bootstrapped by the shared runtime.
			'runtime'                => array(
				'class' => Static_Site_Importer_Jetpack_Forms_Runtime::class,
				'phase' => 'before_layout',
			),
			'dependencies'           => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'jetpack',
					'plugin_file'           => 'jetpack/jetpack.php',
					'availability_callback' => array( self::class, 'available' ),
					'preparation_callback'  => array( self::class, 'prepare_runtime' ),
					'provider_readiness'    => array( 'required_block_types' => array( 'jetpack/cookie-consent' ) ),
				),
			),
		);
	}

	/** Missing optional runtime still degrades cleanly when provisioning is disabled. */
	public static function has_intent( array $plan, array $args ): bool {
		return ! empty( $args['consent_banner'] ) && ( ! empty( $args['materialize_dependencies'] ) || 'plan' === ( $args['runtime_lifecycle_phase'] ?? '' ) );
	}

	public static function available(): bool {
		return class_exists( 'WP_Block_Type_Registry' ) && WP_Block_Type_Registry::get_instance()->is_registered( 'jetpack/cookie-consent' );
	}

	/** Boot-time registration is completed on the lifecycle's fresh request. */
	public static function prepare_runtime() {
		return Static_Site_Importer_Jetpack_Runtime::prepare_modules( array( 'blocks' ) );
	}

	/** Materialize only the native runtime; the persistence journal owns rollback. */
	public static function materialize( array &$state ): array {
		$fact = $state['args']['consent_banner'] ?? null;
		if ( ! is_array( $fact ) ) {
			return array();
		}
		if ( ! self::available() ) {
			return array( 'findings' => array( Static_Site_Importer_Consent_Banner::finding( 'consent_banner_not_materialized', 'The jetpack/cookie-consent block runtime is unavailable.' ) ) );
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, 'cookie_consent_template' );
		$markup   = $state['resolved']['consent_banner_markup'] ?? self::markup( $fact );
		$findings = array();
		// The theme owns the script that closes the banner. A destination that
		// withholds the theme's functions.php must not get a button that does nothing.
		$close = self::close_block( $fact );
		if ( '' !== $close && ! self::delivers_close( $state ) ) {
			$markup     = str_replace( $close, '', $markup );
			$findings[] = Static_Site_Importer_Consent_Banner::finding( 'consent_banner_close_dropped', sprintf( 'The source banner also has the button "%s", which closes it. The generated theme could not deliver the script that closes the banner, so the button is not imported.', trim( $fact['close_label'] ) ) );
		}
		if ( ! Static_Site_Importer_Site_Plan_Persistence::write_option( 'cookie_consent_template', $markup ) ) {
			return array( 'findings' => array( Static_Site_Importer_Consent_Banner::finding( 'consent_banner_not_materialized', 'The cookie_consent_template option could not be written.' ) ) );
		}
		$result = array(
			'status' => 'materialized',
			'block'  => 'jetpack/cookie-consent',
			'option' => 'cookie_consent_template',
		);
		// The block has one action, and it stores consent.
		$decline = trim( is_string( $fact['reject_label'] ?? null ) ? $fact['reject_label'] : '' );
		if ( '' !== $decline ) {
			$findings[] = Static_Site_Importer_Consent_Banner::finding( 'consent_banner_decline_dropped', sprintf( 'The source banner also has the button "%s", which declines. The jetpack/cookie-consent block can only accept, so visitors of the imported site cannot decline.', $decline ) );
		}
		// The preferences panel belongs to the source platform's consent service.
		$settings = trim( is_string( $fact['settings_label'] ?? null ) ? $fact['settings_label'] : '' );
		if ( '' !== $settings ) {
			$findings[] = Static_Site_Importer_Consent_Banner::finding( 'consent_banner_settings_dropped', sprintf( 'The source banner also has the button "%s", which opens cookie preferences run by the source platform\'s consent service. That service is not part of the imported site, so the button is not imported and visitors cannot choose cookie categories.', $settings ) );
		}
		if ( array() !== $findings ) {
			$result['findings'] = $findings;
		}
		return $result;
	}

	/** Whether the written theme carries the script behind the close control. */
	private static function delivers_close( array $state ): bool {
		$path = ( $state['theme_dir'] ?? '' ) . '/functions.php';
		return is_file( $path ) && str_contains( (string) file_get_contents( $path ), self::CLOSE_MARKER ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the generated theme file.
	}

	/**
	 * The source's close control as a native button block. Core saves it as a
	 * real `<button>`, so Jetpack's view script, which binds the first
	 * `.wp-block-button a`, never treats it as the accept control.
	 */
	private static function close_block( array $fact ): string {
		$label = trim( is_string( $fact['close_label'] ?? null ) ? $fact['close_label'] : '' );
		if ( '' === $label || array() === self::presentation( $fact ) ) {
			return '';
		}
		$colors = is_array( $fact['colors'] ?? null ) ? $fact['colors'] : array();
		$color  = self::color_style( $colors, isset( $colors['close'] ) ? 'close' : 'text', '' );
		$attrs  = array(
			'tagName'   => 'button',
			'className' => self::CLOSE_CLASS,
		);
		if ( array() !== $color ) {
			$attrs['style'] = array( 'color' => $color );
		}
		return "\n\n" . '<!-- wp:button ' . wp_json_encode( $attrs ) . ' -->' . "\n" . '<div class="wp-block-button ' . self::CLOSE_CLASS . '"><button type="button" class="wp-block-button__link' . self::color_classes( $color ) . ' wp-element-button"' . self::style_attribute( $color ) . '>' . esc_html( $label ) . '</button></div>' . "\n" . '<!-- /wp:button -->';
	}

	/**
	 * Theme code behind the close control. Closing removes the banner from the
	 * page and nothing else: it stores no consent cookie and does not announce
	 * Jetpack's `eucookielaw-dismissed`, so the banner returns on the next load.
	 */
	public static function bootstrap( string $php, array $fact ): string {
		if ( '' === self::close_block( $fact ) ) {
			return $php;
		}
		$marker = self::CLOSE_MARKER;
		$class  = self::CLOSE_CLASS;
		return $php . <<<PHP

{$marker}
add_filter( 'render_block_jetpack/cookie-consent', static function ( \$content ) {
	if ( is_string( \$content ) && str_contains( \$content, '{$class}' ) ) {
		wp_register_script( 'static-site-importer-consent-close', false, array(), '1', true );
		wp_enqueue_script( 'static-site-importer-consent-close' );
		wp_add_inline_script( 'static-site-importer-consent-close', 'document.querySelectorAll(".{$class} button").forEach(function(button){button.addEventListener("click",function(){button.closest(".wp-block-jetpack-cookie-consent").remove();});});' );
	}
	return \$content;
} );

PHP;
	}

	/** Match Jetpack save.jsx, block.json and its serialized fixture, not builder HTML. */
	public static function markup( array $fact ): string {
		$text = esc_html( $fact['text'] );
		$link = $fact['policy_link'] ?? null;
		if ( is_array( $link ) && is_string( $link['label'] ?? null ) && '' !== $link['label'] && is_string( $link['href'] ?? null ) && preg_match( '#^(?:https?://|/(?!/))#i', $link['href'] ) ) {
			$anchor   = '<a href="' . esc_url( $link['href'] ) . '">' . esc_html( $link['label'] ) . '</a>';
			$position = strpos( $fact['text'], $link['label'] );
			if ( false === $position ) {
				$text .= ' ' . $anchor;
			} else {
				$text = esc_html( substr( $fact['text'], 0, $position ) ) . $anchor . esc_html( substr( $fact['text'], $position + strlen( $link['label'] ) ) );
			}
		}
		// A captured heading stays inside Jetpack's single RichText paragraph;
		// the generated class gives it its own line and type.
		if ( is_string( $fact['title'] ?? null ) && '' !== trim( $fact['title'] ) ) {
			$text = '<strong class="ssi-consent-banner__title">' . esc_html( trim( $fact['title'] ) ) . '</strong> ' . $text;
		}
		$colors       = is_array( $fact['colors'] ?? null ) ? $fact['colors'] : array();
		$banner       = self::color_style( $colors, 'text', 'background' );
		$button       = self::color_style( $colors, 'button_text', 'button_background' );
		$presentation = self::presentation( $fact );
		$button_style = array( 'color' => $button );
		$button_css   = '';
		// Min height and margin are box rules in the generated stylesheet.
		foreach ( array_diff_key( $presentation['button'] ?? array(), array_flip( array( 'min_height', 'margin' ) ) ) as $key => $value ) {
			$mapping                                 = array(
				'border_radius'  => array( 'border', 'radius', 'border-radius' ),
				'border_width'   => array( 'border', 'width', 'border-width' ),
				'border_style'   => array( 'border', 'style', 'border-style' ),
				'border_color'   => array( 'border', 'color', 'border-color' ),
				'padding'        => array( 'spacing', 'padding', 'padding' ),
				'font_size'      => array( 'typography', 'fontSize', 'font-size' ),
				'font_family'    => array( 'typography', 'fontFamily', 'font-family' ),
				'line_height'    => array( 'typography', 'lineHeight', 'line-height' ),
				'font_weight'    => array( 'typography', 'fontWeight', 'font-weight' ),
				'letter_spacing' => array( 'typography', 'letterSpacing', 'letter-spacing' ),
			);
			list( $group, $property, $css_property ) = $mapping[ $key ];
			$button_style[ $group ][ $property ]     = $value;
			$button_css                             .= $css_property . ':' . $value . ';';
		}
		$button_attrs = array( 'style' => $button_style );
		$button_html  = '<div class="wp-block-button"><a class="wp-block-button__link' . self::color_classes( $button ) . ( isset( $button_style['border']['color'] ) ? ' has-border-color' : '' ) . ( isset( $button_style['typography']['fontSize'] ) ? ' has-custom-font-size' : '' ) . ' wp-element-button"' . self::style_attribute( $button, $button_css ) . '>' . esc_html( $fact['accept_label'] ) . '</a></div>';
		$inner        = '<!-- wp:buttons -->' . "\n" . '<div class="wp-block-buttons"><!-- wp:button ' . wp_json_encode( $button_attrs ) . ' -->' . "\n" . $button_html . "\n" . '<!-- /wp:button -->' . self::close_block( $fact ) . '</div>' . "\n" . '<!-- /wp:buttons -->';
		$attrs        = array( 'style' => array( 'color' => $banner ) );
		$link_color   = self::hex_color( $colors['link'] ?? null );
		if ( null !== $link_color ) {
			// The policy link keeps its captured colour through the block's link support.
			$attrs['style']['elements']['link']['color']['text'] = $link_color;
		}
		$align        = 'wide';
		$banner_css   = '';
		$custom_class = '';
		if ( array() !== $presentation ) {
			$align              = self::align( $presentation );
			$attrs['align']     = $align;
			$attrs['className'] = 'ssi-consent-banner';
			$custom_class       = ' ssi-consent-banner';
			if ( isset( $presentation['padding'] ) ) {
				$attrs['style']['spacing']['padding'] = $presentation['padding'];
				$banner_css                           = 'padding:' . $presentation['padding'] . ';';
			}
		}
		return '<!-- wp:jetpack/cookie-consent ' . wp_json_encode( $attrs ) . ' -->' . "\n" . '<div class="wp-block-jetpack-cookie-consent align' . $align . self::color_classes( $banner ) . ( null !== $link_color ? ' has-link-color' : '' ) . $custom_class . '"' . self::style_attribute( $banner, $banner_css ) . ' role="dialog" aria-modal="true"><p>' . $text . '</p>' . $inner . '<span>365</span></div>' . "\n" . '<!-- /wp:jetpack/cookie-consent -->';
	}

	/** The widest captured layout is the block's editor alignment. */
	private static function align( array $presentation ): string {
		$widest = array_reverse( $presentation['layout'] ?? array() )[0] ?? array();
		$span   = $widest['span'] ?? $presentation['span'] ?? '';
		if ( 'full' === $span ) {
			return 'full';
		}
		$inline = 'inset' === $span ? ( $widest['inline'] ?? '' ) : '';
		return array(
			'start' => 'left',
			'end'   => 'right',
		)[ $inline ] ?? 'wide';
	}

	/** Accept CSS colors only, never arbitrary source styles. */
	private static function color_style( array $colors, string $text, string $background ): array {
		$result = array();
		foreach ( array(
			'text'       => $text,
			'background' => $background,
		) as $key => $source ) {
			$value = self::safe_color( $colors[ $source ] ?? null );
			if ( null !== $value ) {
				$result[ $key ] = $value;
			}
		}
		return $result;
	}

	/** Hex and named colours as captured; rgb()/rgba() as hex, which safecss_filter_attr() keeps. */
	private static function safe_color( $value ): ?string {
		if ( is_string( $value ) && preg_match( '/^(#[a-f0-9]{3,8}|[a-z]+)$/i', $value ) ) {
			return $value;
		}
		return self::hex_color( $value );
	}

	/**
	 * Elements styles pass through safecss_filter_attr(), which rejects rgb().
	 * Computed colours become the hex form the editor colour picker stores.
	 */
	private static function hex_color( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( preg_match( '/^#(?:[a-f0-9]{3,4}|[a-f0-9]{6}|[a-f0-9]{8})$/i', $value ) ) {
			return strtolower( $value );
		}
		if ( ! preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*(0|1|0?\.\d+)\s*)?\)$/i', $value, $match ) ) {
			return null;
		}
		$hex   = sprintf( '#%02x%02x%02x', min( 255, (int) $match[1] ), min( 255, (int) $match[2] ), min( 255, (int) $match[3] ) );
		$alpha = isset( $match[4] ) ? (float) $match[4] : 1.0;
		return $alpha >= 1.0 ? $hex : $hex . sprintf( '%02x', (int) round( $alpha * 255 ) );
	}

	private static function color_classes( array $colors ): string {
		return ( isset( $colors['text'] ) ? ' has-text-color' : '' ) . ( isset( $colors['background'] ) ? ' has-background' : '' );
	}

	private static function style_attribute( array $colors, string $extra = '' ): string {
		$css = $extra;
		foreach ( $colors as $key => $value ) {
			$css .= ( 'text' === $key ? 'color' : 'background-color' ) . ':' . $value . ';';
		}
		return '' === $css ? '' : ' style="' . esc_attr( rtrim( $css, ';' ) ) . '"';
	}

	/** Admit only typed presentation values, never source declarations or functions. */
	private static function presentation( array $fact ): array {
		$input  = $fact['presentation'] ?? null;
		$result = array();
		if ( ! is_array( $input ) ) {
			return $result;
		}
		foreach ( $input as $key => $value ) {
			if ( 'span' === $key && in_array( $value, array( 'full', 'inset' ), true ) ) {
				$result[ $key ] = $value;
			} elseif ( 'button' === $key && is_array( $value ) ) {
				$result['button'] = array();
				foreach ( array( 'border_radius', 'border_width', 'border_style', 'border_color', 'padding', 'font_size', 'font_family', 'line_height', 'font_weight', 'letter_spacing', 'min_height', 'margin' ) as $property ) {
					if ( self::presentation_value( $property, $value[ $property ] ?? null ) ) {
						$result['button'][ $property ] = 'border_color' === $property ? self::safe_color( trim( $value[ $property ] ) ) : trim( $value[ $property ] );
					}
				}
			} elseif ( 'title' === $key && is_array( $value ) ) {
				$result['title'] = array();
				foreach ( array( 'font_size', 'line_height', 'font_weight', 'margin', 'padding' ) as $property ) {
					if ( self::presentation_value( $property, $value[ $property ] ?? null ) ) {
						$result['title'][ $property ] = trim( $value[ $property ] );
					}
				}
			} elseif ( 'layout' === $key && is_array( $value ) && array_is_list( $value ) ) {
				$result['layout'] = array();
				foreach ( $value as $entry ) {
					if ( self::valid_layout( $entry ) ) {
						$result['layout'][] = $entry;
					}
				}
			} elseif ( in_array( $key, array( 'edge_offset', 'padding', 'gap', 'font_family', 'font_size', 'line_height', 'text_margin', 'box_shadow' ), true ) && self::presentation_value( $key, $value ) ) {
				$result[ $key ] = trim( $value );
			}
		}
		return $result;
	}

	private static function presentation_value( string $key, $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		if ( 'border_style' === $key ) {
			return in_array( $value, array( 'solid', 'dashed', 'dotted', 'double', 'none' ), true );
		}
		if ( 'font_weight' === $key ) {
			return 1 === preg_match( '/^(?:normal|bold|[1-9][0-9]{0,2}|1000)$/D', $value );
		}
		if ( 'box_shadow' === $key ) {
			// One computed shadow: color, two to four lengths, optional inset.
			$parts = preg_split( '/\\s+(?![^(]*\\))/', $value );
			$parts = is_array( $parts ) ? $parts : array();
			$color = array_shift( $parts );
			$inset = 'inset' === end( $parts ) ? array_pop( $parts ) : null;
			$valid = array() !== self::color_style( array( 'shadow' => (string) $color ), 'shadow', 'unused' ) && count( $parts ) >= 2 && count( $parts ) <= 4;
			foreach ( $parts as $index => $part ) {
				$valid = $valid && ( 1 === preg_match( '/^-?(?:0|(?:[0-9]+(?:\\.[0-9]+)?|\\.[0-9]+)px)$/D', $part ) ) && ( $index < 2 || '-' !== $part[0] || 3 === $index );
			}
			return $valid && ( null === $inset || 'inset' === $inset );
		}
		if ( 'letter_spacing' === $key ) {
			return 1 === preg_match( '/^-?(?:[0-9]+(?:\\.[0-9]+)?|\\.[0-9]+)(?:px|em|rem)$/D', $value );
		}
		if ( 'border_color' === $key ) {
			return null !== self::safe_color( $value );
		}
		if ( 'font_family' === $key ) {
			$family = '(?:[a-zA-Z][a-zA-Z0-9 -]*|"[a-zA-Z0-9 -]+"|\'[a-zA-Z0-9 -]+\')';
			return 1 === preg_match( '/^' . $family . '(?:\\s*,\\s*' . $family . ')*$/D', $value );
		}
		$length = '(?:0|(?:[0-9]+(?:\\.[0-9]+)?|\\.[0-9]+)(?:px|em|rem|%|vh|vw|vmin|vmax|pt|pc|in|cm|mm))';
		$count  = 'gap' === $key ? '{0,1}' : ( in_array( $key, array( 'padding', 'border_radius', 'text_margin', 'margin' ), true ) ? '{0,3}' : '{0}' );
		return 1 === preg_match( '/^' . $length . '(?:\\s+' . $length . ')' . $count . '$/D', $value );
	}

	/** Viewport bounds are finite, nonnegative pixel numbers, not CSS strings. */
	private static function valid_layout( $entry ): bool {
		if ( ! is_array( $entry ) || ! in_array( $entry['direction'] ?? null, array( 'row', 'column' ), true ) ) {
			return false;
		}
		foreach ( array( 'min_width', 'max_width', 'width', 'inline_offset', 'content_max_width' ) as $key ) {
			if ( array_key_exists( $key, $entry ) && ( ( ! is_int( $entry[ $key ] ) && ! is_float( $entry[ $key ] ) ) || ! is_finite( (float) $entry[ $key ] ) || $entry[ $key ] < 0 ) ) {
				return false;
			}
		}
		if ( isset( $entry['min_width'], $entry['max_width'] ) && $entry['min_width'] > $entry['max_width'] ) {
			return false;
		}
		foreach ( array(
			'align_items'  => array( 'center', 'flex-start', 'flex-end', 'stretch' ),
			'button_align' => array( 'start', 'end', 'stretch' ),
			'span'         => array( 'full', 'inset' ),
			'inline'       => array( 'start', 'end', 'center' ),
		) as $key => $allowed ) {
			if ( array_key_exists( $key, $entry ) && ! in_array( $entry[ $key ], $allowed, true ) ) {
				return false;
			}
		}
		foreach ( array( 'text_margin', 'edge_offset', 'border_radius', 'padding', 'gap' ) as $key ) {
			if ( array_key_exists( $key, $entry ) && ! self::presentation_value( $key, $entry[ $key ] ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'close', $entry ) ) {
			$close = $entry['close'];
			if ( ! is_array( $close ) || ! isset( $close['width'], $close['height'] ) || isset( $close['left'] ) === isset( $close['right'] ) ) {
				return false;
			}
			foreach ( $close as $key => $value ) {
				if ( ! in_array( $key, array( 'width', 'height', 'top', 'left', 'right' ), true ) || ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 ) {
					return false;
				}
			}
		}
		return true;
	}

	/** Generated theme rules outrank Jetpack's two-class-specificity edge rule. */
	public static function stylesheet( array $fact ): string {
		$presentation = self::presentation( $fact );
		$css          = '';
		// Jetpack anchors the banner with `bottom`; a top-anchored source must
		// release that edge or the banner stretches across the viewport.
		if ( isset( $presentation['edge_offset'] ) ) {
			$top  = 'top' === ( $fact['position'] ?? '' );
			$css .= ( $top ? 'top' : 'bottom' ) . ':' . $presentation['edge_offset'] . ';' . ( $top ? 'bottom' : 'top' ) . ':auto;';
		} elseif ( 'center' === ( $fact['position'] ?? '' ) && array() !== $presentation ) {
			// A panel resting in the middle of the viewport (a modal card) has
			// no edge; release Jetpack's bottom anchor and center it vertically.
			$css .= 'top:50%;bottom:auto;transform:translateY(-50%);';
		}
		foreach ( array(
			'font_family' => 'font-family',
			'font_size'   => 'font-size',
			'line_height' => 'line-height',
			'gap'         => 'gap',
			'box_shadow'  => 'box-shadow',
		) as $key => $property ) {
			if ( isset( $presentation[ $key ] ) ) {
				$css .= $property . ':' . $presentation[ $key ] . ';';
			}
		}
		// The repeated class outranks Jetpack's `:not([role=document]).align*`
		// rules (0,3,0), whose view.css loads after the theme stylesheet.
		$selector = '.wp-block-jetpack-cookie-consent.ssi-consent-banner.ssi-consent-banner:not([role="document"])';
		$flex     = isset( $presentation['text_margin'] ) || ! empty( $presentation['layout'] );
		if ( $flex ) {
			$css .= 'flex-wrap:nowrap;';
		}
		$output = '' === $css ? '' : "\n" . $selector . '{' . $css . "}\n";
		if ( $flex ) {
			$output .= $selector . ' > p{flex:1 1 auto;' . ( isset( $presentation['text_margin'] ) ? 'margin:' . $presentation['text_margin'] . ';' : '' ) . "}\n";
		}
		$title = '';
		foreach ( array(
			'font_size'   => 'font-size',
			'line_height' => 'line-height',
			'font_weight' => 'font-weight',
			'margin'      => 'margin',
			'padding'     => 'padding',
		) as $key => $property ) {
			if ( isset( $presentation['title'][ $key ] ) ) {
				$title .= $property . ':' . $presentation['title'][ $key ] . ';';
			}
		}
		if ( ! empty( $fact['title'] ) ) {
			$output .= $selector . ' > p > .ssi-consent-banner__title{display:block;' . $title . "}\n";
		}
		if ( isset( $presentation['button']['margin'] ) ) {
			$output .= $selector . ' > .wp-block-buttons{margin:' . $presentation['button']['margin'] . "}\n";
		}
		if ( isset( $presentation['button']['min_height'] ) ) {
			$output .= $selector . ' .wp-block-button__link{display:inline-flex;align-items:center;justify-content:center;min-height:' . $presentation['button']['min_height'] . "}\n";
		}
		$has_close = '' !== self::close_block( $fact );
		if ( $has_close ) {
			$output .= self::close_stylesheet( $selector );
		}
		foreach ( $presentation['layout'] ?? array() as $entry ) {
			$conditions = array();
			foreach ( array(
				'min_width' => 'min-width',
				'max_width' => 'max-width',
			) as $key => $property ) {
				if ( isset( $entry[ $key ] ) ) {
					$conditions[] = '(' . $property . ':' . $entry[ $key ] . 'px)';
				}
			}
			$rules = $selector . '{flex-direction:' . $entry['direction'] . ';' . ( isset( $entry['align_items'] ) ? 'align-items:' . $entry['align_items'] . ';' : '' ) . '}';
			if ( isset( $entry['text_margin'] ) ) {
				$rules .= $selector . ' > p{margin:' . trim( $entry['text_margin'] ) . ';}';
			}
			$rules .= self::panel_insets( $selector, $entry );
			if ( isset( $entry['edge_offset'] ) && 'center' !== ( $fact['position'] ?? '' ) ) {
				$rules .= $selector . '{' . ( 'top' === ( $fact['position'] ?? '' ) ? 'top' : 'bottom' ) . ':' . trim( $entry['edge_offset'] ) . ';}';
			}
			if ( isset( $entry['border_radius'] ) ) {
				$rules .= $selector . '{border-radius:' . trim( $entry['border_radius'] ) . ';}';
			}
			$rules .= self::panel_geometry( $selector, $entry );
			if ( 'column' === $entry['direction'] && 'stretch' === ( $entry['button_align'] ?? '' ) ) {
				$rules .= $selector . ' > .wp-block-buttons{align-self:stretch;margin-left:0;margin-right:0;}' . $selector . ' > .wp-block-buttons > .wp-block-button{width:100%;}' . $selector . ' > .wp-block-buttons .wp-block-button__link{box-sizing:border-box;width:100%;}';
			} elseif ( 'column' === $entry['direction'] && isset( $entry['button_align'] ) ) {
				$end    = 'end' === $entry['button_align'];
				$rules .= $selector . ' > .wp-block-buttons{align-self:flex-' . ( $end ? 'end' : 'start' ) . ';margin-left:' . ( $end ? 'auto' : '0' ) . ';margin-right:' . ( $end ? '0' : 'auto' ) . ';}';
			}
			// After the stretched button rule, which would otherwise widen the close control.
			if ( $has_close && isset( $entry['close'] ) ) {
				$rules .= self::close_placement( $selector, $entry, $entry['padding'] ?? $presentation['padding'] ?? '0' );
			}
			$output .= ( $conditions ? '@media ' . implode( ' and ', $conditions ) . '{' . $rules . '}' : $rules ) . "\n";
		}
		return $output;
	}

	/**
	 * Rendered insets and gap at one layout's widths. They already include the
	 * text and button margins, and must outrank the block's inline padding.
	 * Content with a width of its own keeps it centred in a wider panel.
	 */
	private static function panel_insets( string $selector, array $entry ): string {
		$rules = '';
		if ( isset( $entry['padding'] ) ) {
			$rules .= $selector . '{padding:' . trim( $entry['padding'] ) . '!important;}';
			if ( isset( $entry['content_max_width'] ) ) {
				$sides  = preg_split( '/\s+/', trim( $entry['padding'] ) );
				$sides  = is_array( $sides ) ? $sides : array( '0' );
				$right  = $sides[1] ?? $sides[0];
				$free   = ',(100% - ' . $entry['content_max_width'] . 'px)/2)!important;';
				$rules .= $selector . '{padding-right:max(' . self::typed_zero( $right ) . $free . 'padding-left:max(' . self::typed_zero( $sides[3] ?? $right ) . $free . '}';
			}
			$rules .= $selector . ' > p{margin:0;' . ( 'column' === $entry['direction'] && ! isset( $entry['align_items'] ) ? 'align-self:stretch;' : '' ) . '}' . $selector . ' > .wp-block-buttons{margin:0;}';
		}
		if ( isset( $entry['gap'] ) ) {
			$rules .= $selector . '{gap:' . trim( $entry['gap'] ) . ';}';
		}
		return $rules;
	}

	/** CSS math accepts no unitless zero beside a length. */
	private static function typed_zero( string $length ): string {
		return '0' === $length ? '0px' : $length;
	}

	/** Draw the close control as an icon that keeps its label for assistive technology. */
	private static function close_stylesheet( string $selector ): string {
		$close = $selector . ' .wp-block-button.' . self::CLOSE_CLASS;
		$icon  = 'url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 24 24\'%3E%3Cpath d=\'M6.35 6.35l11.3 11.3M17.65 6.35l-11.3 11.3\' stroke=\'%23000\'/%3E%3C/svg%3E") center/min(100%,24px) no-repeat';
		return $close . '{position:absolute;top:4px;right:4px;width:24px;height:24px;margin:0;}'
			. $close . ' .wp-block-button__link{display:block;box-sizing:border-box;width:100%;height:100%;min-height:0;margin:0;padding:0;border:0;background:none;box-shadow:none;font-size:0;cursor:pointer;}'
			. $close . ' .wp-block-button__link::before{content:"";display:block;width:100%;height:100%;background:currentColor;-webkit-mask:' . $icon . ';mask:' . $icon . ";}\n";
	}

	/** Place the close control, and keep the panel's content clear of it. */
	private static function close_placement( string $selector, array $entry, string $padding ): string {
		$close = $entry['close'];
		$side  = isset( $close['right'] ) ? 'right' : 'left';
		$css   = isset( $close['top'] ) ? 'top:' . $close['top'] . 'px;' : 'top:50%;transform:translateY(-50%);';
		$css  .= $side . ':' . $close[ $side ] . 'px;' . ( 'left' === $side ? 'right:auto;' : '' );
		$rules = $selector . ' .wp-block-button.' . self::CLOSE_CLASS . '{' . $css . 'width:' . $close['width'] . 'px;height:' . $close['height'] . 'px;}';
		$sides = preg_split( '/\s+/', trim( $padding ) );
		$sides = is_array( $sides ) ? $sides : array( '0' );
		$inset = 'right' === $side ? ( $sides[1] ?? $sides[0] ) : ( $sides[3] ?? $sides[1] ?? $sides[0] );
		$taken = $close[ $side ] + $close['width'];
		if ( ( ! str_ends_with( $inset, 'px' ) && '0' !== $inset ) || (float) $inset >= $taken ) {
			return $rules;
		}
		// Stacked, only the text shares the close control's line; in a row, the whole content does.
		return $rules . ( 'column' === $entry['direction']
			? $selector . ' > p{margin-' . $side . ':' . ( $taken - (float) $inset ) . 'px;}'
			: $selector . '{padding-' . $side . ':' . $taken . 'px!important;}' );
	}

	/**
	 * Captured panel span and inline anchor at one layout's widths. Jetpack
	 * sets alignment geometry with !important, so only !important overrides it.
	 */
	private static function panel_geometry( string $selector, array $entry ): string {
		$span = $entry['span'] ?? null;
		if ( 'full' === $span ) {
			return $selector . '{left:0!important;right:0!important;width:auto!important;max-width:none!important;margin:0!important;}';
		}
		if ( 'inset' !== $span || ! isset( $entry['inline'] ) ) {
			return '';
		}
		$offset = isset( $entry['inline_offset'] ) ? $entry['inline_offset'] . 'px' : null;
		if ( 'center' === $entry['inline'] && null !== $offset && ! isset( $entry['width'] ) ) {
			// A centred panel with equal side gaps and no fixed width follows the viewport.
			return $selector . '{left:' . $offset . '!important;right:' . $offset . '!important;width:auto!important;max-width:none!important;margin:0!important;}';
		}
		$css = array(
			'start'  => null === $offset ? '' : 'left:' . $offset . '!important;right:auto!important;margin:0!important;',
			'end'    => null === $offset ? '' : 'right:' . $offset . '!important;left:auto!important;margin:0!important;',
			'center' => 'left:0!important;right:0!important;margin:0 auto!important;',
		)[ $entry['inline'] ];
		if ( isset( $entry['width'] ) ) {
			$css .= 'width:' . $entry['width'] . 'px!important;max-width:none!important;';
		} elseif ( 'center' === $entry['inline'] ) {
			// An inset panel of unrecorded width is not Jetpack's wide bar: it
			// keeps its content width, within the viewport.
			$css .= 'width:fit-content!important;max-width:calc(100% - 20px)!important;';
		}
		return '' === $css ? '' : $selector . '{' . $css . '}';
	}
}
