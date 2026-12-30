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

require_once __DIR__ . '/class-static-site-importer-commerce-catalog.php';

/** Read-only measurements of the materialized store. */
final class Static_Site_Importer_Commerce_Scorecard {
	public const SCHEMA       = 'static-site-importer/commerce-scorecard/v1';
	public const FINDING_TYPE = 'commerce_scorecard_check';

	/** Block metadata SSI writes on core blocks it binds to the store at render. */
	private const BOUND_METADATA = array(
		'staticSiteImporterItemSlot'       => 'item_slot',
		'staticSiteImporterCartLink'       => 'cart_link',
		'staticSiteImporterListingControl' => 'listing_control',
		'staticSiteImporterListingQuery'   => 'listing_query',
	);

	/** Currency markers a price figure sits beside (heuristic). */
	private const CURRENCY = '(?:US\$|R\$|C\$|A\$|[$€£¥₹₩₽]|\b(?:USD|EUR|GBP|CAD|AUD|MXN|BRL|JPY|CHF|ARS|COP|CLP|PEN|INR)\b)';

	/** A price figure: grouped thousands and up to two decimals, either convention. */
	private const FIGURE = '(\d{1,3}(?:[.,\x{00A0} ]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)';

	/** Add-to-cart wording in the languages the corpus sells in (heuristic). */
	private const ADD_TO_CART = '/(?:add to (?:cart|bag|basket)|buy now|añadir|agregar al carrito|comprar|ajouter au panier|in den warenkorb|aggiungi al carrello|adicionar ao carrinho|in winkelwagen)/iu';

	/**
	 * Words that label a price rather than say something about it, in the
	 * languages the corpus sells in ("Sale price", "From", "Desde"). A text
	 * left with at most PRODUCT_TEXT_RESIDUE other words once its price
	 * figures, a product name and these labels are removed is a product
	 * field, not prose that mentions one.
	 */
	private const PRICE_LABELS = array( 'price', 'prices', 'sale', 'regular', 'original', 'current', 'from', 'to', 'was', 'now', 'only', 'each', 'unit', 'per', 'precio', 'oferta', 'desde', 'de', 'a', 'prix', 'dès', 'des', 'ab', 'preis', 'prezzo', 'da', 'preço', 'por', 'van', 'voor', 'vanaf', 'prijs' );

	/** Other words a product field's text may hold (see PRICE_LABELS). */
	private const PRODUCT_TEXT_RESIDUE = 2;

	/**
	 * A product card: an unbound container whose subtree holds an image, a
	 * standalone price and at most this many text blocks. Its short texts
	 * (at most PRODUCT_TEXT_WORDS words) are product fields.
	 */
	private const CARD_TEXTS_MAX = 6;

	/** Longest text, in words, that counts as a product field in a product context. */
	private const PRODUCT_TEXT_WORDS = 12;

	/** Blocks that render an image, for product card detection. */
	private const IMAGE_BLOCKS = array( 'core/image', 'core/cover', 'core/media-text', 'core/post-featured-image', 'woocommerce/product-image' );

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
	 * @param array<string,mixed> $receipt    Materialization receipt.
	 * @param array<string,mixed> $entities   Materialized entity reports.
	 * @return array<string,mixed>
	 */
	public static function from_import( array $section, array $storefront, array $args, array $receipt = array(), array $entities = array() ): array {
		$catalog = is_array( $args['commerce_catalog'] ?? null ) ? $args['commerce_catalog'] : null;
		if ( empty( $storefront ) && null === $catalog ) {
			return $section;
		}
		$woo     = function_exists( 'wc_get_products' );
		$context = array(
			'documents'  => self::documents( $receipt ),
			'storefront' => $storefront,
			'regions'    => self::unbound_regions( $receipt, $entities ),
			'routes'     => $woo ? self::source_routes( $entities, $args ) : array(),
			'redirects'  => self::redirects(),
		);
		return self::measure( $catalog, $woo ? self::woo_products() : null, $woo && function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '', self::template_slugs(), $context );
	}

