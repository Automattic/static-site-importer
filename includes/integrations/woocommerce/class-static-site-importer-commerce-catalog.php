<?php
/**
 * Source commerce catalog intake.
 *
 * The capture producer writes `commerce-catalog.json` beside its capture
 * receipt (schema `<producer>/commerce-catalog/v1`): one normalized record
 * per product the source sells. It is the source's product evidence: unless
 * another producer already declared a product catalog, its products become
 * the same `generic/products/v1` runtime declaration `content-index.json`
 * products use, so the one product seeding path carries the source's
 * currency, categories, prices, SKUs, descriptions, stock and images. The
 * commerce scorecard then measures the import against it.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Reads the source catalog report from an admitted website artifact. */
final class Static_Site_Importer_Commerce_Catalog {
	/** Any producer's v1 catalog; SSI owns the shape, not the producer name. */
	public const SCHEMA_PATTERN = '~^[a-z0-9][a-z0-9._-]*/commerce-catalog/v1$~';
	public const FILE           = 'commerce-catalog.json';

	/** Products kept from a catalog; enough to grade a store, bounded for run state. */
	private const MAX_PRODUCTS = 2000;

	/** Largest catalog report read, in bytes. */
	private const MAX_BYTES = 16 * 1024 * 1024;

	/** Image URLs kept per product. */
	private const MAX_IMAGES = 20;

	/**
	 * Take the catalog report out of the artifact's files.
	 *
	 * The report is evidence, not a site file, so it never reaches the
	 * compiler as a file. A report that is unreadable or carries another
	 * schema yields an `invalid` catalog the scorecard reports as not
	 * measured; a valid one declares its products (see declare_products()).
	 *
	 * @param array<string,mixed> $intake Artifact, catalog so far and the capture's
	 *                                    `image_asset_records` (artifact path => record).
	 * @param object|null         $reader Payload reader for reference-backed files.
	 * @return array{artifact:array<string,mixed>,catalog:array<string,mixed>|null,findings:array<int,array<string,mixed>>}
	 */
	public static function intake( array $intake, ?object $reader = null ): array {
		$artifact = is_array( $intake['artifact'] ?? null ) ? $intake['artifact'] : array();
		$catalog  = is_array( $intake['catalog'] ?? null ) ? $intake['catalog'] : null;
		$kept     = array();
		foreach ( is_array( $artifact['files'] ?? null ) ? $artifact['files'] : array() as $file ) {
			$path = is_array( $file ) && is_scalar( $file['path'] ?? null ) ? ltrim( (string) $file['path'], '/' ) : '';
			if ( self::FILE !== $path || null !== $catalog ) {
				$kept[] = $file;
				continue;
			}
			$bytes   = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
			$catalog = is_string( $bytes ) && strlen( $bytes ) <= self::MAX_BYTES
				? self::normalize( json_decode( $bytes, true ) )
				: array(
					'invalid' => true,
					'reason'  => 'source_catalog_unreadable',
				);
		}
		$artifact['files'] = $kept;
		$findings          = array();
		if ( is_array( $catalog ) && empty( $catalog['invalid'] ) && ! isset( $catalog['declaration'] ) ) {
			$declared = self::declare_products( $artifact, $catalog, is_array( $intake['image_asset_records'] ?? null ) ? $intake['image_asset_records'] : array() );
			$artifact = $declared['artifact'];
			$catalog  = $declared['catalog'];
			$findings = $declared['findings'];
		}
		return array(
			'artifact' => $artifact,
			'catalog'  => $catalog,
			'findings' => $findings,
		);
	}

