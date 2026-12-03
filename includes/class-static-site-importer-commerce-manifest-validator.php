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
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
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
	public const PRODUCT_SLUG_PATTERN = '/^[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}_]+(?:-[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}_]+)*$/u';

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
			$views[] = array(
				'source_path' => (string) $row['source_path'],
				'selector'    => (string) $row['selector'],
				'bindings'    => $bindings,
			);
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
			$grids[] = array(
				'source_path'   => (string) $row['source_path'],
				'selector'      => (string) $row['selector'],
				'item_template' => $template,
				'items'         => $items,
				'bindings'      => $bindings,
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

	/**
	 * Validate the generated Woo products manifest contract.
	 *
	 * @param mixed $data Decoded JSON data.
	 * @return array{products:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_woo_products_manifest( mixed $data ): array {
		$products   = array();
		$errors     = array();
		$seen_slugs = array();

		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return array(
				'products' => array(),
				'errors'   => array(
					array(
						'path'    => '$',
						'message' => 'products_manifest must be an object with schema_version and products fields.',
					),
				),
			);
		}

		if ( 1 !== (int) ( $data['schema_version'] ?? 0 ) ) {
			$errors[] = array(
				'path'    => '$.schema_version',
				'message' => 'schema_version must be 1.',
			);
		}
		if ( ! isset( $data['products'] ) || ! is_array( $data['products'] ) || ! array_is_list( $data['products'] ) ) {
			$errors[] = array(
				'path'    => '$.products',
				'message' => 'products must be a JSON array.',
			);
			return array(
				'products' => array(),
				'errors'   => $errors,
			);
		}

		foreach ( $data['products'] as $index => $product ) {
			$path_prefix     = '$.products[' . $index . ']';
			$row_error_count = count( $errors );
			if ( ! is_array( $product ) || array_is_list( $product ) ) {
				$errors[] = array(
					'path'    => $path_prefix,
					'message' => 'Product must be an object.',
				);
				continue;
			}

			$name          = self::manifest_string( $product, 'name' );
			$slug          = self::manifest_string( $product, 'slug' );
			$regular_price = self::manifest_string( $product, 'regular_price' );
			$sale_price    = self::manifest_string( $product, 'sale_price', false );
			if ( '' === $name ) {
				$errors[] = array(
					'path'    => $path_prefix . '.name',
					'message' => 'name is required and must be a non-empty string.',
				);
			}
			if ( '' === $slug || ! preg_match( self::PRODUCT_SLUG_PATTERN, $slug ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.slug',
					'message' => 'slug is required and must be a lowercase URL slug.',
				);
			}
			if ( '' !== $slug && isset( $seen_slugs[ $slug ] ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.slug',
					'message' => 'slug must be unique within one product collection.',
				);
			}
			$seen_slugs[ $slug ] = true;
			// A price-on-request product publishes a captured label instead of
			// a price; it is seeded as an unpriced simple product.
			$price_label = '' === $regular_price && ! array_key_exists( 'regular_price', $product ) ? self::manifest_string( $product, 'price_label' ) : '';
			if ( '' === $price_label && ( '' === $regular_price || ! self::is_manifest_price( $regular_price ) ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.regular_price',
					'message' => 'regular_price is required and must be a decimal string such as "19.00", unless the product declares a price_label instead.',
				);
			}
			if ( '' !== $sale_price && ! self::is_manifest_price( $sale_price ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.sale_price',
					'message' => 'sale_price must be a decimal string such as "15.00" when provided.',
				);
			}
			foreach ( array( 'description', 'short_description', 'status', 'stock_status', 'sku', 'sale_price' ) as $field ) {
				if ( array_key_exists( $field, $product ) && ! is_string( $product[ $field ] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.' . $field,
						'message' => $field . ' must be a string when provided.',
					);
				}
			}
			$image = array(
				'src' => '',
				'alt' => '',
			);
			if ( array_key_exists( 'image', $product ) ) {
				$image = self::manifest_product_image( $product['image'] );
				if ( null === $image ) {
					$errors[] = array(
						'path'    => $path_prefix . '.image',
						'message' => 'image must be a string source path, or an { src, alt } object with a non-empty src, when provided.',
					);
					$image    = array(
						'src' => '',
						'alt' => '',
					);
				}
			}
			if ( isset( $product['image_alt'] ) && ! is_string( $product['image_alt'] ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.image_alt',
					'message' => 'image_alt must be a string when provided.',
				);
			} elseif ( '' === $image['alt'] && isset( $product['image_alt'] ) && is_string( $product['image_alt'] ) ) {
				// A sibling `image_alt` field carries alt text for producers that
				// keep `image` a bare source path (e.g. the product-finding bridge).
				$image['alt'] = trim( $product['image_alt'] );
			}
			foreach ( array( 'categories', 'source_selectors', 'tags', 'brands' ) as $field ) {
				if ( ! array_key_exists( $field, $product ) ) {
					continue;
				}
				$values = self::manifest_string_collection( $product[ $field ] );
				if ( null === $values || ( in_array( $field, array( 'tags', 'brands' ), true ) && ! array_is_list( $values ) ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.' . $field,
						'message' => $field . ' must be an array of strings when provided.',
					);
					continue;
				}
				foreach ( $values as $value_index => $value ) {
					if ( '' === trim( $value ) ) {
						$errors[] = array(
							'path'    => $path_prefix . '.' . $field . '[' . $value_index . ']',
							'message' => $field . ' entries must be non-empty strings.',
						);
					}
				}
			}
			// Each category path is a root-to-leaf trail of category names.
			if ( isset( $product['category_paths'] ) ) {
				$paths = is_array( $product['category_paths'] ) && array_is_list( $product['category_paths'] ) ? $product['category_paths'] : null;
				foreach ( $paths ?? array() as $trail ) {
					$names = is_array( $trail ) && array_is_list( $trail ) && ! empty( $trail ) ? self::manifest_string_collection( $trail ) : null;
					if ( null === $names || in_array( '', array_map( 'trim', $names ), true ) ) {
						$paths = null;
						break;
					}
				}
				if ( null === $paths ) {
					$errors[] = array(
						'path'    => $path_prefix . '.category_paths',
						'message' => 'category_paths must be a list of non-empty lists of non-empty category names when provided.',
					);
				}
			}
			// A producer's single shopper-facing `category` joins `categories`.
			if ( isset( $product['category'] ) ) {
				if ( ! is_string( $product['category'] ) || '' === trim( $product['category'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.category',
						'message' => 'category must be a non-empty string when provided.',
					);
				} else {
					$product['categories'] = array_values( array_unique( array_merge( is_array( $product['categories'] ?? null ) ? $product['categories'] : array(), array( trim( $product['category'] ) ) ) ) );
				}
			}
			if ( isset( $product['attributes'] ) ) {
				$attributes = self::manifest_product_attributes( $product['attributes'] );
				if ( null === $attributes ) {
					$errors[] = array(
						'path'    => $path_prefix . '.attributes',
						'message' => 'attributes must be a list of { key, label, value, value_label } objects with non-empty key, label, and value strings when provided.',
					);
				} else {
					$product['attributes'] = $attributes;
				}
			}
			if ( isset( $product['stock_quantity'] ) && ! is_int( $product['stock_quantity'] ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.stock_quantity',
					'message' => 'stock_quantity must be an integer when provided.',
				);
			}

			if ( array_key_exists( 'stock_status', $product ) && ! in_array( $product['stock_status'], array( 'instock', 'outofstock' ), true ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.stock_status',
					'message' => 'stock_status must be instock or outofstock.',
				);
			}
			if ( array_key_exists( 'images', $product ) ) {
				$images = $product['images'];
				if ( ! is_array( $images ) || ! array_is_list( $images ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.images',
						'message' => 'images must be a list of {src, alt} objects.',
					);
				} else {
					foreach ( $images as $entry ) {
						if ( ! is_array( $entry ) || ! is_string( $entry['src'] ?? null ) || '' === trim( $entry['src'] ) || ! is_string( $entry['alt'] ?? null ) ) {
							$errors[] = array(
								'path'    => $path_prefix . '.images',
								'message' => 'images must contain {src, alt} strings with non-empty src.',
							);
						}
					}
					if ( ! empty( $images ) && empty( $errors ) ) {
						$image = $images[0];
					}
				}
			}
			unset( $product['losses'] );
			if ( array_key_exists( 'variants', $product ) ) {
				$variants = self::manifest_product_variants( $product['variants'] );
				if ( null === $variants ) {
					unset( $product['variants'] );
					$product['losses'][] = array(
						'dimension'   => 'product',
						'reason_code' => 'unsupported_control_attribute',
						'attribute'   => 'variants',
					);
				} else {
					$product['variants'] = $variants;
				}
			}
			if ( array_key_exists( 'options', $product ) ) {
				$options = self::manifest_product_options( $product['options'] );
				if ( null === $options ) {
					unset( $product['options'] );
					$product['losses'][] = array(
						'dimension'   => 'product',
						'reason_code' => 'unsupported_control_attribute',
						'attribute'   => 'options',
					);
				} else {
					$product['options'] = $options;
				}
			}

			$summary = array(
				'name'          => $name,
				'slug'          => $slug,
				'regular_price' => $regular_price,
			);
			if ( '' !== $price_label ) {
				$summary['price_label'] = $price_label;
			}
			foreach ( array( 'currency', 'sale_price', 'description', 'short_description', 'categories', 'category_paths', 'attributes', 'status', 'stock_status', 'stock_quantity', 'source_selectors', 'sku', 'source_id', 'images', 'tags', 'brands', 'variants', 'options', 'losses', 'source_page', 'source_path', 'url', 'id', 'whole_page_candidate' ) as $field ) {
				if ( array_key_exists( $field, $product ) ) {
					$summary[ $field ] = $product[ $field ];
				}
			}
			if ( '' !== $image['src'] ) {
				$summary['image'] = $image['src'];
			}
			if ( '' !== $image['alt'] ) {
				$summary['image_alt'] = $image['alt'];
			}
			if ( isset( $product['bindings'] ) ) {
				if ( ! is_array( $product['bindings'] ) || ! array_is_list( $product['bindings'] ) || empty( $product['bindings'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.bindings',
						'message' => 'bindings must be a non-empty list of canonical source-page replacement anchors.',
					);
				} else {
					$bindings = array();
					foreach ( $product['bindings'] as $binding_index => $candidate ) {
						$binding = Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $candidate );
						if ( null === $binding || empty( $binding ) ) {
							$errors[] = array(
								'path'    => $path_prefix . '.bindings[' . $binding_index . ']',
								'message' => 'binding must be a canonical generic/block-binding/v1 source-page replacement anchor.',
							);
							continue;
						}
						$bindings[] = $binding;
					}
					if ( ! empty( $bindings ) ) {
						$summary['bindings'] = $bindings;
					}
				}
			}
			// Older producers carry a URL or a slug, but not a canonical route.
			// A URL at the site root (`/#pricing`) points into the home page,
			// not at a product of its own, so it keeps the slug route.
			$route = self::manifest_string( $product, 'source_route', false );
			if ( '' === $route ) {
				$url_path = parse_url( self::manifest_string( $product, 'url', false ), PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Manifest validation also runs before WordPress loads.
				$route    = is_string( $url_path ) && '' !== trim( $url_path, '/' ) ? $url_path : '/products/' . $slug;
			}
			if ( ! preg_match( '~^/(?!/)[^?#\s]+$~', $route ) && ! preg_match( '~^[a-zA-Z0-9_./-]+$~', $route ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.source_route',
					'message' => 'source_route must be a root-relative path.',
				);
			} else {
				$summary['source_route'] = '/' . trim( $route, '/' );
			}
			if ( count( $errors ) === $row_error_count ) {
				$products[] = $summary;
			}
		}

		return array(
			'products' => $products,
			'errors'   => $errors,
		);
	}

	/**
	 * Read a string field from a decoded manifest object.
	 *
	 * @param array<string,mixed> $data     Manifest object.
	 * @param string              $key      Field key.
	 * @param bool                $required Whether missing fields should return an empty string.
	 * @return string
	 */
	private static function manifest_string( array $data, string $key, bool $required = true ): string {
		if ( ! array_key_exists( $key, $data ) || ! is_string( $data[ $key ] ) ) {
			return '';
		}

		$value = trim( $data[ $key ] );
		return $required || '' !== $value ? $value : '';
	}

	/**
	 * Normalize list or keyed-map string collections from products_manifest.
	 *
	 * @param mixed $value Raw manifest field value.
	 * @return array<int|string,string>|null
	 */
	private static function manifest_string_collection( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$normalized = array();
		foreach ( $value as $key => $entry ) {
			if ( ! is_string( $entry ) ) {
				return null;
			}
			$normalized[ $key ] = $entry;
		}

		return $normalized;
	}

	/**
	 * Normalize priced options atomically: a partly priced option set is never carried.
	 *
	 * @param mixed $value Candidate generic/products/v1 options.
	 * @return array<int,array{key:string,label:string,required:bool,choices:array<int,array<string,mixed>>}>|null Null when malformed.
	 */
	private static function manifest_product_options( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || empty( $value ) ) {
			return null;
		}
		$text    = static fn( array $row, string $field ): string => is_string( $row[ $field ] ?? null ) ? trim( $row[ $field ] ) : '';
		$options = array();
		foreach ( $value as $option ) {
			if ( ! is_array( $option ) || '' === $text( $option, 'key' ) || '' === $text( $option, 'label' ) || ! is_bool( $option['required'] ?? null ) || ! is_array( $option['choices'] ?? null ) || ! array_is_list( $option['choices'] ) || empty( $option['choices'] ) ) {
				return null;
			}
			$choices = array();
			foreach ( $option['choices'] as $choice ) {
				if ( ! is_array( $choice ) || '' === $text( $choice, 'key' ) || '' === $text( $choice, 'label' ) || ! preg_match( '/^-?\d+(?:\.\d+)?$/', $text( $choice, 'price_delta' ) ) || ( array_key_exists( 'default', $choice ) && true !== $choice['default'] ) ) {
					return null;
				}
				$choices[] = array(
					'key'         => $text( $choice, 'key' ),
					'label'       => $text( $choice, 'label' ),
					'price_delta' => $text( $choice, 'price_delta' ),
				) + ( isset( $choice['default'] ) ? array( 'default' => true ) : array() );
			}
			$options[] = array(
				'key'      => $text( $option, 'key' ),
				'label'    => $text( $option, 'label' ),
				'required' => $option['required'],
				'choices'  => $choices,
			);
		}
		return $options;
	}

	/** Normalize variants atomically: partial option sets must never be seeded. */
	private static function manifest_product_variants( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return null;
		}
		$seen = array();
		foreach ( $value as &$variant ) {
			if ( ! is_array( $variant ) || ! is_string( $variant['regular_price'] ?? null ) || ! self::is_manifest_price( $variant['regular_price'] ) || ! in_array( $variant['stock_status'] ?? null, array( 'instock', 'outofstock' ), true ) ) {
				return null;
			}
			foreach ( array( 'sku', 'image', 'sale_price' ) as $field ) {
				if ( array_key_exists( $field, $variant ) && ( ! is_string( $variant[ $field ] ) || ( 'sale_price' === $field && ! self::is_manifest_price( $variant[ $field ] ) ) ) ) {
					return null;
				}
			}
			$attributes = self::manifest_product_attributes( $variant['attributes'] ?? null );
			if ( empty( $attributes ) ) {
				return null;
			}
			$combination = array();
			foreach ( $attributes as $attribute ) {
				$key = $attribute['key'];
				if ( ! preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $key ) || ! preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $attribute['value'] ) || isset( $combination[ $key ] ) ) {
					return null;
				}
				$combination[ $key ] = $attribute['value'];
			}
			ksort( $combination );
			$signature = http_build_query( $combination );
			if ( isset( $seen[ $signature ] ) ) {
				return null;
			}
			$seen[ $signature ]    = true;
			$variant['attributes'] = $attributes;
		}
		return $value;
	}

	/**
	 * Normalize shopper-facing global attribute values.
	 *
	 * @param mixed $value Candidate attribute list.
	 * @return array<int,array{key:string,label:string,value:string,value_label:string}>|null Null when malformed.
	 */
	private static function manifest_product_attributes( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return null;
		}
		$attributes = array();
		foreach ( $value as $attribute ) {
			if ( ! is_array( $attribute ) ) {
				return null;
			}
			$text = array();
			foreach ( array( 'key', 'label', 'value', 'value_label' ) as $field ) {
				// Label and value must be declared; only a declared-but-empty
				// one drops its attribute below.
				$candidate = 'value_label' === $field ? ( $attribute[ $field ] ?? '' ) : ( $attribute[ $field ] ?? null );
				if ( ! is_string( $candidate ) || ( 'key' === $field && '' === trim( $candidate ) ) ) {
					return null;
				}
				$text[ $field ] = trim( $candidate );
			}
			if ( '' === $text['label'] || '' === $text['value'] ) {
				// An attribute without a shopper-facing label or value is left
				// out; its product is kept.
				continue;
			}
			$attributes[] = array(
				'key'         => $text['key'],
				'label'       => $text['label'],
				'value'       => $text['value'],
				'value_label' => '' === $text['value_label'] ? $text['value'] : $text['value_label'],
			);
		}
		return $attributes;
	}

	/**
	 * Check whether a manifest price uses a stable decimal string format.
	 *
	 * @param string $price Price string.
	 * @return bool
	 */
	private static function is_manifest_price( string $price ): bool {
		return 1 === preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]{2})?$/', $price );
	}

	/**
	 * Normalize a manifest product `image` field into its src/alt parts.
	 *
	 * A producer may declare an image as a bare artifact-relative source path
	 * (the current Blocks Engine shape) or as an `{ src, alt }` object (the
	 * shape a producer carrying detected alt text emits). Both are admitted so
	 * the seeder always reads one normalized shape.
	 *
	 * @param mixed $image Raw manifest `image` field.
	 * @return array{src:string,alt:string}|null Null when the field is present but malformed.
	 */
	private static function manifest_product_image( mixed $image ): ?array {
		if ( is_string( $image ) ) {
			return array(
				'src' => trim( $image ),
				'alt' => '',
			);
		}

		if ( is_array( $image ) && ! array_is_list( $image ) ) {
			$src = isset( $image['src'] ) && is_string( $image['src'] ) ? trim( $image['src'] ) : '';
			$alt = isset( $image['alt'] ) && is_string( $image['alt'] ) ? trim( $image['alt'] ) : '';
			return '' === $src ? null : array(
				'src' => $src,
				'alt' => $alt,
			);
		}

		return null;
	}
}
