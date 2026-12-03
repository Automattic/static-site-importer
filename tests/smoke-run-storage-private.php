<?php
/**
 * Smoke coverage for private run storage and public theme manifests.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, Universal.Files.SeparateFunctionsFromOO -- Standalone filesystem smoke without a WordPress site.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/ssi-private-' . bin2hex( random_bytes( 8 ) ) );

function wp_mkdir_p( string $path ): bool {
	return is_dir( $path ) || mkdir( $path, 0777, true );
}

function apply_filters( string $hook, $value ) {
	return 'static_site_importer_run_storage_root' === $hook ? ( $GLOBALS['ssi_private_root'] ?? $value ) : $value;
}

function wp_json_encode( $value, int $flags = 0 ) {
	return json_encode( $value, $flags );
}

function get_stylesheet(): string {
	return 'private-smoke';
}

function get_stylesheet_directory(): string {
	return WP_CONTENT_DIR . '/themes/' . get_stylesheet();
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

require_once ABSPATH . 'includes/class-static-site-importer-direct-artifact-import.php';
require_once ABSPATH . 'includes/class-static-site-importer-lifecycle-compile-checkpoint.php';
require_once ABSPATH . 'includes/class-static-site-importer-theme-generator.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-plan-preparation.php';
require_once ABSPATH . 'includes/class-static-site-importer-existing-theme-runtime.php';

$failures = array();
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

try {
	$default_root = WP_CONTENT_DIR . '/static-site-importer';
	$custom_root  = WP_CONTENT_DIR . '/custom';
	wp_mkdir_p( $custom_root );
	file_put_contents( $custom_root . '/.htaccess', "Require all granted\n" );
	$roots = array(
		'default'           => $default_root,
		'filtered existing' => $custom_root,
	);
	foreach ( $roots as $label => $root ) {
		$GLOBALS['ssi_private_root'] = $root === $default_root ? null : $root;
		$assert( Static_Site_Importer_Run_Storage::root() === $root, "$label storage root resolves unchanged" );

		$apache = is_file( $root . '/.htaccess' ) ? file_get_contents( $root . '/.htaccess' ) : '';
		$iis    = is_file( $root . '/web.config' ) ? simplexml_load_file( $root . '/web.config' ) : false;
		$assert( str_contains( $apache, 'Require all denied' ) && 1 === preg_match( '/<IfModule !mod_authz_core\.c>\s*(?:Order\s+\S+\s+)?Deny from all\s*<\/IfModule>/i', $apache ) && ! str_contains( $apache, 'Require all granted' ), "$label Apache configuration denies access" );
		$assert( false !== $iis && 1 === count( $iis->xpath( '/configuration/system.webServer/security/authorization/clear' ) ) && 1 === count( $iis->xpath( '/configuration/system.webServer/security/authorization/add[@accessType="Deny" and @users="*"]' ) ), "$label IIS configuration clears inherited rules and denies access" );
		$assert( is_file( $root . '/index.php' ) && '' === file_get_contents( $root . '/index.php' ), "$label index.php is empty" );
		$assert( Static_Site_Importer_Direct_Artifact_Import::root() === $root . '/direct-artifact-imports', "$label direct artifact path resolves unchanged" );
		$assert( Static_Site_Importer_Lifecycle_Compile_Checkpoint::root() === $root . '/lifecycle-checkpoints', "$label checkpoint path resolves unchanged" );
	}

	$run_id     = bin2hex( random_bytes( 32 ) );
	$direct_dir = Static_Site_Importer_Direct_Artifact_Import::root();
	wp_mkdir_p( $direct_dir );
	$workspace = new Static_Site_Importer_Artifact_Run_Workspace( $direct_dir, 'direct-' . $run_id );
	$theme_dir = get_stylesheet_directory();
	wp_mkdir_p( $theme_dir . '/ssi-runtime' );
	$receipt      = array(
		'theme' => array(
			'slug' => get_stylesheet(),
			'dir'  => $theme_dir,
		),
		'plan'  => array(
			'pages'          => array(),
			'template_parts' => array(),
			'assets'         => array(),
			'source'         => array(
				'source_hash' => 'fixture',
				'provenance'  => array(),
			),
		),
	);
	$projection   = Static_Site_Importer_Receipt_Projection::compose( $receipt, array(), array(), array(), array(), $run_id, array(), array() );
	$manifest     = $theme_dir . '/static-site-importer-manifest.json';
	$directory_id = substr( basename( $workspace->directory() ), strlen( '.ssi-artifact-run-direct-' ) );
	Static_Site_Importer_Journaled_Report_Writer::write( $manifest, $projection['manifest'] );
	$assert( ! str_contains( file_get_contents( $manifest ), $directory_id ), 'public theme manifest excludes the run directory ID' );
	$assert( $run_id === $projection['report']['import_run_id'], 'import report retains the run ID' );
	$assert( Static_Site_Importer_Site_Plan_Preparation::theme_belongs_to_run( $theme_dir, $run_id ), 'batch resume still recognizes the theme owner' );
	$assert( ! Static_Site_Importer_Site_Plan_Preparation::theme_belongs_to_run( $theme_dir, 'another-run' ), 'batch resume rejects a different owner' );

	file_put_contents( $theme_dir . '/ssi-runtime/runtime.php', '<?php' );
	file_put_contents( $theme_dir . '/ssi-runtime/companion.json', '{"owner":"theme","owner_slug":"private-smoke","block_namespace":"ssi-private-smoke"}' );
	$assert( 'ssi-private-smoke' === Static_Site_Importer_Existing_Theme_Runtime::namespace_for( array( 'destination' => 'existing_theme' ), 'fallback' ), 'existing theme imports still discover the theme runtime' );
} finally {
	$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $entries as $entry ) {
		$entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	rmdir( WP_CONTENT_DIR );
}

if ( $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "smoke-run-storage-private: passed\n";
