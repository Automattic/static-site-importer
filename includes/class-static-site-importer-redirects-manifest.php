<?php
/**
 * Import-time source-route aliases, including the `_redirects` subset.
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

final class Static_Site_Importer_Redirects_Manifest {
	/**
	 * Extract manifest aliases and collapse served HTML twins before compilation.
	 *
	 * @param array<string,mixed> $artifact Website artifact.
	 * @param object|null         $payload_reader Opaque payload reference reader.
	 * @return array{artifact:array<string,mixed>,aliases:array<int,array{from:string,to:string}>}|WP_Error
	 */
	public static function extract( array $artifact, ?object $payload_reader = null ) {
		$files   = isset( $artifact['files'] ) && is_array( $artifact['files'] ) ? $artifact['files'] : array();
		$kept    = array();
		$aliases = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				$kept[] = $file;
				continue;
			}
			$path = isset( $file['path'] ) && is_scalar( $file['path'] ) ? (string) $file['path'] : '';
			if ( ! Static_Site_Importer_Content_Policy::is_redirects_manifest_path( $path ) ) {
				$kept[] = $file;
				continue;
			}
			// Content_Policy::admit_artifact() decided this manifest's size,
			// readability and content before the artifact reached extraction; a
			// reference is re-read against the digest that decision verified.
			$content = Static_Site_Importer_Content_Policy::file_bytes( $file, $payload_reader );
			if ( $content instanceof WP_Error ) {
				return $content;
			}
			$aliases = array_merge( $aliases, self::parse( (string) $content ) );
		}
		// A served HTML file and its directory default document name the same
		// page. Collapse before compilation assigns a collision suffix; retain
		// the other served address through the existing alias contract.
		$by_path = array();
		foreach ( $kept as $index => $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) ) {
				$by_path[ $file['path'] ] = $index;
			}
		}
		$removed = array();
		$targets = array();
		foreach ( $by_path as $path => $index ) {
			if ( ! preg_match( '#^(.+)/index\.html?$#', $path, $match ) ) {
				continue;
			}
			foreach ( array( '.html', '.htm' ) as $extension ) {
				$flat = $match[1] . $extension;
				if ( ! isset( $by_path[ $flat ] ) ) {
					continue;
				}
				// A default document belongs to its parent route: index.html
				// and index/index.html serve / and /index, not the same page.
				if ( preg_match( '#(?:^|/)index\.html?$#i', $flat ) ) {
					continue;
				}
				// Explicit producer routes are authoritative, not inferred aliases.
				if ( ! empty( $kept[ $index ]['metadata']['route_path'] ) || ! empty( $kept[ $by_path[ $flat ] ]['metadata']['route_path'] ) ) {
					continue;
				}
				$target = $path;
				$source = $flat;
				if ( ( $artifact['entry_path'] ?? '' ) === $flat ) {
					$target = $flat;
					$source = $path;
				}
				$targets[ Static_Site_Importer_Source_Route::public_source_route( $source ) ] = Static_Site_Importer_Source_Route::public_source_route( $target );
				$removed[ $by_path[ $source ] ] = true;
				$aliases[]                      = array(
					'from' => Static_Site_Importer_Source_Route::public_source_route( $source ),
					'to'   => Static_Site_Importer_Source_Route::public_source_route( $target ),
				);
			}
		}
		foreach ( $aliases as &$alias ) {
			$alias['to'] = $targets[ $alias['to'] ] ?? $alias['to'];
		}
		unset( $alias );
		$artifact['files'] = array_values( array_diff_key( $kept, $removed ) );

		return array(
			'artifact' => $artifact,
			'aliases'  => $aliases,
		);
	}

	/**
	 * @return array<int,array{from:string,to:string}>
	 */
	public static function parse( string $content ): array {
		$rules     = array();
		$seen_from = array();
		$lines     = preg_split( '/\R/', $content );
		if ( ! is_array( $lines ) ) {
			return array();
		}
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = trim( substr( $line, 0, $hash ) );
				if ( '' === $line ) {
					continue;
				}
			}
			$parts = preg_split( '/\s+/', $line );
			if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
				continue;
			}
			$from   = $parts[0];
			$to     = $parts[1];
			$status = $parts[2] ?? '301';
			if ( ! in_array( $status, array( '301', '302' ), true ) || ! self::is_same_site_path( $from ) || ! self::is_same_site_path( $to ) ) {
				continue;
			}
			$from_route = Static_Site_Importer_Source_Route::public_source_route( $from );
			$to_route   = Static_Site_Importer_Source_Route::public_source_route( $to );
			if ( '' === $from_route || '' === $to_route || $from_route === $to_route || isset( $seen_from[ $from_route ] ) ) {
				continue;
			}
			$seen_from[ $from_route ] = true;
			$rules[]                  = array(
				'from' => $from_route,
				'to'   => $to_route,
			);
		}

		return $rules;
	}

	/**
	 * @param array<int,array{from:string,to:string}> $rules
	 * @param array<int,string>                       $source_paths
	 * @return array<string,array<int,string>>
	 */
	public static function aliases_for_source_paths( array $rules, array $source_paths ): array {
		$targets = array();
		$primary = array();
		foreach ( $source_paths as $source_path ) {
			if ( '' === $source_path ) {
				continue;
			}
			$public = Static_Site_Importer_Source_Route::public_source_route( $source_path );
			if ( '' === $public ) {
				continue;
			}
			$primary[ $public ] = true;
			$targets[ $public ] = $source_path;
			$without_index      = (string) preg_replace( '#/index\.html?$#i', '', $public );
			if ( $without_index !== $public && '' !== $without_index ) {
				$targets[ $without_index ] = $source_path;
			}
		}
		$aliases = array();
		foreach ( $rules as $rule ) {
			$from = $rule['from'];
			$to   = $rule['to'];
			if ( '' === $from || '' === $to || isset( $primary[ $from ] ) || ! isset( $targets[ $to ] ) ) {
				continue;
			}
			$source_path = $targets[ $to ];
			if ( Static_Site_Importer_Source_Route::public_source_route( $source_path ) === $from ) {
				continue;
			}
			$aliases[ $source_path ][] = $from;
		}

		return $aliases;
	}

	/**
	 * An alias owns its source address. A page whose derived route is the
	 * source of an alias bound to another page (`/café/` beside `/cafe` →
	 * `/menú/`) would be published at that address and occupy the alias, so it
	 * takes the next free numbered route, as two colliding pages do. Its own
	 * served address still reaches it through the redirect planner.
	 *
	 * Run after twin collapse, with every alias the import will materialize.
	 *
	 * @param array<string,mixed>                     $artifact Website artifact.
	 * @param array<int,array{from:string,to:string}> $rules    Source-route aliases.
	 * @return array<string,mixed>
	 */
	public static function reserve_alias_routes( array $artifact, array $rules ): array {
		$page_route = 'Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\PageRoute';
		if ( array() === $rules || ! class_exists( $page_route ) || ! is_array( $artifact['files'] ?? null ) ) {
			return $artifact;
		}
		$files      = $artifact['files'];
		$entry_root = str_replace( '\\', '/', dirname( is_string( $artifact['entrypoint'] ?? null ) ? $artifact['entrypoint'] : '' ) );
		$entry_root = in_array( $entry_root, array( '.', '/' ), true ) ? '' : $entry_root;
		$documents  = array();
		$routes     = array();
		$taken      = array();
		foreach ( $files as $index => $file ) {
			$path = is_array( $file ) && is_string( $file['path'] ?? null ) ? $file['path'] : '';
			if ( ! preg_match( '/\.html?$/i', $path ) ) {
				continue;
			}
			$documents[] = $path;
			$explicit    = $file['metadata']['route_path'] ?? null;
			try {
				$route = is_string( $explicit ) && '' !== $explicit ? $explicit : $page_route::fromSource( $path, $entry_root );
			} catch ( InvalidArgumentException ) {
				continue; // The compiler reports an unrepresentable route itself.
			}
			$taken[ $route ] = $path;
			if ( ! is_string( $explicit ) || '' === $explicit ) {
				$routes[ $index ] = $route;
			}
		}
		// The address an alias answers, in the form a page URI is compared with it.
		$claims = array();
		foreach ( self::aliases_for_source_paths( $rules, $documents ) as $target => $sources ) {
			foreach ( $sources as $source ) {
				$address            = '/' . mb_strtolower( rawurldecode( trim( $source, '/' ) ) );
				$claims[ $address ] = $target;
				$taken[ $address ]  = $target;
			}
		}
		foreach ( $routes as $index => $route ) {
			$path   = $files[ $index ]['path'];
			$served = '/' . mb_strtolower( rawurldecode( (string) preg_replace( '#/?index\.html?$#i', '', Static_Site_Importer_Source_Route::public_source_route( $path ) ) ) );
			if ( ! isset( $claims[ $route ] ) || $claims[ $route ] === $path || $served === $route ) {
				continue;
			}
			$route                                     = $page_route::disambiguated( $route, $taken );
			$taken[ $route ]                           = $path;
			$files[ $index ]['metadata']['route_path'] = $route;
		}
		$artifact['files'] = $files;
		return $artifact;
	}

	private static function is_same_site_path( string $path ): bool {
		return str_starts_with( $path, '/' ) && ! str_starts_with( $path, '//' ) && ! str_contains( $path, '://' ) && ! str_contains( $path, '*' ) && ! str_contains( $path, '?' ) && ! str_contains( $path, ':' );
	}
}
