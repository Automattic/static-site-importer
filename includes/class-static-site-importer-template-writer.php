<?php
/**
 * Block template writes for site plan persistence.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Writes shared product templates, whole-page templates, handoff aliases and template-part bindings. */
final class Static_Site_Importer_Template_Writer {
	/**
	 * Consolidate identical bound documents. The most common layout becomes
	 * `single-product`; every other repeated layout becomes one assignable
	 * custom template. Only one-off layouts keep their per-product override.
	 */
	public static function share_product_templates( array &$state ) {
		$groups = array();
		foreach ( $state['ordered_pages'] as $index => $page ) {
			if ( 'product' !== ( $page['post_type'] ?? '' ) || empty( $page['product_data'] ) || empty( $page['served_template'] ) ) {
				continue;
			}
			$markup                                = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page );
			$groups[ hash( 'sha256', $markup ) ][] = $index;
		}
		// The most common layout is the default; ties are stable in source order.
		uasort( $groups, static fn( $a, $b ) => count( $b ) <=> count( $a ) );
		$layout = 1;
		foreach ( $groups as $hash => $members ) {
			if ( 1 === $layout ) {
				$slug = 1 < count( $members ) || 1 === count( $groups ) ? 'single-product' : null;
			} else {
				$slug = 1 < count( $members ) ? 'single-product-shared-' . substr( $hash, 0, 12 ) : null;
			}
			if ( null === $slug ) {
				++$layout;
				continue;
			}
			$shared = self::share_product_template( $state, $members, $slug, 1 === $layout ? null : 'Product layout ' . $layout );
			if ( is_wp_error( $shared ) ) {
				return $shared;
			}
			++$layout;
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
			$registered = self::register_custom_template( $state, $slug, $title, 'product' );
			if ( is_wp_error( $registered ) ) {
				return $registered;
			}
		}
		Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $target );
		$written = Static_Site_Importer_Site_Plan_Persistence::write_file(
			$state['theme_dir'],
			array(
				'target_path' => $target,
				'source_path' => $state['ordered_pages'][ $members[0] ]['source_path'],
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

	/**
	 * Register a custom template in the pending theme.json write.
	 *
	 * @param array<mixed> $state Materialization state.
	 * @return true|WP_Error
	 */
	private static function register_custom_template( array &$state, string $slug, string $title, string $post_type ) {
		foreach ( $state['resolved']['writes'] ?? array() as $key => $write ) {
			if ( 'theme.json' !== ( $write['target_path'] ?? '' ) || 'utf8' !== ( $write['payload']['encoding'] ?? '' ) ) {
				continue;
			}
			$path = $state['theme_dir'] . '/theme.json';
			// Decode to objects so the round trip preserves empty JSON objects.
			$theme = json_decode( $state['composed_theme_writes'][ $path ] ?? $write['payload']['data'] );
			if ( ! $theme instanceof stdClass ) {
				break;
			}
			$theme->customTemplates   = is_array( $theme->customTemplates ?? null ) ? $theme->customTemplates : array(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- theme.json schema key.
			$theme->customTemplates[] = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- theme.json schema key.
				'name'      => $slug,
				'title'     => $title,
				'postTypes' => array( $post_type ),
			);

			$data = wp_json_encode( $theme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $data ) ) {
				break;
			}
			$data .= "\n";
			$state['resolved']['writes'][ $key ]['payload']['data'] = $data;
			$state['resolved']['writes'][ $key ]['payload_hash']    = hash( 'sha256', $data );
			if ( isset( $state['composed_theme_writes'][ $path ] ) ) {
				$state['composed_theme_writes'][ $path ] = $data;
			}
			return true;
		}
		return new WP_Error( 'whole_page_shared_template_registration_failed' );
	}

	/** Copy admitted provider template aliases after route-link rewriting, before journaled writes. */
	public static function append_handoff_template_aliases( array &$state ): void {
		$writes = $state['resolved']['writes'];
		foreach ( $state['handoff_template_aliases'] ?? array() as $target => $template ) {
			if ( ! is_string( $target ) || ! preg_match( '~^templates/[a-z0-9-]+\.html$~D', $target ) ) {
				continue;
			}
			foreach ( $writes as $write ) {
				if ( 'theme_template' !== ( $write['kind'] ?? '' ) || $template !== $write['target_path'] ) {
					continue;
				}
				$write['target_path']             = $target;
				$write['reconciliation_identity'] = hash( 'sha256', $write['source_path'] . "\n" . $target );
				$state['resolved']['writes'][]    = $write;
				break;
			}
		}
	}

	/**
	 * Serve a provider-owned post through its own single template (WordPress's
	 * single-{post_type}-{slug} hierarchy), so the post keeps its own content and
	 * the template carries the final page document, editable in the Site Editor.
	 *
	 * @param array<mixed>        $state Materialization state.
	 * @param array<string,mixed> $page  Final resolved page.
	 * @return string|WP_Error Persisted template document.
	 */
	public static function write_whole_page_template( array &$state, int $destination, string $source, array &$page ) {
		$post_type = (string) get_post_type( $destination );
		$slug      = get_post_field( 'post_name', $destination );
		$markup    = (string) ( $page['materialized_block_markup'] ?? $page['resolved_block_markup'] ?? '' );
		if ( ! is_string( $slug ) || '' === $slug || sanitize_title( $slug ) !== $slug || sanitize_key( $post_type ) !== $post_type || '' === $markup ) {
			return new WP_Error( 'whole_page_template_target_invalid' );
		}
		if ( 'product' === $post_type && ! empty( $page['product_data'] ) ) {
			$presentations = array();
			$identities    = Static_Site_Importer_Product_Field_Blocks::image_identities( $state );
			$original      = $markup;
			$markup        = Static_Site_Importer_Product_Field_Blocks::bind_document( $markup, $page['product_data'], $presentations, $identities, Static_Site_Importer_Product_Field_Blocks::undisplayed_image_identities( $state, $identities ), Static_Site_Importer_Product_Field_Blocks::source_css( $state ) );
			if ( $original !== $markup && str_contains( $markup, 'wp:woocommerce/product-image-gallery' ) ) {
				foreach ( $state['plan']['assets'] ?? array() as $asset ) {
					$identity          = $identities[ $asset['source_path'] ] ?? '/' . ltrim( $asset['source_path'], '/' );
					$product_sources   = array_column( $page['product_data']['images'] ?? array(), 'src' );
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
		}
		// Use the route's planned shell, not a newly invented provider shell.
		$route_slug = (string) ( $page['slug'] ?? $slug );
		$route_type = (string) ( $page['post_type'] ?? 'page' );
		$candidates = array_filter(
			array(
				! empty( $page['entrypoint'] ) ? 'front-page' : null,
				$page['metadata']['post_meta']['_wp_page_template'] ?? null,
				'page' === $route_type ? 'page-' . $route_slug : 'single-' . $route_type . '-' . $route_slug,
				'page' === $route_type ? 'page' : 'single-' . $route_type,
				'page' !== $route_type ? 'single' : null,
				'index',
			),
			static fn( $candidate ): bool => is_string( $candidate ) && '' !== $candidate && 'default' !== $candidate
		);
		$writes     = $state['resolved']['writes'] ?? array();
		foreach ( $candidates as $candidate ) {
			$route_target = 'templates/' . $candidate . '.html';
			foreach ( $writes as $write ) {
				if ( 'theme_template' !== ( $write['kind'] ?? '' ) || $route_target !== $write['target_path'] || 'utf8' !== ( $write['payload']['encoding'] ?? '' ) ) {
					continue;
				}
				// Replace only the slot; preserve the shell's serialization verbatim.
				$composed = preg_replace_callback( '~<!--\s+wp:post-content\b[^>]*?(?:/-->|-->.*?<!--\s+/wp:post-content\s+-->)~s', static fn(): string => $markup, $write['payload']['data'] );
				if ( is_string( $composed ) && $composed !== $write['payload']['data'] ) {
					$markup = $composed;
				}
				break 2;
			}
		}

		// A page-specific route no longer serves this page. Keep it only if
		// another planned page explicitly uses it (shared templates stay intact).
		$obsolete = 'templates/page-' . $route_slug . '.html';
		$shared   = false;
		foreach ( $state['ordered_pages'] as $other ) {
			$other_source   = $other['source_path'] ?? '';
			$other_template = $other['metadata']['post_meta']['_wp_page_template'] ?? '';
			$other_slug     = $other['slug'] ?? '';
			$page_template  = 'page-' . $route_slug;
			if ( $source !== $other_source && ( $page_template === $other_template || $route_slug === $other_slug ) ) {
				$shared = true;
			}
		}
		if ( ! $shared ) {
			foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
				if ( 'theme_template' === ( $write['kind'] ?? '' ) && $obsolete === $write['target_path'] ) {
					unset( $state['resolved']['writes'][ $index ] );
				}
			}
			if ( is_file( $state['theme_dir'] . '/' . $obsolete ) ) {
				Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $obsolete );
				if ( ! unlink( $state['theme_dir'] . '/' . $obsolete ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Transactional local theme file removal.
					return new WP_Error( 'whole_page_route_template_remove_failed' );
				}
			}
		}
		$target = 'templates/single-' . $post_type . '-' . $slug . '.html';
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
		// The handoff now owns this template. Retire the producer's pending
		// snapshot so the later journaled theme writer cannot restore the
		// unbound page document (or keep its replaced photos referenced).
		foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
			if ( ( $write['target_path'] ?? '' ) === $target ) {
				unset( $state['resolved']['writes'][ $index ] );
			}
		}
		unset( $state['composed_theme_writes'][ $state['theme_dir'] . '/' . $target ] );
		$state['applied']['files'][] = $written;
		$page['served_template']     = $target;
		$persisted                   = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page );
		return is_string( $persisted ) && hash_equals( hash( 'sha256', $markup ), hash( 'sha256', $persisted ) ) ? $persisted : new WP_Error( 'whole_page_template_unproven' );
	}

	/** Delegate to Blocks Engine's ThemeBootstrap::templateAssetTokens(), the definition functions.php resolves. */
	public static function template_asset_tokens( array $plan ): array {
		return array_fill_keys(
			array_keys(
				\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::templateAssetTokens(
					$plan['reference_tokens'] ?? array(),
					array_merge( $plan['templates'] ?? array(), $plan['template_parts'] ?? array(), $plan['pages'] ?? array() ),
					$plan['quality']['fallbacks'] ?? array()
				)
			),
			true
		);
	}

	/**
	 * A binding owned by a template or part completes when the written surface
	 * file carries the provider fragment, the same proof a page binding gets from
	 * its persisted post content.
	 *
	 * @param array<string,mixed> $state Materialization state.
	 */
	public static function complete_template_part_entity_bindings( array &$state ): void {
		$documents = Static_Site_Importer_Site_Plan_Preparation::runtime_binding_documents( $state['resolved'] );
		foreach ( $state['applied']['runtime_declarations']['entity_bindings'] as &$binding_report ) {
			$document = $documents[ (string) ( $binding_report['source_path'] ?? '' ) ] ?? null;
			if ( ! is_array( $document ) || ! in_array( $document['group'], array( 'templates', 'template_parts' ), true ) ) {
				continue;
			}
			$target   = ( 'templates' === $document['group'] ? 'templates/' : 'parts/' ) . (string) ( $state['resolved'][ $document['group'] ][ $document['index'] ]['slug'] ?? '' ) . '.html';
			$path     = $state['theme_dir'] . '/' . $target;
			$fragment = (string) ( $binding_report['replacement_block_markup'] ?? '' );
			$content  = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the just-written local theme part to prove the binding landed.
			if ( ! is_string( $content ) || '' === $fragment || ! str_contains( $content, $fragment ) ) {
				$binding_report['status'] = 'unresolved';
				continue;
			}
			$binding_report['status']                    = 'completed';
			$binding_report['template_part']             = $target;
			$binding_report['persisted_fragment_hash']   = hash( 'sha256', $fragment );
			$binding_report['materialized_content_hash'] = hash( 'sha256', $content );
		}
		unset( $binding_report );
	}
}
