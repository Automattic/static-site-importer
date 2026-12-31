<?php
/**
 * Producer content index (`content-index.json`): declared slugs, dates, terms and redirects.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Content_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-content-policy.php';
}
if ( ! class_exists( 'Static_Site_Importer_Source_Route' ) ) {
	require_once __DIR__ . '/class-static-site-importer-source-route.php';
}
if ( ! class_exists( 'Static_Site_Importer_Redirects_Manifest' ) ) {
	require_once __DIR__ . '/class-static-site-importer-redirects-manifest.php';
}

/**
 * Reads a capture producer's content index and declares its facts on the
 * artifact files it names, so the compiler decides post type, slug, dates and
 * terms from the source's own statement instead of HTML clues.
 */
final class Static_Site_Importer_Content_Index {
	/**
	 * Content index contract: `<producer>/content-index/v1`. The producer
	 * namespace is not interpreted, so any capture producer can declare one.
	 */
	public const SCHEMA_PATTERN = '~^[a-z0-9][a-z0-9._-]*/content-index/v1$~';

	/** The index's site path, relative to the website root. */
	public const PATH = 'content-index.json';

	/** Producer bound on terms per post, matching the compiler's declared-content bound. */
	private const MAX_TERMS = 256;

	/**
	 * Remove the content index from the artifact and stamp its declarations on the files it names.
	 *
	 * A root `content-index.json` that does not declare a {@see SCHEMA_PATTERN} schema is an
	 * ordinary site asset and stays in the artifact.
	 *
	 * @param array<string,mixed> $artifact       Website artifact.
	 * @param object|null         $payload_reader Opaque payload reference reader.
	 * @return array{artifact:array<string,mixed>,aliases:array<int,array{from:string,to:string}>,findings:array<int,array<string,mixed>>,product_categories:array<int,array{path:array<int,string>,source_route:string}>,store_pages:array<int,array{role:string,route:string,product_parameter?:string}>,store_address:array<string,string>,product_brands:array<int,array{name:string,source_route:string}>,product_tags:array<int,array{name:string,source_route:string}>}|WP_Error
	 */
	public static function extract( array $artifact, ?object $payload_reader = null ) {
		$files = isset( $artifact['files'] ) && is_array( $artifact['files'] ) ? $artifact['files'] : array();
		$index = null;
		$kept  = array();
		foreach ( $files as $file ) {
			if ( null !== $index || ! is_array( $file ) || ! is_scalar( $file['path'] ?? null ) || self::PATH !== Static_Site_Importer_Source_Route::public_source_route( (string) $file['path'] ) ) {
				$kept[] = $file;
				continue;
			}
			$content = Static_Site_Importer_Content_Policy::file_bytes( $file, $payload_reader );
			if ( $content instanceof WP_Error ) {
				return $content;
			}
			$decoded = is_string( $content ) ? json_decode( $content, true ) : null;
			if ( ! is_array( $decoded ) || ! is_string( $decoded['schema'] ?? null ) || 1 !== preg_match( self::SCHEMA_PATTERN, $decoded['schema'] ) ) {
				$kept[] = $file;
				continue;
			}
			foreach ( array( 'posts', 'terms', 'redirects' ) as $key ) {
				if ( array_key_exists( $key, $decoded ) && ! is_array( $decoded[ $key ] ) ) {
					// ssi-error-class: integrity
					return new WP_Error( 'static_site_importer_content_index_invalid', sprintf( 'The content index %s must be a list.', $key ), array( 'path' => (string) $file['path'] ) );
				}
			}
			$index = $decoded;
		}
		if ( null === $index ) {
			return array(
				'artifact'           => $artifact,
				'aliases'            => array(),
				'findings'           => array(),
				'product_categories' => array(),
				'store_pages'        => array(),
				'store_address'      => array(),
				'product_brands'     => array(),
				'product_tags'       => array(),
			);
		}

		$by_route = array();
		foreach ( $kept as $position => $file ) {
			if ( is_array( $file ) && is_scalar( $file['path'] ?? null ) ) {
				$by_route[ Static_Site_Importer_Source_Route::public_source_route( (string) $file['path'] ) ] = $position;
			}
		}
		$rules    = array();
		$claimed  = array();
		$findings = array();
		// A product's document belongs to the store provider, and a store's
		// `author` is its vendor, not a byline: declaring it would project an
		// author whose memberships the provider claims as products.
		$product_files = array();
		foreach ( is_array( $index['products'] ?? null ) ? $index['products'] : array() as $product ) {
			$product_position = is_array( $product ) ? self::file_position( $product['source_path'] ?? null, $by_route ) : null;
			if ( null !== $product_position ) {
				$product_files[ $product_position ] = true;
			}
		}
		foreach ( $index['posts'] ?? array() as $post ) {
			$position = is_array( $post ) ? self::file_position( $post['path'] ?? null, $by_route ) : null;
			if ( null === $position || ! in_array( $post['kind'] ?? null, array( 'post', 'page' ), true ) ) {
				continue;
			}
			$source = self::url_path( $post['permalink'] ?? null );
			$route  = self::canonical_route( $source );
			if ( ! self::claim_route( $route, (string) $kept[ $position ]['path'], $claimed, $findings ) ) {
				continue;
			}
			$declared = array();
			foreach ( array( 'slug', 'published', 'updated', 'author' ) as $key ) {
				if ( 'author' === $key && isset( $product_files[ $position ] ) ) {
					continue;
				}
				if ( is_string( $post[ $key ] ?? null ) && '' !== trim( $post[ $key ] ) ) {
					$declared[ $key ] = trim( $post[ $key ] );
				}
			}
			if ( is_string( $post['title'] ?? null ) ) {
				$declared['title'] = trim( $post['title'] );
			}
			foreach ( array( 'terms', 'categories' ) as $key ) {
				$terms = array_values( array_filter( is_array( $post[ $key ] ?? null ) ? $post[ $key ] : array(), static fn( mixed $term ): bool => is_string( $term ) && '' !== trim( $term ) ) );
				if ( array() !== $terms ) {
					$declared[ $key ] = array_slice( $terms, 0, self::MAX_TERMS );
				}
			}
			$metadata = array( 'post_type' => $post['kind'] );
			if ( '' !== $route ) {
				$metadata['route_path'] = $route;
				if ( self::differs( $source, $route, (string) $post['path'] ) ) {
					$rules[] = $source . ' /' . Static_Site_Importer_Source_Route::public_source_route( (string) $post['path'] );
				}
			}
			if ( array() !== $declared ) {
				$metadata['declared_content'] = $declared;
			}
			$kept[ $position ]['metadata'] = array_merge( is_array( $kept[ $position ]['metadata'] ?? null ) ? $kept[ $position ]['metadata'] : array(), $metadata );
		}
		$validation = null;
		if ( array_key_exists( 'products', $index ) ) {
			require_once __DIR__ . '/class-static-site-importer-product-manifest-validator.php';
			$validation = Static_Site_Importer_Product_Manifest_Validator::validate(
				array(
					'schema_version' => 1,
					'products'       => $index['products'],
				)
			);
		}
		$catalog         = self::catalog_vocabulary( null === $validation ? array() : $validation['products'] );
		$post_terms      = array();
		$term_archives   = array();
		$archive_targets = array();
		$removed         = array();
		$category_routes = array();
		$tag_routes      = array();
		$shop_routes     = array();
		$listing_files   = array();
		foreach ( $index['posts'] ?? array() as $post ) {
			foreach ( array( 'terms', 'categories' ) as $field ) {
				foreach ( is_array( $post ) && is_array( $post[ $field ] ?? null ) ? $post[ $field ] : array() as $label ) {
					if ( is_string( $label ) ) {
						$post_terms[ strtolower( trim( $label ) ) ] = true;
					}
				}
			}
		}
		foreach ( $index['terms'] ?? array() as $term ) {
			$position = is_array( $term ) && 'term-archive' === ( $term['kind'] ?? null ) && is_string( $term['name'] ?? null ) && '' !== trim( $term['name'] ) ? self::file_position( $term['path'] ?? null, $by_route ) : null;
			if ( null === $position ) {
				continue;
			}
			$source = self::url_path( $term['sourceUrl'] ?? null );
			$route  = self::canonical_route( $source );
			$name   = trim( $term['name'] );
			$key    = strtolower( $name );
			// A store's listing (a collection or a filter of the catalog) is
			// not an editorial label: no post declares it. A generated one,
			// whose capture is only a placeholder, binds to the store listing
			// the catalog seeds, else to the shop; a captured one binds when
			// the catalog seeds its name. Its placeholder or capture never
			// becomes a page or a post term an alias could reach.
			$listing = null === $catalog || '' === $source || isset( $post_terms[ $key ] ) ? null : self::store_listing( $name, $route, $catalog );
			if ( null !== $listing && ( true === ( $term['generated'] ?? null ) || '' !== $listing['taxonomy'] ) ) {
				if ( 'product_tag' === $listing['taxonomy'] ) {
					$tag_routes[] = array(
						'name'         => $listing['path'][0],
						'source_route' => $source,
					);
				} elseif ( 'product_cat' === $listing['taxonomy'] ) {
					$category_routes[] = array(
						'path'         => $listing['path'],
						'source_route' => $source,
					);
				} else {
					$shop_routes[] = array(
						'role'  => 'shop',
						'route' => $source,
					);
				}
				$listing_files[ self::url_path( $term['path'] ) ] = true;
				$removed[]                                        = $kept[ $position ];
				unset( $kept[ $position ] );
				continue;
			}
			// A category and a tag of one name are two terms.
			$category = 'category' === ( $term['taxonomy'] ?? null );
			$key      = ( $category ? 'category:' : 'tag:' ) . $key;
			$owner    = $term_archives[ $key ] ?? null;
			if ( null !== $owner && $name !== $owner['name'] && $position !== $owner['position'] ) {
				// Case-variant names identify the same term. Keep one archive
				// capture, and bind every spelling and file alias to that capture.
				$target = '/' . Static_Site_Importer_Source_Route::public_source_route( $owner['path'] );
				$archive_targets[ self::url_path( $term['path'] ) ] = $target;
				$rules[] = '/' . Static_Site_Importer_Source_Route::public_source_route( (string) $term['path'] ) . ' ' . $target;
				if ( '' !== $source ) {
					$rules[] = $source . ' ' . $target;
				}
				$removed[] = $kept[ $position ];
				unset( $kept[ $position ] );
				continue;
			}
			if ( ! self::claim_route( $route, (string) $kept[ $position ]['path'], $claimed, $findings ) ) {
				continue;
			}
			$term_archives[ $key ] = array(
				'name'     => $name,
				'position' => $position,
				'path'     => (string) $kept[ $position ]['path'],
			);
			// The exporter marks an archive it generated for a term the source never rendered.
			$archive  = array( 'name' => $name ) + ( $category ? array( 'taxonomy' => 'category' ) : array() ) + ( true === ( $term['generated'] ?? null ) ? array( 'generated' => true ) : array() );
			$metadata = array( 'declared_content' => array( 'term_archive' => $archive ) );
			if ( '' !== $route ) {
				$metadata['route_path'] = $route;
				if ( self::differs( $source, $route, (string) $term['path'] ) ) {
					$rules[] = $source . ' /' . Static_Site_Importer_Source_Route::public_source_route( (string) $term['path'] );
				}
			}
			$kept[ $position ]['metadata'] = array_merge( is_array( $kept[ $position ]['metadata'] ?? null ) ? $kept[ $position ]['metadata'] : array(), $metadata );
		}
		foreach ( $index['redirects'] ?? array() as $redirect ) {
			$from = is_array( $redirect ) ? self::url_path( $redirect['from'] ?? null ) : '';
			$to   = is_array( $redirect ) ? self::url_path( $redirect['to'] ?? null ) : '';
			$to   = $archive_targets[ $to ] ?? $to;
			if ( '' !== $from && '' !== $to && ! isset( $listing_files[ $to ] ) ) {
				$rules[] = $from . ' ' . $to;
			}
		}
		$kept = self::without_orphaned_parts( $kept, $removed, $payload_reader );
		if ( $kept instanceof WP_Error ) {
			return $kept;
		}
		$artifact['files'] = array_values( $kept );
		if ( null !== $validation ) {
			foreach ( $validation['errors'] as $error ) {
				$findings[] = array(
					'code'        => 'content_index_product_skipped',
					'type'        => 'static-site-importer',
					'severity'    => 'warning',
					'stage'       => 'content_index',
					'source_path' => self::PATH,
					'path'        => $error['path'],
					'reason_code' => 'invalid_product',
					'message'     => $error['message'],
				);
			}
			if ( array() !== $validation['products'] ) {
				$artifact['metadata']['runtime_declarations'][] = array(
					'kind'        => 'entity_collection',
					'type'        => 'products',
					'source_path' => self::PATH,
					'payload'     => array(
						'schema'   => 'generic/products/v1',
						'entities' => $validation['products'],
					),
				);
			}
		}

		return array(
			'artifact'           => $artifact,
			// Same-site, de-duplicated and self-redirect-free, like `_redirects`.
			'aliases'            => Static_Site_Importer_Redirects_Manifest::parse( implode( "\n", $rules ) ),
			'findings'           => $findings,
			'product_categories' => self::declared_listings( self::product_categories( $index['product_categories'] ?? null ), $category_routes, 'source_route' ),
			'store_pages'        => self::declared_listings( self::store_pages( $index['store_pages'] ?? null ), $shop_routes, 'route' ),
			'store_address'      => self::store_address( $index['store_address'] ?? null ),
			'product_brands'     => self::product_brands( $index['product_brands'] ?? null ),
			'product_tags'       => self::declared_listings( self::product_tags( $index['product_tags'] ?? null ), $tag_routes, 'source_route' ),
		);
	}

