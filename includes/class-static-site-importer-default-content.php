<?php
/**
 * Conservative removal of untouched WordPress installation content.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Static_Site_Importer_Default_Content {
	/** The sample page of a new WordPress.com site, with its site's number taken out. */
	private const WPCOM_SAMPLE_PAGE = "<!-- wp:paragraph -->\n"
		. '<p>This is an example of a page. Unlike posts, which are displayed on your blog’s front page in the order they’re published, pages are better suited for more timeless content that you want to be easily accessible, like your About or Contact information. Click the Edit link to make changes to this page or <a title="Direct link to Add New Page in your Dashboard" href="https://wordpress.com/page/SITE_ID/new/">add another page</a>.</p>'
		. "\n<!-- /wp:paragraph -->";

	/**
	 * Capture core seed records before imported posts clear the fresh-site marker.
	 *
	 * @param bool $include_navigation_fallback Whether core's default fallback
	 *                                          Navigation is installation content.
	 *                                          An existing-theme import keeps it:
	 *                                          the theme's header menu is its target.
	 */
	public static function discover( bool $include_navigation_fallback = true ): array {
		$result = array(
			'eligible' => (bool) get_option( 'fresh_site', false ),
			'posts'    => array(),
			'comments' => array(),
		);
		if ( ! $result['eligible'] ) {
			return $result;
		}

		foreach ( array( 1, 2, 3 ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || ! self::is_core_seed( $post, $id ) || '' !== (string) get_post_meta( $id, '_static_site_importer_provenance', true ) ) {
				continue;
			}
			$result['posts'][] = array(
				'id'          => $id,
				'fingerprint' => self::post_fingerprint( $post ),
			);
		}

		if ( $include_navigation_fallback ) {
			foreach ( self::navigation_fallbacks() as $post ) {
				$result['posts'][] = array(
					'id'          => (int) $post->ID,
					'fingerprint' => self::post_fingerprint( $post ),
				);
			}
		}

		$comment = get_comment( 1 );
		if ( $comment instanceof WP_Comment && 1 === (int) $comment->comment_post_ID && 'wapuu@wordpress.example' === $comment->comment_author_email ) {
			$result['comments'][] = array(
				'id'          => 1,
				'fingerprint' => self::comment_fingerprint( $comment ),
			);
		}

		return $result;
	}

	/** Whether a discovered seed remains safe to materialize through the normal existing-post lifecycle. */
	public static function is_untouched_seed( array $discovery, WP_Post $post ): bool {
		return null === self::declined_adoption_reason( $discovery, $post );
	}

	/** Explain why an occupant cannot be adopted as untouched installation content. */
	public static function declined_adoption_reason( array $discovery, WP_Post $post ): ?string {
		if ( empty( $discovery['eligible'] ) ) {
			return 'site_not_fresh';
		}
		foreach ( $discovery['posts'] ?? array() as $candidate ) {
			if ( (int) ( $candidate['id'] ?? 0 ) === (int) $post->ID ) {
				return hash_equals( (string) ( $candidate['fingerprint'] ?? '' ), self::post_fingerprint( $post ) ) ? null : 'record_changed';
			}
		}
		return self::core_seed_mismatch( $post, (int) $post->ID ) ?? 'not_discovered';
	}

	/** Whether the owner protects this record from the importer. */
	private static function is_protected( $post ): bool {
		if ( ! class_exists( 'Static_Site_Importer_Protected_Page_Policy' ) ) {
			require_once __DIR__ . '/class-static-site-importer-protected-page-policy.php';
		}
		return $post instanceof WP_Post && Static_Site_Importer_Protected_Page_Policy::is_protected_page( $post );
	}

	/** Remove records that still exactly match their pre-import fingerprints. */
	public static function remove( array $discovery ): array {
		$report = array(
			'status'  => ! empty( $discovery['eligible'] ) ? 'completed' : 'skipped',
			'removed' => array(
				'posts'    => array(),
				'comments' => array(),
			),
			'skipped' => array(),
		);
		if ( empty( $discovery['eligible'] ) ) {
			$report['reason'] = 'site_not_fresh';
			return $report;
		}

		foreach ( $discovery['comments'] ?? array() as $candidate ) {
			$id      = (int) ( $candidate['id'] ?? 0 );
			$comment = get_comment( $id );
			if ( ! $comment instanceof WP_Comment || ! hash_equals( (string) ( $candidate['fingerprint'] ?? '' ), self::comment_fingerprint( $comment ) ) ) {
				$report['skipped'][] = array(
					'type'   => 'comment',
					'id'     => $id,
					'reason' => 'record_changed',
				);
				continue;
			}
			if ( self::is_protected( get_post( (int) $comment->comment_post_ID ) ) ) {
				$report['skipped'][] = array(
					'type'   => 'comment',
					'id'     => $id,
					'reason' => 'protected_page',
				);
				continue;
			}
			if ( wp_delete_comment( $id, true ) ) {
				$report['removed']['comments'][] = $id;
			} else {
				$report['status']    = 'partial';
				$report['skipped'][] = array(
					'type'   => 'comment',
					'id'     => $id,
					'reason' => 'delete_failed',
				);
			}
		}

		foreach ( $discovery['posts'] ?? array() as $candidate ) {
			$id   = (int) ( $candidate['id'] ?? 0 );
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || ! hash_equals( (string) ( $candidate['fingerprint'] ?? '' ), self::post_fingerprint( $post ) ) ) {
				$report['skipped'][] = array(
					'type'   => 'post',
					'id'     => $id,
					'reason' => 'record_changed',
				);
				continue;
			}
			if ( self::is_protected( $post ) ) {
				$report['skipped'][] = array(
					'type'   => 'post',
					'id'     => $id,
					'reason' => 'protected_page',
				);
				continue;
			}
			if ( wp_delete_post( $id, true ) ) {
				$report['removed']['posts'][] = $id;
			} else {
				$report['status']    = 'partial';
				$report['skipped'][] = array(
					'type'   => 'post',
					'id'     => $id,
					'reason' => 'delete_failed',
				);
			}
		}

		return $report;
	}

	/**
	 * Core's default fallback Navigation, still exactly as core created it.
	 *
	 * Rendering a Navigation block without a menu (any block theme header,
	 * including the default theme before the import activates its own) makes
	 * WP_Navigation_Fallback::create_default_fallback() publish a "Navigation"
	 * post holding only a Page List. Nobody authored it, so on a fresh site it
	 * is installation content like the seed posts. A fallback converted from a
	 * classic menu carries that menu's items and name and is never matched.
	 *
	 * @return WP_Post[]
	 */
	private static function navigation_fallbacks(): array {
		$posts = get_posts(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'name'        => 'navigation',
				'numberposts' => 10,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		return array_values( array_filter( $posts, array( self::class, 'is_navigation_fallback' ) ) );
	}

	/** Whether a Navigation post is still exactly what create_default_fallback() wrote. */
	private static function is_navigation_fallback( WP_Post $post ): bool {
		if ( 'wp_navigation' !== $post->post_type || 'publish' !== $post->post_status || 'navigation' !== $post->post_name ) {
			return false;
		}
		// Core's own title string, in core's default text domain.
		if ( _x( 'Navigation', 'Title of a Navigation menu' ) !== $post->post_title ) { // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's default text domain owns this string.
			return false;
		}
		// WP_Navigation_Fallback::get_default_fallback_blocks(): a Page List, or nothing without core/page-list.
		if ( ! in_array( (string) $post->post_content, array( '<!-- wp:page-list /-->', '' ), true ) ) {
			return false;
		}
		// Saved since creation, or written by an import: someone owns it.
		return (string) $post->post_modified_gmt === (string) $post->post_date_gmt
			&& '' === (string) get_post_meta( (int) $post->ID, '_static_site_importer_provenance', true );
	}

	private static function is_core_seed( WP_Post $post, int $id ): bool {
		return null === self::core_seed_mismatch( $post, $id );
	}

	/**
	 * Whether page 1 is still exactly the "About" page WordPress.com puts on a new site.
	 *
	 * WordPress.com gives ID 1 to this page instead of core's first post. Its link
	 * names the site, so that number is the only part that may differ. The words are
	 * known in English only: in any other language the page counts as the owner's.
	 */
	private static function is_wpcom_sample_page( WP_Post $post ): bool {
		if ( 1 !== (int) $post->ID || 'page' !== $post->post_type || 'publish' !== $post->post_status || 'about' !== $post->post_name || 'About' !== $post->post_title ) {
			return false;
		}
		// Saved since creation: someone owns it.
		if ( '' === (string) $post->post_date_gmt || (string) $post->post_modified_gmt !== (string) $post->post_date_gmt ) {
			return false;
		}
		$content = preg_replace( '~(href="https://wordpress\.com/page/)[0-9]+(/new/")~', '${1}SITE_ID${2}', trim( (string) $post->post_content ), 1 );
		return self::WPCOM_SAMPLE_PAGE === $content;
	}

	private static function core_seed_mismatch( WP_Post $post, int $id ): ?string {
		if ( 1 === $id && self::is_wpcom_sample_page( $post ) ) {
			return null;
		}
		if ( ! in_array( $id, array( 1, 2, 3 ), true ) || ( 1 === $id ? 'post' : 'page' ) !== $post->post_type || ! str_ends_with( (string) $post->guid, 1 === $id ? '/?p=1' : '/?page_id=' . $id ) ) {
			return 'not_core_seed';
		}
		if ( 3 !== $id ) {
			return null;
		}
		if ( 3 !== (int) get_option( 'wp_page_for_privacy_policy', 0 ) ) {
			return 'option_mismatch';
		}

		// wp_install_defaults() creates this draft from the localized, filterable
		// core source and assigns this exact page to the privacy-policy option.
		if ( 'draft' !== $post->post_status || __( 'Privacy Policy' ) !== $post->post_title || __( 'privacy-policy' ) !== $post->post_name || 'default' !== (string) get_post_meta( 3, '_wp_page_template', true ) ) { // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- These seed strings belong to WordPress core's default text domain.
			return 'metadata_mismatch';
		}
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			$source = ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
			if ( ! is_readable( $source ) ) {
				return 'core_source_unavailable';
			}
			require_once $source;
		}
		// Core baked the installation home into the draft. Rebuild that exact
		// source, without relaxing the comparison for any user-authored text.
		$install_home     = substr( (string) $post->guid, 0, -strlen( '/?page_id=3' ) );
		$use_install_home = static fn () => $install_home;
		add_filter( 'option_home', $use_install_home, PHP_INT_MAX );
		try {
			$expected = WP_Privacy_Policy_Content::get_default_content();
		} finally {
			remove_filter( 'option_home', $use_install_home, PHP_INT_MAX );
		}
		return $expected === (string) $post->post_content ? null : 'content_mismatch';
	}

	private static function post_fingerprint( WP_Post $post ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $post->ID, $post->post_type, $post->post_status, $post->post_name, $post->post_title, $post->post_content, $post->guid ) ) );
	}

	private static function comment_fingerprint( WP_Comment $comment ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $comment->comment_ID, $comment->comment_post_ID, $comment->comment_author, $comment->comment_author_email, $comment->comment_content ) ) );
	}
}
