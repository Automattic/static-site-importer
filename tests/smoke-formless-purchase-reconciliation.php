<?php
/**
 * Formless purchase regions reconcile only through persisted product-form proof.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
/**
 * Encode fixture metadata.
 *
 * @param mixed $value Metadata.
 */
function wp_json_encode( mixed $value ): string|false {
	return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress stub.
}
/**
 * Sanitize a fixture diagnostic key.
 *
 * @param string $key Diagnostic key.
 */
function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}
require_once ABSPATH . 'vendor/autoload.php';
require_once ABSPATH . 'includes/class-static-site-importer-entity-materializer-registry.php';
require_once __DIR__ . '/fixtures/integration-modules.php';
require_once ABSPATH . 'includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once ABSPATH . 'includes/class-static-site-importer-import-report.php';
require_once ABSPATH . 'includes/class-static-site-importer-report-diagnostics.php';
require_once ABSPATH . 'includes/class-static-site-importer-quality-gates.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-plan-preparation.php';
/**
 * Assert a standalone regression contract.
 *
 * @param bool   $condition Assertion result.
 * @param string $message Failure message.
 */
function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI assertion.
		exit( 1 );
	}
}
$schema   = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"ProductGroup","name":"Shirt","url":"https://example.test/products/shirt","hasVariant":[{"@type":"Product","sku":"SMALL"}]}</script>';
$region   = '<!-- wp:html --><div class="purchase"><select name="size"><option>Small</option></select><input name="quantity" type="number" value="1"><button>Add to cart</button></div><!-- /wp:html -->';
$fallback = array(
	'type'            => 'html',
	'diagnostic_code' => 'html_commerce_controls_fallback',
	'source'          => 'products/shirt.html',
	'selector'        => '.purchase',
	'html_excerpt'    => $region,
	'binding'         => array(
		'schema'              => 'generic/block-binding/v1',
		'source_path'         => 'products/shirt.html',
		'search_block_markup' => $region,
		'occurrence'          => 1,
		'position'            => array( 'start' => 0, 'end' => strlen( $region ) ),
		'role'                => 'commerce_add_to_cart_form',
	),
);
// The provider lifecycle consumes the normalized ProductGroup page product.
$product = array(
	'slug'        => 'shirt',
	'source_path' => 'products/shirt.html',
	'url'         => 'https://example.test/products/shirt',
	'variants'    => array( array( 'sku' => 'SMALL' ) ),
);
foreach ( array( 'unique', 'declared', 'ambiguous', 'unseeded', 'missing_anchor', 'not_persisted', 'other_controls', 'wrong_page', 'wrong_selector' ) as $scenario ) {
	$finding  = $fallback;
	$products = array( $product );
	$rows     = array( array( 'slug' => 'shirt', 'id' => 42, 'status' => 'created' ) );
	if ( 'ambiguous' === $scenario ) {
		$products[] = array( 'slug' => 'other-shirt', 'source_path' => 'products/shirt.html' );
		$rows[]     = array( 'slug' => 'other-shirt', 'id' => 43, 'status' => 'created' );
	}
	if ( 'unseeded' === $scenario ) {
		$rows = array();
	}
	if ( 'other_controls' === $scenario ) {
		$finding['binding']['role'] = 'commerce_controls';
	}
	if ( 'declared' === $scenario ) {
		$products[0]['bindings'] = array( $finding['binding'] );
	}
	$lifecycle = array(
		'entities' => array(
			'catalog' => array(
				'adapter'  => Static_Site_Importer_Woo_Product_Seeder::adapter(),
				'manifest' => array( 'products' => $products ),
			),
		),
	);
	$reports   = array( 'catalog' => array( 'products' => $rows ) );
	$content   = 'missing_anchor' === $scenario ? '<p>No purchase region</p>' : $schema . ( 'ambiguous' === $scenario ? '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Other shirt"}</script>' : '' ) . $region;
	$bound     = Static_Site_Importer_Product_Fallback_Reconciler::with_product_form_bindings(
		$lifecycle,
		$reports,
		array( $finding ),
		array( 'pages' => array( array( 'source_path' => 'products/shirt.html', 'resolved_block_markup' => $content ) ) )
	);
	$bindings  = Static_Site_Importer_Entity_Materializer_Registry::block_bindings( $bound, $reports );
	foreach ( $bindings as &$binding ) {
		$content                              = str_replace( $binding['search_block_markup'], $binding['replacement_block_markup'], $content );
		$binding['status']                    = 'completed';
		$binding['persisted_fragment_hash']   = $binding['materialized_block_hash'];
		$binding['materialized_content_hash'] = hash( 'sha256', $content );
	}
	unset( $binding );
	$report                = Static_Site_Importer_Import_Report::from_array( array() );
	// The compiler's report row is not the raw quality fallback: its source
	// names the transformer and it omits binding/excerpt evidence.
	$collector = new Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\DiagnosticsCollector();
	$diagnostics = $collector->collect(
		'Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer',
		array(),
		array( $finding ),
		array(),
		array(),
		array(),
		new Automattic\BlocksEngine\PhpTransformer\Contract\HtmlValidationOutcome()
	);
	// ArtifactCompiler adds the owning page to the transformer's flat rows.
	$diagnostic = $diagnostics[1];
	$diagnostic['source_path'] = $finding['source'];
	check( ! isset( $diagnostic['binding'] ), 'Producer diagnostic projection omits binding' );
	$report['diagnostics'] = array( $diagnostic );
	$quality_finding = $finding;
	if ( 'wrong_page' === $scenario ) {
		$quality_finding['source'] = 'products/other-shirt.html';
	}
	if ( 'wrong_selector' === $scenario ) {
		$quality_finding['selector'] = '.other-purchase';
	}
	$report->set_quality( array( 'fallback_count' => 1, 'fallbacks' => array( $quality_finding ) ) );
	$report['materialization_receipt'] = array(
		'completed' => array(
			'runtime_declarations' => array( 'entities' => $reports, 'entity_bindings' => $bindings ),
			'materialized_pages'   => array( 'products/shirt.html' => array( 'content_hash' => hash( 'sha256', 'not_persisted' === $scenario ? 'stale' : $content ) ) ),
		),
	);
	Static_Site_Importer_Quality_Gates::finalize_quality_report( $report, array() );
	$resolutions = $report['fallback_reconciliation']['resolutions'];
	check( 1 === count( $resolutions ), $scenario . ': exactly one resolution' );
	$resolution = $resolutions[0];
	$resolved   = in_array( $scenario, array( 'unique', 'declared' ), true );
	check( ( $resolved ? 'resolved_by_provider' : 'unresolved' ) === $resolution['state'], $scenario . ': receipt state' );
	check( ( $resolved ? 0 : 1 ) === $report['quality']['unsupported_fallback_count'], $scenario . ': unsupported_html_fallback count' );
	check( $resolved === $report['quality']['pass'], $scenario . ': quality gate result' );
	check( ! $resolved === in_array( 'unsupported_html_fallback', $report['quality']['failure_reasons'], true ), $scenario . ': quality failure reason' );
	if ( $resolved ) {
		check( 'woocommerce' === $resolution['receipt']['provider'], 'Product provider owns resolution' );
		check( $finding['binding'] === $report['diagnostics'][0]['binding'], 'Producer binding survives report normalization' );
		check( '.purchase' === $bindings[0]['selector'], 'Receipt retains fallback selector' );
		check( hash( 'sha256', $region ) === $bindings[0]['fallback_hash'], 'Receipt hashes producer excerpt' );
		check( $resolution['fallback_reconciliation_identity'] === $bindings[0]['fallback_reconciliation_identity'], 'Report and receipt share fallback identity' );
		check( str_contains( $content, 'woocommerce/single-product' ) && str_contains( $content, 'woocommerce/add-to-cart-form' ), 'Native purchase replacement persisted' );
	}
	if ( in_array( $scenario, array( 'wrong_page', 'wrong_selector' ), true ) ) {
		check( ! isset( $report['diagnostics'][0]['binding'] ), $scenario . ': unrelated producer binding is not restored' );
	}
	$reason = match ( $scenario ) {
		'ambiguous' => 'ambiguous_page_product',
		'unseeded' => 'no_seeded_product_for_page',
		'missing_anchor' => 'anchor_not_in_page',
		'not_persisted' => 'provider_replacement_not_persisted',
		'other_controls', 'wrong_page', 'wrong_selector' => 'controls_outside_resolved_product_grid',
		default => '',
	};
	check( $reason === ( $resolution['reason'] ?? '' ), $scenario . ': existing reason contract' );
}
// SSI #4227: a stepper's caption renders in its own style, beside the native
// quantity when the source gives them one row, and above it otherwise. The
// real compiler supplies each region's form facts.
$stepper = static fn( string $classes = 'step' ): string => '<div class="' . $classes . '"><button>−</button><span>1</span><button>+</button></div>';
$text    = 'color:rgb(110,100,90) !important;font-size:.875rem !important;padding:4px !important;';
$stacked = 'display:flex !important;margin:8px 0 24px !important;';
$above   = array( 'quantity-caption' => $text, 'layout:quantity-row' => null, 'layout:quantity-box' => 'display:flex !important;margin:0 !important;' );
$cases   = array(
	'flex row'            => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:flex;align-items:center;gap:.75rem}',
		array( 'quantity-caption' => $text, 'layout:quantity-row' => 'display:flex !important;width:100% !important;align-items:center !important;gap:0.75rem !important;margin:0 !important;' ),
	),
	'scaled gap, spaced'  => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:flex;align-items:flex-end;justify-content:space-between;gap:calc(.25rem * 3);margin:8px 0 24px}',
		array( 'layout:quantity-row' => 'display:flex !important;width:100% !important;align-items:flex-end !important;justify-content:space-between !important;gap:0.75rem !important;margin:8px 0 24px !important;', 'layout:quantity-box' => 'display:flex !important;margin:0 !important;' ),
	),
	'inline flex row'     => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:inline-flex;justify-content:center;gap:8px}',
		array( 'layout:quantity-row' => 'display:flex !important;width:fit-content !important;justify-content:center !important;gap:8px !important;' ),
	),
	'grid row'            => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px}',
		array( 'layout:quantity-row' => 'display:grid !important;width:100% !important;grid-template-columns:auto minmax(0,1fr) !important;gap:4px 12px !important;margin:0 !important;' ),
	),
	'text line'           => array(
		'<div><span class="cap">Quantity</span> ' . $stepper( 'step line' ) . '</div>',
		'.line{display:inline-flex}',
		array( 'quantity-caption' => $text, 'layout:quantity-row' => 'display:flex !important;width:100% !important;align-items:baseline !important;gap:0.25em !important;margin:0 !important;' ),
	),
	'row from a width'    => array(
		'<div class="row"><p class="cap">Quantity</p>' . $stepper() . '</div>',
		'.row{gap:10px}@media (min-width:768px){.row{display:flex;align-items:center}.cap{font-size:1rem}}',
		array(
			'layout:quantity-row'                      => 'display:block !important;width:100% !important;gap:10px !important;margin:0 !important;',
			'layout:quantity-row@(min-width:768px)'    => 'display:flex !important;width:100% !important;align-items:center !important;',
			'quantity-caption@(min-width:768px)'       => 'font-size:1rem !important;',
		),
	),
	'row until a width'   => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:flex;gap:10px}@media (max-width:600px){.row{flex-direction:column;gap:4px}}',
		array(
			'layout:quantity-row'                   => 'display:flex !important;width:100% !important;gap:10px !important;margin:0 !important;',
			'layout:quantity-row@(max-width:600px)' => 'flex-direction:column !important;gap:4px !important;',
		),
	),
	'beside the button'   => array(
		'<div class="buyrow"><div class="row"><span class="cap">Quantity</span>' . $stepper( 'step wide' ) . '</div><button type="button">Add to Cart</button></div>',
		'.buyrow{display:flex;gap:16px}.row{display:flex;gap:10px}.wide{width:109px}',
		array( 'layout:quantity-row' => 'display:flex !important;width:100% !important;gap:10px !important;', 'layout:simple-row' => 'width:100% !important;min-width:0 !important;box-sizing:border-box !important;display:grid !important;grid-template-columns:auto minmax(0,1fr) !important;column-gap:16px !important;' ),
	),
	'caption above'       => array( '<div><p class="cap">Quantity</p>' . $stepper() . '</div>', '', $above ),
	'above, in a row'     => array(
		'<div class="buyrow"><div><p class="cap">Quantity</p>' . $stepper( 'step wide' ) . '</div><button type="button">Add to Cart</button></div>',
		'.buyrow{display:flex;gap:16px}.wide{width:109px}',
		array( 'quantity-caption' => $text, 'layout:quantity-row' => null, 'layout:quantity-caption' => 'grid-column:1/-1 !important;', 'layout:simple-row' => 'width:100% !important;min-width:0 !important;box-sizing:border-box !important;display:grid !important;grid-template-columns:109px minmax(0,1fr) !important;column-gap:16px !important;' ),
	),
	'column with spacing' => array(
		'<div class="row"><span class="cap">Quantity</span>' . $stepper() . '</div>',
		'.row{display:flex;flex-direction:column;gap:10px;margin:8px 0 24px}',
		array( 'layout:quantity-box' => $stacked ) + $above,
	),
	'no caption'          => array( $stepper(), '', array( 'quantity-caption' => null ) + $above ),
);
foreach ( $cases as $case => list( $purchase, $css, $expected ) ) {
	$button = str_contains( $purchase, 'Add to Cart' ) ? '' : '<button type="button">Add to Cart</button>';
	$page   = '<!doctype html><html><head><title>Moth</title><style>p{margin:0}.cap{font-size:.875rem;color:rgb(110,100,90);padding:4px}.step{display:flex;border:1px solid #ccc}' . $css . '</style>'
		. '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Moth","offers":{"@type":"Offer","price":"20","priceCurrency":"USD"}}</script></head>'
		. '<body><main><div><h1>Moth</h1><p class="price">$20.00</p>' . $purchase . $button . '</div></main></body></html>';
	$plan   = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $page ) ) )->toArray();
	$forms  = array();
	$find   = static function ( array $node ) use ( &$find, &$forms ): void {
		if ( isset( $node['controls'], $node['presentation_graph'] ) ) {
			$forms[] = $node;
		}
		array_map( $find, array_filter( $node, 'is_array' ) );
	};
	$find( $plan );
	check( array() !== $forms, $case . ': the compiler reports the purchase region' );
	$record = Static_Site_Importer_Entity_Materializer_Registry::block_bindings(
		array(
			'entities' => array(
				'catalog' => array(
					'adapter'  => Static_Site_Importer_Woo_Product_Seeder::adapter(),
					'manifest' => array( 'products' => array( array( 'slug' => 'moth', 'bindings' => array( array( 'source_path' => 'index.html', 'search_block_markup' => $region, 'occurrence' => 1, 'role' => 'commerce_add_to_cart_form', 'product_form_fallback' => array_intersect_key( $forms[0], array_flip( array( 'controls', 'presentation_graph' ) ) ) ) ) ) ) ),
				),
			),
		),
		array( 'catalog' => array( 'products' => array( array( 'slug' => 'moth', 'id' => 42, 'status' => 'created' ) ) ) )
	)[0];
	$overlay = $record['product_presentation'];
	foreach ( $expected as $slot => $declarations ) {
		check( $declarations === ( $overlay['rules'][ $slot ] ?? null ), $case . ': ' . $slot . ' expected ' . var_export( $declarations, true ) . ', got ' . var_export( $overlay['rules'][ $slot ] ?? null, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- CLI assertion.
	}
	check( $overlay === Static_Site_Importer_Product_Presentation::validate_overlay( $overlay ), $case . ': receipt round trip' );
	check( str_contains( $record['replacement_block_markup'], 'wp:woocommerce/add-to-cart-form' ) && str_contains( $record['replacement_block_markup'], '"quantitySelectorStyle":"stepper"' ), $case . ': the quantity stays a native stepper block' );
}
echo "Formless purchase reconciliation passed.\n";