	/**
	 * The product categories and tags a declared catalog seeds, by
	 * case-folded name, and its categories by the slug of their name.
	 *
	 * @param array<int,array<string,mixed>> $products Validated catalog rows.
	 * @return array{categories:array<string,array<int,string>>,category_slugs:array<string,array<int,string>>,tags:array<string,string>}|null Null without a catalog.
	 */
	private static function catalog_vocabulary( array $products ): ?array {
		if ( array() === $products ) {
			return null;
		}
		$vocabulary = array(
			'categories'     => array(),
			'category_slugs' => array(),
			'tags'           => array(),
		);
		foreach ( $products as $product ) {
			// Each category with the trail seeding nests it under (root first).
			$trails = array();
			foreach ( is_array( $product['category_paths'] ?? null ) ? $product['category_paths'] : array() as $path ) {
				$trail = array();
				foreach ( is_array( $path ) ? $path : array() as $category ) {
					$trail[]  = trim( (string) $category );
					$trails[] = $trail;
				}
			}
			foreach ( is_array( $product['categories'] ?? null ) ? $product['categories'] : array() as $category ) {
				$trails[] = array( trim( (string) $category ) );
			}
			foreach ( $trails as $trail ) {
				$category = (string) end( $trail );
				$slug     = self::slug_segment( $category );
				if ( '' !== $category ) {
					$vocabulary['categories'][ strtolower( $category ) ] ??= $trail;
				}
				if ( '' !== $slug ) {
					$vocabulary['category_slugs'][ $slug ] ??= $trail;
				}
			}
			foreach ( is_array( $product['tags'] ?? null ) ? $product['tags'] : array() as $tag ) {
				$tag = is_string( $tag ) ? trim( $tag ) : '';
				if ( '' !== $tag ) {
					$vocabulary['tags'][ strtolower( $tag ) ] ??= $tag;
				}
			}
		}
		return $vocabulary;
	}

