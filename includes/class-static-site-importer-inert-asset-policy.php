<?php
/**
 * Inert published files for untrusted imports.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! class_exists( 'Static_Site_Importer_Svg_Sanitizer' ) ) {
	require_once __DIR__ . '/class-static-site-importer-svg-sanitizer.php';
}

/**
 * The last check before imported bytes become a file on the site origin.
 *
 * Theme assets, companion assets and uploads are static files the web server
 * serves directly, so a browser opening one runs whatever active document it
 * is. Admission (Static_Site_Importer_Content_Policy) already sanitizes SVG and
 * leaves XML documents out; every publication path checks again here: an SVG
 * is published only as its inert sanitization and an XML document never is.
 */
final class Static_Site_Importer_Inert_Asset_Policy {

	/** Static formats a browser renders as an active XML document. */
	private const ACTIVE_MARKUP_EXTENSIONS = array( 'xml', 'xsl', 'xslt', 'xhtml', 'xht' );

	/**
	 * Whether a path names a browser-rendered XML document.
	 *
	 * @param string $path File path.
	 */
	public static function is_active_markup_path( string $path ): bool {
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::ACTIVE_MARKUP_EXTENSIONS, true );
	}

	/**
	 * Bytes safe to publish at a target path on the site origin.
	 *
	 * @param string $data   Bytes about to be written.
	 * @param string $target Target path.
	 * @return string|WP_Error
	 */
	public static function published_bytes( string $data, string $target ) {
		if ( self::is_active_markup_path( $target ) ) {
			return new WP_Error( 'static_site_importer_active_markup_write_refused', 'An XML document cannot be published from an import.', array( 'target' => $target ) );
		}
		if ( ! Static_Site_Importer_Svg_Sanitizer::is_svg( $target ) ) {
			return $data;
		}
		// Published bytes may carry URLs the compiler resolved to this site, so
		// only active content is removed here; admission already removed
		// remote references from the imported source.
		$result = Static_Site_Importer_Svg_Sanitizer::inert_document( $data, false );
		if ( null === $result['svg'] ) {
			return new WP_Error(
				'static_site_importer_svg_unsanitizable',
				'An imported SVG could not be made inert, so it was not published.',
				array(
					'target'      => $target,
					'reason_code' => $result['reason_code'],
				)
			);
		}
		return $result['svg'];
	}

	/** Reject generated PHP that does not parse. The code is read, never run. */
	public static function validate_php( string $code, string $target ): ?WP_Error {
		if ( ! function_exists( 'token_get_all' ) ) {
			return null;
		}
		try {
			$tokens = token_get_all( $code, TOKEN_PARSE );
			unset( $tokens );
		} catch ( ParseError $error ) {
			$detail = sprintf( 'Generated %1$s does not parse: %2$s on line %3$d', $target, $error->getMessage(), $error->getLine() );
			return new WP_Error(
				'generated_php_parse_error',
				$detail,
				array(
					'target'      => $target,
					'diagnostics' => array(
						array(
							'reason_code' => 'generated_php_parse_error',
							'severity'    => 'error',
							'source_path' => $target,
							'detail'      => $detail,
						),
					),
				)
			);
		}
		return null;
	}
}
