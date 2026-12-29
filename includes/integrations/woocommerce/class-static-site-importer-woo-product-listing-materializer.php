<?php
/**
 * WooCommerce product archive for a producer-declared store listing.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns each `generic/product-listings/v1` store listing into WooCommerce's
 * product archive.
 *
 * A source shop page lists products in a grid and lets a script filter, sort
 * and count them. The listing region holds one `woocommerce/product-collection`
 * around its children that inherits the archive query, so WooCommerce runs the filtering, sorting
 * and paging:
 *
 * - the grid element lists the archive's products with the imported card
 *   (see the product-grid adapter);
 * - the sort control becomes `catalog-sorting` and the result count
 *   `product-results-count`;
 * - a category or seeded-attribute facet (buttons, a select or radios) and a
 *   price range keep their source block, wired to the archive's own query
 *   parameter: the server renders the requested state and choosing an option
 *   loads the archive URL with that parameter. WooCommerce's filter blocks
 *   draw their own chips, checkboxes and two-handle slider, in term order and
 *   without the source's "all" option, so the source controls are what keep
 *   the source design.
 *
 * Any other control keeps its source block unchanged. The theme serves this
 * archive markup as `archive-product`. A page listing queries its category with
 * native pagination, so products the owner adds to the category show up there;
 * page 1 is the source products in source order. A listing without a category,
 * or whose order the category cannot reproduce, stays hand-picked. Empty grids become no-results
 * content beside a live product template. Page sort selects use catalog ordering;
 * other page controls retain their source markup.
 */
final class Static_Site_Importer_Woo_Product_Listing_Materializer {
	/** Theme template WooCommerce renders for the shop page and product taxonomies. */
	public const ARCHIVE_TEMPLATE = 'templates/archive-product.html';

	/** Block metadata naming the archive query parameter a source control sets. */
	public const CONTROL_KEY = 'staticSiteImporterListingControl';

	/** Semantic meanings shared by producer sort options and catalog ordering. */
	private const SORT_ORDERS = array(
		'default'    => 'menu_order',
		'newest'     => 'date',
		'price_asc'  => 'price',
		'price_desc' => 'price-desc',
		'name_asc'   => 'title-asc',
		'name_desc'  => 'title-desc',
		'popularity' => 'popularity',
		'rating'     => 'rating',
	);

	/** Query variable naming the catalog order one listing query asks for. */
	private const ORDER_QUERY_VAR = 'static_site_importer_listing_order';

	/** Native paging appended after the grid of a paginated page listing. */
	private const PAGINATION = '<!-- wp:query-pagination {"layout":{"type":"flex","justifyContent":"center"}} --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->';

	/** Products per page of a page listing whose source showed its whole category on one page. */
	private const PAGE_SIZE = 12;

	/** Script handle that turns a wired source control's change into the archive URL. */
	private const CONTROL_SCRIPT = 'static-site-importer-listing-controls';

	public static function woocommerce_available(): bool {
		return class_exists( 'WC_Product' ) && function_exists( 'wc_attribute_taxonomy_id_by_name' );
	}

	public static function new_report( string $status = 'skipped' ): array {
		return array(
			'status'           => $status,
			'reason'           => '',
			'counts'           => array(
				'mapped'  => 0,
				'skipped' => 0,
				'error'   => 0,
			),
			'product_listings' => array(),
			'rollback'         => array( 'menu_order' => array() ),
		);
	}

	/**
	 * Map adopted grids and verified empty listing regions. The others keep
	 * their source controls. The first populated listing sets the archive's default
	 * order: WooCommerce sorts its catalog by menu order, then title.
	 */
	public static function materialize( array $manifest, array $args = array() ): array {
		unset( $args );
		$listings  = is_array( $manifest['product_listings'] ?? null ) ? array_values( array_filter( $manifest['product_listings'], 'is_array' ) ) : array();
		$available = self::woocommerce_available();
		$report    = self::new_report( empty( $listings ) || ! $available ? 'skipped' : 'completed' );
		if ( empty( $listings ) ) {
			$report['reason'] = 'empty_validated_manifest';
			return $report;
		}
		if ( ! $available ) {
			$report['reason'] = 'woocommerce_inactive';
		}
		foreach ( $listings as $listing ) {
			$reason = $available ? '' : 'woocommerce_inactive';
			if ( '' === $reason && ( ( ! is_array( $listing['grid'] ?? null ) && empty( $listing['empty_listing'] ) ) || empty( $listing['bindings'] ) ) ) {
				$reason = 'listing_grid_not_adopted';
			}
			// Products seed independently before listings. Decline an adopted grid
			// whose card cannot become a WooCommerce template, before binding it.
			if ( '' === $reason && is_array( $listing['grid'] ?? null ) && empty( $listing['empty_listing'] ) && '' === Static_Site_Importer_Woo_Product_Grid_Materializer::inherited_grid_block_markup( $listing['grid'] ) ) {
				$reason = 'woocommerce_listing_card_unexpressible';
			}
			$status = '' === $reason ? 'mapped' : 'skipped';
			$row    = array_filter(
				array(
					'source_path' => (string) ( $listing['source_path'] ?? '' ),
					'selector'    => (string) ( $listing['selector'] ?? '' ),
					'status'      => $status,
					'reason'      => $reason,
				),
				static fn( string $value ): bool => '' !== $value
			);
			if ( $available && 'woocommerce_listing_card_unexpressible' !== $reason && ! empty( $listing['category']['name'] ) && ! empty( $listing['category']['slug'] ) ) {
				$row = array_merge( $row, self::materialize_category( $listing, $listings ) );
				if ( isset( $row['error'] ) ) {
					$status           = 'error';
					$row['status']    = $status;
					$report['status'] = 'error';
				}
			}
			$row['controls'] = array();
			foreach ( $listing['controls'] ?? array() as $control ) {
				if ( 'sort' === ( $control['kind'] ?? '' ) ) {
					$row['controls'][] = array(
						'id'     => (string) ( $control['id'] ?? '' ),
						'reason' => null === self::sort_parameter( $control ) ? 'sort_options_unmappable' : '',
					);
				}
			}
			$report['product_listings'][] = $row;
			++$report['counts'][ $status ];
			if ( 'mapped' === $status && is_array( $listing['grid'] ?? null ) ) {
				// A listing with a category always carries its source order, ahead of
				// products added later (menu order 0); otherwise only the first
				// populated listing sets the catalog order.
				$term_id = (int) ( $row['term_id'] ?? 0 );
				$floor   = self::unlisted_menu_order( $term_id, array_keys( Static_Site_Importer_Woo_Product_Grid_Materializer::product_ids( $listing['grid'] ) ) ) ?? ( $term_id > 0 ? 0 : null );
				if ( null !== $floor || array() === $report['rollback']['menu_order'] ) {
					$report['rollback']['menu_order'] += self::apply_source_order( $listing['grid'], $floor, $report['rollback']['menu_order'] );
				}
			}
		}
		return $report;
	}

