<?php
/**
 * Source commerce catalog intake.
 *
 * The capture producer writes `commerce-catalog.json` beside its capture
 * receipt (schema `<producer>/commerce-catalog/v1`): one normalized record
 * per product the source sells. The importer does not seed products
 * from it; the commerce scorecard measures the import against it.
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

	/**
	 * Take the catalog report out of the artifact's files.
	 *
	 * The report is evidence, not a site file, so it never reaches the
	 * compiler. A report that is unreadable or carries another schema yields
	 * an `invalid` catalog the scorecard reports as not measured.
	 *
	 * @param array<string,mixed> $intake Artifact and catalog so far.
	 * @param object|null         $reader Payload reader for reference-backed files.
	 * @return array{artifact:array<string,mixed>,catalog:array<string,mixed>|null}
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
		return array(
			'artifact' => $artifact,
			'catalog'  => $catalog,
		);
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
		$products = array();
		foreach ( array_slice( array_values( array_filter( $data['products'], 'is_array' ) ), 0, self::MAX_PRODUCTS ) as $product ) {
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
				'categories'    => array_values( array_filter( array_map( array( self::class, 'text' ), is_array( $product['categories'] ?? null ) ? $product['categories'] : array() ) ) ),
				'variants'      => $variants,
			);
		}
		return array(
			'schema'          => $data['schema'],
			'platform'        => self::text( $data['platform'] ?? '' ),
			'extractors_used' => array_values( array_filter( array_map( array( self::class, 'text' ), is_array( $data['extractors_used'] ?? null ) ? $data['extractors_used'] : array() ) ) ),
			'complete'        => true === ( $data['complete'] ?? null ),
			'product_count'   => is_numeric( $data['product_count'] ?? null ) ? (int) $data['product_count'] : count( $data['products'] ),
			'omissions'       => array_slice( is_array( $data['omissions'] ?? null ) ? $data['omissions'] : array(), 0, 20 ),
			'products'        => $products,
		);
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
