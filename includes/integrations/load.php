<?php
/**
 * Load bundled integration modules.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$static_site_importer_modules = glob( __DIR__ . '/*/module.php' );
if ( false === $static_site_importer_modules ) {
	return;
}

foreach ( $static_site_importer_modules as $static_site_importer_module ) {
	require_once $static_site_importer_module;
}
