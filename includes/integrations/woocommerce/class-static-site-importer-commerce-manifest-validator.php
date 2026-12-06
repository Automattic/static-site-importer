<?php
/**
 * Commerce provider manifest validation.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-entity-materializer-registry.php';
}

/**
 * Validates the commerce entity manifests (products, carts, checkouts, order
 * lookups, product grids and product listings) that the entity materializer
 * registry dispatches to.
 */
class Static_Site_Importer_Commerce_Manifest_Validator {
	/**
	 * Product slug grammar: lowercase letters from any script, digits and
	 * underscores, joined by single hyphens. WordPress stores the slug through
	 * sanitize_title(), so Unicode producer slugs seed as native product slugs.
	 */
	/**
	 * Validate a `generic/carts/v1` manifest: each cart view names its source
	 * page and selector and carries exactly its canonical `commerce_cart` anchor.
	 *
	 * @param mixed $data Decoded manifest.
	 * @return array{carts:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_carts_manifest( mixed $data ): array {
		list( $carts, $errors ) = self::validate_commerce_views_manifest( $data, 'carts', 'commerce_cart', 'carts must be a list of cart views.', 'cart view must carry source_path, selector and canonical commerce_cart generic/block-binding/v1 anchors.' );
		return array(
			'carts'  => $carts,
			'errors' => $errors,
		);
	}

	/**
	 * Validate a `generic/checkouts/v1` manifest: each checkout view names its
	 * source page and selector and carries exactly its canonical
	 * `commerce_checkout` anchor.
	 *
	 * @param mixed $data Decoded manifest.
	 * @return array{checkouts:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_checkouts_manifest( mixed $data ): array {
		list( $checkouts, $errors ) = self::validate_commerce_views_manifest( $data, 'checkouts', 'commerce_checkout', 'checkouts must be a list of checkout views.', 'checkout view must carry source_path, selector and canonical commerce_checkout generic/block-binding/v1 anchors.' );
		return array(
			'checkouts' => $checkouts,
			'errors'    => $errors,
		);
	}

	/**
	 * Shared validator for the script-owned commerce views (cart, checkout) one
	 * provider block replaces whole: each view names its source page and
	 * selector and carries only its collection's canonical anchor role.
	 *
	 * @param mixed  $data          Decoded manifest.
	 * @param string $collection    Validated manifest key.
	 * @param string $role          The collection's one canonical binding role.
	 * @param string $shape_message Rejection message for a manifest that is not a list of views.
	 * @param string $row_message   Rejection message for one invalid view row.
	 * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,string>>} Validated views, then validator errors.
	 */
	private static function validate_commerce_views_manifest( mixed $data, string $collection, string $role, string $shape_message, string $row_message ): array {
		$rows   = is_array( $data ) && is_array( $data[ $collection ] ?? null ) && array_is_list( $data[ $collection ] ) ? $data[ $collection ] : null;
		$errors = array();
		$views  = array();
		if ( null === $rows ) {
			return array(
				array(),
				array(
					array(
						'path'    => '$.' . $collection,
						'message' => $shape_message,
					),
				),
			);
		}
		foreach ( $rows as $index => $row ) {
			$path     = '$.' . $collection . '[' . $index . ']';
			$bindings = is_array( $row ) && is_array( $row['bindings'] ?? null ) && array_is_list( $row['bindings'] ) ? array_map( static fn( mixed $binding ): ?array => Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $binding ), $row['bindings'] ) : array();
			$valid    = array() !== $bindings && array() === array_filter( $bindings, static fn( ?array $binding ): bool => empty( $binding ) || $role !== $binding['role'] );
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['source_path'] ?? '' ) ) || '' === trim( (string) ( $row['selector'] ?? '' ) ) || ! $valid ) {
				$errors[] = array(
					'path'    => $path,
					'message' => $row_message,
				);
				continue;
			}
			$view = array(
				'source_path' => (string) $row['source_path'],
				'selector'    => (string) $row['selector'],
				'bindings'    => $bindings,
			);
			// A producer-marked drawer (`site_chrome`) lowers to the provider's
			// drawer surface wherever it is compiled; see surface_binding_block_markup().
			if ( Static_Site_Importer_Entity_Materializer_Registry::SITE_CHROME_PLACEMENT === ( $row['placement'] ?? null ) ) {
				$view['placement'] = Static_Site_Importer_Entity_Materializer_Registry::SITE_CHROME_PLACEMENT;
			}
			$views[] = $view;
		}
		return array( $views, $errors );
	}

	/**
	 * Validate a `generic/order-lookups/v1` manifest: each order-lookup form
	 * names its source page and selector, its order and email fields plus submit
	 * label, and carries exactly its canonical `order_lookup` anchor. The form
	 * fallback reconciliation metadata a producer stamps on the entity is kept so
	 * its completed binding receipt proves which source form fallback it replaced.
	 *
	 * @param mixed $data Decoded manifest.
	 * @return array{order_lookups:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_order_lookups_manifest( mixed $data ): array {
		$rows   = is_array( $data ) && is_array( $data['order_lookups'] ?? null ) && array_is_list( $data['order_lookups'] ) ? $data['order_lookups'] : null;
		$errors = array();
		$forms  = array();
		if ( null === $rows ) {
			return array(
				'order_lookups' => array(),
				'errors'        => array(
					array(
						'path'    => '$.order_lookups',
						'message' => 'order_lookups must be a list of order-lookup forms.',
					),
				),
			);
		}
		foreach ( $rows as $index => $row ) {
			$path     = '$.order_lookups[' . $index . ']';
			$bindings = is_array( $row ) && is_array( $row['bindings'] ?? null ) && array_is_list( $row['bindings'] ) ? array_map( static fn( mixed $binding ): ?array => Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $binding ), $row['bindings'] ) : array();
			$fields   = is_array( $row ) && is_array( $row['fields'] ?? null ) ? $row['fields'] : array();
			$valid    = 1 === count( $bindings ) && ! empty( $bindings[0] ) && 'order_lookup' === $bindings[0]['role'];
			foreach ( array( 'order', 'email' ) as $field_key ) {
				$field = is_array( $fields[ $field_key ] ?? null ) ? $fields[ $field_key ] : null;
				$valid = $valid && null !== $field && is_string( $field['label'] ?? null ) && '' !== trim( $field['label'] ) && ( ! isset( $field['placeholder'] ) || is_string( $field['placeholder'] ) );
			}
			$valid = $valid && '' !== trim( (string) ( $row['submit_label'] ?? '' ) );
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['source_path'] ?? '' ) ) || '' === trim( (string) ( $row['selector'] ?? '' ) ) || ! $valid ) {
				$errors[] = array(
					'path'    => $path,
					'message' => 'order-lookup form must carry source_path, selector, labelled order and email fields, a submit label and one canonical order_lookup generic/block-binding/v1 anchor.',
				);
				continue;
			}
			$form = array(
				'source_path'  => (string) $row['source_path'],
				'selector'     => (string) $row['selector'],
				'fields'       => array(
					'order' => array_filter( array_intersect_key( $fields['order'], array_flip( array( 'label', 'placeholder' ) ) ), 'is_string' ),
					'email' => array_filter( array_intersect_key( $fields['email'], array_flip( array( 'label', 'placeholder' ) ) ), 'is_string' ),
				),
				'submit_label' => (string) $row['submit_label'],
				'bindings'     => $bindings,
			);
			// A producer that stamps the replaced form fallback onto the entity keeps
			// that metadata through validation: the identity names the fallback and
			// the captured form facts hash it, the way form entities carry them.
			if ( isset( $row['form'] ) && is_array( $row['form'] ) ) {
				$form['form'] = $row['form'];
			}
			if ( isset( $row['controls'] ) && is_array( $row['controls'] ) ) {
				$form['controls'] = array_values( array_filter( $row['controls'], 'is_array' ) );
			}
			$fallback_identity = $row['fallback_identity'] ?? $row['source_fallback_identity'] ?? $row['fallback_reconciliation_identity'] ?? '';
			if ( is_string( $fallback_identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $fallback_identity ) ) {
				$form['fallback_identity'] = $fallback_identity;
			}
			$replaced = Static_Site_Importer_Entity_Materializer_Registry::replaced_fallback_identities( $row );
			if ( array() !== $replaced ) {
				$form['replaced_fallback_identities'] = $replaced;
			}
			$forms[] = $form;
		}
		return array(
			'order_lookups' => $forms,
			'errors'        => $errors,
		);
	}

	/**
	 * Validate a producer product-grid manifest: each grid names its products,
	 * one card's block markup with the slots that vary per product, and one
	 * canonical `commerce_product_grid` anchor.
	 *
	 * @return array{product_grids:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_product_grids_manifest( mixed $data ): array {
		$rows   = is_array( $data ) && is_array( $data['product_grids'] ?? null ) && array_is_list( $data['product_grids'] ) ? $data['product_grids'] : null;
		$errors = array();
		$grids  = array();
		if ( null === $rows ) {
			return array(
				'product_grids' => array(),
				'errors'        => array(
					array(
						'path'    => '$.product_grids',
						'message' => 'product_grids must be a list of product grids.',
					),
				),
			);
		}
		foreach ( $rows as $index => $row ) {
			$path     = '$.product_grids[' . $index . ']';
			$template = is_array( $row ) && is_array( $row['item_template'] ?? null ) ? $row['item_template'] : array();
			$bindings = is_array( $row ) && is_array( $row['bindings'] ?? null ) && array_is_list( $row['bindings'] ) ? array_map( static fn( mixed $binding ): ?array => Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $binding ), $row['bindings'] ) : array();
			$slots    = is_array( $template['slots'] ?? null ) && array_is_list( $template['slots'] ) ? $template['slots'] : array();
			$items    = is_array( $row ) && is_array( $row['items'] ?? null ) && array_is_list( $row['items'] ) ? $row['items'] : array();
			$anchored = 1 === count( $bindings ) && ! empty( $bindings[0] ) && 'commerce_product_grid' === $bindings[0]['role'];
			// An empty collection declares its empty-state region with no
			// items and no card template.
			$empty = is_array( $row ) && array() === ( $row['items'] ?? null ) && ! isset( $row['item_template'] );
			$valid = $anchored && ( $empty || ( 'generic/collection-item-template/v1' === ( $template['schema'] ?? null ) && is_string( $template['block_markup'] ?? null ) && '' !== trim( $template['block_markup'] )
				&& array() !== $slots && array() === array_filter( $slots, static fn( mixed $slot ): bool => ! is_array( $slot ) || ! is_string( $slot['id'] ?? null ) || ! is_string( $slot['role'] ?? null ) || ! is_array( $slot['path'] ?? null ) || ! array_is_list( $slot['path'] ) || array() !== array_filter( $slot['path'], static fn( mixed $step ): bool => ! is_int( $step ) || $step < 0 ) )
				&& array() !== $items && array() === array_filter( $items, static fn( mixed $item ): bool => ! is_array( $item ) || ! is_string( $item['product'] ?? null ) || '' === trim( $item['product'] ) || ( isset( $item['slots'] ) && ! is_array( $item['slots'] ) ) ) ) );
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['source_path'] ?? '' ) ) || '' === trim( (string) ( $row['selector'] ?? '' ) ) || ! $valid ) {
				$errors[] = array(
					'path'    => $path,
					'message' => 'product grid must carry source_path, selector, one canonical commerce_product_grid anchor, and either products with a generic/collection-item-template/v1 item template or an empty item list.',
				);
				continue;
			}
			$layout       = $row['collection_layout'] ?? null;
			$expected     = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryPresentation::COLLECTION_WRAPPERS;
			$classes      = $layout['wrapper_classes'] ?? null;
			$valid_layout = 'contents' === ( $layout['wrapper_display'] ?? null ) && is_array( $classes )
				&& array() === array_diff_key( $expected, $classes ) && array_replace( $expected, $classes ) === $expected;
			$grids[]      = array(
				'source_path'       => (string) $row['source_path'],
				'selector'          => (string) $row['selector'],
				'item_template'     => $template,
				'collection_layout' => $valid_layout ? $layout : array(),
				'items'             => $items,
				'bindings'          => $bindings,
			);
		}
		return array(
			'product_grids' => $grids,
			'errors'        => $errors,
		);
	}

	/**
	 * Validate `generic/product-listings/v1` store listings: a listing region,
	 * the grid it lists, and its filter, sort and count controls, each control
	 * anchored on its own source block.
	 *
	 * @return array{product_listings:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_product_listings_manifest( mixed $data ): array {
		$rows     = is_array( $data ) && is_array( $data['product_listings'] ?? null ) && array_is_list( $data['product_listings'] ) ? $data['product_listings'] : null;
		$errors   = array();
		$listings = array();
		if ( null === $rows ) {
			return array(
				'product_listings' => array(),
				'errors'           => array(
					array(
						'path'    => '$.product_listings',
						'message' => 'product_listings must be a list of product listings.',
					),
				),
			);
		}
		foreach ( $rows as $index => $row ) {
			$controls = is_array( $row ) && is_array( $row['controls'] ?? null ) && array_is_list( $row['controls'] ) ? $row['controls'] : array();
			$bindings = is_array( $row ) && is_array( $row['bindings'] ?? null ) && array_is_list( $row['bindings'] ) ? array_map( static fn( mixed $binding ): ?array => Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $binding ), $row['bindings'] ) : array();
			$ids      = array();
			foreach ( $controls as $control ) {
				$ids[] = is_array( $control ) && is_string( $control['id'] ?? null ) && is_string( $control['kind'] ?? null ) ? $control['id'] : '';
			}
			$regions = 0;
			$valid   = array() !== $bindings && ! in_array( '', $ids, true ) && count( $ids ) === count( array_unique( $ids ) );
			foreach ( $valid ? $bindings : array() as $binding ) {
				$regions += 'commerce_listing' === ( $binding['role'] ?? '' ) ? 1 : 0;
				$valid    = $valid && ! empty( $binding ) && ( 'commerce_listing' === $binding['role'] || ( 'commerce_listing_control' === $binding['role'] && in_array( $binding['control'] ?? '', $ids, true ) ) );
			}
			if ( ! is_array( $row ) || ! $valid || 1 !== $regions || '' === trim( (string) ( $row['source_path'] ?? '' ) ) || '' === trim( (string) ( $row['selector'] ?? '' ) ) || '' === trim( (string) ( $row['grid_selector'] ?? '' ) ) ) {
				$errors[] = array(
					'path'    => '$.product_listings[' . $index . ']',
					'message' => 'product listing must carry source_path, selector, grid_selector, controls with unique ids and kinds, one commerce_listing anchor and commerce_listing_control anchors naming those controls.',
				);
				continue;
			}
			$listings[] = array(
				'source_path'   => (string) $row['source_path'],
				'selector'      => (string) $row['selector'],
				'grid_selector' => (string) $row['grid_selector'],
				'controls'      => $controls,
				'bindings'      => $bindings,
			);
		}
		return array(
			'product_listings' => $listings,
			'errors'           => $errors,
		);
	}
}
