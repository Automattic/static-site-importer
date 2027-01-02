<?php
/**
 * Measured, non-gating evidence from the materialized block theme.
 *
 * @package Static_Site_Importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

if ( ! class_exists( 'Static_Site_Importer_Theme_Screenshot' ) ) {
	require_once __DIR__ . '/class-static-site-importer-theme-screenshot.php';
}

if ( ! class_exists( 'Static_Site_Importer_Unrendered_Landmarks' ) ) {
	require_once __DIR__ . '/class-static-site-importer-unrendered-landmarks.php';
}

/** Read-only measurements of theme structure and content. */
final class Static_Site_Importer_Block_Theme_Scorecard {
	/** Diagnostic type of a failing scorecard check. */
	public const FINDING_TYPE = 'block_theme_scorecard_check';

	/** Layout containers: they show only what is inside them. */
	private const LAYOUT_CONTAINERS = array( 'core/group', 'core/columns', 'core/column' );

	/** Block namespaces of the plugins that run an imported site's forms and shop. Core has neither. */
	private const PROVIDER_NAMESPACES = array( 'jetpack', 'woocommerce' );

	/**
	 * Text settings that choose how a block looks or which field it shows. Any
	 * other text setting may hold words a visitor reads (a prefix, a link text).
	 */
	private const PRESENTATION_SETTINGS = array( 'align', 'anchor', 'aspectRatio', 'backgroundColor', 'borderColor', 'className', 'fontFamily', 'fontSize', 'format', 'gradient', 'height', 'imageSizing', 'linkTarget', 'rel', 'saleBadgeAlign', 'scale', 'sizeSlug', 'tagName', 'term', 'textAlign', 'textColor', 'verticalAlignment', 'width' );