	/**
	 * Measure a source catalog and the store's templates against the import.
	 *
	 * @param array<string,mixed>|null            $catalog   Normalized source catalog, or null when absent.
	 * @param array<int,array<string,mixed>>|null $products  Published Woo products, or null when Woo is unavailable.
	 * @param string                              $currency  Store currency.
	 * @param array<string,string>|null           $templates Block template slug => source, or null when unresolvable.
	 * @param array<string,mixed>                 $context   Import evidence: `documents` (path => block markup,
	 *                                                        or null), `storefront`, `regions`, `routes`, `redirects`.
	 * @return array<string,mixed>
	 */
	public static function measure( ?array $catalog, ?array $products, string $currency, ?array $templates, array $context = array() ): array {
		$documents = is_array( $context['documents'] ?? null ) && function_exists( 'parse_blocks' ) ? array_map( 'parse_blocks', $context['documents'] ) : null;
		$scan      = null === $documents ? null : self::scan( $documents );
		return array(
			'schema' => self::SCHEMA,
			'gating' => false,
			'checks' => array(
				'catalog_parity'     => self::catalog_parity( $catalog, $products, $currency ),
				'template_coverage'  => self::template_coverage( $templates ),
				'purchase_flow'      => array(
					'measured'       => array(),
					'pass_threshold' => array( 'failed_step_count_max' => 0 ),
					'status'         => 'not_measured',
					'reason'         => 'measured_in_browser_by_import_loop',
					'measured_by'    => 'browser',
				),
				'bound_commerce_ui'  => self::bound_commerce_ui( $scan, is_array( $context['regions'] ?? null ) ? $context['regions'] : array(), $context['storefront'] ?? array(), self::reference_names( $catalog, $products ), self::known_prices( $catalog, $products ) ),
				'url_continuity'     => self::url_continuity( $catalog, $products, is_array( $context['routes'] ?? null ) ? $context['routes'] : array(), is_array( $context['redirects'] ?? null ) ? $context['redirects'] : array() ),
				'structured_data'    => self::structured_data( $catalog, $products ),
				'content_ownership'  => self::content_ownership( $scan, $catalog, $products ),
				'operator_readiness' => self::operator_readiness( is_array( $context['storefront'] ?? null ) ? $context['storefront'] : array() ),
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
	 * Commerce controls in the generated templates, parts and pages: native
	 * Woo blocks and SSI-bound blocks against static lookalikes.
	 *
	 * Bound: every `woocommerce/*` block, and every core block carrying the
	 * metadata SSI's runtime binds to the store (item slot, cart link,
	 * listing control or query); a bound block's descendants are its own.
	 * Static: product regions SSI declared but did not bind (`regions`, from
	 * the entity reports and runtime bindings), plus two documented
	 * heuristics outside bound blocks: a price figure beside a currency
	 * marker in a product-shaped text (see product_text()), and a button
	 * worded or classed as add to cart. A price mentioned in prose (a
	 * sentence, banner copy, a policy clause) is not a lookalike; a price
	 * beside a product name (`$names`) is. Nor is a price of something the
	 * store does not sell (see unsold_offer()).
	 *
	 * @param array<string,mixed>|null       $scan       Document scan, or null when unparsed.
	 * @param array<int,array<string,mixed>> $regions    Unbound product regions.
	 * @param array<string,mixed>            $storefront `commerce.storefront` receipt.
	 * @param array<int,string>              $names      Normalized reference product names.
	 * @param array<int,string>              $prices     Prices the catalog and the store know.
	 * @return array<string,mixed>
	 */
	public static function bound_commerce_ui( ?array $scan, array $regions, array $storefront, array $names = array(), array $prices = array() ): array {
		$threshold = array( 'static_lookalike_count_max' => 0 );
		if ( null === $scan ) {
			return self::not_measured( $threshold, 'block_documents_unavailable' );
		}
		$static = array_merge(
			array_map( static fn( array $region ): array => array( 'kind' => 'unbound_product_region' ) + $region, $regions ),
			array_map( static fn( array $text ): array => array( 'kind' => 'price_text' ) + self::locate( $text ), array_values( array_filter( $scan['texts'], static fn( array $text ): bool => self::priced_product_text( $text, $names ) && ( self::names_product( $text, $names ) || ! self::unsold_offer( $text, self::figures( $text['text'] ), $prices, $scan ) ) ) ) ),
			array_map( static fn( array $button ): array => array( 'kind' => 'add_to_cart' ) + self::locate( $button ), $scan['buttons'] )
		);
		$bound  = array_sum( $scan['bound'] );
		$kinds  = array_count_values( array_column( $static, 'kind' ) );
		ksort( $kinds );
		$measured = array(
			'documents_scanned'      => $scan['documents'],
			'bound_count'            => $bound,
			'bound_by_kind'          => $scan['bound'],
			'static_lookalike_count' => count( $static ),
			'static_by_kind'         => $kinds,
			'static_lookalikes'      => array_slice( $static, 0, self::LIST_CAP ),
			'bound_share'            => $bound + count( $static ) > 0 ? round( $bound / ( $bound + count( $static ) ), 2 ) : null,
			'binding_count'          => (int) ( $storefront['binding_count'] ?? 0 ),
		);
		if ( 0 === $bound + count( $static ) ) {
			return self::not_measured( $threshold, 'no_commerce_controls', $measured );
		}
		return array(
			'measured'       => $measured,
			'pass_threshold' => $threshold,
			'status'         => $static ? 'fail' : 'pass',
		);
	}

	/**
	 * Source product and collection URLs resolve to their Woo destination on
	 * the imported site, directly or through a redirect SSI registered.
	 *
	 * Routes come from SSI evidence: each seeded product's source route and
	 * each declared category or brand listing. A catalog product's
	 * `source_url` counts too when its last path segment is the product's
	 * slug; otherwise it names the page the product was read from (a
	 * listing) and is skipped. Measured from permalinks and Redirection
	 * rules, not HTTP. Core's 404 slug guess is not counted: it is a
	 * fallback (a prefix match on any public post type that a filter can
	 * turn off), not a mapping; such a route is `core_slug_guess_only`.
	 *
	 * @param array<string,mixed>|null            $catalog   Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products  Woo products (`permalink` is site-relative).
	 * @param array<int,array<string,mixed>>      $routes    Source routes: `source`, `kind`, `label`, `expected`.
	 * @param array<string,string>                $redirects Site-relative redirect source => target.
	 * @return array<string,mixed>
	 */
	public static function url_continuity( ?array $catalog, ?array $products, array $routes, array $redirects ): array {
		$threshold = array( 'unresolved_count_max' => 0 );
		if ( null === $products ) {
			return self::not_measured( $threshold, 'woocommerce_unavailable' );
		}
		$entries = array();
		foreach ( $routes as $route ) {
			$entries[ self::path( (string) $route['source'] ) ] = $route + array( 'origin' => 'routes' );
		}
		$skipped = 0;
		$usable  = null !== $catalog && empty( $catalog['invalid'] );
		if ( $usable ) {
			$by_slug = array();
			$by_name = array();
			foreach ( $products as $index => $product ) {
				$by_slug[ self::slug( (string) ( $product['slug'] ?? '' ) ) ][] = $index;
				$by_name[ self::name( (string) ( $product['name'] ?? '' ) ) ][] = $index;
			}
			foreach ( $catalog['products'] ?? array() as $source ) {
				$route = Static_Site_Importer_Commerce_Catalog::source_route( (string) $source['source_url'], (string) $source['slug'], (string) ( $source['name'] ?? '' ) );
				$path  = self::path( $route );
				if ( '' === $route ) {
					++$skipped;
					continue;
				}
				if ( isset( $entries[ $path ] ) ) {
					continue;
				}
				$index            = self::match( $source, $by_slug, $by_name, array() );
				$entries[ $path ] = array(
					'source'   => $path,
					'kind'     => 'product',
					'label'    => $source['slug'],
					'expected' => null === $index ? null : (string) ( $products[ $index ]['permalink'] ?? '' ),
					'origin'   => 'catalog',
				);
			}
		}
		$resolved   = array(
			'permalink' => 0,
			'redirect'  => 0,
		);
		$unresolved = array();
		foreach ( $entries as $path => $entry ) {
			$expected = null === $entry['expected'] || '' === $entry['expected'] ? null : self::path( (string) $entry['expected'] );
			$redirect = isset( $redirects[ $path ] ) ? self::path( $redirects[ $path ] ) : null;
			if ( null !== $expected && $path === $expected ) {
				++$resolved['permalink'];
			} elseif ( null !== $expected && $redirect === $expected ) {
				++$resolved['redirect'];
			} else {
				$unresolved[] = array(
					'source'   => $path,
					'kind'     => $entry['kind'],
					'expected' => $expected,
					'redirect' => $redirect,
					'reason'   => null === $expected ? 'destination_missing' : ( null !== $redirect ? 'redirect_mismatch' : ( basename( $path ) === basename( $expected ) ? 'core_slug_guess_only' : 'no_redirect' ) ),
				);
			}
		}
		$measured = array(
			'sources'                      => array_values( array_unique( array_column( $entries, 'origin' ) ) ),
			'source_url_count'             => count( $entries ),
			'by_kind'                      => array_count_values( array_column( $entries, 'kind' ) ),
			'permalink_count'              => $resolved['permalink'],
			'redirect_count'               => $resolved['redirect'],
			'unresolved_count'             => count( $unresolved ),
			'unresolved'                   => array_slice( $unresolved, 0, self::LIST_CAP ),
			'skipped_catalog_listing_urls' => $skipped,
		);
		if ( array() === $entries ) {
			return self::not_measured( $threshold, $usable ? 'no_source_commerce_urls' : 'source_catalog_absent_and_no_routes', $measured );
		}
		return array(
			'measured'       => $measured,
			'pass_threshold' => $threshold,
			'status'         => $unresolved ? 'fail' : 'pass',
		);
	}

	/**
	 * The Product JSON-LD WooCommerce outputs for each matched product
	 * (`structured_data`, computed at import through WC_Structured_Data)
	 * against the source catalog's name, price, currency and availability.
	 * A sampled catalog grades the products it holds.
	 *
	 * @param array<string,mixed>|null            $catalog  Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products Woo products with `structured_data`.
	 * @return array<string,mixed>
	 */
	public static function structured_data( ?array $catalog, ?array $products ): array {
		$threshold = array( 'mismatch_count_max' => 0 );
		if ( null === $catalog || ! empty( $catalog['invalid'] ) ) {
			return self::not_measured( $threshold, null === $catalog ? 'source_catalog_absent' : (string) ( $catalog['reason'] ?? 'source_catalog_invalid' ) );
		}
		if ( null === $products || array() === array_filter( $products, static fn( array $product ): bool => array_key_exists( 'structured_data', $product ) ) ) {
			return self::not_measured( $threshold, null === $products ? 'woocommerce_unavailable' : 'woocommerce_structured_data_unavailable' );
		}
		$by_slug = array();
		$by_name = array();
		foreach ( $products as $index => $product ) {
			$by_slug[ self::slug( (string) ( $product['slug'] ?? '' ) ) ][] = $index;
			$by_name[ self::name( (string) ( $product['name'] ?? '' ) ) ][] = $index;
		}
		$claimed    = array();
		$compared   = 0;
		$mismatches = array();
		foreach ( $catalog['products'] ?? array() as $source ) {
			$index = self::match( $source, $by_slug, $by_name, $claimed );
			if ( null === $index ) {
				continue;
			}
			$claimed[ $index ] = true;
			++$compared;
			$label = '' !== $source['slug'] ? $source['slug'] : $source['name'];
			$data  = $products[ $index ]['structured_data'] ?? null;
			if ( ! is_array( $data ) ) {
				$mismatches[] = array(
					'product' => $label,
					'field'   => 'product_markup',
					'source'  => 'Product',
					'woo'     => null,
				);
				continue;
			}
			$fields = array(
				'name'         => array( self::name( $source['name'] ), self::name( (string) ( $data['name'] ?? '' ) ), $source['name'], $data['name'] ?? null ),
				'price'        => array( $source['price'], $data['price'] ?? null ),
				'currency'     => array( '' === $source['currency'] ? null : $source['currency'], '' === $source['currency'] ? null : ( $data['currency'] ?? null ) ),
				'availability' => array( ( $source['available'] ?? true ) ? 'InStock' : 'OutOfStock', in_array( $data['availability'] ?? '', array( 'InStock', 'BackOrder' ), true ) ? 'InStock' : ( $data['availability'] ?? null ) ),
			);
			foreach ( $fields as $field => $pair ) {
				if ( null !== $pair[0] && $pair[0] !== $pair[1] ) {
					$mismatches[] = array(
						'product' => $label,
						'field'   => $field,
						'source'  => $pair[2] ?? $pair[0],
						'woo'     => array_key_exists( 3, $pair ) ? $pair[3] : $pair[1],
					);
				}
			}
		}
		$measured = array(
			'catalog_complete' => ! empty( $catalog['complete'] ),
			'compared_count'   => $compared,
			'mismatch_count'   => count( $mismatches ),
			'by_field'         => array_count_values( array_column( $mismatches, 'field' ) ),
			'mismatches'       => array_slice( $mismatches, 0, self::LIST_CAP ),
		);
		if ( 0 === $compared ) {
			return self::not_measured( $threshold, 'no_matched_products', $measured );
		}
		return array(
			'measured'       => $measured,
			'pass_threshold' => $threshold,
			'status'         => $mismatches ? 'fail' : 'pass',
		);
	}

	/**
	 * Product names, prices and descriptions written as literal text in the
	 * generated templates, parts and pages instead of coming from product
	 * data. Searches the text of blocks outside bound blocks (see
	 * bound_commerce_ui) for each catalog product (Woo products when the
	 * catalog is absent): its normalized name as whole words and a price
	 * figure beside a currency marker equal to its price, each only in a
	 * product-shaped text (see product_text()), and the first 80 characters
	 * of a catalog description of at least 24. A name or price mentioned in
	 * prose is editorial text, not a stale copy of product data, and so is
	 * the name of an offer the store does not sell (see unsold_offer()).
	 *
	 * @param array<string,mixed>|null            $scan     Document scan, or null when unparsed.
	 * @param array<string,mixed>|null            $catalog  Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products Woo products.
	 * @return array<string,mixed>
	 */
	public static function content_ownership( ?array $scan, ?array $catalog, ?array $products ): array {
		$threshold = array( 'hardcoded_count_max' => 0 );
		if ( null === $scan ) {
			return self::not_measured( $threshold, 'block_documents_unavailable' );
		}
		$usable    = null !== $catalog && empty( $catalog['invalid'] );
		$reference = $usable ? ( $catalog['products'] ?? array() ) : ( $products ?? array() );
		if ( array() === $reference ) {
			return self::not_measured( $threshold, $usable || null !== $products ? 'no_reference_products' : 'source_catalog_absent' );
		}
		$names  = self::reference_names( $catalog, $products );
		$prices = self::known_prices( $catalog, $products );
		$texts  = array();
		foreach ( $scan['texts'] as $text ) {
			$texts[] = array(
				'scanned' => $text,
				'at'      => self::locate( $text ),
				'words'   => ' ' . self::name( $text['text'] ) . ' ',
				'figures' => self::figures( $text['text'] ),
			);
		}
		$hardcoded = array();
		foreach ( $reference as $product ) {
			$label       = (string) ( '' !== (string) ( $product['slug'] ?? '' ) ? $product['slug'] : ( $product['name'] ?? '' ) );
			$name        = self::name( (string) ( $product['name'] ?? '' ) );
			$price       = Static_Site_Importer_Commerce_Catalog::decimal( $product['price'] ?? null );
			$description = self::name( self::text( (string) ( $product['description'] ?? '' ) ) );
			$description = strlen( $description ) >= 24 ? substr( $description, 0, 80 ) : '';
			foreach ( $texts as $text ) {
				$found = array(
					'name'        => strlen( $name ) >= 4 && str_contains( $text['words'], ' ' . $name . ' ' ) && self::product_text( $text['scanned'], true, $name ) && ! self::labels_other_destination( $text['scanned'], $product ) && ! self::titles_own_page( $text['scanned'], $product, $name ) && ! self::unsold_offer( $text['scanned'], $text['scanned']['offer'] ?? array(), $prices, $scan ),
					'price'       => null !== $price && in_array( $price, $text['figures'], true ) && self::priced_product_text( $text['scanned'], $names ),
					'description' => '' !== $description && str_contains( $text['words'], $description ),
				);
				foreach ( array_keys( array_filter( $found ) ) as $field ) {
					$hardcoded[] = array(
						'product' => $label,
						'field'   => $field,
					) + $text['at'];
				}
			}
		}
		$by_field = array_count_values( array_column( $hardcoded, 'field' ) );
		ksort( $by_field );
		return array(
			'measured'       => array(
				'reference'         => $usable ? 'source_catalog' : 'woo_products',
				'products_checked'  => count( $reference ),
				'documents_scanned' => $scan['documents'],
				'hardcoded_count'   => count( $hardcoded ),
				'by_field'          => $by_field,
				'hardcoded'         => array_slice( $hardcoded, 0, self::LIST_CAP ),
			),
			'pass_threshold' => $threshold,
			'status'         => $hardcoded ? 'fail' : 'pass',
		);
	}

	/**
	 * The store setup an owner completes after import, from the storefront
	 * receipt. Advisory: it reflects store configuration, not import quality.
	 *
	 * @param array<string,mixed> $storefront `commerce.storefront` receipt.
	 * @return array<string,mixed>
	 */
	public static function operator_readiness( array $storefront ): array {
		$threshold = array( 'missing_operator_configuration_count_max' => 0 );
		if ( empty( $storefront ) ) {
			return self::not_measured( $threshold, 'storefront_receipt_absent' );
		}
		$missing = array_values( array_map( 'strval', is_array( $storefront['missing_operator_configuration'] ?? null ) ? $storefront['missing_operator_configuration'] : array() ) );
		return array(
			'measured'       => array(
				'checkout_available'                   => ! empty( $storefront['checkout_available'] ),
				'payment_ready'                        => ! empty( $storefront['payment_ready'] ),
				'shipping_method'                      => ! empty( $storefront['shipping']['has_enabled_method'] ),
				'missing_operator_configuration_count' => count( $missing ),
				'missing_operator_configuration'       => $missing,
			),
			'pass_threshold' => $threshold,
			'advisory'       => true,
			'status'         => $missing ? 'fail' : 'pass',
		);
	}

	/**
	 * Compact status for the import summary, parallel to the block theme
	 * scorecard's: `fail` when a non-advisory import check fails, `pass`
	 * when every non-advisory import check passes, `not_measured` otherwise.
	 * Advisory failures (`operator_readiness`) are listed apart and never
	 * decide the status. A check whose definition says it is measured
	 * outside the import (`measured_by`, e.g. `browser` for
	 * `purchase_flow`) cannot have a result yet: it is listed in `deferred`
	 * and never decides the status either.
	 *
	 * @param array<string,mixed> $summary   Summary so far (empty).
	 * @param array<string,mixed> $scorecard `commerce_scorecard` section.
	 * @return array<string,mixed>
	 */
	public static function summary( array $summary, array $scorecard ): array {
		$checks = is_array( $scorecard['checks'] ?? null ) ? $scorecard['checks'] : array();
		if ( array() === $checks ) {
			return $summary;
		}
		$failing      = array();
		$advisory     = array();
		$not_measured = array();
		$deferred     = array();
		$passing      = 0;
		$gated        = 0;
		foreach ( $checks as $name => $check ) {
			$check = is_array( $check ) ? $check : array();
			if ( self::measured_outside_import( $check ) ) {
				$deferred[] = (string) $name;
				continue;
			}
			$status = (string) ( $check['status'] ?? '' );
			$gated += empty( $check['advisory'] ) ? 1 : 0;
			if ( 'fail' === $status ) {
				if ( empty( $check['advisory'] ) ) {
					$failing[] = (string) $name;
				} else {
					$advisory[] = (string) $name;
				}
			} elseif ( 'pass' === $status ) {
				$passing += empty( $check['advisory'] ) ? 1 : 0;
			} else {
				$not_measured[] = (string) $name;
			}
		}
		return array(
			'gating'           => false,
			'status'           => $failing ? 'fail' : ( $gated > 0 && $passing === $gated ? 'pass' : 'not_measured' ),
			'check_count'      => count( $checks ),
			'failing_checks'   => $failing,
			'advisory_failing' => $advisory,
			'not_measured'     => $not_measured,
			'deferred'         => $deferred,
		);
	}

	/**
	 * Whether a check's definition says something other than the import
	 * measures it (`measured_by` other than `import`).
	 *
	 * @param array<string,mixed> $check Scorecard check.
	 */
	private static function measured_outside_import( array $check ): bool {
		$by = (string) ( $check['measured_by'] ?? 'import' );
		return '' !== $by && 'import' !== $by;
	}

	/**
	 * Signals-only report-card rows for the owner handoff.
	 *
	 * @param string              $rows      Rows so far.
	 * @param array<string,mixed> $scorecard `commerce_scorecard` section.
	 */
	public static function report_card_rows( string $rows, array $scorecard ): string {
		if ( empty( $scorecard['checks'] ) || ! is_array( $scorecard['checks'] ) ) {
			return $rows;
		}
		$rows .= "\n\n## Commerce scorecard (signals only)\n\n| Check | Status | Measured | Pass threshold |\n| --- | --- | --- | --- |\n";
		foreach ( $scorecard['checks'] as $name => $check ) {
			$status = (string) ( $check['status'] ?? '' ) . ( isset( $check['reason'] ) ? ' (' . $check['reason'] . ')' : '' ) . ( empty( $check['advisory'] ) ? '' : ', advisory' );
         // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Match the theme scorecard's report-card encoding.
			$rows .= '| ' . $name . ' | ' . $status . ' | ' . str_replace( '|', '\\|', (string) json_encode( $check['measured'] ?? array() ) ) . ' | ' . str_replace( '|', '\\|', (string) json_encode( $check['pass_threshold'] ?? array() ) ) . " |\n";
		}
		return $rows;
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
				'severity'         => empty( $check['advisory'] ) ? 'warning' : 'info',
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
	 * A not-measured check.
	 *
	 * @param array<string,mixed> $threshold Pass threshold.
	 * @param string              $reason    Why it was not measured.
	 * @param array<string,mixed> $measured  What was measured anyway.
	 * @return array<string,mixed>
	 */
	private static function not_measured( array $threshold, string $reason, array $measured = array() ): array {
		return array(
			'measured'       => $measured,
			'pass_threshold' => $threshold,
			'status'         => 'not_measured',
			'reason'         => $reason,
		);
	}

	/**
	 * Walk parsed documents once: count bound commerce blocks, and collect
	 * the own text of every unbound block and every unbound add-to-cart
	 * button.
	 *
	 * @param array<array-key,array<array-key,mixed>> $documents Path => parsed blocks.
	 * @return array<string,mixed>
	 */
	private static function scan( array $documents ): array {
		$scan = array(
			'documents' => count( $documents ),
			'bound'     => array(),
			'texts'     => array(),
			'buttons'   => array(),
			'commerce'  => array(),
		);
		foreach ( $documents as $path => $blocks ) {
			self::walk( $blocks, (string) $path, false, false, $scan );
		}
		ksort( $scan['bound'] );
		return $scan;
	}

	/**
	 * One level of the document walk. Returns the indexes of the texts it
	 * scanned and whether it renders an image, so an enclosing container
	 * can tell it is a product card.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Parsed blocks.
	 * @param string                         $path    Document path.
	 * @param bool                           $bound   Inside a bound block.
	 * @param bool                           $product Inside a Woo product collection or template.
	 * @param array<string,mixed>            $scan    Scan so far.
	 * @return array{texts:array<int,int>,image:bool}
	 */
	private static function walk( array $blocks, string $path, bool $bound, bool $product, array &$scan ): array {
		$level = array(
			'texts' => array(),
			'image' => false,
		);
		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$kind = str_starts_with( $name, 'woocommerce/' ) ? $name : null;
			foreach ( self::BOUND_METADATA as $key => $label ) {
				if ( null === $kind && isset( $block['attrs']['metadata'][ $key ] ) ) {
					$kind = 'ssi:' . $label . ( 'item_slot' === $label ? ':' . (string) ( $block['attrs']['metadata'][ $key ]['role'] ?? '' ) : '' );
				}
			}
			if ( null !== $kind ) {
				$scan['bound'][ $kind ]    = ( $scan['bound'][ $kind ] ?? 0 ) + 1;
				$scan['commerce'][ $path ] = true;
			}
			$listing = null !== $kind && ( str_starts_with( $kind, 'woocommerce/product-collection' ) || 'woocommerce/product-template' === $kind );
			$inside  = $bound || ( null !== $kind && ! $listing );
			$own     = array();
			if ( ! $inside ) {
				$text = self::text( (string) ( $block['innerHTML'] ?? '' ) );
				if ( '' !== $text ) {
					$own[]           = count( $scan['texts'] );
					$scan['texts'][] = array(
						'document' => $path,
						'block'    => $name,
						'text'     => $text,
						'context'  => $product ? 'product_template' : null,
						'links'    => self::link_targets( (string) ( $block['innerHTML'] ?? '' ) ),
					);
				}
				$class = (string) ( $block['attrs']['className'] ?? '' );
				if ( 'core/button' === $name && ( ( '' !== $text && strlen( $text ) <= 40 && 1 === preg_match( self::ADD_TO_CART, $text ) ) || 1 === preg_match( '/\badd[-_]to[-_]cart\b/i', $class ) ) ) {
					$scan['buttons'][] = array(
						'document' => $path,
						'block'    => $name,
						'text'     => $text,
					);
				}
			}
			$inner   = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$child   = self::walk( $inner, $path, $inside, $product || $listing, $scan );
			$subtree = array_merge( $own, $child['texts'] );
			$image   = $child['image'] || in_array( $name, self::IMAGE_BLOCKS, true );
			if ( ! $inside && ! $product && array() !== $inner && $image && count( $subtree ) <= self::CARD_TEXTS_MAX ) {
				$priced = array_filter( $subtree, static fn( int $index ): bool => self::product_text( $scan['texts'][ $index ], array() !== self::figures( $scan['texts'][ $index ]['text'] ), '', false ) );
				foreach ( array() !== $priced ? $subtree : array() as $index ) {
					$scan['texts'][ $index ]['context'] ??= 'card';
				}
			}
			$priced = array() === $inner ? array() : array_filter( array_map( static fn( int $index ): array => self::figures( $scan['texts'][ $index ]['text'] ), $subtree ) );
			foreach ( array() !== $priced ? $subtree : array() as $index ) {
				// The nearest container with a price; with several, no one price is the text's.
				$scan['texts'][ $index ]['offer'] ??= 1 === count( $priced ) ? array_merge( ...$priced ) : array();
			}
			$level['texts'] = array_merge( $level['texts'], $subtree );
			$level['image'] = $level['image'] || $image;
		}
		return $level;
	}

	/**
	 * Whether a scanned text is a product price: a price figure in a
	 * product-shaped text, alone or beside one of the product names.
	 *
	 * @param array<string,mixed> $text  Scanned text.
	 * @param array<int,string>   $names Normalized reference product names.
	 */
	private static function priced_product_text( array $text, array $names ): bool {
		if ( array() === self::figures( (string) $text['text'] ) ) {
			return false;
		}
		return self::names_product( $text, $names ) || self::product_text( $text, true, '' );
	}

	/**
	 * Whether a scanned text is shaped as one of the products' names.
	 *
	 * @param array<string,mixed> $text  Scanned text.
	 * @param array<int,string>   $names Normalized reference product names.
	 */
	private static function names_product( array $text, array $names ): bool {
		$words = ' ' . self::name( (string) $text['text'] ) . ' ';
		foreach ( $names as $name ) {
			if ( str_contains( $words, ' ' . $name . ' ' ) && self::product_text( $text, true, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a text belongs to an offer the store does not sell, such as a
	 * workshop described on a services page: the owner edits it on the page,
	 * so it is not a copy of product data, even when it shares a product's
	 * name. The offer's price must be one neither the catalog nor the store
	 * knows, on a page (not a template or part) without any bound commerce
	 * block, outside a product card. Anything less certain stays reported.
	 *
	 * @param array<string,mixed> $text    Scanned text.
	 * @param array<int,string>   $figures Price figures of the offer.
	 * @param array<int,string>   $prices  Prices the catalog and the store know.
	 * @param array<string,mixed> $scan    Document scan.
	 */
	private static function unsold_offer( array $text, array $figures, array $prices, array $scan ): bool {
		return array() !== $figures
			&& array() !== $prices
			&& array() === array_intersect( $figures, $prices )
			&& null === ( $text['context'] ?? null )
			&& str_starts_with( (string) $text['document'], 'pages/' )
			&& ! isset( $scan['commerce'][ $text['document'] ] );
	}

	/**
	 * Every price the usable catalog (variants included) and the store hold,
	 * as two-place decimals.
	 *
	 * @param array<string,mixed>|null            $catalog  Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products Woo products.
	 * @return array<int,string>
	 */
	private static function known_prices( ?array $catalog, ?array $products ): array {
		$rows   = array_merge( null !== $catalog && empty( $catalog['invalid'] ) ? ( $catalog['products'] ?? array() ) : array(), $products ?? array() );
		$prices = array();
		foreach ( $rows as $row ) {
			foreach ( array_merge( array( $row ), is_array( $row['variants'] ?? null ) ? $row['variants'] : array() ) as $priced ) {
				foreach ( array( 'price', 'regular_price', 'sale_price' ) as $field ) {
					$prices[] = Static_Site_Importer_Commerce_Catalog::decimal( $priced[ $field ] ?? null );
				}
			}
		}
		return array_values( array_unique( array_filter( $prices, 'is_string' ) ) );
	}

	/**
	 * Normalized names (four characters or more) of the reference products:
	 * the usable catalog's, else the Woo products'.
	 *
	 * @param array<string,mixed>|null            $catalog  Normalized source catalog.
	 * @param array<int,array<string,mixed>>|null $products Woo products.
	 * @return array<int,string>
	 */
	private static function reference_names( ?array $catalog, ?array $products ): array {
		$reference = null !== $catalog && empty( $catalog['invalid'] ) ? ( $catalog['products'] ?? array() ) : ( $products ?? array() );
		$names     = array_map( static fn( $product ): string => is_array( $product ) ? self::name( (string) ( $product['name'] ?? '' ) ) : '', is_array( $reference ) ? $reference : array() );
		return array_values( array_unique( array_filter( $names, static fn( string $name ): bool => strlen( $name ) >= 4 ) ) );
	}

	/**
	 * Whether a scanned text stands in for a product field rather than
	 * mentioning one in prose. It does when it carries the match (`$found`)
	 * and either sits in a product context (a Woo product template, or a
	 * product card: see walk()) with at most PRODUCT_TEXT_WORDS words, or
	 * is essentially the field alone: once its price figures, the product
	 * name `$name` (normalized; empty for a price) and price labels are
	 * removed, at most PRODUCT_TEXT_RESIDUE words remain. "€ 15,00",
	 * "Sale price $12.00" and "Collar Luna: € 22,50" are product fields;
	 * "closed a $1M seed round" and "Announcing Collar Luna - Available
	 * Jan 2027" are prose.
	 *
	 * @param array<string,mixed> $text    Scanned text.
	 * @param bool                $found   The text holds the field looked for.
	 * @param string              $name    Normalized product name matched, or empty.
	 * @param bool                $context Count a product context (false while detecting cards).
	 */
	private static function product_text( array $text, bool $found, string $name, bool $context = true ): bool {
		if ( ! $found ) {
			return false;
		}
		$words = self::name( (string) preg_replace( '/' . self::CURRENCY . '[\s\x{00A0}]?' . self::FIGURE . '|' . self::FIGURE . '[\s\x{00A0}]?' . self::CURRENCY . '/u', ' ', (string) $text['text'] ) );
		if ( $context && null !== ( $text['context'] ?? null ) && count( explode( ' ', self::name( (string) $text['text'] ) ) ) <= self::PRODUCT_TEXT_WORDS ) {
			return true;
		}
		$words   = '' === $name ? $words : str_replace( ' ' . $name . ' ', ' ', ' ' . $words . ' ' );
		$residue = array_diff( array_filter( explode( ' ', $words ), static fn( string $word ): bool => '' !== $word ), self::PRICE_LABELS );
		return count( $residue ) <= self::PRODUCT_TEXT_RESIDUE;
	}

	/**
	 * Whether a scanned text is wholly the label of links that lead
	 * somewhere other than the product: a collection, a term archive or a
	 * page. The text names its destination, so it is navigation, not a copy
	 * of product data; renaming the product must not rename it. A link
	 * counts as the product's when its last path segment is the product slug
	 * or its path is the product's source URL or permalink. A link without a
	 * destination path (`#`, `/`, `javascript:`) proves nothing.
	 *
	 * @param array<string,mixed> $text    Scanned text.
	 * @param array<string,mixed> $product Reference product.
	 */
	private static function labels_other_destination( array $text, array $product ): bool {
		$links = is_array( $text['links'] ?? null ) ? $text['links'] : array();
		if ( array() === $links ) {
			return false;
		}
		$slug  = self::slug( (string) ( $product['slug'] ?? '' ) );
		$paths = array();
		foreach ( array( 'source_url', 'permalink' ) as $field ) {
			$url = (string) ( $product[ $field ] ?? '' );
			if ( '' !== $url ) {
				$paths[] = self::path( self::site_path( $url ) );
			}
		}
		foreach ( $links as $href ) {
			$path = self::site_path( (string) $href );
			if ( '' === trim( $path, '/' ) || 1 === preg_match( '~^\s*javascript:~i', (string) $href ) ) {
				return false;
			}
			if ( ( '' !== $slug && self::slug( basename( $path ) ) === $slug ) || in_array( self::path( $path ), $paths, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a scanned heading is the title of the page it stands on: the
	 * page's own address carries the name, and the product lives at another
	 * address. Renaming the product must not rename that page. The product's
	 * own captured page and a heading in a product context stay reported.
	 *
	 * @param array<string,mixed> $text    Scanned text.
	 * @param array<string,mixed> $product Reference product.
	 * @param string              $name    Normalized product name.
	 */
	private static function titles_own_page( array $text, array $product, string $name ): bool {
		$source = self::path( self::site_path( (string) ( $product['source_url'] ?? '' ) ) );
		if ( '/' === $source || 'core/heading' !== $text['block'] || null !== ( $text['context'] ?? null ) || ! str_starts_with( (string) $text['document'], 'pages/' ) || self::name( (string) $text['text'] ) !== $name ) {
			return false;
		}
		$page = (string) preg_replace( '~\.html?$~', '', self::path( substr( (string) $text['document'], strlen( 'pages' ) ) ) );
		return self::name( basename( $page ) ) === $name && ! str_ends_with( $page, $source );
	}

	/**
	 * The link destinations of a block whose visible text is entirely link
	 * text; empty when any text sits outside a link.
	 *
	 * @param string $html Block inner HTML.
	 * @return array<int,string>
	 */
	private static function link_targets( string $html ): array {
		if ( ! preg_match_all( '~<a\b([^>]*)>(.*?)</a\s*>~is', $html, $links, PREG_SET_ORDER ) || '' !== self::text( (string) preg_replace( '~<a\b[^>]*>.*?</a\s*>~is', ' ', $html ) ) ) {
			return array();
		}
		$targets = array();
		foreach ( $links as $link ) {
			if ( '' !== self::text( $link[2] ) ) {
				$targets[] = 1 === preg_match( '~\bhref\s*=\s*(["\'])(.*?)\1~is', $link[1], $href ) ? html_entity_decode( $href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
			}
		}
		return $targets;
	}

	/**
	 * Where a found block is, with its text shortened.
	 *
	 * @param array<string,string> $found Scanned block.
	 * @return array<string,string>
	 */
	private static function locate( array $found ): array {
		return array(
			'document' => $found['document'],
			'block'    => $found['block'],
			'text'     => function_exists( 'mb_substr' ) ? mb_substr( $found['text'], 0, 80 ) : substr( $found['text'], 0, 80 ),
		);
	}

	/** A block's own visible text, tags removed and whitespace collapsed. */
	private static function text( string $html ): string {
		$html = (string) preg_replace( '~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html );
     // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Script and style bodies are removed above.
		$text = html_entity_decode( strip_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	/**
	 * The price figures written beside a currency marker in a text, as
	 * two-place decimals.
	 *
	 * @param string $text Visible text.
	 * @return array<int,string>
	 */
	private static function figures( string $text ): array {
		$figures = array();
		$pattern = '/' . self::CURRENCY . '[\s\x{00A0}]?' . self::FIGURE . '|' . self::FIGURE . '[\s\x{00A0}]?' . self::CURRENCY . '/u';
		if ( preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$figure = '' !== ( $match[1] ?? '' ) ? $match[1] : ( $match[2] ?? '' );
				$digits = (string) preg_replace( '/[\s\x{00A0}]/u', '', $figure );
				$amount = preg_match( '/^(.*)[.,](\d{1,2})$/', $digits, $parts ) ? str_replace( array( '.', ',' ), '', $parts[1] ) . '.' . $parts[2] : str_replace( array( '.', ',' ), '', $digits );
				$value  = Static_Site_Importer_Commerce_Catalog::decimal( $amount );
				if ( null !== $value ) {
					$figures[] = $value;
				}
			}
		}
		return $figures;
	}

	/** A site-relative path compared without trailing slash or `index.html`. */
	private static function path( string $path ): string {
		$path = (string) preg_replace( '~(^|/)index\.html?$~', '/', rawurldecode( $path ) );
		return '/' . strtolower( trim( $path, '/' ) );
	}

	/** A URL's path relative to the site home. */
	private static function site_path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		return '' !== $home && str_starts_with( $path, $home . '/' ) ? substr( $path, strlen( $home ) ) : $path;
	}

	/**
	 * The generated block documents: the theme's templates and parts, and
	 * each materialized page's stored content.
	 *
	 * @param array<string,mixed> $receipt Materialization receipt.
	 * @return array<string,string>|null Path => block markup, or null when none were materialized.
	 */
	private static function documents( array $receipt ): ?array {
		$documents = array();
		$dir       = (string) ( $receipt['theme']['dir'] ?? '' );
		foreach ( array( 'templates', 'parts' ) as $kind ) {
			$files = '' !== $dir && is_dir( $dir . '/' . $kind ) ? glob( $dir . '/' . $kind . '/*.html' ) : array();
			foreach ( is_array( $files ) ? $files : array() as $file ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local theme files, not remote URLs.
				$documents[ $kind . '/' . basename( $file ) ] = (string) file_get_contents( $file );
			}
		}
		foreach ( is_array( $receipt['wordpress'] ?? null ) ? $receipt['wordpress'] : array() as $row ) {
			$source = (string) ( $row['source_path'] ?? '' );
			$post   = (int) ( $row['id'] ?? 0 ) > 0 && function_exists( 'get_post' ) ? get_post( (int) $row['id'] ) : null;
			if ( $post instanceof WP_Post ) {
				$documents[ 'pages/' . ( '' !== $source ? $source : (string) $row['id'] ) ] = (string) $post->post_content;
			}
		}
		return array() === $documents ? null : $documents;
	}

	/**
	 * Product regions SSI declared for the store but did not bind: product
	 * grid and listing rows not mapped, and Woo runtime bindings not
	 * completed.
	 *
	 * @param array<string,mixed> $receipt  Materialization receipt.
	 * @param array<string,mixed> $entities Materialized entity reports.
	 * @return array<int,array<string,string>>
	 */
	private static function unbound_regions( array $receipt, array $entities ): array {
		$regions = array();
		foreach ( $entities as $report ) {
			foreach ( array( 'product_grids', 'product_listings' ) as $collection ) {
				foreach ( is_array( $report[ $collection ] ?? null ) ? $report[ $collection ] : array() as $row ) {
					if ( is_array( $row ) && ! in_array( $row['status'] ?? '', array( 'mapped', 'completed', 'created', 'updated' ), true ) ) {
						$regions[] = array(
							'document' => (string) ( $row['source_path'] ?? '' ),
							'block'    => $collection,
							'text'     => (string) ( $row['status'] ?? '' ) . ( isset( $row['reason'] ) ? ': ' . (string) $row['reason'] : '' ),
						);
					}
				}
			}
		}
		foreach ( $receipt['completed']['runtime_declarations']['entity_bindings'] ?? array() as $binding ) {
			if ( is_array( $binding ) && 'woocommerce' === ( $binding['provider'] ?? '' ) && 'completed' !== ( $binding['status'] ?? '' ) ) {
				$regions[] = array(
					'document' => (string) ( $binding['source_path'] ?? '' ),
					'block'    => (string) ( $binding['role'] ?? 'binding' ),
					'text'     => (string) ( $binding['status'] ?? '' ),
				);
			}
		}
		return $regions;
	}

	/**
	 * Source routes SSI knows for the store: each seeded product's source
	 * route and each declared category or brand listing, with the
	 * site-relative destination each should reach.
	 *
	 * @param array<string,mixed> $entities Materialized entity reports.
	 * @param array<string,mixed> $args     Import args.
	 * @return array<int,array<string,mixed>>
	 */
	private static function source_routes( array $entities, array $args ): array {
		$routes = array();
		foreach ( $entities as $report ) {
			foreach ( is_array( $report['products'] ?? null ) ? $report['products'] : array() as $product ) {
				$id = (int) ( $product['id'] ?? 0 );
				if ( $id > 0 && is_string( $product['source_route'] ?? null ) && '' !== $product['source_route'] ) {
					$link     = function_exists( 'get_permalink' ) ? get_permalink( $id ) : false;
					$routes[] = array(
						'source'   => $product['source_route'],
						'kind'     => 'product',
						'label'    => (string) ( $product['slug'] ?? $id ),
						'expected' => is_string( $link ) && '' !== $link ? self::site_path( $link ) : null,
					);
				}
			}
		}
		foreach ( Static_Site_Importer_Woo_Routes::listing_routes( array(), $args ) as $source => $target ) {
			$routes[] = array(
				'source'   => (string) $source,
				'kind'     => 'collection',
				'label'    => (string) $source,
				'expected' => self::site_path( (string) $target ),
			);
		}
		return $routes;
	}

	/**
	 * Redirection rules SSI owns, site-relative source => target. Paged
	 * family patterns are not source URLs and are left out.
	 *
	 * @return array<string,string>
	 */
	private static function redirects(): array {
		$owned     = function_exists( 'get_option' ) ? get_option( 'static_site_importer_redirect_ownership', array() ) : array();
		$redirects = array();
		foreach ( is_array( $owned ) ? $owned : array() as $scope ) {
			foreach ( is_array( $scope['rules'] ?? null ) ? $scope['rules'] : array() as $from => $rule ) {
				$data   = $rule['config']['action_data'] ?? '';
				$target = is_array( $data ) ? (string) ( $data['url'] ?? '' ) : (string) $data;
				if ( ! str_starts_with( (string) $from, '^' ) && '' !== $target && empty( $rule['config']['regex'] ) ) {
					$redirects[ self::path( self::site_path( (string) $from ) ) ] = self::site_path( $target );
				}
			}
		}
		return $redirects;
	}

	/**
	 * The Product JSON-LD fields WooCommerce outputs for a product, computed
	 * the way its single-product page does, or null when it outputs none.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string,mixed>|null
	 */
	private static function structured_product( WC_Product $product ): ?array {
		// The constructor hooks frontend output; generate the markup without it.
		$generator = ( new ReflectionClass( 'WC_Structured_Data' ) )->newInstanceWithoutConstructor();
		$generator->generate_product_data( $product );
		foreach ( array_reverse( (array) $generator->get_data() ) as $markup ) {
			if ( ! is_array( $markup ) || 'Product' !== ( $markup['@type'] ?? '' ) ) {
				continue;
			}
			$offer = is_array( $markup['offers'][0] ?? null ) ? $markup['offers'][0] : array();
			$spec  = is_array( $offer['priceSpecification'][0] ?? null ) ? $offer['priceSpecification'][0] : array();
			return array(
				'name'         => html_entity_decode( (string) ( $markup['name'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'price'        => Static_Site_Importer_Commerce_Catalog::decimal( $offer['price'] ?? $offer['lowPrice'] ?? $spec['price'] ?? null ),
				'currency'     => (string) ( $offer['priceCurrency'] ?? $spec['priceCurrency'] ?? '' ),
				'availability' => '' !== (string) ( $offer['availability'] ?? '' ) ? basename( (string) $offer['availability'] ) : null,
			);
		}
		return null;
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
			$row        = array(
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
			if ( function_exists( 'get_permalink' ) ) {
				$link             = get_permalink( $id );
				$row['permalink'] = is_string( $link ) ? self::site_path( $link ) : '';
			}
			if ( class_exists( 'WC_Structured_Data' ) ) {
				$row['structured_data'] = self::structured_product( $product );
			}
			$products[] = $row;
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
