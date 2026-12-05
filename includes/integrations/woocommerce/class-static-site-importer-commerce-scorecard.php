<?php
/**
 * Measured, non-gating evidence of a store import's fidelity and function.
 *
 * The commerce counterpart of the block theme scorecard: every check carries
 * `measured`, `pass_threshold` and `status` (`pass`, `fail`, `not_measured`).
 * Thresholds are provisional; the import loop decides what a failure means.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Read-only measurements of the materialized store. */
final class Static_Site_Importer_Commerce_Scorecard {
	public const SCHEMA       = 'static-site-importer/commerce-scorecard/v1';
	public const FINDING_TYPE = 'commerce_scorecard_check';

	/** Longest list a measurement keeps. */
	private const LIST_CAP = 20;

	/**
	 * Block templates a store needs, each with the WordPress template
	 * hierarchy candidates that serve it, most specific first.
	 */
	private const STORE_TEMPLATES = array(
		'single_product'   => array( 'single-product' ),
		'product_archive'  => array( 'archive-product' ),
		'product_category' => array( 'taxonomy-product_cat', 'archive-product' ),
		'cart'             => array( 'page-cart', 'cart' ),
		'checkout'         => array( 'page-checkout', 'checkout' ),
	);

	/**
	 * Build the section for a commerce import; an empty array otherwise.
	 *
	 * An import is a commerce import when a WooCommerce adapter ran (the
	 * storefront receipt) or the source carried a catalog.
	 *
	 * @param array<string,mixed> $section    Section so far (empty).
	 * @param array<string,mixed> $storefront `commerce.storefront` receipt.
	 * @param array<string,mixed> $args       Import args (`commerce_catalog`).
	 * @return array<string,mixed>
	 */
	public static function from_import( array $section, array $storefront, array $args ): array {
		$catalog = is_array( $args['commerce_catalog'] ?? null ) ? $args['commerce_catalog'] : null;
		if ( empty( $storefront ) && null === $catalog ) {
			return $section;
		}
		$woo = function_exists( 'wc_get_products' );
		return self::measure( $catalog, $woo ? self::woo_products() : null, $woo && function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '', self::template_slugs() );
	}

	/**
	 * Measure a source catalog and the store's templates against the import.
	 *
	 * @param array<string,mixed>|null           $catalog   Normalized source catalog, or null when absent.
	 * @param array<int,array<string,mixed>>|null $products  Published Woo products, or null when Woo is unavailable.
	 * @param string                             $currency  Store currency.
	 * @param array<string,string>|null          $templates Block template slug => source, or null when unresolvable.
	 * @return array<string,mixed>
	 */
	public static function measure( ?array $catalog, ?array $products, string $currency, ?array $templates ): array {
		return array(
			'schema' => self::SCHEMA,
			'gating' => false,
			'checks' => array(
				'catalog_parity'    => self::catalog_parity( $catalog, $products, $currency ),
				'template_coverage' => self::template_coverage( $templates ),
				'purchase_flow'     => array(
					'measured'       => array(),
					'pass_threshold' => array( 'failed_step_count_max' => 0 ),
					'status'         => 'not_measured',
					'reason'         => 'measured_in_browser_by_import_loop',
				),
			),
		);
	}

