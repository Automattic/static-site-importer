<?php
/**
 * Site-identity primitive.
 *
 * Single source of truth for deriving a site's { name, slug, title } from an
 * import source. Every consumer (REST adapter, theme generator,
 * companion plugin, page materializer) resolves identity through this class so
 * the human-facing name, the theme/plugin slug, and the extracted document
 * title stay consistent instead of drifting toward a generic constant.
 *
 * Deterministic priority:
 * - name/title: explicit theme name -> explicit site_title -> source document <title>
 *   (extracted + suffix-stripped) -> source URL host -> generic constant.
 * - slug: explicit slug arg -> normalized name -> host -> generic constant.
 * - block namespace: ssi-<slug>, filtered, sanitized, and never `core`.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

if ( ! class_exists( 'Static_Site_Importer_Embedded_Document' ) ) {
	require_once __DIR__ . '/class-static-site-importer-embedded-document.php';
}

/**
 * Resolves a canonical { name, slug, title } identity from an import source.
 */
class Static_Site_Importer_Site_Identity {

	/**
	 * Last-resort slug when no usable name, document title, or host is available.
	 */
	public const DEFAULT_SLUG = 'generated-wordpress-website';

	/**
	 * Last-resort human-readable name (untranslated) when nothing else is usable.
	 */
	public const DEFAULT_NAME = 'Generated WordPress Website';

	/** Separators shared by site-name and tagline derivation, with whitespace on both sides. */
	private const TITLE_SEPARATORS = array( '-', '–', '—', '|', '·', '•', ':' );

	/** Class names a source uses to state its own tagline in markup (static generators, WordPress themes). */
	private const TAGLINE_CLASSES = array( 'tagline', 'site-tagline', 'site-description', 'site-slogan', 'slogan' );

