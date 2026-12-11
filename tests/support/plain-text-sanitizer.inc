<?php
/**
 * Minimal WordPress text sanitization stub for standalone seeder tests.
 *
 * @package StaticSiteImporter
 */

/** Strip tags and trim whitespace from the plain-text fixtures. */
function sanitize_text_field( string $text ): string {
	return trim( strip_tags( $text ) );
}