	/**
	 * Compare the source catalog with the store's published products.
	 *
	 * Products match by slug, then by normalized name. An incomplete
	 * (sampled) catalog cannot prove the store holds everything the source
	 * sold, so it skips the count comparison and never passes: its sampled
	 * products still fail the check when missing or mispriced.
	 *
	 * @param array<string,mixed>|null           $catalog  Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products Woo products.
	 * @param string                             $currency Store currency.
	 * @return array<string,mixed>
	 */
	public static function catalog_parity( ?array $catalog, ?array $products, string $currency ): array {
		$threshold = array(
			'missing_count_max'           => 0,
			'price_mismatch_count_max'    => 0,
			'category_mismatch_count_max' => 0,
			'currency_mismatch_count_max' => 0,
		);
		if ( null === $catalog || ! empty( $catalog['invalid'] ) || null === $products ) {
			return array(
				'measured'       => null === $products ? array() : array( 'woo_count' => count( $products ) ),
				'pass_threshold' => $threshold,
				'status'         => 'not_measured',
				'reason'         => null === $catalog ? 'source_catalog_absent' : ( ! empty( $catalog['invalid'] ) ? (string) ( $catalog['reason'] ?? 'source_catalog_invalid' ) : 'woocommerce_unavailable' ),
			);
		}
		$by_slug = array();
		$by_name = array();
		foreach ( $products as $index => $product ) {
			$by_slug[ self::slug( (string) ( $product['slug'] ?? '' ) ) ][] = $index;
			$by_name[ self::name( (string) ( $product['name'] ?? '' ) ) ][] = $index;
		}
		$complete = ! empty( $catalog['complete'] );
		$claimed  = array();
		$lists    = array_fill_keys( array( 'missing', 'price_mismatches', 'sale_price_mismatches', 'image_missing', 'variant_mismatches', 'category_mismatches' ), array() );
		$sources  = array();
		$matched  = 0;
		foreach ( $catalog['products'] ?? array() as $source ) {
			if ( '' !== $source['currency'] ) {
				$sources[ $source['currency'] ] = true;
			}
			$index = self::match( $source, $by_slug, $by_name, $claimed );
			$label = '' !== $source['slug'] ? $source['slug'] : $source['name'];
			if ( null === $index ) {
				$lists['missing'][] = $label;
				continue;
			}
			$claimed[ $index ] = true;
			++$matched;
			$woo        = $products[ $index ];
			$woo_price  = Static_Site_Importer_Commerce_Catalog::decimal( $woo['price'] ?? null );
			$woo_sale   = Static_Site_Importer_Commerce_Catalog::decimal( $woo['sale_price'] ?? null );
			$variations = (int) ( $woo['variation_count'] ?? 0 );
			if ( null !== $source['price'] && $woo_price !== $source['price'] ) {
				$lists['price_mismatches'][] = array(
					'product' => $label,
					'source'  => $source['price'],
					'woo'     => $woo_price,
				);
			}
			if ( $woo_sale !== $source['sale_price'] ) {
				$lists['sale_price_mismatches'][] = array(
					'product' => $label,
					'source'  => $source['sale_price'],
					'woo'     => $woo_sale,
				);
			}
			if ( $source['image_count'] > 0 && empty( $woo['image_count'] ) ) {
				$lists['image_missing'][] = $label;
			}
			// A single source variant is the product itself (a simple product).
			$variants = count( $source['variants'] ) > 1 ? count( $source['variants'] ) : 0;
			if ( $variations !== $variants ) {
				$lists['variant_mismatches'][] = array(
					'product' => $label,
					'source'  => $variants,
					'woo'     => $variations,
				);
			}
			$woo_categories = array_map( array( self::class, 'name' ), is_array( $woo['categories'] ?? null ) ? $woo['categories'] : array() );
			$absent         = array_values( array_filter( $source['categories'], static fn( string $category ): bool => ! in_array( self::name( $category ), $woo_categories, true ) ) );
			if ( $absent ) {
				$lists['category_mismatches'][] = array(
					'product'    => $label,
					'categories' => $absent,
				);
			}
		}
		$extra = array();
		foreach ( $products as $index => $product ) {
			if ( ! isset( $claimed[ $index ] ) ) {
				$extra[] = (string) ( $product['slug'] ?? $product['name'] ?? '' );
			}
		}
		$source_currencies = array_keys( $sources );
		$measured          = array(
			'catalog_complete' => $complete,
			'platform'         => (string) ( $catalog['platform'] ?? '' ),
			'source_count'     => (int) ( $catalog['product_count'] ?? count( $catalog['products'] ?? array() ) ),
			'sampled_count'    => count( $catalog['products'] ?? array() ),
			'woo_count'        => count( $products ),
			'matched'          => $matched,
			'count_comparison' => $complete ? 'compared' : 'skipped_incomplete_catalog',
		);
		foreach ( $lists as $key => $list ) {
			$measured[ self::count_key( $key ) ] = count( $list );
			$measured[ $key ]                    = array_slice( $list, 0, self::LIST_CAP );
		}
		$measured['extra_count']       = $complete ? count( $extra ) : null;
		$measured['extra']             = $complete ? array_slice( $extra, 0, self::LIST_CAP ) : null;
		$measured['currencies']        = array(
			'source' => $source_currencies,
			'woo'    => $currency,
		);
		$measured['currency_mismatch'] = '' !== $currency && array() !== $source_currencies && array( $currency ) !== $source_currencies;

		$measured['currency_mismatch_count'] = (int) $measured['currency_mismatch'];
		$failed                              = $measured['missing_count'] > $threshold['missing_count_max'] || $measured['price_mismatch_count'] > $threshold['price_mismatch_count_max'] || $measured['category_mismatch_count'] > $threshold['category_mismatch_count_max'] || $measured['currency_mismatch_count'] > $threshold['currency_mismatch_count_max'];
		$check                               = array(
			'measured'       => $measured,
			'pass_threshold' => $threshold,
			'status'         => $failed ? 'fail' : ( $complete ? 'pass' : 'not_measured' ),
		);
		if ( ! $failed && ! $complete ) {
			$check['reason'] = 'source_catalog_incomplete';
		}
		return $check;
	}

	/**
	 * Each store page type resolved to the block template that serves it.
	 *
	 * @param array<string,string>|null $templates Block template slug => source (`theme`, `plugin`, `custom`).
	 * @return array<string,mixed>
	 */
	public static function template_coverage( ?array $templates ): array {
		$threshold = array( 'uncovered_count_max' => 0 );
		if ( null === $templates ) {
			return array(
				'measured'       => array(),
				'pass_threshold' => $threshold,
				'status'         => 'not_measured',
				'reason'         => 'block_templates_unavailable',
			);
		}
		$page_types = array();
		$uncovered  = array();
		foreach ( self::STORE_TEMPLATES as $type => $candidates ) {
			$resolved = null;
			foreach ( $candidates as $slug ) {
				if ( isset( $templates[ $slug ] ) ) {
					$resolved = $slug;
					break;
				}
			}
			$page_types[ $type ] = array(
				'expected' => $candidates,
				'resolved' => $resolved,
				'source'   => null === $resolved ? null : $templates[ $resolved ],
			);
			if ( null === $resolved ) {
				$uncovered[] = $type;
			}
		}
		return array(
			'measured'       => array(
				'page_types'      => $page_types,
				'uncovered'       => $uncovered,
				'uncovered_count' => count( $uncovered ),
			),
			'pass_threshold' => $threshold,
			'status'         => $uncovered ? 'fail' : 'pass',
		);
	}

