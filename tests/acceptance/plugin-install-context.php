<?php
/**
 * Run with studio wp eval-file on a disposable site without either plugin.
 *
 * @package StaticSiteImporter
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-plugin-materializer.php';

$required_plugins = array( 'woocommerce/woocommerce.php', 'jetpack/jetpack.php' );
foreach ( $required_plugins as $plugin_file ) {
	if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin_file ) ) {
		WP_CLI::error( 'Use a fresh site without WooCommerce or Jetpack.' );
	}
}

foreach ( $required_plugins as $plugin_file ) {
	$report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
		dirname( $plugin_file ),
		$plugin_file,
		static fn(): bool => is_plugin_active( $plugin_file )
	);
	if ( ! is_plugin_active( $plugin_file ) || ! is_file( WP_PLUGIN_DIR . '/' . $plugin_file ) ) {
		WP_CLI::error( $plugin_file . ' did not install and activate: ' . wp_json_encode( $report['error'] ) );
	}
}

WP_CLI::success( 'Both plugins installed and activated in one request.' );
