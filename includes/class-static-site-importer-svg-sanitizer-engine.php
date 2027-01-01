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
	 * Also keep SMIL `from` and `to`, and the `feDropShadow` filter effect.
	 *
	 * The library already keeps `values` and `by`, which carry the same
	 * animation values, and guards all four the same way: it removes any
	 * `attributeName` that targets a link and any value with a script scheme.
	 * Without `from`/`to` an animated spinner loses its motion.
	 *
	 * The library keeps every other effect a drop shadow is made of (`feFlood`,
	 * `feOffset`, `feGaussianBlur`, `feMerge`) and already allows the attributes
	 * `feDropShadow` shares with them, checked like any other attribute. The
	 * element takes no reference, so it can neither fetch nor run anything.
	 * Without it the filter is left empty, and a shape with an empty filter is
	 * not painted. `feImage`, which fetches, stays out.
	 *
	 * `startOffset` is a length: where text on a curve begins. Without it,
	 * centred text starts before the curve does and its first letters are lost.
	 */
	public function __construct() {
		parent::__construct();
		$this->allowedAttrs = array_values( array_unique( array_merge( $this->allowedAttrs, array( 'from', 'to', 'startoffset' ) ) ) );
		$this->allowedTags  = array_values( array_unique( array_merge( $this->allowedTags, array( 'fedropshadow' ) ) ) );
	}

	/** Set up the document without dropping or adding whitespace. */
	protected function resetInternal() {
		parent::resetInternal();
		$this->xmlDocument->preserveWhiteSpace = true;
		$this->xmlDocument->formatOutput       = false;
	}
}
