<?php
/**
 * Generated themes and WooCommerce mutations require importer ownership.
 *
 * @package StaticSiteImporter
 */

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-grid-materializer.php';
require_once dirname( __DIR__ ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-listing-materializer.php';

class SSI_Ownership_Test_Product {}
class_alias( SSI_Ownership_Test_Product::class, 'WC_Product' );

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone WooCommerce fixtures.
function wc_attribute_taxonomy_id_by_name(): int {
	return 0;
}

$foreign_dir   = get_theme_root() . '/twenty-twenty-five';
$foreign_files = array(
	'style.css'     => "/* Theme Name: Twenty Twenty-Five */\n",
	'functions.php' => '<?php /* Installed theme. */',
);
wp_mkdir_p( $foreign_dir );
foreach ( $foreign_files as $filename => $bytes ) {
	file_put_contents( $foreign_dir . '/' . $filename, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local smoke fixture.
}

foreach ( array(
	'derived' => '',
	'foreign' => 'twenty-twenty-five',
	'retry'   => '',
	'owned'   => 'twenty-twenty-five-2',
) as $case => $slug ) {
	$args = array(
		'name'      => 'Twenty Twenty-Five',
		'slug'      => $slug,
		'overwrite' => true,
		'activate'  => true,
	);
	if ( 'owned' === $case ) {
		$args['name'] = 'Updated Imported Theme';
	}
	$artifact = array(
		'entrypoint' => 'index.html',
		'files'      => array(
			array(
				'path'    => 'index.html',
				'content' => '<html><title>Twenty Twenty-Five</title><main><h1>Imported site</h1></main></html>',
			),
		),
	);
	$compiled = Static_Site_Importer_Compilation_Preparation::compile_website_artifact( $artifact, $args );
	$assert( ! is_wp_error( $compiled ), $case . ' compiles.' );
	$register_plan_blocks( $compiled['plan'] );
	$result = Static_Site_Importer_Theme_Generator::import_website_artifact( $artifact, $args );
	if ( 'foreign' === $case ) {
		$assert( is_wp_error( $result ) && 'theme_ownership_conflict' === $result->get_error_code() && str_contains( $result->get_error_message(), 'not owned' ), 'Caller-named foreign theme reports a clear conflict.' );
	} else {
		$assert( is_array( $result ) && 'twenty-twenty-five-2' === $result['theme_slug'], $case . ' writes to the importer-owned theme: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : ( $result['theme_slug'] ?? 'missing slug' ) ) );
		$style = file_get_contents( get_theme_root() . '/twenty-twenty-five-2/style.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local import output.
		$assert( str_contains( (string) $style, 'Theme Name: ' . $args['name'] ), $case . ' writes the expected scaffold.' );
	}
	$assert( 'twenty-twenty-five-2' === get_stylesheet(), $case . ' never activates the foreign theme.' );
	$assert( array( '.', '..', 'functions.php', 'style.css' ) === scandir( $foreign_dir ), $case . ' adds no foreign theme files.' );
	foreach ( $foreign_files as $filename => $bytes ) {
		$actual = file_get_contents( $foreign_dir . '/' . $filename ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare local fixture bytes.
		$assert( $bytes === $actual, $case . ' preserves foreign theme bytes.' );
	}
}

$plan          = $compile_basic_plan()[2];
$receipt       = Static_Site_Importer_Site_Plan_Persistence::materialize( $plan, array( 'slug' => 'deferred-ownership', 'defer_materialization_commit' => true ) );
$manifest_path = get_theme_root() . '/deferred-ownership/static-site-importer-manifest.json';
$assert( 'completed' === $receipt['status'] && is_file( $manifest_path ), 'Receipt-only materialization records theme ownership.' );
Static_Site_Importer_Persistence_Journal::rollback_receipt( $receipt, 'ownership_smoke_rollback' );
$assert( ! file_exists( $manifest_path ), 'Rolling back a new theme also removes its ownership manifest.' );

$GLOBALS['ssi_plan_posts'][17] = array(
	'post_type'   => 'product',
	'post_name'   => 'catalog-item',
	'post_status' => 'private',
	'menu_order'  => 27,
);
$GLOBALS['ssi_plan_meta'][17]  = array(
	'_regular_price' => '41',
	'_sku'           => 'STORE-17',
);
$product_before                = $GLOBALS['ssi_plan_posts'][17];
$meta_before                   = $GLOBALS['ssi_plan_meta'][17];

$owned_id = 0;
foreach ( array(
	'foreign'           => 'catalog-item',
	'created'           => 'imported-item',
	'updated'           => 'imported-item',
	'foreign variation' => 'imported-item',
) as $case => $slug ) {
	$price = 'updated' === $case ? '21' : '19';
	if ( 'foreign variation' === $case ) {
		$GLOBALS['ssi_plan_posts'][18] = array(
			'post_type'   => 'product_variation',
			'post_name'   => 'manual-variation',
			'post_parent' => $owned_id,
			'post_status' => 'private',
		);
		$variation_before              = $GLOBALS['ssi_plan_posts'][18];
	}
	$report = Static_Site_Importer_Woo_Product_Seeder::seed( array(
		'products' => array(
			array(
				'name'          => 'Imported item',
				'slug'          => $slug,
				'regular_price' => $price,
				'sku'           => 'IMPORT-1',
				'status'        => 'publish',
			),
		),
	) );
	$row    = $report['products'][0];
	if ( 'foreign' === $case || 'foreign variation' === $case ) {
		$reason = 'foreign' === $case ? 'product_ownership_conflict' : 'product_variation_ownership_conflict';
		$assert( 'skipped' === $row['status'] && $reason === $row['reason'], $case . ' reports an ownership conflict.' );
		if ( 'foreign variation' === $case ) {
			$assert( $variation_before === $GLOBALS['ssi_plan_posts'][18] && '21' === get_post_meta( $owned_id, '_regular_price', true ), 'A foreign variation and its parent are left alone.' );
		}
	} else {
		$actual_price = get_post_meta( $row['id'], '_regular_price', true );
		$assert( $case === $row['status'] && $price === $actual_price, $case . ' saves the importer-owned product price.' );
		if ( 'created' === $case ) {
			$owned_id = $row['id'];
		}
		$assert( $owned_id === $row['id'], 'Reimport uses the same product ID.' );
	}
}

$listing = Static_Site_Importer_Woo_Product_Listing_Materializer::materialize(
	array(
		'product_listings' => array(
			array(
				'bindings'      => array( array() ),
				'empty_listing' => true,
				'grid'          => array( 'items' => array( array( 'product' => 'catalog-item' ), array( 'product' => 'imported-item' ) ) ),
			),
		),
	)
);
$assert( array( $owned_id => 0 ) === $listing['rollback']['menu_order'] && 1 === $GLOBALS['ssi_plan_posts'][ $owned_id ]['menu_order'], 'Source order only reorders the importer-owned product.' );
$assert( $product_before === $GLOBALS['ssi_plan_posts'][17] && $meta_before === $GLOBALS['ssi_plan_meta'][17], 'Foreign price, status, SKU and menu order remain unchanged.' );

echo "Import ownership smoke passed.\n";