	/**
	 * Resolve a canonical site identity from an import context.
	 *
	 * Recognized context keys (all optional):
	 * - name: explicit theme name override.
	 * - site_title / title: site identity used when no theme name is supplied.
	 * - slug: explicit slug override.
	 * - document_title: a pre-extracted raw document title (suffix-stripped here).
	 * - html: raw HTML to extract a <title> from.
	 * - artifact: a website artifact bundle whose entrypoint <title> is used.
	 * - plan: a canonical site plan whose entrypoint document title is used.
	 * - payload_reader: a transient reader for a reference-backed entry document.
	 * - url / source_url: the source URL, used for the host fallback.
	 *
	 * @param array<string,mixed> $context             Identity resolution context.
	 * @param bool                $allocate_theme_slug Resolve derived collisions for a generated theme.
	 * @return array{name:string,slug:string,title:string,block_namespace:string}
	 */
	public static function resolve( array $context, bool $allocate_theme_slug = false ): array {
		$name = self::resolve_name( $context );
		/**
		 * Filters the human-readable generated theme name.
		 *
		 * @param string              $name    Resolved theme name.
		 * @param array<string,mixed> $context Import identity context.
		 */
		$name = self::sanitize_name( (string) ( function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_theme_name', $name, $context ) : $name ) );
		if ( '' === $name ) {
			$name = self::default_name();
		}
		$slug = self::resolve_slug( $context, $name );
		/**
		 * Filters the generated theme's filesystem slug.
		 *
		 * @param string              $slug    Resolved theme slug.
		 * @param string              $name    Filtered theme name.
		 * @param array<string,mixed> $context Import identity context.
		 */
		$slug = self::sanitize_slug( (string) ( function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_theme_slug', $slug, $name, $context ) : $slug ) );
		if ( '' === $slug ) {
			$slug = self::DEFAULT_SLUG;
		}

		if ( $allocate_theme_slug && '' === self::sanitize_slug( (string) ( $context['slug'] ?? '' ) ) ) {
			require_once __DIR__ . '/class-static-site-importer-import-destination.php';
			$destination = (string) ( $context['destination'] ?? Static_Site_Importer_Import_Destination::GENERATED_THEME );
			// An earlier import may own a theme named by the escaped octets of a
			// non-Latin name; importing the site again updates that theme.
			$escaped = self::sanitize_slug( $name, false );
			$slug    = self::sanitize_slug( $name ) === $slug && $escaped !== $slug && Static_Site_Importer_Import_Destination::owns_generated_theme( $escaped, $destination )
				? $escaped
				: Static_Site_Importer_Import_Destination::allocate_derived_slug( $slug, $destination );
		}

		$block_namespace = 'ssi-' . $slug;
		/**
		 * Filters the consumer-owned block namespace for generated blocks.
		 *
		 * The resolved namespace is supplied to the compiler as the artifact's
		 * block_namespace input, so generated blocks and the companion scaffold
		 * agree on one namespace by construction. The value is sanitized to
		 * ^[a-z][a-z0-9-]*$ and must not be `core`; an empty or invalid value
		 * falls back to the default `ssi-<slug>` namespace.
		 *
		 * @param string              $block_namespace Default block namespace (ssi-<slug>).
		 * @param string              $slug    Filtered theme slug.
		 * @param array<string,mixed> $context Import identity context.
		 */
		$block_namespace = self::sanitize_block_namespace( (string) ( function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_block_namespace', $block_namespace, $slug, $context ) : $block_namespace ) );
		if ( '' === $block_namespace ) {
			$block_namespace = 'ssi-' . $slug;
		}

		return array(
			'name'            => $name,
			'slug'            => $slug,
			'title'           => $name,
			'block_namespace' => $block_namespace,
		);
	}

	/**
	 * Resolve the human-readable site name following the canonical priority.
	 *
	 * @param array<string,mixed> $context Identity resolution context.
	 * @return string
	 */
	private static function resolve_name( array $context ): string {
		foreach ( array( 'name', 'site_title', 'title' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) ) {
				$explicit = self::sanitize_name( (string) $context[ $key ] );
				if ( '' !== $explicit ) {
					return $explicit;
				}
			}
		}

		$document_title = self::document_title_from_context( $context );
		if ( '' !== $document_title ) {
			return $document_title;
		}

		$host = self::host_name_from_context( $context );
		if ( '' !== $host ) {
			return $host;
		}

		return self::default_name();
	}

	/**
	 * Resolve the slug following the canonical priority.
	 *
	 * @param array<string,mixed> $context Identity resolution context.
	 * @param string              $name    Resolved site name.
	 * @return string
	 */
	private static function resolve_slug( array $context, string $name ): string {
		if ( isset( $context['slug'] ) && is_scalar( $context['slug'] ) ) {
			$explicit = self::sanitize_slug( (string) $context['slug'] );
			if ( '' !== $explicit ) {
				return $explicit;
			}
		}

		$from_name = self::sanitize_slug( $name );
		if ( '' !== $from_name ) {
			return $from_name;
		}

		$from_host = self::sanitize_slug( self::host_name_from_context( $context ) );
		if ( '' !== $from_host ) {
			return $from_host;
		}

		return self::DEFAULT_SLUG;
	}

	/**
	 * Produce a collision-free slug by appending -2, -3, ... when taken.
	 *
	 * @param string                $desired  Desired slug.
	 * @param callable(string):bool $is_taken Returns true when a slug is already in use.
	 * @return string
	 */
	public static function unique_slug( string $desired, callable $is_taken ): string {
		$desired = self::sanitize_slug( $desired );
		if ( '' === $desired ) {
			$desired = self::DEFAULT_SLUG;
		}

		if ( ! $is_taken( $desired ) ) {
			return $desired;
		}

		$suffix = 2;
		do {
			$candidate = $desired . '-' . $suffix;
			++$suffix;
		} while ( $is_taken( $candidate ) );

		return $candidate;
	}

	/**
	 * Strip a trailing " — suffix" / " | suffix" / " - suffix" from a title.
	 *
	 * Shared so page titles, theme names, and the REST fallback all collapse
	 * "Maya & Devon — Home" to "Maya & Devon" identically.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	public static function strip_title_suffix( string $title ): string {
		$title = trim( $title );
		if ( '' === $title ) {
			return '';
		}

		$parts = preg_split( '/\s+(?:\||\x{2014}|\x{2013}|-)\s+/u', $title );
		$first = is_array( $parts ) ? trim( (string) $parts[0] ) : $title;

		return '' !== $first ? $first : $title;
	}

	/**
	 * Extract a cleaned, suffix-stripped title from a raw HTML document.
	 *
	 * @param string $html HTML document.
	 * @param bool   $strip_suffix Whether to strip a title suffix.
	 * @return string
	 */
	public static function title_from_html( string $html, bool $strip_suffix = true ): string {
		if ( '' === trim( $html ) || ! preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $matches ) ) {
			return '';
		}

		return self::clean_title( (string) $matches[1], $strip_suffix );
	}

	/**
	 * Resolve metadata first, then a unique majority edge segment, then the entry title.
	 *
	 * @param array<string,mixed> $artifact Website artifact bundle.
	 * @return string
	 */
	public static function site_title_from_website_artifact( array $artifact, ?object $payload_reader = null ): string {
		$entrypoint = isset( $artifact['entrypoint'] ) && is_scalar( $artifact['entrypoint'] ) ? self::normalize_route_path( (string) $artifact['entrypoint'] ) : '';
		$files      = isset( $artifact['files'] ) && is_array( $artifact['files'] ) ? $artifact['files'] : array();

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}

			$path = isset( $file['path'] ) && is_scalar( $file['path'] ) ? self::normalize_route_path( (string) $file['path'] ) : '';
			if ( '' === $path || ( '' !== $entrypoint && $path !== $entrypoint ) ) {
				continue;
			}

			$html = self::artifact_file_content( $file, $payload_reader );
			if ( preg_match_all( '~<meta\b([^>]+)>~i', $html, $metas ) ) {
				foreach ( $metas[1] as $meta ) {
					$attrs = self::evidence_attributes( $meta );
					if ( 'og:site_name' === strtolower( $attrs['property'] ?? $attrs['name'] ?? '' ) && '' !== trim( $attrs['content'] ?? '' ) ) {
						return self::sanitize_name( $attrs['content'] );
					}
				}
			}
			$status = array();
			foreach ( self::jsonld_branding_nodes( $html, $status ) as $node ) {
				if ( is_string( $node['name'] ?? null ) && '' !== trim( $node['name'] ) ) {
					return self::sanitize_name( $node['name'] );
				}
			}
			$title = self::title_from_html( $html, false );
			if ( '' !== $title ) {
				return self::majority_route_title( $artifact, $payload_reader, $title );
			}
		}

		return '';
	}

	/** Derive a unique majority edge segment, retaining the entry title otherwise. */
	private static function majority_route_title( array $artifact, ?object $payload_reader, string $title ): string {
		$counts  = array();
		$routes  = 0;
		$pattern = self::title_separator_pattern();
		$parts   = preg_split( $pattern, $title );
		$edges   = is_array( $parts ) && count( $parts ) >= 2 ? array( trim( $parts[0] ), trim( $parts[ count( $parts ) - 1 ] ) ) : array();
		$seen    = array();
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ! is_array( $file ) || ! preg_match( '/\.html?$/i', (string) ( $file['path'] ?? '' ) ) || Static_Site_Importer_Embedded_Document::is_isolated_path( (string) $file['path'] ) ) {
				continue;
			}
			$document_title = self::title_from_html( self::artifact_file_content( $file, $payload_reader ), false );
			// A route repeating a title already counted (a second capture of the
			// same page) adds no evidence; counting it would tie both edges.
			if ( isset( $seen[ $document_title ] ) ) {
				continue;
			}
			$seen[ $document_title ] = true;
			$parts                   = preg_split( $pattern, $document_title );
			$route_edges             = is_array( $parts ) && count( $parts ) >= 2 ? array( trim( $parts[0] ), trim( $parts[ count( $parts ) - 1 ] ) ) : array();
			if ( $route_edges ) {
				++$routes;
				foreach ( array_unique( $route_edges ) as $segment ) {
					$counts[ $segment ] = ( $counts[ $segment ] ?? 0 ) + 1;
				}
			}
		}
		$candidates = array();
		foreach ( $counts as $segment => $count ) {
			if ( '' !== (string) $segment && $count >= 2 && $count * 2 > $routes ) {
				$candidates[ $segment ] = (string) $segment;
			}
		}
		if ( 1 === count( $candidates ) ) {
			return reset( $candidates );
		}
		return 1 === $routes && $edges ? $edges[0] : $title;
	}

