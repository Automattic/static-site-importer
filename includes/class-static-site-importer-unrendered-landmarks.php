<?php
/**
 * Header and footer landmarks and buttons a capture saw unrendered at rest.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

/**
 * Reads, from a capture's box-tree evidence, which `<header>` and `<footer>`
 * elements of each source document render no box at the resting state: the
 * element or an ancestor has `display: none` in every captured viewport (an
 * app view or panel a script reveals later). The block theme scorecard does
 * not count such a landmark as a page-owned site header or footer.
 *
 * It reads the links and buttons that render no box the same way, as area
 * `button`: either element may import as core/button, and the scorecard
 * expects no button style for one that never paints. A label some rendered
 * link or button of the document shares is not evidence, since text cannot
 * tell the two apart.
 *
 * A capture may store a box tree for only some of its pages. In a document
 * without one, a link or button counts as unrendered when the document's own
 * stylesheets prove it: an unconditional `display:none!important` selects it
 * or an ancestor, and no other important rule could show it.
 *
 * Blocks Engine removes capture node ids from block markup, so a landmark is
 * named by its text fingerprint, which the scorecard computes the same way
 * from the imported block. Evidence that is missing, stale (its digest names
 * other document bytes) or malformed yields nothing, so the landmark counts.
 */
final class Static_Site_Importer_Unrendered_Landmarks {

	/** Elements this evidence covers, by the area they report. */
	private const AREAS = array(
		'header' => 'header',
		'footer' => 'footer',
		'a'      => 'button',
		'button' => 'button',
	);

	/** Elements whose text a block conversion does not carry. */
	private const TEXTLESS = array( 'script', 'style', 'template', 'noscript' );

	/** Stylesheet bytes read per document without a box tree. */
	private const MAX_CSS_BYTES = 4194304;

