<?php
/**
 * Plugin Name: Static Site Importer Playground Demo
 * Description: Demo-only importer UI for the Static Site Importer Playground experience.
 * Version: 1.0.0
 * Requires at least: 7.1
 * Requires PHP: 8.3
 * Requires Plugins: static-site-importer
 * Text Domain: static-site-importer
 *
 * @package StaticSiteImporterPlaygroundDemo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH', plugin_dir_path( __FILE__ ) );

require_once STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'includes/block.php';

if ( extension_loaded( 'dns_polyfill' ) ) {
	require_once STATIC_SITE_IMPORTER_PLAYGROUND_DEMO_PATH . 'includes/networking.php';
	add_filter( 'static_site_importer_url_resolved_ips', 'static_site_importer_playground_resolve_ips', 10, 2 );
	add_filter( 'static_site_importer_url_batch_import_fetcher', 'static_site_importer_playground_url_fetcher' );
	add_filter( 'static_site_importer_url_batch_import_args', 'static_site_importer_playground_url_budget' );
}

add_action( 'init', 'static_site_importer_playground_demo_register_block' );
add_action( 'admin_post_static_site_importer_demo_edit_home', 'static_site_importer_playground_demo_edit_home' );
add_action( 'admin_bar_menu', 'static_site_importer_playground_demo_admin_bar', 90 );

// A Playground can never be connected to WordPress.com. Unless Jetpack knows that, it leaves its form blocks out of the editor.
add_filter( 'jetpack_offline_mode', '__return_true' );
