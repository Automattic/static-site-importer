<?php
/**
 * SVG sanitization for imported artwork.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

/**
 * Reduces untrusted SVG to inert artwork before it is published on the site origin.
 *
 * An SVG document is an active document: opened directly, its script, event
 * handlers, script-scheme links and HTML islands run with the site's origin.
 * Imported SVG keeps its shapes, paints, gradients, masks and internal
 * references, and loses everything that can run or fetch: `script`,
 * `foreignObject` and other non-SVG elements, `on*` attributes, script-scheme
 * and remote references, DTDs, comments and processing instructions.
 *
 * sanitize() returns a canonical XML serialization of the root element with
 * CDATA written as escaped text, so sanitizing it again yields the same bytes
 * and an HTML parser reading it inline sees the same tree an XML parser does.
 * inert_document() is for standalone `.svg` files: a document the sanitizer
 * leaves unchanged keeps its exact bytes, so its digest still matches capture
 * records and plan hashes; any other document is replaced by its sanitization.
 *
 * Sanitization uses enshrined/svg-sanitize. When that library is not loadable
 * the result is null, so callers fail closed and never publish unsanitized SVG.
 */
final class Static_Site_Importer_Svg_Sanitizer {

	/** Reason code when the sanitizer library is not loadable in this runtime. */
	public const UNAVAILABLE = 'svg_sanitizer_unavailable';

	/** Reason code when an SVG cannot be parsed into inert artwork. */
	public const UNSANITIZABLE = 'svg_unsanitizable';

	private const SANITIZER_CLASS = 'enshrined\\svgSanitize\\Sanitizer';

	private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

	private const TEXT_ATTRIBUTES = array( 'font-family', 'font-size', 'font-weight', 'font-style', 'font-stretch', 'font-variant', 'letter-spacing', 'text-anchor' );
	private const IMAGE_BOX       = array( 'x', 'y', 'width', 'height' );

	/** Element-specific additions shared by KSES and the standalone cleaner. */
	public const DRAWING_ATTRIBUTES = array(
		'g'        => self::TEXT_ATTRIBUTES,
		'text'     => array( ...self::TEXT_ATTRIBUTES, 'transform', 'stroke', 'stroke-width', 'paint-order' ),
		'tspan'    => array( ...self::TEXT_ATTRIBUTES, 'transform' ),
		'textpath' => array( 'href', 'xlink:href', 'startoffset', 'text-anchor' ),
		'use'      => array( 'href', 'xlink:href', ...self::IMAGE_BOX, 'transform' ),
		'image'    => array( 'href', 'xlink:href', ...self::IMAGE_BOX, 'preserveaspectratio' ),
	);

	/** Base64 raster types, not active document formats. */
	public const RASTER_DATA_URL = '~\\Adata:image/(?:avif|gif|jpe?g|png|webp);base64,[a-z0-9+/=]+\\z~i';

	/** Origin-relative or document-relative raster paths, never a scheme or authority. */
	public const LOCAL_RASTER_URL = '#\A/?[a-z0-9_.%+@,~-][a-z0-9_./%+@,~-]*\.(?:avif|gif|jpe?g|png|webp)(?:\?[^\x00-\x20\x7f]*)?\z#i';

	/** Whether a path or MIME type names an SVG document. */
	public static function is_svg( string $path, string $mime_type = '' ): bool {
		$mime = strtolower( trim( explode( ';', $mime_type, 2 )[0] ) );
		return 'image/svg+xml' === $mime || 'svg' === strtolower( pathinfo( (string) preg_replace( '/[?#].*$/', '', $path ), PATHINFO_EXTENSION ) );
	}

