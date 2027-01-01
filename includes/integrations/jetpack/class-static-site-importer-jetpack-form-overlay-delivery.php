<?php
/**
 * Jetpack form overlay stylesheet delivery.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Enqueues each scoped overlay stylesheet only where its Jetpack form renders. */
final class Static_Site_Importer_Jetpack_Form_Overlay_Delivery {
	/**
	 * Generate delivery for the external form stylesheets. The render observer
	 * records scopes without changing markup or enqueuing ahead of Jetpack.
	 *
	 * @param string               $delivery Portable delivery (none).
	 * @param array<string,string> $form_targets Stylesheet paths keyed by validated form scope.
	 */
	public static function delivery( string $delivery, array $form_targets ): string {
		$targets = var_export( $form_targets, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode the generated scope-to-stylesheet map as a PHP literal.
		return <<<PHP

/* Static Site Importer form styles. */
\$ssi_form_overlay_targets = {$targets};
\$ssi_rendered_form_scopes = array();
add_filter( 'jetpack_contact_form_html', static function ( string \$html ) use ( \$ssi_form_overlay_targets, &\$ssi_rendered_form_scopes ): string {
	if ( ! str_contains( \$html, 'ssi-form-' ) ) {
		return \$html;
	}
	\$tags = new WP_HTML_Tag_Processor( \$html );
	if ( ! \$tags->next_tag( array( 'tag_name' => 'FORM', 'class_name' => 'jetpack-contact-form__form' ) ) ) {
		return \$html;
	}
	while ( \$tags->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'wp-block-jetpack-contact-form' ) ) ) {
		foreach ( \$tags->class_list() as \$class ) {
			if ( isset( \$ssi_form_overlay_targets[ \$class ] ) ) {
				\$ssi_rendered_form_scopes[ \$class ] = true;
			}
		}
	}
	return \$html;
}, PHP_INT_MAX );
add_action( 'wp_enqueue_scripts', static function () use ( \$ssi_form_overlay_targets, &\$ssi_rendered_form_scopes ): void {
	\$enqueue_overlays = static function () use ( \$ssi_form_overlay_targets, &\$ssi_rendered_form_scopes ): void {
		foreach ( array_intersect_key( \$ssi_form_overlay_targets, \$ssi_rendered_form_scopes ) as \$scope => \$target ) {
			wp_enqueue_style( 'static-site-importer-form-overlays-' . \$scope, get_theme_file_uri( \$target ), array( 'static-site-importer-theme' ), wp_get_theme()->get( 'Version' ) );
		}
	};
	// Block templates render before wp_head. Classic templates render their
	// body later, so wait until just before WordPress prints footer styles.
	if ( wp_is_block_theme() ) {
		\$enqueue_overlays();
	} else {
		add_action( 'wp_footer', \$enqueue_overlays, 19 );
	}
}, 21 );

PHP;
	}
}
