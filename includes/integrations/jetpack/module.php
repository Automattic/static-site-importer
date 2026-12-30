<?php
/**
 * Register the Jetpack integration.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Static_Site_Importer_Consent_Banner' ) ) {
	require_once dirname( __DIR__, 2 ) . '/class-static-site-importer-consent-banner.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Seeder' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-seeder.php';
}
require_once __DIR__ . '/class-static-site-importer-jetpack-consent-banner.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-form-dom.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-site-options.php';
require_once __DIR__ . '/class-static-site-importer-jetpack-form-overlay-delivery.php';

add_filter(
	'static_site_importer_entity_materializers',
	static function ( array $adapters ): array {
		$form    = Static_Site_Importer_Form_Seeder::adapter();
		$consent = Static_Site_Importer_Jetpack_Consent_Banner::adapter();
		return array(
			$form['id']    => $form,
			$consent['id'] => $consent,
		) + $adapters;
	},
	0
);

add_filter(
	'static_site_importer_entity_capabilities',
	static function ( array $capabilities ): array {
		$capabilities['form']['default_provider'] = 'jetpack';
		$capabilities['consent_banner']           = array(
			'default_provider' => 'jetpack',
			'option'           => '',
			'filter'           => '',
		);
		return $capabilities;
	},
	0
);

add_filter(
	'static_site_importer_provider_operations',
	static function ( array $operations ): array {
		return $operations + array(
			'form_markup_vocabulary'     => array( Static_Site_Importer_Jetpack_Form_DOM::class, 'markup' ),
			'form_overlay_grammar'       => array( Static_Site_Importer_Jetpack_Form_DOM::class, 'grammar' ),
			'form_overlay_surface'       => array( Static_Site_Importer_Jetpack_Form_DOM::class, 'surface' ),
			'form_overlay_delivery'      => array( Static_Site_Importer_Jetpack_Form_Overlay_Delivery::class, 'delivery' ),
			'parse_form_block'           => static fn ( array $parsed, array $block ): array => Static_Site_Importer_Form_Field_Markup::parsed_block( $block ),
			'build_form_field'           => array( Static_Site_Importer_Form_Field_Markup::class, 'field_block_from_control' ),
			'form_choice_token'          => static fn ( string $token, array $options ): string => Static_Site_Importer_Provider_Form_Runtime_V1::choice_token( $options ),
			'accept_form_mapping_loss'   => static fn ( bool $accepted, array $loss ): bool => $accepted || in_array(
				array( $loss['reason_code'] ?? '', $loss['capability'] ?? '' ),
				array(
					array( 'jetpack_upload_endpoint_requires_connected_site_and_supported_plan', 'file_upload' ),
					array( 'jetpack_file_field_accepts_fixed_types', 'file_type_restriction' ),
				),
				true
			),
			'consent_banner_markup'      => static fn ( string $markup, array $fact ): string => Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact ),
			'consent_banner_stylesheet'  => static fn ( string $css, array $fact ): string => Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact ),
			'materialize_consent_banner' => array( Static_Site_Importer_Jetpack_Consent_Banner::class, 'materialize' ),
			'prepare_route_seo'          => array( Static_Site_Importer_Jetpack_Site_Options::class, 'prepare_seo' ),
			'route_seo_fields'           => array( Static_Site_Importer_Jetpack_Site_Options::class, 'seo_fields' ),
			'disable_engagement_buttons' => array( Static_Site_Importer_Jetpack_Site_Options::class, 'disable_engagement_buttons' ),
			'journal_site_options'       => array( Static_Site_Importer_Jetpack_Site_Options::class, 'journal_options' ),
			'companion_removal_lines'    => static function ( array $lines ): array {
				$lines[] = '- stops the imported form field presentation and its WordPress form rendering hooks.';
				return $lines;
			},
		);
	},
	0
);

add_filter(
	'static_site_importer_provider_operations',
	static fn ( array $operations ): array => $operations + array(
		'consent_banner_bootstrap' => array( Static_Site_Importer_Jetpack_Consent_Banner::class, 'bootstrap' ),
	),
	0
);