	/** Whether the sanitizer library can be loaded. */
	public static function available(): bool {
		if ( ! class_exists( 'DOMDocument' ) || ! function_exists( 'libxml_use_internal_errors' ) ) {
			return false;
		}
		if ( self::sanitizer_loaded() ) {
			return true;
		}
		$root     = dirname( __DIR__ );
		$autoload = $root . '/vendor/autoload.php';
		if ( is_readable( $autoload ) ) {
			require_once $autoload;
		}
		if ( self::sanitizer_loaded() ) {
			return true;
		}
		// Runtime packages that ship the library without Composer's autoloader.
		$source = $root . '/vendor/enshrined/svg-sanitize/src/';
		if ( ! is_dir( $source ) ) {
			return false;
		}
		spl_autoload_register(
			static function ( string $class_name ) use ( $source ): void {
				$prefix = 'enshrined\\svgSanitize\\';
				if ( ! str_starts_with( $class_name, $prefix ) ) {
					return;
				}
				$file = $source . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
		return self::sanitizer_loaded();
	}

	/**
	 * Sanitize SVG bytes.
	 *
	 * Remote references are removed from imported source SVG. Bytes the
	 * compiler already resolved (a theme write whose `url()` names the site's
	 * own font or image) are checked with `$remove_remote` false: everything
	 * that can run is still removed, only fetches of resolved URLs stay.
	 * The narrower <image> href policy applies in both modes.
	 *
	 * @param string $svg           Untrusted SVG document or inline SVG fragment.
	 * @param bool   $remove_remote Whether remote references are removed too.
	 * @return array{svg:?string,reason_code:string,removed:bool} Sanitized markup (null when it cannot be
	 *         made safe, with the reason), and whether any active or unsafe content was removed.
	 */
	public static function sanitize( string $svg, bool $remove_remote = true ): array {
		if ( ! self::available() ) {
			return array(
				'svg'         => null,
				'reason_code' => self::UNAVAILABLE,
				'removed'     => false,
			);
		}
		$unsanitizable = array(
			'svg'         => null,
			'reason_code' => self::UNSANITIZABLE,
			'removed'     => false,
		);
		if ( ! class_exists( 'Static_Site_Importer_Svg_Sanitizer_Engine', false ) ) {
			require_once __DIR__ . '/class-static-site-importer-svg-sanitizer-engine.php';
		}
		$sanitizer = new Static_Site_Importer_Svg_Sanitizer_Engine();
		$sanitizer->removeRemoteReferences( $remove_remote );
		$previous = libxml_use_internal_errors( true );
		try {
			$clean = $sanitizer->sanitize( $svg );
			if ( ! is_string( $clean ) || '' === trim( $clean ) ) {
				return $unsanitizable;
			}
			// Comments carry no artwork and run nothing; dropping one is not a removal worth reporting.
			$removed  = array() !== array_filter( $sanitizer->getXmlIssues(), static fn( mixed $issue ): bool => ! is_array( $issue ) || ! str_contains( (string) ( $issue['message'] ?? '' ), "'#comment'" ) );
			$document = new DOMDocument();
			if ( ! $document->loadXML( $clean, LIBXML_NONET ) || ! $document->documentElement instanceof DOMElement ) {
				return $unsanitizable;
			}
			$root = $document->documentElement;
			if ( 'svg' !== $root->localName || ! in_array( (string) $root->namespaceURI, array( '', self::SVG_NAMESPACE ), true ) ) {
				return $unsanitizable;
			}
			$removed = self::strip_residue( $root ) || $removed;
			$output  = $document->saveXML( $root );
			if ( ! is_string( $output ) || '' === $output ) {
				return $unsanitizable;
			}
			return array(
				'svg'         => $output,
				'reason_code' => '',
				'removed'     => $removed,
			);
		} catch ( Throwable ) {
			return $unsanitizable;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	/**
	 * Inert bytes for a standalone SVG file.
	 *
	 * The source bytes are kept when their element tree is exactly the
	 * sanitized tree (ignoring only comments and serialization details such as
	 * attribute quoting, CDATA and an XML declaration); otherwise the sanitized
	 * serialization replaces them.
	 *
	 * @param string $svg           Untrusted SVG document.
	 * @param bool   $remove_remote Whether remote references are removed too (see sanitize()).
	 * @return array{svg:?string,reason_code:string,changed:bool}
	 */
	public static function inert_document( string $svg, bool $remove_remote = true ): array {
		$result = self::sanitize( $svg, $remove_remote );
		if ( null === $result['svg'] ) {
			return array(
				'svg'         => null,
				'reason_code' => $result['reason_code'],
				'changed'     => false,
			);
		}
		$same = ! $result['removed'] && self::equivalent( $svg, $result['svg'] );
		return array(
			'svg'         => $same ? $svg : $result['svg'],
			'reason_code' => '',
			'changed'     => ! $same,
		);
	}

	/** Whether a source document has exactly the sanitized element tree and nothing outside its root but comments or a plain DOCTYPE. */
	private static function equivalent( string $source, string $sanitized ): bool {
		$previous = libxml_use_internal_errors( true );
		try {
			$original = new DOMDocument();
			$clean    = new DOMDocument();
			if ( ! $original->loadXML( $source, LIBXML_NONET ) || ! $clean->loadXML( $sanitized, LIBXML_NONET ) || ! $original->documentElement instanceof DOMElement || ! $clean->documentElement instanceof DOMElement ) {
				return false;
			}
			foreach ( $original->childNodes as $node ) {
				if ( $node instanceof DOMDocumentType ) {
					if ( '' !== trim( (string) $node->internalSubset ) || $node->entities->length > 0 || $node->notations->length > 0 ) {
						return false;
					}
				} elseif ( ! $node instanceof DOMComment && $node !== $original->documentElement ) {
					return false;
				}
			}
			$left  = $original->documentElement->C14N( false, false );
			$right = $clean->documentElement->C14N( false, false );
			return is_string( $left ) && '' !== $left && $left === $right;
		} catch ( Throwable ) {
			return false;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	/**
	 * Sanitized SVG bytes, or null when they cannot be made safe.
	 *
	 * @param string $svg Untrusted SVG.
	 */
	public static function sanitized( string $svg ): ?string {
		return self::sanitize( $svg )['svg'];
	}

	/**
	 * Whether the sanitizer library class is loaded.
	 *
	 * @phpstan-impure Loading the autoloader changes the answer.
	 */
	private static function sanitizer_loaded(): bool {
		return class_exists( self::SANITIZER_CLASS );
	}

	/**
	 * Nodes matching an XPath query, or none when the query is invalid.
	 *
	 * @return list<DOMNode>
	 */
	private static function query_nodes( DOMXPath $xpath, string $query ): array {
		$nodes = $xpath->query( $query );
		if ( false === $nodes ) {
			return array();
		}
		$list = array();
		foreach ( $nodes as $node ) {
			if ( $node instanceof DOMNode ) {
				$list[] = $node;
			}
		}
		return $list;
	}

	/**
	 * Remove what the library keeps but published artwork never needs.
	 *
	 * Comments and processing instructions carry no artwork, and CDATA is
	 * rewritten as text so its content is escaped on serialization. Any
	 * `script` or `foreignObject`, event handler or script-scheme link that
	 * reaches this point is removed as well.
	 *
	 * @return bool Whether anything active was removed.
	 */
	private static function strip_residue( DOMElement $root ): bool {
		$removed = false;
		$xpath   = new DOMXPath( $root->ownerDocument );
		foreach ( self::query_nodes( $xpath, '//comment() | //processing-instruction()' ) as $node ) {
			$node->parentNode?->removeChild( $node );
		}
		foreach ( self::query_nodes( $xpath, '//text()' ) as $node ) {
			if ( $node instanceof DOMCdataSection ) {
				$node->parentNode?->replaceChild( $root->ownerDocument->createTextNode( $node->data ), $node );
			}
		}
		// The library has already cleaned the tree and checked the <use> graph.
		// Resolve against surviving IDs, not IDs on nodes it stripped.
		$ids = array();
		foreach ( self::query_nodes( $xpath, '//*[@id]' ) as $node ) {
			if ( $node instanceof DOMElement ) {
				$ids[ $node->getAttribute( 'id' ) ] = true;
			}
		}
		foreach ( self::query_nodes( $xpath, '//*' ) as $element ) {
			if ( ! $element instanceof DOMElement ) {
				continue;
			}
			$name = strtolower( $element->localName );
			if ( in_array( $name, array( 'script', 'foreignobject', 'iframe', 'embed', 'object' ), true ) ) {
				$element->parentNode?->removeChild( $element );
				$removed = true;
				continue;
			}
			foreach ( iterator_to_array( $element->attributes ) as $attribute ) {
				$attribute_name = strtolower( $attribute->localName );
				$value          = strtolower( (string) preg_replace( '/[\x00-\x20]+/', '', html_entity_decode( $attribute->value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				if ( 'href' === $attribute_name && in_array( $name, array( 'use', 'textpath' ), true ) ) {
					$target = \enshrined\svgSanitize\Helper::extractIdReferenceFromHref( $attribute->value );
					if ( null === $target || ! isset( $ids[ $target ] ) ) {
						$removed = true;
						if ( 'use' === $name && 'href' === $attribute->nodeName ) {
							// Dropping only href could activate an xlink:href fallback
							// that the library's <use> graph did not measure.
							$element->parentNode?->removeChild( $element );
							break;
						}
						$element->removeAttributeNode( $attribute );
						continue;
					}
				}
				if ( str_starts_with( $attribute_name, 'on' ) || ( in_array( $attribute_name, array( 'href', 'src', 'action', 'formaction' ), true ) && 1 === preg_match( '/^(?:javascript:|vbscript:|data:(?!image\/(?:png|jpe?g|gif|webp|avif);))/', $value ) ) ) {
					$element->removeAttributeNode( $attribute );
					$removed = true;
				}
			}
		}
		return $removed;
	}
}
