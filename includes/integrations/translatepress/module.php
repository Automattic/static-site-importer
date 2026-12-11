<?php
/**
 * Register the TranslatePress integration.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-translatepress-materializer.php';

// Register bundled defaults before consumers customize provider selection or adapters.
add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$adapter                    = Static_Site_Importer_TranslatePress_Materializer::adapter();
		$adapters[ $adapter['id'] ] = $adapter;
		return $adapters;
	},
	0
);

add_filter(
	'static_site_importer_entity_capabilities',
	static function ( array $capabilities ): array {
		$capabilities['multilingual'] = array(
			'default_provider' => 'translatepress-multilingual',
			'option'           => 'static_site_importer_multilingual_plugin',
			'filter'           => 'ssi_multilingual_plugin',
		);
		return $capabilities;
	},
	0
);
