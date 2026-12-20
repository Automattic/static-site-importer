<?php
/**
 * Source-route metadata identity for persistence and portable manifests.
 *
 * @package StaticSiteImporter
 */
defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Source_Route {
	public const META_KEY = '_static_site_importer_source_route';

	/** Read a validated source path for the served-route filters. */
	public static function served_path( int $document ): ?string {
		$source = get_post_meta( $document, self::META_KEY, true );
		if ( ! is_string( $source ) || '' === trim( $source, '/' ) || preg_match( '/%(?![a-f0-9]{2})/i', $source ) ) {
			return null;
		}
		// Check decoded syntax too: escaped separators or traversal must not bypass validation.
		$path = rawurldecode( $source );
		if ( preg_match( '/[\x00-\x20\x7f\\\\:?#%]|\/\/|\.\./', $path ) ) {
			return null;
		}
		return '/' . trim( $source, '/' );
	}

	/** Public source path, excluding the artifact's website/ wrapper. */
	public static function public_source_route( string $source_path ): string {
		$path     = ltrim( str_replace( '\\', '/', $source_path ), '/' );
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( array() === $segments ) {
					return '';
				}
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}
		$path = implode( '/', $segments );
		return str_starts_with( $path, 'website/' ) ? substr( $path, strlen( 'website/' ) ) : $path;
	}
}
