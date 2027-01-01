<?php
/**
 * Reads the design's HTML.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads tags, and where each of them stands. */
final class Imported_Design_Tags extends WP_HTML_Tag_Processor {

	/** @return array{0:int,1:int} The tag's first byte and the first one after it. */
	public function place(): array {
		$this->set_bookmark( 'here' );
		$here = $this->bookmarks['here'];
		return array( $here->start, $here->start + $here->length );
	}
}