	/**
	 * The store listing a generated term archive of a commerce source names:
	 * the product tag or category the catalog seeds under its name, else the
	 * category whose slug is the listing route's last segment (a collection
	 * handle), else the shop, which lists the whole catalog.
	 *
	 * @param array{categories:array<string,array<int,string>>,category_slugs:array<string,array<int,string>>,tags:array<string,string>} $catalog Catalog vocabulary.
	 * @return array{taxonomy:string,path:array<int,string>} `product_tag` or `product_cat` and the seeded name (a category's
	 *                                                      nesting trail, root first); an empty taxonomy names the shop.
	 */
	private static function store_listing( string $name, string $route, array $catalog ): array {
		$key    = strtolower( $name );
		$handle = '' === $route ? '' : basename( $route );
		if ( isset( $catalog['tags'][ $key ] ) ) {
			return array(
				'taxonomy' => 'product_tag',
				'path'     => array( $catalog['tags'][ $key ] ),
			);
		}
		$trail = $catalog['categories'][ $key ] ?? ( '' === $handle ? null : ( $catalog['category_slugs'][ $handle ] ?? null ) );
		return array(
			'taxonomy' => null === $trail ? '' : 'product_cat',
			'path'     => $trail ?? array(),
		);
	}

	/**
	 * Producer-declared listings first; store listings read from generated
	 * term archives add the routes no declaration already names.
	 *
	 * @template T of array<string,mixed>
	 * @param array<int,T> $declared Producer declarations.
	 * @param array<int,T> $listings Store listings from term archives.
	 * @param string       $key      Route field.
	 * @return array<int,T>
	 */
	private static function declared_listings( array $declared, array $listings, string $key ): array {
		$claimed = array();
		foreach ( $declared as $entry ) {
			if ( 'add_to_cart' !== ( $entry['role'] ?? '' ) ) {
				$claimed[ $entry[ $key ] ] = true;
			}
		}
		foreach ( $listings as $entry ) {
			if ( ! isset( $claimed[ $entry[ $key ] ] ) ) {
				$claimed[ $entry[ $key ] ] = true;
				$declared[]                = $entry;
			}
		}
		return $declared;
	}