	/**
	 * Trim a capture's recorded site title to the one segment its entry title repeats.
	 *
	 * A capture can record a social title ("Brand · Place") as the site title
	 * while the entry document title is "Brand · Tagline". The one segment both
	 * titles share is the brand; without exactly one, the recorded title is kept.
	 * A recorded title that only repeats the entry title is no separate evidence:
	 * it returns '', which leaves the title to site_title_from_website_artifact().
	 *
	 * @param string $title      Site title the capture recorded.
	 * @param string $entry_html Entry document HTML.
	 * @return string
	 */
	public static function site_title_from_capture_title( string $title, string $entry_html ): string {
		$entry_title = self::title_from_html( $entry_html, false );
		$normalize   = static fn( string $value ): string => trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( $normalize( self::clean_title( $title, false ) ) === $normalize( $entry_title ) ) {
			return '';
		}
		$segments = static function ( string $value ): array {
			$parts = preg_split( self::title_separator_pattern(), trim( $value ) );
			return is_array( $parts ) && count( $parts ) >= 2 ? array_filter( array_map( 'trim', $parts ), static fn( string $part ): bool => '' !== $part ) : array();
		};
		$shared   = array_values( array_unique( array_intersect( $segments( $title ), $segments( $entry_title ) ) ) );
		return 1 === count( $shared ) ? $shared[0] : $title;
	}

	/** Whitespace-wrapped title separators, as one pattern. */
	private static function title_separator_pattern(): string {
		return '/\s+(?:' . implode( '|', array_map( static fn( string $separator ): string => preg_quote( $separator, '/' ), self::TITLE_SEPARATORS ) ) . ')\s+/u';
	}

	/** Match a complete brand at either title edge, including brands containing separators. */
	private static function title_branding( string $title, string $brand ): array {
		if ( '' === trim( $brand ) ) {
			return array();
		}
		foreach ( self::TITLE_SEPARATORS as $separator ) {
			$prefix = trim( $brand ) . ' ' . $separator . ' ';
			$suffix = ' ' . $separator . ' ' . trim( $brand );
			$last   = ! str_starts_with( $title, $prefix );
			$rest   = ! $last ? trim( substr( $title, strlen( $prefix ) ) ) : ( str_ends_with( $title, $suffix ) ? trim( substr( $title, 0, -strlen( $suffix ) ) ) : '' );
			if ( '' !== $rest ) {
				return array(
					'title_separator'  => $separator,
					'title_brand_last' => $last,
					'tagline'          => $rest,
				);
			}
		}
		return array();
	}