	/** Build scorecard evidence from a finalized import report. */
	public static function from_import( array $report ): array {
		$receipt                     = $report['materialization_receipt'] ?? array();
		$context                     = $receipt['scorecard_context'] ?? array();
		$context['design_system']    = $report['design_system'] ?? $receipt['design_system'] ?? array();
		$context['source_css_bytes'] = $context['design_system']['metrics']['unique_source_css_bytes'] ?? $context['source_css_bytes'] ?? null;
		$routes                      = array();
		$documents                   = array_column( $context['editability_report']['documents'] ?? array(), null, 'source_path' );
		foreach ( $receipt['wordpress'] ?? array() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( ! $id || ! function_exists( 'get_post' ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
				continue;
			}
			$routes[] = array(
				'route'                => $row['source_path'] ?? (string) $id,
				'page_type'            => 'post' === $post->post_type ? 'single' : 'page',
				'post_type'            => (string) $post->post_type,
				'slug'                 => (string) $post->post_name,
				'template'             => function_exists( 'get_page_template_slug' ) ? (string) get_page_template_slug( $id ) : '',
				'post_content'         => (string) $post->post_content,
				'editability_report'   => $documents[ $row['source_path'] ?? '' ] ?? array(),
				'unrendered_landmarks' => $context['unrendered_landmarks'][ $row['source_path'] ?? '' ] ?? array(),
			);
		}
		$context['diagnostics']          = $report['diagnostics'] ?? array();
		$context['distinct_menus']       = $context['distinct_menus'] ?? null;
		$context['site_plan']            = self::site_plan( $report );
		$context['theme_preview_status'] = $report['theme_preview']['status'] ?? null;
		if ( class_exists( 'WP_Block_Templates_Registry' ) ) {
			// Plugin-registered templates (a store's product templates) serve routes too.
			$context['registered_templates'] = array_values( array_map( static fn( $template ): string => (string) $template->slug, WP_Block_Templates_Registry::get_instance()->get_all_registered() ) );
		}
		if ( function_exists( 'get_posts' ) ) {
			$context['saved_navigation_ids'] = array_map(
				'intval',
				get_posts(
					array(
						'post_type'   => 'wp_navigation',
						'post_status' => 'any',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			);
		}
		$dir = (string) ( $receipt['theme']['dir'] ?? '' );
		return function_exists( 'parse_blocks' ) && is_dir( $dir )
			? self::measure( $dir, $routes, $context )
			: array(
				'schema' => 'static-site-importer/block-theme-scorecard/v1',
				'gating' => false,
				'status' => 'not_measured',
				'reason' => 'materialized_theme_or_block_parser_unavailable',
				'checks' => array(),
			);
	}

	/**
	 * The source's page types as the import's site plan materialized them:
	 * each plan page's route, post type and slug, the taxonomy archives bound
	 * to native terms, and the posts index WordPress serves natively from
	 * Reading settings. A commerce provider removes its store page types,
	 * which the commerce scorecard grades.
	 *
	 * @param array<string,mixed> $report Finalized import report.
	 * @return array<string,mixed>
	 */
	private static function site_plan( array $report ): array {
		$pages = array();
		foreach ( $report['source_of_truth']['desired']['pages'] ?? array() as $page ) {
			if ( is_array( $page ) && is_string( $page['route'] ?? null ) ) {
				$pages[] = array(
					'route'     => $page['route'],
					'post_type' => (string) ( $page['post_type'] ?? '' ) !== '' ? (string) $page['post_type'] : 'page',
					'slug'      => (string) ( $page['slug'] ?? '' ),
				);
			}
		}
		$receipt  = $report['materialization_receipt'] ?? array();
		$archives = array();
		foreach ( array_merge( $receipt['applied']['taxonomy_entities'] ?? array(), $receipt['completed']['taxonomy_entities'] ?? array() ) as $entity ) {
			$route = $entity['archive_route'] ?? $entity['archive']['source_route'] ?? '';
			if ( is_string( $route ) && '' !== $route && ! empty( $entity['taxonomy'] ) && ! empty( $entity['slug'] ) ) {
				$archives[ $route ] = array(
					'route'    => $route,
					'taxonomy' => (string) $entity['taxonomy'],
					'slug'     => (string) $entity['slug'],
				);
			}
		}
		$plan      = array(
			'pages'    => $pages,
			'archives' => array_values( $archives ),
		);
		$page_path = static function ( $id ): ?string {
			$link = (int) $id > 0 && function_exists( 'get_permalink' ) ? get_permalink( (int) $id ) : false;
			return is_string( $link ) ? (string) wp_parse_url( $link, PHP_URL_PATH ) : null;
		};
		$types     = array_column( $pages, 'post_type' );
		if ( function_exists( 'get_option' ) && in_array( 'post', $types, true ) ) {
			$plan['posts_index'] = 'posts' === get_option( 'show_on_front' ) ? '/' : $page_path( get_option( 'page_for_posts' ) );
		}
		return Static_Site_Importer_Entity_Materializer_Registry::filter( 'scorecard_listing_routes', $plan, $types, $page_path );
	}

	/**
	 * One non-gating diagnostic per failing check, routed to the layer that
	 * writes what the check measures: SSI writes the style.css headers, and
	 * the site plan supplies everything else.
	 */
	public static function findings( array $scorecard ): array {
		$findings = array();
		foreach ( $scorecard['checks'] ?? array() as $name => $check ) {
			if ( 'fail' !== ( $check['status'] ?? '' ) ) {
				continue;
			}
			$findings[] = array(
				'id'             => 'diag-block-theme-scorecard-' . $name,
				'type'           => self::FINDING_TYPE,
				'severity'       => 'warning',
				'category'       => 'theme_quality',
				'loss_class'     => 'native_conversion',
				'engine'         => 'theme_metadata' === $name ? 'static-site-importer' : 'blocks-engine/php-transformer',
				'stage'          => 'materialization',
				'reason_code'    => 'block_theme_scorecard_' . $name,
				'check'          => (string) $name,
				'measured'       => $check['measured'] ?? array(),
				'pass_threshold' => $check['pass_threshold'] ?? array(),
			);
		}
		return $findings;
	}

	/** Compact status for the import summary. */
	public static function summary( array $scorecard ): array {
		$failing = array_keys( array_filter( $scorecard['checks'] ?? array(), static fn( $check ): bool => 'fail' === ( $check['status'] ?? '' ) ) );
		return array(
			'gating'         => false,
			'status'         => $scorecard['status'] ?? ( $failing ? 'fail' : 'pass' ),
			'check_count'    => count( $scorecard['checks'] ?? array() ),
			'failing_checks' => $failing,
		);
	}

	/** Render the signals-only report-card table without changing its encoding. */
	public static function report_card_rows( array $scorecard ): string {
		$rows = "\n\n## Block theme scorecard (signals only)\n\n| Check | Status | Measured | Pass threshold |\n| --- | --- | --- | --- |\n";
		foreach ( $scorecard['checks'] as $name => $check ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve the report card's existing JSON encoding.
			$rows .= '| ' . $name . ' | ' . $check['status'] . ' | ' . str_replace( '|', '\\|', (string) json_encode( array_diff_key( $check['measured'], array( 'current_item_copies' => true ) ) ) ) . ' | ' . str_replace( '|', '\\|', (string) json_encode( $check['pass_threshold'] ) ) . " |\n";
		}
		return $rows;
	}

	/** Measure theme files and materialized routes without changing them. */
	public static function measure( string $theme_dir, array $routes, array $source_css_bytes_context ): array {
		$context   = $source_css_bytes_context;
		$templates = self::files( $theme_dir . '/templates', 'html' );
		$parts     = self::files( $theme_dir . '/parts', 'html' );
		$json      = json_decode( self::contents( $theme_dir . '/theme.json' ), true );
		if ( ! $json ) {
			$json = array();
		}
		$template_blocks = array_map( 'parse_blocks', $templates );
		$part_blocks     = array_map( 'parse_blocks', $parts );
		$route_blocks    = array();
		foreach ( $routes as $key => $route ) {
			$route_blocks[ $key ] = parse_blocks( (string) ( $route['post_content'] ?? '' ) );
		}
		return array(
			'schema' => 'static-site-importer/block-theme-scorecard/v1',
			'gating' => false,
			'checks' => array(
				'template_hierarchy'   => self::template_hierarchy( $templates, $routes, $context, $json ),
				'shared_shell'         => self::shared_shell( $template_blocks, $parts, $json, $routes, $route_blocks, $context ),
				'navigation'           => self::navigation( $template_blocks, $part_blocks, $route_blocks, $context ),
				'design_tokens'        => self::design_tokens( $json, $context, $template_blocks, $part_blocks, $route_blocks ),
				'design_scale'         => self::design_scale( $json ),
				'theme_json'           => self::theme_json( $json, $template_blocks, $parts, $route_blocks, $routes, $context ),
				'proportionate_assets' => self::proportionate_assets( $theme_dir, $context ),
				'content_quality'      => self::content_quality( $routes, $route_blocks ),
				'theme_metadata'       => self::theme_metadata( $theme_dir, $context ),
				'template_economy'     => self::template_economy( $template_blocks ),
				'class_naming'         => self::class_naming( basename( $theme_dir ), $context, $template_blocks, $part_blocks, $route_blocks ),
			),
		);
	}

	/**
	 * Measure template coverage: every source page type is served by a
	 * template of its own (more specific `<slug>-*` templates count too), as
	 * WordPress's template hierarchy resolves each route against the theme's
	 * templates. A template `theme.json` declares for a post type serves it
	 * too: a theme can choose one for new entries through WordPress's
	 * hierarchy filters. A page type whose routes resolve to a generic fallback
	 * (`index`, or `single`) cannot be edited in one place. A
	 * route the site plan does not name is a page.
	 *
	 * @param array<string,string> $templates Theme templates keyed by slug.
	 * @param array<array-key,mixed> $routes  Materialized routes.
	 * @param array<string,mixed>  $context   Scorecard context (`site_plan`, `registered_templates`).
	 * @param array<string,mixed>  $json      Decoded theme.json.
	 * @return array<string,mixed>
	 */
	private static function template_hierarchy( array $templates, array $routes, array $context, array $json ): array {
		$plan = $context['site_plan'] ?? array();
		if ( empty( $plan['pages'] ) ) {
			$plan['pages'] = array();
			foreach ( $routes as $key => $route ) {
				$plan['pages'][] = array(
					'route'     => (string) ( $route['route'] ?? $key ),
					'post_type' => 'single' === ( $route['page_type'] ?? '' ) ? 'post' : 'page',
					'slug'      => '',
				);
			}
		}
		$available = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $templates ) ), $context['registered_templates'] ?? array() ) ) );
		$paths     = array_merge( array_column( $plan['pages'], 'route' ), array_column( $plan['archives'] ?? array(), 'route' ), array_filter( array( $plan['posts_index'] ?? null ), 'is_string' ) );
		$declared  = array();
		foreach ( $json['customTemplates'] ?? array() as $template ) {
			foreach ( $template['postTypes'] ?? array( 'page' ) as $post_type ) {
				$declared[ $post_type ][] = (string) ( $template['name'] ?? '' );
			}
		}
		$types = array();
		$seen  = array();
		foreach ( $paths as $path ) {
			$key = self::route_key( (string) $path );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$type         = self::route_type( (string) $path, $plan );
			$resolved     = null;
			foreach ( $type['lookups'] as $lookup ) {
				$slug = null;
				foreach ( get_template_hierarchy( $lookup['slug'], false, $lookup['template_prefix'] ?? '' ) as $candidate ) {
					if ( in_array( $candidate, $available, true ) ) {
						$slug = $candidate;
						break;
					}
				}
				if ( ! empty( $lookup['exact'] ) && $slug !== $lookup['slug'] ) {
					continue;
				}
				$resolved = $slug;
				break;
			}
			$name = $type['page_type'];
			if ( ! isset( $types[ $name ] ) ) {
				$types[ $name ] = array(
					'page_type' => $name,
					'routes'    => array(),
					'expected'  => array(),
					'resolved'  => array(),
				);
			}
			$types[ $name ]['routes'][]   = (string) $path;
			$types[ $name ]['expected']   = array_values( array_unique( array_merge( $types[ $name ]['expected'], $type['expected'] ) ) );
			$types[ $name ]['resolved'][] = $resolved;
		}
		$uncovered = array();
		foreach ( $types as $type ) {
			$failing = array();
			foreach ( $type['routes'] as $index => $path ) {
				$slug = $type['resolved'][ $index ];
				if ( ! self::serves_type( $type['expected'], $slug ) && ! in_array( $slug, $declared[ $type['page_type'] ] ?? array(), true ) ) {
					$failing[ $path ] = $type['resolved'][ $index ];
				}
			}
			if ( $failing ) {
				$uncovered[] = array(
					'page_type' => $type['page_type'],
					'routes'    => array_keys( $failing ),
					'expected'  => $type['expected'],
					'resolved'  => $failing,
				);
			}
		}
		return self::check(
			array(
				'index_exists'         => isset( $templates['index'] ),
				'template_count'       => count( $templates ),
				'page_types'           => array_map( static fn( array $type ): int => count( $type['routes'] ), $types ),
				'uncovered_page_types' => $uncovered,
			),
			array(
				'index_exists'         => true,
				'uncovered_page_types' => 0,
			),
			isset( $templates['index'] ) && ! $uncovered
		);
	}

	/** A route as a comparable key: no `index.html`, no trailing slash. */
	private static function route_key( string $route ): string {
		return (string) preg_replace( '/(.)\/$/', '$1', (string) preg_replace( '/(^|\/)index\.html$/', '/', $route ) );
	}

	/**
	 * One route's page type: the templates that serve it from a template of its
	 * own and the template lookups WordPress resolves for it, in order. A
	 * lookup marked `exact` counts only when it resolves to its own slug (a
	 * static front page falls through to its page).
	 *
	 * @param string              $route Route path.
	 * @param array<string,mixed> $plan  Site plan.
	 * @return array{page_type:string,expected:list<string>,lookups:list<array<string,mixed>>}
	 */
	private static function route_type( string $route, array $plan ): array {
		$key   = self::route_key( $route );
		$front = '/' === $key;
		if ( is_string( $plan['posts_index'] ?? null ) && self::route_key( $plan['posts_index'] ) === $key ) {
			return array(
				'page_type' => 'posts_index',
				'expected'  => $front ? array( 'front-page', 'home' ) : array( 'home' ),
				'lookups'   => array( array( 'slug' => $front ? 'front-page' : 'home' ) ),
			);
		}
		foreach ( $plan['archives'] ?? array() as $archive ) {
			if ( self::route_key( (string) $archive['route'] ) === $key ) {
				$bases = array(
					'category' => 'category',
					'post_tag' => 'tag',
				);
				$base  = $bases[ $archive['taxonomy'] ] ?? 'taxonomy-' . $archive['taxonomy'];
				return array(
					'page_type' => 'taxonomy:' . $archive['taxonomy'],
					'expected'  => array_merge( array( $base ), str_starts_with( $base, 'taxonomy-' ) ? array( 'taxonomy' ) : array(), array( 'archive' ) ),
					'lookups'   => array(
						array(
							'slug'            => $base . '-' . $archive['slug'],
							'template_prefix' => $base,
						),
					),
				);
			}
		}
		$page = array(
			'post_type' => 'page',
			'slug'      => '',
		);
		foreach ( $plan['pages'] ?? array() as $candidate ) {
			if ( self::route_key( (string) $candidate['route'] ) === $key ) {
				$page = $candidate;
				break;
			}
		}
		$segments = explode( '/', $key );
		$fallback = (string) preg_replace( '/\.html?$/', '', (string) end( $segments ) );
		$slug     = '' !== (string) ( $page['slug'] ?? '' ) ? (string) $page['slug'] : ( '' !== $fallback ? $fallback : 'home' );
		if ( 'page' === $page['post_type'] ) {
			$lookups   = $front ? array(
				array(
					'slug'  => 'front-page',
					'exact' => true,
				),
			) : array();
			$lookups[] = array(
				'slug'            => 'page-' . $slug,
				'template_prefix' => 'page',
			);
			return array(
				'page_type' => 'page',
				'expected'  => array_merge( $front ? array( 'front-page' ) : array(), array( 'page', 'singular' ) ),
				'lookups'   => $lookups,
			);
		}
		$base = 'single-' . $page['post_type'];
		return array(
			'page_type' => (string) $page['post_type'],
			'expected'  => array_merge( array( $base ), 'post' === $page['post_type'] ? array( 'single' ) : array() ),
			'lookups'   => array(
				array(
					'slug'            => $base . '-' . $slug,
					'template_prefix' => $base,
				),
			),
		);
	}

	/** Whether a resolved template serves a page type from a template of its own. */
	private static function serves_type( array $expected, ?string $slug ): bool {
		foreach ( $expected as $name ) {
			if ( null !== $slug && ( $slug === $name || str_starts_with( $slug, $name . '-' ) ) ) {
				return true;
			}
		}
		return false;
	}


	/** Measure shared shell. */
	private static function shared_shell( array $template_blocks, array $parts, array $json, array $routes, array $route_blocks, array $context ): array {
		$references    = array();
		$missing_shell = array();
		$variants      = array(
			'header' => array(),
			'footer' => array(),
		);
		foreach ( $parts as $slug => $markup ) {
			$area = self::part_area( $slug, $json );
			if ( isset( $variants[ $area ] ) ) {
				$variants[ $area ][ $slug ] = true;
			}
		}
		$required_areas = array_filter( $variants );
		$source_missing = self::source_missing_shell_templates( $template_blocks, $routes, $context );
		$route_areas    = array();
		foreach ( $routes as $key => $route ) {
			$served = self::served_template( $route, $template_blocks, $context );
			if ( null === $served ) {
				continue;
			}
			$areas = array();
			foreach ( self::part_references( $template_blocks[ $served ], $parts, array(), $route_blocks[ $key ] ) as $block ) {
				$part                = (string) ( $block['attrs']['slug'] ?? '' );
				$references[ $part ] = true;
				$area                = self::part_area( $part, $json, $block['attrs']['area'] ?? '', true );
				if ( isset( $variants[ $area ], $parts[ $part ] ) ) {
					$areas[ $area ]             = true;
					$variants[ $area ][ $part ] = true;
				}
			}
			// Generic fallbacks must still supply a shell for future content.
			if ( self::is_route_specific_template( $served, $route ) ) {
				$route_areas[ $served ] = array_intersect_key( $route_areas[ $served ] ?? $areas, $areas );
			}
		}
		foreach ( $template_blocks as $slug => $blocks ) {
			$areas = array();
			foreach ( self::part_references( $blocks, $parts ) as $block ) {
				$part                = $block['attrs']['slug'] ?? '';
				$references[ $part ] = true;
				$area                = self::part_area( $part, $json, $block['attrs']['area'] ?? '', true );
				if ( isset( $variants[ $area ] ) && isset( $parts[ $part ] ) ) {
					$areas[ $area ]             = true;
					$variants[ $area ][ $part ] = true;
				}
			}
			foreach ( $context['shell_exclusions'] ?? array() as $area => $excluded_slugs ) {
				if ( in_array( $slug, $excluded_slugs, true ) ) {
					$areas[ $area ] = true;
				}
			}
			$areas += $route_areas[ $slug ] ?? array();
			$areas += $source_missing[ $slug ] ?? array();
			if ( array_diff_key( $required_areas, $areas ) ) {
				$missing_shell[] = $slug;
			}
		}
		$duplicates = array();
		foreach ( $routes as $key => $route ) {
			$path    = (string) ( $route['route'] ?? $key );
			$content = (string) ( $route['post_content'] ?? '' );
			$served  = self::served_template( $route, $template_blocks, $context );
			// A header or footer in page content duplicates the site shell on any
			// route. Another part shares markup some templates have in common: it
			// is duplicated only where the route's own template renders it too,
			// and only when it shows something: two empty boxes are not a copy.
			$rendered = array();
			foreach ( null === $served ? array() : self::part_references( $template_blocks[ $served ], $parts ) as $block ) {
				$rendered[ (string) ( $block['attrs']['slug'] ?? '' ) ] = true;
			}
			foreach ( $parts as $slug => $markup ) {
				if ( ! isset( $variants[ self::part_area( $slug, $json ) ] ) && ( ! isset( $rendered[ $slug ] ) || ! self::shows_content( parse_blocks( $markup ) ) ) ) {
					continue;
				}
				$needle = preg_replace( '/\s+/', '', trim( $markup ) );
				if ( '' !== $needle && str_contains( preg_replace( '/\s+/', '', $content ), $needle ) ) {
					$duplicates[ $path ][] = $slug;
				}
			}
		}
		// A route's content renders where its template places post-content.
		// Inside the template's `main` or sectioning content, a header or
		// footer the content carries is that section's, not the site shell.
		$sectioned = array();
		foreach ( $routes as $key => $route ) {
			$served = self::served_template( $route, $template_blocks, $context );
			if ( null !== $served && self::sectioned_content_slot( $template_blocks[ $served ] ) ) {
				$sectioned[ $key ] = true;
			}
		}
		// Retention diagnostics can have empty provenance sources (incomplete
		// clusters), so confirm repeated page-owned landmarks in the route blocks.
		$retained = array();
		foreach ( $context['diagnostics'] ?? array() as $diagnostic ) {
			if ( ! str_starts_with( (string) ( $diagnostic['code'] ?? '' ), 'wordpress_site_plan_shell_retained_' ) ) {
				continue;
			}
			$carriers = array();
			$menus    = array();
			// The plan names the pages it kept a header on. A header built from
			// plain boxes has no landmark tag, so when no header part exists, the
			// same saved menu on two of those pages confirms it.
			$header_sources = 'header' === ( $diagnostic['area'] ?? '' ) && ! isset( $required_areas['header'] ) ? ( $diagnostic['provenance']['sources'] ?? array() ) : array();
			foreach ( $route_blocks as $key => $blocks ) {
				if ( isset( $sectioned[ $key ] ) ) {
					continue;
				}
				$path = (string) ( $routes[ $key ]['route'] ?? $key );
				foreach ( self::shell_carriers( $blocks ) as $area ) {
					if ( ! isset( $diagnostic['area'] ) || $area === $diagnostic['area'] ) {
						$carriers[ $area ][ $path ] = true;
					}
				}
				foreach ( isset( $header_sources[ $path ] ) ? self::page_menu_refs( $blocks ) : array() as $ref ) {
					$menus[ $ref ][ $path ] = true;
				}
			}
			foreach ( $menus as $paths ) {
				if ( count( $paths ) > 1 ) {
					$retained['header'] = true;
				}
			}
			foreach ( $carriers as $area => $paths ) {
				if ( count( $paths ) > 1 ) {
					$retained[ $area ] = true;
				}
			}
		}
		// A page that carries its own site header or footer: a header/footer
		// landmark block outside sectioning content (an article's or section's
		// own header is not the site shell). A landmark the capture saw
		// unrendered at rest (an app view a script reveals) is page content,
		// unless it repeats a shell part's text: a hidden copy of the site
		// header still counts.
		$shell_text = array();
		foreach ( $parts as $slug => $markup ) {
			$shell_text[ self::part_area( $slug, $json ) ][ self::block_fingerprint( parse_blocks( $markup ) ) ] = true;
		}
		$landmarks  = array();
		$unrendered = array();
		foreach ( $route_blocks as $key => $blocks ) {
			if ( isset( $sectioned[ $key ] ) ) {
				continue;
			}
			$path  = (string) ( $routes[ $key ]['route'] ?? $key );
			$known = array();
			foreach ( $routes[ $key ]['unrendered_landmarks'] ?? array() as $landmark ) {
				$area        = (string) ( $landmark['area'] ?? '' );
				$fingerprint = (string) ( $landmark['text_fingerprint'] ?? '' );
				if ( '' !== $fingerprint && ! isset( $shell_text[ $area ][ $fingerprint ] ) ) {
					$known[ $area ][ $fingerprint ] = true;
				}
			}
			$skipped = array();
			$areas   = self::shell_landmarks( $blocks, $known, $skipped );
			if ( $areas ) {
				$landmarks[ $path ] = $areas;
			}
			if ( $skipped ) {
				$unrendered[ $path ] = array_keys( $skipped );
			}
		}
		$unreferenced = array_values( array_diff( array_keys( $parts ), array_keys( $references ) ) );
		return self::check(
			array(
				'templates_missing_shell'   => $missing_shell,
				'unreferenced_parts'        => $unreferenced,
				'duplicated_parts_by_route' => $duplicates,
				'page_shell_landmarks'      => $landmarks,
				'unrendered_page_landmarks' => $unrendered,
				'retained_shell_areas'      => count( $retained ),
				'header_variants'           => count( $variants['header'] ),
				'footer_variants'           => count( $variants['footer'] ),
			),
			array(
				'templates_missing_shell'   => 0,
				'unreferenced_parts'        => 0,
				'duplicated_parts_by_route' => 0,
				'page_shell_landmarks'      => 0,
				'retained_shell_areas'      => 0,
			),
			! $missing_shell && ! $unreferenced && ! $duplicates && ! $landmarks && ! $retained
		);
	}

	/**
	 * Template part references a template renders: its own, and those inside
	 * the theme parts it references. When given a route's parsed content,
	 * also follow its references where the template renders post-content.
	 *
	 * @param array<array-key,array<string,mixed>> $blocks       Parsed template blocks.
	 * @param array<string,string>                $parts        Theme part markup keyed by slug.
	 * @param array<string,bool>                  $seen         Parts already expanded on this path.
	 * @param array<array-key,array<string,mixed>> $post_content Parsed content of the served route.
	 * @return list<array<string,mixed>>
	 */
	private static function part_references( array $blocks, array $parts, array $seen = array(), array $post_content = array() ): array {
		$references = array();
		foreach ( self::flatten( $blocks ) as $block ) {
			if ( 'core/post-content' === $block['blockName'] && $post_content ) {
				array_push( $references, ...self::part_references( $post_content, $parts, $seen ) );
			}
			if ( 'core/template-part' !== $block['blockName'] ) {
				continue;
			}
			$references[] = $block;
			$part         = (string) ( $block['attrs']['slug'] ?? '' );
			if ( isset( $parts[ $part ] ) && ! isset( $seen[ $part ] ) ) {
				array_push( $references, ...self::part_references( parse_blocks( $parts[ $part ] ), $parts, $seen + array( $part => true ), $post_content ) );
			}
		}
		return $references;
	}

	/**
	 * Shell areas each route-specific template may omit because the source
	 * has none: every route the template serves is one the site plan's shell
	 * extraction reports as `missing` that area. A page without a header or
	 * footer in its source must not gain one. Generic templates (`page`,
	 * `index`) serve content the source never had, so they stay required.
	 *
	 * @param array<string,mixed>            $template_blocks Parsed templates by slug.
	 * @param array<int|string,array<mixed>> $routes          Imported routes.
	 * @param array<string,mixed>            $context         Scorecard context.
	 * @return array<string,array<string,true>> Exempt areas by template slug.
	 */
	private static function source_missing_shell_templates( array $template_blocks, array $routes, array $context ): array {
		$missing = array();
		foreach ( $context['diagnostics'] ?? array() as $diagnostic ) {
			$area = (string) ( $diagnostic['area'] ?? '' );
			if ( ! in_array( $diagnostic['code'] ?? '', array( 'wordpress_site_plan_shell_extracted', 'wordpress_site_plan_shell_entry_extracted' ), true ) || ! in_array( $area, array( 'header', 'footer' ), true ) ) {
				continue;
			}
			foreach ( $diagnostic['exclusions'] ?? array() as $exclusion ) {
				if ( 'missing' === ( $exclusion['reason'] ?? '' ) && is_string( $exclusion['source_path'] ?? null ) ) {
					$missing[ $area ][ $exclusion['source_path'] ] = true;
				}
			}
		}
		if ( ! $missing ) {
			return array();
		}
		$served = array();
		foreach ( $routes as $key => $route ) {
			$template = self::served_template( $route, $template_blocks, $context );
			if ( null !== $template && self::is_route_specific_template( $template, $route ) ) {
				$served[ $template ][] = (string) ( $route['route'] ?? $key );
			}
		}
		$exempt = array();
		foreach ( $served as $template => $paths ) {
			foreach ( $missing as $area => $missing_paths ) {
				if ( ! array_diff_key( array_flip( $paths ), $missing_paths ) ) {
					$exempt[ $template ][ $area ] = true;
				}
			}
		}
		return $exempt;
	}

	/** Whether a resolved template is not a generic page or post fallback. */
	private static function is_route_specific_template( string $template, array $route ): bool {
		return ! in_array( $template, array( 'page', 'single', 'single-' . ( $route['post_type'] ?? 'page' ), 'singular', 'index' ), true );
	}

	/** Tags whose header or footer belongs to that section, not the site. */
	private const SECTIONING_TAGS = array( 'article', 'section', 'aside', 'main', 'nav' );

	/**
	 * The theme template WordPress renders a route with: the static front
	 * page's `front-page`, then the route's assigned template, its
	 * `page-{slug}` / `single-{type}-{slug}` template, and the generic
	 * fallbacks. Null when the theme has none of them.
	 *
	 * @param array<string,mixed>                    $route           Imported route.
	 * @param array<string,array<int,array<mixed>>>  $template_blocks Parsed templates by slug.
	 * @param array<string,mixed>                    $context         Scorecard context.
	 */
	private static function served_template( array $route, array $template_blocks, array $context ): ?string {
		$type  = (string) ( $route['post_type'] ?? 'page' );
		$slug  = (string) ( $route['slug'] ?? '' );
		$page  = 'page' === $type;
		$front = false;
		foreach ( $context['site_plan']['pages'] ?? array() as $planned ) {
			if ( $page && '' !== $slug && '/' === self::route_key( (string) ( $planned['route'] ?? '' ) ) && (string) ( $planned['slug'] ?? '' ) === $slug ) {
				$front = true;
			}
		}
		$candidates = array_merge(
			$front ? array( 'front-page' ) : array(),
			array( (string) ( $route['template'] ?? '' ) ),
			'' !== $slug ? array( $page ? 'page-' . $slug : 'single-' . $type . '-' . $slug ) : array(),
			$page ? array( 'page' ) : array( 'single-' . $type, 'single' ),
			array( 'singular', 'index' )
		);
		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate && isset( $template_blocks[ $candidate ] ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Whether a template renders post-content inside `main` or sectioning
	 * content.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Parsed blocks.
	 * @param bool                           $inside  Whether an ancestor is sectioning.
	 */
	private static function sectioned_content_slot( array $blocks, bool $inside = false ): bool {
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( 'core/post-content' === $block['blockName'] ) {
				if ( $inside ) {
					return true;
				}
				continue;
			}
			$sectioning = in_array( (string) ( $block['attrs']['tagName'] ?? '' ), self::SECTIONING_TAGS, true );
			if ( self::sectioned_content_slot( $block['innerBlocks'] ?? array(), $inside || $sectioning ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shell areas a route's content carries as page-owned landmarks: header,
	 * footer and navigation blocks outside `article`, `section`, `aside` and
	 * `main`. Navigation counts toward the header area.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @return list<string>
	 */
	private static function shell_carriers( array $blocks ): array {
		$areas = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$tag = (string) ( $block['attrs']['tagName'] ?? '' );
			if ( in_array( $tag, array( 'header', 'footer', 'nav' ), true ) ) {
				$areas[ 'nav' === $tag ? 'header' : $tag ] = true;
			}
			if ( ! in_array( $tag, array( 'article', 'section', 'aside', 'main' ), true ) ) {
				$areas += array_fill_keys( self::shell_carriers( $block['innerBlocks'] ?? array() ), true );
			}
		}
		return array_keys( $areas );
	}

	/**
	 * Saved menus a route's content renders outside sectioning content and
	 * footers.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @return list<int>
	 */
	private static function page_menu_refs( array $blocks ): array {
		$refs = array();
		foreach ( $blocks as $block ) {
			$ref = (int) ( $block['attrs']['ref'] ?? 0 );
			if ( 'core/navigation' === $block['blockName'] && $ref > 0 ) {
				$refs[] = $ref;
			}
			if ( ! in_array( $block['attrs']['tagName'] ?? '', array( 'article', 'section', 'aside', 'main', 'footer' ), true ) ) {
				array_push( $refs, ...self::page_menu_refs( $block['innerBlocks'] ?? array() ) );
			}
		}
		return $refs;
	}

	/**
	 * Header and footer landmark blocks (`tagName` header/footer) a page
	 * carries outside sectioning content and `main`. A header that holds the
	 * page title and no site navigation or identity introduces the page (a
	 * hero), so it is content, not the site shell. So is a header after the
	 * page title that heads a later section. A landmark whose text
	 * matches one the capture saw unrendered at rest is skipped with its
	 * subtree and recorded in `$skipped`.
	 *
	 * @param array<int,array<string,mixed>>     $blocks     Parsed blocks.
	 * @param array<string,array<string,true>>   $unrendered Unrendered landmark fingerprints by area.
	 * @param array<string,true>                 $skipped    Areas of skipped landmarks.
	 * @param bool                               $titled     Whether a level-1 heading precedes the blocks.
	 * @return list<string>
	 */
	private static function shell_landmarks( array $blocks, array $unrendered = array(), array &$skipped = array(), bool $titled = false ): array {
		$areas = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$tag = (string) ( $block['attrs']['tagName'] ?? '' );
			if ( isset( $unrendered[ $tag ] ) && isset( $unrendered[ $tag ][ self::block_fingerprint( array( $block ) ) ] ) ) {
				$skipped[ $tag ] = true;
				continue;
			}
			if ( 'footer' === $tag || ( 'header' === $tag && ! self::introduces_content( $block['innerBlocks'] ?? array(), $titled ) ) ) {
				$areas[ $tag ] = true;
			}
			if ( ! in_array( $tag, array( 'article', 'section', 'aside', 'main', 'nav' ), true ) ) {
				$areas += array_fill_keys( self::shell_landmarks( $block['innerBlocks'] ?? array(), $unrendered, $skipped, $titled ), true );
			}
			$titled = $titled || self::holds_heading( array( $block ), true );
		}
		return array_keys( $areas );
	}

	/**
	 * Whether a header introduces page content: it holds the page title (a
	 * level-1 heading) or, after that title, the heading of a later section,
	 * and no site navigation or identity block. A site header comes before the
	 * page title, so a later one that links to the site root still counts as
	 * a leftover copy.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed header inner blocks.
	 * @param bool                           $titled Whether the page title precedes the header.
	 */
	private static function introduces_content( array $blocks, bool $titled ): bool {
		foreach ( self::flatten( $blocks ) as $block ) {
			if ( in_array( $block['blockName'], array( 'core/navigation', 'core/page-list', 'core/home-link', 'core/site-logo', 'core/site-title' ), true ) || 'nav' === ( $block['attrs']['tagName'] ?? '' ) ) {
				return false;
			}
		}
		return self::holds_heading( $blocks, true )
			|| ( $titled && self::holds_heading( $blocks ) && ! preg_match( '~\shref=["\'](?:https?://[^/"\']+)?/?["\']~i', self::block_html( $blocks ) ) );
	}

	/**
	 * Whether the blocks hold a heading, or a level-1 heading when `$title`.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param bool                           $title  Look for a page title only.
	 */
	private static function holds_heading( array $blocks, bool $title = false ): bool {
		foreach ( self::flatten( $blocks ) as $block ) {
			if ( 'core/heading' === $block['blockName'] && ( ! $title || 1 === ( $block['attrs']['level'] ?? 2 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Text fingerprint of parsed blocks as they save, matching the capture's. */
	private static function block_fingerprint( array $blocks ): string {
		$html = self::block_html( $blocks );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $html ) : strip_tags( $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback only for runtime-free smoke tests.
		return Static_Site_Importer_Unrendered_Landmarks::text_fingerprint( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/** Whether blocks show text, media, a control, an image or a rendered block. */
	private static function shows_content( array $blocks ): bool {
		foreach ( self::flatten( $blocks ) as $block ) {
			// A block that saves no markup is rendered by the server.
			if ( ! empty( $block['blockName'] ) && '' === trim( implode( '', array_filter( $block['innerContent'] ?? array(), 'is_string' ) ) ) && empty( $block['innerBlocks'] ) ) {
				return true;
			}
		}
		return self::shows_html( self::block_html( $blocks ) );
	}

	/** Whether saved HTML shows text, media, a control or an image. */
	private static function shows_html( string $html ): bool {
		if ( preg_match( '/<(?:img|svg|picture|video|audio|canvas|iframe|embed|object|input|select|textarea|button|hr)\b|url\(/i', $html ) ) {
			return true;
		}
		$text = html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return 1 === preg_match( '/[^\s\p{Z}\p{Cf}]/u', $text );
	}

	/** Saved HTML of parsed blocks, inner blocks in place. */
	private static function block_html( array $blocks ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			$inner = 0;
			foreach ( $block['innerContent'] ?? array() as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : self::block_html( array( $block['innerBlocks'][ $inner++ ] ?? array() ) );
			}
		}
		return $html;
	}

	/** Resolve explicit, declared, then conventional part areas. */
	private static function part_area( string $slug, array $json, string $area = '', bool $template_reference = false ): string {
		foreach ( $json['templateParts'] ?? array() as $definition ) {
			if ( ( $definition['name'] ?? '' ) === $slug ) {
				if ( ! $template_reference || ! $area ) {
					$area = $definition['area'] ?? '';
				}
				if ( $template_reference && $area ) {
					break;
				}
			}
		}
		if ( ! $area && preg_match( '/^(header|footer)(?:-|$)/', $slug, $match ) ) {
			$area = $match[1];
		}
		return $area;
	}

	/**
	 * Measure navigation: each of the plan's menus is a saved `wp_navigation`
	 * menu that a navigation block references. A navigation block without a
	 * `ref` (inline links), or one whose `ref` names no saved menu, is a menu
	 * the Site Editor cannot manage in one place. Saved menus are known only
	 * when the caller supplies `saved_navigation_ids`.
	 */
	private static function navigation( array $template_blocks, array $part_blocks, array $route_blocks, array $context ): array {
		$nav     = 0;
		$inline  = 0;
		$refs    = array();
		$buttons = 0;
		foreach ( array( $template_blocks, $part_blocks, $route_blocks ) as $collection ) {
			foreach ( $collection as $blocks ) {
				self::count_navigation( $blocks, $nav, $inline, $refs, $buttons );
			}
		}
		$menus   = $context['distinct_menus'] ?? null;
		$saved   = $context['saved_navigation_ids'] ?? null;
		$unsaved = is_array( $saved ) ? array_values( array_diff( array_map( 'intval', array_keys( $refs ) ), array_map( 'intval', $saved ) ) ) : null;
		$failed  = $inline > 0 || $buttons > 0 || ( null !== $unsaved && array() !== $unsaved ) || ( null !== $menus && count( $refs ) < $menus );
		return self::check(
			array(
				'navigation_blocks_with_ref'    => $nav,
				'navigation_blocks_without_ref' => $inline,
				'distinct_navigation_refs'      => count( $refs ),
				'unsaved_navigation_refs'       => $unsaved,
				'distinct_menus'                => $menus,
				'navigation_shaped_button_rows' => $buttons,
			),
			array(
				'distinct_navigation_refs'      => $menus,
				'navigation_blocks_without_ref' => 0,
				'unsaved_navigation_refs'       => 0,
				'navigation_shaped_button_rows' => 0,
			),
			$failed ? false : ( null === $menus ? null : true )
		);
	}

	/**
	 * Measure design tokens: theme.json defines each preset family, and block
	 * colors and font settings use those presets rather than literal values.
	 * A preset slug or `var:preset|` reference follows the theme when Global
	 * Styles change; a literal value does not. CSS-wide keywords such as
	 * `inherit` are not design values either way. The 10% limit sits just past
	 * developer-built block themes (1-6%, lab/import-loop/calibrate.mjs).
	 *
	 * @param array<string,mixed>    $json            Parsed theme.json.
	 * @param array<string,mixed>    $context         Scorecard context.
	 * @param array<array-key,mixed> ...$block_groups Parsed templates, parts and routes.
	 * @return array<string,mixed>
	 */
	private static function design_tokens( array $json, array $context, array ...$block_groups ): array {
		$preset_values = 0;
		$literals      = array();
		$derived       = self::preset_derived_colors( $json );
		foreach ( $block_groups as $group ) {
			foreach ( $group as $parsed ) {
				foreach ( self::flatten( $parsed ) as $block ) {
					$attrs          = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
					$preset_values += count( array_intersect_key( $attrs, array_flip( array( 'textColor', 'backgroundColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily' ) ) ) );
					if ( isset( $attrs['style'] ) ) {
						self::style_values( $attrs['style'], 'style', $derived, $preset_values, $literals );
					}
				}
			}
		}
		$literal_values = array_sum( $literals );
		$share          = round( $literal_values / max( 1, $preset_values + $literal_values ), 2 );
		arsort( $literals );
		$top = array();
		foreach ( array_slice( $literals, 0, 10, true ) as $value => $count ) {
			$top[] = array(
				'value' => (string) $value,
				'count' => $count,
			);
		}
		$presets = array();
		foreach ( array(
			'palette'       => array( 'color', 'palette' ),
			'font_families' => array( 'typography', 'fontFamilies' ),
			'font_sizes'    => array( 'typography', 'fontSizes' ),
			'spacing'       => array( 'spacing', 'spacingSizes' ),
		) as $name => $keys ) {
			$presets[ $name ] = count( $json['settings'][ $keys[0] ][ $keys[1] ] ?? array() );
		}
		return self::check(
			array(
				'preset_counts'         => $presets,
				'preset_style_values'   => $preset_values,
				'literal_style_values'  => $literal_values,
				'literal_style_share'   => $share,
				'top_literal_values'    => $top,
				'design_system_metrics' => $context['design_system']['metrics'] ?? null,
			),
			array(
				'each_preset_count_min'   => 1,
				'literal_style_share_max' => 0.1,
			),
			min( $presets ) > 0 && $share <= 0.1
		);
	}

	/**
	 * Measure the design system an owner chooses from in the editor: how many
	 * palette colors and font sizes theme.json offers, and how many of them are
	 * named by a CSS formula instead of words. The limits sit just past
	 * developer-built block themes (at most 11 colors and 9 font sizes,
	 * lab/import-loop/calibrate.mjs).
	 *
	 * @param array<string,mixed> $json Parsed theme.json.
	 * @return array<string,mixed>
	 */
	private static function design_scale( array $json ): array {
		$palette  = $json['settings']['color']['palette'] ?? array();
		$sizes    = $json['settings']['typography']['fontSizes'] ?? array();
		$formulas = count( array_filter( array_merge( $palette, $sizes ), static fn( $preset ): bool => (bool) preg_match( '/\b(?:var|calc)\(/i', (string) ( $preset['name'] ?? '' ) ) ) );
		return self::check(
			array(
				'palette_count'      => count( $palette ),
				'font_size_count'    => count( $sizes ),
				'formula_name_count' => $formulas,
			),
			array(
				'palette_count_max'      => 12,
				'font_size_count_max'    => 10,
				'formula_name_count_max' => 0,
			),
			count( $palette ) <= 12 && count( $sizes ) <= 10 && 0 === $formulas
		);
	}

	/**
	 * The `settings.custom.color` properties whose value is computed from a
	 * palette preset (a tint or shade). A block reading one follows its palette
	 * color when the owner changes it, as a preset reference does.
	 *
	 * @param array<string,mixed> $json Parsed theme.json.
	 * @return array<string,true> CSS custom property names.
	 */
	private static function preset_derived_colors( array $json ): array {
		$derived = array();
		$custom  = $json['settings']['custom']['color'] ?? array();
		foreach ( is_array( $custom ) ? $custom : array() as $slug => $value ) {
			if ( is_string( $value ) && str_contains( $value, 'var(--wp--preset--color--' ) ) {
				$derived[ '--wp--custom--color--' . $slug ] = true;
			}
		}
		return $derived;
	}

	/**
	 * Count a block style object's color, border color and font values as
	 * preset references or literals.
	 *
	 * @param mixed               $value    Style value.
	 * @param string              $path     Dotted path from `style`.
	 * @param array<string,true>  $derived  Custom color properties derived from a preset.
	 * @param int                 $presets  Preset reference count.
	 * @param array<string,int>   $literals Literal value counts.
	 */
	private static function style_values( $value, string $path, array $derived, int &$presets, array &$literals ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				self::style_values( $child, $path . '.' . $key, $derived, $presets, $literals );
			}
			return;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^style\.(?:.*\.)?(?:color\.[a-zA-Z]+|border\.color|typography\.font(?:Size|Family))$/', $path ) ) {
			return;
		}
		if ( in_array( strtolower( trim( $value ) ), array( 'inherit', 'initial', 'unset', 'revert', 'currentcolor', 'transparent' ), true ) ) {
			return;
		}
		if ( preg_match( '/^var:preset\||var\(--wp--preset--/', $value ) || ( preg_match( '/^var\((--wp--custom--color--[\w-]+)\)$/', trim( $value ), $custom ) && isset( $derived[ $custom[1] ] ) ) ) {
			++$presets;
		} else {
			$literals[ $value ] = ( $literals[ $value ] ?? 0 ) + 1;
		}
	}

	/** Measure theme json. */
	/**
	 * Measure theme.json element styles for the elements the theme renders.
	 *
	 * An element style is expected only where the content renders that
	 * element, so a site without buttons or text links is not asked to invent
	 * a look for them. Per-level heading styles (`h1`–`h6`) style headings as
	 * the combined `heading` element does. Links owned by a block that styles
	 * them itself (button, image) are not text links. Block style count is
	 * reported, not required: no source evidence implies a per-block style.
	 *
	 * A page's button that the capture saw unrendered at rest, such as a pager
	 * link the source hides, is reported and not counted as used. A template's
	 * or part's button is judged by the routes that render it: it is skipped
	 * only when every template that places it serves routes, and all of them
	 * record it as unrendered.
	 *
	 * The editor's appearance controls (margin, padding, border, line height,
	 * link color, position) are required: without `settings.appearanceTools`
	 * core hides them, however well the theme is styled. Layout sizes are
	 * reported, not required: a source need not have one content width.
	 *
	 * @param array<string,mixed>    $json            Parsed theme.json.
	 * @param array<array-key,mixed> $template_blocks Parsed templates by file.
	 * @param array<string,string>   $parts           Template part markup by file.
	 * @param array<array-key,mixed> $route_blocks    Parsed route content, keyed as `$routes`.
	 * @param array<array-key,mixed> $routes          Measured routes.
	 * @param array<string,mixed>    $context         Scorecard context.
	 * @return array<string,mixed>
	 */
	private static function theme_json( array $json, array $template_blocks, array $parts, array $route_blocks, array $routes, array $context ): array {
		$used       = array();
		$blocks     = array();
		$unrendered = array();
		$sources    = array();
		$served     = array();
		foreach ( $route_blocks as $key => $parsed ) {
			$hidden = array();
			foreach ( $routes[ $key ]['unrendered_landmarks'] ?? array() as $row ) {
				if ( 'button' === ( $row['area'] ?? '' ) ) {
					$hidden[ (string) ( $row['text_fingerprint'] ?? '' ) ] = true;
				}
			}
			$sources[] = array( (string) ( $routes[ $key ]['route'] ?? $key ), $parsed, $hidden );
			$served[ (string) self::served_template( $routes[ $key ], $template_blocks, $context ) ][] = $hidden;
		}
		// Buttons hidden on every route a template serves, and in a part on
		// every route of every template that places it.
		$part_hidden = array();
		foreach ( $template_blocks as $slug => $parsed ) {
			$hidden    = isset( $served[ $slug ] ) ? array_intersect_key( ...$served[ $slug ] ) : array();
			$sources[] = array( 'templates/' . $slug, $parsed, $hidden );
			foreach ( self::part_references( $parsed, $parts ) as $reference ) {
				$part                 = (string) ( $reference['attrs']['slug'] ?? '' );
				$part_hidden[ $part ] = array_intersect_key( $part_hidden[ $part ] ?? $hidden, $hidden );
			}
		}
		foreach ( $parts as $slug => $markup ) {
			$sources[] = array( 'parts/' . $slug, parse_blocks( $markup ), $part_hidden[ $slug ] ?? array() );
		}
		foreach ( $sources as list( $source, $parsed, $hidden ) ) {
			foreach ( self::flatten( $parsed ) as $block ) {
				if ( $hidden && 'core/button' === $block['blockName'] && isset( $hidden[ self::block_fingerprint( array( $block ) ) ] ) ) {
					$unrendered[ $source ] = ( $unrendered[ $source ] ?? 0 ) + 1;
					continue;
				}
				$blocks[] = $block;
			}
		}
		foreach ( $blocks as $block ) {
			$html = (string) ( $block['innerHTML'] ?? '' );
			if ( 'core/button' === $block['blockName'] ) {
				$used['button'] = true;
			} elseif ( 'core/image' !== $block['blockName'] && preg_match( '/<a\s[^>]*\bhref=/i', $html ) ) {
				$used['link'] = true;
			}
			if ( 'core/heading' === $block['blockName'] || preg_match( '/<h[1-6][\s>]/i', $html ) ) {
				$used['heading'] = true;
			}
		}
		$styles   = $json['styles']['elements'] ?? array();
		$elements = array();
		foreach ( array( 'link', 'button', 'heading' ) as $name ) {
			$keys              = 'heading' === $name ? array( 'heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ) : array( $name );
			$elements[ $name ] = array(
				'used'   => isset( $used[ $name ] ),
				'styled' => array() !== array_filter( array_intersect_key( $styles, array_flip( $keys ) ) ),
			);
		}
		$layout   = $json['settings']['layout'] ?? array();
		$controls = true === ( $json['settings']['appearanceTools'] ?? null );
		$unstyled = array_keys( array_filter( $elements, static fn( array $element ): bool => $element['used'] && ! $element['styled'] ) );
		return self::check(
			array(
				'elements'           => $elements,
				'unstyled_used'      => $unstyled,
				'unrendered_buttons' => $unrendered,
				'block_style_count'  => count( $json['styles']['blocks'] ?? array() ),
				'appearance_tools'   => $controls,
				'content_size'       => $layout['contentSize'] ?? null,
				'wide_size'          => $layout['wideSize'] ?? null,
			),
			array(
				'unstyled_used'    => 0,
				'appearance_tools' => true,
			),
			array() === $unstyled && $controls
		);
	}

	/**
	 * Measure proportionate assets. The functions.php limit sits just past
	 * developer-built block themes (at most 6.4 KB, lab/import-loop/calibrate.mjs).
	 */
	private static function proportionate_assets( string $theme_dir, array $context ): array {
		$css       = self::files( $theme_dir, 'css' );
		$bytes     = array_sum( array_map( 'strlen', $css ) );
		$source    = $context['source_css_bytes'] ?? null;
		$ratio     = $source > 0 ? $bytes / $source : null;
		$functions = strlen( self::contents( $theme_dir . '/functions.php' ) );
		return self::check(
			array(
				'theme_css_bytes'     => $bytes,
				'source_css_bytes'    => $source,
				'css_ratio'           => $ratio,
				'css_file_count'      => count( $css ),
				'functions_php_bytes' => $functions,
			),
			array(
				'css_ratio_max'           => 3,
				'css_file_count_max'      => 20,
				'functions_php_bytes_max' => 8192,
			),
			null === $ratio ? null : $ratio <= 3 && count( $css ) <= 20 && $functions <= 8192
		);
	}

	/** Measure content quality. */
	private static function content_quality( array $routes, array $route_blocks ): array {
		$totals    = array();
		$worst     = array();
		$per_route = array();
		foreach ( $routes as $key => $route ) {
			$path       = (string) ( $route['route'] ?? $key );
			$content    = (string) ( $route['post_content'] ?? '' );
			$blocks     = $route_blocks[ $key ];
			$raw_styles = preg_match_all( '/\sstyle\s*=\s*[\'\"]/i', $content );
			$metrics    = array(
				'block_count'                 => 0,
				'core_html_count'             => 0,
				'custom_block_count'          => 0,
				'provider_block_count'        => 0,
				'inline_style_attributes'     => max( 0, $raw_styles - self::native_inline_styles( $blocks ) ),
				'raw_inline_style_attributes' => $raw_styles,
				'max_nesting_depth'           => 0,
			);
			self::content_metrics( $blocks, 1, $metrics );
			$existing = $route['editability_report']['metrics'] ?? array();
			foreach ( array(
				'block_count'       => 'block_count',
				'core_html_count'   => 'raw_html_block_count',
				'max_nesting_depth' => 'max_nesting_depth',
			) as $target => $source ) {
				if ( isset( $existing[ $source ] ) ) {
					$metrics[ $target ] = $existing[ $source ];
				}
			}
			$per_route[ $path ] = $metrics;
			foreach ( $metrics as $name => $value ) {
				$totals[ $name ] = 'max_nesting_depth' === $name
					? max( $totals[ $name ] ?? 0, $value )
					: ( $totals[ $name ] ?? 0 ) + $value;
				if ( ! isset( $worst[ $name ] ) || $value > $worst[ $name ]['value'] ) {
					$worst[ $name ] = array(
						'route' => $path,
						'value' => $value,
					);
				}
			}
		}
		return self::check(
			array(
				'totals'       => $totals,
				'worst_routes' => $worst,
				'routes'       => $per_route,
			),
			array(
				'core_html_count_max'                   => 0,
				'custom_block_count_max'                => 0,
				'inline_style_attributes_per_route_max' => 50,
				'block_count_per_route_max'             => 500,
				'max_nesting_depth'                     => 12,
			),
			( $totals['core_html_count'] ?? 0 ) === 0 && ( $totals['custom_block_count'] ?? 0 ) === 0 && ( $worst['inline_style_attributes']['value'] ?? 0 ) <= 50 && ( $worst['block_count']['value'] ?? 0 ) <= 500 && ( $worst['max_nesting_depth']['value'] ?? 0 ) <= 12
		);
	}

	/** Count editor-owned style attributes in each parsed block's own markup. */
	private static function native_inline_styles( array $blocks ): int {
		$count = 0;
		foreach ( $blocks as $block ) {
			$count += self::native_inline_styles( $block['innerBlocks'] ?? array() );
			$html   = $block['innerHTML'] ?? '';
			if ( '' === trim( $html ) ) {
				continue;
			}
			$document = new DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$document->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			foreach ( $document->getElementsByTagName( '*' ) as $element ) {
				if ( ! $element->hasAttribute( 'style' ) ) {
					continue;
				}
				if ( 'mark' === $element->tagName && in_array( 'has-inline-color', (array) preg_split( '/\s+/', trim( $element->getAttribute( 'class' ) ) ), true ) ) {
					++$count;
				} elseif ( 'core/image' === $block['blockName'] && 'img' === $element->tagName && self::native_image_style( $element->getAttribute( 'style' ), $block['attrs'] ?? array() ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/** Exempt an image only when every declaration matches an explicit native setting. */
	private static function native_image_style( string $style, array $attrs ): bool {
		$expected = array();
		foreach ( array(
			'scale'       => 'object-fit',
			'width'       => 'width',
			'height'      => 'height',
			'aspectRatio' => 'aspect-ratio',
		) as $attribute => $property ) {
			if ( isset( $attrs[ $attribute ] ) && is_scalar( $attrs[ $attribute ] ) ) {
				$value = (string) $attrs[ $attribute ];
				if ( in_array( $attribute, array( 'width', 'height' ), true ) && is_numeric( $value ) ) {
					$value .= 'px';
				}
				$expected[ $property ] = $value;
			}
		}
		$found = false;
		foreach ( explode( ';', $style ) as $declaration ) {
			if ( '' === trim( $declaration ) ) {
				continue;
			}
			$parts    = explode( ':', $declaration, 2 );
			$property = strtolower( trim( $parts[0] ) );
			if ( ! isset( $parts[1], $expected[ $property ] ) || trim( $parts[1] ) !== $expected[ $property ] ) {
				return false;
			}
			$found = true;
		}
		return $found;
	}

	/** Measure theme metadata. */
	private static function theme_metadata( string $theme_dir, array $context ): array {
		$headers = array();
		$style   = self::contents( $theme_dir . '/style.css' );
		foreach ( array( 'Theme Name', 'Description', 'Requires at least', 'Tested up to', 'Requires PHP', 'License' ) as $header ) {
			preg_match( '/^[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':([^\r\n]*)/mi', $style, $match );
			$headers[ $header ] = trim( explode( '*/', $match[1] ?? '', 2 )[0] );
		}
		// Only explicit absence makes the screenshot threshold inapplicable.
		$measure_screenshot = Static_Site_Importer_Theme_Screenshot::STATUS_ABSENT !== ( $context['theme_preview_status'] ?? null );
		$screenshot         = $measure_screenshot ? is_file( $theme_dir . '/screenshot.png' ) : null;
		return self::check(
			array(
				'headers'           => $headers,
				'screenshot_exists' => $screenshot,
			),
			array(
				'all_headers_populated' => true,
				'screenshot_exists'     => true,
			),
			in_array( '', $headers, true ) ? false : $screenshot
		);
	}

	/** Measure template economy. */
	private static function template_economy( array $template_blocks ): array {
		$fingerprints        = array();
		$custom_fingerprints = array();
		$chunks              = array();
		$standard            = array( 'index', 'front-page', 'home', 'page', 'single', 'singular', 'archive', 'author', 'category', 'tag', 'taxonomy', 'date', 'search', '404', 'attachment' );
		$custom              = 0;
		foreach ( $template_blocks as $slug => $blocks ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve the existing structure fingerprint encoding.
			$fingerprint                  = json_encode( self::structure( $blocks ) );
			$fingerprints[ $fingerprint ] = true;
			if ( ! in_array( $slug, $standard, true ) ) {
				++$custom;
				$custom_fingerprints[ $fingerprint ] = true;
			}
			// Collect subtrees; the reduction below excludes nested double counting and unshareable markup.
			self::collect_chunks( $blocks, (string) $slug, true, $chunks );
		}
		$current_item_copies = self::drop_default_copies( $chunks );
		$repeated            = 0;
		$covered             = array();
		// Largest repeated subtrees first; their descendants are already accounted for.
		uksort( $chunks, static fn( string $a, string $b ): int => strlen( $b ) !== strlen( $a ) ? strlen( $b ) <=> strlen( $a ) : strcmp( $a, $b ) );
		foreach ( $chunks as $chunk => $owners ) {
			if ( count( $owners ) < 2 ) {
				continue;
			}
			$remaining = array_diff_key( $owners, $covered[ $chunk ] ?? array() );
			if ( count( $remaining ) > 1 ) {
				$repeated += strlen( $chunk ) * ( count( $remaining ) - 1 );
				foreach ( self::flatten( parse_blocks( $chunk ) ) as $descendant ) {
					$key             = serialize_block( $descendant );
					$covered[ $key ] = ( $covered[ $key ] ?? array() ) + $remaining;
				}
			}
		}
		$measured = array(
			'custom_template_count'               => $custom,
			'distinct_template_structures'        => count( $fingerprints ),
			'distinct_custom_template_structures' => count( $custom_fingerprints ),
			'repeated_block_markup_bytes'         => $repeated,
		);
		if ( $current_item_copies ) {
			// The import loop recounts from the theme's files, where it has no
			// block registry or template hierarchy: it leaves out these copies.
			$measured['current_item_copies'] = $current_item_copies;
		}
		return self::check(
			$measured,
			array(
				'custom_templates_max'            => count( $custom_fingerprints ),
				'repeated_block_markup_bytes_max' => 0,
			),
			$custom <= count( $custom_fingerprints ) && 0 === $repeated
		);
	}

	/**
	 * Collect the shareable subtrees of a template: serialized block => template
	 * slug => whether every copy there shows only the current item.
	 *
	 * @param array<int,array<string,mixed>>    $blocks  Parsed blocks.
	 * @param string                            $slug    Template slug.
	 * @param bool                              $current Whether the blocks render in the template's own item context.
	 * @param array<string,array<string,bool>>  $chunks  Collected subtrees.
	 */
	private static function collect_chunks( array $blocks, string $slug, bool $current, array &$chunks ): void {
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( self::shareable( $block ) ) {
				$chunk                     = serialize_block( $block );
				$chunks[ $chunk ][ $slug ] = ( $chunks[ $chunk ][ $slug ] ?? true ) && $current && self::shows_only_current_item( $block );
			}
			self::collect_chunks( $block['innerBlocks'] ?? array(), $slug, $current && self::keeps_current_item( $block ), $chunks );
		}
	}

	/**
	 * Drop a default template's copy of a block that shows only the current
	 * item, when a more specific template that falls back to it holds the same
	 * block. Each must show the item, so the copy is no repeated design work.
	 *
	 * @param array<string,array<string,bool>> $chunks Subtrees from collect_chunks().
	 * @return array<string,array<int,string>> MD5 of each dropped block by default template slug.
	 */
	private static function drop_default_copies( array &$chunks ): array {
		$dropped   = array();
		$fallbacks = array();
		foreach ( $chunks as $chunk => $owners ) {
			$current = array_keys( array_filter( $owners ) );
			if ( count( $current ) < 2 ) {
				continue;
			}
			foreach ( $current as $specific ) {
				$specific                 = (string) $specific;
				$fallbacks[ $specific ] ??= array_diff( get_template_hierarchy( $specific ), array( $specific ) );
				foreach ( array_intersect( $fallbacks[ $specific ], array_map( 'strval', $current ) ) as $default ) {
					if ( isset( $chunks[ $chunk ][ $default ] ) ) {
						unset( $chunks[ $chunk ][ $default ] );
						$dropped[ $default ][] = md5( $chunk );
					}
				}
			}
		}
		return $dropped;
	}

	/**
	 * Whether a block shows only what WordPress renders for the current item.
	 *
	 * The block registry says so: a server-rendered block that saves no markup
	 * and asks for the current post, term or comment. A layout container, or a
	 * container that itself renders the current item, qualifies when all it
	 * shows is such blocks: repeats are counted at the outermost repeated
	 * block, so counting the box would count the fields in it again.
	 */
	private static function shows_only_current_item( array $block ): bool {
		$name  = $block['blockName'] ?? null;
		$attrs = $block['attrs'] ?? array();
		$type  = $name ? self::block_type( $name ) : null;
		if ( ! $name || self::holds_content( $attrs, $type ) || self::selects_item( $attrs ) ) {
			return false;
		}
		$renders  = $type && $type->is_dynamic() && array_intersect( array( 'postId', 'termId', 'commentId' ), $type->get_uses_context() );
		$children = $block['innerBlocks'] ?? array();
		$saved    = implode( '', array_filter( $block['innerContent'] ?? array(), 'is_string' ) );
		if ( ! $children && '' === trim( $saved ) ) {
			return (bool) $renders;
		}
		if ( ( ! $renders && ! in_array( $name, self::LAYOUT_CONTAINERS, true ) ) || ! self::keeps_current_item( $block ) || self::shows_html( $saved ) ) {
			return false;
		}
		foreach ( $children as $child ) {
			if ( self::shows_content( array( $child ) ) && ! self::shows_only_current_item( $child ) ) {
				return false;
			}
		}
		return true;
	}

	/** Whether the blocks inside a block still render the template's own item, not a listed or chosen one. */
	private static function keeps_current_item( array $block ): bool {
		if ( self::selects_item( $block['attrs'] ?? array() ) ) {
			return false;
		}
		if ( in_array( $block['blockName'], self::LAYOUT_CONTAINERS, true ) ) {
			return true;
		}
		$type = self::block_type( $block['blockName'] );
		return $type && ! array_intersect( array( 'query', 'termQuery', 'postId', 'termId' ), array_keys( (array) $type->provides_context ) )
			&& ! array_intersect( array( 'query', 'termQuery' ), $type->get_uses_context() );
	}

	/** Whether settings name a fixed item (`productId`, `userId`) instead of the current one. */
	private static function selects_item( array $attrs ): bool {
		foreach ( $attrs as $setting => $value ) {
			if ( $value && preg_match( '/[a-z]Ids?$/', (string) $setting ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether settings hold text, an image or a link the owner saved. */
	private static function holds_content( array $attrs, ?WP_Block_Type $type ): bool {
		foreach ( $attrs as $setting => $value ) {
			if ( in_array( $value, (array) ( $type->attributes[ $setting ]['enum'] ?? array() ), true ) ) {
				continue; // One of the block type's fixed choices.
			}
			if ( in_array( $setting, array( 'layout', 'lock', 'metadata', 'style' ), true ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Search nested settings; the string is never output.
				if ( preg_match( '/"(?:url|src|href|svg)":|url\(/', (string) json_encode( $value ) ) ) {
					return true;
				}
			} elseif ( is_array( $value ) || ( is_string( $value ) && '' !== trim( $value ) && ! in_array( $setting, self::PRESENTATION_SETTINGS, true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The registered type of a block, or null when nothing registers it. */
	private static function block_type( string $name ): ?WP_Block_Type {
		$type = class_exists( 'WP_Block_Type_Registry' ) ? WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;
		return $type instanceof WP_Block_Type ? $type : null;
	}

	/**
	 * Whether a shorter shared form could spare the owner a second edit.
	 *
	 * A reference already is the shared form, and a block without settings,
	 * markup or inner blocks has nothing to edit. A layout container that
	 * opens before the post content and closes after it cannot be a template
	 * part, and the Site Editor inlines a pattern into each template. The
	 * blocks beside the content are still measured one by one. A box that shows
	 * nothing (an empty spacer, a zero-width character) has nothing to edit, and
	 * a part for it would only fill the Site Editor's list of parts.
	 */
	private static function shareable( array $block ): bool {
		if ( in_array( $block['blockName'], array( 'core/template-part', 'core/pattern', 'core/block', 'core/post-content' ), true ) ) {
			return false;
		}
		if ( array() === ( $block['attrs'] ?? array() ) && array() === ( $block['innerBlocks'] ?? array() ) && '' === trim( $block['innerHTML'] ?? '' ) ) {
			return false;
		}
		if ( ! self::shows_content( array( $block ) ) ) {
			return false;
		}
		return ! in_array( $block['blockName'], self::LAYOUT_CONTAINERS, true )
			|| ! in_array( 'core/post-content', array_column( self::flatten( $block['innerBlocks'] ?? array() ), 'blockName' ), true );
	}

	/**
	 * Measure the class names written into block content. Clean output names
	 * every class it authors in the theme's vocabulary: no converter-internal
	 * prefixes and no opaque digests a person cannot read or reuse. An engine
	 * class the compiler renamed into the theme's namespace is still one, so
	 * the plan's rename map identifies it rather than its spelling.
	 *
	 * @param string $theme_slug      Theme namespace authored classes may use.
	 * @param array  $context         Scorecard context (`published_engine_classes`).
	 * @param array  ...$block_groups Parsed block trees keyed by template, part or route.
	 */
	private static function class_naming( string $theme_slug, array $context, array ...$block_groups ): array {
		$tokens = array();
		foreach ( $block_groups as $group ) {
			foreach ( $group as $blocks ) {
				foreach ( self::flatten( $blocks ) as $block ) {
					$split = preg_split( '/\s+/', trim( (string) ( $block['attrs']['className'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
					if ( is_array( $split ) ) {
						array_push( $tokens, ...$split );
					}
				}
			}
		}
		$published  = array_fill_keys( $context['published_engine_classes'] ?? array(), true );
		$renamed    = array_values( array_filter( $tokens, static fn( string $token ): bool => isset( $published[ $token ] ) ) );
		$internal   = array_values( array_filter( $tokens, static fn( string $token ): bool => ! isset( $published[ $token ] ) && preg_match( '/^(?:be|blocks-engine)-/', $token ) ) );
		$engine     = array_merge( $internal, $renamed );
		$opaque     = array_values( array_filter( $tokens, static fn( string $token ): bool => (bool) preg_match( '/(?=[0-9a-f]*[0-9])(?=[0-9a-f]*[a-f])[0-9a-f]{8,}/', $token ) ) );
		$namespaced = '' === $theme_slug ? array() : array_filter( $tokens, static fn( string $token ): bool => str_starts_with( $token, $theme_slug . '-' ) );
		$families   = array();
		foreach ( $internal as $token ) {
			$family              = preg_replace( '/-?[0-9a-f]{6,}(?:-\d+)?$/', '', $token );
			$families[ $family ] = ( $families[ $family ] ?? 0 ) + 1;
		}
		arsort( $families );
		return self::check(
			array(
				'class_tokens'                => count( $tokens ),
				'engine_class_tokens'         => count( $engine ),
				'renamed_engine_class_tokens' => count( $renamed ),
				'distinct_engine_classes'     => count( array_unique( $engine ) ),
				'opaque_class_tokens'         => count( $opaque ),
				'theme_namespaced_tokens'     => count( $namespaced ),
				'engine_class_families'       => $families,
			),
			array(
				'engine_class_tokens_max' => 0,
				'opaque_class_tokens_max' => 0,
			),
			array() === $engine && array() === $opaque
		);
	}

	/** Format measured values, thresholds and status. */
	private static function check( array $value, array $threshold, ?bool $passed ): array {
		return array(
			'measured'       => $value,
			'pass_threshold' => $threshold,
			'status'         => null === $passed ? 'not_measured' : ( $passed ? 'pass' : 'fail' ),
		);
	}

	/** Read a local theme file. */
	private static function contents( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local theme files, not remote URLs.
		return is_file( $path ) && is_readable( $path ) ? (string) file_get_contents( $path ) : '';
	}

	/** Read matching files in stable path order. */
	private static function files( string $dir, string $extension ): array {
		$result = array();
		if ( ! is_dir( $dir ) ) {
			return $result;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && ! $file->isLink() && $extension === $file->getExtension() ) {
				$key            = substr( $file->getPathname(), strlen( $dir ) + 1, -strlen( $extension ) - 1 );
				$result[ $key ] = self::contents( $file->getPathname() );
			}
		}
		ksort( $result );
		return $result;
	}

	/** Flatten named blocks in pre-order: each parent before its inner blocks. */
	private static function flatten( array $blocks ): array {
		$result = array();
		self::flatten_into( $blocks, $result );
		return $result;
	}

	/** Append named blocks to one shared list in pre-order, keeping traversal linear. */
	private static function flatten_into( array $blocks, array &$result ): void {
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$result[] = $block;
			self::flatten_into( $block['innerBlocks'] ?? array(), $result );
		}
	}

	/** Fingerprint block structure without content or IDs. */
	private static function structure( array $blocks ): array {
		$result = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$result[] = array(
				$block['blockName'],
				$block['attrs']['layout']['type'] ?? '',
				$block['attrs']['tagName'] ?? '',
				self::structure( $block['innerBlocks'] ?? array() ),
			);
		}
		return $result;
	}

	/** Count navigation. */
	private static function count_navigation( array $blocks, int &$nav, int &$inline, array &$refs, int &$buttons ): void {
		foreach ( self::flatten( $blocks ) as $block ) {
			if ( 'core/navigation' === $block['blockName'] && ! empty( $block['attrs']['ref'] ) ) {
				++$nav;
				$refs[ $block['attrs']['ref'] ] = true;
			} elseif ( 'core/navigation' === $block['blockName'] ) {
				++$inline;
			}
			if ( 'core/buttons' === $block['blockName'] && count( $block['innerBlocks'] ?? array() ) >= 3 ) {
				++$buttons;
			}
		}
	}

	/** Accumulate recursive content metrics. */
	private static function content_metrics( array $blocks, int $depth, array &$metrics ): void {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( ! $name ) {
				continue;
			}
			++$metrics['block_count'];
			$namespace = strstr( $name, '/', true );
			$provided  = in_array( $namespace, self::PROVIDER_NAMESPACES, true );

			$metrics['core_html_count']      += (int) ( 'core/html' === $name );
			$metrics['provider_block_count'] += (int) $provided;
			$metrics['custom_block_count']   += (int) ( 'core' !== $namespace && ! $provided );
			$metrics['max_nesting_depth']     = max( $depth, $metrics['max_nesting_depth'] );
			self::content_metrics( $block['innerBlocks'] ?? array(), $depth + 1, $metrics );
		}
	}
}
