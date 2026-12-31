<?php
/**
 * WooCommerce product loop for a producer-declared product grid.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-static-site-importer-product-grid-runtime.php';
require_once __DIR__ . '/class-static-site-importer-product-field-blocks.php';
require_once __DIR__ . '/class-static-site-importer-woo-product-seeder.php';

/**
 * Replaces each `generic/product-grids/v1` grid with a WooCommerce product
 * loop that repeats the imported card.
 *
 * The producer describes the card as an item template: one card's block
 * markup, the slots that differ per product, and each product's slot values.
 * The loop is `woocommerce/product-collection` over the seeded products, and
 * its `product-template` is that card:
 *
 * - the `name` slot becomes `core/post-title` and the `price` slot becomes
 *   `woocommerce/product-price`, each keeping the source block's own classes
 *   and styles, so both show live product data in the editor and front end;
 * - the `description` slot shows the product's live description;
 * - the `add_to_cart` slot keeps the source control and wires it to
 *   WooCommerce's AJAX add-to-cart;
 * - every other slot shows what the source showed for the current product: the
 *   template block filled with live values when that reproduces it, otherwise
 *   the product's own source block with the owner's design edits applied.
 *
 * The source grid wrapper stays, minus the attributes its script used to
 * redraw the cards. The plan supplies transport classes and CSS for the native
 * collection wrappers; the runtime fills the live card slots. Products are seeded by the product
 * adapter; this adapter writes nothing.
 */