	/** Extract explicit native branding evidence from the entrypoint and route titles. */
	public static function evidence_from_website_artifact( array $artifact, ?object $payload_reader = null, string $site_tagline = '', string $site_title = '' ): array {
		$entrypoint = isset( $artifact['entrypoint'] ) ? self::normalize_route_path( (string) $artifact['entrypoint'] ) : '';
		$html       = '';
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ! is_array( $file ) || self::normalize_route_path( (string) ( $file['path'] ?? '' ) ) !== $entrypoint ) {
				continue;
			}
			$html = self::artifact_file_content( $file, $payload_reader );
			break;
		}
		$evidence = array(
			'tagline'        => trim( $site_tagline ),
			'tagline_source' => '' !== trim( $site_tagline ) ? 'explicit_input' : null,
			'logo'           => null,
			'icon'           => null,
			'manifest'       => null,
			'status'         => 'entrypoint_missing',
		);
		if ( '' === $html ) {
			return $evidence;
		}
		$evidence['status']           = 'explicit_evidence';
		$evidence['front_page_title'] = self::title_from_html( $html, false );
		// Only suppress page names when every HTML route proves the same title.
		// Template-part includes are HTML fragments, not independently served routes.
		$route_count  = 0;
		$shared_title = '' !== $evidence['front_page_title'];
		// Each route's verbatim title, by source path, for routes WordPress
		// serves from a template (native archives) rather than an imported post.
		$evidence['route_titles'] = array();
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ! is_array( $file ) || ! preg_match( '/\.html?$/i', (string) ( $file['path'] ?? '' ) ) || Static_Site_Importer_Embedded_Document::is_isolated_path( (string) $file['path'] ) ) {
				continue;
			}
			if ( 'template-part' === ( $file['role'] ?? '' ) || preg_match( '#(^|/)(parts|template-parts)/[^/]+\.html?$#i', self::normalize_route_path( (string) $file['path'] ) ) ) {
				continue;
			}
			++$route_count;
			$route_title = self::title_from_html( self::artifact_file_content( $file, $payload_reader ), false );
			if ( '' !== $route_title && strlen( $route_title ) <= 1000 ) {
				$evidence['route_titles'][ self::normalize_route_path( (string) $file['path'] ) ] = $route_title;
			}
			if ( $route_title !== $evidence['front_page_title'] ) {
				$shared_title = false;
			}
		}
		$evidence['title_shared'] = $shared_title && $route_count >= 2;
		foreach ( self::jsonld_branding_nodes( $html, $evidence ) as $node ) {
			if ( empty( $evidence['logo'] ) && isset( $node['logo'] ) ) {
				$evidence['logo'] = self::logo_reference( $node['logo'] );
				if ( null === $evidence['logo'] ) {
					$evidence['logo_status'] = 'unsupported_evidence';
				}
			}
			if ( '' === $evidence['tagline'] && is_string( $node['slogan'] ?? null ) && '' !== trim( $node['slogan'] ) ) {
				$evidence['tagline']        = trim( $node['slogan'] );
				$evidence['tagline_source'] = 'json_ld_slogan';
			}
		}
		$site_title                                = '' !== trim( $site_title ) ? $site_title : self::site_title_from_website_artifact( $artifact, $payload_reader );
		$front                                     = self::title_branding( $evidence['front_page_title'], $site_title );
		$evidence['front_page_title_has_branding'] = ! empty( $front );
		if ( '' === $evidence['tagline'] && $front ) {
			$evidence['tagline']        = $front['tagline'];
			$evidence['tagline_source'] = 'front_page_title';
		}
		if ( '' === $evidence['tagline'] ) {
			$evidence['tagline']        = self::tagline_from_markup( $html );
			$evidence['tagline_source'] = '' !== $evidence['tagline'] ? 'entrypoint_tagline_markup' : null;
		}
		// Vote on presentation independently of the home title. Never use inner
		// page labels as the site's tagline.
		$votes       = array();
		$route_order = array();
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ! is_array( $file ) || ! preg_match( '/\.html?$/i', (string) ( $file['path'] ?? '' ) ) || Static_Site_Importer_Embedded_Document::is_isolated_path( (string) $file['path'] ) ) {
				continue;
			}
			$route_title = self::title_from_html( self::artifact_file_content( $file, $payload_reader ), false );
			$branding    = self::title_branding( $route_title, $site_title );
			if ( $branding ) {
				$key           = $branding['title_separator'] . (int) $branding['title_brand_last'];
				$votes[ $key ] = ( $votes[ $key ] ?? 0 ) + 1;
				// A route repeating the home title says nothing about how inner pages are named.
				if ( self::normalize_route_path( (string) $file['path'] ) !== $entrypoint && $route_title !== $evidence['front_page_title'] ) {
					$route_order[] = $branding['title_brand_last'];
				}
			}
		}
		// Inner routes name the brand first ("Brand - Page") when most of them do.
		$evidence['title_route_brand_first'] = $route_order && count( array_filter( $route_order ) ) * 2 < count( $route_order );
		$presentation                        = $front;
		foreach ( $votes as $key => $count ) {
			// A home title without branding leaves the routes as the only evidence.
			if ( ( $count >= 2 || ! $front ) && $count * 2 > array_sum( $votes ) ) {
				$presentation = array(
					'title_separator'  => substr( $key, 0, -1 ),
					'title_brand_last' => '1' === substr( $key, -1 ),
				);
				break;
			}
		}
		if ( $presentation ) {
			$evidence['title_separator'] = $presentation['title_separator'];
			// Brand order only shapes front-page parts; a branded home title states its own.
			$evidence['title_brand_last'] = $front ? $front['title_brand_last'] : $presentation['title_brand_last'];
		}
		if ( preg_match_all( '~<link\\b([^>]+)>~i', $html, $links ) ) {
			foreach ( $links[1] as $attributes ) {
				$attrs = self::evidence_attributes( $attributes );
				$rels  = preg_split( '/\\s+/', strtolower( trim( $attrs['rel'] ?? '' ) ) );
				$rels  = false === $rels ? array() : $rels;
				if ( in_array( 'manifest', $rels, true ) ) {
					$evidence['manifest'] = $attrs['href'] ?? null;
				}
				if ( in_array( 'icon', $rels, true ) || in_array( 'apple-touch-icon', $rels, true ) ) {
					$evidence['icon'] = $evidence['icon'] ?? ( $attrs['href'] ?? null );
				}
			}
		}
		$evidence['logo_source_path'] = self::evidence_asset_path( (string) ( $evidence['logo'] ?? '' ), $entrypoint, $artifact );
		$evidence['icon_source_path'] = self::evidence_asset_path( (string) ( $evidence['icon'] ?? '' ), $entrypoint, $artifact );
		$manifest_path                = self::evidence_asset_path( (string) ( $evidence['manifest'] ?? '' ), $entrypoint, $artifact );
		if ( null !== $manifest_path ) {
			foreach ( $artifact['files'] ?? array() as $file ) {
				if ( ! is_array( $file ) || ( $file['path'] ?? '' ) !== $manifest_path ) {
					continue;
				}
				$content  = self::artifact_file_content( $file, $payload_reader );
				$manifest = strlen( $content ) <= 256 * 1024 ? json_decode( $content, true ) : null;
				$icons    = is_array( $manifest['icons'] ?? null ) ? array_slice( $manifest['icons'], 0, 64 ) : array();
				usort( $icons, static fn( $left, $right ): int => self::icon_size( $right ) <=> self::icon_size( $left ) );
				foreach ( $icons as $icon ) {
					if ( ! is_array( $icon ) || ! is_string( $icon['src'] ?? null ) || null !== $evidence['icon'] ) {
						continue;
					}
					$evidence['icon']             = $icon['src'];
					$evidence['icon_source_path'] = self::evidence_asset_path( $icon['src'], $manifest_path, $artifact );
					$evidence['icon_source']      = 'web_app_manifest';
				}
				$evidence['manifest_status'] = is_array( $manifest ) ? 'parsed' : 'invalid';
				break;
			}
		}
		if ( ! empty( $evidence['manifest'] ) && ! isset( $evidence['manifest_status'] ) ) {
			$evidence['manifest_status'] = 'unresolved';
		}
		return $evidence;
	}

	/**
	 * The source's title separator is presentation, so the theme carries it,
	 * an en dash included: core's default is `-`, rendered as `–` only by
	 * wptexturize, which generated theme bootstraps turn off to keep captured
	 * text verbatim.
	 *
	 * @param array<string,mixed> $state Prepared materialization state.
	 */
	public static function compose_title_separator( array &$state ): void {
		$evidence  = $state['args']['native_site_identity_evidence'] ?? array();
		$separator = $evidence['title_separator'] ?? '';
		$filters   = '';
		if ( in_array( $separator, self::TITLE_SEPARATORS, true ) ) {
			$filters .= "add_filter( 'document_title_separator', static fn() => '{$separator}' );\n";
		}
		// A standalone home title (no `brand SEP tagline` shape) is reproduced
		// verbatim on the front page; core would render `blogname – tagline`,
		// where the tagline may be the front page's meta description. A title
		// shared by every route is no exception.
		$standalone_front = false === ( $evidence['front_page_title_has_branding'] ?? null ) && '' !== ( $evidence['front_page_title'] ?? '' );
		if ( $standalone_front || ! empty( $evidence['title_shared'] ) || ! empty( $evidence['title_brand_last'] ) || ! empty( $evidence['title_route_brand_first'] ) ) {
			$filters .= "add_filter( 'document_title_parts', static function ( array \$parts ): array {\n";
			if ( $standalone_front ) {
				$title    = var_export( $evidence['front_page_title'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode source text as a safe PHP literal in the generated theme.
				$filters .= "\tif ( is_front_page() ) {\n\t\treturn array( 'title' => {$title} );\n\t}\n\n";
			}
			if ( ! empty( $evidence['title_shared'] ) ) {
				// Mirror core's front-page parts using live, editable settings.
				$filters .= <<<'PHP'
	if ( ! is_front_page() ) {
		$parts = array( 'title' => get_bloginfo( 'name', 'display' ) );
		$tagline = get_bloginfo( 'description', 'display' );
		if ( $tagline ) {
			$parts['tagline'] = $tagline;
		}
	}

PHP;
			}
			if ( ! empty( $evidence['title_brand_last'] ) ) {
				// Only front-page-style parts carry a tagline.
				$filters .= <<<'PHP'
	if ( isset( $parts['title'], $parts['tagline'] ) ) {
		$tagline = $parts['tagline'];
		unset( $parts['tagline'] );
		$parts = array( 'tagline' => $tagline ) + $parts;
	}

PHP;
			}
			if ( ! empty( $evidence['title_route_brand_first'] ) ) {
				// Core puts the site last on inner routes; the source led with it.
				$filters .= "\tif ( isset( \$parts['title'], \$parts['site'] ) ) {\n\t\t\$parts = array( 'site' => \$parts['site'] ) + \$parts;\n\t}\n";
			}
			// A route whose source title is the brand alone names the site once.
			$filters .= "\tif ( isset( \$parts['title'], \$parts['site'] ) && \$parts['title'] === \$parts['site'] ) {\n\t\tunset( \$parts['site'] );\n\t}\n";
			$filters .= "\treturn \$parts;\n} );\n";
		}
		if ( '' === $filters ) {
			return;
		}
		$marker = '/* Static Site Importer document title separator. */';
		Static_Site_Importer_Site_Language::compose_theme_bootstrap(
			$state,
			static fn( string $bootstrap ): string => str_contains( $bootstrap, $marker )
				? $bootstrap
				: $bootstrap . "\n{$marker}\n{$filters}\n"
		);
	}

	/**
	 * The one tagline the entrypoint states in markup classed as a tagline
	 * (`<p class="tagline">`, a theme's `site-description`). Articles are
	 * content, not site identity, and two different statements are ambiguous.
	 */
	private static function tagline_from_markup( string $html ): string {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return '';
		}
		$classes = implode( ' or ', array_map( static fn( string $token ): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$token} ')", self::TAGLINE_CLASSES ) );
		$nodes   = ( new DOMXPath( $document ) )->query( "//body//*[({$classes}) and not(ancestor-or-self::article)]" );
		$texts   = array();
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			if ( ! $node instanceof DOMElement ) {
				continue;
			}
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );
			if ( '' !== $text && mb_strlen( $text ) <= 200 ) {
				$texts[ $text ] = true;
			}
		}
		return 1 === count( $texts ) ? (string) array_key_first( $texts ) : '';
	}

	/** Parse source declarations, including quoted and unquoted HTML attributes. */
	private static function evidence_attributes( string $source ): array {
		$attributes = array();
		preg_match_all( '~([a-zA-Z_:][\w:.-]*)\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s"\x27=<>`]+))~', $source, $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		foreach ( $pairs as $pair ) {
			$attributes[ strtolower( $pair[1] ) ] = html_entity_decode( (string) ( $pair[2] ?? $pair[3] ?? $pair[4] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $attributes;
	}

	private static function icon_size( mixed $icon ): int {
		if ( ! is_array( $icon ) || ! is_string( $icon['sizes'] ?? null ) ) {
			return 0;
		}
		preg_match_all( '/\b(\d+)x(\d+)\b/', $icon['sizes'], $sizes, PREG_SET_ORDER );
		return array_reduce( $sizes, static fn( int $largest, array $size ): int => max( $largest, min( 4096, (int) $size[1] ) * min( 4096, (int) $size[2] ) ), 0 );
	}

	/** Prefer the ImageObject's media bytes over its descriptive page URL. */
	private static function logo_reference( mixed $value, int $depth = 0 ): ?string {
		if ( $depth > 4 ) {
			return null;
		}
		if ( is_string( $value ) ) {
			return '' !== trim( $value ) ? trim( $value ) : null;
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		foreach ( array( 'contentUrl', 'url' ) as $key ) {
			if ( is_string( $value[ $key ] ?? null ) ) {
				return self::logo_reference( $value[ $key ], $depth + 1 );
			}
		}
		if ( array_is_list( $value ) ) {
			foreach ( array_slice( $value, 0, 64 ) as $image ) {
				$reference = self::logo_reference( $image, $depth + 1 );
				if ( null !== $reference ) {
					return $reference;
				}
			}
		}
		return null;
	}

	/** Resolve a portable URI inside its declared artifact root, never onto the network. */
	public static function evidence_asset_path( string $reference, string $document, array $artifact ): ?string {
		if ( '' === trim( $reference ) || str_starts_with( $reference, '//' ) || preg_match( '~^[a-z][a-z0-9+.-]*:~i', $reference ) ) {
			return null;
		}
		$root  = trim( (string) ( $artifact['root'] ?? dirname( (string) ( $artifact['entrypoint'] ?? $document ) ) ), '/' );
		$root  = '.' === $root ? '' : $root;
		$path  = rawurldecode( (string) wp_parse_url( $reference, PHP_URL_PATH ) );
		$path  = str_starts_with( $path, '/' ) ? $root . $path : dirname( $document ) . '/' . $path;
		$parts = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				if ( array() === $parts ) {
					return null;
				}
				array_pop( $parts );
			} else {
				$parts[] = $part;
			}
		}
		$path = implode( '/', $parts );
		return '' !== $root && ! str_starts_with( $path, $root . '/' ) ? null : $path;
	}

	/** Read Organization/WebSite nodes within the shared JSON-LD byte/count budget. */
	private static function jsonld_branding_nodes( string $html, array &$status ): array {
		$nodes      = array();
		$json_bytes = 0;
		$json_count = 0;
		foreach ( HtmlTagScanner::scan( $html, 'script' ) as $script ) {
			$attributes = self::evidence_attributes( $script['attributes'] );
			if ( 'application/ld+json' !== strtolower( trim( $attributes['type'] ?? '' ) ) ) {
				continue;
			}
			$json_bytes += strlen( $script['content'] );
			if ( ++$json_count > 64 || $json_bytes > 256 * 1024 ) {
				$status['truncated'] = true;
				break;
			}
			$data = json_decode( $script['content'], true );
			if ( ! is_array( $data ) ) {
				$status['invalid_jsonld'] = true;
				continue;
			}
			foreach ( self::jsonld_nodes( $data ) as $node ) {
				$type = $node['@type'] ?? array();
				$type = array_filter( is_array( $type ) ? $type : array( $type ), 'is_string' );
				if ( array_intersect( array( 'Organization', 'WebSite' ), $type ) ) {
					$nodes[] = $node;
				}
			}
		}
		return $nodes;
	}

	/**
	 * Walk document nodes and @graph members, not entity properties like publisher.
	 *
	 * @param array<mixed> $data Decoded JSON-LD document.
	 * @return array<int,array<string,mixed>>
	 */
	private static function jsonld_nodes( array $data ): array {
		$nodes   = array();
		$pending = array( array( $data, 0 ) );
		$visited = 0;
		while ( $pending && ++$visited <= 512 ) {
			list( $node, $depth ) = array_pop( $pending );
			if ( isset( $node['@type'] ) ) {
				$nodes[] = $node;
			}
			if ( $depth >= 8 ) {
				continue;
			}
			$children = array_is_list( $node ) ? $node : array( $node['@graph'] ?? null );
			foreach ( $children as $child ) {
				if ( is_array( $child ) ) {
					$pending[] = array( $child, $depth + 1 );
				}
			}
		}
		return $nodes;
	}

	/** Read inline, base64, or verified reference-backed artifact content. */
	private static function artifact_file_content( array $file, ?object $payload_reader ): string {
		$content = is_scalar( $file['content'] ?? null ) ? (string) $file['content'] : '';
		if ( 'base64' === ( $file['encoding'] ?? '' ) ) {
			$decoded = base64_decode( $content, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Declared artifact transport.
			$content = is_string( $decoded ) ? $decoded : '';
		}
		if ( '' === $content && is_string( $file['content_base64'] ?? null ) ) {
			$decoded = base64_decode( $file['content_base64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Declared artifact transport.
			$content = is_string( $decoded ) ? $decoded : '';
		}
		$reference = $file['payload_reference'] ?? null;
		if ( '' === $content && is_array( $reference ) && is_object( $payload_reader ) && is_callable( array( $payload_reader, 'read' ) ) ) {
			try {
				$bytes = $payload_reader->read( $reference );
			} catch ( Throwable $error ) {
				$bytes = null;
			}
			if ( is_string( $bytes ) && strlen( $bytes ) === ( $reference['bytes'] ?? null ) && hash_equals( (string) ( $reference['sha256'] ?? '' ), hash( 'sha256', $bytes ) ) ) {
				$content = $bytes;
			}
		}
		return $content;
	}

	/**
	 * Resolve the bare host (minus a leading www.) from a source URL.
	 *
	 * @param string $url Source URL.
	 * @return string
	 */
	public static function host_from_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		if ( function_exists( 'wp_parse_url' ) ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
		} else {
			$parsed = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress wp_parse_url is unavailable in this runtime-free path.
			$host   = is_array( $parsed ) && isset( $parsed['host'] ) ? $parsed['host'] : '';
		}
		$host = is_string( $host ) ? strtolower( trim( $host ) ) : '';
		if ( '' === $host ) {
			return '';
		}

		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}

	/**
	 * The translated last-resort site name.
	 *
	 * @return string
	 */
	public static function default_name(): string {
		return function_exists( '__' ) ? __( 'Generated WordPress Website', 'static-site-importer' ) : self::DEFAULT_NAME;
	}

	/**
	 * Resolve a document title from the context's document/html/artifact inputs.
	 *
	 * @param array<string,mixed> $context Identity resolution context.
	 * @return string
	 */
	private static function document_title_from_context( array $context ): string {
		if ( isset( $context['document_title'] ) && is_scalar( $context['document_title'] ) ) {
			$title = self::clean_title( (string) $context['document_title'] );
			if ( '' !== $title ) {
				return $title;
			}
		}

		if ( isset( $context['html'] ) && is_scalar( $context['html'] ) ) {
			$title = self::title_from_html( (string) $context['html'] );
			if ( '' !== $title ) {
				return $title;
			}
		}

		if ( isset( $context['artifact'] ) && is_array( $context['artifact'] ) ) {
			$title = self::clean_title( self::site_title_from_website_artifact( $context['artifact'], is_object( $context['payload_reader'] ?? null ) ? $context['payload_reader'] : null ) );
			if ( '' !== $title ) {
				return $title;
			}
		}

		foreach ( $context['plan']['pages'] ?? array() as $page ) {
			if ( ! empty( $page['entrypoint'] ) ) {
				$title = self::clean_title( (string) ( $page['document_metadata']['title'] ?? $page['title'] ?? '' ) );
				if ( '' !== $title ) {
					return $title;
				}
			}
		}
		return '';
	}

	/**
	 * Resolve the host fallback name from the context's URL inputs.
	 *
	 * @param array<string,mixed> $context Identity resolution context.
	 * @return string
	 */
	private static function host_name_from_context( array $context ): string {
		foreach ( array( 'url', 'source_url' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) ) {
				$host = self::host_from_url( (string) $context[ $key ] );
				if ( '' !== $host ) {
					return $host;
				}
			}
		}

		return '';
	}

	/**
	 * Decode, tag-strip, suffix-strip, and sanitize a raw title fragment.
	 *
	 * @param string $raw Raw title fragment.
	 * @param bool   $strip_suffix Whether to strip a title suffix.
	 * @return string
	 */
	private static function clean_title( string $raw, bool $strip_suffix = true ): string {
		$title = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw ) : preg_replace( '/<[^>]*>/', '', $raw );
		$title = html_entity_decode( trim( (string) $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = $strip_suffix ? self::strip_title_suffix( $title ) : $title;

		return self::sanitize_name( $title );
	}

	/**
	 * Sanitize a human-readable name.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function sanitize_name( string $name ): string {
		$name = trim( $name );
		if ( '' === $name ) {
			return '';
		}

		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $name ) : trim( (string) preg_replace( '/<[^>]*>/', '', $name ) );
	}

	/**
	 * Normalize a slug to alphanumeric groups joined by dashes, with a portable fallback.
	 *
	 * @param string $value    Raw slug source.
	 * @param bool   $romanize Whether to spell non-Latin letters in Latin ones.
	 * @return string
	 */
	public static function sanitize_slug( string $value, bool $romanize = true ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		// WordPress transliterates accents but preserves underscores and percent
		// escapes; identifiers and runtime owner paths need a stricter alphabet.
		if ( function_exists( 'sanitize_title' ) ) {
			$sanitized = sanitize_title( $value );
			if ( '' !== $sanitized ) {
				$value = $sanitized;
			}
			// Punctuation WordPress leaves escaped (a middle dot) separates words
			// like ASCII punctuation; other escaped characters are romanized, or
			// keep their octets when they cannot be.
			$value = (string) preg_replace_callback(
				'/(?:%[0-9a-f]{2})+/i',
				static function ( array $run ) use ( $romanize ): string {
					$text  = rawurldecode( $run[0] );
					$chars = preg_split( '//u', $romanize ? self::romanize( $text ) : $text, -1, PREG_SPLIT_NO_EMPTY );
					return is_array( $chars ) ? implode( '', array_map( static fn( string $char ): string => preg_match( '/^[\p{P}\p{S}\p{Z}]$/u', $char ) ? '-' : strtolower( rawurlencode( $char ) ), $chars ) ) : $run[0];
				},
				$value
			);
		}

		// A lone underscore between alphanumerics is a valid owner separator and
		// keeps existing slugs stable; any other separator run becomes one dash.
		$value = (string) preg_replace_callback(
			'/[^a-z0-9]+/',
			static fn( array $run ): string => '_' === $run[0] ? '_' : '-',
			strtolower( $value )
		);

		return trim( $value, '_-' );
	}

	/**
	 * Spell non-Latin letters in Latin ones, so a name such as "Маникюр" reads
	 * as "manikyur". Returns the text unchanged without the intl extension.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	private static function romanize( string $text ): string {
		if ( ! class_exists( 'Transliterator' ) ) {
			return $text;
		}
		// Any-Latin alone spells Cyrillic in the scholarly way ("škola"), which
		// loses its diacritics to ASCII; BGN spells it as people do ("shkola").
		$transliterator = Transliterator::create( 'Russian-Latin/BGN; Any-Latin; Latin-ASCII; Lower()' ) ?? Transliterator::create( 'Any-Latin; Latin-ASCII; Lower()' );
		$latin          = null === $transliterator ? false : $transliterator->transliterate( $text );

		// Apostrophes and quotes spell soft and hard signs inside a word.
		return is_string( $latin ) ? str_replace( array( "'", '"', '`' ), '', $latin ) : $text;
	}

	/**
	 * Sanitize a block namespace, with a runtime-independent fallback.
	 *
	 * Returns '' when the value cannot become a valid WordPress block namespace
	 * (`^[a-z][a-z0-9-]*$`) or claims the reserved `core` namespace, so callers
	 * can fall back to their default.
	 *
	 * @param string $value Raw namespace.
	 * @return string Sanitized namespace, or '' when unusable.
	 */
	private static function sanitize_block_namespace( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = (string) preg_replace( '/[^a-z0-9-]+/', '-', $value );
		$value = trim( $value, '-' );

		if ( '' === $value || 'core' === $value || 1 !== preg_match( '/^[a-z][a-z0-9-]*$/', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Normalize a route-like artifact path without resolving outside its root.
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	public static function normalize_route_path( string $path ): string {
		$path_without_query = strtok( $path, '?' );
		$path               = str_replace( '\\', '/', false === $path_without_query ? $path : $path_without_query );
		$path               = ltrim( $path, '/' );
		$segments           = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				array_pop( $segments );
				continue;
			}

			$segments[] = $segment;
		}

		return implode( '/', $segments );
	}
}
