<?php
/**
 * Captured frame documents Blocks Engine publishes in isolation.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recognises `embedded-documents/<sha256>.html`, the document a source page framed.
 *
 * It is an opaque asset, not a page: Blocks Engine stores it as plain text and
 * serves it only under a `Content-Security-Policy: sandbox` header, so its
 * scripts never run on the site's origin. Nothing may parse or rewrite it,
 * because its name is the hash of its bytes.
 */
final class Static_Site_Importer_Embedded_Document {

	/** Blocks Engine's storage type for these documents; absent before it isolated them. */
	private const ENGINE_CONTRACT = 'Automattic\\BlocksEngine\\PhpTransformer\\Contract\\EmbeddedDocument';

	/**
	 * Whether a path names a frame document the installed Blocks Engine isolates.
	 *
	 * With an engine that does not, the file is ordinary HTML to every caller.
	 *
	 * @param string $path Artifact path, with or without the `website/` root.
	 */
	public static function is_isolated_path( string $path ): bool {
		return null !== self::hash( $path );
	}

	/**
	 * Whether a file holds exactly the document its path names.
	 *
	 * @param string $path  Artifact path.
	 * @param string $bytes File bytes.
	 */
	public static function is_intact( string $path, string $bytes ): bool {
		$hash = self::hash( $path );
		return null !== $hash && hash_equals( $hash, hash( 'sha256', $bytes ) );
	}

	/** The digest an isolated document's path declares. */
	private static function hash( string $path ): ?string {
		if ( 1 !== preg_match( '~\A(?:website/)?embedded-documents/([a-f0-9]{64})\.html\z~', $path, $match ) ) {
			return null;
		}
		$stored_as = self::ENGINE_CONTRACT . '::TARGET_MIME';
		return class_exists( self::ENGINE_CONTRACT ) && defined( $stored_as ) && 'text/plain' === constant( $stored_as ) ? $match[1] : null;
	}
}