	/**
	 * Catalog tags the producer lists with their source routes, so links to
	 * tag listings without captured pages reach the seeded product tag.
	 *
	 * @param mixed $tags `product_tags` from the content index.
	 * @return array<int,array{name:string,source_route:string}>
	 */
	private static function product_tags( mixed $tags ): array {
		return self::product_brands( $tags );
	}

	/**
	 * The store's postal address the producer read from the source, in
	 * schema.org's property names. It names one country by its ISO 3166-1
	 * alpha-2 code, and carries each other part only when declared.
	 *
	 * @param mixed $address `store_address` from the content index.
	 * @return array<string,string>
	 */
	private static function store_address( mixed $address ): array {
		$country = is_array( $address ) && is_string( $address['country'] ?? null ) ? $address['country'] : '';
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return array();
		}
		$valid = array();
		foreach ( array( 'street_address', 'locality', 'region', 'postal_code' ) as $part ) {
			$value = is_string( $address[ $part ] ?? null ) ? trim( $address[ $part ] ) : '';
			if ( '' !== $value ) {
				$valid[ $part ] = $value;
			}
		}
		return $valid + array( 'country' => $country );
	}

	/**
	 * Catalog brands the producer lists with their source routes, so links to
	 * brand listings without captured pages reach the seeded brand.
	 *
	 * @param mixed $brands `product_brands` from the content index.
	 * @return array<int,array{name:string,source_route:string}>
	 */
	private static function product_brands( mixed $brands ): array {
		$valid = array();
		foreach ( is_array( $brands ) ? $brands : array() as $brand ) {
			$name  = is_array( $brand ) && is_string( $brand['name'] ?? null ) ? trim( $brand['name'] ) : '';
			$route = is_array( $brand ) && is_string( $brand['source_route'] ?? null ) ? $brand['source_route'] : '';
			if ( '' !== $name && str_starts_with( $route, '/' ) ) {
				$valid[] = array(
					'name'         => $name,
					'source_route' => $route,
				);
			}
		}
		return $valid;
	}

	/**
	 * Store pages (cart, account) the producer names at their platform routes,
	 * so links to them reach the destination store's own pages.
	 *
	 * @param mixed $pages `store_pages` from the content index.
	 * An `add_to_cart` route also names the query parameter that identifies the
	 * product by its catalog `source_id`.
	 *
	 * @return array<int,array{role:string,route:string,product_parameter?:string}>
	 */
	private static function store_pages( mixed $pages ): array {
		$valid = array();
		foreach ( is_array( $pages ) ? $pages : array() as $page ) {
			$role      = is_array( $page ) && is_string( $page['role'] ?? null ) ? $page['role'] : '';
			$route     = is_array( $page ) && is_string( $page['route'] ?? null ) ? $page['route'] : '';
			$parameter = is_array( $page ) && is_string( $page['product_parameter'] ?? null ) ? $page['product_parameter'] : '';
			if ( ! str_starts_with( $route, '/' ) ) {
				continue;
			}
			if ( in_array( $role, array( 'cart', 'account', 'shop' ), true ) ) {
				$valid[] = array(
					'role'  => $role,
					'route' => $route,
				);
			} elseif ( 'add_to_cart' === $role && preg_match( '/^[A-Za-z0-9_-]+$/', $parameter ) ) {
				$valid[] = array(
					'role'              => $role,
					'route'             => $route,
					'product_parameter' => $parameter,
				);
			}
		}
		return $valid;
	}

	/**
	 * Catalog categories the producer lists with their source routes, so links
	 * to category routes without captured pages still reach the seeded term.
	 *
	 * @param mixed $categories `product_categories` from the content index.
	 * @return array<int,array{path:array<int,string>,source_route:string}>
	 */
	private static function product_categories( mixed $categories ): array {
		$valid = array();
		foreach ( is_array( $categories ) ? $categories : array() as $category ) {
			$path  = is_array( $category ) && is_array( $category['path'] ?? null ) && array_is_list( $category['path'] ) ? array_map( static fn( mixed $name ): string => is_string( $name ) ? trim( $name ) : '', $category['path'] ) : array();
			$route = is_array( $category ) && is_string( $category['source_route'] ?? null ) ? $category['source_route'] : '';
			if ( array() !== $path && ! in_array( '', $path, true ) && str_starts_with( $route, '/' ) ) {
				$valid[] = array(
					'path'         => $path,
					'source_route' => $route,
				);
			}
		}
		return $valid;
	}

	/**
	 * Drop the `/parts/` includes that only collapsed archive captures used.
	 *
	 * An orphaned part has no page to bind to, so the compiler would emit it
	 * as a standalone template part nobody renders.
	 *
	 * @param array<int,mixed>               $kept           Retained artifact files.
	 * @param array<int,array<string,mixed>> $removed        Collapsed archive files.
	 * @param object|null                    $payload_reader Opaque payload reference reader.
	 * @return array<int,mixed>|WP_Error
	 */
	private static function without_orphaned_parts( array $kept, array $removed, ?object $payload_reader ) {
		$parts = array();
		foreach ( $kept as $position => $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) && preg_match( '~(?:^|/)(parts/[a-zA-Z0-9_-]+\.html)$~D', $file['path'], $match ) ) {
				$parts[ '/' . $match[1] ] = $position;
			}
		}
		$includes = static function ( array $file ) use ( $payload_reader, $parts ) {
			$content = Static_Site_Importer_Content_Policy::file_bytes( $file, $payload_reader );
			if ( $content instanceof WP_Error ) {
				return $content;
			}
			preg_match_all( '~<!--#include virtual="(/parts/[a-zA-Z0-9_-]+\.html)" -->~', (string) $content, $matches );
			return array_intersect_key( $parts, array_flip( $matches[1] ) );
		};
		// Parts reached from collapsed captures, including nested parts.
		$orphans = array();
		$queue   = $removed;
		while ( array() !== $queue ) {
			$reached = $includes( array_shift( $queue ) );
			if ( $reached instanceof WP_Error ) {
				return $reached;
			}
			foreach ( $reached as $virtual => $position ) {
				if ( ! isset( $orphans[ $virtual ] ) ) {
					$orphans[ $virtual ] = $position;
					$queue[]             = $kept[ $position ];
				}
			}
		}
		if ( array() === $orphans ) {
			return $kept;
		}
		// Any retained HTML document outside the orphan set keeps what it includes alive.
		$queue = array();
		foreach ( $kept as $position => $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) && preg_match( '/\.html?$/i', $file['path'] ) && ! in_array( $position, $orphans, true ) ) {
				$queue[] = $file;
			}
		}
		while ( array() !== $queue && array() !== $orphans ) {
			$reached = $includes( array_shift( $queue ) );
			if ( $reached instanceof WP_Error ) {
				return $reached;
			}
			foreach ( array_intersect_key( $orphans, $reached ) as $virtual => $position ) {
				unset( $orphans[ $virtual ] );
				$queue[] = $kept[ $position ];
			}
		}
		return array_diff_key( $kept, array_flip( $orphans ) );
	}

	/**
	 * Append index aliases whose source route no other rule already claims.
	 *
	 * @param array<int,mixed>                        $aliases Existing alias rules, kept as given.
	 * @param array<int,array{from:string,to:string}> $index   Content index alias rules.
	 * @return array<int,mixed>
	 */
	public static function append_aliases( array $aliases, array $index ): array {
		$claimed = array();
		foreach ( $aliases as $alias ) {
			if ( is_array( $alias ) && is_string( $alias['from'] ?? null ) ) {
				$claimed[ $alias['from'] ] = true;
			}
		}
		foreach ( $index as $alias ) {
			if ( ! isset( $claimed[ $alias['from'] ] ) ) {
				$claimed[ $alias['from'] ] = true;
				$aliases[]                 = $alias;
			}
		}
		return $aliases;
	}

	/**
	 * Posts precede terms; the first declaration of a canonical route wins.
	 * A skipped entry must not stamp content metadata or add an alias either.
	 *
	 * @param string                          $route    Canonical route, or '' when absent.
	 * @param string                          $path     Artifact file path.
	 * @param array<string,string>            $claimed  Route owners.
	 * @param array<int,array<string,mixed>>   $findings Intake warnings.
	 */
	private static function claim_route( string $route, string $path, array &$claimed, array &$findings ): bool {
		if ( '' === $route ) {
			return true;
		}
		if ( isset( $claimed[ $route ] ) ) {
			$findings[] = array(
				'code'        => 'content_index_route_skipped',
				'type'        => 'static-site-importer',
				'severity'    => 'warning',
				'stage'       => 'content_index',
				'source_path' => $path,
				'path'        => $path,
				'reason_code' => 'duplicate_canonical_route',
				'message'     => sprintf( 'Skipped content-index declaration for %1$s: route %2$s is already claimed by %3$s; the file keeps its file-derived route.', $path, $route, $claimed[ $route ] ),
			);
			return false;
		}
		$claimed[ $route ] = $path;
		return true;
	}

	/** @param array<string,int> $by_route */
	private static function file_position( mixed $path, array $by_route ): ?int {
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}
		$route = Static_Site_Importer_Source_Route::public_source_route( $path );
		return '' !== $route && isset( $by_route[ $route ] ) ? $by_route[ $route ] : null;
	}

	/** The path of an absolute URL or a site path, or '' when it has none. */
	private static function url_path( mixed $url ): string {
		if ( ! is_string( $url ) || '' === trim( $url ) || preg_match( '/\s/', trim( $url ) ) ) {
			return '';
		}
		$path = wp_parse_url( trim( $url ), PHP_URL_PATH );
		return is_string( $path ) && str_starts_with( $path, '/' ) && ! str_starts_with( $path, '//' ) ? $path : '';
	}

	/**
	 * A source URL path as a canonical plan route: lowercase `[a-z0-9-]`
	 * segments without a document extension, as WordPress slugs are spelled.
	 * Return no explicit route if a non-empty segment is lost; let the compiler derive it.
	 */
	private static function canonical_route( string $path ): string {
		$path     = (string) preg_replace( '/\.html?$/i', '', $path );
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}
			$segment = self::slug_segment( rawurldecode( $segment ) );
			if ( '' === $segment ) {
				return '';
			}
			$segments[] = $segment;
		}
		return array() === $segments ? '' : '/' . implode( '/', $segments );
	}

	/** One route segment or name spelled as a WordPress slug: lowercase `[a-z0-9-]`. */
	private static function slug_segment( string $segment ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$segment = remove_accents( $segment );
		}
		return trim( substr( trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $segment ) ), '-' ), 0, 200 ), '-' );
	}

	/**
	 * Whether the source address is served by neither the canonical route
	 * nor the artifact file (`/search/label/Road%20Trips`), so it stays an alias.
	 */
	private static function differs( string $source, string $route, string $file ): bool {
		$public = Static_Site_Importer_Source_Route::public_source_route( $source );
		return ltrim( $route, '/' ) !== $public && Static_Site_Importer_Source_Route::public_source_route( $file ) !== $public;
	}
}
