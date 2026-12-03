<?php
/**
 * Jetpack form overlay stylesheet delivery.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Static_Site_Importer_Stylesheet_Materializer' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-stylesheet-materializer.php';
}

/** Enqueues the scoped form overlay stylesheet only where a Jetpack form renders. */
final class Static_Site_Importer_Jetpack_Form_Overlay_Delivery {
	/**
	 * Generate delivery for the external form stylesheet. The render observer
	 * records a match without changing markup or enqueuing ahead of Jetpack.
	 *
	 * @param string                         $delivery Portable delivery (none).
	 * @param array<int,array<string,mixed>> $overlays Provider overlays.
	 */
	public static function delivery( string $delivery, array $overlays ): string {
		$target = Static_Site_Importer_Stylesheet_Materializer::FORM_OVERLAY_STYLESHEET;
		// Partition keys are validated form scope classes, safe as PHP literals.
		$scopes = "array( '" . implode( "', '", array_keys( Static_Site_Importer_Stylesheet_Materializer::partition_overlays( $overlays )['forms'] ) ) . "' )";
		return <<<PHP

\$ssi_form_overlay_needed = false;
add_filter( 'jetpack_contact_form_html', static function ( string \$html ) use ( &\$ssi_form_overlay_needed ): string {
	if ( \$ssi_form_overlay_needed || ! str_contains( \$html, 'ssi-form-' ) ) {
		return \$html;
	}
	\$tags = new WP_HTML_Tag_Processor( \$html );
	if ( ! \$tags->next_tag( array( 'tag_name' => 'FORM', 'class_name' => 'jetpack-contact-form__form' ) ) ) {
		return \$html;
	}
	while ( \$tags->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'wp-block-jetpack-contact-form' ) ) ) {
		foreach ( \$tags->class_list() as \$class ) {
			if ( in_array( \$class, {$scopes}, true ) ) {
				\$ssi_form_overlay_needed = true;
				return \$html;
			}
		}
	}
	return \$html;
}, PHP_INT_MAX );
add_action( 'wp_enqueue_scripts', static function () use ( &\$ssi_form_overlay_needed ): void {
	wp_register_style( 'static-site-importer-form-overlays', get_theme_file_uri( '{$target}' ), array( 'static-site-importer-theme' ), wp_get_theme()->get( 'Version' ) );
	\$enqueue_overlay = static function () use ( &\$ssi_form_overlay_needed ): void {
		if ( \$ssi_form_overlay_needed ) {
			wp_enqueue_style( 'static-site-importer-form-overlays' );
		}
	};
	// Block templates render before wp_head. Classic templates render their
	// body later, so wait until just before WordPress prints footer styles.
	if ( wp_is_block_theme() ) {
		\$enqueue_overlay();
	} else {
		add_action( 'wp_footer', \$enqueue_overlay, 19 );
	}
}, 21 );

PHP;
	}
}