	/**
	 * One non-gating diagnostic per failing check. The import writes the
	 * store, so every check routes to SSI.
	 *
	 * @param array<int,array<string,mixed>> $findings  Findings so far.
	 * @param array<string,mixed>            $scorecard `commerce_scorecard` section.
	 * @return array<int,array<string,mixed>>
	 */
	public static function findings( array $findings, array $scorecard ): array {
		foreach ( is_array( $scorecard['checks'] ?? null ) ? $scorecard['checks'] : array() as $name => $check ) {
			if ( 'fail' !== ( $check['status'] ?? '' ) ) {
				continue;
			}
			$findings[] = array(
				'id'               => 'diag-commerce-scorecard-' . $name,
				'type'             => self::FINDING_TYPE,
				'severity'         => 'warning',
				'category'         => 'commerce_quality',
				'loss_class'       => 'native_conversion',
				'engine'           => 'static-site-importer',
				'stage'            => 'materialization',
				'reason_code'      => 'commerce_scorecard_' . $name,
				'check'            => (string) $name,
				'measured'         => $check['measured'] ?? array(),
				'pass_threshold'   => $check['pass_threshold'] ?? array(),
				'expected_outcome' => 'The imported store should meet the commerce scorecard pass threshold for the ' . $name . ' check.',
			);
		}
		return $findings;
	}

	/**
	 * Published Woo products, reduced to the compared fields.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function woo_products(): array {
		$products = array();
		$found    = wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => -1,
			)
		);
		foreach ( is_array( $found ) ? $found : array() as $product ) {
			$id         = (int) $product->get_id();
			$categories = function_exists( 'wp_get_post_terms' ) ? wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'names' ) ) : array();
			$products[] = array(
				'id'              => $id,
				'name'            => (string) $product->get_name(),
				'slug'            => (string) $product->get_slug(),
				'price'           => (string) $product->get_price(),
				'regular_price'   => (string) $product->get_regular_price(),
				'sale_price'      => (string) $product->get_sale_price(),
				'sku'             => (string) $product->get_sku(),
				'image_count'     => ( $product->get_image_id() ? 1 : 0 ) + count( (array) $product->get_gallery_image_ids() ),
				'variation_count' => 'variable' === $product->get_type() ? count( (array) $product->get_children() ) : 0,
				'categories'      => is_array( $categories ) ? array_map( 'strval', $categories ) : array(),
			);
		}
		return $products;
	}

	/**
	 * Block templates WordPress resolves for the active theme, including
	 * plugin-registered ones (WooCommerce's store templates).
	 *
	 * @return array<string,string>|null
	 */
	private static function template_slugs(): ?array {
		// The resolver queries posts; a runtime without the query API cannot resolve templates.
		if ( ! function_exists( 'get_block_templates' ) || ! class_exists( 'WP_Query' ) ) {
			return null;
		}
		$slugs = array();
		foreach ( get_block_templates( array(), 'wp_template' ) as $template ) {
			$slugs[ (string) $template->slug ] = (string) $template->source;
		}
		return $slugs;
	}

	/**
	 * The first unclaimed product with the source's slug, then its name.
	 *
	 * @param array<string,mixed>           $source  Source product.
	 * @param array<string,array<int,int>> $by_slug Product indexes by slug.
	 * @param array<string,array<int,int>> $by_name Product indexes by name.
	 * @param array<int,bool>               $claimed Already matched indexes.
	 */
	private static function match( array $source, array $by_slug, array $by_name, array $claimed ): ?int {
		foreach ( array( array( $by_slug, self::slug( $source['slug'] ) ), array( $by_name, self::name( $source['name'] ) ) ) as list( $index, $key ) ) {
			if ( '' === $key ) {
				continue;
			}
			foreach ( $index[ $key ] ?? array() as $candidate ) {
				if ( ! isset( $claimed[ $candidate ] ) ) {
					return $candidate;
				}
			}
		}
		return null;
	}

	/** A slug or handle, decoded and lowercased. */
	private static function slug( string $slug ): string {
		return strtolower( trim( rawurldecode( $slug ), '/ ' ) );
	}

	/** A name compared case-, accent- and punctuation-insensitively. */
	private static function name( string $name ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'remove_accents' ) ) {
			$name = remove_accents( $name );
		}
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $name ) );
	}

	/** The count key of a measured list. */
	private static function count_key( string $name ): string {
		return str_ends_with( $name, '_mismatches' ) ? substr( $name, 0, -2 ) . '_count' : $name . '_count';
	}
}
