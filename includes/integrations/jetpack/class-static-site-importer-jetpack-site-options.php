<?php
/**
 * Jetpack SEO and site-wide sharing options.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Jetpack_Site_Options {
	/**
	 * Jetpack SEO Tools renders the route title and description, but registers
	 * its fields only while the module is active, and the module is off by
	 * default. When Jetpack is present and a route carries SEO metadata, turn
	 * the module on through Jetpack's own lifecycle. Its fields register on
	 * init, which has already run in this request, so register them now.
	 *
	 * @param array<int,array<string,mixed>> $pages
	 */
	public static function prepare_seo( array $pages ): void {
		if ( ! class_exists( 'Jetpack' ) ) {
			return;
		}
		$metadata = false;
		foreach ( $pages as $page ) {
			if ( Static_Site_Importer_Route_Head_Metadata::owns_route( $page ) && ( '' !== Static_Site_Importer_Route_Head_Metadata::description_from_page( $page ) || '' !== Static_Site_Importer_Route_Document_Metadata::title_from_page( $page ) ) ) {
				$metadata = true;
				break;
			}
		}
		if ( ! $metadata || true !== Static_Site_Importer_Jetpack_Runtime::prepare_modules( array( 'seo-tools' ) ) ) {
			return;
		}
		if ( ! isset( get_registered_meta_keys( 'post' )['advanced_seo_description'] ) && Static_Site_Importer_Jetpack_Forms_Runtime::runtime_static_method_exists( 'Jetpack_SEO_Posts', 'register_post_meta' ) ) {
			Static_Site_Importer_Jetpack_Forms_Runtime::invoke_runtime_static_method( 'Jetpack_SEO_Posts', 'register_post_meta' );
		}
	}

	/** Registered storage fields owned by SEO Tools. */
	public static function seo_fields( array $fields, array $page, string $description ): array {
		return array(
			'description_key' => 'advanced_seo_description',
			'values'          => array(
				'jetpack_seo_html_title'   => Static_Site_Importer_Route_Document_Metadata::title_from_page( $page ),
				'advanced_seo_description' => '' !== $description ? $description : (string) ( $page['metadata']['excerpt'] ?? '' ),
			),
		);
	}

	/** Disable site-wide sharing and likes without modifying other settings. */
	public static function disable_engagement_buttons(): bool {
		// Jetpack Sharing and Likes: an empty `show` list hides both everywhere
		// (Jetpack substitutes its post/page default only when the key is missing),
		// and `disabled_likes` is the site-wide Like toggle. Plain options, so no
		// Jetpack dependency; other sharing settings are kept.
		$jetpack_defaults = array(
			'button_style'  => 'icon-text',
			'sharing_label' => 'Share this:',
			'open_links'    => 'same',
			'custom'        => array(),
		);
		$stored_sharing   = get_option( 'sharing-options' );
		$sharing_options  = is_array( $stored_sharing ) ? $stored_sharing : array();
		$global           = is_array( $sharing_options['global'] ?? null ) ? $sharing_options['global'] : $jetpack_defaults;

		$global['show']            = array();
		$sharing_options['global'] = $global;
		if ( ! Static_Site_Importer_Site_Plan_Persistence::write_option( 'sharing-options', $sharing_options ) || ! Static_Site_Importer_Site_Plan_Persistence::write_option( 'disabled_likes', 1 ) ) {
			return false;
		}
		return true;
	}

	/** Snapshot the options owned by the engagement policy. */
	public static function journal_options( array $options ): array {
		return array_merge( $options, array( 'sharing-options', 'disabled_likes' ) );
	}
}
