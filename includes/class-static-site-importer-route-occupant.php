<?php
/**
 * Route ownership lookup for planning and materialization.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Resolve route occupants and decide whether sources can be served. */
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

	/**
	 * Check a home-relative source path before writing an override.
	 *
	 * @param string $path Home-relative source path.
	 * @param int    $post_id Destination post ID, if any.
	 * @param array  $date_query Previously stored date queries can keep their own path.
	 * @param bool   $exact_only Count only an exact or canonical core route as native, never core's
	 *                           404 slug guess (a prefix fallback a filter can turn off).
	 * @param array  $term_archive Destination of an exact declared term archive, if any.
	 * @return array{diagnostic:array}|array{native:bool}
	 */
	public static function source_claim( string $path, int $post_id = 0, array $date_query = array(), bool $exact_only = false, array $term_archive = array() ): array {
		global $wp_rewrite;
		// Category and tag bases are not reserved: their archives answer only for
		// an existing term, which the core route check below reports as occupied.
		$first_segment = static fn( string $value ): string => explode( '/', strtolower( trim( rawurldecode( $value ), '/' ) ), 2 )[0];
		$segment       = $first_segment( $path );
		if ( 'index.php' === $segment ) {
			$segment = $first_segment( substr( ltrim( rawurldecode( $path ), '/' ), strlen( 'index.php' ) ) );
		}
		$search_base = $wp_rewrite->search_base ?? 'search';
		$search_path = strtolower( trim( rawurldecode( $path ), '/' ) );
		$search_path = str_starts_with( $search_path, 'index.php/' ) ? substr( $search_path, strlen( 'index.php/' ) ) : $search_path;
		// Only a declared route below the actual search base may displace core search.
		$allow_search = $term_archive && $wp_rewrite instanceof WP_Rewrite && str_starts_with( $search_path, strtolower( $search_base ) . '/' );
		$bases        = array(
			'wp-admin',
			'wp-login.php',
			'wp-json',
			'feed',
			'xmlrpc.php',
			'wp-content',
			'wp-includes',
			'comments',
			$wp_rewrite->feed_base ?? 'feed',
			$wp_rewrite->comments_base ?? 'comments',
			$wp_rewrite->pagination_base ?? 'page',
			$wp_rewrite->author_base ?? 'author',
			function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json',
		);
		if ( ! $allow_search || 'search' !== $first_segment( $search_base ) ) {
			$bases[] = 'search';
		}
		if ( ! $allow_search ) {
			$bases[] = $search_base;
		}
		if ( str_starts_with( $segment, 'wp-sitemap' ) || in_array( $segment, array_map( $first_segment, $bases ), true ) ) {
			return array( 'diagnostic' => self::claim_diagnostic( $path, 'source_route_reserved', 'WordPress reserves this source path.' ) );
		}

		$ignored_rules = array();
		if ( $allow_search ) {
			$search_permastruct = $wp_rewrite->get_search_permastruct();
			if ( false !== $search_permastruct ) {
				$ignored_rules = $wp_rewrite->generate_rewrite_rules( $search_permastruct, EP_SEARCH );
			}
		}
		if ( $term_archive && ( get_option( 'static_site_importer_term_archive_routes', array() )[ $path ] ?? null ) === $term_archive ) {
			require_once __DIR__ . '/class-static-site-importer-post-source-route-runtime.php';
			$ignored_rules += Static_Site_Importer_Post_Source_Route_Runtime::term_archive_rewrite_rules( $path, $term_archive );
		}
		$core = self::core_route( $path, $post_id, $date_query, $exact_only, $ignored_rules );
		$id   = $core['id'];
		// With attachment pages off (the default since WordPress 6.4) the slug only
		// redirects to the file, so the attachment serves no document there.
		if ( $id > 0 && 'attachment' === get_post_type( $id ) && ! get_option( 'wp_attachment_pages_enabled' ) ) {
			$id = 0;
		}
		if ( $id <= 0 && function_exists( 'sanitize_title_for_query' ) && function_exists( 'get_posts' ) && function_exists( 'get_page_uri' ) ) {
			$id = (int) ( self::published_route_owner( $path )->ID ?? 0 );
		}
		if ( $core['occupied'] || ( $id > 0 && ( $term_archive || ! self::is_imported_document( $id ) ) ) ) {
			return array( 'diagnostic' => self::claim_diagnostic( $path, 'source_route_occupied', 'An existing WordPress route owns this source path.' ) );
		}
		return array( 'native' => $post_id > 0 && ( $core['id'] === $post_id || $core['canonical_id'] === $post_id ) );
	}

	/** Only importer-owned pages and posts can yield their routes. */
	private static function is_imported_document( int $id ): bool {
		return in_array( get_post_type( $id ), array( 'page', 'post' ), true ) && '' !== (string) get_post_meta( $id, '_static_site_importer_provenance', true );
	}

	/** Report a skipped claim without failing the import. */
	private static function claim_diagnostic( string $path, string $reason, string $detail ): array {
		return array(
			'reason_code' => $reason,
			'severity'    => 'warning',
			'target_path' => $path,
			'detail'      => $detail,
		);
	}

	/**
	 * Resolve a core request without leaving its query or server state behind.
	 *
	 * @param string $path Home-relative request path.
	 * @param int    $post_id Destination post ID, if any.
	 * @param array  $date_query Requested date archive query, if any.
	 * @param bool   $exact_only Ignore core's 404 slug guess.
	 * @param array  $ignored_rules Rules a term archive may replace, matched by pattern and query.
	 * @return array{id:int,occupied:bool,canonical_id:int}
	 */
	private static function core_route( string $path, int $post_id, array $date_query, bool $exact_only, array $ignored_rules ): array {
		if ( ! class_exists( 'WP' ) || ! class_exists( 'WP_Query' ) ) {
			// Prefix checks already ran; resolve singular URLs if that API is available.
			return array(
				'id'           => function_exists( 'url_to_postid' ) && function_exists( 'home_url' ) ? (int) url_to_postid( home_url( $path ) ) : 0,
				'occupied'     => false,
				'canonical_id' => 0,
			);
		}

		global $wp_rewrite;
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.WP.GlobalVariablesOverride.Prohibited -- Internal request simulation, restored in finally; no user mutation.
		$names = array( 'wp', 'wp_query', 'wp_the_query', 'post', 'posts', 'request', 'query_string', 'more', 'single', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'numpages' );
		$saved = array();
		foreach ( $names as $name ) {
			$saved[ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		$server    = $_SERVER;
		$get       = $_GET;
		$post_data = $_POST;
		$headers   = headers_list();
		$status    = http_response_code();
		// A plugin can route REST outside the standard prefix. Parse it without dispatching it.
		$rest_priority = function_exists( 'has_action' ) ? has_action( 'parse_request', 'rest_api_loaded' ) : false;
		if ( false !== $rest_priority ) {
			remove_action( 'parse_request', 'rest_api_loaded', $rest_priority );
		}
		// Inspect lower-priority owners too, without changing the stored rewrite table.
		$without_ignored_rules = static fn( $rules ) => is_array( $rules ) ? array_diff_assoc( $rules, $ignored_rules ) : $rules;
		if ( $ignored_rules ) {
			$saved_rules = $wp_rewrite->rules;
			add_filter( 'option_rewrite_rules', $without_ignored_rules );
		}
		try {
			$url                       = home_url( $path );
			$_GET                      = array();
			$_POST                     = array();
			$_SERVER['REQUEST_URI']    = (string) wp_parse_url( $url, PHP_URL_PATH );
			$_SERVER['HTTP_HOST']      = (string) wp_parse_url( $url, PHP_URL_HOST ) . ( wp_parse_url( $url, PHP_URL_PORT ) ? ':' . wp_parse_url( $url, PHP_URL_PORT ) : '' );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_SERVER['PHP_SELF']       = '/index.php';
			unset( $_SERVER['PATH_INFO'] );
			$GLOBALS['wp'] = new WP();
			// Keep query vars registered by post types and plugins during init.
			if ( $saved['wp'][1] instanceof WP ) {
				$GLOBALS['wp']->public_query_vars  = $saved['wp'][1]->public_query_vars;
				$GLOBALS['wp']->private_query_vars = $saved['wp'][1]->private_query_vars;
			}
			$GLOBALS['wp_query']     = new WP_Query();
			$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
			$GLOBALS['wp']->parse_request();
			if ( ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
				return array(
					'id'           => 0,
					'occupied'     => true,
					'canonical_id' => 0,
				);
			}
			$GLOBALS['wp']->query_posts();
			$GLOBALS['wp']->handle_404();
			$query = $GLOBALS['wp_query'];
			$id    = $query->is_singular() && ! $query->is_404() ? (int) $query->get_queried_object_id() : 0;
			// An existing archive is not a post ID. Recognize our own date rule
			// so a reimport can keep the same archive without claiming it anew.
			$rule     = $GLOBALS['wp']->matched_rule;
			$own_date = $date_query && ( get_option( 'static_site_importer_date_archive_routes', array() )[ $path ] ?? null ) === $date_query
				&& '^' . preg_quote( trim( rawurldecode( $path ), '/' ), '#' ) . '/?$' === $rule;
			$occupied = ! $query->is_404() && ! $query->is_singular() && ! $own_date && ( '' !== $rule || '/' === $path );
			// Loose core 404 guesses are not occupants; they only let us omit a
			// redirect when core already sends the request to the intended post.
			if ( $exact_only ) {
				add_filter( 'do_redirect_guess_404_permalink', '__return_false', PHP_INT_MAX );
			}
			try {
				$redirect = $post_id > 0 ? redirect_canonical( $url, false ) : false;
				if ( $post_id > 0 && ! $redirect && $query->is_404() && ! $exact_only ) {
					$redirect = redirect_guess_404_permalink();
				}
			} finally {
				if ( $exact_only ) {
					remove_filter( 'do_redirect_guess_404_permalink', '__return_false', PHP_INT_MAX );
				}
			}
			return array(
				'id'           => 0 < $id ? $id : (int) url_to_postid( $url ),
				'occupied'     => $occupied,
				'canonical_id' => $redirect ? (int) url_to_postid( $redirect ) : 0,
			);
		} finally {
			if ( $ignored_rules ) {
				remove_filter( 'option_rewrite_rules', $without_ignored_rules );
				$wp_rewrite->rules = $saved_rules;
			}
			if ( false !== $rest_priority ) {
				add_action( 'parse_request', 'rest_api_loaded', $rest_priority );
			}
			$_SERVER = $server;
			$_GET    = $get;
			$_POST   = $post_data;
			foreach ( $saved as $name => $state ) {
				if ( $state[0] ) {
					$GLOBALS[ $name ] = $state[1];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			if ( ! headers_sent() && headers_list() !== $headers ) {
				header_remove();
				foreach ( $headers as $header ) {
					header( $header, false );
				}
			}
			if ( ! headers_sent() && is_int( $status ) && http_response_code() !== $status ) {
				header( 'HTTP/1.1 ' . $status, true, $status );
			}
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification, WordPress.WP.GlobalVariablesOverride.Prohibited
}