	/**
	 * Declare the catalog's products as the artifact's product catalog.
	 *
	 * The rows go through the products-manifest validator and join the
	 * artifact as a `generic/products/v1` runtime declaration, where Blocks
	 * Engine merges them with the product cards it detected (catalog commerce
	 * fields win) and the shop provider seeds them. A catalog another producer
	 * already declared (a platform's `content-index.json`) stays authoritative.
	 * Invalid rows degrade to findings. The outcome is recorded on the catalog
	 * as `declaration`.
	 *
	 * @param array<string,mixed>                $artifact Admitted artifact.
	 * @param array<string,mixed>                $catalog  Normalized catalog.
	 * @param array<string,array<string,mixed>> $records  Image asset records keyed by artifact path.
	 * @return array{artifact:array<string,mixed>,catalog:array<string,mixed>,findings:array<int,array<string,mixed>>}
	 */
	public static function declare_products( array $artifact, array $catalog, array $records = array() ): array {
		$findings = array();
		foreach ( is_array( $artifact['metadata']['runtime_declarations'] ?? null ) ? $artifact['metadata']['runtime_declarations'] : array() as $declaration ) {
			if ( is_array( $declaration ) && 'entity_collection' === ( $declaration['kind'] ?? null ) && 'products' === ( $declaration['type'] ?? null ) ) {
				$catalog['declaration'] = array(
					'status' => 'skipped',
					'reason' => 'product_catalog_already_declared',
				);
				return array(
					'artifact' => $artifact,
					'catalog'  => $catalog,
					'findings' => $findings,
				);
			}
		}
		$rows = self::product_rows( $catalog['products'] ?? array(), self::image_paths( $records, (string) ( $artifact['entrypoint'] ?? '' ) ) );
		if ( ! class_exists( 'Static_Site_Importer_Product_Manifest_Validator' ) ) {
			require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-product-manifest-validator.php';
		}
		$validation = Static_Site_Importer_Product_Manifest_Validator::validate(
			array(
				'schema_version' => 1,
				'products'       => $rows,
			)
		);
		foreach ( $validation['errors'] as $error ) {
			$findings[] = array(
				'code'        => 'commerce_catalog_product_skipped',
				'type'        => 'static-site-importer',
				'severity'    => 'warning',
				'stage'       => 'commerce_catalog',
				'source_path' => self::FILE,
				'path'        => $error['path'],
				'reason_code' => 'invalid_product',
				'message'     => $error['message'],
			);
		}
		if ( array() !== $validation['products'] ) {
			$artifact['metadata']['runtime_declarations'][] = array(
				'kind'        => 'entity_collection',
				'type'        => 'products',
				'source_path' => self::FILE,
				'payload'     => array(
					'schema'   => 'generic/products/v1',
					'entities' => $validation['products'],
				),
			);
		}
		$catalog['declaration'] = array(
			'status'   => array() === $validation['products'] ? 'skipped' : 'declared',
			'reason'   => array() === $validation['products'] ? 'no_valid_products' : '',
			'products' => count( $validation['products'] ),
			'rejected' => count( $rows ) - count( $validation['products'] ),
		);
		return array(
			'artifact' => $artifact,
			'catalog'  => $catalog,
			'findings' => $findings,
		);
	}

