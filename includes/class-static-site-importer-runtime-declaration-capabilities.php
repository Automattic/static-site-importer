<?php
/**
 * Provider-independent capability vocabulary for portable runtime declarations.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Runtime_Declaration_Capabilities {
	/**
	 * Portable dependency names, collection aliases, and required kinds.
	 *
	 * Required collections need native hydration even when their rows are
	 * reference-backed and not yet available during preparation.
	 */
	private const CONTRACTS = array(
		'consent_banner'   => array(),
		'events'           => array(
			'collections'    => array( 'event', 'events' ),
			'required_kinds' => array( 'entity_collection' ),
		),
		'external_metrics' => array( 'collections' => array( 'external_metrics' ) ),
		'form'             => array( 'collections' => array( 'form', 'forms' ) ),
		'multilingual'     => array(
			'collections'    => array( 'multilingual' ),
			'required_kinds' => array( 'dependency', 'entity_collection' ),
		),
		'redirects'        => array( 'required_kinds' => array( 'dependency' ) ),
		'shop'             => array( 'collections' => array( 'product', 'products', 'cart', 'carts', 'checkout', 'checkouts', 'product_grids', 'product_listings', 'cart_links', 'order_lookup', 'order_lookups' ) ),
	);

	/**
	 * Resolve a portable capability even when its provider module is absent.
	 *
	 * @param string $kind Declaration kind.
	 * @param string $name Normalized dependency capability or collection type.
	 * @return string Capability key, or an empty string for an unknown name.
	 */
	public static function resolve( string $kind, string $name ): string {
		if ( 'dependency' === $kind ) {
			return isset( self::CONTRACTS[ $name ] ) ? $name : '';
		}
		if ( 'entity_collection' === $kind ) {
			foreach ( self::CONTRACTS as $capability => $contract ) {
				if ( in_array( $name, $contract['collections'] ?? array(), true ) ) {
					return $capability;
				}
			}
		}
		return '';
	}

	/**
	 * Whether this kind must materialize even without explicit bindings.
	 *
	 * @param string $kind       Declaration kind.
	 * @param string $capability Resolved capability key.
	 * @return bool
	 */
	public static function requires_provider( string $kind, string $capability ): bool {
		return in_array( $kind, self::CONTRACTS[ $capability ]['required_kinds'] ?? array(), true );
	}
}
