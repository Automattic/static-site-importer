<?php
/**
 * Register The Events Calendar integration.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-tec-event-seeder.php';

// Register bundled defaults before consumers customize provider selection or adapters.
add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$adapter                    = Static_Site_Importer_TEC_Event_Seeder::adapter();
		$adapters[ $adapter['id'] ] = $adapter;
		return $adapters;
	},
	0
);

add_filter(
	'static_site_importer_entity_capabilities',
	static function ( array $capabilities ): array {
		$capabilities['events'] = array(
			'default_provider' => 'the-events-calendar',
			'option'           => 'static_site_importer_events_plugin',
			'filter'           => 'ssi_events_plugin',
		);
		return $capabilities;
	},
	0
);
