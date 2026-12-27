<?php
/**
 * WooCommerce blocks for producer-declared script-owned commerce views.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Binds each `generic/carts/v1` cart view to WooCommerce's own cart.
 *
 * A source cart page is a script-owned region that renders lines and totals
 * from the source site's client storage. Its producer binding anchors on that
 * whole region, so replacing it with the provider cart both shows the real
 * WooCommerce cart and retires the source rendering. The cart is provider
 * state, so materialization writes nothing and rollback has nothing to undo.
 *
 * The checkout collection shares this implementation: the two differ only in
 * block name, shortcode and collection key, so a view spec carries those and
 * every step — adapter definition, report, materialization and bindings — is
 * one shared code path (see Static_Site_Importer_Woo_Checkout_Materializer).
 */
final class Static_Site_Importer_Woo_Cart_Materializer {

	/** What identifies the script-owned cart view collection this class binds. */
	private const SPEC = array(
		'id'                => 'woocommerce_cart',
		'owner'             => self::class,
		'entity_type'       => 'cart',
		'entity_collection' => 'carts',
		'label'             => 'WooCommerce cart',
		'block'             => 'woocommerce/cart',
		'chrome_block'      => 'woocommerce/mini-cart',
		'shortcode'         => 'woocommerce_cart',
		'missing_api'       => 'WC_Cart',
		'validator'         => array( 'Static_Site_Importer_Commerce_Manifest_Validator', 'validate_carts_manifest' ),
	);

	/** The blocks a captured empty cart message is made of. */
	private const MESSAGE_BLOCKS = array( 'group', 'heading', 'paragraph' );

	private const EMPTY_CART_STYLE = 'static-site-importer-empty-cart';

	/** Matches once the cart has loaded empty: the filled cart is then absent. */
	private const EMPTY_CART_CSS = '.wp-block-woocommerce-cart:not(.is-loading):has(>.wp-block-woocommerce-empty-cart-block):not(:has(>.wp-block-woocommerce-filled-cart-block)){container-type:normal}';

	public static function adapter(): array {
		return self::commerce_view_adapter( self::SPEC );
	}

