<?php
/**
 * Resolve native store destinations for captured source routes.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Woo_Routes {
	/**
	 * Each catalog category's source route mapped to its seeded product category archive.
	 *
	 * @param array<int,array{path:array<int,string>,source_route:string}> $categories Content-index catalog categories.
	 * @return array<string,string> Normalized source route => relative term link.
	 */
	public static function product_category_routes( array $categories ): array {
		$routes = array();
		if ( ! class_exists( 'Static_Site_Importer_Woo_Product_Seeder' ) ) {
			return $routes;
		}
		foreach ( $categories as $category ) {
			$route   = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $category['source_route'] );
			$term_id = '' === $route ? 0 : Static_Site_Importer_Woo_Product_Seeder::category_term_id( $category['path'] );
			$link    = $term_id > 0 ? get_term_link( $term_id, 'product_cat' ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}


	/**
	 * Brand listing routes mapped to their seeded `product_brand` archives.
	 *
	 * @param array<int,array{name:string,source_route:string}> $brands Declared brands.
	 * @return array<string,string>
	 */
	public static function product_brand_routes( array $brands ): array {
		$routes = array();
		if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_brand' ) ) {
			return $routes;
		}
		foreach ( $brands as $brand ) {
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $brand['source_route'] );
			$term  = '' === $route ? null : term_exists( $brand['name'], 'product_brand' );
			$link  = is_array( $term ) ? get_term_link( (int) $term['term_id'], 'product_brand' ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}


	/**
	 * Tag listing routes mapped to their seeded `product_tag` archives.
	 *
	 * @param array<int,array{name:string,source_route:string}> $tags Declared product tags.
	 * @return array<string,string>
	 */
	public static function product_tag_routes( array $tags ): array {
		$routes = array();
		if ( ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'product_tag' ) ) {
			return $routes;
		}
		foreach ( $tags as $tag ) {
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $tag['source_route'] );
			$term  = '' === $route ? null : term_exists( $tag['name'], 'product_tag' );
			$link  = is_array( $term ) ? get_term_link( (int) $term['term_id'], 'product_tag' ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}

	/**
	 * Give the store's own pages their titles in the site language.
	 *
	 * WooCommerce creates these pages when it is activated, before the import
	 * sets the language. A title that is no longer WooCommerce's English one is
	 * the owner's or the source's and stays; so does every page address.
	 *
	 * @param array<mixed> $state  Prepared materialization state.
	 * @param string       $locale Applied site locale.
	 * @return array<string,string> New titles by WooCommerce page name.
	 */
	public static function translate_page_titles( array &$state, string $locale ): array {
		$titles = array();
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return $titles;
		}
		$file = WP_LANG_DIR . '/plugins/woocommerce-' . $locale . '.mo';
		if ( ! is_readable( $file ) ) {
			return $titles;
		}
		// The running request cannot switch to a language installed within it.
		require_once ABSPATH . 'wp-includes/pomo/mo.php';
		$translations = new MO();
		$translations->import_from_file( $file );
		$defaults = array(
			'shop'      => 'Shop',
			'cart'      => 'Cart',
			'checkout'  => 'Checkout',
			'myaccount' => 'My account',
		);
		foreach ( $defaults as $page => $default ) {
			$id    = (int) wc_get_page_id( $page );
			$title = (string) $translations->translate( $default, 'Page title' );
			if ( $id <= 0 || $title === $default || get_post_field( 'post_title', $id, 'raw' ) !== $default ) {
				continue;
			}
			$state['rollback']['post_titles'][ $id ] = $default;

			$updated = wp_update_post(
				wp_slash(
					array(
						'ID'         => $id,
						'post_title' => $title,
					)
				),
				true
			);
			if ( ! is_wp_error( $updated ) ) {
				$titles[ $page ] = $title;
			}
		}
		return $titles;
	}

	/**
	 * Store listings declared with the `shop` role (a listing of the whole
	 * catalog, or one the catalog names no category or tag for) mapped to the
	 * store's shop page.
	 *
	 * @param array<int,array{role:string,route:string}> $pages Declared store pages.
	 * @return array<string,string>
	 */
	public static function shop_routes( array $pages ): array {
		$routes = array();
		$shop   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$link   = $shop > 0 ? get_permalink( $shop ) : '';
		if ( ! is_string( $link ) || '' === $link ) {
			return $routes;
		}
		foreach ( $pages as $page ) {
			$route = 'shop' === $page['role'] ? Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $page['route'] ) : '';
			if ( '' !== $route ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}

	/**
	 * Store page routes mapped to the destination store's cart and account pages.
	 *
	 * The conventional `/cart` and `/account` routes are always included; a
	 * producer adds its platform's own (BigCommerce `/cart.php`, for one).
	 *
	 * @param array<int,array{role:string,route:string}> $pages Declared store pages.
	 * @return array<string,string>
	 */
	public static function store_page_routes( array $pages ): array {
		$routes = array();
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return $routes;
		}
		$pages[] = array(
			'role'  => 'cart',
			'route' => '/cart',
		);
		$pages[] = array(
			'role'  => 'account',
			'route' => '/account',
		);
		foreach ( $pages as $page ) {
			if ( ! in_array( $page['role'], array( 'cart', 'account' ), true ) ) {
				continue;
			}
			$route = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $page['route'] );
			$id    = (int) wc_get_page_id( 'account' === $page['role'] ? 'myaccount' : 'cart' );
			if ( '' !== $route && $id > 0 ) {
				$routes[ $route ] = wp_make_link_relative( (string) get_permalink( $id ) );
			}
		}
		return $routes;
	}


	/**
	 * Add-to-cart links that name a product by its source id
	 * (`/cart.php?product_id=7`) add the seeded product through the store's cart.
	 *
	 * @param array<int,array{role:string,route:string,product_parameter?:string}> $pages   Store pages from the content index.
	 * @param array<int,array<string,mixed>>                                         $reports Materialized entity reports.
	 * @return array<string,string> Query-qualified source routes to local add-to-cart links.
	 */
	public static function add_to_cart_routes( array $pages, array $reports ): array {
		$routes = array();
		$cart   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'cart' ) : 0;
		if ( $cart <= 0 ) {
			return $routes;
		}
		$products = array();
		foreach ( $reports as $report ) {
			foreach ( $report['products'] ?? array() as $product ) {
				if ( (int) ( $product['id'] ?? 0 ) > 0 && is_string( $product['source_id'] ?? null ) ) {
					$products[ $product['source_id'] ] = (int) $product['id'];
				}
			}
		}
		foreach ( $pages as $page ) {
			$route     = Static_Site_Importer_Route_Link_Rewriter::normalized_route_path( $page['route'] );
			$parameter = $page['product_parameter'] ?? '';
			if ( 'add_to_cart' !== $page['role'] || '' === $route || '' === $parameter ) {
				continue;
			}
			foreach ( $products as $source_id => $id ) {
				$routes[ $route . '?' . $parameter . '=' . $source_id ] = wp_make_link_relative( add_query_arg( 'add-to-cart', $id, (string) get_permalink( $cart ) ) );
			}
		}
		return $routes;
	}


	/** Add native listing destinations for captured taxonomy routes. */
	public static function listing_routes( array $routes, array $args ): array {
		return $routes + self::product_category_routes( (array) ( $args['product_categories'] ?? array() ) )
			+ self::product_brand_routes( (array) ( $args['product_brands'] ?? array() ) )
			+ self::product_tag_routes( (array) ( $args['product_tags'] ?? array() ) )
			+ self::shop_routes( (array) ( $args['store_pages'] ?? array() ) );
	}

	/** Add native store pages and source cart actions. */
	public static function action_routes( array $routes, array $args ): array {
		$pages = (array) ( $args['store_pages'] ?? array() );
		return $routes + self::store_page_routes( $pages ) + self::add_to_cart_routes( $pages, $args['materialized_entity_reports'] ?? array() );
	}

	/** Translate a captured catalog search when the native store is available. */
	public static function destination( ?string $destination, string $route, string $suffix ): ?string {
		if ( '/search' === $route && function_exists( 'wc_get_page_id' ) ) {
			parse_str( ltrim( $suffix, '?' ), $query );
			return wp_make_link_relative( home_url( '/?s=' . rawurlencode( is_string( $query['q'] ?? null ) ? $query['q'] : '' ) . '&post_type=product' ) );
		}
		return $destination;
	}

	/**
	 * Leave store page types to the commerce scorecard's template_coverage:
	 * the theme scorecard's template hierarchy drops product pages, product
	 * taxonomy archives and the shop page, so each is graded once.
	 *
	 * @param array<string,mixed> $plan      Theme scorecard site plan.
	 * @param array<int,string>   $types     Plan post types.
	 * @param callable            $page_path Page id => site path.
	 * @return array<string,mixed>
	 */
	public static function scorecard( array $plan, array $types, callable $page_path ): array {
		$shop             = function_exists( 'get_option' ) ? $page_path( get_option( 'woocommerce_shop_page_id' ) ) : null;
		$shop             = is_string( $shop ) && '' !== trim( $shop, '/' ) ? trim( $shop, '/' ) : null;
		$plan['pages']    = array_values(
			array_filter(
				$plan['pages'] ?? array(),
				static fn( array $page ): bool => 'product' !== ( $page['post_type'] ?? '' ) && ( null === $shop || trim( (string) preg_replace( '~(^|/)index\.html$~', '/', (string) $page['route'] ), '/' ) !== $shop )
			)
		);
		$plan['archives'] = array_values( array_filter( $plan['archives'] ?? array(), static fn( array $archive ): bool => ! in_array( $archive['taxonomy'] ?? '', array( 'product_cat', 'product_tag', 'product_brand' ), true ) ) );
		return $plan;
	}
}
