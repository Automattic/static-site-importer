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
 * reads all of it from disk. The storage root denies HTTP access on servers
 * that honor per-directory Apache or IIS configuration.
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
	 * Absolute path of the protected parent directory for importer-owned working state.
	 *
	 * @return string
	 * @throws RuntimeException When the storage root cannot be protected.
	 */
	public static function root(): string {
		$root = self::default_root();
		$root = function_exists( 'apply_filters' ) ? (string) apply_filters( 'static_site_importer_run_storage_root', $root ) : $root;
		if ( ! self::protect( $root ) ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'Importer run storage could not be protected.' );
		}
		return $root;
	}

	/** Install or repair server guards before handing the root to any consumer. */
	private static function protect( string $root ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Another request may create this directory first.
		if ( '' === $root || ( ! is_dir( $root ) && ! @mkdir( $root, 0755, true ) && ! is_dir( $root ) ) ) {
			return false;
		}
		$directory = realpath( $root );
		if ( false === $directory ) {
			return false;
		}
		$guards = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Allow,Deny\nDeny from all\n</IfModule>\n",
			'web.config' => "<configuration>\n  <system.webServer>\n    <security>\n      <authorization>\n        <clear />\n        <add accessType=\"Deny\" users=\"*\" />\n      </authorization>\n    </security>\n  </system.webServer>\n</configuration>\n",
			'index.php'  => '',
		);
		foreach ( $guards as $name => $bytes ) {
			$path = $directory . DIRECTORY_SEPARATOR . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the importer-owned guard before reusing it.
			if ( ! is_link( $path ) && is_file( $path ) && filesize( $path ) === strlen( $bytes ) && file_get_contents( $path ) === $bytes ) {
				continue;
			}
			if ( ! self::publish_guard( $directory, $path, $bytes ) ) {
				return false;
			}
		}
		return true;
	}

	/** Atomically replace a guard so concurrent requests never read a partial rule. */
	private static function publish_guard( string $directory, string $path, string $bytes ): bool {
		$temp = tempnam( $directory, '.ssi-guard-' );
		if ( false === $temp ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Publish local web server configuration atomically, with a mode the server can read.
		if ( dirname( $temp ) === $directory && strlen( $bytes ) === file_put_contents( $temp, $bytes ) && chmod( $temp, 0644 & ~umask() ) && rename( $temp, $path ) ) {
			return true;
		}
		unlink( $temp );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		return false;
	}

	/** Resolve the private default; hosts with read-only content can configure another root. */
	private static function default_root(): string {
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : sys_get_temp_dir();
		return rtrim( $content, '/\\' ) . '/' . self::DIRECTORY;
	}
}
