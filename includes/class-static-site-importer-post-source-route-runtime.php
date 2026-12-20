<?php
/**
 * Exact imported post and archive routes and their source document titles,
 * shipped independently in generated runtimes.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PageRoute;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-source-route.php';

if ( ! class_exists( 'Static_Site_Importer_Post_Source_Route_Runtime', false ) ) {
	final class Static_Site_Importer_Post_Source_Route_Runtime {
		/** Register the option-backed route owner once across generated packages. */
		public static function register(): void {
			if ( defined( 'STATIC_SITE_IMPORTER_POST_SOURCE_ROUTE_RUNTIME_REGISTERED' ) ) {
				return;
			}
			define( 'STATIC_SITE_IMPORTER_POST_SOURCE_ROUTE_RUNTIME_REGISTERED', true );
			add_filter( 'rewrite_rules_array', array( self::class, 'post_source_rewrite_rules' ) );
			add_filter( 'post_link', array( self::class, 'post_source_permalink' ), 10, 2 );
			add_filter( 'page_link', array( self::class, 'page_source_permalink' ), 10, 2 );
			add_filter( 'blocks_engine_served_route', array( self::class, 'page_served_route' ), 10, 2 );
			add_filter( 'redirect_canonical', array( self::class, 'post_source_canonical' ), 10, 2 );
			add_filter( 'pre_get_document_title', array( self::class, 'source_document_title' ) );
		}

		/**
		 * Serve an imported route's captured source `<title>` verbatim. A post
		 * route reads its own provenance; archive and search views read the
		 * title persisted for their request path. Without one, core composes it.
		 *
		 * @param mixed $title Title from earlier filters; '' lets core compose it.
		 * @return mixed
		 */
		public static function source_document_title( $title ) {
			if ( '' !== $title || is_404() ) {
				return $title;
			}
			$object = get_queried_object();
			if ( $object instanceof WP_Post ) {
				$provenance = json_decode( (string) get_post_meta( $object->ID, '_static_site_importer_provenance', true ), true );
				$source     = is_array( $provenance ) && is_string( $provenance['document_title'] ?? null ) ? trim( $provenance['document_title'] ) : '';
				return '' !== $source ? esc_html( $source ) : $title;
			}
			if ( ! is_archive() && ! is_search() ) {
				return $title;
			}
			// Compare both spellings decoded, without the trailing slash.
			$path = rawurldecode( '/' . trim( (string) ( $GLOBALS['wp']->request ?? '' ), '/' ) );
			foreach ( (array) get_option( 'static_site_importer_route_document_titles', array() ) as $route => $source ) {
				if ( rawurldecode( (string) $route ) === $path && is_string( $source ) && '' !== trim( $source ) ) {
					return esc_html( trim( $source ) );
				}
			}
			return $title;
		}

		/** Exact ID rules precede archives and slug guessing, including mixed shapes. */
		public static function post_source_rewrite_rules( array $rules ): array {
			$exact = array();
			foreach ( (array) get_option( 'static_site_importer_post_routes', array() ) as $id => $route ) {
				$query = 'page' === get_post_type( $id ) ? 'page_id=' : 'p=';
				$exact[ '^' . preg_quote( ltrim( rawurldecode( $route ), '/' ), '#' ) . '/?$' ] = 'index.php?' . $query . (int) $id;
			}
			// Declared native date archives answer their source route and its pages.
			foreach ( (array) get_option( 'static_site_importer_date_archive_routes', array() ) as $route => $query ) {
				$path  = preg_quote( trim( rawurldecode( (string) $route ), '/' ), '#' );
				$query = 'index.php?' . http_build_query( array_map( 'intval', (array) $query ) );
				$exact[ '^' . $path . '/page/?([0-9]{1,})/?$' ] = $query . '&paged=$matches[1]';
				$exact[ '^' . $path . '/?$' ]                   = $query;
			}
			foreach ( (array) get_option( 'static_site_importer_term_archive_routes', array() ) as $route => $term ) {
				$exact += self::term_archive_rewrite_rules( $route, $term );
			}
			return $exact + $rules;
		}

		/** Use public query vars, with an ID for hierarchical categories. */
		public static function term_archive_rewrite_rules( string $route, array $term ): array {
			$path  = preg_quote( trim( rawurldecode( $route ), '/' ), '#' );
			$query = 'index.php?' . ( 'category' === $term['taxonomy'] ? 'cat=' . (int) $term['term_id'] : 'tag=' . rawurlencode( $term['slug'] ) );
			return array(
				'^' . $path . '/?$'               => $query,
				'^' . $path . '/page/([0-9]+)/?$' => $query . '&paged=$matches[1]',
			);
		}

		/** Use source routes without changing unrelated post permalinks. */
		public static function post_source_permalink( string $url, WP_Post $post ): string {
			$routes = get_option( 'static_site_importer_post_routes', array() );
			if ( ! isset( $routes[ $post->ID ] ) ) {
				return $url;
			}
			$route = $routes[ $post->ID ];
			return home_url( str_contains( basename( $route ), '.' ) ? $route : user_trailingslashit( $route, 'single' ) );
		}

		/** Apply the same ID-backed permalink contract to flattened pages. */
		public static function page_source_permalink( string $url, int $post_id ): string {
			$post = get_post( $post_id );
			return $post instanceof WP_Post ? self::post_source_permalink( $url, $post ) : $url;
		}

		/** Report the compiled route only in place of Blocks Engine's default page URI. */
		public static function page_served_route( mixed $route, mixed $document ): mixed {
			if ( ! is_int( $document ) || $document <= 0 || 'page' !== get_post_type( $document ) || '/' === $route ) {
				return $route;
			}
			$page_uri = '/' . trim( (string) get_page_uri( $document ), '/' );
			if ( $page_uri !== $route ) {
				return $route;
			}
			$source = Static_Site_Importer_Source_Route::served_path( $document );
			if ( null === $source ) {
				return $route;
			}

			if ( ! class_exists( RouteSlug::class ) ) {
				require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/Path/RouteSlug.php';
			}
			if ( ! class_exists( PageRoute::class ) ) {
				require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/WordPressSitePlan/PageRoute.php';
			}

			$provenance = json_decode( (string) get_post_meta( $document, '_static_site_importer_provenance', true ), true );
			$compiled   = $provenance['compiled_route'] ?? null;
			if ( is_string( $compiled ) ) {
				$compiled = '/' . trim( $compiled, '/' );
			} else {
				// Older imports only stored the source filename. Use the compiler's derivation.
				try {
					$compiled = PageRoute::fromSource( trim( $source, '/' ) );
				} catch ( InvalidArgumentException ) {
					return $route;
				}
			}
			return PageRoute::isCanonical( $compiled ) ? $compiled : $route;
		}

		/** Keep requests on the source route when it served the intended content. */
		public static function post_source_canonical( $redirect, string $requested ) {
			if ( is_singular( array( 'post', 'page' ) ) ) {
				$id     = get_queried_object_id();
				$routes = get_option( 'static_site_importer_post_routes', array() );
				if ( isset( $routes[ $id ] ) && wp_parse_url( $requested, PHP_URL_PATH ) === wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ) ) {
					return false;
				}
			}
			$archives = (array) get_option( 'static_site_importer_term_archive_routes', array() );
			if ( $archives && ( is_category() || is_tag() ) ) {
				global $wp;
				$term = get_queried_object();
				foreach ( $archives as $route => $destination ) {
					if ( $term instanceof WP_Term && $term->term_id === $destination['term_id'] && $term->taxonomy === $destination['taxonomy'] && isset( self::term_archive_rewrite_rules( $route, $destination )[ $wp->matched_rule ] ) ) {
						return false;
					}
				}
			}
			return $redirect;
		}
	}
}