	/**
	 * Unrendered landmarks and buttons per source document.
	 *
	 * @param array<string,mixed> $artifact Website artifact.
	 * @param object|null         $reader   Payload reader for reference-backed files.
	 * @return array<string,list<array{area:string,node_id:string,text_fingerprint:string}>> Keyed by source path.
	 */
	public static function from_artifact( array $artifact, ?object $reader = null ): array {
		if ( ! class_exists( BoxTree::class ) || ! class_exists( 'DOMDocument' ) ) {
			return array();
		}
		if ( ! class_exists( 'Static_Site_Importer_Content_Policy' ) ) {
			require_once __DIR__ . '/class-static-site-importer-content-policy.php';
		}
		$files = array();
		foreach ( is_array( $artifact['files'] ?? null ) ? $artifact['files'] : array() as $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) ) {
				$files[ $file['path'] ] = $file;
			}
		}
		$landmarks = array();
		$observed  = array();
		foreach ( $files as $path => $file ) {
			if ( ! BoxTree::isSidecarPath( $path ) ) {
				continue;
			}
			$bytes  = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
			$tree   = is_string( $bytes ) && strlen( $bytes ) <= BoxTree::MAX_BYTES ? BoxTree::read( json_decode( $bytes, true ) ) : null;
			$source = is_array( $tree ) && is_string( $tree['source_path'] ?? null ) ? $tree['source_path'] : '';
			$html   = isset( $files[ $source ] ) ? Static_Site_Importer_Content_Policy::file_bytes( $files[ $source ], $reader ) : null;
			if ( ! is_string( $html ) || ! self::bound( $tree, $files[ $source ], $html ) ) {
				continue;
			}
			$observed[ $source ] = true;
			$found               = self::document_landmarks( $html, $tree );
			if ( $found ) {
				$landmarks[ $source ] = $found;
			}
		}
		foreach ( array_diff_key( $files, $observed ) as $path => $file ) {
			if ( 1 !== preg_match( '/\.html?$/i', $path ) ) {
				continue;
			}
			$html  = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader );
			$found = is_string( $html ) ? self::buttons_hidden_by_css( $html, $path, $files, $reader ) : array();
			if ( $found ) {
				$landmarks[ $path ] = $found;
			}
		}
		ksort( $landmarks );
		return $landmarks;
	}

	/**
	 * Fingerprint of text as rendered: whitespace removed, since a block
	 * conversion collapses the whitespace between elements. Empty text has no
	 * fingerprint.
	 */
	public static function text_fingerprint( string $text ): string {
		$text = (string) preg_replace( '/\s+/u', '', $text );
		return '' === $text ? '' : hash( 'sha256', $text );
	}

	/**
	 * Whether the sidecar observed these document bytes: its `source_hash`
	 * names them, their scriptless digest, or the intake digest the artifact
	 * file declares.
	 *
	 * @param array<string,mixed> $tree Box tree.
	 * @param array<string,mixed> $file Source document file.
	 * @param string              $html Source document bytes.
	 */
	private static function bound( array $tree, array $file, string $html ): bool {
		$digests = array(
			'source_hash'                => array( hash( 'sha256', $html ), $file[ BoxTree::INTAKE_HASH_FIELD ] ?? null ),
			BoxTree::SCRIPTLESS_HASH_KEY => array( BoxTree::scriptlessHash( $html ), $file[ BoxTree::INTAKE_SCRIPTLESS_HASH_FIELD ] ?? null ),
		);
		foreach ( $digests as $key => $candidates ) {
			$observed = is_string( $tree[ $key ] ?? null ) ? strtolower( $tree[ $key ] ) : '';
			foreach ( $candidates as $candidate ) {
				if ( '' !== $observed && is_string( $candidate ) && hash_equals( strtolower( $candidate ), $observed ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Landmarks and buttons of one document that render no box in any captured viewport.
	 *
	 * @param string              $html Source document.
	 * @param array<string,mixed> $tree Box tree bound to it.
	 * @return list<array{area:string,node_id:string,text_fingerprint:string}>
	 */
	private static function document_landmarks( string $html, array $tree ): array {
		$viewports = array_keys( is_array( $tree['viewports'] ?? null ) ? $tree['viewports'] : array() );
		$nodes     = is_array( $tree['nodes'] ?? null ) ? $tree['nodes'] : array();
		if ( ! $viewports || ! $nodes ) {
			return array();
		}
		$document  = self::document( $html );
		$attribute = BoxTree::NODE_ATTRIBUTE;
		$landmarks = array();
		$rendered  = array();
		foreach ( self::AREAS as $tag => $area ) {
			foreach ( $document->getElementsByTagName( $tag ) as $element ) {
				$node_id = $element->getAttribute( $attribute );
				$hidden  = array();
				for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
					foreach ( $viewports as $viewport ) {
						if ( 'none' === ( $nodes[ $node->getAttribute( $attribute ) ]['viewports'][ $viewport ]['used_styles']['display'] ?? null ) ) {
							$hidden[ $viewport ] = true;
						}
					}
				}
				$fingerprint = self::text_fingerprint( self::text( $element ) );
				if ( '' === $node_id || count( $hidden ) !== count( $viewports ) ) {
					$rendered[ $area . ':' . $fingerprint ] = 'button' === $area;
				} elseif ( '' !== $fingerprint ) {
					$landmarks[ $area . ':' . $fingerprint ] = array(
						'area'             => $area,
						'node_id'          => $node_id,
						'text_fingerprint' => $fingerprint,
					);
				}
			}
		}
		return array_values( array_diff_key( $landmarks, array_filter( $rendered ) ) );
	}

	/**
	 * Links and buttons a document's own stylesheets hide at every width.
	 *
	 * An important declaration loses only to another important one, so no
	 * specificity or order is compared: any other important `display` (or
	 * `all`) that could reach the hidden element, under any condition or
	 * state, withdraws the proof. So does CSS this artifact does not hold.
	 *
	 * @param string                            $html   Source document.
	 * @param string                            $path   Its artifact path.
	 * @param array<string,array<string,mixed>> $files  Artifact files by path.
	 * @param object|null                       $reader Payload reader for reference-backed files.
	 * @return list<array{area:string,node_id:string,text_fingerprint:string}>
	 */
	private static function buttons_hidden_by_css( string $html, string $path, array $files, ?object $reader ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		$document = self::document( $html );
		$sheets   = self::stylesheets( $document, $path, $files, $reader );
		$bytes    = array_sum( array_map( 'strlen', array_column( $sheets ?? array(), 'content' ) ) );
		if ( ! $sheets || $bytes > self::MAX_CSS_BYTES ) {
			return array();
		}
		$analysis = ( new CssRuleAnalyzer() )->analyze( $sheets, '', array( 'display', 'all' ), self::MAX_CSS_BYTES, PHP_INT_MAX, PHP_INT_MAX, 16 );
		if ( $analysis['diagnostics'] ) {
			return array();
		}
		$hiding  = array();
		$showing = array();
		foreach ( $analysis['rules'] as $rule ) {
			$value = self::important_display( $rule['declarations'] );
			if ( null === $value || null !== CssSelectorMatcher::pseudoElementHost( $rule['selector'] ) ) {
				continue;
			}
			if ( 'none' !== $value ) {
				if ( ! $rule['parsed_selector']['supported'] ) {
					return array();
				}
				$showing[] = $rule['parsed_selector'];
			} elseif ( null === $rule['condition'] ) {
				$hiding[] = $rule['parsed_selector'];
			}
		}
		$buttons  = array();
		$rendered = array();
		$hides    = array();
		foreach ( $hiding ? array( 'a', 'button' ) : array() as $tag ) {
			foreach ( $document->getElementsByTagName( $tag ) as $element ) {
				$hidden = false;
				for ( $node = $element; ! $hidden && $node instanceof DOMElement; $node = $node->parentNode ) {
					$key    = $node->getNodePath();
					$hidden = $hides[ $key ] ??= self::matches_any( $node, $hiding, false ) && ! self::matches_any( $node, $showing, true )
						&& in_array( self::important_display( CssRuleAnalyzer::declarationList( $node->getAttribute( 'style' ) ) ), array( null, 'none' ), true );
				}
				$fingerprint = self::text_fingerprint( self::text( $element ) );
				if ( ! $hidden ) {
					$rendered[ $fingerprint ] = true;
				} elseif ( '' !== $fingerprint ) {
					$buttons[ $fingerprint ] = array(
						'area'             => 'button',
						'node_id'          => $element->getAttribute( BoxTree::NODE_ATTRIBUTE ),
						'text_fingerprint' => $fingerprint,
					);
				}
			}
		}
		return array_values( array_diff_key( $buttons, $rendered ) );
	}

	/**
	 * A document's stylesheets, or null when one is not in the artifact or
	 * imports another.
	 *
	 * @param DOMDocument                       $document Source document.
	 * @param string                            $path     Its artifact path.
	 * @param array<string,array<string,mixed>> $files    Artifact files by path.
	 * @param object|null                       $reader   Payload reader for reference-backed files.
	 * @return list<array{content:string,media:string}>|null
	 */
	private static function stylesheets( DOMDocument $document, string $path, array $files, ?object $reader ): ?array {
		if ( ! class_exists( 'Static_Site_Importer_Stylesheet_Diagnostics' ) ) {
			require_once __DIR__ . '/class-static-site-importer-stylesheet-diagnostics.php';
		}
		if ( $document->getElementsByTagName( 'base' )->length ) {
			return null;
		}
		$sheets = array();
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			if ( ! in_array( $element->tagName, array( 'style', 'link' ), true ) ) {
				continue;
			}
			// A template's stylesheet never applies; a noscript one applies
			// only in a browser without scripts.
			$inert = array();
			for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
				$inert[ $node->tagName ] = true;
			}
			if ( isset( $inert['template'] ) ) {
				continue;
			}
			if ( 'style' === $element->tagName ) {
				$css = $element->textContent;
			} else {
				if ( 1 !== preg_match( '/(?:^|\s)stylesheet(?:\s|$)/i', $element->getAttribute( 'rel' ) ) ) {
					continue;
				}
				$href = explode( '#', explode( '?', trim( $element->getAttribute( 'href' ) ), 2 )[0], 2 )[0];
				if ( '' === $href || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//)#i', $href ) ) {
					return null;
				}
				$target = Static_Site_Importer_Stylesheet_Diagnostics::artifact_relative_path( $path, $href );
				$file   = $files[ $target ] ?? $files[ explode( '/', $path )[0] . '/' . $target ] ?? null;
				$css    = null === $file ? null : Static_Site_Importer_Content_Policy::file_bytes( $file, $reader );
			}
			if ( ! is_string( $css ) || false !== stripos( $css, '@import' ) ) {
				return null;
			}
			$sheets[] = array(
				'content' => $css,
				'media'   => isset( $inert['noscript'] ) ? 'not all' : $element->getAttribute( 'media' ),
			);
		}
		return $sheets;
	}

	/**
	 * The important `display` a declaration list sets: its value, `all` when
	 * an important `all` resets it, or null.
	 *
	 * @param list<array{name:string,value:string}> $declarations Declarations.
	 */
	private static function important_display( array $declarations ): ?string {
		$display = null;
		foreach ( $declarations as $declaration ) {
			if ( in_array( $declaration['name'], array( 'display', 'all' ), true ) && preg_match( '/^(.*?)\s*!\s*important$/is', trim( $declaration['value'] ), $match ) ) {
				$display = 'all' === $declaration['name'] ? 'all' : strtolower( $match[1] );
			}
		}
		return $display;
	}

	/**
	 * Whether any selector matches. `$could` also counts one that matches only
	 * in a state such as hover, or that cannot be decided.
	 *
	 * @param DOMElement                $element   Element to match.
	 * @param list<array<string,mixed>> $selectors Parsed selectors.
	 * @param bool                      $could     Whether a possible match counts.
	 */
	private static function matches_any( DOMElement $element, array $selectors, bool $could ): bool {
		foreach ( $selectors as $selector ) {
			$match = CssSelectorMatcher::matches( $element, $selector, $could );
			if ( $match['matches'] || ( $could && ! $match['supported'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse a source document.
	 *
	 * @param string $html Source document.
	 */
	private static function document( string $html ): DOMDocument {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $document;
	}

	/** Text a block conversion keeps: no script, style or template text. */
	private static function text( DOMNode $node ): string {
		if ( XML_TEXT_NODE === $node->nodeType || XML_CDATA_SECTION_NODE === $node->nodeType ) {
			return (string) $node->nodeValue;
		}
		if ( $node instanceof DOMElement && in_array( strtolower( $node->tagName ), self::TEXTLESS, true ) ) {
			return '';
		}
		$text = '';
		foreach ( $node->childNodes as $child ) {
			$text .= self::text( $child );
		}
		return $text;
	}
}