	/**
	 * Map normalized catalog products to `generic/products/v1` rows.
	 *
	 * A product's current `price` is its regular price unless the catalog
	 * names one; a sale price below it is kept. Images are kept only when the
	 * capture exported them, as website-root-relative artifact paths. Variants
	 * carry no attribute axes in the catalog contract, so they are not rows.
	 *
	 * @param array<int,array<string,mixed>> $products    Normalized catalog products.
	 * @param array<string,string>           $image_paths Source image URL => artifact path.
	 * @return array<int,array<string,mixed>>
	 */
	public static function product_rows( array $products, array $image_paths = array() ): array {
		$rows = array();
		foreach ( $products as $product ) {
			$row   = array(
				'name' => (string) ( $product['name'] ?? '' ),
				'slug' => (string) ( $product['slug'] ?? '' ),
			);
			$route = self::source_route( (string) ( $product['source_url'] ?? '' ), $row['slug'], $row['name'] );
			if ( '' !== $route ) {
				$row['source_route'] = $route;
			}
			$regular = $product['regular_price'] ?? null;
			$regular = null !== $regular ? $regular : ( $product['price'] ?? null );
			if ( null !== $regular ) {
				$row['regular_price'] = $regular;
			}
			$sale = $product['sale_price'] ?? null;
			if ( null !== $sale && null !== $regular && (float) $sale < (float) $regular ) {
				$row['sale_price'] = $sale;
			}
			if ( 1 === preg_match( '/^[A-Z]{3}$/', (string) ( $product['currency'] ?? '' ) ) ) {
				$row['currency'] = $product['currency'];
			}
			foreach ( array( 'sku', 'description' ) as $field ) {
				if ( '' !== (string) ( $product[ $field ] ?? '' ) ) {
					$row[ $field ] = (string) $product[ $field ];
				}
			}
			if ( ! empty( $product['categories'] ) ) {
				$row['categories'] = array_values( array_unique( $product['categories'] ) );
			}
			$row['stock_status'] = false === ( $product['available'] ?? true ) ? 'outofstock' : 'instock';
			$images              = array();
			foreach ( is_array( $product['images'] ?? null ) ? $product['images'] : array() as $url ) {
				if ( isset( $image_paths[ $url ] ) ) {
					$images[ $image_paths[ $url ] ] = array(
						'src' => $image_paths[ $url ],
						'alt' => $row['name'],
					);
				}
			}
			if ( array() !== $images ) {
				$row['images'] = array_values( $images );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * The product's own source URL path, when it ends in the product's slug
	 * (`/products/<handle>`, `/shop/p/<handle>`). Otherwise the URL names the
	 * listing the product was read from and is not its route.
	 *
	 * A slash in the product's name can split its URL: `Ribbon 5000/Roll` at
	 * `/ribbon-5000/roll` has the slug `ribbon-5000-roll`. As many trailing
	 * segments as the name has slash-separated parts then spell the slug.
	 *
	 * @param string $url  Catalog `source_url`.
	 * @param string $slug Catalog slug.
	 * @param string $name Catalog name.
	 */
	public static function source_route( string $url, string $slug, string $name ): string {
		$path     = (string) preg_replace( '~^[a-z][a-z0-9+.-]*://[^/]*|[?#].*$~is', '', $url );
		$segments = array_map( static fn( string $segment ): string => strtolower( rawurldecode( $segment ) ), explode( '/', trim( $path, '/' ) ) );
		$slug     = strtolower( trim( rawurldecode( $slug ), '/ ' ) );
		$parts    = substr_count( $name, '/' ) + 1;
		$split    = count( $segments ) >= $parts ? implode( '-', array_slice( $segments, -$parts ) ) : '';
		if ( '' === $slug || ! str_starts_with( $path, '/' ) || ! in_array( $slug, array( end( $segments ), $split ), true ) ) {
			return '';
		}
		return '/' . trim( $path, '/' );
	}

	/**
	 * Source image URLs the capture exported, as paths relative to the
	 * website root (the entry document's directory), the form catalog rows
	 * name images in.
	 *
	 * @param array<string,array<string,mixed>> $records    Image asset records keyed by artifact path.
	 * @param string                            $entrypoint Artifact entry document path.
	 * @return array<string,string>
	 */
	private static function image_paths( array $records, string $entrypoint ): array {
		$root  = trim( dirname( ltrim( $entrypoint, '/' ) ), './' );
		$paths = array();
		foreach ( $records as $path => $record ) {
			$path = ltrim( (string) $path, '/' );
			if ( '' !== $root ) {
				if ( ! str_starts_with( $path, $root . '/' ) ) {
					continue;
				}
				$path = substr( $path, strlen( $root ) + 1 );
			}
			foreach ( is_array( $record['source_urls'] ?? null ) ? $record['source_urls'] : array() as $url ) {
				if ( is_string( $url ) && ! isset( $paths[ $url ] ) ) {
					$paths[ $url ] = $path;
				}
			}
		}
		return $paths;
	}

	/**
	 * Keep the catalog fields the scorecard compares.
	 *
	 * @param mixed $data Decoded catalog report.
	 * @return array<string,mixed>
	 */
	public static function normalize( mixed $data ): array {
		if ( ! is_array( $data ) || ! is_string( $data['schema'] ?? null ) || 1 !== preg_match( self::SCHEMA_PATTERN, $data['schema'] ) || ! is_array( $data['products'] ?? null ) ) {
			return array(
				'invalid' => true,
				'reason'  => 'source_catalog_schema',
			);
		}
		$listed    = array_values( array_filter( $data['products'], 'is_array' ) );
		$kept      = self::without_product_page_cards( $listed );
		$dropped   = count( $listed ) - count( $kept );
		$omissions = array_slice( is_array( $data['omissions'] ?? null ) ? $data['omissions'] : array(), 0, 20 );
		if ( $dropped > 0 ) {
			$omissions[] = array(
				'reason' => 'product_page_card',
				'detail' => $dropped . ' card(s) read from the page of a product that declares itself were left out',
			);
		}
		$products = array();
		foreach ( array_slice( $kept, 0, self::MAX_PRODUCTS ) as $product ) {
			$variants = array();
			foreach ( is_array( $product['variants'] ?? null ) ? array_filter( $product['variants'], 'is_array' ) : array() as $variant ) {
				$variants[] = array(
					'name'      => self::text( $variant['name'] ?? '' ),
					'price'     => self::decimal( $variant['price'] ?? null ),
					'sku'       => self::text( $variant['sku'] ?? '' ),
					'available' => ! array_key_exists( 'available', $variant ) || (bool) $variant['available'],
				);
			}
			$products[] = array(
				'source_url'    => self::text( $product['source_url'] ?? '' ),
				'name'          => self::text( $product['name'] ?? '' ),
				'slug'          => self::text( $product['slug'] ?? '' ),
				'price'         => self::decimal( $product['price'] ?? null ),
				'regular_price' => self::decimal( $product['regular_price'] ?? null ),
				'sale_price'    => self::decimal( $product['sale_price'] ?? null ),
				'currency'      => strtoupper( self::text( $product['currency'] ?? '' ) ),
				'sku'           => self::text( $product['sku'] ?? '' ),
				'image_count'   => is_array( $product['images'] ?? null ) ? count( $product['images'] ) : 0,
				'images'        => array_slice( array_values( array_filter( array_map( array( self::class, 'text' ), is_array( $product['images'] ?? null ) ? $product['images'] : array() ) ) ), 0, self::MAX_IMAGES ),
				'description'   => self::text( $product['description'] ?? '' ),
				'available'     => ! array_key_exists( 'available', $product ) || false !== $product['available'],
				'categories'    => array_values( array_filter( array_map( array( self::class, 'text' ), is_array( $product['categories'] ?? null ) ? $product['categories'] : array() ) ) ),
				'variants'      => $variants,
			);
		}
		return array(
			'schema'          => $data['schema'],
			'platform'        => self::text( $data['platform'] ?? '' ),
			'extractors_used' => array_values( array_filter( array_map( array( self::class, 'text' ), is_array( $data['extractors_used'] ?? null ) ? $data['extractors_used'] : array() ) ) ),
			'complete'        => true === ( $data['complete'] ?? null ),
			'product_count'   => is_numeric( $data['product_count'] ?? null ) ? max( 0, (int) $data['product_count'] - $dropped ) : count( $data['products'] ) - $dropped,
			'omissions'       => $omissions,
			'products'        => $products,
		);
	}

	/**
	 * The records without the cards read from another product's own page.
	 *
	 * A `cards` record is inferred from markup, and one without a link of its
	 * own carries the URL of the page it was read from. On a product page that
	 * card is the page's purchase panel, named after whatever heading it holds
	 * (a delivery note). The product the page declares as data, under a URL that
	 * names it, owns the page. Cards on a listing and cards that link to their
	 * own page stay.
	 *
	 * @param array<int,array<string,mixed>> $products Catalog records.
	 * @return array<int,array<string,mixed>>
	 */
	private static function without_product_page_cards( array $products ): array {
		$is_card = static fn( array $product ): bool => 'cards' === ( $product['evidence']['extractor'] ?? null );
		$page    = static fn( array $product ): string => rtrim( strtolower( rawurldecode( (string) preg_replace( '/[?#].*$/s', '', self::text( $product['source_url'] ?? '' ) ) ) ), '/' );
		$named   = static fn( array $product ): bool => '' !== self::source_route( self::text( $product['source_url'] ?? '' ), self::text( $product['slug'] ?? '' ), self::text( $product['name'] ?? '' ) );
		$owned   = array();
		foreach ( $products as $product ) {
			if ( ! $is_card( $product ) && $named( $product ) ) {
				$owned[ $page( $product ) ] = true;
			}
		}
		return array_values( array_filter( $products, static fn( array $product ): bool => ! $is_card( $product ) || $named( $product ) || ! isset( $owned[ $page( $product ) ] ) ) );
	}

	/** A scalar as trimmed text. */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** A decimal string as a two-place amount, or null when absent. */
	public static function decimal( mixed $value ): ?string {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return number_format( (float) $value, 2, '.', '' );
	}
}
