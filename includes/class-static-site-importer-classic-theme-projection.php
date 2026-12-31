<?php
/**
 * Projects normalized static artifacts into inert data for SSI's classic scaffold.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'Static_Site_Importer_Document' ) ) {
	require_once __DIR__ . '/class-static-site-importer-document.php';
}
if ( ! class_exists( CssUrlRewriter::class ) ) {
	require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/AssetAnalysis/CssUrlRewriter.php';
}
if ( ! class_exists( SrcsetParser::class ) ) {
	require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/AssetAnalysis/SrcsetParser.php';
}
if ( ! class_exists( 'Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\WordPressSitePlan' ) ) {
	require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/WordPressSitePlan/WordPressSitePlan.php';
}
if ( ! class_exists( AssetReferenceCanonicalizer::class ) ) {
	require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/WordPressSitePlan/AssetReferenceCanonicalizer.php';
}
if ( ! class_exists( WordPressSitePlanResolver::class ) ) {
	require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/src/WordPressSitePlan/WordPressSitePlanResolver.php';
}

final class Static_Site_Importer_Classic_Theme_Projection {
	private const FOREIGN_TEXT_TAGS        = array( 'STYLE', 'NOSCRIPT', 'NOEMBED', 'NOFRAMES', 'XMP', 'TEXTAREA', 'TITLE' );
	private const REWRITTEN_URL_ATTRIBUTES = array( 'href', 'src', 'action', 'formaction', 'poster', 'xlink:href' );
	private const OTHER_URL_ATTRIBUTES     = array( 'archive', 'background', 'cite', 'classid', 'codebase', 'data', 'icon', 'longdesc', 'manifest', 'ping', 'profile', 'usemap', 'xmlns' );

	/** Build render-neutral source fragments before compiler block conversion. Chrome extraction via Document::fragments() is classic-only. */
	public static function build( array $artifact, array $plan ) {
		$files  = self::files( $artifact );
		$pages  = array();
		$chrome = array(
			'header'     => '',
			'footer'     => '',
			'background' => '',
		);
		$entry  = (string) ( $artifact['entrypoint'] ?? $plan['source']['entry_path'] ?? '' );
		foreach ( $plan['pages'] ?? array() as $page ) {
			$path = (string) ( $page['source_path'] ?? '' );
			if ( ! isset( $files[ $path ] ) ) {
				return new WP_Error( 'static_site_importer_classic_source_document_missing', 'The normalized artifact is missing a compiler-declared page source document.', array( 'source_path' => $path ) );
			}
			$fragments      = ( new Static_Site_Importer_Document( $files[ $path ] ) )->fragments();
			$pages[ $path ] = array(
				'html'        => self::sanitize_html( $fragments['background'] . "\n" . $fragments['main'] ),
				'source_path' => $path,
			);
			if ( $entry === $path ) {
				$chrome = array_map( array( self::class, 'sanitize_html' ), array_intersect_key( $fragments, array_flip( array( 'header', 'footer', 'background' ) ) ) );
			}
		}
		$css = array();
		foreach ( $files as $path => $content ) {
			if ( str_ends_with( strtolower( $path ), '.css' ) ) {
				$css[ $path ] = $content; }
		}
		ksort( $pages, SORT_STRING );
		ksort( $css, SORT_STRING );
		return array(
			'schema'             => 'static-site-importer/classic-theme-projection/v1',
			'pages'              => $pages,
			'chrome'             => $chrome,
			'chrome_source_path' => $entry,
			'stylesheets'        => $css,
			'bindings'           => array(),
		);
	}

	/** Convert inert fragments into destination-specific writes after the canonical resolver runs. */
	public static function writes( array $projection, array $resolved, string $theme_uri, string $name, array $artifact_provenance = array() ): array {
		$tokens = isset( $resolved['reference_tokens'] ) && is_array( $resolved['reference_tokens'] ) ? $resolved['reference_tokens'] : array();
		$entry  = (string) ( $projection['chrome_source_path'] ?? '' );
		$root   = '' === $entry || '.' === dirname( $entry ) ? '' : trim( dirname( $entry ), '/' );
		$assets = new AssetReferenceCanonicalizer( $tokens, $root );
		$urls   = WordPressSitePlanResolver::references( $tokens, rtrim( $theme_uri, '/' ), $resolved['resolution']['attachment_resolutions'] ?? array() );
		$routes = array();
		foreach ( $resolved['pages'] ?? array() as $page ) {
			$routes[ (string) ( $page['source_path'] ?? '' ) ] = (string) ( $page['route']['path'] ?? '' ); }
		$pages = array();
		foreach ( $projection['pages'] ?? array() as $source => $page ) {
			$pages[ $source ] = array( 'html' => self::rewrite_urls( (string) ( $page['html'] ?? '' ), (string) $source, $assets, $urls, $routes ) ); }
		$chrome_source = (string) ( $projection['chrome_source_path'] ?? '' );
		$chrome        = array();
		foreach ( $projection['chrome'] ?? array() as $part => $html ) {
			$chrome[ $part ] = self::rewrite_urls( (string) $html, $chrome_source, $assets, $urls, $routes ); }
		$css = '';
		foreach ( $projection['stylesheets'] ?? array() as $source => $stylesheet ) {
			$css .= self::rewrite_css( (string) $stylesheet, (string) $source, $assets, $urls ) . "\n"; }
		$scaffold                          = Static_Site_Importer_Theme_Materialization_Strategy::fixed_classic_scaffold( $name, $artifact_provenance );
		$scaffold['style.css']            .= "\n" . $css;
		$scaffold['classic-pages.json']    = (string) wp_json_encode( array( 'pages' => $pages ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$scaffold['classic-chrome.json']   = (string) wp_json_encode( $chrome, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$scaffold['classic-bindings.json'] = (string) wp_json_encode( self::binding_records( $projection ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$writes                            = array();
		foreach ( $scaffold as $path => $content ) {
			$writes[] = array(
				'target_path'             => $path,
				'source_path'             => 'static-site-importer/classic-scaffold/' . $path,
				'kind'                    => 'theme_scaffold',
				'producer'                => 'static-site-importer',
				'origin'                  => 'generated',
				'payload'                 => array(
					'encoding' => 'utf8',
					'data'     => $content,
				),
				'payload_hash'            => hash( 'sha256', $content ),
				'reconciliation_identity' => hash( 'sha256', "static-site-importer/classic-scaffold/v1\n" . $path ),
			); }
		return $writes;
	}

	/**
	 * Revalidate a projection received at the plan-only materializer boundary.
	 *
	 * Compiler callers build this projection from normalized artifacts, but direct
	 * materializer callers have no such provenance. Keep every emitted surface
	 * inert and require its page structure to match the resolved canonical plan.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function prepare_for_materialization( array $projection, array $resolved ) {
		if ( 'static-site-importer/classic-theme-projection/v1' !== ( $projection['schema'] ?? null ) || ! is_array( $projection['pages'] ?? null ) || ! is_array( $projection['chrome'] ?? null ) || ! is_array( $projection['stylesheets'] ?? null ) || ! is_array( $projection['bindings'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_classic_projection_invalid', 'Classic materialization requires a complete classic projection schema.' );
		}
		$expected_pages = array();
		foreach ( $resolved['pages'] ?? array() as $page ) {
			$source = is_array( $page ) ? (string) ( $page['source_path'] ?? '' ) : '';
			if ( ! self::valid_source_path( $source ) ) {
				return new WP_Error( 'static_site_importer_classic_projection_invalid', 'The resolved plan contains an invalid classic page source path.' );
			}
			$expected_pages[ $source ] = true;
		}
		if ( count( $expected_pages ) !== count( $projection['pages'] ) || array() !== array_diff_key( $expected_pages, $projection['pages'] ) || array() !== array_diff_key( $projection['pages'], $expected_pages ) ) {
			return new WP_Error( 'static_site_importer_classic_projection_page_structure_invalid', 'Classic projection pages must exactly match the resolved canonical plan.' );
		}
		$pages = array();
		foreach ( $projection['pages'] as $source => $page ) {
			if ( ! is_string( $source ) || ! is_array( $page ) || ( $page['source_path'] ?? null ) !== $source || ! is_string( $page['html'] ?? null ) ) {
				return new WP_Error( 'static_site_importer_classic_projection_page_structure_invalid', 'Classic projection pages require matching source paths and HTML strings.' );
			}
			$pages[ $source ] = array(
				'source_path' => $source,
				'html'        => self::sanitize_html( $page['html'] ),
			);
		}
		$chrome = array(
			'header'     => '',
			'footer'     => '',
			'background' => '',
		);
		foreach ( $projection['chrome'] as $part => $html ) {
			if ( ! is_string( $part ) || ! array_key_exists( $part, $chrome ) || ! is_string( $html ) ) {
				return new WP_Error( 'static_site_importer_classic_projection_chrome_structure_invalid', 'Classic projection chrome contains an unsupported surface.' );
			}
			$chrome[ $part ] = self::sanitize_html( $html );
		}
		$chrome_source = (string) ( $projection['chrome_source_path'] ?? '' );
		if ( '' !== $chrome_source && ! isset( $expected_pages[ $chrome_source ] ) ) {
			return new WP_Error( 'static_site_importer_classic_projection_chrome_structure_invalid', 'Classic projection chrome must reference a resolved page source.' );
		}
		$stylesheets = array();
		foreach ( $projection['stylesheets'] as $source => $css ) {
			if ( ! is_string( $source ) || ! self::valid_source_path( $source ) || ! is_string( $css ) ) {
				return new WP_Error( 'static_site_importer_classic_projection_stylesheet_structure_invalid', 'Classic projection stylesheets require safe source paths and CSS strings.' );
			}
			$stylesheets[ $source ] = self::safe_stylesheet( $css ) ? $css : '';
		}
		foreach ( $projection['bindings'] as $binding ) {
			if ( ! is_array( $binding ) ) {
				return new WP_Error( 'static_site_importer_classic_projection_binding_structure_invalid', 'Classic projection bindings must be structured records.' );
			}
		}
		ksort( $pages, SORT_STRING );
		ksort( $stylesheets, SORT_STRING );
		return array(
			'schema'             => 'static-site-importer/classic-theme-projection/v1',
			'pages'              => $pages,
			'chrome'             => $chrome,
			'chrome_source_path' => $chrome_source,
			'stylesheets'        => $stylesheets,
			'bindings'           => $projection['bindings'],
		);
	}

	/** Replace block-theme presentation writes but retain every resolved asset write. */
	public static function resolved_writes( array $resolved, array $classic_writes ): array {
		return array_merge( array_values( array_filter( $resolved['writes'] ?? array(), static fn( array $write ): bool => 'theme_asset' === ( $write['kind'] ?? '' ) ) ), $classic_writes ); }
	/** Rebuild only classic scaffold data payloads after provider substitutions. */
	public static function with_projection_writes( array $resolved, array $projection, string $theme_uri, string $name, array $artifact_provenance = array() ): array {
		$resolved['writes'] = self::resolved_writes( $resolved, self::writes( $projection, $resolved, $theme_uri, $name, $artifact_provenance ) );
		return $resolved; }

	/**
	 * Rebuild the classic writes that reference an uploaded asset. Content the
	 * importer appended to a prepared write stays after its rebuilt payload.
	 *
	 * @param array<string,mixed> $bound    Resolved projection with attachments bound.
	 * @param array<string,mixed> $prepared Resolved projection before media was uploaded.
	 */
	public static function with_attachment_writes( array $bound, array $prepared, array $projection, string $theme_uri, string $name, array $artifact_provenance = array() ): array {
		$before = array_column( self::writes( $projection, $prepared, $theme_uri, $name, $artifact_provenance ), null, 'target_path' );
		$after  = array_column( self::writes( $projection, $bound, $theme_uri, $name, $artifact_provenance ), null, 'target_path' );
		foreach ( $bound['writes'] as $index => $write ) {
			$target = (string) $write['target_path'];
			if ( isset( $after[ $target ] ) && $after[ $target ] !== $before[ $target ] ) {
				$data = $after[ $target ]['payload']['data'] . substr( (string) $write['payload']['data'], strlen( $before[ $target ]['payload']['data'] ) );
				$bound['writes'][ $index ]['payload']['data'] = $data;
				$bound['writes'][ $index ]['payload_hash']    = hash( 'sha256', $data );
			}
		}
		return $bound;
	}

	/** Apply provider output through exact source selectors before classic data writes. */
	public static function apply_runtime_bindings( array $projection, array $bindings ) {
		$result = self::transaction( $projection, $bindings, true );
		if ( is_wp_error( $result ) ) {
			return $result; }
		foreach ( $result as $identity => $html ) {
			if ( str_starts_with( $identity, 'chrome:' ) ) {
				$projection['chrome'][ substr( $identity, 7 ) ] = $html;
			} else {
				$projection['pages'][ $identity ]['html'] = $html; }
		}
		foreach ( $bindings as $binding ) {
			$id    = (string) ( $binding['reconciliation_identity'] ?? '' );
			$token = '<!--static-site-importer-binding:' . $id . '-->';
			foreach ( $projection['chrome'] ?? array() as $surface => $html ) {
				if ( is_string( $html ) && str_contains( $html, $token ) ) {
					$binding['surface'] = $surface;
				}
			} if ( ! isset( $binding['surface'] ) ) {
				$binding['surface'] = 'page';
			} $projection['bindings'][] = $binding; }
		return $projection;
	}

	/** Resolve all declared identities without mutating the projection. */
	public static function preflight_bindings( array $projection, array $bindings ) {
		$result = self::transaction( $projection, $bindings, false );
		return is_wp_error( $result ) ? $result : true;
	}

	/** Resolve claims against untouched source DOMs, including shared chrome. */
	public static function binding_ranges( array $projection, array $bindings ) {
		$documents = array();
		$positions = array();
		$ranges    = array();
		foreach ( $bindings as $binding ) {
			$match = self::binding_target( $projection, $binding, $documents );
			if ( is_wp_error( $match ) ) {
				return $match;
			}
			list( $identity, $target ) = $match;
			if ( ! isset( $positions[ $identity ] ) ) {
				$offset = 0;
				$walk   = static function ( DOMElement $element ) use ( &$walk, &$offset, &$positions, $identity ): void {
					$start = $offset++;
					foreach ( $element->childNodes as $child ) {
						if ( $child instanceof DOMElement ) {
							$walk( $child );
						}
					}
					$positions[ $identity ][ $element->getNodePath() ] = array(
						'start' => $start,
						'end'   => $offset,
					);
				};
				$walk( $documents[ $identity ]->getElementById( 'ssi-classic-root' ) );
			}
			$ranges[] = $binding + array( 'document' => $identity ) + $positions[ $identity ][ $target->getNodePath() ];
		}
		return $ranges;
	}

	/** Run the same ordered mutation transaction for preflight and final projection. */
	private static function transaction( array $projection, array $bindings, bool $apply_replacements ) {
		$documents = array();
		$targets   = array();
		foreach ( $bindings as $binding ) {
			if ( $apply_replacements && ( ! is_string( $binding['replacement_html'] ?? null ) || ! is_array( $binding['render'] ?? null ) ) ) {
				return new WP_Error( 'static_site_importer_classic_html_binding_invalid', 'Classic runtime binding is missing its exact source selector and adapter render contract.' );
			}
			$match = self::binding_target( $projection, $binding, $documents );
			if ( is_wp_error( $match ) ) {
				return $match;
			}
			list( $identity, $target ) = $match;
			$path                      = $target->getNodePath() . '/';
			foreach ( $targets[ $identity ] ?? array() as list( $other_path ) ) {
				if ( str_starts_with( $other_path, $path ) || str_starts_with( $path, $other_path ) ) {
					return new WP_Error( 'static_site_importer_classic_html_binding_overlap', 'Classic binding selectors may not claim equivalent or ancestor/descendant source nodes.' );
				}
			}
			$fragment = $documents[ $identity ]->createDocumentFragment();
			if ( ! $fragment->appendXML( $apply_replacements ? $binding['replacement_html'] : '<div data-static-site-importer-preflight="1" />' ) ) {
				return new WP_Error( 'static_site_importer_classic_html_binding_replacement_invalid', 'Classic runtime binding replacement is not valid fixed provider markup.' );
			}
			$targets[ $identity ][] = array( $path, $target, $fragment );
		}
		$output = array();
		foreach ( $targets as $source => $matches ) {
			foreach ( $matches as list( , $target, $fragment ) ) {
				$target->parentNode->replaceChild( $fragment, $target );
			}
			$output[ $source ] = self::root_html( $documents[ $source ] );
		}
		return $output;
	}

	/** Resolve one selector to exactly one source-owned target. */
	private static function binding_target( array $projection, array $binding, array &$documents ) {
		$source     = (string) ( $binding['source_path'] ?? '' );
		$surface    = (string) ( $binding['surface'] ?? '' );
		$selector   = $binding['selector'] ?? null;
		$occurrence = $binding['occurrence'] ?? null;
		if ( ! is_string( $selector ) || ! is_int( $occurrence ) || $occurrence < 1 ) {
			return new WP_Error( 'static_site_importer_classic_html_binding_invalid', 'Classic runtime binding is missing its exact source selector and adapter render contract.' );
		}
		$query = self::selector_xpath( $selector );
		if ( '' === $query ) {
			return new WP_Error( 'static_site_importer_classic_html_binding_selector_invalid', 'Classic runtime bindings require bounded source-owned selectors.' );
		}
		$candidates = '' === $surface ? array( 'page', 'header', 'footer' ) : array( $surface );
		$matches    = array();
		foreach ( $candidates as $candidate ) {
			$identity = 'page' === $candidate ? $source : 'chrome:' . $candidate;
			$html     = 'page' === $candidate ? (string) ( $projection['pages'][ $source ]['html'] ?? '' ) : (string) ( $projection['chrome'][ $candidate ] ?? '' );
			if ( '' === $html ) {
				continue;
			}
			$documents[ $identity ] ??= self::dom( $html );
			$root                     = $documents[ $identity ]->getElementById( 'ssi-classic-root' );
			$nodes                    = ( new DOMXPath( $documents[ $identity ] ) )->query( $query, $root );
			if ( false !== $nodes && $nodes->length === $occurrence ) {
				$matches[] = array( $identity, $nodes->item( $occurrence - 1 ) );
			}
		}
		if ( 1 !== count( $matches ) ) {
			return new WP_Error(
				'static_site_importer_classic_html_binding_cardinality_mismatch',
				'Classic runtime binding must resolve exactly one page or chrome surface.',
				array(
					'selector' => $selector,
					'surface'  => $surface,
				)
			);
		}
		list( $identity, $target ) = $matches[0];
		if ( ! $target instanceof DOMElement || $target === $documents[ $identity ]->getElementById( 'ssi-classic-root' ) || ! $target->parentNode ) {
			return new WP_Error( 'static_site_importer_classic_html_binding_reserved_target', 'Classic bindings may only replace source-owned descendants.' );
		}
		return $matches[0];
	}

	private static function dom( string $html ): DOMDocument {
		$dom      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<div id="ssi-classic-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $dom; }

	private static function selector_xpath( string $selector ): string {
		if ( preg_match( '/(?:ssi-classic-root|static-site-importer)/i', $selector ) ) {
			return ''; }
		$tokens = preg_split( '/\s*(>)\s*|\s+/', trim( $selector ), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( empty( $tokens ) ) {
			return ''; }
		$xpath = '';
		$child = false;
		foreach ( $tokens as $token ) {
			if ( '>' === $token ) {
				if ( $child ) {
					return '';
				} $child = true;
				continue; }
			if ( ! preg_match( '/^([a-z][a-z0-9-]*)?(?:#([A-Za-z][A-Za-z0-9_-]{0,79}))?(?:\.([A-Za-z][A-Za-z0-9_-]{0,79}))?(?::nth-child\(([1-9][0-9]*)\))?$/', $token, $m ) ) {
				return ''; }
			$xpath .= '' === $xpath ? './/*' : ( $child ? '/*' : '//*' );
			$child  = false;
			if ( '' !== ( $m[1] ?? '' ) ) {
				$xpath .= '[local-name()="' . $m[1] . '"]'; }
			if ( '' !== ( $m[2] ?? '' ) ) {
				$xpath .= '[@id="' . $m[2] . '"]'; }
			if ( '' !== ( $m[3] ?? '' ) ) {
				$xpath .= '[contains(concat(" ", normalize-space(@class), " "), " ' . $m[3] . ' ")]'; }
			if ( '' !== ( $m[4] ?? '' ) ) {
				$xpath .= '[count(preceding-sibling::*)=' . ( (int) $m[4] - 1 ) . ']'; }
		}
		return $child ? '' : $xpath;
	}

	/** Remove executable elements and attributes. URL/CSS checks operate on canonicalized values. */
	private static function sanitize_html( string $html ): string {
		$dom      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<div id="ssi-classic-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$elements = array();
		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			$elements[] = $element;
		}
		foreach ( $elements as $element ) {
			$tag = strtolower( $element->tagName );
			if ( in_array( $tag, array( 'script', 'iframe', 'object', 'embed', 'base', 'meta' ), true ) || self::unsafe_svg_animation( $tag ) || ( 'style' === $tag && ! self::safe_css( $element->textContent ) ) ) {
				$element->parentNode?->removeChild( $element );
				continue; }
			$attributes = array();
			foreach ( $element->attributes as $attribute ) {
				$attributes[] = $attribute;
			}
			foreach ( $attributes as $attribute ) {
				$name = strtolower( $attribute->name );
				if ( str_starts_with( $name, 'on' ) || 'srcdoc' === $name || ( 'style' === $name && ! self::safe_css( $attribute->value ) ) ) {
					$element->removeAttributeNode( $attribute );
					continue;
				} if ( in_array( $name, self::REWRITTEN_URL_ATTRIBUTES, true ) && ! self::safe_url( $attribute->value ) ) {
					$element->setAttribute( $attribute->name, '#' );
				} if ( 'srcset' === $name ) {
					$element->setAttribute( 'srcset', self::safe_srcset( $attribute->value ) ); }
			}
		}
		$html = self::root_html( $dom );
		// Artifact comments must never impersonate SSI-created structured slots.
		return (string) preg_replace( '/<!--\s*static-site-importer-binding:.*?-->/is', '', $html );
	}

	/** @return array<string,string> */
	private static function files( array $artifact ): array {
		$files = array();
		foreach ( $artifact['files'] ?? array() as $key => $file ) {
			if ( is_string( $file ) ) {
				$files[ (string) $key ] = $file;
				continue;
			} if ( ! is_array( $file ) || ! isset( $file['path'] ) ) {
				continue;
			} $content                       = isset( $file['content'] ) ? (string) $file['content'] : ( isset( $file['content_base64'] ) ? self::decode_base64_content( (string) $file['content_base64'] ) : '' );
			$files[ (string) $file['path'] ] = $content;
		} return $files; }
	private static function decode_base64_content( string $content ): string {
		$decoded = base64_decode( $content, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the explicit artifact content encoding after structural validation.
		return is_string( $decoded ) ? $decoded : '';
	}
	private static function valid_source_path( string $path ): bool {
		return '' !== $path && ! str_starts_with( $path, '/' ) && ! str_contains( $path, "\0" ) && array() === array_filter( explode( '/', $path ), static fn( string $segment ): bool => '' === $segment || '.' === $segment || '..' === $segment ); }
	private static function root_html( DOMDocument $dom ): string {
		$html = '';
		$root = $dom->getElementById( 'ssi-classic-root' );
		if ( ! $root instanceof DOMElement ) {
			return $html;
		}
		foreach ( $root->childNodes as $node ) {
			$html .= $dom->saveHTML( $node );
		} return $html; }
	private static function rewrite_urls( string $content, string $source, AssetReferenceCanonicalizer $assets, array $urls, array $routes ): string {
		$dom      = new DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<div id="ssi-classic-root">' . $content . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		foreach ( iterator_to_array( $dom->getElementsByTagName( '*' ) ) as $element ) {
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM property names.
			$tag = strtoupper( $element->tagName );
			if ( 'SCRIPT' === $tag ) {
				$element->parentNode?->removeChild( $element );
				continue;
			}
			// Remove these subtrees while libxml still treats their contents as enclosed.
			if ( in_array( $tag, self::FOREIGN_TEXT_TAGS, true ) ) {
				for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
					if ( in_array( strtolower( $ancestor->tagName ), array( 'svg', 'math' ), true ) ) {
						$element->parentNode?->removeChild( $element );
						continue 2;
					}
				}
			}
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			foreach ( self::REWRITTEN_URL_ATTRIBUTES as $attribute ) {
				if ( $element->hasAttribute( $attribute ) ) {
					$element->setAttribute( $attribute, self::replacement( $element->getAttribute( $attribute ), $source, $assets, $urls, $routes ) );
				}
			} if ( $element->hasAttribute( 'srcset' ) ) {
				$element->setAttribute( 'srcset', self::rewrite_srcset( $element->getAttribute( 'srcset' ), $source, $assets, $urls, $routes ) );
			} if ( $element->hasAttribute( 'style' ) ) {
				$element->setAttribute( 'style', self::rewrite_css( $element->getAttribute( 'style' ), $source, $assets, $urls ) );
			}
		}
		return self::sanitize_serialized_html( self::root_html( $dom ) );
	}

	/**
	 * Check the exact fragment the theme will render, without another libxml round trip.
	 *
	 * @param string $html The rewritten, serialized fragment.
	 */
	private static function sanitize_serialized_html( string $html ): string {
		$processor = WP_HTML_Processor::create_fragment( $html );
		if ( null === $processor ) {
			return '';
		}
		$url_attributes = array_merge( self::REWRITTEN_URL_ATTRIBUTES, self::OTHER_URL_ATTRIBUTES );
		while ( $processor->next_tag() ) {
			$tag          = $processor->get_tag();
			$foreign_text = in_array( $tag, self::FOREIGN_TEXT_TAGS, true ) && (
				'html' !== $processor->get_namespace() || array_intersect( array( 'SVG', 'MATH' ), $processor->get_breadcrumbs() )
			);
			if ( 'SCRIPT' === $tag || $foreign_text ) {
				// An unsafe subtree survived the DOM pass. Do not publish the fragment.
				return '';
			}
			foreach ( $processor->get_attribute_names_with_prefix( 'on' ) ?? array() as $name ) {
				$processor->remove_attribute( $name );
			}
			$processor->remove_attribute( 'srcdoc' );
			foreach ( $url_attributes as $name ) {
				$value = $processor->get_attribute( $name );
				if ( is_string( $value ) && ! self::safe_url( $value ) ) {
					$processor->remove_attribute( $name );
				}
			}
		}
		// Never publish a suffix that the processor did not inspect.
		return null === $processor->get_last_error() && ! $processor->paused_at_incomplete_token() ? $processor->get_updated_html() : '';
	}

	private static function replacement( string $url, string $source, AssetReferenceCanonicalizer $assets, array $urls, array $routes = array() ): string {
		if ( '' === $url || str_starts_with( $url, '#' ) || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $url ) ) {
			return $url;
		} $parts = preg_split( '/([?#].*)/', $url, 2, PREG_SPLIT_DELIM_CAPTURE );
		$path    = $parts[0] ?? '';
		$suffix  = $parts[1] ?? '';
		// Only declared plan assets receive destination URLs; unmatched values remain route candidates.
		$canonical = $assets->reference( $url, $source );
		if ( null !== $canonical ) {
			return WordPressSitePlanResolver::resolvePayload( $canonical, $urls );
		}
		$key = self::route_path( $path, trim( dirname( $source ), '/' ) );
		if ( null === $key ) {
			return '#';
		} return ( $routes[ $key ] ?? $url ) . ( isset( $routes[ $key ] ) ? $suffix : '' ); }
	/** Resolve a relative route reference without permitting traversal above root. */
	private static function route_path( string $path, string $dir ): ?string {
		$segments = str_starts_with( $path, '/' ) || '.' === $dir ? array() : array_filter( explode( '/', trim( $dir, '/' ) ), static fn( string $segment ): bool => '' !== $segment );
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			} if ( '..' === $segment ) {
				if ( empty( $segments ) ) {
					return null;
				} array_pop( $segments );
				continue;
			} $segments[] = $segment;
		} return implode( '/', $segments ); }
	private static function canonical_url( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5 ); for ( $i = 0; $i < 3; ++$i ) {
			$decoded = rawurldecode( $value );
			if ( $decoded === $value ) {
				break;
			} $value = $decoded;
		} $value = (string) preg_replace( '#/\*.*?\*/#s', '', $value );
		$value   = preg_replace_callback(
			'/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is',
			static function ( array $m ): string {
				return '' !== $m[1] ? html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5 ) : (string) $m[2];
			},
			$value
		) ?? '';
		return strtolower( preg_replace( '/[\x00-\x20\x7f]+/', '', $value ) ?? '' ); }
	private static function safe_url( string $url ): bool {
		return ! preg_match( '/^(?:javascript|vbscript|data:text\/html)/i', self::canonical_url( $url ) ); }
	private static function safe_srcset( string $srcset ): string {
		return implode( ', ', array_filter( array_map( static fn( array $candidate ): string => self::safe_url( $candidate['url'] ) ? trim( $candidate['url'] . ' ' . $candidate['descriptor'] ) : '', SrcsetParser::parse( $srcset ) ) ) ); }
	private static function rewrite_srcset( string $srcset, string $source, AssetReferenceCanonicalizer $assets, array $urls, array $routes ): string {
		return implode(
			', ',
			array_filter(
				array_map(
					static function ( array $candidate ) use ( $source, $assets, $urls, $routes ): string {
						return self::safe_url( $candidate['url'] ) ? self::replacement( $candidate['url'], $source, $assets, $urls, $routes ) . ( '' !== $candidate['descriptor'] ? ' ' . $candidate['descriptor'] : '' ) : '';
					},
					SrcsetParser::parse( $srcset )
				)
			)
		); }
	private static function safe_css( string $css ): bool {
		return ! preg_match( '/(?:expression\(|behavior\s*:|-moz-binding|@import|url\([^)]*(?:javascript|vbscript|data:text\/html))/', self::canonical_url( $css ) ); }
	/** Classic output supports static SVG only; SMIL may mutate URL-bearing attributes at runtime. */
	private static function unsafe_svg_animation( string $tag ): bool {
		return in_array( preg_replace( '/^.*:/', '', strtolower( $tag ) ) ?? '', array( 'animate', 'animatemotion', 'animatetransform', 'set', 'discard', 'mpath' ), true ); }
	private static function safe_stylesheet( string $css ): bool {
		return ! preg_match( '/(?:expression\(|behavior\s*:|-moz-binding|(?:@import|url\([^)]*)[^;)]*(?:javascript|vbscript|data:text\/html))/', self::canonical_url( $css ) ); }
	private static function rewrite_css( string $css, string $source, AssetReferenceCanonicalizer $assets, array $urls ): string {
		if ( ! self::safe_stylesheet( $css ) ) {
			return '';
		} $css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css   = (string) preg_replace( '/^[ \t]*(?:Theme Name|Theme URI|Description|Author|Author URI|Version|Template|Status|Tags|Text Domain|Domain Path|Requires at least|Requires PHP|Update URI)\s*:/im', '/* static-site-importer-theme-header-stripped */', $css );
		$css   = (string) preg_replace_callback(
			'/@import\s+(?:url\()?\s*(["\']?)([^\)"\';]+)\1\s*\)?\s*;/i',
			static function ( array $matches ) use ( $source, $assets, $urls ): string {
				$url = self::replacement( $matches[2], $source, $assets, $urls );
				return self::safe_url( $matches[2] ) && '#' !== $url ? '@import url("' . $url . '");' : '';
			},
			$css
		);
		return CssUrlRewriter::rewrite(
			$css,
			static function ( string $raw ) use ( $source, $assets, $urls ): string {
				$url = self::replacement( $raw, $source, $assets, $urls );
				return self::safe_url( $raw ) && '#' !== $url ? $url : '';
			}
		); }
	private static function binding_records( array $projection ): array {
		$records = array();
		foreach ( $projection['bindings'] ?? array() as $binding ) {
			$id      = is_array( $binding ) ? (string) ( $binding['reconciliation_identity'] ?? '' ) : '';
			$render  = is_array( $binding ) ? ( $binding['render'] ?? null ) : null;
			$source  = is_array( $binding ) ? (string) ( $binding['source_path'] ?? '' ) : '';
			$surface = is_array( $binding ) ? (string) ( $binding['surface'] ?? 'page' ) : 'page';
			$content = 'page' === $surface ? ( $projection['pages'][ $source ]['html'] ?? '' ) : ( $projection['chrome'][ $surface ] ?? '' );
			if ( preg_match( '/^[a-f0-9]{64}$/', $id ) && is_array( $render ) && in_array( $render['kind'] ?? null, array( 'shortcode', 'blocks' ), true ) && is_string( $render['content'] ?? null ) && is_string( $content ) ) {
				$records[ $id ] = array(
					'kind'        => $render['kind'],
					'content'     => $render['content'],
					'source_path' => $source,
					'surface'     => $surface,
					'page_hash'   => hash( 'sha256', $content ),
				);
			}
		} ksort( $records, SORT_STRING );
		return $records; }
}