final class Static_Site_Importer_Woo_Product_Grid_Materializer {
	/**
	 * Describe the grid adapter.
	 *
	 * @return array<string,mixed> Adapter contract.
	 */
	public static function adapter(): array {
		return array(
			'id'                       => 'woocommerce_product_grid',
			'entity_type'              => 'product_grid',
			'entity_collection'        => 'product_grids',
			'rejected_rows_degrade'    => true,
			'capability'               => 'shop',
			'provider'                 => 'woocommerce',
			'runtime_features'         => array( 'commerce' ),
			'runtime'                  => array(
				'class'     => Static_Site_Importer_Product_Grid_Runtime::class,
				'companion' => array(
					'feature' => 'commerce',
					'order'   => 30,
					'files'   => array(
						'includes/product-grid-runtime.php' => array(
							'source'   => __DIR__ . '/class-static-site-importer-product-grid-runtime.php',
							'classes'  => array( Static_Site_Importer_Product_Grid_Runtime::class => '_Product_Grid_Runtime' ),
							'register' => '_Product_Grid_Runtime',
						),
					),
				),
			),
			'label'                    => 'WooCommerce product grid',
			'waiver_arg'               => 'allow_missing_woocommerce',
			'validator'                => array( 'Static_Site_Importer_Commerce_Manifest_Validator', 'validate_product_grids_manifest' ),
			'materializer'             => array( self::class, 'materialize' ),
			'rollback_callback'        => array( self::class, 'rollback' ),
			'binding_callback'         => array( self::class, 'binding_block_markup' ),
			'classic_binding_callback' => array( self::class, 'binding_classic_render' ),
			'binding_receipt_callback' => array( self::class, 'decorate_binding_receipt' ),
			'report_callback'          => array( self::class, 'new_report' ),
			'dependencies'             => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'woocommerce',
					'plugin_file'           => 'woocommerce/woocommerce.php',
					'availability_callback' => array( self::class, 'woocommerce_available' ),
					'missing_apis'          => array( 'WC_Product' ),
				),
			),
		);
	}

	/** Whether WooCommerce's product API is available. */
	public static function woocommerce_available(): bool {
		return class_exists( 'WC_Product' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * Initialize a report.
	 *
	 * @param string $status Initial status.
	 * @return array<string,mixed> Report.
	 */
	public static function new_report( string $status = 'skipped' ): array {
		return array(
			'status'        => $status,
			'reason'        => '',
			'counts'        => array(
				'mapped'  => 0,
				'skipped' => 0,
				'error'   => 0,
			),
			'product_grids' => array(),
			'rollback'      => array( 'menu_order' => array() ),
		);
	}

	/**
	 * Map every grid whose script hooks can be retired; skip the rest so their
	 * cards keep the per-product controls.
	 *
	 * @param array<string,mixed> $manifest Validated manifest.
	 * @param array<string,mixed> $args Import options.
	 * @return array<string,mixed> Report.
	 */
	public static function materialize( array $manifest, array $args = array() ): array {
		unset( $args );
		$grids     = is_array( $manifest['product_grids'] ?? null ) ? array_values( array_filter( $manifest['product_grids'], 'is_array' ) ) : array();
		$available = self::woocommerce_available();
		$report    = self::new_report( empty( $grids ) || ! $available ? 'skipped' : 'completed' );
		if ( empty( $grids ) ) {
			$report['reason'] = 'empty_validated_manifest';
			return $report;
		}
		if ( ! $available ) {
			$report['reason'] = 'woocommerce_inactive';
		}
		$largest = null;
		foreach ( $grids as $grid ) {
			$reason = $available ? '' : 'woocommerce_inactive';
			if ( '' === $reason && null === self::retirable_hooks( $grid['bindings'][0]['superseded_runtime_selectors'] ?? array() ) ) {
				$reason = 'runtime_hook_not_retirable';
			}
			$status                    = '' === $reason ? 'mapped' : 'skipped';
			$report['product_grids'][] = array_filter(
				array(
					'source_path' => (string) ( $grid['source_path'] ?? '' ),
					'selector'    => (string) ( $grid['selector'] ?? '' ),
					'status'      => $status,
					'reason'      => $reason,
				),
				static fn( string $value ): bool => '' !== $value
			);
			++$report['counts'][ $status ];
			if ( 'mapped' === $status && ( null === $largest || count( $grid['items'] ?? array() ) > count( $largest['items'] ?? array() ) ) ) {
				$largest = $grid;
			}
		}
		// The largest grid becomes the shop archive, which WooCommerce sorts by
		// menu order, then title. A listing that already ordered the catalog wins.
		if ( null !== $largest && ! self::has_ordered_products( $largest ) ) {
			$report['rollback']['menu_order'] = Static_Site_Importer_Woo_Product_Listing_Materializer::apply_source_order( $largest );
		}
		return $report;
	}

	/**
	 * Whether any product of a grid already has a catalog position.
	 *
	 * @param array<string,mixed> $grid Grid entity.
	 */
	private static function has_ordered_products( array $grid ): bool {
		foreach ( is_array( $grid['items'] ?? null ) ? $grid['items'] : array() as $item ) {
			$slug    = is_array( $item ) ? sanitize_title( (string) ( $item['product'] ?? '' ) ) : '';
			$product = '' === $slug ? null : get_page_by_path( $slug, OBJECT, 'product' );
			if ( $product instanceof WP_Post && 0 !== (int) $product->menu_order ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Restore product ordering; the loop itself created nothing.
	 *
	 * @param array<string,mixed> $report Import report.
	 * @return array<string,mixed> Rollback status.
	 */
	public static function rollback( array $report ): array {
		$failures = Static_Site_Importer_Woo_Product_Listing_Materializer::restore_order( $report );
		return array() === $failures ? array( 'status' => 'rolled_back' ) : array(
			'status'   => 'partial',
			'failures' => $failures,
		);
	}

	/**
	 * Carry the grid's size, which decides the page the shop archive shows.
	 *
	 * @param array<string,mixed> $record Binding receipt.
	 * @param array<string,mixed> $entity Grid entity.
	 * @return array<string,mixed> Binding receipt.
	 */
	public static function decorate_binding_receipt( array $record, array $entity ): array {
		$record['archive_product_count'] = count( is_array( $entity['items'] ?? null ) ? $entity['items'] : array() );
		return $record;
	}

	/**
	 * Render a mapped grid binding.
	 *
	 * @param array<string,mixed> $entity Grid entity.
	 * @param array<string,mixed> $result Mapping result.
	 */
	public static function binding_block_markup( array $entity, array $result ): string {
		return 'mapped' === ( $result['status'] ?? '' ) ? self::grid_block_markup( $entity ) : '';
	}

	/**
	 * Classic themes render products through WooCommerce's products shortcode.
	 *
	 * @param array<string,mixed> $entity Grid entity.
	 * @param array<string,mixed> $result Mapping result.
	 * @return array<string,mixed> Shortcode binding.
	 */
	public static function binding_classic_render( array $entity, array $result ): array {
		$ids = 'mapped' === ( $result['status'] ?? '' ) ? array_keys( self::product_ids( $entity ) ) : array();
		return empty( $ids ) ? array() : array(
			'kind'    => 'shortcode',
			'content' => '[products ids="' . implode( ',', $ids ) . '" orderby="post__in" limit="' . count( $ids ) . '"]',
		);
	}

	/**
	 * The attribute names a grid's runtime selectors hook on, or null when a
	 * selector is not an attribute (`[name]`, `[name=value]`) or id (`#id`)
	 * selector and so cannot be retired without touching the design's classes.
	 *
	 * @param mixed $selectors Superseded runtime selectors.
	 * @return array<string,string|null>|null Attribute name => id value for `#id`, else null.
	 */
	public static function retirable_hooks( mixed $selectors ): ?array {
		$hooks = array();
		foreach ( is_array( $selectors ) ? $selectors : array() as $selector ) {
			$selector = trim( (string) $selector );
			if ( 1 === preg_match( '/^\[([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:[~|^$*]?=[^\]]*)?\]$/', $selector, $match ) ) {
				$hooks[ strtolower( $match[1] ) ] = null;
			} elseif ( 1 === preg_match( '/^#([-a-zA-Z0-9_]+)$/', $selector, $match ) ) {
				$hooks['id'] = $match[1];
			} else {
				return null;
			}
		}
		return $hooks;
	}

	/**
	 * Seeded product ids for the grid's items, in source order.
	 *
	 * @param array<string,mixed> $entity Grid entity.
	 * @return array<int,array<string,mixed>> Product id => that item's slot values.
	 */
	public static function product_ids( array $entity ): array {
		$ids = array();
		foreach ( is_array( $entity['items'] ?? null ) ? $entity['items'] : array() as $item ) {
			$slug = is_array( $item ) ? sanitize_title( (string) ( $item['product'] ?? '' ) ) : '';
			$post = '' !== $slug ? get_page_by_path( $slug, OBJECT, 'product' ) : null;
			if ( $post instanceof WP_Post && ! isset( $ids[ $post->ID ] ) ) {
				$ids[ $post->ID ] = is_array( $item['slots'] ?? null ) ? $item['slots'] : array();
			}
		}
		return $ids;
	}

	/**
	 * The grid wrapper around a product loop of the template card.
	 *
	 * @param array<string,mixed> $entity Grid entity.
	 */
	public static function grid_block_markup( array $entity ): string {
		$items = self::product_ids( $entity );
		$card  = self::card_markup( $entity, $items );
		$loop  = '' === $card ? null : self::single_block(
			Static_Site_Importer_Woo_Product_Seeder::product_collection_block_markup(
				array_keys( $items ),
				max( 1, min( 6, count( $items ) ) ),
				abs( crc32( (string) ( $entity['source_path'] ?? '' ) . "\n" . (string) ( $entity['selector'] ?? '' ) ) ) % 1000000,
				$card,
				$entity['collection_layout']['wrapper_classes'] ?? array()
			)
		);
		return null === $loop ? '' : self::grid_around( $entity, $loop );
	}

	/**
	 * The grid wrapper, retired from its script, around the template card
	 * repeated by the product collection it sits in, such as a store
	 * listing's archive collection.
	 *
	 * @param array<string,mixed> $entity Grid entity.
	 */
	public static function inherited_grid_block_markup( array $entity ): string {
		$items = self::product_ids( $entity );
		// Pool a product's card from another adopted listing only when every
		// class it renders already appears in this grid's own cards, so the
		// stylesheets loaded for the archive's source page style it.
		$covered = array();
		foreach ( $items as $values ) {
			foreach ( $values as $value ) {
				$covered += array_flip( self::rendered_classes( (string) ( $value['markup'] ?? '' ) ) );
			}
		}
		$template = $entity['item_template'] ?? array();
		foreach ( empty( $covered ) ? array() : ( $entity['captured_grids'] ?? array() ) as $grid ) {
			foreach ( self::product_ids( $grid ) as $id => $values ) {
				foreach ( $template['slots'] ?? array() as $slot ) {
					foreach ( $grid['item_template']['slots'] ?? array() as $candidate ) {
						if ( $slot['path'] !== $candidate['path'] || $slot['role'] !== $candidate['role'] || isset( $items[ $id ][ $slot['id'] ] ) ) {
							continue;
						}
						$value   = $values[ $candidate['id'] ] ?? array();
						$classes = self::rendered_classes( (string) ( $value['markup'] ?? '' ) );
						if ( ! empty( $classes ) && empty( array_diff_key( array_flip( $classes ), $covered ) ) ) {
							$items[ $id ][ $slot['id'] ] = $value;
						}
					}
				}
			}
		}
		$card = self::card_markup( $entity, $items );
		return '' === $card ? '' : self::grid_around( $entity, self::single_block( Static_Site_Importer_Woo_Product_Seeder::product_template_markup( $card, $entity['collection_layout']['wrapper_classes'] ?? array() ) ) );
	}

	/**
	 * Class tokens a serialized single block renders, or none when it renders nothing.
	 *
	 * @param string $markup Serialized block.
	 * @return array<int,string> Class tokens.
	 */
	private static function rendered_classes( string $markup ): array {
		$block = self::single_block( $markup );
		$html  = null === $block ? '' : render_block( $block );
		if ( '' === trim( $html ) ) {
			return array();
		}
		$tags    = new WP_HTML_Tag_Processor( $html );
		$classes = array();
		while ( $tags->next_tag() ) {
			foreach ( $tags->class_list() as $class ) {
				$classes[] = $class;
			}
		}
		return array_values( array_unique( $classes ) );
	}

	/**
	 * The template card with its slots filled, or '' when no seeded product
	 * or slot path resolves.
	 *
	 * @param array<string,mixed>            $entity Grid entity.
	 * @param array<int,array<string,mixed>> $items Product id => slot values.
	 */
	private static function card_markup( array $entity, array $items ): string {
		$template = is_array( $entity['item_template'] ?? null ) ? $entity['item_template'] : array();
		$card     = self::single_block( (string) ( $template['block_markup'] ?? '' ) );
		if ( empty( $items ) || null === $card ) {
			return '';
		}
		$source_card = serialize_block( $card );
		$source_name = '';
		foreach ( $template['slots'] ?? array() as $source_slot ) {
			if ( 'name' !== ( $source_slot['role'] ?? '' ) ) {
				continue;
			}
			$name_node = $card;
			foreach ( $source_slot['path'] ?? array() as $index ) {
				$name_node = $name_node['innerBlocks'][ $index ] ?? array();
			}
			if ( ! empty( $name_node ) ) {
				$source_name = trim( html_entity_decode( wp_strip_all_tags( serialize_block( $name_node ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
		}
		// A shared badge alone cannot identify the template product. Compare
		// all captured slots before selecting the source card's product.
		$template_id = 0;
		$best_score  = -1;
		foreach ( $items as $product_id => $values ) {
			$score = 0;
			foreach ( $template['slots'] ?? array() as $source_slot ) {
				$captured = $values[ $source_slot['id'] ?? '' ]['markup'] ?? '';
				if ( '' === $captured ) {
					continue;
				}
				$source_node = $card;
				foreach ( $source_slot['path'] ?? array() as $index ) {
					$source_node = $source_node['innerBlocks'][ $index ] ?? array();
				}
				if ( self::single_block( $captured ) === $source_node ) {
					++$score;
				}
			}
			if ( $score > $best_score ) {
				$best_score  = $score;
				$template_id = $product_id;
			}
		}
		unset( $card['attrs']['metadata']['name'] );
		foreach ( is_array( $template['slots'] ?? null ) ? $template['slots'] : array() as $slot ) {
			if ( ! is_array( $slot ) || ! is_array( $slot['path'] ?? null ) || ! self::fill_slot( $card, $slot['path'], $slot, $items, $source_card, $source_name, $template_id ) ) {
				return '';
			}
		}
		self::mark_card_images( $card );
		return serialize_block( self::as_item_content( $card ) );
	}

	/**
	 * Save a source list-item card as the content of WooCommerce's own `li`.
	 *
	 * The product template prints an `li` around every card. A second `li`
	 * directly inside it is invalid: the browser closes the first one, and the
	 * card becomes a child of WooCommerce's list, whose `> li` rules then set
	 * its width and margin. The card keeps its classes, including the plan's
	 * source-tag marker that carries the source's `li` rules.
	 *
	 * @param array<string,mixed> $card Parsed card block.
	 * @return array<string,mixed> Card block whose element may sit in an `li`.
	 */
	private static function as_item_content( array $card ): array {
		$last = count( $card['innerContent'] ) - 1;
		if ( 'core/group' !== $card['blockName'] || 'li' !== ( $card['attrs']['tagName'] ?? '' ) || ! is_string( $card['innerContent'][0] ?? null ) || ! is_string( $card['innerContent'][ $last ] ) ) {
			return $card;
		}
		// `div` is the group block's default element, so it is not an attribute.
		unset( $card['attrs']['tagName'] );
		$card['innerContent'][0]       = (string) preg_replace( '/^(\s*<)li(?=[\s>])/i', '${1}div', $card['innerContent'][0] );
		$card['innerContent'][ $last ] = (string) preg_replace( '/<\/li>(\s*)$/i', '</div>${1}', $card['innerContent'][ $last ] );
		$card['innerHTML']             = implode( '', array_filter( $card['innerContent'], 'is_string' ) );
		return $card;
	}

	/** Scope link-box sizing to native images inside imported cards. */
	private static function mark_card_images( array &$block ): void {
		if ( 'woocommerce/product-image' === $block['blockName'] ) {
			$block['attrs']['className'] = trim( ( $block['attrs']['className'] ?? '' ) . ' ' . Static_Site_Importer_Product_Grid_Runtime::CARD_CLASS );
		}
		foreach ( $block['innerBlocks'] as &$child ) {
			self::mark_card_images( $child );
		}
	}

	/**
	 * The source grid element, minus its script hooks, around one inner block.
	 *
	 * @param array<string,mixed>      $entity Grid entity.
	 * @param array<string,mixed>|null $inner Inner block.
	 */
	private static function grid_around( array $entity, ?array $inner ): string {
		$binding = is_array( $entity['bindings'][0] ?? null ) ? $entity['bindings'][0] : array();
		$hooks   = self::retirable_hooks( $binding['superseded_runtime_selectors'] ?? array() );
		$grid    = self::single_block( (string) ( $binding['search_block_markup'] ?? '' ) );
		if ( null === $inner || null === $hooks || null === $grid || 1 === count( $grid['innerContent'] ) || ! is_string( $grid['innerContent'][0] ) ) {
			return '';
		}
		$grid = self::without_hooks( $grid, $hooks );
		$open = (string) ( $grid['innerContent'][0] ?? '' );
		$tail = (string) ( $grid['innerContent'][ count( $grid['innerContent'] ) - 1 ] ?? '' );

		$grid['innerBlocks']  = array( $inner );
		$grid['innerContent'] = array( $open, null, $tail );
		$grid['innerHTML']    = $open . $tail;
		return serialize_block( $grid );
	}

	/**
	 * Turn the template block at `$path` into its slot.
	 *
	 * @param array<string,mixed>            $block Template block.
	 * @param array<int,mixed>               $path Inner-block indexes.
	 * @param array<string,mixed>            $slot Slot definition.
	 * @param array<int,array<string,mixed>> $items Product id => slot values.
	 * @param string                         $source_card Original card markup.
	 * @param string                         $source_name Name shown in the card.
	 * @param int                            $template_id Product matched across the whole card.
	 */
	private static function fill_slot( array &$block, array $path, array $slot, array $items, string $source_card = '', string $source_name = '', int $template_id = 0 ): bool {
		$node   = &$block;
		$linked = false;
		foreach ( $path as $index ) {
			if ( ! is_int( $index ) || ! isset( $node['innerBlocks'][ $index ] ) ) {
				return false;
			}
			$linked = $linked || self::opens_anchor( $node );
			$node   = &$node['innerBlocks'][ $index ];
		}
		$role        = (string) ( $slot['role'] ?? 'field' );
		$replacement = Static_Site_Importer_Product_Field_Blocks::field( $node, $role, true );
		if ( null !== $replacement ) {
			// Anchors cannot nest: inside a card that already links to the
			// product, a linking field would split the card apart.
			if ( $linked && array_key_exists( 'isLink', $replacement['attrs'] ?? array() ) ) {
				$replacement['attrs']['isLink'] = false;
			}
			if ( 'woocommerce/product-image' === $replacement['blockName'] && ! isset( $replacement['attrs']['aspectRatio'] ) ) {
				$ratio = self::shared_image_ratio( array_column( array_column( $items, (string) ( $slot['id'] ?? '' ) ), 'markup' ) );
				if ( '' !== $ratio ) {
					$replacement['attrs']['aspectRatio'] = $ratio;
					$replacement['attrs']['scale']       = 'contain';
				}
			}
			$shape = 'woocommerce/product-image' === $replacement['blockName'] && 'cover' === ( $replacement['attrs']['scale'] ?? '' ) ? self::cut_photo_shape( array_keys( $items ) ) : '';
			if ( '' !== $shape ) {
				$replacement['attrs']['metadata']['staticSiteImporterFieldPresentation'] = array_filter(
					array(
						'photoShape'   => $shape,
						'photoDevices' => self::device_photo_sizes( array_map( static fn( array $values ): string => (string) ( $values[ $slot['id'] ?? '' ]['markup'] ?? '' ), $items ) ),
					)
				);
			}
			$node = $replacement;
			return true;
		}
		$marker = array( 'role' => in_array( $role, array( 'description', 'add_to_cart' ), true ) ? $role : 'field' );
		if ( 'field' === $marker['role'] ) {
			$id                 = (string) ( $slot['id'] ?? '' );
			$marker['optional'] = ! empty( $slot['optional'] );
			$marker['values']   = array();
			foreach ( $items as $product_id => $values ) {
				$markup = is_array( $values[ $id ] ?? null ) ? (string) ( $values[ $id ]['markup'] ?? '' ) : '';
				if ( '' !== $markup ) {
					$marker['values'][ (string) $product_id ] = $markup;
				}
			}
			// Match the actual template slot when called without the whole card.
			$source_markup = serialize_block( $node );
			if ( ! $template_id ) {
				foreach ( $marker['values'] as $product_id => $markup ) {
					if ( $markup === $source_markup || self::single_block( $markup ) === $node ) {
						$template_id = (int) $product_id;
						break;
					}
				}
			}
			if ( $template_id ) {
				$marker['template'] = Static_Site_Importer_Product_Grid_Runtime::template_values( $template_id, '' !== $source_card ? $source_card : $source_markup, '' !== $source_card ? 'field' : $role );
				if ( '' !== $source_name ) {
					$marker['template']['name'] = $source_name;
				}
				if ( ! $marker['optional'] && self::is_live( $source_markup, $marker['template'], $marker['values'] ) ) {
					$marker['values'] = array();
				}
			}
		}
		// The control's own words can name the template product ("Add Mug to bag").
		if ( 'add_to_cart' === $marker['role'] && $template_id ) {
			$product            = function_exists( 'wc_get_product' ) ? wc_get_product( $template_id ) : null;
			$marker['template'] = array(
				'product_id' => $template_id,
				'name'       => '' === $source_name && $product instanceof WC_Product ? $product->get_name() : $source_name,
				'price'      => $product instanceof WC_Product ? $product->get_price() : '',
			);
		}
		$node['attrs']['metadata'][ Static_Site_Importer_Product_Grid_Runtime::SLOT_KEY ] = $marker;
		return true;
	}

	/**
	 * Whether the template block, filled from each live product, is exactly
	 * what the source showed for it. Such a slot saves no copy per product, so
	 * it follows both the owner's edits and later catalog changes. One product
	 * cannot tell a live value from fixed text.
	 *
	 * @param string              $source   Template slot markup.
	 * @param array<string,mixed> $template Recorded template values.
	 * @param array<array-key,string> $values Product id => captured markup.
	 */
	private static function is_live( string $source, array $template, array $values ): bool {
		if ( count( $values ) < 2 || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}
		foreach ( $values as $product_id => $markup ) {
			$product = wc_get_product( (int) $product_id );
			$block   = self::single_block( $markup );
			if ( ! $product instanceof WC_Product || null === $block || Static_Site_Importer_Product_Grid_Runtime::render_live( $source, $template, $product ) !== serialize_block( $block ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The one ratio every captured card image was drawn at, or ''.
	 *
	 * A store that pads each card image to one canvas needs no crop in its CSS:
	 * the images stand at their natural height and still line up. WooCommerce
	 * draws the product's own image instead, often the unpadded rendition from
	 * the product page, so the shared shape has to be stated on the block. One
	 * card proves nothing about its siblings, and an image the source sized or
	 * cropped itself already carries its own box.
	 *
	 * @param array<int,mixed> $markups Captured image markup per product.
	 * @return string CSS ratio such as `4/3`.
	 */
	private static function shared_image_ratio( array $markups ): string {
		$width  = 0;
		$height = 0;
		foreach ( $markups as $markup ) {
			$image = self::single_block( (string) $markup );
			$attrs = $image['attrs'] ?? array();
			$size  = $attrs['metadata']['blocksEngineIntrinsicSize'] ?? array();
			$tags  = new WP_HTML_Tag_Processor( $image['innerHTML'] ?? '' );
			if ( 'core/image' !== ( $image['blockName'] ?? '' ) || isset( $attrs['aspectRatio'] ) || isset( $attrs['scale'] ) || isset( $attrs['height'] )
				|| ! is_int( $size['width'] ?? null ) || ! is_int( $size['height'] ?? null ) || $size['width'] < 1 || $size['height'] < 1
				|| ! $tags->next_tag( array( 'tag_name' => 'img' ) ) || ! preg_match( '/(?:^|;)\s*height\s*:\s*auto\s*(?:;|$)/i', (string) $tags->get_attribute( 'style' ) ) ) {
				return '';
			}
			$width  = $width ? $width : $size['width'];
			$height = $height ? $height : $size['height'];
			// A rendition's pixel rounding is not another shape.
			if ( abs( $size['width'] * $height / ( $size['height'] * $width ) - 1 ) > 0.01 ) {
				return '';
			}
		}
		if ( count( $markups ) < 2 ) {
			return '';
		}
		$divisor = $width;
		$rest    = $height;
		while ( $rest ) {
			list( $divisor, $rest ) = array( $rest, $divisor % $rest );
		}
		return ( $width / $divisor ) . '/' . ( $height / $divisor );
	}

	/**
	 * The one shape the source cut the photos of these products to for its
	 * listings, or ''. Photos cut to several shapes do not tell which of them
	 * this card's frame shows.
	 *
	 * @param list<int> $product_ids Products of the grid.
	 * @return string CSS ratio such as `275/275`.
	 */
	private static function cut_photo_shape( array $product_ids ): string {
		$shape = array();
		foreach ( function_exists( 'wc_get_product' ) ? $product_ids : array() as $product_id ) {
			$product  = wc_get_product( $product_id );
			$image_id = $product instanceof WC_Product ? (int) $product->get_image_id() : 0;
			$metadata = $image_id > 0 ? wp_get_attachment_metadata( $image_id ) : array();
			foreach ( $metadata['sizes'] ?? array() as $name => $size ) {
				if ( ! preg_match( Static_Site_Importer_Product_Grid_Runtime::CUT_PHOTO_SIZE, (string) $name ) ) {
					continue;
				}
				$shape = $shape ? $shape : array( $size['width'], $size['height'] );
				if ( abs( $size['width'] * $shape[1] / $shape[0] - $size['height'] ) > 1 ) {
					return '';
				}
			}
		}
		return implode( '/', $shape );
	}

	/**
	 * The size of the file the source's cards show on a device that does not
	 * show the card's own file: the sources of the captured picture, by size
	 * instead of by address, so they hold for every product of the loop.
	 *
	 * @param array<int,string> $markups Product id => captured image markup.
	 * @return list<array{media:string,size:string}> Media condition and `<width>x<height>`, in source order.
	 */
	private static function device_photo_sizes( array $markups ): array {
		$sizes = array();
		foreach ( $markups as $product_id => $markup ) {
			$sources  = self::single_block( $markup )['attrs']['metadata']['blocksEngineImageSelection']['sources'] ?? null;
			$product  = is_array( $sources ) ? wc_get_product( $product_id ) : null;
			$image_id = $product instanceof WC_Product ? (int) $product->get_image_id() : 0;
			$metadata = $image_id > 0 ? wp_get_attachment_metadata( $image_id ) : array();
			foreach ( is_array( $sources ) ? $sources : array() as $source ) {
				$media = $source['media'] ?? null;
				$file  = rawurldecode( trim( (string) ( $source['srcset'] ?? '' ) ) );
				if ( ! is_string( $media ) || '' === $media || isset( $sizes[ $media ] ) ) {
					continue;
				}
				foreach ( $metadata['sizes'] ?? array() as $name => $size ) {
					$path = (string) ( $size[ Static_Site_Importer_Product_Grid_Runtime::PHOTO_SOURCE_KEY ] ?? '' );
					if ( '' !== $path && str_ends_with( $file, '/' . $path ) && preg_match( Static_Site_Importer_Product_Grid_Runtime::CUT_PHOTO_SIZE, (string) $name ) ) {
						$sizes[ $media ] = array(
							'media' => $media,
							'size'  => $size['width'] . 'x' . $size['height'],
						);
						break;
					}
				}
			}
		}
		return array_values( $sizes );
	}

	/**
	 * Whether a block's own markup opens with an anchor around its children.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 */
	private static function opens_anchor( array $block ): bool {
		$open = $block['innerContent'][0] ?? '';
		$tags = new WP_HTML_Tag_Processor( is_string( $open ) ? $open : '' );
		return $tags->next_tag() && 'A' === $tags->get_tag();
	}

	/**
	 * Parse exactly one block.
	 *
	 * @param string $markup Serialized block.
	 * @return array<string,mixed>|null Parsed block.
	 */
	private static function single_block( string $markup ): ?array {
		$blocks = array_values( array_filter( parse_blocks( $markup ), static fn( array $block ): bool => is_string( $block['blockName'] ?? null ) ) );
		return 1 === count( $blocks ) ? $blocks[0] : null;
	}

	/**
	 * Remove the script hook attributes from the grid's own element: its
	 * serialized attributes and the opening tag of its saved markup.
	 *
	 * @param array<string,mixed>       $block Source block.
	 * @param array<string,string|null> $hooks Attribute name => id value for `#id`.
	 * @return array<string,mixed> Retired block.
	 */
	private static function without_hooks( array $block, array $hooks ): array {
		$strip          = static function ( mixed $value ) use ( &$strip, $hooks ): mixed {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			foreach ( $value as $key => $child ) {
				if ( 'attributes' === $key && is_array( $child ) ) {
					foreach ( array_keys( $hooks ) as $name ) {
						unset( $value[ $key ][ $name ] );
					}
					continue;
				}
				$value[ $key ] = $strip( $child );
			}
			return $value;
		};
		$block['attrs'] = $strip( $block['attrs'] );
		if ( isset( $hooks['id'] ) && ( $block['attrs']['anchor'] ?? null ) === $hooks['id'] ) {
			unset( $block['attrs']['anchor'] );
		}
		if ( is_string( $block['innerContent'][0] ?? null ) ) {
			$tags = new WP_HTML_Tag_Processor( $block['innerContent'][0] );
			if ( $tags->next_tag() ) {
				foreach ( array_keys( $hooks ) as $name ) {
					$tags->remove_attribute( $name );
				}
				$block['innerContent'][0] = $tags->get_updated_html();
			}
		}
		return $block;
	}
}
