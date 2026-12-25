<?php
/**
 * Field presentation helpers for readable Jetpack forms.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation-overlay.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Descriptor' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-form-presentation-descriptor.php';
}

/**
 * Resolves source field visibility, scope and presentation destinations.
 */
final class Static_Site_Importer_Jetpack_Form_Presentation {
	/**
	 * Collapse each field's inactive provider error. Jetpack renders it as a
	 * zero-height flex item, which still takes a gap slot in a flex field box.
	 *
	 * @param array<string,mixed> $overlay  Compiled provider overlay.
	 * @param string              $scope    Provider form scope.
	 * @param bool                $is_steps Whether the form pages through provider steps.
	 * @return array<string,mixed>
	 */
	public static function collapse_inactive_field_errors( array $overlay, string $scope, bool $is_steps = false ): array {
		if ( ! isset( $overlay['overlay'] ) || ! is_array( $overlay['overlay'] ) || ! is_string( $overlay['css'] ?? null ) || ! preg_match( '/^' . Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN . '$/D', $scope ) ) {
			return $overlay;
		}
		$overlay['overlay'] = Static_Site_Importer_Form_Presentation_Overlay::with_front_end_rules( $overlay['overlay'], self::provider_base_rules( $scope, $is_steps ) );
		$overlay['css']     = $overlay['overlay']['css'];
		return $overlay;
	}

	/**
	 * Inactive field errors take no space, and a placeholder without an
	 * authored colour keeps the browser default over the provider's `inherit`.
	 * Provider-rendered and classless labels inherit source weight and have
	 * no default bottom margin. Authored node weights and margins still win
	 * by specificity. Source labels with their own classes stay with the
	 * source cascade, whose class rules already follow the provider stylesheet.
	 * A step button the provider hides stays hidden over its authored display.
	 */
	private static function provider_base_rules( string $scope, bool $is_steps ): array {
		$rules = array( '.' . $scope . ' .grunion-field-wrap .contact-form__input-error:not(.has-errors){display:none}', '.' . $scope . ' .grunion-field-wrap .grunion-field::placeholder{color:revert-layer}', '.' . $scope . ' label:where([class*="grunion-"],[class*="jetpack-field"],:not([class])){font-weight:inherit;margin-bottom:0}' );
		if ( $is_steps ) {
			$rules[] = '.' . $scope . ' .wp-block-jetpack-form-step-navigation .wp-block-button.is-hidden{display:none}';
		}
		return $rules;
	}

	public static function provider_layout_target_map( array $form, string $scope, array $presentation_descriptors ): array {
		$selector_scope       = '.' . $scope;
		$targets              = array();
		$presentation_targets = array();
		foreach ( $presentation_descriptors as $index => $descriptor ) {
			if ( ! $descriptor['has_presentation'] ) {
				continue;
			}
			$target          = array(
				'index'        => $index,
				'destinations' => $descriptor['destinations'],
			);
			$offscreen_label = Static_Site_Importer_Form_Presentation_Descriptor::source_label_moved_off_screen( $form, (int) $index );
			foreach ( $target['destinations'] as &$destination ) {
				unset( $destination['class'] );
				// A label the source moves off-screen keeps its accessible name
				// only while it is out of flow. Its offsets alone would shift a
				// visible caption, so the label destination carries the position
				// too.
				if ( $offscreen_label && 'label' === ( $destination['part'] ?? null ) && ! in_array( 'position', $destination['properties'], true ) ) {
					$destination['properties'][] = 'position';
				}
			}
			unset( $destination );
			$presentation_targets[] = $target;
		}
		return array(
			'schema'               => Static_Site_Importer_Form_Presentation_Overlay::MAP_SCHEMA,
			'provider'             => Static_Site_Importer_Form_Seeder::PROVIDER_ID,
			'scope'                => $selector_scope,
			'targets'              => $targets,
			'presentation_targets' => $presentation_targets,
		);
	}
}
