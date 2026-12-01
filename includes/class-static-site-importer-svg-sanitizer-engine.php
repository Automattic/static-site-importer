<?php
/**
 * Whitespace-preserving enshrined/svg-sanitize engine.
 *
 * Loaded only by Static_Site_Importer_Svg_Sanitizer once the library is available.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

/**
 * The library sanitizer, serializing without reformatting.
 *
 * The library drops whitespace-only text and pretty-prints its output. Inside
 * SVG `text` both change what is painted (`<tspan>A</tspan><tspan>B</tspan>`
 * would render as "A B"), so imported artwork keeps its whitespace exactly.
 */
final class Static_Site_Importer_Svg_Sanitizer_Engine extends \enshrined\svgSanitize\Sanitizer {

	/**
	 * Also keep SMIL `from` and `to`.
	 *
	 * The library already keeps `values` and `by`, which carry the same
	 * animation values, and guards all four the same way: it removes any
	 * `attributeName` that targets a link and any value with a script scheme.
	 * Without `from`/`to` an animated spinner loses its motion.
	 */
	public function __construct() {
		parent::__construct();
		$this->allowedAttrs = array_values( array_unique( array_merge( $this->allowedAttrs, array( 'from', 'to' ) ) ) );
	}

	/** Set up the document without dropping or adding whitespace. */
	protected function resetInternal() {
		parent::resetInternal();
		$this->xmlDocument->preserveWhiteSpace = true;
		$this->xmlDocument->formatOutput       = false;
	}
}
