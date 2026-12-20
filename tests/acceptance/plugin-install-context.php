<?php
/**
 * Run with studio wp eval-file on a disposable site without either plugin.
 *
 * @package StaticSiteImporter
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-plugin-materializer.php';

$plugins = array( 'woocommerce/woocommerce.php', 'jetpack/jetpack.php' );
foreach ( $plugins as $plugin ) {
	if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
		WP_CLI::error( 'Use a fresh site without WooCommerce or Jetpack.' );
	}
}

foreach ( $plugins as $plugin ) {
	$report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
		dirname( $plugin ),
		$plugin,
		static fn(): bool => is_plugin_active( $plugin )
	);
	if ( ! is_plugin_active( $plugin ) || ! is_file( WP_PLUGIN_DIR . '/' . $plugin ) ) {
		WP_CLI::error( $plugin . ' did not install and activate: ' . wp_json_encode( $report['error'] ) );
	}
}

WP_CLI::success( 'Both plugins installed and activated in one request.' );
