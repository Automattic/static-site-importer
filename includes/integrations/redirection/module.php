<?php
/**
 * Register the Redirection integration.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-redirection-materializer.php';

// Register bundled defaults before consumers customize provider selection or adapters.
add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$adapter                    = Static_Site_Importer_Redirection_Materializer::adapter();
		$adapters[ $adapter['id'] ] = $adapter;
		return $adapters;
	},
	0
);

add_filter(
	'static_site_importer_entity_capabilities',
	static function ( array $capabilities ): array {
		$capabilities['redirects'] = array(
			'default_provider' => 'redirection',
			'option'           => 'static_site_importer_redirects_plugin',
			'filter'           => 'ssi_redirects_plugin',
		);
		return $capabilities;
	},
	0
);
