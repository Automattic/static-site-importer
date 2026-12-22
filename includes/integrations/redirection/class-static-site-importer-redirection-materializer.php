<?php
/**
 * Owner-manageable source routes through Redirection's native REST contract.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-source-route.php';
require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-route-link-rewriter.php';
require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-route-occupant.php';

final class Static_Site_Importer_Redirection_Materializer {
	public const OWNERSHIP_OPTION = 'static_site_importer_redirect_ownership';

	public static function adapter(): array {
		return array(
			'id'                    => 'redirection_routes',
			'provider'              => 'redirection',
			'capability'            => 'redirects',
			'entity_type'           => 'redirect',
			'entity_collection'     => 'redirects',
			'materialization_stage' => 'after_pages',
			'intent_callback'       => array( self::class, 'has_intent' ),
			'defer_dependencies'    => true,
			'export_callback'       => array( self::class, 'export' ),
			'validator'             => array( self::class, 'validate' ),
			'materializer'          => array( self::class, 'materialize' ),
			'rollback_callback'     => array( self::class, 'rollback' ),
			'dependencies'          => array(
				array(
					'type'                  => 'wp_org_plugin',
					'slug'                  => 'redirection',
					'plugin_file'           => 'redirection/redirection.php',
					'availability_callback' => array( self::class, 'available' ),
					'preparation_callback'  => array( self::class, 'prepare' ),
					'missing_apis'          => array( 'redirection-native-database' ),
				),
			),
		);
	}

	public static function has_intent( array $plan, array $args ): bool {
		if ( isset( $args['materialized_receipt'] ) ) {
			$routes = self::routes( $args['materialized_receipt'], $args );
			if ( is_wp_error( $routes ) || ! empty( $routes ) ) {
				return true;
			}
			$owned = get_option( self::OWNERSHIP_OPTION, array() );
			return ! empty( $owned[ (string) ( $args['slug'] ?? '' ) ] );
		}
		if ( ! empty( $args['source_route_aliases'] ) || ! empty( $args['product_categories'] ) || ! empty( $args['product_brands'] ) || ! empty( $args['product_tags'] ) || in_array( 'shop', array_column( (array) ( $args['store_pages'] ?? array() ), 'role' ), true ) ) {
			return true; }
		// Seeded products keep their source route (`/products/<handle>`), which
		// rarely equals the store's native permalink.
		foreach ( $plan['runtime_declarations'] ?? array() as $declaration ) {
			if ( is_array( $declaration ) && 'entity_collection' === ( $declaration['kind'] ?? '' ) && 'products' === ( $declaration['type'] ?? '' ) ) {
				return true;
			}
		}
		foreach ( $plan['pages'] ?? array() as $page ) {
			// The plan route predicts native page ancestry. Provider-owned pages
			// may instead land at a provider permalink after commitment.
			$source = self::served_source_path( (string) ( $page['source_path'] ?? '' ) );
			if ( ! empty( $page['whole_page_candidates'] ) || ( '' !== $source && trim( $source, '/' ) !== trim( (string) ( $page['route']['path'] ?? '' ), '/' ) ) ) {
				return true; }
		}
		foreach ( array_merge( $plan['taxonomy_entities'] ?? array(), $plan['author_entities'] ?? array() ) as $entity ) {
			if ( ! empty( $entity['archive']['source_route'] ) ) {
				return true;
			}
		}
		$owned = function_exists( 'get_option' ) ? get_option( self::OWNERSHIP_OPTION, array() ) : array();
		return is_array( $owned ) && isset( $owned[ (string) ( $args['slug'] ?? '' ) ] );
	}

	/** Directory index filenames belong to the capture, not the public URL. */
	private static function served_source_path( string $source ): string {
		$public = Static_Site_Importer_Source_Route::public_source_route( $source );
		if ( 'index.html' === $public ) {
			return '/';
		}
		if ( str_ends_with( $public, '/index.html' ) ) {
			return '/' . substr( $public, 0, -strlen( '/index.html' ) );
		}
		return '' === $public ? '' : '/' . ltrim( $public, '/' );
	}

	private static function invoke( object|string $receiver, string $method, mixed ...$args ): mixed {
		$callback = array( $receiver, $method );
		if ( ! is_callable( $callback ) ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'Redirection does not expose the required native API.' );
		}
		return call_user_func( $callback, ...$args );
	}

	public static function available(): bool {
		$class = 'Redirection\\Database\\Status';
		if ( ! class_exists( $class ) ) {
			return false; }
		$status = new $class();
		$state  = self::invoke( $status, 'get_json' );
		return is_array( $state ) && 'ok' === ( $state['status'] ?? '' ) && ! self::invoke( $status, 'needs_installing' ) && ! self::invoke( $status, 'needs_updating' ) && ! self::invoke( $status, 'is_error' );
	}

	/** Advance the provider's own bounded install stages rather than writing its tables. */
	public static function prepare() {
		$class = 'Redirection\\Database\\Status';
		if ( ! class_exists( $class ) ) {
			return new WP_Error( 'static_site_importer_redirection_unavailable', 'Redirection has not loaded its native database API.' );
		}
		for ( $step = 0; $step < 32; ++$step ) {
			if ( self::available() ) {
				return true; }
			$status = new $class();
			if ( ! self::invoke( $status, 'needs_installing' ) && ! self::invoke( $status, 'needs_updating' ) && ! self::invoke( $status, 'is_error' ) ) {
				$finish = self::api( 'POST', 'plugin/finish' );
				return is_wp_error( $finish ) ? $finish : self::available();
			}
			$result = self::api( 'POST', 'plugin/data' );
			if ( is_wp_error( $result ) ) {
				return $result; }
			$status = new $class();
			if ( self::invoke( $status, 'is_error' ) ) {
				return new WP_Error( 'static_site_importer_redirection_setup_failed', 'Redirection reported a native database preparation failure.' );
			}
			if ( ! self::invoke( $status, 'needs_installing' ) && ! self::invoke( $status, 'needs_updating' ) ) {
				$finish = self::api( 'POST', 'plugin/finish' );
				return is_wp_error( $finish ) ? $finish : self::available();
			}
		}
		return new WP_Error( 'static_site_importer_redirection_setup_incomplete', 'Redirection did not complete its bounded native installation.' );
	}

	/** Grant Redirection's own access check to the identity-less operator process. */
	public static function operator_access(): string {
		return 'exist';
	}

	public static function api( string $method, string $path, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/redirection/v1/' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params ); } else {
			$request->set_body_params( $params ); }
			// WP-CLI imports are operator-authorized but may have no current user. Satisfy
			// Redirection's documented capability filter only for this in-process call;
			// web requests keep their authenticated user's provider capabilities.
			$operator = Static_Site_Importer_Current_Site_Capabilities::is_operator_process();
			if ( $operator ) {
				add_filter( 'redirection_capability_check', array( self::class, 'operator_access' ), PHP_INT_MAX, 0 );
			}
			try {
				$response = rest_do_request( $request );
			} finally {
				if ( $operator ) {
					remove_filter( 'redirection_capability_check', array( self::class, 'operator_access' ), PHP_INT_MAX );
				}
			}
			if ( $response->is_error() ) {
				return $response->as_error(); }
			$data = $response->get_data();
			return is_array( $data ) ? $data : new WP_Error( 'static_site_importer_redirection_response_invalid', 'Redirection returned no native API result.' );
	}

	public static function validate( mixed $manifest ): array {
		$rows = is_array( $manifest ) ? ( $manifest['redirects'] ?? null ) : null;
		return array(
			'redirects' => array(),
			'errors'    => is_array( $rows ) && array() === $rows ? array() : array(
				array(
					'path'    => '$.redirects',
					'message' => 'Redirect destinations must bind to the committed canonical page receipt.',
				),
			),
		);
	}

	/** Bind typed source paths to the actual destination, never to guessed slugs. */
	public static function routes( array $receipt, array $args, array &$diagnostics = array() ) {
		// switch_theme() changes the active theme but does not load its PHP in
		// this request. Resolve URLs with the same theme filters as the next
		// public request, not core's pre-activation permalink defaults.
		foreach ( $receipt['completed']['operations'] ?? array() as $operation ) {
			if ( 'activate_theme' === ( $operation['kind'] ?? '' ) && function_exists( 'wp_get_active_and_valid_themes' ) && get_stylesheet() === ( $operation['theme_slug'] ?? '' ) ) {
				foreach ( wp_get_active_and_valid_themes() as $theme_directory ) {
					if ( is_readable( $theme_directory . '/functions.php' ) ) {
						require_once $theme_directory . '/functions.php';
					}
				}
				break;
			}
		}
		$pages       = $receipt['plan']['pages'] ?? array();
		$ids         = $receipt['completed']['pages'] ?? array();
		$aliases     = Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $args['source_route_aliases'] ?? array(), array_column( $pages, 'source_path' ) );
		$alias_paths = array();
		foreach ( $aliases as $source => $paths ) {
			foreach ( $paths as $path ) {
				$alias_paths[ '/' . ltrim( self::canonical_source_route( $path ), '/' ) ] = $source;
			}
		}
		// Plan paths are home-relative; Redirection matches the full request path.
		$home_path = rtrim( self::canonical_source_route( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
		$routes    = array();
		$documents = array();
		foreach ( $pages as $page ) {
			$source = (string) ( $page['source_path'] ?? '' );
			$id     = (int) ( $ids[ $source ] ?? 0 );
			if ( $id <= 0 ) {
				continue; }
			// Inventory, writes, identification and ownership use the provider's stored form.
			$route_path = self::canonical_source_route( (string) ( $page['route']['path'] ?? '' ) );
			if ( ! empty( $page['synthetic'] ) && 'draft' === ( $page['materialized_post_status'] ?? '' ) && ( ! isset( $page['alias_target_source_path'] ) || ( $alias_paths[ $route_path ] ?? null ) === $page['alias_target_source_path'] ) && 'draft' === get_post_status( $id ) ) {
				// This native row supplies descendant ancestry; its exact public URL
				// is owned by the alias bound to a different page receipt, or by no
				// source document at all.
				continue;
			}
			$target = get_permalink( $id );
			if ( ! is_string( $target ) || '' === $target ) {
				return new WP_Error( 'static_site_importer_redirect_destination_missing', 'A committed source document has no native destination URL.' );
			}
			$public = self::served_source_path( $source );
			foreach ( array( $route_path, $public ) as $served ) {
				if ( '' !== trim( (string) $served, '/' ) ) {
					$documents[ trim( self::canonical_source_route( (string) $served ), '/' ) ] = $id;
				}
			}
			$sources = array_merge(
				array( $route_path, $public ),
				$aliases[ $source ] ?? array()
			);
			foreach ( $sources as $from ) {
				if ( '' === (string) $from ) {
					continue;
				}
				$result = self::add_route( $routes, $diagnostics, (string) $from, $target, $home_path, $id );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		// A term archive document is not a page, so aliases naming it bind to
		// the applied term instead (a content index's old label URLs).
		$archive_sources = array();
		foreach ( $receipt['plan']['taxonomy_entities'] ?? array() as $entity ) {
			if ( is_string( $entity['archive']['source_path'] ?? null ) && '' !== $entity['archive']['source_path'] ) {
				$archive_sources[ ( $entity['taxonomy'] ?? '' ) . ':' . ( $entity['slug'] ?? '' ) ] = $entity['archive']['source_path'];
			}
		}
		$archive_aliases = array() === $archive_sources ? array() : Static_Site_Importer_Redirects_Manifest::aliases_for_source_paths( $args['source_route_aliases'] ?? array(), array_values( $archive_sources ) );
		// Only applied entities may claim archive routes. Terms carry their
		// source route in the receipt; authors bind the plan archive by slug.
		foreach ( array( 'taxonomy_entities', 'author_entities' ) as $collection ) {
			foreach ( $receipt['completed'][ $collection ] ?? array() as $entity ) {
				if ( 'taxonomy_entities' === $collection ) {
					if ( (int) ( $entity['term_id'] ?? 0 ) <= 0 ) {
						continue;
					}
					$from   = (string) ( $entity['archive_route'] ?? '' );
					$target = get_term_link( (int) $entity['term_id'], (string) ( $entity['taxonomy'] ?? '' ) );
				} else {
					if ( (int) ( $entity['user_id'] ?? 0 ) <= 0 ) {
						continue;
					}
					$from = '';
					foreach ( $receipt['plan']['author_entities'] ?? array() as $author ) {
						if ( ( $author['slug'] ?? '' ) === ( $entity['slug'] ?? '' ) ) {
							$from = (string) ( $author['archive']['source_route'] ?? '' );
							break;
						}
					}
					$target = get_author_posts_url( (int) $entity['user_id'] );
				}
				if ( '' === $from ) {
					continue;
				}
				if ( ! is_string( $target ) || '' === $target ) {
					return new WP_Error( 'static_site_importer_redirect_destination_missing', 'A committed archive has no native destination URL.' );
				}
				$result = self::add_route( $routes, $diagnostics, $from, $target, $home_path );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( 'taxonomy_entities' === $collection ) {
					$archive_source = $archive_sources[ ( $entity['taxonomy'] ?? '' ) . ':' . ( $entity['slug'] ?? '' ) ] ?? '';
					foreach ( $archive_aliases[ $archive_source ] ?? array() as $alias ) {
						$result = self::add_route( $routes, $diagnostics, (string) $alias, $target, $home_path );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
				}
				$request_path = $home_path . '/' . ltrim( self::canonical_source_route( $from ), '/' );
				$target_path  = rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) );
				if ( ( $routes[ $request_path ] ?? null ) === $target && trim( $request_path, '/' ) !== trim( $target_path, '/' ) ) {
					// Redirection owns the entire paged family, not a theme or WP rewrite.
					$pattern = '^' . preg_quote( rtrim( $request_path, '/' ), '~' ) . '/page/([1-9][0-9]*)/?$';
					global $wp_rewrite;
					if ( wp_parse_url( $target, PHP_URL_QUERY ) ) {
						$paged_target = $target . '&paged=$1';
					} else {
						$pagination_base = $wp_rewrite->pagination_base ?? 'page';
						$paged_target    = rtrim( $target, '/' ) . '/' . $pagination_base . '/$1/';
					}
					if ( isset( $routes[ $pattern ] ) && $routes[ $pattern ] !== $paged_target ) {
						return new WP_Error( 'static_site_importer_redirect_ambiguous', 'More than one destination claims a source route.', array( 'source_route' => $pattern ) );
					}
					$routes[ $pattern ] = $paged_target;
				}
			}
		}
		// A seeded product's source route reaches its native permalink, so the
		// old product URL keeps working (`/products/<handle>` to
		// `/product/<slug>/`). The product owns its canonical identity when a
		// whole-page handoff moved the captured page document onto it. A
		// captured page committed as its own post keeps its route: the product
		// view does not carry that document, so a redirect would hide it.
		foreach ( self::seeded_entity_routes( $receipt ) as $from => $id ) {
			$document = $documents[ trim( self::canonical_source_route( $from ), '/' ) ] ?? $id;
			if ( $document !== $id ) {
				continue;
			}
			$target = get_permalink( $id );
			if ( ! is_string( $target ) || '' === $target ) {
				continue;
			}
			$result = self::add_route( $routes, $diagnostics, $from, $target, $home_path, $id, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		// A store's declared category, tag and brand listings that no committed
		// document claims resolve to their seeded archives (or the shop), so
		// the old store URLs keep working (BigCommerce `/categories/storage.html`).
		$listing_routes = Static_Site_Importer_Entity_Materializer_Registry::operation( 'provider_listing_routes' );
		$listings       = null === $listing_routes ? array() : $listing_routes( array(), $args );
		foreach ( $listings as $from => $target ) {
			if ( isset( $routes[ $home_path . '/' . ltrim( self::canonical_source_route( $from ), '/' ) ] ) || Static_Site_Importer_Route_Occupant::published_route_owner( $from ) ) {
				continue;
			}
			$result = self::add_route( $routes, $diagnostics, $from, self::resolved_target( $target ), $home_path );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		// Paged families are the only pattern sources; exact sources are keys.
		$families = array_values( array_filter( array_keys( $routes ), static fn( string $source ): bool => str_starts_with( $source, '^' ) ) );
		foreach ( $routes as $from => $target ) {
			if ( str_starts_with( $from, '^' ) ) {
				foreach ( $routes as $other => $destination ) {
					if ( ! str_starts_with( $other, '^' ) && 1 === preg_match( '~' . $from . '~', $other ) ) {
						return new WP_Error( 'static_site_importer_redirect_ambiguous', 'An exact source route overlaps an archive pagination family.', array( 'source_route' => $other ) );
					}
				}
			}
			$path = rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) );
			if ( isset( $routes[ $path ] ) || array_filter( $families, static fn( string $source ): bool => 1 === preg_match( '~' . $source . '~', $path ) ) ) {
				return new WP_Error( 'static_site_importer_redirect_chain_unproven', 'A destination is itself a source redirect; native final destinations are required.' );
			}
		}
		ksort( $routes, SORT_STRING );
		return $routes;
	}

	/**
	 * Source routes of entities a provider seeded, from the committed entity
	 * reports: each `products` row with a native id and its `source_route`.
	 *
	 * @param array<string,mixed> $receipt Materialized receipt.
	 * @return array<string,int> Source route => native post id.
	 */
	private static function seeded_entity_routes( array $receipt ): array {
		$routes  = array();
		$reports = $receipt['completed']['runtime_declarations']['entities'] ?? array();
		foreach ( is_array( $reports ) ? $reports : array() as $report ) {
			foreach ( is_array( $report['products'] ?? null ) ? $report['products'] : array() as $row ) {
				$id    = (int) ( $row['id'] ?? 0 );
				$route = is_string( $row['source_route'] ?? null ) ? $row['source_route'] : '';
				if ( $id > 0 && '' !== trim( $route, '/' ) && in_array( $row['status'] ?? '', array( 'created', 'updated' ), true ) ) {
					$routes[ $route ] = $id;
				}
			}
		}
		return $routes;
	}

	/**
	 * Which sources also answer other spellings of their letter case.
	 *
	 * WordPress ignores case in page addresses, and a capture can record one
	 * address in two spellings, so an old address should not 404 over case alone.
	 * A source stays exact when another source or any destination differs from it
	 * only by case (or a final slash, which rules ignore): it would take that
	 * request, or redirect to itself. Patterns are always exact.
	 *
	 * @param array<string,string> $routes Source route => destination.
	 * @return array<string,bool>
	 */
	public static function case_insensitive_sources( array $routes ): array {
		$fold  = static fn( string $path ): string => mb_strtolower( rtrim( $path, '/' ) );
		$taken = array_count_values( array_map( $fold, array_map( 'strval', array_keys( $routes ) ) ) );
		foreach ( $routes as $target ) {
			$path           = $fold( rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) ) );
			$taken[ $path ] = ( $taken[ $path ] ?? 0 ) + 1;
		}
		$sources = array();
		foreach ( array_keys( $routes ) as $from ) {
			$from             = (string) $from;
			$sources[ $from ] = ! str_starts_with( $from, '^' ) && 1 === $taken[ $fold( $from ) ];
		}
		return $sources;
	}

	/** A concrete request for provider collision checks of our paged family. */
	private static function route_sample( string $from ): string {
		return str_starts_with( $from, '^' ) ? str_replace( array( '\\', '([1-9][0-9]*)/?$' ), array( '', '2/' ), substr( $from, 1 ) ) : $from;
	}

	/** Decode captured paths before applying Redirection's storage sanitizer. */
	private static function canonical_source_route( string $route ): string {
		$route = rawurldecode( $route );
		return class_exists( 'Red_Item_Sanitize' ) ? ( new Red_Item_Sanitize() )->sanitize_url( $route, false ) : $route;
	}

	/**
	 * The form a destination is stored in: own-site targets lose their origin,
	 * so a rule keeps working when the site moves to another domain.
	 */
	public static function stored_target( string $target ): string {
		$origin = self::origin( home_url( '/' ) );
		if ( '' === $origin || self::origin( $target ) !== $origin ) {
			return $target;
		}
		$path = preg_replace( '~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $target );
		// A path starting with two slashes would be read as another host.
		if ( ! is_string( $path ) || ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) ) {
			return $target;
		}
		return $path;
	}

	/** The current site's URL for a stored destination, whichever form it is in. */
	public static function resolved_target( string $target ): string {
		if ( ! str_starts_with( $target, '/' ) || str_starts_with( $target, '//' ) ) {
			return $target;
		}
		preg_match( '~^[a-z][a-z0-9+.-]*://[^/?#]*~i', home_url( '/' ), $origin );
		return ( $origin[0] ?? '' ) . $target;
	}

	/** Host and port, ignoring the scheme: http and https address the same site. */
	private static function origin( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (string) wp_parse_url( $url, PHP_URL_PORT );
		return '' === $host ? '' : $host . ( '' === $port ? '' : ':' . $port );
	}

	/** Apply the same canonical source and collision checks to every native entity. */
	private static function add_route( array &$routes, array &$diagnostics, string $from, string $target, string $home_path, int $post_id = 0, bool $owns_identity = false ) {
		$from         = '/' . ltrim( self::canonical_source_route( $from ), '/' );
		$request_path = $home_path . $from;
		$target_path  = rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) );
		if ( trim( $request_path, '/' ) === trim( $target_path, '/' ) ) {
			return true;
		}
		// A seeded entity's source route needs a rule even when core's 404 slug
		// guess happens to reach it: the guess is a fallback, not a mapping.
		$claim = Static_Site_Importer_Route_Occupant::source_claim( $from, $post_id, array(), $owns_identity );
		if ( isset( $claim['diagnostic'] ) ) {
			$diagnostics[ $from ] = $claim['diagnostic'];
			return true;
		}
		if ( $claim['native'] ) {
			return true;
		}
		if ( isset( $routes[ $request_path ] ) && $routes[ $request_path ] !== $target && ! $owns_identity ) {
			return new WP_Error( 'static_site_importer_redirect_ambiguous', 'More than one destination claims a source route.', array( 'source_route' => $request_path ) );
		}
		$routes[ $request_path ] = $target;
		return true;
	}

	private static function find( array $filter ) {
		$result = self::api(
			'GET',
			'redirect',
			array(
				'filterBy' => $filter,
				'per_page' => 200,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result; }
		if ( (int) ( $result['total'] ?? 0 ) > 200 ) {
			return new WP_Error( 'static_site_importer_redirect_conflicts_unbounded', 'The native rule collision inventory exceeds its bounded verification window.' );
		}
		return $result['items'] ?? array();
	}

	private static function config( array $item ): array {
		return array_intersect_key( $item, array_flip( array( 'id', 'url', 'regex', 'match_type', 'action_type', 'action_code', 'action_data', 'match_data', 'group_id', 'enabled', 'title' ) ) );
	}

	/** The provider's own matcher covers regex, case and slash semantics without visits. */
	private static function matches( array $item, string $path ): bool {
		if ( empty( $item['enabled'] ) ) {
			return false; }
		$url_class   = 'Redirection\\Url\\Url';
		$flags_class = 'Redirection\\Url\\SourceFlags';
		if ( ! class_exists( $url_class ) || ! class_exists( $flags_class ) ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'Redirection did not expose its native source matcher.' );
		}
		$flags               = is_array( $item['match_data']['source'] ?? null ) ? $item['match_data']['source'] : array();
		$flags['flag_regex'] = ! empty( $item['regex'] );
		return (bool) self::invoke( new $url_class( (string) $item['url'] ), 'is_match', $path, new $flags_class( $flags ) );
	}

	private static function inventory() {
		// Collision checks read the provider's complete inventory, however large;
		// the page budget only guards against a provider that never converges.
		$items = array();
		$pages = 1;
		for ( $page = 0; $page < $pages; ++$page ) {
			$result = self::api(
				'GET',
				'redirect',
				array(
					'per_page' => 200,
					'page'     => $page,
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result; }
			$total = (int) ( $result['total'] ?? 0 );
			$pages = max( $pages, (int) ceil( $total / 200 ) );
			$items = array_merge( $items, $result['items'] ?? array() );
			if ( count( $items ) >= $total ) {
				return $items; }
		}
		return new WP_Error( 'static_site_importer_redirect_inventory_incomplete', 'The provider did not return its complete rule inventory.' );
	}

	public static function materialize( array $manifest, array $args ) {
		$receipt     = $args['materialized_receipt'] ?? array();
		$diagnostics = array();
		$routes      = self::routes( $receipt, $args, $diagnostics );
		if ( is_wp_error( $routes ) ) {
			return $routes; }
		$scope = (string) ( $receipt['theme']['slug'] ?? $args['slug'] ?? '' );
		if ( '' === $scope ) {
			return new WP_Error( 'static_site_importer_redirect_scope_missing', 'Native rules require a stable import scope.' ); }
		$ownership_existed = null !== get_option( self::OWNERSHIP_OPTION, null );
		$before            = get_option( self::OWNERSHIP_OPTION, array() );
		$before            = is_array( $before ) ? $before : array();
		$owned             = $before[ $scope ] ?? array();
		$journal           = array(
			'scope'             => $scope,
			'ownership_existed' => $ownership_existed,
			'ownership_before'  => $before,
			'rules'             => array(),
			'created_group'     => 0,
		);
		$report            = array(
			'status'      => 'completed',
			'provider'    => 'redirection',
			'counts'      => array(
				'mapped'  => 0,
				'created' => 0,
				'updated' => 0,
			),
			'mutations'   => array(),
			'diagnostics' => array_values( $diagnostics ),
			'rollback'    => $journal,
		);
		if ( array() === $routes && empty( $owned ) ) {
			return $report;
		}
		if ( ! self::available() ) {
			$dependencies = Static_Site_Importer_Dependency_Manager::materialize_deferred_dependencies( self::adapter(), $args );
			if ( is_wp_error( $dependencies ) ) {
				return $dependencies;
			}
			$report['dependencies'] = $dependencies;
		}
		$next = array(
			'group_id' => (int) ( $owned['group_id'] ?? 0 ),
			'rules'    => array(),
		);
		try {
			// Inspect every occupied native source before writing any rule.
			$inventory = self::inventory();
			if ( is_wp_error( $inventory ) ) {
				return $inventory; }
			$existing    = array();
			$ignore_case = self::case_insensitive_sources( $routes );
			// Our own rules for sources this import dropped are retired below.
			$retiring = array_column( array_diff_key( $owned['rules'] ?? array(), $routes ), 'config', 'id' );
			foreach ( $routes as $from => $target ) {
				foreach ( $inventory as $item ) {
					if ( isset( $retiring[ (int) ( $item['id'] ?? 0 ) ] ) && self::config( $item ) === $retiring[ (int) $item['id'] ] ) {
						continue; }
					// Exact owner rules anywhere in the paged family also conflict.
					$family_match = str_starts_with( $from, '^' ) && empty( $item['regex'] ) && 1 === preg_match( '~' . $from . '~', (string) ( $item['url'] ?? '' ) );
					if ( ( $item['url'] ?? '' ) !== $from && ! $family_match && ! self::matches( $item, self::route_sample( $from ) ) ) {
						continue; }
					if ( isset( $existing[ $from ] ) || (int) ( $item['id'] ?? 0 ) !== (int) ( $owned['rules'][ $from ]['id'] ?? 0 ) || self::config( $item ) !== ( $owned['rules'][ $from ]['config'] ?? null ) ) {
						return new WP_Error( 'static_site_importer_redirect_owner_conflict', 'An owner-created or edited native rule occupies a source route.' );
					}
					$existing[ $from ] = $item;
				}
				if ( isset( $owned['rules'][ $from ] ) && ! isset( $existing[ $from ] ) ) {
					return new WP_Error( 'static_site_importer_redirect_owner_conflict', 'A previously owned rule was removed or moved by its owner.' );
				}
			}
			if ( array() !== $routes && 0 === $next['group_id'] ) {
				$name = 'Imported source routes: ' . $scope;
				// Redirection truncates native group names at 50 bytes. Keep the
				// full scope's identity before calling its create/readback contract.
				if ( strlen( $name ) > 50 ) {
					$name = 'Imported source routes: ' . substr( hash( 'sha256', $scope ), 0, 26 );
				}
				$groups = self::api(
					'GET',
					'group',
					array(
						'filterBy' => array( 'name' => $name ),
						'per_page' => 200,
					)
				);
				if ( is_wp_error( $groups ) ) {
					return $groups; }
				foreach ( $groups['items'] ?? array() as $group_item ) {
					if ( ( $group_item['name'] ?? '' ) === $name ) {
						return new WP_Error( 'static_site_importer_redirect_owner_conflict', 'An unrelated native group uses the proposed import scope.' );
					}
				}
				$group = self::api(
					'POST',
					'group',
					array(
						'name'     => $name,
						'moduleId' => 1,
						'filterBy' => array( 'name' => $name ),
						'per_page' => 200,
					)
				);
				if ( is_wp_error( $group ) ) {
					return $group; }
				foreach ( $group['items'] ?? array() as $item ) {
					if ( ( $item['name'] ?? '' ) === $name ) {
						$next['group_id'] = (int) $item['id'];
						break; }
				}
				if ( $next['group_id'] <= 0 ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'The native provider did not return its created group.' ); }
				$report['rollback']['created_group'] = $next['group_id'];
				$report['mutations'][]               = array(
					'status'   => 'created',
					'group_id' => $next['group_id'],
				);
			}
			foreach ( $routes as $from => $target ) {
				$target = self::stored_target( $target );
				$params = array(
					'url'         => $from,
					'group_id'    => $next['group_id'],
					'match_type'  => 'url',
					'action_type' => 'url',
					'action_code' => 301,
					'action_data' => array( 'url' => $target ),
					'match_data'  => array(
						'source' => array(
							'flag_regex'    => str_starts_with( $from, '^' ),
							'flag_case'     => $ignore_case[ $from ],
							'flag_trailing' => true,
							'flag_query'    => 'pass',
						),
					),
					'title'       => 'Imported source route ' . substr( hash( 'sha256', $scope . "\n" . $from ), 0, 20 ),
					'enabled'     => true,
					'filterBy'    => array( 'url' => $from ),
					'per_page'    => 200,
				);
				$old    = $existing[ $from ] ?? null;
				$result = self::api( 'POST', null === $old ? 'redirect' : 'redirect/' . $old['id'], $params );
				if ( is_wp_error( $result ) ) {
					// ssi-error-class: propagated
					throw new RuntimeException( $result->get_error_message() ); }
				// Journal the native write response before any follow-up request can fail.
				$written_items = null === $old ? ( $result['items'] ?? array() ) : ( isset( $result['item'] ) ? array( $result['item'] ) : array() );
				$saved         = array_values( array_filter( $written_items, static fn( array $item ): bool => ( $item['url'] ?? '' ) === $from && ( $item['title'] ?? '' ) === $params['title'] ) );
				if ( 1 !== count( $saved ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'The native write response did not identify its committed rule.' );
				}
				$item          = $saved[0];
				$journal_index = null;
				if ( null === $old || self::config( $old ) !== self::config( $item ) || empty( $old['enabled'] ) ) {
					$status = null === $old ? 'created' : 'updated';
					++$report['counts'][ $status ];
					$journal_index                 = count( $report['rollback']['rules'] );
					$report['rollback']['rules'][] = array(
						'id'     => (int) $item['id'],
						'before' => $old,
						'after'  => self::config( $item ),
					);
					$report['mutations'][]         = array(
						'status' => $status,
						'id'     => (int) $item['id'],
					);
				}
				if ( null !== $old && empty( $old['enabled'] ) ) {
					$enabled = self::api( 'POST', 'bulk/redirect/enable', array( 'items' => array( $old['id'] ) ) );
					if ( is_wp_error( $enabled ) ) {
						// ssi-error-class: propagated
						throw new RuntimeException( $enabled->get_error_message() ); }
					$report['rollback']['rules'][ $journal_index ]['after']['enabled'] = true;
				}
				$items = self::find( array( 'url' => $from ) );
				if ( is_wp_error( $items ) ) {
					// ssi-error-class: propagated
					throw new RuntimeException( $items->get_error_message() ); }
				$saved = array_values( array_filter( $items, static fn( array $item ): bool => ( $item['url'] ?? '' ) === $from && ( $item['title'] ?? '' ) === $params['title'] ) );
				if ( 1 !== count( $saved ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'The committed native rule is missing or ambiguous.' ); }
				$item = $saved[0];
				if ( null !== $journal_index ) {
					$report['rollback']['rules'][ $journal_index ]['after'] = self::config( $item );
				}
				if ( ( $item['action_data']['url'] ?? null ) !== $target || 301 !== (int) ( $item['action_code'] ?? 0 ) || ( ! empty( $item['regex'] ) !== str_starts_with( $from, '^' ) ) || empty( $item['enabled'] ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'The native rule did not commit its required exact source and destination behavior.' );
				}
				$next['rules'][ $from ] = array(
					'id'     => (int) $item['id'],
					'config' => self::config( $item ),
				);
				if ( null !== $old && self::config( $old ) === self::config( $item ) ) {
					++$report['counts']['mapped'];
					continue; }
			}
			foreach ( $owned['rules'] ?? array() as $from => $stale ) {
				if ( isset( $routes[ $from ] ) ) {
					continue; }
				$items = self::find( array( 'id' => (string) $stale['id'] ) );
				if ( is_wp_error( $items ) || 1 !== count( $items ) || self::config( $items[0] ) !== $stale['config'] ) {
					// ssi-error-class: integrity
					throw new RuntimeException( 'An owner changed a stale rule; it cannot be removed by reimport.' );
				}
				$old = $items[0];
				if ( empty( $old['enabled'] ) ) {
					$next['rules'][ $from ] = $stale;
					continue;
				}
				// Retire the owned rule without destroying its native ID or admin history.
				$result = self::api( 'POST', 'bulk/redirect/disable', array( 'items' => array( $stale['id'] ) ) );
				if ( is_wp_error( $result ) ) {
					// ssi-error-class: propagated
					throw new RuntimeException( $result->get_error_message() ); }
				$retired_config                = self::config( $old );
				$retired_config['enabled']     = false;
				$journal_index                 = count( $report['rollback']['rules'] );
				$report['rollback']['rules'][] = array(
					'id'     => (int) $stale['id'],
					'before' => $old,
					'after'  => $retired_config,
				);
				$report['mutations'][]         = array(
					'status' => 'updated',
					'id'     => (int) $stale['id'],
				);
				$retired                       = self::find( array( 'id' => (string) $stale['id'] ) );
				if ( is_wp_error( $retired ) || 1 !== count( $retired ) || ! empty( $retired[0]['enabled'] ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'The native provider did not prove rule retirement.' );
				}
				$next['rules'][ $from ]                                 = array(
					'id'     => (int) $stale['id'],
					'config' => self::config( $retired[0] ),
				);
				$report['rollback']['rules'][ $journal_index ]['after'] = self::config( $retired[0] );
			}
			$after                                 = $before;
			$after[ $scope ]                       = $next;
			$report['rollback']['ownership_after'] = $after;
			update_option( self::OWNERSHIP_OPTION, $after );
			if ( get_option( self::OWNERSHIP_OPTION, array() ) !== $after ) {
				// ssi-error-class: operational
				throw new RuntimeException( 'Native rule ownership could not be committed.' ); }
			return $report;
		} catch ( Throwable $error ) {
			$report['status']           = 'failed';
			$report['counts']['failed'] = 1;
			$report['code']             = 'static_site_importer_redirect_materialization_failed';
			$report['error']            = $error->getMessage();
			return $report;
		}
	}

	/** Native rule journals are replayed only against the exact unchanged committed state. */
	public static function rollback( array $report ): array {
		$journal = $report['rollback'] ?? array();
		$current = get_option( self::OWNERSHIP_OPTION, array() );
		if ( ( $journal['ownership_before'] ?? array() ) !== $current && ( $journal['ownership_after'] ?? null ) !== $current ) {
			return array(
				'status' => 'failed',
				'reason' => 'native_redirect_ownership_changed',
			);
		}
		foreach ( array_reverse( $journal['rules'] ?? array() ) as $row ) {
			$items = self::find( array( 'id' => (string) $row['id'] ) );
			if ( is_wp_error( $items ) || 1 !== count( $items ) || self::config( $items[0] ) !== $row['after'] ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_changed_after_materialization',
				);
			}
			$result = null === $row['before'] ? self::api( 'POST', 'bulk/redirect/delete', array( 'items' => array( $row['id'] ) ) ) : self::api( 'POST', 'redirect/' . $row['id'], $row['before'] );
			if ( is_wp_error( $result ) ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_restore_failed',
				); }
			if ( null !== $row['before'] ) {
				$restore_state = self::api( 'POST', 'bulk/redirect/' . ( ! empty( $row['before']['enabled'] ) ? 'enable' : 'disable' ), array( 'items' => array( $row['id'] ) ) );
				if ( is_wp_error( $restore_state ) ) {
					return array(
						'status' => 'failed',
						'reason' => 'native_redirect_status_restore_failed',
					); }
			}
			$restored = self::find( array( 'id' => (string) $row['id'] ) );
			if ( is_wp_error( $restored ) || ( null === $row['before'] ? array() !== $restored : 1 !== count( $restored ) || self::config( $restored[0] ) !== self::config( $row['before'] ) ) ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_restore_unproven',
				);
			}
		}
		if ( ! empty( $journal['created_group'] ) ) {
			$remaining = self::find( array( 'group' => (string) $journal['created_group'] ) );
			if ( is_wp_error( $remaining ) || array() !== $remaining ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_group_contains_unowned_rules',
				);
			}
			$result = self::api( 'POST', 'bulk/group/delete', array( 'items' => array( $journal['created_group'] ) ) );
			if ( is_wp_error( $result ) ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_group_restore_failed',
				); }
			$groups = self::api( 'GET', 'group', array(
				'filterBy' => array( 'name' => 'Imported source routes: ' . $journal['scope'] ),
				'per_page' => 200,
			) );
			if ( is_wp_error( $groups ) || (int) ( $groups['total'] ?? 0 ) > 200 || in_array( (int) $journal['created_group'], array_map( 'intval', array_column( $groups['items'] ?? array(), 'id' ) ), true ) ) {
				return array(
					'status' => 'failed',
					'reason' => 'native_redirect_group_restore_unproven',
				);
			}
		}
		$current = get_option( self::OWNERSHIP_OPTION, array() );
		if ( ( $journal['ownership_before'] ?? array() ) !== $current && ( $journal['ownership_after'] ?? null ) !== $current ) {
			return array(
				'status' => 'failed',
				'reason' => 'native_redirect_ownership_changed',
			);
		}
		if ( ! empty( $journal['ownership_existed'] ) ) {
			update_option( self::OWNERSHIP_OPTION, $journal['ownership_before'] ?? array() );
		} else {
			delete_option( self::OWNERSHIP_OPTION );
		}
		if ( ! empty( $journal['ownership_existed'] ) ? get_option( self::OWNERSHIP_OPTION, null ) !== $journal['ownership_before'] : null !== get_option( self::OWNERSHIP_OPTION, null ) ) {
			return array(
				'status' => 'failed',
				'reason' => 'native_redirect_ownership_restore_failed',
			);
		}
		return array( 'status' => 'rolled_back' );
	}

	/** Export active native rules bound to actual portable destination documents. */
	public static function export( array $artifact, array $args ) {
		$ownership = get_option( self::OWNERSHIP_OPTION, array() );
		$scope     = (string) ( $args['theme_slug'] ?? '' );
		$owned     = is_array( $ownership ) ? ( $ownership[ $scope ] ?? array() ) : array();
		if ( empty( $owned['rules'] ) ) {
			return $artifact; }
		if ( ! self::available() ) {
			return new WP_Error( 'static_site_importer_redirect_export_unavailable', 'Native redirect state cannot be exported without its owning provider.' );
		}
		$inventory = self::inventory();
		if ( is_wp_error( $inventory ) ) {
			return $inventory; }
		$by_id     = array_column( $inventory, null, 'id' );
		$root      = trim( (string) $artifact['root'], '/' );
		$documents = array();
		foreach ( $artifact['files'] as $file ) {
			if ( ! empty( $file['post_id'] ) ) {
				$documents[ (int) $file['post_id'] ] = '/' . substr( (string) $file['path'], strlen( $root ) + 1 );
			}
		}
		$lines = array();
		foreach ( $owned['rules'] as $row ) {
			$item = $by_id[ $row['id'] ] ?? null;
			if ( ! is_array( $item ) || empty( $item['enabled'] ) ) {
				continue; }
			if ( ! empty( $item['regex'] ) || 'url' !== ( $item['match_type'] ?? '' ) || 'url' !== ( $item['action_type'] ?? '' ) || 301 !== (int) ( $item['action_code'] ?? 0 ) || ! is_string( $item['action_data']['url'] ?? null ) || ( $item['match_data'] ?? null ) !== ( $row['config']['match_data'] ?? null ) ) {
				return new WP_Error( 'static_site_importer_redirect_export_unproven', 'An owner-edited native rule no longer fits the portable exact-path contract.' );
			}
			$target    = self::resolved_target( $item['action_data']['url'] );
			$target_id = url_to_postid( $target );
			if ( $target_id <= 0 || get_permalink( $target_id ) !== $target ) {
				return new WP_Error( 'static_site_importer_redirect_export_unproven', 'A native target does not exactly match its portable document permalink.' );
			}
			if ( ! isset( $documents[ $target_id ] ) ) {
				return new WP_Error( 'static_site_importer_redirect_export_target_missing', 'A native redirect target was not included in the exported document inventory.' );
			}
			$from = (string) $item['url'];
			if ( ! str_starts_with( $from, '/' ) || str_starts_with( $from, '//' ) || preg_match( '/[\s?#]/', $from ) ) {
				return new WP_Error( 'static_site_importer_redirect_export_unproven', 'A native source URL is not a portable exact-path alias.' );
			}
			// Native request paths must become home-relative portable aliases.
			$home_path = rtrim( rawurldecode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
			if ( '' !== $home_path ) {
				if ( ! str_starts_with( $from, $home_path . '/' ) ) {
					return new WP_Error( 'static_site_importer_redirect_export_unproven', 'A native source URL is outside the site home path.' );
				}
				$from = substr( $from, strlen( $home_path ) );
			}
			$lines[] = $from . ' ' . $documents[ $target_id ] . ' 301';
		}
		if ( array() === $lines ) {
			return $artifact; }
		sort( $lines, SORT_STRING );
		$content                                        = implode( "\n", $lines ) . "\n";
		$artifact['files'][]                            = array(
			'path'      => $root . '/_redirects',
			'content'   => $content,
			'kind'      => 'metadata',
			'role'      => 'redirects',
			'encoding'  => 'utf8',
			'bytes'     => strlen( $content ),
			'sha256'    => hash( 'sha256', $content ),
			'mime_type' => 'text/plain',
		);
		$artifact['metadata']['runtime_declarations'][] = array(
			'kind'        => 'dependency',
			'capability'  => 'redirects',
			'source_path' => $artifact['entrypoint'],
		);
		$artifact['report']['redirect_count']           = count( $lines );
		$artifact['report']['file_count']               = count( $artifact['files'] );
		return $artifact;
	}
}
