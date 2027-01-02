<?php
/**
 * Website artifact import input normalization.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the canonical importer argument contract shared by every artifact intake.
 */
class Static_Site_Importer_Website_Artifact_Import_Input {

	/** @var array<string,array<string,mixed>> */
	public const SCHEMA_PROPERTIES = array(
		'destination'                          => array(
			'type'    => 'string',
			'enum'    => array( 'generated_theme', 'existing_theme' ),
			'default' => 'generated_theme',
		),
		'conversion'                           => array(
			'type'        => 'string',
			'enum'        => array( 'blocks', 'original_html' ),
			'default'     => 'blocks',
			'description' => 'blocks rebuilds the design from native blocks. original_html keeps the design\'s own HTML, styles and scripts, with core blocks inside. Default blocks.',
		),
		'pages'                                => array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		),
		'page_routes'                          => array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'       => 'object',
				'properties' => array(
					'slug'   => array( 'type' => 'string' ),
					'parent' => array( 'type' => array( 'integer', 'string' ) ),
				),
			),
		),
		'navigation'                           => array(
			'type'        => 'boolean',
			'description' => 'Existing-theme only: append published imported pages to the resolved primary navigation. Default false.',
		),
		'post_status'                          => array(
			'type' => 'string',
			'enum' => array( 'publish', 'draft', 'pending', 'private' ),
		),
		'slug'                                 => array( 'type' => 'string' ),
		'name'                                 => array( 'type' => 'string' ),
		'site_title'                           => array( 'type' => 'string' ),
		'site_tagline'                         => array( 'type' => 'string' ),
		'stale_page_action'                    => array(
			'type' => 'string',
			'enum' => array( 'report_only', 'draft' ),
		),
		'activate'                             => array( 'type' => 'boolean' ),
		'overwrite'                            => array( 'type' => 'boolean' ),
		'disable_smilies'                      => array( 'type' => 'boolean' ),
		'remove_default_content'               => array( 'type' => 'boolean' ),
		'allow_omitted_pages'                  => array(
			'type'        => 'boolean',
			'description' => 'Accept a partial site: source pages Blocks Engine omitted stay reported losses instead of failing the quality gate. Default false.',
		),
		'materialize_dependencies'             => array( 'type' => 'boolean' ),
		'runtime_lifecycle_phase'              => array(
			'type' => 'string',
			'enum' => array( '', 'prepare', 'resume' ),
		),
		'runtime_lifecycle_request_id'         => array( 'type' => 'string' ),
		'runtime_lifecycle_checkpoint'         => array( 'type' => 'string' ),
		'require_proven_dynamic_client_assets' => array( 'type' => 'boolean' ),
		'products_manifest'                    => array( 'type' => 'object' ),
		'commerce_context'                     => array( 'type' => 'object' ),
		'write_theme_report_artifacts'         => array( 'type' => 'boolean' ),
		'asset_materialization_policy'         => array(
			'type' => 'string',
			'enum' => array( 'copy_to_theme', 'use_map' ),
		),
		'asset_map'                            => array( 'type' => 'object' ),
		'compiler_options'                     => array( 'type' => 'object' ),
		'source_metadata'                      => array( 'type' => 'object' ),
		'validation_artifacts'                 => array( 'type' => 'object' ),
		'quality_budget'                       => array( 'type' => 'object' ),
		'client_script_policy'                 => array(
			'type' => 'string',
			'enum' => array( 'inert', 'isolated_preview', 'walled' ),
		),
		'client_script_provenance'             => array( 'type' => 'object' ),
		'client_script_isolated'               => array( 'type' => 'boolean' ),
		'theme_materialization'                => array(
			'type' => 'string',
			'enum' => array( 'block', 'classic' ),
		),
	);

	/**
	 * Return the import input schema, including provider waivers.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema_properties(): array {
		if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
			require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
		}
		return self::SCHEMA_PROPERTIES + array_fill_keys( Static_Site_Importer_Entity_Materializer_Registry::waiver_args(), array( 'type' => 'boolean' ) );
	}

	/**
	 * Normalize importer arguments with entrypoint-owned defaults.
	 *
	 * @param array<string,mixed> $input    Raw entrypoint input.
	 * @param array<string,mixed> $defaults Explicit defaults for this entrypoint.
	 * @return array<string,mixed>
	 */
	public static function normalize( array $input, array $defaults = array() ): array {
		$schema = self::schema_properties();
		$values = array_merge(
			array(
				'destination'                          => 'generated_theme',
				'conversion'                           => 'blocks',
				'slug'                                 => '',
				'name'                                 => '',
				'site_title'                           => '',
				'site_tagline'                         => '',
				'stale_page_action'                    => 'report_only',
				'activate'                             => false,
				'overwrite'                            => false,
				'navigation'                           => false,
				'disable_smilies'                      => true,
				'remove_default_content'               => true,
				'allow_omitted_pages'                  => false,
				'materialize_dependencies'             => true,
				'runtime_lifecycle_phase'              => '',
				'runtime_lifecycle_request_id'         => '',
				'runtime_lifecycle_checkpoint'         => '',
				'require_proven_dynamic_client_assets' => true,
				'products_manifest'                    => array(),
				'commerce_context'                     => array(),
				'write_theme_report_artifacts'         => false,
				'asset_materialization_policy'         => 'copy_to_theme',
				'asset_map'                            => array(),
				'compiler_options'                     => array(),
				'source_metadata'                      => array(),
				'validation_artifacts'                 => array(),
				'quality_budget'                       => array(),
				'client_script_policy'                 => 'inert',
				'client_script_provenance'             => array(),
				'client_script_isolated'               => false,
				'theme_materialization'                => 'block',
			),
			$defaults
		);

		foreach ( $schema as $field => $property ) {
			if ( array_key_exists( $field, $input ) ) {
				$values[ $field ] = $input[ $field ];
			}
			if ( 'boolean' === $property['type'] ) {
				$values[ $field ] = (bool) ( $values[ $field ] ?? false );
			}
		}

		foreach ( array( 'destination', 'conversion', 'slug', 'name', 'site_title', 'site_tagline', 'stale_page_action', 'runtime_lifecycle_phase', 'runtime_lifecycle_request_id', 'runtime_lifecycle_checkpoint', 'asset_materialization_policy', 'client_script_policy', 'theme_materialization' ) as $field ) {
			$values[ $field ] = is_scalar( $values[ $field ] ) ? (string) $values[ $field ] : '';
		}
		foreach ( array( 'products_manifest', 'commerce_context', 'asset_map', 'compiler_options', 'source_metadata', 'validation_artifacts', 'quality_budget', 'client_script_provenance' ) as $field ) {
			$values[ $field ] = is_array( $values[ $field ] ) ? $values[ $field ] : array();
		}

		if ( isset( $input['_static_site_importer_forced_inert'] ) ) {
			$values['_static_site_importer_forced_inert'] = $input['_static_site_importer_forced_inert'];
		}
		return $values;
	}
}
