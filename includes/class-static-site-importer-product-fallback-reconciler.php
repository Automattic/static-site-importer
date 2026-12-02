<?php
/**
 * Product and collection fallback reconciliation.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

/**
 * Reconciles producer product-grid, add-to-cart and listing-form fallbacks
 * with the provider bindings the entity materializer registry dispatches:
 * attaches fallback evidence to product bindings, lets adopted grid,
 * listing and collection regions subsume the bindings inside them, and
 * derives the page-region fallback identities both reconciliation sides share.
 */
class Static_Site_Importer_Product_Fallback_Reconciler {
	/**
	 * Attach producer grid and add-to-cart fallback evidence to seeded products.
	 * Matching is deliberately independent of labels, titles and button text.
	 *
	 * @param array<string,mixed> $lifecycle Validated entity lifecycle.
	 * @param array<string,mixed> $reports Seeded provider reports, extended with binding results.
	 * @param array<int,mixed>    $fallbacks Producer fallback diagnostics.
	 * @param array<string,mixed> $resolved Resolved plan containing the binding target documents.
	 * @return array<string,mixed> Lifecycle including form-only product bindings.
	 */
	public static function with_product_form_bindings( array $lifecycle, array &$reports, array $fallbacks, array $resolved ): array {
		$documents = Static_Site_Importer_Site_Plan_Preparation::runtime_binding_documents( $resolved );
		// Recover omitted device placements only from a producer-owned purchase
		// anchor with identical region bytes on the same product page. A title or
		// button label is never evidence of product ownership.
		foreach ( $fallbacks as $fallback ) {
			if ( ! is_array( $fallback ) || 'html_form_fallback' !== ( $fallback['diagnostic_code'] ?? $fallback['code'] ?? '' ) || ! in_array( Static_Site_Importer_Form_Fallback_Contract::intent( $fallback ), array( 'unknown', 'commerce_add_to_cart' ), true ) ) {
				continue;
			}
			foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
				foreach ( $prepared['manifest']['products'] ?? array() as $product_index => $product ) {
					foreach ( $product['bindings'] ?? array() as $binding ) {
						$hash = $binding['projected_anchor']['source_block_hash'] ?? hash( 'sha256', (string) ( $binding['search_block_markup'] ?? '' ) );
						if ( 'commerce_add_to_cart_form' !== ( $binding['role'] ?? '' ) || ! in_array( $hash, self::fallback_anchor_hashes( $fallback ), true ) || self::product_page_key( (string) ( $binding['source_path'] ?? '' ) ) !== self::product_page_key( (string) ( $fallback['source_path'] ?? $fallback['source'] ?? '' ) ) ) {
							continue;
						}
						$anchors = $fallback['bindings'] ?? array( $fallback['binding'] ?? array() );
						foreach ( $anchors as $anchor ) {
							$anchor['source_path'] = $fallback['source_path'] ?? $fallback['source'] ?? '';
							$exists                = false;
							foreach ( $product['bindings'] ?? array() as $existing ) {
								if ( 'commerce_add_to_cart_form' === ( $existing['role'] ?? '' ) && self::binding_matches_fallback( $existing, $fallback ) ) {
									$exists = true;
								}
							}
							$document = $documents[ $anchor['source_path'] ?? '' ] ?? null;
							$markup   = null === $document ? '' : (string) ( $resolved[ $document['group'] ][ $document['index'] ]['resolved_block_markup'] ?? '' );
							if ( ! $exists && ! empty( $anchor['search_block_markup'] ) && (int) ( $anchor['occurrence'] ?? 0 ) > 0 && substr_count( $markup, $anchor['search_block_markup'] ) >= $anchor['occurrence'] ) {
								$anchor['role'] = 'commerce_add_to_cart_form';
								$lifecycle['entities'][ $declaration_id ]['manifest']['products'][ $product_index ]['bindings'][] = $anchor;
							}
						}
						break;
					}
				}
			}
		}
		foreach ( $fallbacks as $fallback ) {
			if ( is_array( $fallback ) && 'html_product_grid_fallback' === ( $fallback['diagnostic_code'] ?? $fallback['code'] ?? '' ) ) {
				// A grid whose cards cannot share one item template carries no
				// grid anchor of its own. Its collection members join it by the
				// shared anchor its own cards declare on its page. A product is
				// declared once with the selectors of its first sighting, so a
				// member first seen in another page's grid joins only this way.
				// A finding without card anchors falls back to the container
				// the producer declared each member in.
				$anchorless   = array() === self::fallback_anchor_hashes( $fallback );
				$card_anchors = $anchorless ? self::collection_card_anchors( $fallback ) : array();
				$container    = $anchorless && array() === $card_anchors ? (string) ( $fallback['container_selector'] ?? $fallback['selector'] ?? '' ) : '';
				$page         = self::product_page_key( (string) ( $fallback['source_path'] ?? $fallback['source'] ?? '' ) );
				foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
					foreach ( $prepared['manifest']['products'] ?? array() as $product_index => $product ) {
						$member = '' !== $container && in_array( $container, is_array( $product['source_selectors'] ?? null ) ? $product['source_selectors'] : array(), true );
						foreach ( $product['bindings'] ?? array() as $binding_index => $binding ) {
							if ( 'commerce_collection' !== ( $binding['role'] ?? '' ) ) {
								continue;
							}
							$on_page = self::product_page_key( (string) ( $binding['source_path'] ?? '' ) ) === $page;
							$joins   = array() !== $card_anchors
								? $on_page && isset( $card_anchors[ self::collection_anchor_key( $binding ) ] )
								: ( $member ? $on_page : in_array( $binding['projected_anchor']['source_block_hash'] ?? hash( 'sha256', (string) ( $binding['search_block_markup'] ?? '' ) ), self::fallback_anchor_hashes( $fallback ), true ) && self::binding_matches_fallback( $binding, $fallback ) );
							if ( $joins ) {
								$lifecycle['entities'][ $declaration_id ]['manifest']['products'][ $product_index ]['bindings'][ $binding_index ]['product_grid_fallback'] = $fallback;
							}
						}
					}
				}
			}
			if ( ! is_array( $fallback ) || ( ! Static_Site_Importer_Form_Fallback_Contract::is_add_to_cart_fallback( $fallback ) && ( 'html_form_fallback' !== ( $fallback['diagnostic_code'] ?? $fallback['code'] ?? '' ) || 'unknown' !== Static_Site_Importer_Form_Fallback_Contract::intent( $fallback ) ) ) ) {
				continue;
			}
			$source                  = (string) ( $fallback['source_path'] ?? $fallback['source'] ?? '' );
			$fallback['source_path'] = $source;
			$declared                = false;
			// Canonical producer anchors own this page region. Carry the form
			// diagnostic with each binding so its receipt joins the same fallback.
			// A binding naming its own pre-projection anchor hash joins only the
			// fallback whose own anchor hashes to it, so two placements of one
			// purchase form on a page each keep their own fallback instead of the
			// page's last one overwriting every placement.
			foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
				if ( 'products' !== ( $prepared['adapter']['entity_collection'] ?? '' ) ) {
					continue;
				}
				foreach ( $prepared['manifest']['products'] ?? array() as $product_index => $product ) {
					foreach ( $product['bindings'] ?? array() as $binding_index => $binding ) {
						if ( 'commerce_add_to_cart_form' !== ( $binding['role'] ?? '' ) || '' === $source || self::product_page_key( $source ) !== self::product_page_key( (string) ( $binding['source_path'] ?? '' ) ) ) {
							continue;
						}
						if ( ! self::binding_matches_fallback( $binding, $fallback ) ) {
							continue;
						}
						$current = $binding['product_form_fallback'] ?? array();
						if ( 'html_form_fallback' !== ( $current['diagnostic_code'] ?? $current['code'] ?? '' ) ) {
							$lifecycle['entities'][ $declaration_id ]['manifest']['products'][ $product_index ]['bindings'][ $binding_index ]['product_form_fallback'] = $fallback;
						}
						$declared = true;
					}
				}
			}
			if ( $declared || ! Static_Site_Importer_Form_Fallback_Contract::is_add_to_cart_fallback( $fallback ) ) {
				continue;
			}
			$matches = array( array(), array() );
			foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
				if ( 'products' !== ( $prepared['adapter']['entity_collection'] ?? '' ) ) {
					continue;
				}
				foreach ( $prepared['manifest']['products'] ?? array() as $product ) {
					$result = array();
					foreach ( $reports[ $declaration_id ]['products'] ?? array() as $row ) {
						if ( ( $row['slug'] ?? '' ) === ( $product['slug'] ?? '' ) && in_array( $row['status'] ?? '', array( 'created', 'updated' ), true ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
							$result = $row;
						}
					}
					if ( empty( $result ) ) {
						continue;
					}
					$candidate = array( $prepared['adapter'], $result );
					foreach ( array( 'source_page', 'source_path', 'url' ) as $field ) {
						// Card/grid occurrences share the page source, not its product identity.
						if ( empty( $product['selector'] ) && empty( $product['bindings'] ) && is_string( $product[ $field ] ?? null ) && '' !== $source && self::product_page_key( $source ) === self::product_page_key( $product[ $field ] ) ) {
							$matches[0][] = $candidate;
							break;
						}
					}
					foreach ( $fallback['controls'] ?? array() as $control ) {
						if ( ! is_array( $control ) || 'hidden' !== ( $control['type'] ?? '' ) || 'id' !== ( $control['name'] ?? '' ) || '' === (string) ( $control['value'] ?? '' ) ) {
							continue;
						}
						foreach ( $product['variants'] ?? array() as $variant ) {
							foreach ( array( 'source_id', 'id', 'sku' ) as $field ) {
								if ( (string) ( $variant[ $field ] ?? '' ) === (string) $control['value'] ) {
									$matches[1][ (string) $result['id'] ] = $candidate;
								}
							}
						}
					}
				}
			}
			if ( 1 < count( $matches[0] ) ) {
				$id             = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
				$reports[ $id ] = array( 'product_form_binding_reason' => 'ambiguous_page_product' );
				continue;
			}
			$match = empty( $matches[0] ) ? $matches[1] : $matches[0];
			if ( 1 !== count( $match ) ) {
				continue;
			}
			list( $adapter, $result ) = array_values( $match )[0];
			$anchors                  = is_array( $fallback['bindings'] ?? null ) ? $fallback['bindings'] : array();
			if ( empty( $anchors ) && 'commerce_add_to_cart_form' === ( $fallback['binding']['role'] ?? '' ) ) {
				$anchors[] = $fallback['binding'];
			}
			if ( empty( $anchors ) ) {
				$region = Static_Site_Importer_Product_Finding_Materializer::serialize_readable_graft_anchor( $fallback['readable_blocks'] ?? array() );
				if ( '' !== $region ) {
					$anchors[] = array(
						'source_path'         => $source,
						'search_block_markup' => $region,
						'occurrence'          => 1,
					);
				}
			}
			$anchors = array_values(
				array_filter(
					$anchors,
					static function ( $anchor ) use ( $documents, $resolved ): bool {
						if ( ! is_array( $anchor ) || ! is_string( $anchor['search_block_markup'] ?? null ) || '' === trim( $anchor['search_block_markup'] ) || ! is_int( $anchor['occurrence'] ?? null ) || $anchor['occurrence'] < 1 ) {
							return false;
						}
						$document = $documents[ $anchor['source_path'] ?? '' ] ?? null;
						$markup   = null === $document ? '' : (string) ( $resolved[ $document['group'] ][ $document['index'] ]['resolved_block_markup'] ?? '' );
						return substr_count( $markup, $anchor['search_block_markup'] ) >= $anchor['occurrence'];
					}
				)
			);
			if ( empty( $anchors ) ) {
				$id             = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
				$reports[ $id ] = array( 'product_form_binding_reason' => 'anchor_not_in_page' );
				continue;
			}
			foreach ( $anchors as &$anchor ) {
				$anchor['role'] = 'commerce_add_to_cart_form';
			}
			unset( $anchor );
			$entity                       = $fallback;
			$entity['entity_kind']        = 'add_to_cart_form';
			$entity['slug']               = $result['slug'];
			$entity['bindings']           = $anchors;
			$id                           = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
			$lifecycle['entities'][ $id ] = array(
				'adapter'  => $adapter,
				'manifest' => array( 'products' => array( $entity ) ),
			);
			$reports[ $id ]               = array( 'products' => array( $result ) );
		}
		return $lifecycle;
	}

	/** Match a source placement, not merely bytes shared by device copies. */
	private static function binding_matches_fallback( array $binding, array $fallback ): bool {
		$source = (string) ( $fallback['source_path'] ?? $fallback['source'] ?? '' );
		if ( '' === $source || self::product_page_key( $source ) !== self::product_page_key( (string) ( $binding['source_path'] ?? '' ) ) ) {
			return false;
		}
		$selector = $fallback['selector'] ?? '';
		if ( '' !== $selector && in_array( $selector, $binding['superseded_runtime_selectors'] ?? array(), true ) ) {
			return true;
		}
		// Legacy, unprojected bindings match by page and occurrence: their
		// canonical markup can differ from the diagnostic's source markup.
		$hash = $binding['projected_anchor']['source_block_hash'] ?? '';
		if ( '' !== $hash && ! in_array( $hash, self::fallback_anchor_hashes( $fallback ), true ) ) {
			return false;
		}
		$anchors = is_array( $fallback['bindings'] ?? null ) ? $fallback['bindings'] : array( $fallback['binding'] ?? array() );
		return in_array( $binding['projected_anchor']['source_occurrence'] ?? $binding['occurrence'] ?? null, array_column( $anchors, 'occurrence' ), true );
	}

	/**
	 * The shared `commerce_collection` anchors an anchorless grid finding's own
	 * cards declare, keyed by pre-projection anchor hash and occurrence.
	 *
	 * @param array<string,mixed> $fallback Producer product-grid fallback.
	 * @return array<string,true>
	 */
	private static function collection_card_anchors( array $fallback ): array {
		$anchors = array();
		foreach ( is_array( $fallback['products'] ?? null ) ? $fallback['products'] : array() as $product ) {
			$binding = is_array( $product ) && is_array( $product['binding'] ?? null ) ? $product['binding'] : array();
			if ( 'commerce_collection' === ( $binding['role'] ?? '' ) && is_string( $binding['search_block_markup'] ?? null ) && '' !== $binding['search_block_markup'] ) {
				$anchors[ self::collection_anchor_key( $binding ) ] = true;
			}
		}
		return $anchors;
	}

	/** One collection anchor's pre-projection identity: its source block hash and occurrence. */
	private static function collection_anchor_key( array $binding ): string {
		$hash       = $binding['projected_anchor']['source_block_hash'] ?? hash( 'sha256', (string) ( $binding['search_block_markup'] ?? '' ) );
		$occurrence = $binding['projected_anchor']['source_occurrence'] ?? $binding['occurrence'] ?? '';
		return (string) $hash . "\n" . (string) $occurrence;
	}

	/**
	 * The pre-projection anchor hashes one fallback stands for: its single
	 * binding anchor, or every anchor in its binding list.
	 *
	 * @param array<string,mixed> $fallback Producer fallback diagnostics.
	 * @return array<int,string>
	 */
	private static function fallback_anchor_hashes( array $fallback ): array {
		$hashes         = array();
		$single_markup  = is_array( $fallback['binding'] ?? null ) ? ( $fallback['binding']['search_block_markup'] ?? null ) : null;
		$anchor_markups = is_array( $fallback['bindings'] ?? null ) ? $fallback['bindings'] : array();
		if ( is_string( $single_markup ) && '' !== $single_markup ) {
			$hashes[] = hash( 'sha256', $single_markup );
		}
		foreach ( $anchor_markups as $anchor ) {
			$markup = is_array( $anchor ) ? ( $anchor['search_block_markup'] ?? null ) : null;
			if ( is_string( $markup ) && '' !== $markup ) {
				$hashes[] = hash( 'sha256', $markup );
			}
		}
		return $hashes;
	}

	/**
	 * Canonical route comparison, never basename-only matching across products.
	 *
	 * @param string $path Producer URL or source filename.
	 * @return string
	 */
	private static function product_page_key( string $path ): string {
		$path = (string) parse_url( $path, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Also used before WordPress loads.
		$path = preg_replace( '#^(?:/?website/)|(?:/index\\.html$)|(?:\\.html$)#', '', $path );
		return trim( (string) $path, '/' );
	}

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

	/**
	 * Filter/sort form fallbacks fully replaced by bound listing controls.
	 * Every entry control (excluding buttons) must resolve to a query parameter, with its
	 * projected anchor span inside the form's producer span. Both spans use
	 * producer coordinates in the same source document, so the form may sit
	 * inside or beside the listing region. Extra unbound controls keep it.
	 *
	 * @param array<string,mixed> $listing   Product listing.
	 * @param array<int,mixed>    $fallbacks Source plan quality fallbacks.
	 * @return array<int,string>
	 */
	private static function listing_form_fallback_identities( array $listing, array $fallbacks ): array {
		$controls = array();
		foreach ( is_array( $listing['controls'] ?? null ) ? $listing['controls'] : array() as $control ) {
			if ( is_array( $control ) && isset( Static_Site_Importer_Woo_Product_Listing_Materializer::control_parameter( $control )['param'] ) ) {
				$controls[ (string) ( $control['id'] ?? '' ) ] = true;
			}
		}
		$spans = array();
		foreach ( array() === $controls ? array() : $listing['control_bindings'] as $binding ) {
			$span = Static_Site_Importer_Entity_Materializer_Registry::source_span( $binding['projected_anchor']['source_position'] ?? null );
			if ( isset( $controls[ (string) ( $binding['control'] ?? '' ) ] ) && null !== $span ) {
				$spans[ (string) $binding['control'] ] = $span;
			}
		}
		$identities = array();
		foreach ( array() === $spans ? array() : $fallbacks as $fallback ) {
			$form = is_array( $fallback ) ? Static_Site_Importer_Entity_Materializer_Registry::source_span( $fallback['binding']['position'] ?? null ) : null;
			if ( null === $form || 'filter_sort' !== ( $fallback['form_intent'] ?? '' ) || ( $fallback['source'] ?? $fallback['source_path'] ?? '' ) !== ( $listing['source_path'] ?? '' ) ) {
				continue;
			}
			$entries   = array_filter(
				is_array( $fallback['controls'] ?? null ) ? $fallback['controls'] : array(),
				static function ( mixed $control ): bool {
					$tag  = is_array( $control ) ? strtolower( trim( (string) ( $control['tag'] ?? '' ) ) ) : '';
					$type = is_array( $control ) ? strtolower( trim( (string) ( $control['type'] ?? '' ) ) ) : '';
					return 'button' !== $tag && ! ( 'input' === $tag && in_array( $type, array( 'submit', 'reset', 'button', 'image' ), true ) );
				}
			);
			$contained = array_filter( $spans, static fn( array $span ): bool => $form[0] <= $span[0] && $span[1] <= $form[1] );
			if ( array() !== $entries && count( $contained ) === count( $entries ) ) {
				$identities[] = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $fallback );
			}
		}
		return array_values( array_unique( $identities ) );
	}

	/**
	 * A product grid replaces its whole source region with one provider loop,
	 * so every other provider binding that claims a range inside that region —
	 * each card's own controls, or the region itself as a product collection —
	 * is superseded by it. Grids whose script hooks cannot be retired, and
	 * grids whose region is not on its page, adopt nothing and keep the
	 * per-card bindings.
	 *
	 * A store listing whose region holds an adopted grid adopts that grid in
	 * turn: the listing becomes one WooCommerce archive collection around the
	 * listing region, the grid lists the archive's products, and the listing's
	 * controls become WooCommerce's filter, sort and count blocks. The listing
	 * then replaces its whole region, so its control anchors and the grid's
	 * own anchor are carried inside it. A listing without an adopted grid in
	 * its region, or whose only control is a result count, keeps its source
	 * controls, and its grid keeps its own product collection.
	 *
	 * @param array<string,mixed> $lifecycle Lifecycle with resolved manifests.
	 * @param array<string,mixed> $plan      Resolved site plan.
	 * @param array<int,mixed>    $fallbacks Source plan quality fallbacks; the resolved plan carries none.
	 * @return array<string,mixed>
	 */
	public static function with_adopted_product_regions( array $lifecycle, array $plan, array $fallbacks ): array {
		$pages      = array();
		$categories = array();
		foreach ( Static_Site_Importer_Site_Plan_Preparation::runtime_binding_documents( $plan ) as $source_path => $document ) {
			$page                  = $plan[ $document['group'] ][ $document['index'] ];
			$pages[ $source_path ] = (string) ( $page['resolved_block_markup'] ?? '' );
			// A listing page is its product category; a template listing is
			// the catalog archive itself.
			if ( 'pages' === $document['group'] ) {
				$categories[ $source_path ] = array(
					// WordPress term names hold at most 200 characters.
					'name' => trim( mb_substr( (string) ( $page['title'] ?? '' ), 0, 200 ) ),
					'slug' => (string) ( $page['slug'] ?? '' ),
				);
			}
		}
		$range   = static function ( array $binding ) use ( $pages ): ?array {
			$content = $pages[ (string) ( $binding['source_path'] ?? '' ) ] ?? '';
			$search  = (string) ( $binding['search_block_markup'] ?? '' );
			$found   = -1;
			for ( $occurrence = 0; '' !== $search && $occurrence < (int) ( $binding['occurrence'] ?? 0 ); ++$occurrence ) {
				$found = strpos( $content, $search, $found + 1 );
				if ( false === $found ) {
					return null;
				}
			}
			return $found < 0 ? null : array( (string) $binding['source_path'], $found, $found + strlen( $search ) );
		};
		$within  = static fn( array $inner, array $outer ): bool => $outer[0] === $inner[0] && $outer[1] <= $inner[1] && $inner[2] <= $outer[2];
		$adopted = array();
		$grids   = array();
		foreach ( $lifecycle['entities'] ?? array() as $id => $prepared ) {
			if ( 'product_grids' !== ( $prepared['adapter']['entity_collection'] ?? '' ) ) {
				continue;
			}
			$kept = array();
			foreach ( $prepared['manifest']['product_grids'] ?? array() as $grid ) {
				$binding = is_array( $grid ) && is_array( $grid['bindings'][0] ?? null ) ? $grid['bindings'][0] : array();
				$claim   = array() !== $binding && null !== Static_Site_Importer_Woo_Product_Grid_Materializer::retirable_hooks( $binding['superseded_runtime_selectors'] ?? array() ) ? $range( $binding ) : null;
				if ( null === $claim ) {
					continue;
				}
				$grids[] = array( $claim, $grid );
				// An empty grid has no cards to materialize; only its listing,
				// which queries the category, can own it.
				if ( array() !== ( $grid['items'] ?? array() ) ) {
					$adopted[] = array( $claim, (string) $id );
					$kept[]    = $grid;
				}
			}
			$lifecycle['entities'][ $id ]['manifest']['product_grids'] = $kept;
		}
		foreach ( $lifecycle['entities'] ?? array() as $id => $prepared ) {
			if ( 'product_listings' !== ( $prepared['adapter']['entity_collection'] ?? '' ) ) {
				continue;
			}
			foreach ( $prepared['manifest']['product_listings'] ?? array() as $index => $listing ) {
				$listing['category'] = $categories[ (string) ( $listing['source_path'] ?? '' ) ] ?? array(
					'name' => '',
					'slug' => '',
				);
				$region              = array_values( array_filter( is_array( $listing['bindings'] ?? null ) ? $listing['bindings'] : array(), static fn( mixed $binding ): bool => is_array( $binding ) && 'commerce_listing' === ( $binding['role'] ?? '' ) ) );
				// Pages own a category query even when their only control is a
				// result count. Template listings still need a query control.
				$queried = array_filter( is_array( $listing['controls'] ?? null ) ? $listing['controls'] : array(), static fn( mixed $control ): bool => is_array( $control ) && 'result_count' !== ( $control['kind'] ?? '' ) );
				$claim   = 1 === count( $region ) && ( array() !== $queried || '' !== $listing['category']['slug'] ) ? $range( $region[0] ) : null;
				$owned   = null;
				foreach ( null === $claim ? array() : $grids as $grid ) {
					if ( null === $owned && $within( $grid[0], $claim ) && ( $grid[1]['source_path'] ?? null ) === ( $listing['source_path'] ?? null ) && ( $grid[1]['selector'] ?? null ) === ( $listing['grid_selector'] ?? null ) ) {
						$owned = $grid[1];
					}
				}
				// The region anchor is the listing's one binding; its controls
				// are replaced inside that region. An owned grid with no items
				// is the empty state a category query replaces.
				$empty                        = null !== $owned && array() === ( $owned['items'] ?? array() ) && '' !== $listing['category']['slug'];
				$listing['empty_listing']     = $empty;
				$listing['empty_grid_markup'] = $empty ? (string) ( $owned['bindings'][0]['search_block_markup'] ?? '' ) : '';
				if ( null !== $owned && ! $empty ) {
					// Archive queries can include products captured on another adopted
					// listing. Carry those grids without changing category membership.
					$owned['captured_grids'] = array_column( array_filter( $grids, static fn( array $grid ): bool => array() !== ( $grid[1]['items'] ?? array() ) ), 1 );
				}
				$listing['grid']                         = $empty ? null : $owned;
				$listing['control_bindings']             = array_values( array_filter( is_array( $listing['bindings'] ?? null ) ? $listing['bindings'] : array(), static fn( mixed $binding ): bool => is_array( $binding ) && 'commerce_listing_control' === ( $binding['role'] ?? '' ) ) );
				$listing['replaced_fallback_identities'] = null === $owned ? array() : self::listing_form_fallback_identities( $listing, $fallbacks );
				$listing['bindings']                     = null !== $owned ? $region : array();
				if ( null !== $owned ) {
					$adopted[] = array( $claim, (string) $id );
				}
				$lifecycle['entities'][ $id ]['manifest']['product_listings'][ $index ] = $listing;
			}
		}
		foreach ( empty( $adopted ) ? array() : $lifecycle['entities'] as $id => $prepared ) {
			$collection = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			if ( ! is_array( $prepared['manifest'][ $collection ] ?? null ) ) {
				continue;
			}
			foreach ( $prepared['manifest'][ $collection ] as $index => $entity ) {
				if ( ! is_array( $entity ) || ! is_array( $entity['bindings'] ?? null ) ) {
					continue;
				}
				$kept = array_values(
					array_filter(
						$entity['bindings'],
						static function ( mixed $binding ) use ( $range, $adopted, $within, $id ): bool {
							$claim = is_array( $binding ) ? $range( $binding ) : null;
							foreach ( null === $claim ? array() : $adopted as $owner ) {
								// A region's own anchor is the one claim it keeps.
								if ( $within( $claim, $owner[0] ) && ( (string) $id !== $owner[1] || $claim !== $owner[0] ) ) {
									return false;
								}
							}
							return true;
						}
					)
				);
				$lifecycle['entities'][ $id ]['manifest'][ $collection ][ $index ]['bindings'] = $kept;
			}
		}
		return self::with_collection_subsumed_bindings( $lifecycle, $range, $within );
	}

	/**
	 * A bound `commerce_collection` region becomes one native product block
	 * that renders every member card whole, so it subsumes every other
	 * provider binding that lies strictly inside it on the same page: a card's
	 * own controls, a card's nested cart or quick-add view, or a smaller
	 * collection. A product of the collection's own declaration joins the
	 * collection (members are grouped per declaration, see
	 * Static_Site_Importer_Entity_Materializer_Registry::block_bindings()),
	 * so its card still renders with its own cart button. Any other binding,
	 * from any declaration, is dropped because the region replacement already
	 * removes the markup it anchored on. Only outermost regions own; a binding
	 * outside every region, one that only partly overlaps a region, and one
	 * that claims a region's exact range keep their claims, so preflight still
	 * rejects real conflicts.
	 *
	 * @param array<string,mixed> $lifecycle Lifecycle with resolved manifests.
	 * @param callable            $range     Binding to its [source, start, end) page range.
	 * @param callable            $within    Whether one range lies inside another.
	 * @return array<string,mixed>
	 */
	private static function with_collection_subsumed_bindings( array $lifecycle, callable $range, callable $within ): array {
		$regions = array();
		foreach ( $lifecycle['entities'] ?? array() as $id => $prepared ) {
			if ( 'products' !== ( $prepared['adapter']['entity_collection'] ?? '' ) || ! is_array( $prepared['manifest']['products'] ?? null ) ) {
				continue;
			}
			foreach ( $prepared['manifest']['products'] as $product ) {
				foreach ( is_array( $product ) && is_array( $product['bindings'] ?? null ) ? $product['bindings'] : array() as $binding ) {
					$claim = is_array( $binding ) && 'commerce_collection' === ( $binding['role'] ?? '' ) ? $range( $binding ) : null;
					if ( null !== $claim ) {
						$regions[] = array( $claim, $binding, (string) $id );
					}
				}
			}
		}
		$strictly = static fn( array $inner, array $outer ): bool => $inner !== $outer && $within( $inner, $outer );
		$owners   = array_values(
			array_filter(
				$regions,
				static function ( array $region ) use ( $regions, $strictly ): bool {
					foreach ( $regions as $outer ) {
						if ( $strictly( $region[0], $outer[0] ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
		foreach ( array() === $owners ? array() : $lifecycle['entities'] as $id => $prepared ) {
			$collection = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			if ( ! is_array( $prepared['manifest'][ $collection ] ?? null ) ) {
				continue;
			}
			foreach ( $prepared['manifest'][ $collection ] as $index => $entity ) {
				if ( ! is_array( $entity ) || ! is_array( $entity['bindings'] ?? null ) ) {
					continue;
				}
				$joins   = 'products' === $collection;
				$members = array();
				foreach ( $joins ? $entity['bindings'] : array() as $binding ) {
					$claim = is_array( $binding ) && 'commerce_collection' === ( $binding['role'] ?? '' ) ? $range( $binding ) : null;
					if ( null !== $claim ) {
						$members[ implode( "\n", $claim ) ] = true;
					}
				}
				$bindings = array();
				foreach ( $entity['bindings'] as $binding ) {
					$claim = is_array( $binding ) ? $range( $binding ) : null;
					$owner = null;
					foreach ( null === $claim ? array() : $owners as $candidate ) {
						if ( $strictly( $claim, $candidate[0] ) && ( null === $owner || ( (string) $id === $candidate[2] && (string) $id !== $owner[2] ) ) ) {
							$owner = $candidate;
						}
					}
					if ( null === $owner ) {
						$bindings[] = $binding;
						continue;
					}
					// A member card's own binding becomes its membership in the
					// enclosing collection, in its place and once per collection.
					$key = implode( "\n", $owner[0] );
					if ( $joins && (string) $id === $owner[2] && ! isset( $members[ $key ] ) ) {
						$members[ $key ] = true;
						$bindings[]      = $owner[1];
					}
				}
				$lifecycle['entities'][ $id ]['manifest'][ $collection ][ $index ]['bindings'] = $bindings;
			}
		}
		return $lifecycle;
	}
}
