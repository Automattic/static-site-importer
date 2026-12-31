<?php
/**
 * Block template writes for site plan persistence.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

/** Writes whole-page templates, handoff aliases and template-part bindings. */
final class Static_Site_Importer_Template_Writer {
	/**
	 * Register a custom template in the pending theme.json write.
	 *
	 * @param array<mixed> $state Materialization state.
	 * @return true|WP_Error
	 */
	public static function register_custom_template( array &$state, string $slug, string $title, string $post_type ) {
		$entry = array(
			'name'      => $slug,
			'title'     => $title,
			'postTypes' => array( $post_type ),
		);
		return self::rewrite_theme_list( $state, 'customTemplates', static fn( array $templates ): array => array_merge( $templates, array( $entry ) ) )
			? true
			: new WP_Error( 'whole_page_shared_template_registration_failed' );
	}

	/**
	 * Name a template part in the pending theme.json.
	 *
	 * @param array<mixed> $state Materialization state.
	 * @return bool Whether a pending theme.json now names the part.
	 */
	public static function register_template_part( array &$state, string $slug, string $title ): bool {
		$entry = (object) array(
			'name'  => $slug,
			'title' => $title,
			'area'  => 'uncategorized',
		);
		return self::rewrite_theme_list( $state, 'templateParts', static fn( array $parts ): array => array_merge( $parts, array( $entry ) ) );
	}

	/**
	 * Rewrite one list, such as `customTemplates`, in the pending theme.json write.
	 *
	 * @param array<mixed>                         $state    Materialization state.
	 * @param string                               $property Top-level theme.json key.
	 * @param callable(array<mixed>): array<mixed> $change   Returns the new list.
	 * @return bool Whether a pending theme.json now carries the list.
	 */
	private static function rewrite_theme_list( array &$state, string $property, callable $change ): bool {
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
			$entries = is_array( $theme->$property ?? null ) ? $theme->$property : array();
			$changed = $change( $entries );
			if ( $changed === $entries ) {
				return true;
			}
			$theme->$property = $changed;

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
		return false;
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
		$bind = Static_Site_Importer_Entity_Materializer_Registry::operation( 'whole_page_markup' );
		if ( null !== $bind ) {
			$markup = $bind( $markup, $post_type, $state, $page );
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

		// A page template no longer serves this page: neither the one the
		// hierarchy finds by slug nor the one the plan assigned to it. Keep each
		// only if a planned page still uses it (shared templates stay intact).
		$assigned = (string) ( $page['metadata']['post_meta']['_wp_page_template'] ?? '' );
		$unused   = array( 'page-' . $route_slug );
		if ( 1 === preg_match( '/^page-[a-z0-9-]+$/D', $assigned ) ) {
			$unused[] = $assigned;
		}
		foreach ( array_unique( $unused ) as $page_template ) {
			$shared = false;
			foreach ( $state['ordered_pages'] as $other ) {
				$other_template = $other['metadata']['post_meta']['_wp_page_template'] ?? '';
				if ( ( $other['source_path'] ?? '' ) !== $source && empty( $other['served_template'] ) && ( $page_template === $other_template || 'page-' . ( $other['slug'] ?? '' ) === $page_template ) ) {
					$shared = true;
				}
			}
			$removed = $shared ? true : self::remove_page_template( $state, $page_template );
			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
		}
		$target = 'templates/single-' . $post_type . '-' . $slug . '.html';
		$markup = self::portable_template_markup( $state, $markup, $target );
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

	/**
	 * Drop a page template no page uses: its pending write, its file from an
	 * earlier import and its entry in the editor's template picker.
	 *
	 * @param array<mixed> $state Materialization state.
	 * @return true|WP_Error
	 */
	private static function remove_page_template( array &$state, string $slug ) {
		$target = 'templates/' . $slug . '.html';
		foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
			if ( 'theme_template' === ( $write['kind'] ?? '' ) && $target === $write['target_path'] ) {
				unset( $state['resolved']['writes'][ $index ] );
			}
		}
		if ( is_file( $state['theme_dir'] . '/' . $target ) ) {
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $state['theme_dir'] . '/' . $target );
			if ( ! unlink( $state['theme_dir'] . '/' . $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Transactional local theme file removal.
				return new WP_Error( 'whole_page_route_template_remove_failed' );
			}
		}
		// A plan without a theme.json write lists no template to drop.
		self::rewrite_theme_list( $state, 'customTemplates', static fn( array $templates ): array => array_values( array_filter( $templates, static fn( $template ): bool => ( $template->name ?? '' ) !== $slug ) ) );
		return true;
	}

	/**
	 * Publish a page document as a theme template the way the plan publishes
	 * every other template: each asset URL the plan resolved (theme assets and
	 * plan Media Library attachments) returns to its site-plan token, and
	 * Media Library images keep their attachment ID. The generated theme
	 * runtime resolves the tokens on whichever host serves the theme. A page's
	 * resolved or materialized markup holds absolute build-host URLs, which
	 * export rewrites only in the database, never in theme files.
	 *
	 * @param array<mixed> $state Materialization state.
	 */
	public static function portable_template_markup( array $state, string $markup, string $target ): string {
		$plan        = is_array( $state['resolved'] ?? null ) ? $state['resolved'] : array();
		$tokens      = is_array( $plan['reference_tokens'] ?? null ) ? $plan['reference_tokens'] : array();
		$theme_uri   = (string) ( $plan['resolution']['theme_uri'] ?? '' );
		$attachments = is_array( $plan['resolution']['attachment_resolutions'] ?? null ) ? $plan['resolution']['attachment_resolutions'] : array();
		if ( array() === $tokens || '' === $theme_uri ) {
			return $markup;
		}
		$references = array_filter( \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver::references( $tokens, $theme_uri, $attachments ), static fn( $url ): bool => is_string( $url ) && '' !== $url );
		$canonical  = strtr( $markup, array_flip( $references ) );
		return \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver::resolveWritePayload( $canonical, $tokens, $theme_uri, $target, $attachments );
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
