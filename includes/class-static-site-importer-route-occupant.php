<?php
/**
 * Type-restricted route lookup for conflict planning.
 *
 * @package StaticSiteImporter
 */
defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Route_Occupant {
	/**
	 * Find an occupant only among the requested post types.
	 *
	 * Core's scalar get_page_by_path lookup also searches attachments. Never
	 * adopt that fallback as a page or post during route reconciliation.
	 *
	 * @param string          $path Route path.
	 * @param string|string[] $post_types Allowed post types.
	 * @return WP_Post|null
	 */
	public static function find( string $path, $post_types ): ?WP_Post {
		$post = get_page_by_path( trim( $path, '/' ), OBJECT, $post_types );
		return $post instanceof WP_Post && in_array( $post->post_type, (array) $post_types, true ) ? $post : null;
	}

	/**
	 * Draft hierarchy rows must never hide a genuine published route owner.
	 *
	 * A post owns a route only when its URI equals the request up to case and
	 * percent-encoding: `/~about` is not owned by the `about` page it sanitizes to.
	 *
	 * @param string $path Route path.
	 * @return WP_Post|null
	 */
	public static function published_route_owner( string $path ) {
		$raw   = rawurldecode( trim( $path, '/' ) );
		$parts = array_map( 'sanitize_title_for_query', explode( '/', $raw ) );
		$path  = implode( '/', $parts );
		if ( mb_strtolower( $raw ) !== rawurldecode( $path ) ) {
			return null;
		}
		$posts = get_posts(
			array(
				'name'        => end( $parts ),
				'post_type'   => array( 'page', 'post' ),
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		);
		foreach ( $posts as $post ) {
			if ( trim( (string) get_page_uri( $post ), '/' ) === $path ) {
				return $post;
			}
		}
		return null;
	}
}
