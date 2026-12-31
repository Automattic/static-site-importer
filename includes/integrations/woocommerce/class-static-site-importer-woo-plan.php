<?php
/**
 * Project WooCommerce bindings into theme documents.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-static-site-importer-product-layout.php';

final class Static_Site_Importer_Woo_Plan {
	/** Capture supported gallery geometry using the same identities as persistence. */
	public static function capture_product_presentations( array &$state ): void {
		$claims = Static_Site_Importer_Whole_Page_Handoff::admit( $state['ordered_pages'], $state['args']['whole_page_provider_results'] ?? array() );
		foreach ( $claims['claims'] as $claim ) {
			if ( 'product' !== ( $claim['result']['post_type'] ?? '' ) || empty( $claim['result']['product_data'] ) ) {
				continue;
			}
			$presentations = array();
			$page          = $claim['page'];
			$identities    = Static_Site_Importer_Product_Field_Blocks::image_identities( $state );
			Static_Site_Importer_Product_Field_Blocks::bind_document( (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] ?? '' ), $claim['result']['product_data'], $presentations, $identities, Static_Site_Importer_Product_Field_Blocks::undisplayed_image_identities( $state, $identities ) );
			foreach ( $presentations as $presentation ) {
				$state['args']['provider_layout_overlays'][] = $presentation;
			}
		}
	}


	/** Use the main archive query without changing the grid's wrapper or cards. */
	private static function archive_grid_markup( string $markup ): string {
		$blocks = parse_blocks( $markup );
		$update = static function ( array &$blocks ) use ( &$update ): void {
			foreach ( $blocks as &$block ) {
				if ( 'woocommerce/product-collection' === $block['blockName'] && ! empty( $block['attrs'] ) ) {
					$block['attrs']['query']['inherit'] = true;
					$block['attrs']['query']['pages']   = 0;
					$block['attrs']['collection']       = 'woocommerce/product-collection/product-catalog';
					unset( $block['attrs']['query']['woocommerceHandPickedProducts'] );
				}
				$update( $block['innerBlocks'] );
			}
		};
		$update( $blocks );
		return serialize_blocks( $blocks );
	}


	/**
	 * Write the page that holds a store listing or grid as the theme's product archive
	 * template: the page template with the page's own blocks in place of its
	 * content, so WooCommerce's shop archive renders the imported listing.
	 * A theme without a page template has no archive design to derive.
	 *
	 * @param array<string,mixed>                                                $plan    Resolved plan.
	 * @param int|string                                                         $index   Page index.
	 * @param array<int,array{offset:int|null,search:string,replacement:string}> $patches Bindings applied to the page.
	 * @param string                                                             $term    Category the source page lists.
	 * @throws InvalidArgumentException When archive assets cannot be resolved.
	 */
	private static function write_product_archive_template( array &$plan, int|string $index, array $patches, string $term = '' ): void {
		// The plan assigns a template slug; its shell is the `templates/<slug>.html` write.
		$page            = $plan['pages'][ $index ];
		$assigned        = (string) ( $page['metadata']['post_meta']['_wp_page_template'] ?? '' );
		$template_target = 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $assigned ) && 'default' !== $assigned ? 'templates/' . $assigned . '.html' : 'templates/page.html';
		$template        = null;
		$existing        = null;
		foreach ( $plan['writes'] ?? array() as $write_index => $candidate ) {
			$target = is_array( $candidate ) ? ( $candidate['target_path'] ?? null ) : null;
			if ( $template_target === $target && 'utf8' === ( $candidate['payload']['encoding'] ?? null ) && is_string( $candidate['canonical_payload'] ?? null ) ) {
				$template = $candidate['canonical_payload'];
			}
			if ( Static_Site_Importer_Woo_Product_Listing_Materializer::ARCHIVE_TEMPLATE === $target ) {
				$existing = $write_index;
			}
		}
		if ( null === $template ) {
			return;
		}
		// Theme files publish like every other template write: the canonical
		// (token-bearing) page markup in the page template's canonical shell,
		// resolved through the plan's portable template projection. The page's
		// resolved markup holds build-host Media Library and theme URLs, which
		// only the database search-replace rewrites on export.
		$canonical = Static_Site_Importer_Site_Plan_Preparation::splice_canonical_markup( $plan, (string) ( $page['resolved_block_markup'] ?? '' ), (string) ( $page['canonical_block_markup'] ?? '' ), $patches );
		$content   = self::archive_title_markup( $canonical, $term );
		$count     = 0;
		$markup    = (string) preg_replace_callback( '/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/s', static fn(): string => $content, $template, 1, $count );
		if ( 1 !== $count || '' === $content ) {
			return;
		}
		// The archive title shows the page's own title where no category is
		// open, so the page takes its visible heading, not its document title.
		// A homepage that lists the products is not the shop page: its heading
		// is a headline, and it keeps its own title.
		$heading = '' === trim( $term ) && empty( $page['entrypoint'] ) ? self::page_heading( $canonical ) : '';
		if ( '' !== $heading ) {
			$plan['pages'][ $index ]['title'] = $heading;
		}
		// The source page's portable identity travels with the template as block
		// metadata on its first block, never a destination-specific post ID.
		$identity = (string) ( $page['reconciliation_identity'] ?? '' );
		if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $identity ) ) {
			$markup = (string) preg_replace_callback(
				'/<!-- wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(?:\s+(\{.*?\}))?\s+(\/)?-->/s',
				static function ( array $matches ) use ( $identity ): string {
					$attrs = '' !== ( $matches[2] ?? '' ) ? json_decode( $matches[2], true ) : array();
					$attrs = is_array( $attrs ) ? $attrs : array();
					$attrs['metadata'][ Static_Site_Importer_Product_Grid_Runtime::ARCHIVE_DOCUMENT_KEY ] = $identity;
					return '<!-- wp:' . $matches[1] . ' ' . serialize_block_attributes( $attrs ) . ' ' . ( $matches[3] ?? '' ) . '-->';
				},
				$markup,
				1
			);
		}
		try {
			$published = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver::resolveWritePayload( $markup, $plan['reference_tokens'] ?? array(), (string) ( $plan['resolution']['theme_uri'] ?? '' ), Static_Site_Importer_Woo_Product_Listing_Materializer::ARCHIVE_TEMPLATE, $plan['resolution']['attachment_resolutions'] ?? array() );
		} catch ( InvalidArgumentException $error ) {
			// The plan's own reference table must cover every token it emitted.
			// ssi-error-class: integrity
			throw new InvalidArgumentException( 'product_archive_asset_token_unresolved', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the internal resolver exception, not browser output.
		}
		$write = array(
			'kind'                    => 'theme_template',
			'source_path'             => (string) $page['source_path'],
			'target_path'             => Static_Site_Importer_Woo_Product_Listing_Materializer::ARCHIVE_TEMPLATE,
			'payload'                 => array(
				'encoding' => 'utf8',
				'data'     => $published,
			),
			'payload_hash'            => hash( 'sha256', $published ),
			'canonical_payload'       => $markup,
			'canonical_payload_hash'  => hash( 'sha256', $markup ),
			'reconciliation_identity' => hash( 'sha256', 'theme-template:' . Static_Site_Importer_Woo_Product_Listing_Materializer::ARCHIVE_TEMPLATE ),
		);
		if ( null === $existing ) {
			$plan['writes'][] = $write;
		} else {
			$plan['writes'][ $existing ] = $write;
		}
	}


	/** The text of a page's first `h1` heading block. */
	private static function page_heading( string $markup ): string {
		if ( 1 !== preg_match( '/<!-- wp:heading(?:\s+\{.*?\})?\s+-->\s*(<h1\b.*?)<!-- \/wp:heading -->/is', $markup, $heading ) ) {
			return '';
		}
		return self::heading_text( $heading[1] );
	}


	/** A heading's text on one line, with a line break read as a space. */
	private static function heading_text( string $html ): string {
		$text = wp_strip_all_tags( (string) preg_replace( '/<br\b[^>]*>/i', ' ', $html ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}


	/**
	 * Title the archive with the category it shows. The source page's heading
	 * naming its own category becomes the archive title, keeping the heading's
	 * level and attributes, so every category and the shop show their own.
	 * A page listing no category, such as a brand's products, is titled by
	 * its page heading, which names what that page lists.
	 *
	 * @param string $markup Archive page markup.
	 * @param string $term   Category the source page lists.
	 */
	private static function archive_title_markup( string $markup, string $term ): string {
		$pattern = '/<!-- wp:heading(?:\s+(\{.*?\}))?\s+-->(.*?)<!-- \/wp:heading -->/s';
		$text    = static fn( string $heading ): string => strtolower( self::heading_text( $heading ) );
		$name    = strtolower( trim( $term ) );
		if ( '' === $name ) {
			$name = strtolower( self::page_heading( $markup ) );
		}
		if ( '' === $name ) {
			return $markup;
		}
		return (string) preg_replace_callback(
			$pattern,
			static function ( array $matches ) use ( $name, $text ): string {
				if ( $text( $matches[2] ) !== $name ) {
					return $matches[0];
				}
				$attrs = '' !== $matches[1] ? json_decode( $matches[1], true ) : array();
				$attrs = array_merge(
					is_array( $attrs ) ? $attrs : array(),
					array(
						'type'       => 'archive',
						'showPrefix' => false,
					)
				);
				if ( ! isset( $attrs['level'] ) && 1 === preg_match( '/^\s*<h([1-6])\b/i', $matches[2], $level ) ) {
					$attrs['level'] = (int) $level[1];
				}
				return '<!-- wp:query-title ' . serialize_block_attributes( $attrs ) . ' /-->';
			},
			$markup
		);
	}


	/** Withhold replaced photos only when an attachment owns them and no served document needs the theme copy. */
	public static function prune_replaced_product_photos( array &$state ): void {
		$aliases = Static_Site_Importer_Product_Field_Blocks::image_identities( $state );
		foreach ( $state['plan']['assets'] ?? array() as $asset ) {
			$target = $asset['target_path'];
			if ( empty( $state['replaced_product_photo_targets'][ $target ] ) ) {
				continue;
			}
			$attachment = $state['resolved']['resolution']['attachment_resolutions'][ $asset['token'] ]['id'] ?? 0;
			$identity   = $aliases[ $asset['source_path'] ] ?? '/' . ltrim( $asset['source_path'], '/' );
			$references = array_keys( array_filter( $aliases, static fn( string $value ): bool => $identity === $value ) );
			foreach ( $references as $url ) {
				if ( function_exists( 'get_posts' ) && ! $attachment ) {
					$ids        = get_posts(
						array(
							'post_type'      => 'attachment',
							'post_status'    => 'inherit',
							'fields'         => 'ids',
							'posts_per_page' => 1,
							'meta_key'       => '_static_site_importer_source_image',
							'meta_value'     => $url,
						)
					);
					$attachment = (int) ( $ids[0] ?? 0 );
				}
			}
			if ( ! $attachment ) {
				continue;
			}
			$documents = array();
			foreach ( $state['ordered_pages'] ?? array() as $page ) {
				$documents[] = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page ) ?? '';
			}
			foreach ( $state['resolved']['writes'] ?? array() as $write ) {
				if ( 'utf8' === ( $write['payload']['encoding'] ?? '' ) ) {
					$documents[] = $write['payload']['data'];
				}
			}
			foreach ( $documents as $document ) {
				foreach ( $references as $url ) {
					if ( str_contains( $document, $url ) ) {
						continue 3;
					}
				}
			}
			foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
				if ( $target === $write['target_path'] && 'theme_asset' === ( $write['kind'] ?? '' ) ) {
					unset( $state['resolved']['writes'][ $index ] );
				}
			}
		}
	}


	/**
	 * Record the document that styles store views, so that the views keep their
	 * design when the owner deletes or unpublishes its product. A re-import keeps
	 * the recorded document for as long as it still captures it.
	 *
	 * @param array<mixed> $state Materialization state with all imported posts.
	 */
	public static function record_store_document( array &$state ): bool {
		$option   = Static_Site_Importer_Product_Grid_Runtime::STORE_DOCUMENTS_OPTION;
		$theme    = basename( $state['theme_dir'] );
		$previous = get_option( $option, array() );
		$previous = is_array( $previous ) ? $previous : array();
		$captured = array_filter( $state['page_ids'], static fn( $id ): bool => 'product' === get_post_type( (int) $id ) );
		$id       = $captured[ $previous[ $theme ]['identity'] ?? '' ] ?? ( $captured ? min( $captured ) : Static_Site_Importer_Product_Grid_Runtime::first_store_document_id() );
		$records  = array_filter( array( $theme => Static_Site_Importer_Product_Grid_Runtime::describe_document( (int) $id ) ) + $previous );
		if ( $records === $previous ) {
			return true;
		}
		Static_Site_Importer_Persistence_Journal::journal_option( $state, $option );
		return Static_Site_Importer_Site_Plan_Persistence::write_option( $option, $records );
	}

	/**
	 * Consolidate identical bound documents. The most common layout becomes
	 * `single-product`, even when no layout repeats, so every product the
	 * capture never visited renders in the site's own chrome. That default
	 * serves other products, so a layout that still names one of its own
	 * products literally (an unbound image alt, description or share link)
	 * never becomes it. Without a neutral layout, the default is the captured
	 * frame: its wrappers and live fields only. A one-off layout that is product neutral too and
	 * shows nothing the default lacks is a rendition of the same design
	 * (capture geometry, carousel anchors, content-length controls), so the
	 * default serves its product as well. Every other repeated layout becomes
	 * one assignable custom template. Only the other one-off layouts keep
	 * their per-product override.
	 */
	public static function share_product_templates( array &$state ) {
		$groups    = array();
		$documents = array();
		$served    = array();
		foreach ( $state['ordered_pages'] as $index => $page ) {
			if ( 'product' !== ( $page['post_type'] ?? '' ) || empty( $page['product_data'] ) || empty( $page['served_template'] ) ) {
				continue;
			}
			$markup = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page );
			// Captured trails resolve by route, so they never make a document unique.
			$hash               = hash( 'sha256', Static_Site_Importer_Product_Layout::without_trail( $markup ) );
			$groups[ $hash ][]  = $index;
			$documents[ $hash ] = $documents[ $hash ] ?? $markup;
			$served[]           = $markup;
		}
		// The most common layout is the default; ties are stable in source order.
		uasort( $groups, static fn( $a, $b ) => count( $b ) <=> count( $a ) );
		$default = null;
		foreach ( $groups as $hash => $members ) {
			if ( self::is_product_neutral( $state, $members, $documents[ $hash ] ) ) {
				$default = $hash;
				break;
			}
		}
		if ( null !== $default ) {
			$shown = self::shown_content( $documents[ $default ] );
			foreach ( $groups as $hash => $members ) {
				if ( $default === $hash || 1 !== count( $members ) ) {
					continue;
				}
				$candidate = $documents[ $hash ];
				if ( str_contains( $candidate, '"blocksEngineBreadcrumbTrail"' ) || str_contains( $documents[ $default ], '"blocksEngineBreadcrumbTrail"' ) ) {
					// Route-specific labels may differ. Links, styles and field bindings must agree.
					if ( Static_Site_Importer_Product_Layout::without_trail( $candidate ) !== Static_Site_Importer_Product_Layout::without_trail( $documents[ $default ] ) ) {
						continue;
					}
				}
				if ( ! array_diff( self::shown_content( $candidate ), $shown ) && self::is_product_neutral( $state, $members, $candidate ) ) {
					$groups[ $default ] = array_merge( $groups[ $default ], $members );
					unset( $groups[ $hash ] );
				}
			}
		}
		if ( null === $default && $groups ) {
			$frame = Static_Site_Importer_Product_Layout::shared_default( $served, $state );
			if ( null === $frame ) {
				$members = array_merge( ...array_values( $groups ) );
				$frame   = Static_Site_Importer_Product_Layout::live_frame( $served, static fn( string $markup ): bool => self::names_no_product( $state, $members, $markup ) );
			}
			if ( null !== $frame ) {
				$source = $state['ordered_pages'][ reset( $groups )[0] ]['source_path'];
				$frame  = self::share_menu_box( $state, $frame, $source, array_merge( ...array_values( $groups ) ) );
				if ( is_wp_error( $frame ) ) {
					return $frame;
				}
				$result = self::write_product_template( $state, 'templates/single-product.html', $source, $frame );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		$layout = 1;
		foreach ( $groups as $hash => $members ) {
			if ( $default === $hash ) {
				$slug = 'single-product';
			} else {
				$slug = 1 < count( $members ) ? 'single-product-shared-' . substr( $hash, 0, 12 ) : null;
			}
			if ( null === $slug ) {
				++$layout;
				continue;
			}
			$shared = self::share_product_template( $state, $members, $slug, $default === $hash ? null : 'Product layout ' . $layout );
			if ( is_wp_error( $shared ) ) {
				return $shared;
			}
			++$layout;
		}
		return true;
	}


	/**
	 * Keep the menu box a default frame repeats from its captured pages in one
	 * template part that all of them reference. Blocks Engine shares repeated
	 * markup before this frame exists. At most one part is added: an owner would
	 * not recognise the product layout in fragments.
	 *
	 * @param array<mixed> $state   Materialization state.
	 * @param int[]        $members Page indexes of the captured products.
	 * @return string|WP_Error The frame, with the reference when the box is shared.
	 */
	private static function share_menu_box( array &$state, string $frame, string $source, array $members ) {
		$documents = array();
		foreach ( $members as $index ) {
			$documents[ $index ] = (string) Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][ $index ] );
		}
		$box = Static_Site_Importer_Product_Layout::repeated_menu_box( $frame, $documents );
		if ( null === $box || null === Static_Site_Importer_Product_Layout::part_reference( '', $frame ) ) {
			return $frame;
		}
		$parts = array();
		foreach ( $state['resolved']['writes'] ?? array() as $write ) {
			if ( preg_match( '~^parts/([^/]+)\.html$~D', $write['target_path'], $match ) ) {
				$parts[ $match[1] ] = 'utf8' === ( $write['payload']['encoding'] ?? '' ) ? trim( $write['payload']['data'] ) : '';
			}
		}
		$slug = array_search( $box, $parts, true );
		if ( false === $slug ) {
			$slug = 'product-page-menu';
			for ( $number = 2; isset( $parts[ $slug ] ); ++$number ) {
				$slug = 'product-page-menu-' . $number;
			}
			if ( ! Static_Site_Importer_Template_Writer::register_template_part( $state, $slug, 'Product page menu' ) ) {
				return $frame;
			}
			$written = self::write_product_template( $state, 'parts/' . $slug . '.html', $source, $box );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}
		$reference = (string) Static_Site_Importer_Product_Layout::part_reference( (string) $slug, $frame );
		foreach ( $documents as $index => $document ) {
			if ( ! str_contains( $document, $box ) ) {
				continue;
			}
			$page = $state['ordered_pages'][ $index ];
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $page['served_template'] );
			$written = Static_Site_Importer_Site_Plan_Persistence::write_served_document( $state, $page, str_replace( $box, $reference, $document ) );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}
		return str_replace( $box, $reference, $frame );
	}

	/**
	 * Words and image sources a served document shows outside its bound
	 * product fields, which render as self-closing blocks.
	 *
	 * @return string[]
	 */
	private static function shown_content( string $markup ): array {
		preg_match_all( '/<img\b[^>]*\bsrc=["\x27]([^"\x27]+)["\x27]/i', $markup, $sources );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Compare text in standalone producer consumers too.
		$text  = html_entity_decode( strip_tags( str_replace( '<', ' <', preg_replace( '/<!--.*?-->/s', ' ', $markup ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$words = false === $words ? array() : $words;
		return array_values( array_unique( array_merge( $words, $sources[1] ) ) );
	}

	/**
	 * Check for captured breadcrumb trails and literal product names.
	 *
	 * @param array<mixed> $state   Materialization state.
	 * @param int[]        $members Page indexes served by the document.
	 */
	private static function is_product_neutral( array $state, array $members, string $markup ): bool {
		if ( str_contains( $markup, '"blocksEngineBreadcrumbTrail"' ) ) {
			$markup = Static_Site_Importer_Product_Layout::without_trail( $markup );
			if ( self::shown_content( $markup ) || preg_match( '/blocksEngineBreadcrumbTrail|productId|href=|src=/', $markup ) ) {
				return false;
			}
		}
		return self::names_no_product( $state, $members, $markup );
	}

	/** @param int[] $members Page indexes of the products to look for. */
	private static function names_no_product( array $state, array $members, string $markup ): bool {
		$text = html_entity_decode( $markup, ENT_QUOTES, 'UTF-8' );
		foreach ( $members as $index ) {
			$name = trim( (string) ( $state['ordered_pages'][ $index ]['product_data']['name'] ?? '' ) );
			if ( '' !== $name && ( str_contains( $text, $name ) || str_contains( $text, rawurlencode( $name ) ) || str_contains( $text, str_replace( '%20', '+', rawurlencode( $name ) ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Serve products from one template; a titled template is assigned per product.
	 *
	 * @param array<mixed> $state   Materialization state.
	 * @param int[]        $members Ordered page indexes with identical documents.
	 * @return true|WP_Error
	 */
	private static function share_product_template( array &$state, array $members, string $slug, ?string $title ) {
		$target = 'templates/' . $slug . '.html';
		$markup = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $state['ordered_pages'][ $members[0] ] );
		if ( null !== $title ) {
			$registered = Static_Site_Importer_Template_Writer::register_custom_template( $state, $slug, $title, 'product' );
			if ( is_wp_error( $registered ) ) {
				return $registered;
			}
		}
		$result = self::write_product_template( $state, $target, $state['ordered_pages'][ $members[0] ]['source_path'], $markup );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $members as $index ) {
			$obsolete = $state['ordered_pages'][ $index ]['served_template'];
			foreach ( $state['resolved']['writes'] ?? array() as $key => $write ) {
				if ( in_array( $write['target_path'], array( $obsolete, $target ), true ) ) {
					unset( $state['resolved']['writes'][ $key ] );
				}
			}
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $obsolete );
			if ( ! unlink( $state['theme_dir'] . '/' . $obsolete ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Journaled obsolete template removal.
				return new WP_Error( 'whole_page_route_template_remove_failed' );
			}
			foreach ( $state['applied']['files'] as $key => $file ) {
				if ( ( $file['target_path'] ?? '' ) === $obsolete ) {
					unset( $state['applied']['files'][ $key ] );
				}
			}
			$state['ordered_pages'][ $index ]['served_template'] = $target;
			$post = (int) ( $state['source_ids'][ (string) $state['ordered_pages'][ $index ]['source_path'] ] ?? 0 );
			if ( null !== $title && ( $post <= 0 || ! Static_Site_Importer_Site_Plan_Persistence::write_post_meta( $post, '_wp_page_template', $slug ) ) ) {
				return new WP_Error( 'whole_page_shared_template_assignment_failed' );
			}
		}
		return true;
	}


	/** Journal the generated file just like the per-product templates. */
	private static function write_product_template( array &$state, string $target, string $source, string $markup ) {
		Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $target );
		$written = Static_Site_Importer_Site_Plan_Persistence::write_file(
			$state['theme_dir'],
			array(
				'target_path' => $target,
				'source_path' => $source,
				'payload'     => array(
					'encoding' => 'utf8',
					'data'     => $markup,
				),
			),
			null,
			null,
			$state['runtime_asset_tokens'] ?? array()
		);
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		$state['applied']['files'][] = $written;
		return true;
	}

	/** Bind the provider-owned document and track replaced source photos. */
	public static function bind_document( string $markup, string $post_type, array &$state, array $page ): string {
		if ( 'product' === $post_type && ! empty( $page['product_data'] ) ) {
			$presentations = array();
			$identities    = Static_Site_Importer_Product_Field_Blocks::image_identities( $state );
			$original      = $markup;
			$markup        = Static_Site_Importer_Product_Field_Blocks::bind_document( $markup, $page['product_data'], $presentations, $identities, Static_Site_Importer_Product_Field_Blocks::undisplayed_image_identities( $state, $identities ) );
			if ( $original !== $markup && str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) ) {
				foreach ( $state['plan']['assets'] ?? array() as $asset ) {
					$identity          = $identities[ $asset['source_path'] ] ?? '/' . ltrim( $asset['source_path'], '/' );
					$product_sources   = array_merge( array_column( $page['product_data']['images'] ?? array(), 'src' ), array_column( $page['product_data']['gallery']['images'] ?? array(), 'src' ) );
					$product_sources[] = $page['product_data']['image'] ?? '';
					foreach ( $product_sources as $source_url ) {
						if ( ( $identities[ $source_url ] ?? $source_url ) === $identity ) {
							$state['replaced_product_photo_targets'][ $asset['target_path'] ] = true;
						}
					}
					foreach ( $identities as $url => $resource ) {
						if ( $identity === $resource && str_contains( $original, $url ) && ! str_contains( $markup, $url ) ) {
							$state['replaced_product_photo_targets'][ $asset['target_path'] ] = true;
						}
					}
				}
			}
			$markup = Static_Site_Importer_Product_Layout::with_store_notices( $markup );
		}
		return $markup;
	}

	/** Match a shared fragment in a provider-owned document. */
	public static function match_fragment( string $fragment, string $content ): string {
		// A page that owns its product persists the fragment as written. The
		// product's own document binds it to the current product instead.
		if ( '' !== $fragment && ! str_contains( $content, $fragment ) && str_contains( $fragment, 'wp:woocommerce/single-product' ) && str_contains( $content, 'wp:woocommerce/single-product' ) ) {
			$fragment                                   = Static_Site_Importer_Product_Field_Blocks::bind_document( $fragment, array() );
			$binding_report['replacement_block_markup'] = $fragment;
		}
		return $fragment;
	}

	/** Project the selected catalog page into the native shop archive. */
	public static function project_archive( array $plan, array $documents, array $projection ): array {
		$page_patches  = array();
		$archive_pages = array();
		foreach ( $projection as list( $binding, $group, $patch ) ) {
			if ( ! in_array( $group, array( 'templates', 'template_parts' ), true ) ) {
				$patch['replacement']                      = $binding['archive_replacement_block_markup'] ?? ( 'commerce_product_grid' === ( $binding['role'] ?? '' ) ? self::archive_grid_markup( $patch['replacement'] ) : $patch['replacement'] );
				$page_patches[ $binding['source_path'] ][] = $patch;
			}
			if ( 'pages' === $group && in_array( $binding['role'] ?? '', array( 'commerce_listing', 'commerce_product_grid' ), true ) ) {
				$source                   = $binding['source_path'];
				$archive_pages[ $source ] = array(
					'listing' => ( $archive_pages[ $source ]['listing'] ?? false ) || 'commerce_listing' === $binding['role'],
					'count'   => max( $archive_pages[ $source ]['count'] ?? 0, (int) ( $binding['archive_product_count'] ?? 0 ) ),
					'term'    => (string) ( $binding['archive_term_name'] ?? $archive_pages[ $source ]['term'] ?? '' ),
				);
			}
		}
		// Prefer listing pages over grid-only pages, then pages listing a
		// category, the archive's own subject, then the largest adopted grid
		// and first source path, never processing order.
		$archive_sources = array_keys( $archive_pages );
		usort(
			$archive_sources,
			static function ( string $left, string $right ) use ( $archive_pages ): int {
				$listing = $archive_pages[ $right ]['listing'] <=> $archive_pages[ $left ]['listing'];
				if ( 0 !== $listing ) {
					return $listing;
				}
				$category = ( '' !== $archive_pages[ $right ]['term'] ) <=> ( '' !== $archive_pages[ $left ]['term'] );
				if ( 0 !== $category ) {
					return $category;
				}
				$count = $archive_pages[ $right ]['count'] <=> $archive_pages[ $left ]['count'];
				return 0 !== $count ? $count : strcmp( $left, $right );
			}
		);
		if ( array() !== $archive_sources ) {
			$source_path = $archive_sources[0];
			self::write_product_archive_template( $plan, $documents[ $source_path ]['index'], $page_patches[ $source_path ], $archive_pages[ $source_path ]['term'] );
		}
		return $plan;
	}

	/** Expose the native collection block for a mapped shop finding. */
	public static function collection_block( string $block, string $provider ): string {
		return 'woocommerce' === $provider ? 'woocommerce/product-collection' : $block;
	}

	/** Describe the installed provider runtime in the companion owner's README. */
	public static function inventory_lines( array $lines ): array {
		$lines[] = '- Imported product cards: a WooCommerce product loop that repeats an imported card fills that card for each product and keeps the source grid layout.';
		return $lines;
	}
}
