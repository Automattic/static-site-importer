<?php
/**
 * Register the WooCommerce integration.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-provider-presentation.php';
require_once __DIR__ . '/class-static-site-importer-woo-product-seeder.php';
require_once __DIR__ . '/class-static-site-importer-woo-cart-materializer.php';
require_once __DIR__ . '/class-static-site-importer-woo-checkout-materializer.php';
require_once __DIR__ . '/class-static-site-importer-woo-order-lookup-materializer.php';
require_once __DIR__ . '/class-static-site-importer-woo-product-grid-materializer.php';
require_once __DIR__ . '/class-static-site-importer-woo-cart-links-materializer.php';
require_once __DIR__ . '/class-static-site-importer-woocommerce-runtime-adapter.php';
require_once __DIR__ . '/class-static-site-importer-commerce-manifest-validator.php';
require_once __DIR__ . '/class-static-site-importer-commerce-presentation.php';
require_once __DIR__ . '/class-static-site-importer-product-fallback-reconciler.php';
require_once __DIR__ . '/class-static-site-importer-product-overlay-delivery.php';
require_once __DIR__ . '/class-static-site-importer-woo-plan.php';
require_once __DIR__ . '/class-static-site-importer-woo-routes.php';
require_once __DIR__ . '/class-static-site-importer-woo-storefront-readiness.php';
require_once __DIR__ . '/class-static-site-importer-commerce-catalog.php';
require_once __DIR__ . '/class-static-site-importer-commerce-scorecard.php';

// Preserve the bundled adapter order for presentation and runtime registration.
add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$shop = array();
		foreach ( array(
			Static_Site_Importer_Woo_Product_Seeder::class,
			Static_Site_Importer_Woo_Cart_Materializer::class,
			Static_Site_Importer_Woo_Checkout_Materializer::class,
			Static_Site_Importer_Woo_Order_Lookup_Materializer::class,
			Static_Site_Importer_Woo_Product_Grid_Materializer::class,
			Static_Site_Importer_Woo_Cart_Links_Materializer::class,
			Static_Site_Importer_WooCommerce_Runtime_Adapter::class,
		) as $owner ) {
			$adapter                = $owner::adapter();
			$shop[ $adapter['id'] ] = $adapter;
		}
		return $shop + $adapters;
	},
	0
);

// An imported empty cart message keeps the source's spacing.
add_filter( 'render_block_woocommerce/cart', array( Static_Site_Importer_Woo_Cart_Materializer::class, 'release_empty_message_margins' ), 10, 2 );

add_filter(
	'static_site_importer_entity_capabilities',
	static function ( array $capabilities ): array {
		$capabilities['shop'] = array(
			'default_provider' => 'woocommerce',
			'option'           => 'static_site_importer_shop_plugin',
			'filter'           => 'ssi_shop_plugin',
		);
		return $capabilities;
	},
	0
);

add_filter(
	'static_site_importer_provider_operations',
	static function ( array $operations ): array {
		return $operations + array(
			'adopt_provider_regions'     => array( Static_Site_Importer_Product_Fallback_Reconciler::class, 'with_adopted_product_regions' ),
			'bind_provider_fallbacks'    => array( Static_Site_Importer_Product_Fallback_Reconciler::class, 'with_product_form_bindings' ),
			'capture_page_presentations' => array( Static_Site_Importer_Woo_Plan::class, 'capture_product_presentations' ),
			'bound_document_projection'  => array( Static_Site_Importer_Woo_Plan::class, 'project_archive' ),
			'product_overlay_delivery'   => array( Static_Site_Importer_Product_Overlay_Delivery::class, 'delivery' ),
			'prune_replaced_assets'      => array( Static_Site_Importer_Woo_Plan::class, 'prune_replaced_product_photos' ),
			'share_page_templates'       => array( Static_Site_Importer_Woo_Plan::class, 'share_product_templates' ),
			'whole_page_markup'          => array( Static_Site_Importer_Woo_Plan::class, 'bind_document' ),
			'persisted_binding_fragment' => array( Static_Site_Importer_Woo_Plan::class, 'match_fragment' ),
			'provider_listing_routes'    => array( Static_Site_Importer_Woo_Routes::class, 'listing_routes' ),
			'provider_action_routes'     => array( Static_Site_Importer_Woo_Routes::class, 'action_routes' ),
			'route_destination'          => array( Static_Site_Importer_Woo_Routes::class, 'destination' ),
			'storefront_receipt'         => array( Static_Site_Importer_Woo_Storefront_Readiness::class, 'receipt' ),
			'scorecard_listing_routes'   => array( Static_Site_Importer_Woo_Routes::class, 'scorecard' ),
			'product_collection_block'   => array( Static_Site_Importer_Woo_Plan::class, 'collection_block' ),
			'companion_inventory_lines'  => array( Static_Site_Importer_Woo_Plan::class, 'inventory_lines' ),
		);
	},
	0
);

// Store views keep the imported design without the product it was captured from.
add_filter(
	'static_site_importer_provider_operations',
	static function ( array $operations ): array {
		return $operations + array(
			'record_store_document' => array( Static_Site_Importer_Woo_Plan::class, 'record_store_document' ),
		);
	},
	0
);

// WooCommerce's own pages take their titles from the site language.
add_filter(
	'static_site_importer_provider_operations',
	static function ( array $operations ): array {
		return $operations + array(
			'translate_provider_pages' => array( Static_Site_Importer_Woo_Routes::class, 'translate_page_titles' ),
		);
	},
	0
);

// The commerce scorecard grades a store import against its source catalog.
add_filter(
	'static_site_importer_provider_operations',
	static function ( array $operations ): array {
		return $operations + array(
			'artifact_commerce_catalog'      => array( Static_Site_Importer_Commerce_Catalog::class, 'intake' ),
			'commerce_scorecard'             => array( Static_Site_Importer_Commerce_Scorecard::class, 'from_import' ),
			'commerce_scorecard_findings'    => array( Static_Site_Importer_Commerce_Scorecard::class, 'findings' ),
			'commerce_scorecard_report_card' => array( Static_Site_Importer_Commerce_Scorecard::class, 'report_card_rows' ),
			'commerce_scorecard_summary'     => array( Static_Site_Importer_Commerce_Scorecard::class, 'summary' ),
		);
	},
	0
);

add_filter(
	'static_site_importer_presentation_validators',
	static function ( array $validators ): array {
		$validators['static-site-importer/product-presentation/v1'] = array( Static_Site_Importer_Product_Presentation::class, 'validate_overlay' );
		return $validators;
	},
	0
);
