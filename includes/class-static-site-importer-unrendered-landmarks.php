<?php
/**
 * Header and footer landmarks a capture saw unrendered at rest.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

/**
 * Reads, from a capture's box-tree evidence, which `<header>` and `<footer>`
 * elements of each source document render no box at the resting state: the
 * element or an ancestor has `display: none` in every captured viewport (an
 * app view or panel a script reveals later). The block theme scorecard does
 * not count such a landmark as a page-owned site header or footer.
 *
 * Blocks Engine removes capture node ids from block markup, so a landmark is
 * named by its text fingerprint, which the scorecard computes the same way
 * from the imported block. Evidence that is missing, stale (its digest names
 * other document bytes) or malformed yields nothing, so the landmark counts.
 */
final class Static_Site_Importer_Unrendered_Landmarks {

	/** Landmark elements this evidence covers. */
	private const AREAS = array( 'header', 'footer' );

	/** Elements whose text a block conversion does not carry. */
	private const TEXTLESS = array( 'script', 'style', 'template', 'noscript' );

	/**
	 * Unrendered landmarks per source document.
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
			$found = self::document_landmarks( $html, $tree );
			if ( $found ) {
				$landmarks[ $source ] = $found;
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
	 * Landmarks of one document that render no box in any captured viewport.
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
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$attribute = BoxTree::NODE_ATTRIBUTE;
		$landmarks = array();
		foreach ( self::AREAS as $area ) {
			foreach ( $document->getElementsByTagName( $area ) as $element ) {
				$node_id = $element->getAttribute( $attribute );
				if ( '' === $node_id ) {
					continue;
				}
				$hidden = array();
				for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
					foreach ( $viewports as $viewport ) {
						if ( 'none' === ( $nodes[ $node->getAttribute( $attribute ) ]['viewports'][ $viewport ]['used_styles']['display'] ?? null ) ) {
							$hidden[ $viewport ] = true;
						}
					}
				}
				$fingerprint = self::text_fingerprint( self::text( $element ) );
				if ( count( $hidden ) === count( $viewports ) && '' !== $fingerprint ) {
					$landmarks[ $area . ':' . $fingerprint ] = array(
						'area'             => $area,
						'node_id'          => $node_id,
						'text_fingerprint' => $fingerprint,
					);
				}
			}
		}
		return array_values( $landmarks );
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
