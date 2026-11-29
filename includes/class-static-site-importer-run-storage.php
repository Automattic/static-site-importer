<?php
/**
 * Private filesystem root for importer-owned run state.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the parent directory that holds importer-owned working state.
 *
 * Retained run workspaces, lifecycle checkpoints, URL collection work
 * directories, response artifacts and validation artifacts are the importer's
 * own state, not site content. Writing them under `wp_upload_dir()['basedir']`
 * files them inside the media library, so every path that packages a built site
 * — archives, backups, media offloaders, media scanners — carries the
 * importer's run state to the destination alongside genuine media. The importer
 * reads all of it from disk and never serves any of it over HTTP, so none of it
 * needs to be in the uploads directory.
 */
final class Static_Site_Importer_Run_Storage {

	private const DIRECTORY = 'static-site-importer';

	/**
	 * Absolute path of one importer-owned working directory.
	 *
	 * @param string $purpose Directory name below the importer-owned root.
	 * @return string
	 */
	public static function path( string $purpose ): string {
		$purpose = trim( $purpose, '/' );
		$root    = self::root();
		return '' === $purpose ? $root : rtrim( $root, '/\\' ) . '/' . $purpose;
	}

	/**
	 * Absolute path of the parent directory for importer-owned working state.
	 *
	 * @return string
	 */
	public static function root(): string {
		$root = self::default_root();
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'static_site_importer_run_storage_root', $root ) : $root;
	}

	/** Resolve the private default; hosts with read-only content can configure another root. */
	private static function default_root(): string {
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : sys_get_temp_dir();
		return rtrim( $content, '/\\' ) . '/' . self::DIRECTORY;
	}
}
