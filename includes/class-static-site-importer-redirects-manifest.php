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
	 * @return array{artifact:array<string,mixed>,aliases:array<int,array{from:string,to:string,document?:string}>}|WP_Error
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
			if ( 'capture-receipt.json' === $path ) {
				$content = Static_Site_Importer_Content_Policy::file_bytes( $file, $payload_reader, true );
				if ( $content instanceof WP_Error ) {
					return $content;
				}
				$aliases = array_merge( $aliases, self::document_aliases( json_decode( (string) $content, true ) ) );
			}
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
		// Served HTML documents whose public routes are one WordPress route
		// (`x.html` beside `x/index.html`, or `video/index.html` beside
		// `Video/index.htm`) name the same page. Collapse before compilation
		// assigns a collision suffix; retain the other served address through
		// the existing alias contract.
		$groups = array();
		foreach ( $kept as $index => $file ) {
			$path = is_array( $file ) && is_string( $file['path'] ?? null ) ? $file['path'] : '';
			// Explicit producer routes are authoritative, not inferred aliases.
			if ( ! preg_match( '/\.html?$/i', $path ) || ! empty( $file['metadata']['route_path'] ) ) {
				continue;
			}
			$groups[ self::served_route_key( $path ) ][] = $index;
		}
		$removed = array();
		$targets = array();
		$entry   = $artifact['entry_path'] ?? '';
		foreach ( $groups as $indexes ) {
			if ( count( $indexes ) < 2 ) {
				continue;
			}
			usort(
				$indexes,
				static function ( int $a, int $b ) use ( $kept, $entry ): int {
					$rank_a   = self::canonical_rank( $kept[ $a ]['path'], $entry );
					$rank_b   = self::canonical_rank( $kept[ $b ]['path'], $entry );
					$rank_a[] = $a;
					$rank_b[] = $b;
					return $rank_a <=> $rank_b;
				}
			);
			$target = Static_Site_Importer_Source_Route::public_source_route( $kept[ array_shift( $indexes ) ]['path'] );
			foreach ( $indexes as $index ) {
				$source             = Static_Site_Importer_Source_Route::public_source_route( $kept[ $index ]['path'] );
				$targets[ $source ] = $target;
				$removed[ $index ]  = true;
				$aliases[]          = array(
					'from' => $source,
					'to'   => $target,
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
	 * A directory and its document URL can both have been served. Require the
	 * receipt to identify both addresses and the exact retained file.
	 *
	 * @return array<int,array{from:string,to:string,document:string}>
	 */
	private static function document_aliases( mixed $receipt ): array {
		if ( ! is_array( $receipt ) || 'blocks-engine-capture/capture-receipt/v1' !== ( $receipt['schema'] ?? null ) ) {
			return array();
		}
		$url = $receipt['source']['url'] ?? null;
		if ( ! is_array( $receipt['duplicateRoutes'] ?? null ) || ! is_array( $receipt['routes'] ?? null ) || ! is_string( $url ) || ! preg_match( '~^https?://[^/?#@]+/~', $url, $origin ) ) {
			return array();
		}
		$routes = array();
		foreach ( $receipt['routes'] as $route ) {
			if ( is_string( $route['path'] ?? null ) && is_string( $route['url'] ?? null ) ) {
				$routes[ $route['path'] ] = $route['url'];
			}
		}
		$aliases = array();
		foreach ( $receipt['duplicateRoutes'] as $duplicate ) {
			$path = $duplicate['path'] ?? null;
			if ( ! is_string( $path ) || ! isset( $routes[ $path ] ) || $routes[ $path ] !== ( $duplicate['canonicalUrl'] ?? null ) ) {
				continue;
			}
			$public  = Static_Site_Importer_Source_Route::public_source_route( $path );
			$address = $origin[0] . $public;
			if ( '' === $public || ! self::is_same_site_path( '/' . $public ) || str_contains( $public, '#' ) ) {
				continue;
			}
			if ( ( $duplicate['url'] ?? null ) !== $address || $routes[ $path ] . basename( $public ) !== $address ) {
				continue;
			}
			$aliases[ $path ] = array(
				'from'     => $public,
				'to'       => $public,
				'document' => $path,
			);
		}
		return array_values( $aliases );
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
	 * @param array<int,array{from:string,to:string,document?:string}> $rules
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
			if ( isset( $rule['document'] ) && ( $targets[ $from ] ?? null ) === $rule['document'] ) {
				$aliases[ $rule['document'] ][] = $from;
				continue;
			}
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
	 * @param array<int,array{from:string,to:string,document?:string}> $rules    Source-route aliases.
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

	/**
	 * The WordPress route a served HTML document answers, after case folding
	 * and default-document (`index.html` / `index.htm`) normalization.
	 */
	private static function served_route_key( string $path ): string {
		$route = Static_Site_Importer_Source_Route::public_source_route( $path );
		$route = (string) preg_replace( '#(^|/)index\.html?$#i', '', $route );
		$route = (string) preg_replace( '#\.html?$#i', '', $route );
		return mb_strtolower( trim( rawurldecode( $route ), '/' ) );
	}

	/**
	 * Which twin keeps the page: the entry document, then a directory default
	 * document, then an already lower-case route, then `.html` over `.htm`.
	 *
	 * @return array<int,int>
	 */
	private static function canonical_rank( string $path, string $entry ): array {
		$route = Static_Site_Importer_Source_Route::public_source_route( $path );
		return array(
			$entry === $path ? 0 : 1,
			preg_match( '#(^|/)index\.html?$#i', $route ) ? 0 : 1,
			mb_strtolower( $route ) === $route ? 0 : 1,
			preg_match( '/\.html$/i', $route ) ? 0 : 1,
		);
	}

	private static function is_same_site_path( string $path ): bool {
		return str_starts_with( $path, '/' ) && ! str_starts_with( $path, '//' ) && ! str_contains( $path, '://' ) && ! str_contains( $path, '*' ) && ! str_contains( $path, '?' ) && ! str_contains( $path, ':' );
	}
}