	/**
	 * The seeded category this listing shows. The product seeder names it
	 * after the listing (by name or slug); among same-named categories under
	 * different parents, the listing's own holds the most of its products.
	 * A listing named after neither (a page-title name, a de-duplicated `-1`
	 * slug) shows the one most specific category holding all its products.
	 * WooCommerce's default category is never that one: it holds whatever has
	 * no category, not what the source listed together.
	 *
	 * @param array<string,mixed>            $category    Listing category name and slug.
	 * @param array<int,int>                 $product_ids Products on the listing.
	 * @param array<int,array<string,mixed>> $listings    Every listing in the manifest.
	 */
	private static function seeded_category( array $category, array $product_ids, array $listings ): ?WP_Term {
		if ( empty( $product_ids ) ) {
			return null;
		}
		$terms   = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'object_ids' => $product_ids,
				'hide_empty' => false,
			)
		);
		$default = (int) get_option( 'default_product_cat', 0 );
		$best    = null;
		$share   = 0;
		$common  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$held = 0;
			foreach ( $product_ids as $id ) {
				$held += has_term( (int) $term->term_id, 'product_cat', $id ) ? 1 : 0;
			}
			if ( count( $product_ids ) === $held && $default !== (int) $term->term_id ) {
				$common[ (int) $term->term_id ] = $term;
			}
			if ( self::names_term( $category, $term ) && $held > $share ) {
				$best  = $term;
				$share = $held;
			}
		}
		if ( null !== $best ) {
			return $best;
		}
		// Products join every category along their path, so the shared
		// categories form a chain; its one leaf is the listing's category.
		$parents = array_map( static fn( WP_Term $term ): int => (int) $term->parent, $common );
		$leaves  = array_diff_key( $common, array_flip( $parents ) );
		$leaf    = 1 === count( $leaves ) ? reset( $leaves ) : null;
		return $leaf instanceof WP_Term && ! self::belongs_to_wider_listing( $leaf, $product_ids, $listings ) ? $leaf : null;
	}

	/**
	 * Whether a listing is named after the term, by name or slug.
	 *
	 * @param array<string,mixed> $category Listing category name and slug.
	 */
	private static function names_term( array $category, WP_Term $term ): bool {
		$names = array( $term->name, sanitize_title( $term->name ) );
		return in_array( (string) ( $category['name'] ?? '' ), $names, true ) || in_array( (string) ( $category['slug'] ?? '' ), $names, true );
	}

	/**
	 * Whether the term is the category of a listing that shows all these
	 * products and more. The narrower listing is then a selection from it, and
	 * querying the term would fill its page with the wider listing's products.
	 * Further pages of one paginated listing show other products, so they
	 * still share its category.
	 *
	 * @param array<int,int>                 $product_ids Products on the narrower listing.
	 * @param array<int,array<string,mixed>> $listings    Every listing in the manifest.
	 */
	private static function belongs_to_wider_listing( WP_Term $term, array $product_ids, array $listings ): bool {
		foreach ( $listings as $listing ) {
			if ( ! is_array( $listing['grid'] ?? null ) || ! is_array( $listing['category'] ?? null ) || ! self::names_term( $listing['category'], $term ) ) {
				continue;
			}
			$shown = array_keys( Static_Site_Importer_Woo_Product_Grid_Materializer::product_ids( $listing['grid'] ) );
			if ( count( $shown ) > count( $product_ids ) && array() === array_diff( $product_ids, $shown ) ) {
				return true;
			}
		}
		return false;
	}

	/** Check seeder provenance without loading importer code into the generated runtime. */
	private static function owns_product( int $id ): bool {
		return '1' === get_post_meta( $id, '_static_site_importer_seeded_product', true );
	}

	/**
	 * Ensure the listing category and append grid membership, retaining a rollback receipt.
	 *
	 * @param array<string,mixed>            $listing  Prepared listing.
	 * @param array<int,array<string,mixed>> $listings Every listing in the manifest.
	 * @return array<string,mixed> Category receipt, including any partial assignments on error.
	 */
	private static function materialize_category( array $listing, array $listings ): array {
		$category = $listing['category'];
		$ids      = is_array( $listing['grid'] ?? null ) ? Static_Site_Importer_Woo_Product_Grid_Materializer::product_ids( $listing['grid'] ) : array();
		$ids      = array_filter( $ids, static fn( int $id ): bool => self::owns_product( $id ), ARRAY_FILTER_USE_KEY );
		$term     = self::seeded_category( $category, array_keys( $ids ), $listings );
		if ( ! $term instanceof WP_Term ) {
			$term = get_term_by( 'slug', (string) $category['slug'], 'product_cat' );
		}
		$created = false;
		if ( $term instanceof WP_Term ) {
			$term_id = (int) $term->term_id;
		} else {
			$inserted = wp_insert_term( (string) $category['name'], 'product_cat', array( 'slug' => (string) $category['slug'] ) );
			if ( is_wp_error( $inserted ) ) {
				return array( 'error' => $inserted->get_error_message() );
			}
			$term_id = (int) $inserted['term_id'];
			$created = true;
		}
		$row = array(
			'term_id'              => $term_id,
			'term_created'         => $created,
			'assigned_product_ids' => array(),
			'added_product_ids'    => array(),
		);
		foreach ( array_keys( $ids ) as $id ) {
			$existing = has_term( $term_id, 'product_cat', $id );
			$assigned = wp_set_object_terms( $id, $term_id, 'product_cat', true );
			if ( is_wp_error( $assigned ) ) {
				$row['error'] = $assigned->get_error_message();
				break;
			}
			$row['assigned_product_ids'][] = $id;
			if ( ! $existing ) {
				$row['added_product_ids'][] = $id;
			}
		}
		return $row;
	}

	/**
	 * The lowest menu order among the term's published products outside the
	 * grid, or null when the term holds only the grid's products.
	 *
	 * @param int   $term_id     Listing `product_cat` term.
	 * @param int[] $product_ids Grid product ids.
	 */
	private static function unlisted_menu_order( int $term_id, array $product_ids ): ?int {
		if ( $term_id <= 0 || array() === $product_ids || ! function_exists( 'get_posts' ) ) {
			return null;
		}
		$unlisted = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'post__not_in'     => array_map( 'intval', $product_ids ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Bounded by one source page of products.
				'orderby'          => 'menu_order',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The listing's category membership.
					array(
						'taxonomy' => 'product_cat',
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
			)
		);
		return isset( $unlisted[0] ) ? (int) $unlisted[0]->menu_order : null;
	}

	/**
	 * Whether the term's published products, in catalog order, are exactly the
	 * grid's in source order. Products another listing ordered first may not be.
	 *
	 * @param int   $term_id     Listing `product_cat` term.
	 * @param int[] $product_ids Grid product ids in source order.
	 */
	private static function term_lists_in_order( int $term_id, array $product_ids ): bool {
		if ( $term_id <= 0 || array() === $product_ids || ! function_exists( 'get_posts' ) ) {
			return false;
		}
		$listed = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'posts_per_page'   => count( $product_ids ) + 1,
				'orderby'          => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The listing's category membership.
					array(
						'taxonomy' => 'product_cat',
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
			)
		);
		return array_map( 'intval', $product_ids ) === array_map( 'intval', $listed );
	}

	/**
	 * Number the grid's products in source order. With a floor (a paginated
	 * listing), the positions are negative and below it, so the source page sorts
	 * ahead of the term's unlisted products, which default to menu order 0.
	 *
	 * @param array<string,mixed> $grid   Adopted grid.
	 * @param int|null            $floor  Lowest menu order among the term's unlisted products.
	 * @param array<int,int>      $placed Products another listing already ordered in this run.
	 * @return array<int,int> Each reordered product's previous menu order, by id.
	 */
	public static function apply_source_order( array $grid, ?int $floor = null, array $placed = array() ): array {
		$products = array();
		foreach ( is_array( $grid['items'] ?? null ) ? $grid['items'] : array() as $item ) {
			$slug    = is_array( $item ) ? sanitize_title( (string) ( $item['product'] ?? '' ) ) : '';
			$product = '' === $slug ? null : get_page_by_path( $slug, OBJECT, 'product' );
			if ( $product instanceof WP_Post && ! isset( $products[ $product->ID ] ) && ! isset( $placed[ $product->ID ] ) && self::owns_product( (int) $product->ID ) ) {
				$products[ $product->ID ] = $product;
			}
		}
		$previous = array();
		$position = null === $floor ? 0 : min( 0, $floor ) - count( $products ) - 1;
		foreach ( $products as $product ) {
			$previous[ $product->ID ] = (int) $product->menu_order;
			++$position;
			if ( $position !== (int) $product->menu_order ) {
				wp_update_post(
					array(
						'ID'         => $product->ID,
						'menu_order' => $position,
					)
				);
			}
		}
		return $previous;
	}

	/** Restore product ordering and remove only category data added by this receipt. */
	public static function rollback( array $report ): array {
		$failures = array();
		foreach ( $report['product_listings'] ?? array() as $row ) {
			$term_id = (int) ( $row['term_id'] ?? 0 );
			foreach ( $row['added_product_ids'] ?? array() as $id ) {
				$removed = wp_remove_object_terms( (int) $id, $term_id, 'product_cat' );
				if ( is_wp_error( $removed ) || false === $removed ) {
					$failures[] = (int) $id;
				}
			}
		}
		foreach ( $report['product_listings'] ?? array() as $row ) {
			$term_id = (int) ( $row['term_id'] ?? 0 );
			if ( ! empty( $row['term_created'] ) ) {
				$deleted = wp_delete_term( $term_id, 'product_cat' );
				if ( is_wp_error( $deleted ) || false === $deleted ) {
					$failures[] = $term_id;
				}
			}
		}
		$failures = array_merge( $failures, self::restore_order( $report ) );
		return array() === $failures ? array( 'status' => 'rolled_back' ) : array(
			'status'   => 'partial',
			'failures' => $failures,
		);
	}

	/**
	 * Put back each reordered product's previous menu order.
	 *
	 * @param array<string,mixed> $report Import report.
	 * @return array<int,int> Products that could not be restored.
	 */
	public static function restore_order( array $report ): array {
		$failures = array();
		foreach ( is_array( $report['rollback']['menu_order'] ?? null ) ? $report['rollback']['menu_order'] : array() as $id => $menu_order ) {
			$product = get_post( (int) $id );
			if ( ! $product instanceof WP_Post || (int) $product->menu_order === (int) $menu_order ) {
				continue;
			}
			$restored = wp_update_post(
				array(
					'ID'         => (int) $id,
					'menu_order' => (int) $menu_order,
				),
				true
			);
			if ( is_wp_error( $restored ) ) {
				$failures[] = (int) $id;
			}
		}
		return $failures;
	}

	public static function binding_block_markup( array $entity, array $result ): string {
		$entity['term_id'] = (int) ( $result['term_id'] ?? 0 );
		return 'mapped' === ( $result['status'] ?? '' ) ? self::collection_block_markup( $entity, true ) : '';
	}

	/** Classic themes keep the source listing; WooCommerce's classic archive has no imported design. */
	public static function binding_classic_render( array $entity, array $result ): array {
		unset( $entity, $result );
		return array();
	}

	/**
	 * The listing region inside an archive product collection, with the grid
	 * listing the archive's products and each control a WooCommerce block.
	 */
	public static function archive_block_markup( array $entity ): string {
		return self::collection_block_markup( $entity, false );
	}

	/**
	 * Build the page's hand-picked collection or the archive's inheriting collection.
	 *
	 * @param array<string,mixed> $entity Listing with its adopted grid.
	 * @param bool                $page   Whether to use the page query and source controls.
	 * @return string
	 */
	private static function collection_block_markup( array $entity, bool $page ): string {
		$grid        = is_array( $entity['grid'] ?? null ) ? $entity['grid'] : array();
		$product_ids = $page ? array_keys( Static_Site_Importer_Woo_Product_Grid_Materializer::product_ids( $grid ) ) : array();
		$page        = $page && ( array() !== $product_ids || ! empty( $entity['empty_listing'] ) );
		$term_id     = 0;
		if ( $page ) {
			$term    = function_exists( 'get_term_by' ) ? get_term_by( 'slug', (string) ( $entity['category']['slug'] ?? '' ), 'product_cat' ) : null;
			$term_id = (int) ( $entity['term_id'] ?? 0 );
			$term_id = $term_id > 0 ? $term_id : ( $term instanceof WP_Term ? (int) $term->term_id : 0 );
		}
		// A term holding more products than the source page shows pages through all
		// of them. One the source page shows whole keeps showing it as it grows.
		$partial = $page && null !== self::unlisted_menu_order( $term_id, $product_ids );
		$paged   = $partial || ( $page && self::term_lists_in_order( $term_id, $product_ids ) );
		$region  = '';
		foreach ( is_array( $entity['bindings'] ?? null ) ? $entity['bindings'] : array() as $binding ) {
			$region = is_array( $binding ) && 'commerce_listing' === ( $binding['role'] ?? '' ) ? (string) ( $binding['search_block_markup'] ?? '' ) : $region;
		}
		$grid_anchor = (string) ( $grid['bindings'][0]['search_block_markup'] ?? '' );
		$grid_markup = array() === $grid ? '' : Static_Site_Importer_Woo_Product_Grid_Materializer::inherited_grid_block_markup( $grid );
		if ( ! empty( $entity['empty_listing'] ) ) {
			$grid_anchor = (string) ( $entity['empty_grid_markup'] ?? '' );
			if ( '' === $grid_anchor ) {
				return '';
			}
			$grid_markup = '<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/product-template --><!-- wp:woocommerce/product-image /--><!-- wp:post-title {"isLink":true} /--><!-- wp:woocommerce/product-price /--><!-- wp:woocommerce/product-button /--><!-- /wp:woocommerce/product-template -->'
				. '<!-- wp:woocommerce/product-collection-no-results -->' . $grid_anchor . '<!-- /wp:woocommerce/product-collection-no-results --></div><!-- /wp:group -->';
		}
		if ( '' === $region || '' === $grid_markup || 1 !== substr_count( $region, $grid_anchor ) ) {
			return '';
		}
		// The archive pages through the whole catalog at the source page's size.
		$region = str_replace( $grid_anchor, $grid_markup . ( $paged || ! $page ? self::PAGINATION : '' ), $region );

		$controls = array();
		foreach ( is_array( $entity['controls'] ?? null ) ? $entity['controls'] : array() as $control ) {
			if ( is_array( $control ) ) {
				$controls[ (string) ( $control['id'] ?? '' ) ] = $control;
			}
		}
		foreach ( is_array( $entity['control_bindings'] ?? null ) ? $entity['control_bindings'] : array() as $binding ) {
			$search      = is_array( $binding ) ? (string) ( $binding['search_block_markup'] ?? '' ) : '';
			$control     = $controls[ (string) ( $binding['control'] ?? '' ) ] ?? array();
			$replacement = $page && 'sort' !== ( $control['kind'] ?? '' ) ? '' : self::control_block_markup( $control, $search );
			// A control WooCommerce cannot express, or one the listing does not
			// hold exactly once, keeps its source block.
			if ( '' !== $replacement && '' !== $search && 1 === substr_count( $region, $search ) ) {
				$region = str_replace( $search, $replacement, $region );
			}
		}

		$blocks = parse_blocks( $region );
		$blocks = array_values( array_filter( $blocks, static fn( array $block ): bool => is_string( $block['blockName'] ?? null ) ) );
		if ( 1 !== count( $blocks ) ) {
			return '';
		}
		$listing = $blocks[0];

		$attrs = array(
			'queryId'    => abs( crc32( (string) ( $entity['source_path'] ?? '' ) . "\n" . (string) ( $entity['selector'] ?? '' ) ) ) % 1000000,
			'query'      => array(
				'perPage'                  => 9,
				'pages'                    => 0,
				'offset'                   => 0,
				'postType'                 => 'product',
				'order'                    => 'asc',
				'orderBy'                  => 'title',
				'search'                   => '',
				'exclude'                  => array(),
				'inherit'                  => true,
				'taxQuery'                 => array(),
				'isProductCollectionBlock' => true,
				'woocommerceOnSale'        => false,
				'woocommerceStockStatus'   => array( 'instock', 'outofstock', 'onbackorder' ),
				'woocommerceAttributes'    => array(),
			),
			'tagName'    => 'div',
			'collection' => 'woocommerce/product-collection/product-catalog',
		);
		if ( ! $page && ! empty( $grid['items'] ) ) {
			$shown = count( $grid['items'] );
			// A list that shows everything it counts has no page size of its own:
			// its length must not become one for the products added later.
			$attrs['query']['perPage'] = self::lists_everything( $entity, $shown ) ? max( $attrs['query']['perPage'], $shown ) : $shown;
		}
		if ( $paged ) {
			// Page 1 is the source page: its products carry menu orders below the
			// rest of the term, which follows in catalog order (menu order, then title).
			$attrs['query']['perPage'] = $partial ? count( $product_ids ) : max( self::PAGE_SIZE, count( $product_ids ) );
			$attrs['query']['pages']   = 0;
			$attrs['query']['orderBy'] = 'menu_order';
			$attrs['query']['order']   = 'asc';
			$attrs['collection']       = 'woocommerce/product-collection/by-category';
		} elseif ( $page && array() !== $product_ids ) {
			$attrs['query']['inherit']                       = false;
			$attrs['query']['woocommerceHandPickedProducts'] = $product_ids;
			$attrs['query']['orderBy']                       = 'post__in';
			$attrs['query']['perPage']                       = count( $product_ids );
			$attrs['query']['pages']                         = 1;
			$attrs['collection']                             = 'woocommerce/product-collection/hand-picked';
		}
		if ( $page ) {
			$attrs['query']['inherit']                        = false;
			$attrs['query']['taxQuery']                       = $term_id > 0 ? array( 'product_cat' => array( $term_id ) ) : array();
			$attrs['query']['staticSiteImporterListingQuery'] = true;
		}
		// The source has no box between the region and its children. When the plan
		// styles a transparent collection box, take it here too, so a region laid
		// out as a flex row or grid still lays out its own columns.
		$transport = $grid['collection_layout']['wrapper_classes']['collection'] ?? '';
		$transport = is_string( $transport ) ? $transport : '';
		if ( '' !== $transport ) {
			$attrs['className'] = $transport;
		}
		$opening = '<div class="' . esc_attr( trim( 'wp-block-woocommerce-product-collection ' . $transport ) ) . '">';
		$content = $listing['innerContent'];
		$closing = end( $content );
		// The collection sits inside the region, around its children, so the
		// region keeps its place among its siblings: a source rule that reaches
		// it through a sibling combinator (`.sidebar + .content`) still matches.
		// A region without children to hold is wrapped instead.
		if ( ! empty( $listing['innerBlocks'] ) && is_string( $content[0] ?? null ) && is_string( $closing ) && count( $content ) > 2 ) {
			$listing['innerContent'] = array( $content[0], null, $closing );
			$listing['innerBlocks']  = array(
				array(
					'blockName'    => 'woocommerce/product-collection',
					'attrs'        => $attrs,
					'innerBlocks'  => $listing['innerBlocks'],
					'innerContent' => array_merge( array( $opening ), array_slice( $content, 1, -1 ), array( '</div>' ) ),
				),
			);
			return serialize_block( $listing );
		}
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $attrs ) : json_encode( $attrs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		if ( ! is_string( $json ) ) {
			return '';
		}
		return '<!-- wp:woocommerce/product-collection ' . $json . ' -->' . $opening
			. serialize_block( $listing )
			. '</div><!-- /wp:woocommerce/product-collection -->';
	}

	/** Whether the source's own result count names no more products than the `$shown` it lists. */
	private static function lists_everything( array $entity, int $shown ): bool {
		foreach ( is_array( $entity['controls'] ?? null ) ? $entity['controls'] : array() as $control ) {
			if ( 'result_count' === ( $control['kind'] ?? '' ) && preg_match_all( '/\d+/', (string) ( $control['label'] ?? '' ), $numbers ) > 0 ) {
				return max( 0, ...array_map( 'intval', $numbers[0] ) ) <= $shown;
			}
		}
		return false;
	}

	/**
	 * The WooCommerce block for one listing control, the source block wired to
	 * the archive's query parameter, or '' when the control keeps its source.
	 */
	private static function control_block_markup( array $control, string $source ): string {
		$kind  = (string) ( $control['kind'] ?? '' );
		$wired = self::control_parameter( $control, $source );
		if ( null !== $wired ) {
			return self::wired_source_markup( $source, $wired );
		}
		if ( 'sort' === $kind ) {
			return '';
		}
		return 'result_count' === $kind ? '<!-- wp:woocommerce/product-results-count /-->' : '';
	}

	private static function attribute_id( array $control ): int {
		if ( ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) || ! function_exists( 'wc_sanitize_taxonomy_name' ) ) {
			return 0;
		}
		$slug = wc_sanitize_taxonomy_name( (string) ( $control['key'] ?? '' ) );
		return '' === $slug ? 0 : (int) wc_attribute_taxonomy_id_by_name( $slug );
	}

	/**
	 * The archive query parameter a sort, facet or price range sets. A facet
	 * lists each source option's parameter value in source order, `''` for
	 * its reset option; a range names the bound that clears the parameter.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function control_parameter( array $control, string $source = '' ): ?array {
		$kind = (string) ( $control['kind'] ?? '' );
		if ( 'range' === $kind && 'price' === ( $control['field'] ?? '' ) && is_numeric( $control['min'] ?? null ) && is_numeric( $control['max'] ?? null ) ) {
			$max = 'min' !== ( $control['bound'] ?? 'max' );
			return array(
				'param' => $max ? 'max_price' : 'min_price',
				'shape' => 'range',
				'clear' => (string) ( $max ? $control['max'] : $control['min'] ),
			);
		}
		if ( 'range' === $kind && 'price' === ( $control['field'] ?? '' ) && in_array( $control['bound'] ?? '', array( 'min', 'max' ), true ) && ! array_key_exists( 'min', $control ) && ! array_key_exists( 'max', $control ) ) {
			return array(
				'param' => $control['bound'] . '_price',
				'shape' => 'range',
				'clear' => '',
			);
		}
		if ( 'sort' === $kind ) {
			return self::sort_parameter( $control );
		}
		if ( 'result_count' === $kind ) {
			// The source's own wording, with the archive's total in place of its number.
			return 1 === preg_match( '/\d/', (string) ( $control['label'] ?? '' ) ) ? array( 'shape' => 'count' ) : null;
		}
		$shape = (string) ( $control['shape'] ?? '' );
		if ( 'facet' !== $kind || ! in_array( $shape, array( 'select', 'buttons', 'radio' ), true ) ) {
			return null;
		}
		$role  = (string) ( $control['role'] ?? '' );
		$param = 'category' === $role ? 'categories' : ( 'attribute' === $role && self::attribute_id( $control ) > 0 ? 'filter_' . wc_sanitize_taxonomy_name( (string) $control['key'] ) : '' );
		if ( '' === $param ) {
			return null;
		}
		$values = array();
		foreach ( is_array( $control['options'] ?? null ) ? $control['options'] : array() as $option ) {
			$value = is_array( $option ) && is_scalar( $option['value'] ?? null ) ? (string) $option['value'] : '';
			// Seeded categories are slugged from their name, attribute terms keep the value.
			$values[] = ! empty( $option['reset'] ) ? '' : ( 'categories' === $param ? sanitize_title( $value ) : $value );
		}
		$wired = array(
			'param'  => $param,
			'shape'  => $shape,
			'values' => $values,
		);
		if ( 'buttons' === $shape ) {
			$wired['state_class'] = self::button_state_class( $source );
		}
		return array() === $values ? null : $wired;
	}

	/**
	 * The source sort select wired to WooCommerce's `orderby`, each option
	 * mapped to the catalog order it names; null when an option names an order
	 * WooCommerce cannot run. Options without a known producer order are disabled.
	 *
	 * @param array<string,mixed> $control Producer sort control.
	 * @return array<string,mixed>|null
	 */
	public static function sort_parameter( array $control ): ?array {
		$orders = self::SORT_ORDERS;
		$values = array();
		foreach ( is_array( $control['options'] ?? null ) ? $control['options'] : array() as $option ) {
			$order    = is_array( $option ) && is_string( $option['order'] ?? null ) ? $option['order'] : '';
			$values[] = $orders[ $order ] ?? null;
		}
		return array() === array_filter( $values, 'is_string' ) ? null : array(
			'param'  => 'orderby',
			'shape'  => 'select',
			'values' => $values,
		);
	}

	/**
	 * The class only the source's selected button carries, which marks the
	 * requested option; '' when no single button stands out.
	 */
	private static function button_state_class( string $source ): string {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return '';
		}
		$owners = array();
		$index  = 0;
		$tags   = new WP_HTML_Tag_Processor( $source );
		while ( $tags->next_tag() ) {
			if ( ! self::is_button( $tags ) ) {
				continue;
			}
			$classes = $tags->get_attribute( 'class' );
			$classes = preg_split( '/\s+/', is_string( $classes ) ? trim( $classes ) : '', -1, PREG_SPLIT_NO_EMPTY );
			foreach ( array_unique( is_array( $classes ) ? $classes : array() ) as $class ) {
				$owners[ $class ][] = $index;
			}
			++$index;
		}
		$unique  = array_filter( $owners, static fn( array $buttons ): bool => 1 === count( $buttons ) );
		$holders = array_unique( array_merge( array(), ...array_values( $unique ) ) );
		return $index > 2 && 1 === count( $holders ) ? implode( ' ', array_keys( $unique ) ) : '';
	}

	/** Whether the processor is on one of a facet's options: an option, a radio or a button. */
	private static function is_option( WP_HTML_Tag_Processor $tags, string $shape ): bool {
		if ( 'select' === $shape ) {
			return 'OPTION' === $tags->get_tag();
		}
		if ( 'radio' === $shape ) {
			return 'INPUT' === $tags->get_tag() && 'radio' === strtolower( (string) $tags->get_attribute( 'type' ) );
		}
		return self::is_button( $tags );
	}

	private static function is_button( WP_HTML_Tag_Processor $tags ): bool {
		return ! $tags->is_tag_closer() && ( 'BUTTON' === $tags->get_tag() || 'button' === $tags->get_attribute( 'role' ) );
	}

	/**
	 * What each option of a select or radio group submits, in order: its value,
	 * or an option's text when it has none. Empty for a control whose options
	 * submit nothing of their own (buttons).
	 *
	 * @return array<int,string>
	 */
	private static function source_options( string $html, string $shape ): array {
		$pattern = array(
			'select' => '#<option\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>([^<]*)#i',
			'radio'  => '#<input\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>()#i',
		)[ $shape ] ?? '';
		$html    = 'select' === $shape ? (string) preg_replace( '#</select\s*>.*$#is', '', $html ) : $html;
		if ( '' === $pattern || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! preg_match_all( $pattern, $html, $found, PREG_SET_ORDER ) ) {
			return array();
		}
		$options = array();
		foreach ( $found as list( $tag, $text ) ) {
			$tags = new WP_HTML_Tag_Processor( $tag );
			if ( ! $tags->next_tag() || ! self::is_option( $tags, $shape ) ) {
				continue;
			}
			$value     = $tags->get_attribute( 'value' );
			$text      = trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$options[] = is_string( $value ) ? $value : ( true === $value ? '' : $text );
		}
		return $options;
	}

	/**
	 * The parameter value of each option the control holds now. An owner may
	 * delete, reorder or add options, so each is found by what it submitted in
	 * the source; one the source did not have keeps its own value. A control
	 * wired without `sources` still pairs its options by position.
	 *
	 * @param array<string,mixed> $wired Wired parameter.
	 * @return array<int,string|null>
	 */
	private static function live_option_values( string $content, array $wired ): array {
		$values  = array_values( $wired['values'] );
		$sources = is_array( $wired['sources'] ?? null ) ? array_values( $wired['sources'] ) : array();
		if ( array() === $sources || count( $sources ) !== count( $values ) ) {
			return $values;
		}
		return array_map(
			static function ( string $option ) use ( $sources, $values ): ?string {
				$at = array_search( $option, $sources, true );
				return false === $at ? $option : $values[ $at ];
			},
			self::source_options( $content, (string) ( $wired['shape'] ?? '' ) )
		);
	}

	/** The source control block, carrying the parameter it sets. */
	private static function wired_source_markup( string $source, array $wired ): string {
		$blocks = parse_blocks( $source );
		if ( 1 !== count( $blocks ) || ! is_string( $blocks[0]['blockName'] ?? null ) ) {
			return '';
		}
		$sources = isset( $wired['values'] ) ? self::source_options( $source, (string) ( $wired['shape'] ?? '' ) ) : array();
		if ( array() !== $sources && count( $sources ) === count( $wired['values'] ) && count( array_unique( $sources ) ) === count( $sources ) ) {
			$wired['sources'] = $sources;
		}
		$blocks[0]['attrs']['metadata'][ self::CONTROL_KEY ] = $wired;
		return serialize_block( $blocks[0] );
	}

	/**
	 * Whether the active theme designs WooCommerce's product archive, so the
	 * shop page's URL is served by that archive.
	 */
	public static function theme_designs_product_archive(): bool {
		return function_exists( 'get_theme_file_path' ) && is_readable( get_theme_file_path( self::ARCHIVE_TEMPLATE ) );
	}

	public static function register(): void {
		if ( defined( 'STATIC_SITE_IMPORTER_LISTING_RUNTIME_REGISTERED' ) ) {
			return;
		}
		define( 'STATIC_SITE_IMPORTER_LISTING_RUNTIME_REGISTERED', true );
		add_filter( 'loop_shop_per_page', array( self::class, 'archive_per_page' ), 20 );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'page_ordering' ), 100, 2 );
		// After the product collection's own sorting clauses.
		add_filter( 'posts_clauses', array( self::class, 'order_clauses' ), 20, 2 );
		add_filter( 'render_block', array( self::class, 'render_control' ), 10, 2 );
	}

	/**
	 * Honour catalog ordering only on imported, non-inheriting listing collections.
	 *
	 * @param array<string,mixed> $query Query variables.
	 * @param WP_Block            $block Product template with collection query context.
	 * @return array<string,mixed>
	 */
	public static function page_ordering( array $query, WP_Block $block ): array {
		if ( empty( $block->context['query']['staticSiteImporterListingQuery'] ) || ! empty( $block->context['query']['inherit'] ) ) {
			return $query;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog ordering.
		$order = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : '';
		if ( ! in_array( $order, self::SORT_ORDERS, true ) || ! function_exists( 'WC' ) ) {
			return $query;
		}
		// WooCommerce splits a value such as `price-desc` only when it reads the
		// request itself; an explicit order is passed as its two parts.
		list( $orderby, $direction ) = array_pad( explode( '-', $order, 2 ), 2, '' );

		$catalog = WC()->query->get_catalog_ordering_args( $orderby, $direction );
		// It sorts price, popularity and rating by filtering the clauses of every later
		// query. `order_clauses()` applies them to this listing's query alone.
		WC()->query->remove_ordering_args();
		return array_merge( $query, $catalog, array( self::ORDER_QUERY_VAR => $order ) );
	}

	/**
	 * Sort one listing query by WooCommerce's product lookup table.
	 *
	 * @param array<string,string> $clauses Query clauses.
	 * @param WP_Query             $query   Query being built.
	 * @return array<string,string>
	 */
	public static function order_clauses( array $clauses, WP_Query $query ): array {
		if ( ! function_exists( 'WC' ) ) {
			return $clauses;
		}
		switch ( $query->get( self::ORDER_QUERY_VAR ) ) {
			case 'price':
				return WC()->query->order_by_price_asc_post_clauses( $clauses );
			case 'price-desc':
				return WC()->query->order_by_price_desc_post_clauses( $clauses );
			case 'popularity':
				return WC()->query->order_by_popularity_post_clauses( $clauses );
			case 'rating':
				return WC()->query->order_by_rating_post_clauses( $clauses );
		}
		return $clauses;
	}

	/**
	 * Render a wired source control in the state the archive request asks
	 * for, and mark it for the script that loads the archive URL on change.
	 */
	public static function render_control( string $content, array $block ): string {
		$wired = $block['attrs']['metadata'][ self::CONTROL_KEY ] ?? null;
		if ( is_array( $wired ) && 'count' === ( $wired['shape'] ?? null ) ) {
			return self::render_count( $content );
		}
		$param = is_array( $wired ) && is_string( $wired['param'] ?? null ) ? $wired['param'] : '';
		if ( '' === $param || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A public archive filter, read like WooCommerce reads it.
		$requested = isset( $_GET[ $param ] ) && is_string( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : '';
		$shape     = (string) ( $wired['shape'] ?? '' );
		$values    = is_array( $wired['values'] ?? null ) ? self::live_option_values( $content, $wired ) : array();
		if ( 'buttons' === $shape && 'categories' === $param ) {
			list( $content, $values ) = self::live_category_buttons( $content, $values, (string) ( $wired['state_class'] ?? '' ) );
		}
		$tags = new WP_HTML_Tag_Processor( $content );
		if ( 'range' === $shape ) {
			if ( ! $tags->next_tag( array( 'tag_name' => 'input' ) ) ) {
				return $content;
			}
			$tags->set_attribute( 'data-ssi-listing-param', $param );
			$tags->set_attribute( 'data-ssi-listing-clear', (string) ( $wired['clear'] ?? '' ) );
			if ( is_numeric( $requested ) ) {
				$tags->set_attribute( 'value', $requested );
			}
			self::enqueue_control_script();
			return $tags->get_updated_html();
		}
		// The select itself, or the element holding the buttons or radios.
		if ( ! $tags->next_tag( 'select' === $shape ? array( 'tag_name' => 'select' ) : null ) ) {
			return $content;
		}
		$tags->set_attribute( 'data-ssi-listing-param', $param );
		$tags->set_attribute( 'data-ssi-listing-clear', '' );
		if ( 'select' === $shape ) {
			$tags->set_attribute( 'name', $param );
		}
		// WooCommerce reads a comma list; a single-choice control shows its first value.
		$chosen = explode( ',', $requested )[0];
		if ( '' === $chosen && 'orderby' === $param && in_array( 'menu_order', $values, true ) ) {
			$chosen = 'menu_order';
		}
		if ( ! in_array( $chosen, $values, true ) ) {
			// Nothing this control offers is requested: keep the source state.
			$chosen = null;
		}
		$state = trim( (string) ( $wired['state_class'] ?? '' ) );
		$index = 0;
		$total = count( $values );
		while ( $index < $total && $tags->next_tag() ) {
			if ( ! self::is_option( $tags, $shape ) ) {
				continue;
			}
			$value = $values[ $index++ ];
			if ( null === $value ) {
				$tags->set_attribute( 'disabled', true );
				$tags->remove_attribute( 'selected' );
				continue;
			}
			if ( 'buttons' === $shape ) {
				$tags->set_attribute( 'data-ssi-listing-value', $value );
			} else {
				$tags->set_attribute( 'value', $value );
			}
			if ( null === $chosen ) {
				continue;
			}
			$on = $value === $chosen;
			if ( 'buttons' !== $shape ) {
				$attribute = 'select' === $shape ? 'selected' : 'checked';
				$on ? $tags->set_attribute( $attribute, true ) : $tags->remove_attribute( $attribute );
				continue;
			}
			$tags->set_attribute( 'aria-pressed', $on ? 'true' : 'false' );
			foreach ( '' === $state ? array() : explode( ' ', $state ) as $class ) {
				$on ? $tags->add_class( $class ) : $tags->remove_class( $class );
			}
		}
		self::enqueue_control_script();
		return $tags->get_updated_html();
	}

	/**
	 * The category buttons for the store's current categories: the source's
	 * reset buttons stay, and each category with products gets a copy of the
	 * source's first category button, in source order and then by name, so a
	 * category added after the import appears and an emptied one leaves.
	 *
	 * @param array<int,string> $values Parameter value of each source button.
	 * @return array{0:string,1:array<int,string>} The buttons and their values.
	 */
	private static function live_category_buttons( string $content, array $values, string $state ): array {
		$unchanged = array( $content, $values );
		if ( ! function_exists( 'get_terms' ) || ! preg_match_all( '#<button\b[^>]*>.*?</button>#is', $content, $found, PREG_OFFSET_CAPTURE ) || count( $found[0] ) !== count( $values ) ) {
			return $unchanged;
		}
		$template = null;
		$before   = array();
		$after    = array();
		foreach ( $found[0] as $index => $match ) {
			if ( '' !== $values[ $index ] ) {
				$template = $template ?? $match[0];
			} elseif ( null === $template ) {
				$before[] = $match[0];
			} else {
				$after[] = $match[0];
			}
		}
		$terms = null === $template ? array() : get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
			)
		);
		if ( ! is_array( $terms ) || array() === $terms ) {
			return $unchanged;
		}
		$rank = array_flip( $values );
		usort( $terms, static fn( WP_Term $a, WP_Term $b ): int => array( $rank[ $a->slug ] ?? PHP_INT_MAX, $a->name ) <=> array( $rank[ $b->slug ] ?? PHP_INT_MAX, $b->name ) );
		$buttons = '';
		$live    = array_fill( 0, count( $before ), '' );
		foreach ( $terms as $term ) {
			$buttons .= self::term_button( (string) $template, $term->name, $state );
			$live[]   = $term->slug;
		}
		$live  = array_merge( $live, array_fill( 0, count( $after ), '' ) );
		$last  = $found[0][ count( $found[0] ) - 1 ];
		$start = (int) $found[0][0][1];
		$end   = (int) $last[1] + strlen( $last[0] );
		return array( substr( $content, 0, $start ) . implode( '', $before ) . $buttons . implode( '', $after ) . substr( $content, $end ), $live );
	}

	/** A copy of the source category button naming one category, unselected. */
	private static function term_button( string $template, string $name, string $state ): string {
		$label = trim( html_entity_decode( wp_strip_all_tags( $template ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$tags  = new WP_HTML_Tag_Processor( $template );
		if ( ! $tags->next_tag() ) {
			return '';
		}
		// A data-* hook carrying the button's label names the new category.
		foreach ( $tags->get_attribute_names_with_prefix( 'data-' ) ?? array() as $attribute ) {
			if ( $label === $tags->get_attribute( $attribute ) ) {
				$tags->set_attribute( $attribute, $name );
			}
		}
		foreach ( '' === trim( $state ) ? array() : explode( ' ', trim( $state ) ) as $class ) {
			$tags->remove_class( $class );
		}
		$html = $tags->get_updated_html();
		return preg_match( '#^(<button\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>).*(</button>)$#is', $html, $parts ) ? $parts[1] . esc_html( $name ) . $parts[2] : '';
	}

	/**
	 * The source count text with the number of products the archive found,
	 * replacing the first number in its text; unchanged outside a query.
	 */
	private static function render_count( string $content ): string {
		$query = $GLOBALS['wp_query'] ?? null;
		if ( ! $query instanceof WP_Query ) {
			return $content;
		}
		$counted = preg_replace( '/(>[^<\d]*)\d[\d,.]*/', '${1}' . (int) $query->found_posts, $content, 1 );
		return is_string( $counted ) ? $counted : $content;
	}

	private static function enqueue_control_script(): void {
		if ( ! function_exists( 'wp_register_script' ) || wp_script_is( self::CONTROL_SCRIPT, 'enqueued' ) ) {
			return;
		}
		wp_register_script( self::CONTROL_SCRIPT, false, array(), '1', array( 'in_footer' => true ) );
		wp_add_inline_script( self::CONTROL_SCRIPT, self::control_script() );
		wp_enqueue_script( self::CONTROL_SCRIPT );
	}

	/** Load the archive's first page with the control's parameter set, or cleared at its reset value. */
	public static function control_script(): string {
		return <<<'JS'
function ssiListingLoad(control, value) {
	var url = new URL(window.location.href);
	var param = control.getAttribute('data-ssi-listing-param');
	url.pathname = url.pathname.replace(/\/page\/\d+\/?$/, '/');
	url.searchParams.delete('paged');
	if (value === control.getAttribute('data-ssi-listing-clear')) {
		url.searchParams.delete(param);
	} else {
		url.searchParams.set(param, value);
	}
	window.location.assign(url.toString());
}
document.addEventListener('submit', function (event) {
	var form = event.target;
	var control = form instanceof HTMLFormElement ? form.querySelector('select[data-ssi-listing-param="orderby"]') : null;
	if (!control) return;
	event.preventDefault();
	ssiListingLoad(control, control.value);
});
document.addEventListener('change', function (event) {
	var target = event.target instanceof Element ? event.target : null;
	var control = target ? target.closest('[data-ssi-listing-param]') : null;
	if (control) ssiListingLoad(control, target.value);
});
document.addEventListener('click', function (event) {
	var option = event.target instanceof Element ? event.target.closest('[data-ssi-listing-value]') : null;
	var control = option ? option.closest('[data-ssi-listing-param]') : null;
	if (!control) return;
	event.preventDefault();
	ssiListingLoad(control, option.getAttribute('data-ssi-listing-value'));
});
JS;
	}

	/**
	 * The designed archive pages at its collection's `perPage`, the source
	 * listing's page size; WooCommerce reads an inheriting collection's page
	 * size from the main query.
	 */
	public static function archive_per_page( mixed $per_page ): mixed {
		$template = self::theme_designs_product_archive() ? (string) file_get_contents( get_theme_file_path( self::ARCHIVE_TEMPLATE ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The theme's own template.
		foreach ( '' === $template ? array() : parse_blocks( $template ) as $block ) {
			$size = self::collection_per_page( $block );
			if ( $size > 0 ) {
				return $size;
			}
		}
		return $per_page;
	}

	/** The first inheriting product collection's `perPage` in a block tree, or 0. */
	private static function collection_per_page( array $block ): int {
		$query = $block['attrs']['query'] ?? array();
		if ( 'woocommerce/product-collection' === ( $block['blockName'] ?? '' ) && is_array( $query ) && ! empty( $query['inherit'] ) ) {
			return max( 0, (int) ( $query['perPage'] ?? 0 ) );
		}
		foreach ( $block['innerBlocks'] ?? array() as $inner ) {
			$size = is_array( $inner ) ? self::collection_per_page( $inner ) : 0;
			if ( $size > 0 ) {
				return $size;
			}
		}
		return 0;
	}
}
