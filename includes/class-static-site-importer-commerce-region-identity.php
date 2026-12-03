<?php
/**
 * Provider-neutral commerce fallback receipt identities.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Commerce_Region_Identity {
	/** Derive a product-grid fallback's reconciliation identity from its own resolved binding anchor. */
	public static function product_grid_fallback_reconciliation_identity( array $binding ): string {
		$source_path = (string) ( $binding['source_path'] ?? '' );
		$hash        = hash( 'sha256', (string) ( $binding['search_block_markup'] ?? '' ) );
		return hash( 'sha256', "static-site-importer/product-grid-fallback/v1\n{$source_path}\n{$hash}" );
	}


	/** The replaced-region kind a provider binding role reconciles as. */
	public static function fallback_region( string $role ): string {
		return 'commerce_cart' === $role ? 'cart-view' : ( 'commerce_checkout' === $role ? 'checkout-view' : 'product-grid' );
	}


	/**
	 * Derive a provider-replaced region's fallback reconciliation identity and
	 * source-evidence hash from the canonical source page plus the region's own
	 * source selector — the one evidence both the detected finding and a
	 * completed binding receipt carry. A product grid (`product-grid`) and a
	 * cart or checkout view (`cart-view`, `checkout-view`) are replaced whole by
	 * their provider block, and since Automattic/blocks-engine#3088 a grid
	 * finding carries no `readable_blocks`, so no preserved-region hash exists on
	 * the finding side; the page-scoped selector is the matching evidence
	 * instead. Both reconciliation sides call this one derivation, so the pair
	 * can never drift apart, and the region kind keeps a grid, a cart and a
	 * checkout on one page apart.
	 *
	 * @return array{0:string,1:string} [identity, fallback_hash], both '' when the page/selector pair is incomplete.
	 */
	public static function page_region_fallback_identity( string $region, string $source_path, string $selector ): array {
		$source_path = trim( $source_path );
		$selector    = trim( $selector );
		if ( '' === $source_path || '' === $selector ) {
			return array( '', '' );
		}
		$fallback_hash = hash( 'sha256', "static-site-importer/{$region}-fallback/v2\n{$source_path}\n{$selector}" );
		$identity      = hash( 'sha256', "static-site-importer/{$region}-fallback-reconciliation/v2\n{$source_path}\n{$selector}\n{$fallback_hash}" );
		return array( $identity, $fallback_hash );
	}
}
