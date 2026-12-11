<?php
/**
 * WooCommerce runtime adapter (not copied into generated packages).
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-static-site-importer-woo-product-listing-materializer.php';

final class Static_Site_Importer_WooCommerce_Runtime_Adapter {
	/** Describe the provider adapter. */
	public static function adapter(): array {
		return array(
			'id'                       => 'woocommerce_product_listing',
			'entity_type'              => 'product_listing',
			'entity_collection'        => 'product_listings',
			'rejected_rows_degrade'    => true,
			'capability'               => 'shop',
			'provider'                 => 'woocommerce',
			'runtime_features'         => array( 'commerce' ),
			'runtime'                  => array(
				'class'     => Static_Site_Importer_Woo_Product_Listing_Materializer::class,
				'companion' => array(
					'feature'     => 'commerce',
					'theme_hooks' => array( self::class, 'theme_hooks' ),
					'order'       => 31,
					'files'       => array(
						'includes/product-listing-runtime.php' => array(
							'source'   => __DIR__ . '/class-static-site-importer-woo-product-listing-materializer.php',
							'classes'  => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class => '_Product_Grid_Runtime_Listing' ),
							'register' => '_Product_Grid_Runtime_Listing',
							'late'     => 20,
						),
					),
				),
			),
			'label'                    => 'WooCommerce product archive',
			'waiver_arg'               => 'allow_missing_woocommerce',
			'validator'                => array( 'Static_Site_Importer_Commerce_Manifest_Validator', 'validate_product_listings_manifest' ),
			'materializer'             => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'materialize' ),
			'rollback_callback'        => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'rollback' ),
			'binding_receipt_callback' => array( self::class, 'decorate_binding_receipt' ),
			'binding_callback'         => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'binding_block_markup' ),
			'classic_binding_callback' => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'binding_classic_render' ),
			'report_callback'          => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'new_report' ),
			'dependencies'             => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'woocommerce',
					'plugin_file'           => 'woocommerce/woocommerce.php',
					'availability_callback' => array( Static_Site_Importer_Woo_Product_Listing_Materializer::class, 'woocommerce_available' ),
					'missing_apis'          => array( 'WC_Product' ),
				),
			),
		);
	}

	/**
	 * Emit the theme-owner opt-out for WooCommerce's hooked blocks.
	 *
	 * @param string $fn_prefix Generated function prefix.
	 * @return list<string>
	 */
	public static function theme_hooks( string $fn_prefix ): array {
		$lines = array();
		// Source-authored chrome already contains its captured commerce controls.
		// Resolve WooCommerce's opt-out at read time so activation cannot reset it,
		// and switching away leaves the store's underlying setting untouched.
		$lines[] = sprintf( 'function %s_source_chrome_block_hooks( $pre ) {', $fn_prefix );
		$lines[] = sprintf( "\treturn %s_is_current_owner() ? 'no' : \$pre;", $fn_prefix );
		$lines[] = '}';
		$lines[] = sprintf( "add_filter( 'pre_option_woocommerce_hooked_blocks_version', '%s_source_chrome_block_hooks' );", $fn_prefix );
		return $lines;
	}

	/** Add the catalog variant used in the native archive template. */
	public static function decorate_binding_receipt( array $record, array $entity ): array {
		if ( 'commerce_listing' === $record['role'] ) {
			$record['archive_replacement_block_markup'] = Static_Site_Importer_Woo_Product_Listing_Materializer::archive_block_markup( $entity );
			$record['archive_product_count']            = count( $entity['grid']['items'] ?? array() );
			$record['archive_term_name']                = (string) ( $entity['category']['name'] ?? '' );
		}
		return $record;
	}
}