	/** The adapter for one script-owned commerce view collection WooCommerce serves. */
	public static function commerce_view_adapter( array $spec ): array {
		$owner   = (string) $spec['owner'];
		$adapter = array(
			'id'                       => (string) $spec['id'],
			'entity_type'              => (string) $spec['entity_type'],
			'entity_collection'        => (string) $spec['entity_collection'],
			'rejected_rows_degrade'    => true,
			'capability'               => 'shop',
			'provider'                 => 'woocommerce',
			'runtime_features'         => array( 'commerce' ),
			'label'                    => (string) $spec['label'],
			'waiver_arg'               => 'allow_missing_woocommerce',
			'validator'                => $spec['validator'],
			'materializer'             => array( $owner, 'materialize' ),
			'rollback_callback'        => array( $owner, 'rollback' ),
			'binding_callback'         => array( $owner, 'binding_block_markup' ),
			'classic_binding_callback' => array( $owner, 'binding_classic_render' ),
			'report_callback'          => array( $owner, 'new_report' ),
			'dependencies'             => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'woocommerce',
					'plugin_file'           => 'woocommerce/woocommerce.php',
					'availability_callback' => array( $owner, 'woocommerce_available' ),
					'missing_apis'          => array( (string) $spec['missing_api'] ),
				),
			),
		);
		if ( isset( $spec['chrome_block'] ) ) {
			$adapter['shared_surface_binding_callback'] = array( $owner, 'shared_surface_binding_block_markup' );
		}
		return $adapter;
	}

	/** Whether WooCommerce itself serves this view's provider state. */
	public static function commerce_view_available( array $spec ): bool {
		return class_exists( (string) $spec['missing_api'] ) && function_exists( 'wc_get_page_id' );
	}

	public static function woocommerce_available(): bool {
		return self::commerce_view_available( self::SPEC );
	}

	public static function new_report( string $status = 'skipped' ): array {
		return self::commerce_view_report( self::SPEC, $status );
	}

	/** One report row per validated view, mirroring every other collection report. */
	public static function commerce_view_report( array $spec, string $status = 'skipped' ): array {
		return array_merge(
			array(
				'status' => $status,
				'reason' => '',
				'counts' => array(
					'mapped'  => 0,
					'skipped' => 0,
					'error'   => 0,
				),
			),
			array( (string) $spec['entity_collection'] => array() )
		);
	}

	/** Map every validated view to the provider block; decline them all when it is absent. */
	public static function commerce_view_materialize( array $spec, array $manifest, array $args = array() ): array {
		unset( $args );
		$collection = (string) $spec['entity_collection'];
		$views      = is_array( $manifest[ $collection ] ?? null ) ? array_values( array_filter( $manifest[ $collection ], 'is_array' ) ) : array();
		$mapped     = self::commerce_view_available( $spec );
		$report     = self::commerce_view_report( $spec, empty( $views ) || ! $mapped ? 'skipped' : 'completed' );
		if ( empty( $views ) ) {
			$report['reason'] = 'empty_validated_manifest';
			return $report;
		}
		if ( ! $mapped ) {
			$report['reason'] = 'woocommerce_inactive';
		}
		foreach ( $views as $view ) {
			$report[ $collection ][] = array(
				'source_path' => (string) ( $view['source_path'] ?? '' ),
				'selector'    => (string) ( $view['selector'] ?? '' ),
				'status'      => $mapped ? 'mapped' : 'skipped',
			);
			++$report['counts'][ $mapped ? 'mapped' : 'skipped' ];
		}
		return $report;
	}

	public static function materialize( array $manifest, array $args = array() ): array {
		return self::commerce_view_materialize( self::SPEC, $manifest, $args );
	}

	/** These views live in WooCommerce sessions; this adapter created nothing to restore. */
	public static function rollback( array $report ): array {
		unset( $report );
		return array( 'status' => 'rolled_back' );
	}

	/**
	 * The provider block for one view. Its renderer expands the bare block into
	 * the current default inner blocks (the cart's filled cart, totals and empty
	 * cart; the checkout's order review and payment fields).
	 */
	public static function commerce_view_block_markup( array $spec, array $entity, array $result ): string {
		unset( $entity );
		if ( 'mapped' !== ( $result['status'] ?? '' ) ) {
			return '';
		}
		$block = (string) $spec['block'];
		return '<!-- wp:' . $block . ' --><div class="wp-block-' . str_replace( '/', '-', $block ) . ' alignwide is-loading"></div><!-- /wp:' . $block . ' -->';
	}

	public static function binding_block_markup( array $entity, array $result ): string {
		$markup = self::commerce_view_block_markup( self::SPEC, $entity, $result );
		$empty  = '' === $markup ? '' : self::captured_empty_message( $entity );
		return '' === $empty ? $markup : self::cart_with_empty_message( $empty );
	}

	/**
	 * The source blocks a cart page captured empty shows in place of its lines,
	 * or an empty string for any other cart view.
	 *
	 * The producer binds two kinds of cart view. A filled one holds totals and
	 * a checkout control; an empty one is the text saying the cart is empty. So
	 * an anchor made only of text blocks, which may link back to the shop, is
	 * that message, while anything else is provider state and is not repeated.
	 */
	private static function captured_empty_message( array $entity ): string {
		$markup = trim( (string) ( $entity['bindings'][0]['search_block_markup'] ?? '' ) );
		if ( 1 !== count( $entity['bindings'] ?? array() ) || ! preg_match_all( '/<!--\s+wp:([a-z0-9\/-]+)/', $markup, $blocks ) ) {
			return '';
		}
		$text = trim( html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', (string) preg_replace( array( '/<!--.*?-->/s', '/<a\b.*?<\/a>/is' ), '', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return array() === array_diff( $blocks[1], self::MESSAGE_BLOCKS )
			&& '' !== $text
			&& ! preg_match( '/\d/', $text )
			&& ! preg_match( '/<(?:button|form|input|select|textarea|script|iframe)\b/i', $markup ) ? $markup : '';
	}

	/**
	 * Let the margins around a source's empty cart message collapse.
	 *
	 * WooCommerce makes the cart a size container for its two column layout,
	 * and a container keeps its children's margins inside. A source message
	 * sits in plain flow, where its last margin collapses with the next
	 * element's, so the container pushes everything after it down. The empty
	 * cart has no column layout to size. The filled cart keeps the container.
	 */
	public static function release_empty_message_margins( string $html, array $block ): string {
		if ( self::holds_only_a_message( $block ) && ! wp_style_is( self::EMPTY_CART_STYLE, 'enqueued' ) ) {
			wp_register_style( self::EMPTY_CART_STYLE, false, array(), '1' );
			wp_enqueue_style( self::EMPTY_CART_STYLE );
			wp_add_inline_style( self::EMPTY_CART_STYLE, self::EMPTY_CART_CSS );
		}
		return $html;
	}

	/** Whether the cart's Empty Cart block holds a source message, not WooCommerce's own empty cart design. */
	private static function holds_only_a_message( array $cart ): bool {
		foreach ( $cart['innerBlocks'] ?? array() as $inner ) {
			if ( 'woocommerce/empty-cart-block' !== ( $inner['blockName'] ?? '' ) ) {
				continue;
			}
			$names   = array();
			$collect = static function ( array $blocks ) use ( &$collect, &$names ): void {
				foreach ( $blocks as $block ) {
					if ( isset( $block['blockName'] ) ) {
						$names[] = preg_replace( '~^core/~', '', $block['blockName'] );
					}
					$collect( $block['innerBlocks'] ?? array() );
				}
			};
			$collect( $inner['innerBlocks'] ?? array() );
			return array() !== $names && array() === array_diff( $names, self::MESSAGE_BLOCKS );
		}
		return false;
	}

	/**
	 * WooCommerce's current default cart with the source's own message in its
	 * Empty Cart block. A bare cart block is expanded at render time with an
	 * Empty Cart block that has nothing in it, so the message has to be saved.
	 */
	private static function cart_with_empty_message( string $message ): string {
		$block   = static fn( string $name, string $inner = '' ): string => '<!-- wp:woocommerce/' . $name . ' --><div class="wp-block-woocommerce-' . $name . '">' . $inner . '</div><!-- /wp:woocommerce/' . $name . ' -->';
		$summary = '';
		foreach ( array( 'heading', 'coupon-form', 'subtotal', 'fee', 'discount', 'shipping', 'taxes' ) as $row ) {
			$summary .= $block( 'cart-order-summary-' . $row . '-block' );
		}
		$filled = $block( 'cart-items-block', $block( 'cart-line-items-block' ) )
			. $block(
				'cart-totals-block',
				$block( 'cart-order-summary-block', $summary )
					. $block( 'cart-express-payment-block' )
					. $block( 'proceed-to-checkout-block' )
					. $block( 'cart-accepted-payment-methods-block' )
			);
		return '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart alignwide is-loading">'
			. $block( 'filled-cart-block', $filled )
			. $block( 'empty-cart-block', $message )
			. '</div><!-- /wp:woocommerce/cart -->';
	}

	/**
	 * A cart view bound into shared site chrome (a header part or synced
	 * pattern), or one the producer marks `placement: site_chrome`, is a cart
	 * drawer or flyout, not the cart page: every route that
	 * renders the part would otherwise render the full cart, twice on the cart
	 * page itself. WooCommerce's mini-cart is the provider's drawer surface; it
	 * carries its own drawer and hides itself on the cart and checkout pages, so
	 * the full Cart block stays the cart page's alone.
	 */
	public static function shared_surface_binding_block_markup( array $entity, array $result ): string {
		unset( $entity );
		return 'mapped' === ( $result['status'] ?? '' ) ? '<!-- wp:' . (string) self::SPEC['chrome_block'] . ' /-->' : '';
	}

	/** Classic themes render these views through WooCommerce's matching shortcode. */
	public static function commerce_view_classic_render( array $spec, array $entity, array $result ): array {
		unset( $entity );
		return 'mapped' === ( $result['status'] ?? '' ) ? array(
			'kind'    => 'shortcode',
			'content' => '[' . (string) $spec['shortcode'] . ']',
		) : array();
	}

	public static function binding_classic_render( array $entity, array $result ): array {
		return self::commerce_view_classic_render( self::SPEC, $entity, $result );
	}
}
