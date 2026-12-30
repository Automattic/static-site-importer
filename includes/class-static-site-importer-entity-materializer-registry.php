<?php
/**
 * Entity materializer registry primitives.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-runtime-declaration-capabilities.php';
require_once __DIR__ . '/class-static-site-importer-commerce-region-identity.php';
require_once __DIR__ . '/class-static-site-importer-product-manifest-validator.php';

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}
if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Loss_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Manifest_Validator' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-manifest-validator.php';
}

/**
 * Registers import-time entity validators, dependency requirements, and writers.
 */
class Static_Site_Importer_Entity_Materializer_Registry {
	private const FAILURE_DIAGNOSTIC_MAX_ROWS           = 10;
	private const FAILURE_DIAGNOSTIC_MAX_BYTES          = 256;
	private const FAILURE_DIAGNOSTIC_SCAN_BUDGET        = 10;
	private const RUNTIME_DECLARATION_PAYLOAD_MAX_BYTES = 10485760;

	/**
	 * Per-capability provider selection contract.
	 *
	 * Each capability declares a default provider, the core setting/option that
	 * overrides it, and the capability-scoped filter consumers use to register or
	 * route to a different adapter (Gravity Forms, CF7, EDD, and so on). The
	 * registry sits behind this so a capability resolves to exactly one adapter.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function capabilities(): array {
		$capabilities = array(
			'external_metrics' => array(
				'default_provider' => 'external_source',
				'option'           => '',
				'filter'           => '',
			),
			'form'             => array(
				'default_provider' => '',
				'option'           => 'static_site_importer_form_plugin',
				'filter'           => 'ssi_form_plugin',
			),
		);

		/**
		 * Filters entity provider selection contracts, keyed by capability.
		 *
		 * @param array<string,array<string,string>> $capabilities Default provider, option and filter for each capability.
		 */
		/** @var mixed $filtered */
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_entity_capabilities', $capabilities ) : $capabilities;
		return is_array( $filtered ) ? $filtered : $capabilities;
	}

	/**
	 * Resolve the selected provider id for a capability.
	 *
	 * Resolution order: capability default, core setting/option override, the
	 * capability-scoped filter, then the cross-capability provider filter.
	 *
	 * @param string $capability Capability key.
	 * @return string
	 */
	public static function provider_for( string $capability ): string {
		$capabilities = self::capabilities();
		$config       = $capabilities[ $capability ] ?? array();
		$provider     = (string) ( $config['default_provider'] ?? '' );

		$option_key = (string) ( $config['option'] ?? '' );
		if ( '' !== $option_key && function_exists( 'get_option' ) ) {
			$stored = get_option( $option_key, '' );
			if ( is_string( $stored ) && '' !== trim( $stored ) ) {
				$provider = trim( $stored );
			}
		}

		$capability_filter = (string) ( $config['filter'] ?? '' );
		if ( '' !== $capability_filter && function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the provider selected for a single materializer capability.
			 *
			 * @param string $provider   Selected provider id.
			 * @param string $capability Capability key.
			 */
			$provider = (string) apply_filters( $capability_filter, $provider, $capability );
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the provider selected for any materializer capability.
			 *
			 * @param string $provider   Selected provider id.
			 * @param string $capability Capability key.
			 */
			$provider = (string) apply_filters( 'ssi_entity_materializer_provider', $provider, $capability );
		}

		return $provider;
	}

	/**
	 * Resolve the registered adapter that serves a capability's selected provider.
	 *
	 * @param string $capability Capability key.
	 * @return array<string,mixed>
	 */
	public static function adapter_for_capability( string $capability, string $collection = '' ): array {
		$adapters   = self::adapters();
		$provider   = self::provider_for( $capability );
		$collection = strtolower( $collection );

		// A provider may own several collections under one capability (a shop's
		// products and its cart). A named collection resolves to the provider's
		// adapter for it; a collection no adapter owns resolves to the provider's
		// default adapter, and one owned only by another provider resolves to none.
		$claimed = false;
		$default = array();
		foreach ( $adapters as $adapter ) {
			if ( (string) ( $adapter['capability'] ?? '' ) !== $capability ) {
				continue;
			}
			$accepts = '' !== $collection && in_array( $collection, array( (string) ( $adapter['entity_collection'] ?? '' ), (string) ( $adapter['entity_type'] ?? '' ) ), true );
			$claimed = $claimed || $accepts;
			if ( (string) ( $adapter['provider'] ?? '' ) !== $provider ) {
				continue;
			}
			if ( '' === $collection || $accepts ) {
				return $adapter;
			}
			$default = empty( $default ) ? $adapter : $default;
		}

		// A configured provider is an explicit security/transaction boundary.
		// Never route it to a different adapter implicitly.
		return $claimed ? array() : $default;
	}

	/**
	 * Return the adapter that materializes detected forms.
	 *
	 * @return array<string,mixed>
	 */
	public static function form_adapter(): array {
		return self::adapter_for_capability( 'form' );
	}

	/**
	 * Return the adapter that handles product rows.
	 *
	 * @return array<string,mixed>
	 */
	public static function product_adapter(): array {
		return self::adapter_for_capability( 'shop' );
	}

	/** Resolve submission evidence through the selected form provider adapter. */
	public static function submission_evidence_adapter(): array {
		return self::form_adapter();
	}

	/**
	 * Return a registered adapter by id.
	 *
	 * @param string $id Adapter id.
	 * @return array<string,mixed>
	 */
	public static function adapter( string $id ): array {
		$adapters = self::adapters();
		return $adapters[ $id ] ?? array();
	}

	/**
	 * Validate an entity manifest through the adapter callback.
	 *
	 * @param array<string,mixed> $adapter Adapter definition.
	 * @param mixed               $data    Manifest data.
	 * @return array{products:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_manifest( array $adapter, mixed $data ): array {
		$validator = $adapter['validator'] ?? null;
		if ( is_callable( $validator ) ) {
			$result = call_user_func( $validator, $data );
			if ( is_array( $result ) ) {
				return array(
					'products' => isset( $result['products'] ) && is_array( $result['products'] ) ? $result['products'] : array(),
					'errors'   => isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array(),
				);
			}
		}

		return array(
			'products' => array(),
			'errors'   => array(
				array(
					'path'    => '$',
					'message' => 'Entity materializer validator is unavailable.',
				),
			),
		);
	}

	/**
	 * Validate an entity manifest and return the validator's native result shape.
	 *
	 * Unlike validate_manifest(), this does not coerce the result to the product
	 * contract, so capability adapters (forms, and future entity types) keep their
	 * own validated keys (e.g. `forms`).
	 *
	 * @param array<string,mixed> $adapter Adapter definition.
	 * @param mixed               $data    Manifest data.
	 * @return array<string,mixed>
	 */
	public static function validate_manifest_generic( array $adapter, mixed $data ): array {
		$validator = $adapter['validator'] ?? null;
		if ( is_callable( $validator ) ) {
			$result = call_user_func( $validator, $data );
			if ( is_array( $result ) ) {
				return $result;
			}
		}

		return array(
			'errors' => array(
				array(
					'path'    => '$',
					'message' => 'Entity materializer validator is unavailable.',
				),
			),
		);
	}

	/**
	 * Materialize validated entities through the adapter callback.
	 *
	 * @param array<string,mixed> $adapter  Adapter definition.
	 * @param array<string,mixed> $manifest Validated manifest.
	 * @param array<string,mixed> $args     Import-scoped context (e.g. resolved source assets) an
	 *                                      adapter's materializer may opt into reading.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function materialize( array $adapter, array $manifest, array $args = array() ) {
		$materializer = $adapter['materializer'] ?? null;
		if ( is_callable( $materializer ) ) {
			$result = call_user_func( $materializer, $manifest, $args );
			if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
				return $result;
			}
			if ( is_array( $result ) ) {
				return $result;
			}
		}

		$report           = self::new_entity_report( $adapter );
		$report['reason'] = 'materializer_unavailable';
		return $report;
	}

	/** Roll back a provider receipt. Classic transactions fail closed without this contract. */
	public static function rollback( array $adapter, array $report ) {
		$rollback = $adapter['rollback_callback'] ?? null;
		return is_callable( $rollback ) ? call_user_func( $rollback, $report ) : new WP_Error( 'static_site_importer_entity_rollback_unavailable', 'The selected entity provider does not declare rollback support.' );
	}

	/** Resolve provider-owned block markup for one canonical entity binding. */
	public static function binding_block_markup( array $adapter, array $entity, array $result ): string {
		$callback = $adapter['binding_callback'] ?? null;
		if ( ! is_callable( $callback ) ) {
			return '';
		}
		$markup = call_user_func( $callback, $entity, $result );
		return is_string( $markup ) ? trim( $markup ) : '';
	}

	/** Resolve adapter-owned classic server render data without inspecting source HTML. */
	public static function binding_classic_render( array $adapter, array $entity, array $result ): array {
		$callback = $adapter['classic_binding_callback'] ?? null;
		$render   = is_callable( $callback ) ? call_user_func( $callback, $entity, $result ) : array();
		return is_array( $render ) && in_array( $render['kind'] ?? null, array( 'shortcode', 'blocks' ), true ) && is_string( $render['content'] ?? null ) && '' !== trim( $render['content'] ) ? $render : array();
	}

	/**
	 * Build an adapter-owned empty entity report.
	 *
	 * @param array<string,mixed> $adapter Adapter definition.
	 * @return array<string,mixed>
	 */
	public static function new_entity_report( array $adapter ): array {
		$report_callback = $adapter['report_callback'] ?? null;
		if ( is_callable( $report_callback ) ) {
			$report = call_user_func( $report_callback );
			if ( is_array( $report ) ) {
				return $report;
			}
		}

		return array(
			'status'   => 'skipped',
			'reason'   => '',
			'counts'   => array(
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'error'   => 0,
			),
			'products' => array(),
		);
	}

	/** Normalize typed runtime declarations into validated provider lifecycle entries. */
	public static function plan_runtime_lifecycle( array $plan, array $args ) {
		$lifecycle    = array(
			'status'       => 'not_requested',
			'dependencies' => array(),
			'entities'     => array(),
			'diagnostics'  => array(),
		);
		$declarations = isset( $plan['runtime_declarations'] ) && is_array( $plan['runtime_declarations'] ) ? $plan['runtime_declarations'] : array();
		foreach ( $declarations as $declaration ) {
			if ( ! is_array( $declaration ) ) {
				continue;
			}
			$kind = (string) ( $declaration['kind'] ?? '' );
			$key  = (string) ( $declaration['reconciliation_identity'] ?? '' );
			if ( 'asset_publication' === $kind ) {
				continue;
			}
			$name       = (string) ( $declaration[ 'entity_collection' === $kind ? 'type' : 'capability' ] ?? '' );
			$capability = self::runtime_declaration_capability( $kind, $name );
			$required   = self::runtime_declaration_is_required( $declaration, $declarations ) || Static_Site_Importer_Runtime_Declaration_Capabilities::requires_provider( $kind, $capability );
			if ( '' === $capability ) {
				if ( $required ) {
					return new WP_Error(
						'static_site_importer_unsupported_required_runtime_declaration',
						'SSI cannot materialize required runtime declaration: ' . $name . '.',
						array(
							'status'         => 'rejected',
							'declaration_id' => $key,
						)
					);
				}
				$lifecycle['diagnostics'][] = array(
					'code'                    => 'unsupported_optional_runtime_declaration',
					'severity'                => 'warning',
					'reconciliation_identity' => $key,
					'message'                 => 'SSI has no configured adapter for optional declaration ' . $name . '.',
				);
				continue;
			}
			$adapter_key = (string) ( $declaration['adapter_key'] ?? $declaration['payload']['adapter_key'] ?? '' );
			$adapter     = '' === $adapter_key ? self::adapter_for_capability( $capability, 'entity_collection' === $kind ? $name : '' ) : self::adapter( $adapter_key );
			$available   = $adapter['optional_availability_callback'] ?? null;
			if ( ! $required && is_callable( $available ) && ! $available() ) {
				$lifecycle['diagnostics'][] = array(
					'code'                    => 'unsupported_optional_runtime_declaration',
					'severity'                => 'warning',
					'reconciliation_identity' => $key,
					'message'                 => ( $adapter['unavailable_label'] ?? $adapter['label'] ?? $capability ) . ' is unavailable for optional declaration ' . $name . '.',
				);
				continue;
			}
			if ( empty( $adapter ) && ! $required && 'entity_collection' === $kind && '' === $adapter_key && ! empty( self::adapter_for_capability( $capability ) ) ) {
				// The configured provider serves the capability but not this optional collection.
				$lifecycle['diagnostics'][] = array(
					'code'                    => 'unsupported_optional_runtime_declaration',
					'severity'                => 'warning',
					'reconciliation_identity' => $key,
					'message'                 => 'The configured ' . $capability . ' provider has no adapter for optional declaration ' . $name . '.',
				);
				continue;
			}
			if ( empty( $adapter ) ) {
				return new WP_Error(
					'static_site_importer_runtime_provider_unavailable',
					'SSI has no configured provider for runtime capability: ' . $capability . '.',
					array(
						'status'         => 'rejected',
						'declaration_id' => $key,
					)
				);
			}
			if ( ! in_array( $adapter['materialization_stage'] ?? 'before_pages', array( 'before_pages', 'after_pages' ), true ) ) {
				return new WP_Error( 'static_site_importer_runtime_adapter_stage_invalid', 'The selected native provider has an unsupported materialization stage.' );
			}
			if ( (string) ( $adapter['capability'] ?? '' ) !== $capability ) {
				return new WP_Error(
					'static_site_importer_runtime_adapter_invalid',
					'Runtime declaration adapter does not support its declared capability.',
					array(
						'status'         => 'rejected',
						'declaration_id' => $key,
					)
				);
			}
			if ( 'dependency' === $kind ) {
				$lifecycle['dependencies'][ $key ] = array(
					'adapter'     => $adapter,
					'declaration' => $declaration,
					'required'    => $required,
				);
				if ( 'after_pages' === ( $adapter['materialization_stage'] ?? '' ) ) {
					$lifecycle['entities'][ $key ] = array(
						'adapter'     => $adapter,
						'declaration' => $declaration,
						'manifest'    => array( $adapter['entity_collection'] => array() ),
						'required'    => $required,
					);
				}
				continue;
			}
			if ( 'entity_collection' !== $kind ) {
				continue;
			}
			$entities = isset( $declaration['payload']['entities'] ) && is_array( $declaration['payload']['entities'] ) ? $declaration['payload']['entities'] : array();
			if ( 'form' === $capability ) {
				$entities = self::with_form_source_html( $entities, $plan );
				$entities = array_map( static fn( $entity ) => is_array( $entity ) ? self::prepare_form_entity( $entity ) : $entity, $entities );
			}
			$collection = (string) ( $adapter['entity_collection'] ?? '' );
			$manifest   = array( $collection => $entities );
			if ( 'external_metrics' === $collection ) {
				$manifest['source_path']             = (string) ( $declaration['source_path'] ?? '' );
				$manifest['validate_anchor_content'] = true;
			}
			if ( 'products' === $collection ) {
				$manifest['schema_version'] = 1;
			}
			// Dependency preparation intentionally defers provider validation until
			// resume. Runtime entity manifests carry content-hash refs, not entity
			// bodies; with_resolved_binding_manifests() validates their resolved rows.
			$defer_validation = 'prepare' === ( $args['runtime_lifecycle_phase'] ?? '' ) || 'blocks-engine/runtime-entity-manifest/v1' === ( $declaration['payload']['schema'] ?? null );
			$validation       = $defer_validation ? array( 'errors' => array() ) : self::validate_manifest_generic( $adapter, $manifest );
			$accepted         = is_array( $validation[ $collection ] ?? null ) ? $validation[ $collection ] : array();
			if ( ! empty( $validation['errors'] ) ) {
				// Entity validators report per row: an unmappable row is rejected
				// without discarding the rows that did validate, so partial feature
				// parity is still materialized. An opted-in region row keeps the page's
				// converted source markup, so a declaration with no usable row
				// is skipped the same way instead of failing the import (#2054).
				// Other collections with no usable row, and an error about the
				// manifest itself rather than one of its rows, are rejected
				// outright. The rejection carries the collection and error count
				// alongside the errors themselves, because the user-facing gate
				// message is built from this data and "failed validation" without
				// the facts is not actionable (#1785).
				if ( ! self::errors_are_row_scoped( $validation['errors'], $collection ) || ( empty( $accepted ) && empty( $adapter['rejected_rows_degrade'] ) ) ) {
					return new WP_Error(
						'static_site_importer_runtime_entity_invalid',
						'Runtime entity declaration failed SSI provider validation.',
						array(
							'status'            => 'rejected',
							'declaration_id'    => $key,
							'entity_collection' => $collection,
							'error_count'       => count( $validation['errors'] ),
							'errors'            => $validation['errors'],
						)
					);
				}
				$lifecycle['diagnostics'][] = self::rejected_runtime_entity_rows_diagnostic( $key, $adapter, count( $entities ), count( $accepted ), $validation['errors'] );
				if ( empty( $accepted ) ) {
					continue;
				}
			}
			// Deferred validation must still retain every declared entity.
			$normalized_manifest = $defer_validation ? $manifest : array( $collection => $accepted );
			if ( 'products' === $collection && ! $defer_validation ) {
				$normalized_manifest['schema_version'] = 1;
			}
			$lifecycle['entities'][ $key ] = array(
				'adapter'     => $adapter,
				'manifest'    => $normalized_manifest,
				'declaration' => $declaration,
				'required'    => $required,
			);
			if ( ! isset( $lifecycle['dependencies'][ $key ] ) ) {
				$lifecycle['dependencies'][ $key ] = array(
					'adapter'     => $adapter,
					'declaration' => $declaration,
					'required'    => $required,
				);
			}
		}
		// Providers may declare intent from canonical facts or their owned state.
		// The selected capability still resolves through the ordinary provider boundary.
		foreach ( self::adapters() as $detector ) {
			$callback   = $detector['intent_callback'] ?? null;
			$capability = (string) ( $detector['capability'] ?? '' );
			if ( ! is_callable( $callback ) || ! call_user_func( $callback, $plan, $args ) ) {
				continue; }
			$declared = false;
			foreach ( $lifecycle['dependencies'] as $dependency ) {
				$declared = $declared || ( $dependency['adapter']['capability'] ?? '' ) === $capability;
			}
			if ( $declared ) {
				continue; }
			$adapter = self::adapter_for_capability( $capability );
			if ( empty( $adapter ) ) {
				return new WP_Error( 'static_site_importer_runtime_provider_unavailable', 'No provider is configured for required canonical capability: ' . $capability . '.' );
			}
			if ( ! in_array( $adapter['materialization_stage'] ?? 'before_pages', array( 'before_pages', 'after_pages' ), true ) ) {
				return new WP_Error( 'static_site_importer_runtime_adapter_stage_invalid', 'The selected native provider has an unsupported materialization stage.' );
			}
			$id                               = hash( 'sha256', "static-site-importer/provider-intent/v1\n" . $capability . "\n" . (string) ( $plan['source']['entry_path'] ?? '' ) );
			$declaration                      = array(
				'kind'                    => 'dependency',
				'capability'              => $capability,
				'reconciliation_identity' => $id,
			);
			$lifecycle['dependencies'][ $id ] = array(
				'adapter'     => $adapter,
				'declaration' => $declaration,
				'required'    => true,
			);
			if ( 'after_pages' === ( $adapter['materialization_stage'] ?? '' ) ) {
				$lifecycle['entities'][ $id ] = array(
					'adapter'     => $adapter,
					'declaration' => $declaration,
					'manifest'    => array( $adapter['entity_collection'] => array() ),
					'required'    => true,
				);
			}
		}
		if ( isset( $args['products_manifest'] ) && is_array( $args['products_manifest'] ) && ! empty( $args['products_manifest'] ) ) {
			$adapter = self::product_adapter();
			if ( empty( $adapter ) ) {
				return new WP_Error( 'static_site_importer_runtime_provider_unavailable', 'SSI has no configured provider for runtime capability: shop.' );
			}
			$validation = self::validate_manifest_generic( $adapter, $args['products_manifest'] );
			if ( ! empty( $validation['errors'] ) ) {
				return new WP_Error(
					'static_site_importer_products_manifest_invalid',
					'Caller products_manifest failed SSI provider validation.',
					array(
						'status' => 'rejected',
						'errors' => $validation['errors'],
					)
				);
			}
			$lifecycle['dependencies']['caller_override'] = array(
				'adapter'     => $adapter,
				'declaration' => array(
					'reconciliation_identity' => 'caller_override',
					'kind'                    => 'dependency',
				),
			);
			$lifecycle['entities']['caller_override']     = array(
				'adapter'     => $adapter,
				'manifest'    => $args['products_manifest'],
				'declaration' => array(
					'reconciliation_identity' => 'caller_override',
					'kind'                    => 'entity_collection',
				),
			);
			$lifecycle['status']                          = 'caller_override';
		} elseif ( ! empty( $lifecycle['dependencies'] ) || ! empty( $lifecycle['entities'] ) ) {
			$lifecycle['status'] = 'runtime_declarations';
		}
		return $lifecycle;
	}

	/**
	 * Report the rows of a runtime entity declaration a provider validator rejected.
	 *
	 * Entity validators are per row by contract, so the declaration is still
	 * materialized from the rows that validated (`runtime_entity_rows_rejected`),
	 * and an opted-in region declaration with no valid row is dropped whole
	 * (`runtime_declaration_rejected`, a degraded unit and an accepted, reported
	 * loss). The rejected rows keep the converted source markup already on the
	 * page and their bindings are ignored. The finding names the first rejected
	 * row's path; `errors` lists every row.
	 *
	 * @param string              $declaration_id Declaration reconciliation identity.
	 * @param array<string,mixed> $adapter        Adapter definition.
	 * @param int                 $declared       Declared row count.
	 * @param int                 $accepted       Validated row count.
	 * @param array<int,mixed>    $errors         Validator errors for the rejected rows.
	 * @return array<string,mixed>
	 */
	private static function rejected_runtime_entity_rows_diagnostic( string $declaration_id, array $adapter, int $declared, int $accepted, array $errors ): array {
		$collection = (string) ( $adapter['entity_collection'] ?? 'entities' );
		$rejected   = max( 0, $declared - $accepted );
		$errors     = array_values( array_filter( $errors, 'is_array' ) );
		$path       = (string) ( $errors[0]['path'] ?? '' );
		$reason     = (string) ( $errors[0]['message'] ?? '' );
		$dropped    = 0 === $accepted;
		return array(
			'id'                      => ( $dropped ? 'runtime-declaration-rejected-' : 'runtime-entity-rows-rejected-' ) . hash( 'sha256', $declaration_id . "\n" . $collection ),
			'code'                    => $dropped ? 'runtime_declaration_rejected' : 'runtime_entity_rows_rejected',
			'type'                    => 'static-site-importer',
			'severity'                => 'warning',
			'stage'                   => 'entity_materialization',
			'loss_class'              => $dropped ? Static_Site_Importer_Diagnostic_Loss_Classes::DEGRADED_UNIT : Static_Site_Importer_Diagnostic_Loss_Classes::PRESERVED_RUNTIME_ISLAND,
			'unit'                    => 'item',
			'owning_layer'            => Static_Site_Importer_Diagnostic_Loss_Classes::OWNING_LAYER_BLOCKS_ENGINE,
			'path'                    => $path,
			'declaration_id'          => $declaration_id,
			'reconciliation_identity' => $declaration_id,
			'provider'                => (string) ( $adapter['provider'] ?? '' ),
			'entity_collection'       => $collection,
			'declared_count'          => $declared,
			'accepted_count'          => $accepted,
			'rejected_count'          => $rejected,
			'errors'                  => array_slice( $errors, 0, 16 ),
			'message'                 => $dropped
				? 'The ' . $collection . ' declaration was dropped: ' . $rejected . ' of ' . $declared . ' declared ' . $collection . ' failed SSI provider validation (' . $path . ': ' . $reason . '). The imported pages keep their converted source markup and its runtime bindings are ignored.'
				: $rejected . ' of ' . $declared . ' declared ' . $collection . ' failed SSI provider validation and were skipped (' . $path . ': ' . $reason . '); ' . $accepted . ' materialized. The imported pages keep their converted source markup for the skipped rows.',
		);
	}

	/** Whether every validator error names one row of the collection rather than the manifest itself. */
	private static function errors_are_row_scoped( array $errors, string $collection ): bool {
		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) || ! str_starts_with( (string) ( $error['path'] ?? '' ), '$.' . $collection . '[' ) ) {
				return false;
			}
		}
		return true;
	}

	private static function runtime_declaration_is_required( array $declaration, array $declarations ): bool {
		$key = (string) ( $declaration['kind'] ?? '' ) . ':' . (string) ( $declaration['type'] ?? $declaration['capability'] ?? '' );
		if ( ! empty( $declaration['required_for'] ) ) {
			return true;
		}
		foreach ( $declarations as $candidate ) {
			if ( is_array( $candidate ) && in_array( $key, $candidate['required_for'] ?? array(), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function runtime_declaration_capability( string $kind, string $name ): string {
		$name       = strtolower( $name );
		$capability = Static_Site_Importer_Runtime_Declaration_Capabilities::resolve( $kind, $name );
		if ( '' === $capability && 'dependency' === $kind && array_key_exists( $name, self::capabilities() ) ) {
			// Consumer-registered capabilities are also valid dependency names.
			return $name;
		}
		return $capability;
	}

	/**
	 * Recover source description elements omitted from older form declarations.
	 *
	 * An entity names its source fallback by `fallback_identity`. That is the
	 * join whenever both sides state it: an entity hoisted into a shared
	 * document (a template part or synced pattern) is rebased onto that
	 * document's `source_path`, while its fallback stays on the page it was
	 * found in, so the page path and selector no longer pair them.
	 *
	 * @param array $entities Declared form entities.
	 * @param array $plan     Site plan carrying the matching fallback evidence.
	 * @return array
	 */
	public static function with_form_source_html( array $entities, array $plan ): array {
		$sources    = array();
		$identities = array();
		foreach ( $plan['quality']['fallbacks'] ?? array() as $fallback ) {
			if ( is_array( $fallback ) && 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? $fallback['code'] ?? '' ) ) {
				$key             = (string) ( $fallback['source_path'] ?? $fallback['source'] ?? '' ) . "\n" . (string) ( $fallback['selector'] ?? '' );
				$sources[ $key ] = $fallback;
				$identity        = $fallback['fallback_identity'] ?? null;
				if ( is_string( $identity ) && '' !== $identity ) {
					$identities[ $identity ] = $key;
				}
			}
		}
		foreach ( $entities as &$entity ) {
			if ( is_array( $entity ) ) {
				$identity = $entity['fallback_identity'] ?? null;
				$key      = is_string( $identity ) && isset( $identities[ $identity ] ) ? $identities[ $identity ] : (string) ( $entity['source_path'] ?? '' ) . "\n" . (string) ( $entity['selector'] ?? '' );
				if ( isset( $sources[ $key ] ) ) {
					$entity['form_intent'] = Static_Site_Importer_Form_Fallback_Contract::intent( $sources[ $key ] );
					foreach ( array( 'readable_blocks', 'choice_groups' ) as $fact ) {
						if ( is_array( $sources[ $key ][ $fact ] ?? null ) ) {
							$entity[ $fact ] = $sources[ $key ][ $fact ];
						}
					}
					if ( ! isset( $entity['html'] ) && is_string( $sources[ $key ]['html'] ?? null ) ) {
						$entity['html'] = $sources[ $key ]['html'];
					}
				}
			}
		}
		unset( $entity );
		return array_values( array_filter( $entities, static fn( $entity ): bool => ! is_array( $entity ) || 'form' === Static_Site_Importer_Form_Fallback_Contract::route( $entity ) ) );
	}

	/** Copy producer presentation facts onto the form entity without re-parsing source HTML. */
	public static function prepare_form_entity( array $entity ): array {
		$normalized         = Static_Site_Importer_Form_Fallback_Contract::normalize_form_metadata( $entity );
		$entity['form']     = $normalized['form'];
		$entity['controls'] = $normalized['controls'];
		return $entity;
	}

	/** Project resolver-expanded manifest entities into validated lifecycle manifests. */
	public static function with_resolved_binding_manifests( array $lifecycle, array $resolved ) {
		$manifests = array();
		foreach ( $lifecycle['entities'] ?? array() as $id => $prepared ) {
			$declaration = is_array( $prepared ) && is_array( $prepared['declaration'] ?? null ) ? $prepared['declaration'] : array();
			$payload     = is_array( $declaration['payload'] ?? null ) ? $declaration['payload'] : null;
			if ( ! is_array( $payload ) || 'blocks-engine/runtime-entity-manifest/v1' !== ( $payload['schema'] ?? null ) ) {
				continue;
			}
			$declaration_id = $declaration['reconciliation_identity'] ?? null;
			if ( ! is_string( $id ) || $id !== $declaration_id || ! preg_match( '/^[a-f0-9]{64}$/', $id ) || isset( $manifests[ $id ] ) || 'entity_collection' !== ( $declaration['kind'] ?? null ) || ! is_string( $declaration['type'] ?? null ) || ! is_string( $payload['entity_schema'] ?? null ) || '' === $payload['entity_schema'] ) {
				return self::runtime_entity_resolution_error( 'Runtime entity manifest declaration is malformed or duplicated.' );
			}
			$manifests[ $id ] = array(
				'type'          => $declaration['type'],
				'entity_schema' => $payload['entity_schema'],
			);
		}
		$resolved_declarations = isset( $resolved['runtime_declarations'] ) && is_array( $resolved['runtime_declarations'] ) ? $resolved['runtime_declarations'] : array();
		$expanded              = array();
		if ( ! empty( $manifests ) ) {
			$resolved_manifests = array();
			foreach ( $resolved_declarations as $declaration ) {
				$payload = is_array( $declaration ) && is_array( $declaration['payload'] ?? null ) ? $declaration['payload'] : null;
				if ( ! is_array( $payload ) || 'blocks-engine/runtime-entity-manifest/v1' !== ( $payload['schema'] ?? null ) ) {
					continue;
				}
				$id = $declaration['reconciliation_identity'] ?? null;
				if ( ! is_string( $id ) || ! isset( $manifests[ $id ] ) || isset( $resolved_manifests[ $id ] ) || 'entity_collection' !== ( $declaration['kind'] ?? null ) || ( $declaration['type'] ?? null ) !== $manifests[ $id ]['type'] || ( $payload['entity_schema'] ?? null ) !== $manifests[ $id ]['entity_schema'] ) {
					return self::runtime_entity_resolution_error( 'Runtime entity manifest declaration does not match its lifecycle declaration.' );
				}
				$resolved_manifests[ $id ] = true;
			}
			if ( count( $manifests ) !== count( $resolved_manifests ) || array_diff_key( $manifests, $resolved_manifests ) ) {
				return self::runtime_entity_resolution_error( 'Runtime entity manifest declaration projection is incomplete.' );
			}

			$resolutions = $resolved['runtime_entity_resolution'] ?? null;
			if ( ! is_array( $resolutions ) || ! array_is_list( $resolutions ) ) {
				return self::runtime_entity_resolution_error( 'Runtime entity manifest resolution is missing or malformed.' );
			}
			foreach ( $resolutions as $resolution ) {
				if ( ! is_array( $resolution ) || array( 'reconciliation_identity', 'kind', 'type', 'entity_schema', 'entities' ) !== array_keys( $resolution ) ) {
					return self::runtime_entity_resolution_error( 'Runtime entity manifest resolution has an invalid shape.' );
				}
				$id = $resolution['reconciliation_identity'];
				if ( ! is_string( $id ) || ! isset( $manifests[ $id ] ) || isset( $expanded[ $id ] ) || 'entity_collection' !== $resolution['kind'] || $manifests[ $id ]['type'] !== $resolution['type'] || $manifests[ $id ]['entity_schema'] !== $resolution['entity_schema'] || ! is_array( $resolution['entities'] ) || ! array_is_list( $resolution['entities'] ) ) {
					return self::runtime_entity_resolution_error( 'Runtime entity manifest resolution does not match its declaration.' );
				}
				$expanded[ $id ] = $resolution['entities'];
			}
			if ( count( $manifests ) !== count( $expanded ) || array_diff_key( $manifests, $expanded ) ) {
				return self::runtime_entity_resolution_error( 'Runtime entity manifest resolution is incomplete.' );
			}
		}

		if ( ! is_array( $lifecycle['entities'] ?? null ) ) {
			return self::runtime_entity_resolution_error( 'Runtime entity manifest lifecycle is malformed.' );
		}
		$resolved_direct_entities = array();
		foreach ( $resolved_declarations as $declaration ) {
			$id = is_array( $declaration ) ? (string) ( $declaration['reconciliation_identity'] ?? '' ) : '';
			if ( '' !== $id && ! isset( $manifests[ $id ] ) && 'entity_collection' === ( $declaration['kind'] ?? null ) && is_array( $declaration['payload']['entities'] ?? null ) ) {
				$resolved_direct_entities[ $id ] = $declaration['payload']['entities'];
			}
		}
		$dropped = array();
		foreach ( $lifecycle['entities'] as $id => &$prepared ) {
			if ( ! isset( $manifests[ $id ] ) ) {
				$entities = $resolved_direct_entities[ $id ] ?? null;
				if ( ! is_array( $entities ) || ! is_array( $prepared['manifest'] ?? null ) ) {
					continue; // Direct entity payloads retain their legacy lifecycle behavior.
				}
				$key                = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
				$resolved_by_key    = array();
				$canonical_entities = is_array( $prepared['manifest'][ $key ] ?? null ) ? $prepared['manifest'][ $key ] : array();
				foreach ( $entities as $entity ) {
					if ( ! is_array( $entity ) ) {
						continue;
					}
					$entity_key = 'products' === $key ? (string) ( $entity['slug'] ?? '' ) : ( 'external_metrics' === $key ? (string) ( $entity['id'] ?? '' ) : self::form_entity_key( $entity ) );
					if ( '' !== $entity_key ) {
						$resolved_by_key[ $entity_key ][] = $entity;
					}
				}
				// Equal entities can share a key (a header's desktop and mobile
				// copies of one cart link). The resolver keeps entity order, so
				// each copy pairs with the resolved entity of the same ordinal.
				$ordinals = array();
				foreach ( $canonical_entities as $index => $entity ) {
					if ( ! is_array( $entity ) ) {
						continue;
					}
					$entity_key              = 'products' === $key ? (string) ( $entity['slug'] ?? '' ) : ( 'external_metrics' === $key ? (string) ( $entity['id'] ?? '' ) : self::form_entity_key( $entity ) );
					$ordinal                 = $ordinals[ $entity_key ] ?? 0;
					$ordinals[ $entity_key ] = $ordinal + 1;
					$resolved_entity         = $resolved_by_key[ $entity_key ][ $ordinal ] ?? array();
					// The resolver projects destination references into the markup a
					// provider renders in place of page content: binding anchors, and
					// a collection's item template card and per-item slot values.
					foreach ( array( 'bindings', 'item_template', 'items' ) as $resolved_field ) {
						if ( isset( $resolved_entity[ $resolved_field ] ) && is_array( $resolved_entity[ $resolved_field ] ) ) {
							$prepared['manifest'][ $key ][ $index ][ $resolved_field ] = $resolved_entity[ $resolved_field ];
						}
					}
				}
				continue;
			}
			if ( ! is_array( $prepared ) || ! is_array( $prepared['adapter'] ?? null ) ) {
				return self::runtime_entity_resolution_error( 'Runtime entity manifest lifecycle entry is malformed.' );
			}
			$key      = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			$entities = $expanded[ $id ];
			if ( 'form' === ( $prepared['adapter']['capability'] ?? null ) ) {
				$entities = self::with_form_source_html( $entities, $resolved );
				$entities = array_map( static fn( $entity ) => is_array( $entity ) ? self::prepare_form_entity( $entity ) : $entity, $entities );
			}
			$manifest = array( $key => $entities );
			if ( 'products' === $key ) {
				$manifest['schema_version'] = 1;
			}
			$validation = self::validate_manifest_generic( $prepared['adapter'], $manifest );
			if ( ! empty( $validation['errors'] ) ) {
				// An opted-in region row the validator rejects degrades the same way an
				// inline one does: the rejected rows keep their converted source
				// markup, and a declaration with no valid row is dropped whole.
				if ( empty( $prepared['adapter']['rejected_rows_degrade'] ) || ! self::errors_are_row_scoped( $validation['errors'], $key ) ) {
					return new WP_Error(
						'static_site_importer_runtime_entity_resolution_invalid',
						'Resolver-expanded runtime entities failed SSI provider validation.',
						array(
							'status'         => 'rejected',
							'declaration_id' => $id,
							'errors'         => $validation['errors'],
						)
					);
				}
				$accepted                   = is_array( $validation[ $key ] ?? null ) ? $validation[ $key ] : array();
				$lifecycle['diagnostics'][] = self::rejected_runtime_entity_rows_diagnostic( $id, $prepared['adapter'], count( $entities ), count( $accepted ), $validation['errors'] );
				if ( empty( $accepted ) ) {
					$dropped[] = $id;
					continue;
				}
				$validation[ $key ] = $accepted;
			}
			$prepared['manifest'] = array( $key => $validation[ $key ] ?? array() );
			if ( 'products' === $key ) {
				$prepared['manifest']['schema_version'] = 1;
			}
		}
		unset( $prepared );
		foreach ( $dropped as $id ) {
			unset( $lifecycle['entities'][ $id ], $lifecycle['dependencies'][ $id ] );
		}
		return $lifecycle;
	}

	private static function runtime_entity_resolution_error( string $message ): WP_Error {
		return new WP_Error( 'static_site_importer_runtime_entity_resolution_invalid', $message, array( 'status' => 'rejected' ) );
	}

	/** Runtime bindings cannot be persisted by the page-ready checkpoint. */
	public static function page_ready_requires_final_hydration( array $lifecycle, array $args ): bool {
		foreach ( $lifecycle['entities'] ?? array() as $prepared ) {
			$waiver_arg = (string) ( $prepared['adapter']['waiver_arg'] ?? '' );
			if ( '' !== $waiver_arg && ! empty( $args[ $waiver_arg ] ) ) {
				continue;
			}
			$manifest   = is_array( $prepared['manifest'] ?? null ) ? $prepared['manifest'] : array();
			$collection = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			$entities   = is_array( $manifest[ $collection ] ?? null ) ? $manifest[ $collection ] : array();
			foreach ( $entities as $entity ) {
				if ( is_array( $entity ) && ! empty( $entity['bindings'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Materialize all prepared provider entities and retain their receipts. */
	public static function materialize_lifecycle_entities( array $lifecycle, array $args ): array {
		// Every declared entity belongs on the imported site, bound to a page or not.
		$reports = array();
		// Grids and listings resolve their cards to seeded products, so the
		// catalog seeds first whatever order the declarations arrived in.
		$entities            = $lifecycle['entities'] ?? array();
		$allocate_form_scope = null;
		uasort( $entities, static fn( array $a, array $b ): int => (int) ( 'products' !== ( $a['adapter']['entity_collection'] ?? '' ) ) <=> (int) ( 'products' !== ( $b['adapter']['entity_collection'] ?? '' ) ) );
		foreach ( $entities as $id => $prepared ) {
			$adapter = $prepared['adapter'];
			if ( ( $adapter['materialization_stage'] ?? 'before_pages' ) !== ( $args['materialization_stage'] ?? 'before_pages' ) ) {
				continue;
			}
			if ( ! empty( $args[ (string) ( $adapter['waiver_arg'] ?? '' ) ] ) ) {
				$reports[ $id ] = array(
					'status'     => 'waived',
					'provider'   => $adapter['provider'] ?? '',
					'adapter_id' => $adapter['id'] ?? '',
				);
				continue;
			}
			$entity_args                                        = $args;
			$entity_args['declaration_reconciliation_identity'] = (string) $id;
			$scope_allocator                                    = $adapter['scope_allocator'] ?? null;
			if ( is_callable( $scope_allocator ) ) {
				$allocate_form_scope              ??= $scope_allocator();
				$entity_args['allocate_form_scope'] = $allocate_form_scope;
			}
			// No page binds an optional entity, so its failure is a reported loss, not a failed import.
			$essential = ! empty( $prepared['required'] ) || self::lifecycle_entity_has_bindings( $prepared );
			$report    = self::materialize( $adapter, $prepared['manifest'], $entity_args );
			if ( $report instanceof WP_Error ) {
				$reports[ $id ] = array(
					'status'     => 'error',
					'reason'     => $report->get_error_code(),
					'error_data' => $report->get_error_data(),
					'adapter_id' => $adapter['id'] ?? '',
				);
				if ( ! $essential ) {
					continue;
				}
				return array(
					'reports' => $reports,
					'error'   => array(
						'code'        => (string) $report->get_error_code(),
						'message'     => self::failure_message( self::failure_diagnostics( $id, $adapter, $prepared['manifest'], $reports[ $id ] ), $report->get_error_message() ),
						'diagnostics' => self::failure_diagnostics( $id, $adapter, $prepared['manifest'], $reports[ $id ] ),
					),
				);
			}
			$report               = self::normalize_failure_rows( $adapter, $prepared['manifest'], $report );
			$report['adapter_id'] = $adapter['id'] ?? '';
			$reports[ $id ]       = $report;
			$counts               = is_array( $report['counts'] ?? null ) ? $report['counts'] : array();
			$collection           = (string) ( $adapter['entity_collection'] ?? '' );
			$expected             = count( is_array( $prepared['manifest'][ $collection ] ?? null ) ? $prepared['manifest'][ $collection ] : array() );
			// A provider that declines one entity reports it as skipped. The compiled
			// source fallback stays at that binding anchor, so the declaration is
			// accounted for whether or not the entity carries a page binding.
			$completed = array_sum( array_map( 'intval', array_intersect_key( $counts, array_flip( array( 'created', 'updated', 'mapped', 'skipped' ) ) ) ) );
			if ( $essential && ( in_array( $report['status'] ?? '', array( 'failed', 'error' ), true ) || ! empty( $counts['failed'] ) || ! empty( $counts['error'] ) || $completed < $expected ) ) {
				$code        = isset( $report['code'] ) && is_scalar( $report['code'] ) ? (string) $report['code'] : 'static_site_importer_entity_materialization_failed';
				$diagnostics = self::failure_diagnostics( (string) $id, $adapter, $prepared['manifest'], $report );
				$fallback    = isset( $report['error'] ) && is_scalar( $report['error'] ) ? (string) $report['error'] : ( isset( $report['reason'] ) && is_scalar( $report['reason'] ) && '' !== (string) $report['reason'] ? (string) $report['reason'] : 'Runtime entity materialization failed.' );
				return array(
					'reports' => $reports,
					'error'   => array(
						'code'        => $code,
						'message'     => self::failure_message( $diagnostics, $fallback ),
						'diagnostics' => $diagnostics,
					),
				);
			}
		}
		return array(
			'reports' => $reports,
			'error'   => null,
		);
	}

	/** Build shallow, adapter-neutral evidence for a terminal provider failure. */
	public static function failure_diagnostics( string $declaration_id, array $adapter, array $manifest, array $report ): array {
		$rows        = is_array( $report['failure_rows'] ?? null ) ? $report['failure_rows'] : array();
		$provider    = self::failure_text( $report['provider'] ?? $adapter['provider'] ?? '', 80 );
		$available   = self::failure_availability( $report );
		$diagnostics = array();
		$scanned     = 0;
		foreach ( $rows as $row ) {
			if ( self::FAILURE_DIAGNOSTIC_SCAN_BUDGET <= $scanned++ ) {
				break;
			}
			if ( ! is_array( $row ) || ! is_array( $row['result'] ?? null ) || ! in_array( $row['result']['status'] ?? '', array( 'error', 'failed' ), true ) ) {
				continue;
			}
			$diagnostics[] = self::failure_diagnostic_row( $declaration_id, $adapter, is_array( $row['entity'] ?? null ) ? $row['entity'] : array(), $row['result'], $provider, $available );
			if ( self::FAILURE_DIAGNOSTIC_MAX_ROWS <= count( $diagnostics ) ) {
				break;
			}
		}
		if ( empty( $diagnostics ) && ( in_array( $report['status'] ?? '', array( 'error', 'failed' ), true ) || ! empty( $report['counts']['error'] ) || ! empty( $report['counts']['failed'] ) ) ) {
			$diagnostics[] = self::failure_diagnostic_row( $declaration_id, $adapter, array(), $report, $provider, $available );
		}
		return $diagnostics;
	}

	/** Normalize adapter-specific result collections into the generic failure row contract. */
	private static function normalize_failure_rows( array $adapter, array $manifest, array $report ): array {
		$declared = $adapter['entity_collection'] ?? '';
		if ( ! is_string( $declared ) || ! is_array( $manifest[ $declared ] ?? null ) || ! is_array( $report[ $declared ] ?? null ) ) {
			return $report;
		}
		$failure_rows = array();
		$scanned      = 0;
		foreach ( $report[ $declared ] as $index => $result ) {
			if ( self::FAILURE_DIAGNOSTIC_SCAN_BUDGET <= $scanned++ ) {
				break;
			}
			$failure_rows[] = array(
				'entity' => is_array( $manifest[ $declared ][ $index ] ?? null ) ? $manifest[ $declared ][ $index ] : array(),
				'result' => $result,
			);
		}
		$report['failure_rows'] = $failure_rows;
		return $report;
	}

	private static function failure_diagnostic_row( string $declaration_id, array $adapter, array $entity, array $row, string $provider, ?bool $available ): array {
		$source_path           = self::failure_text( $row['source_path'] ?? $entity['source_path'] ?? '', self::FAILURE_DIAGNOSTIC_MAX_BYTES );
		$selector              = self::failure_text( $row['selector'] ?? $entity['selector'] ?? '', self::FAILURE_DIAGNOSTIC_MAX_BYTES );
		$reason                = self::failure_text( $row['reason_code'] ?? $row['reason'] ?? $row['error_code'] ?? '', 128 );
		$loss_count            = self::failure_loss_count( $row );
		$diagnostic            = array_filter(
			array(
				'code'                         => 'provider_entity_materialization_failed',
				'kind'                         => 'entity_materialization_failure',
				'severity'                     => 'error',
				'declaration_id'               => self::failure_text( $declaration_id, 128 ),
				'entity_type'                  => self::failure_text( $adapter['entity_type'] ?? rtrim( isset( $entity['type'] ) ? (string) $entity['type'] : '', 's' ), 80 ),
				'provider'                     => $provider,
				'provider_available'           => $available,
				'provider_availability_reason' => self::failure_text( $row['provider_availability_reason'] ?? $row['availability_reason'] ?? ( false === $available ? $reason : '' ), 128 ),
				'source_path'                  => $source_path,
				'selector'                     => $selector,
				'reason_code'                  => $reason,
				'loss_count'                   => $loss_count,
			),
			static fn( $value ): bool => null !== $value && '' !== $value
		);
		$location              = '' === $source_path ? 'the declared entity' : $source_path . ( '' === $selector ? '' : ' (' . $selector . ')' );
		$availability          = null === $available ? 'availability was not reported' : ( $available ? 'provider is available' : 'provider is unavailable' );
		$loss                  = null === $loss_count ? '' : ' Losses reported: ' . $loss_count . '.';
		$detail                = is_scalar( $row['error'] ?? null ) ? self::failure_text( $row['error'], self::FAILURE_DIAGNOSTIC_MAX_BYTES ) : '';
		$diagnostic['message'] = self::failure_text( sprintf( '%s failed to materialize %s; %s%s.%s', '' === $provider ? 'The provider' : $provider, $location, $availability, '' === $reason ? '' : '; reason: ' . $reason, $loss ) . ( '' === $detail ? '' : ' ' . $detail ), self::FAILURE_DIAGNOSTIC_MAX_BYTES );
		return $diagnostic;
	}

	private static function failure_message( array $diagnostics, string $fallback ): string {
		return isset( $diagnostics[0]['message'] ) && is_string( $diagnostics[0]['message'] ) ? $diagnostics[0]['message'] : self::failure_text( $fallback, self::FAILURE_DIAGNOSTIC_MAX_BYTES );
	}

	private static function failure_availability( array $report ): ?bool {
		foreach ( array( 'provider_available', 'available' ) as $key ) {
			if ( is_bool( $report[ $key ] ?? null ) ) {
				return $report[ $key ];
			}
		}
		return null;
	}

	private static function failure_loss_count( array $row ): ?int {
		foreach ( array( 'loss_count', 'unaccepted_receipt_loss_count' ) as $key ) {
			if ( is_numeric( $row[ $key ] ?? null ) ) {
				return max( 0, (int) $row[ $key ] );
			}
		}
		return is_array( $row['form_receipt_unaccepted_losses'] ?? null ) ? count( $row['form_receipt_unaccepted_losses'] ) : null;
	}

	private static function failure_text( $value, int $bytes ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( strlen( $value ) <= $bytes || ! preg_match_all( '/./us', $value, $characters ) ) {
			return strlen( $value ) <= $bytes ? $value : '';
		}
		$text = '';
		foreach ( $characters[0] as $character ) {
			if ( $bytes < strlen( $text . $character ) ) {
				break;
			}
			$text .= $character;
		}
		return $text;
	}

	/**
	 * Report whether a provider declined to represent one entity.
	 *
	 * A declined row is a deliberate provider decision -- an unsupported control
	 * topology, or a layout the provider cannot carry without losing fidelity --
	 * not a materialization failure. The page keeps the compiled source markup at
	 * that binding anchor, so the binding is dropped instead of failing the import.
	 * A result row that is absent entirely is still unresolved and stays fatal.
	 *
	 * @param array<string,mixed> $result Provider result row for one entity.
	 */
	public static function entity_result_declined( array $result ): bool {
		return 'skipped' === ( $result['status'] ?? '' );
	}

	/** A canonical page binding makes its provider entity part of materialization. */
	private static function lifecycle_entity_has_bindings( array $prepared ): bool {
		$manifest   = is_array( $prepared['manifest'] ?? null ) ? $prepared['manifest'] : array();
		$collection = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
		$entities   = is_array( $manifest[ $collection ] ?? null ) ? $manifest[ $collection ] : array();
		foreach ( $entities as $entity ) {
			if ( is_array( $entity ) && ! empty( $entity['bindings'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Block documents shared across routes (site chrome), where a page-scoped provider view must not land. */
	public const SHARED_BINDING_SURFACES = array( 'template_parts', 'synced_patterns' );

	/** Producer placement of an entity that is site chrome (a cart drawer) wherever it is compiled. */
	public const SITE_CHROME_PLACEMENT = 'site_chrome';

	/**
	 * Resolve provider-owned block markup for one binding, honoring the
	 * adapter's shared-surface variant when the binding lands in site chrome:
	 * a shared surface document, or an entity the producer marks
	 * `placement: site_chrome` (a drawer compiled inline into a page or route
	 * template rather than into the shared header).
	 *
	 * @param array<string,mixed> $adapter Adapter definition.
	 * @param array<string,mixed> $entity  Entity the binding belongs to.
	 * @param array<string,mixed> $result  Provider result row for the entity.
	 * @param string              $surface Plan document group the binding targets ('' when unknown).
	 */
	public static function surface_binding_block_markup( array $adapter, array $entity, array $result, string $surface ): string {
		$shared = $adapter['shared_surface_binding_callback'] ?? null;
		$chrome = in_array( $surface, self::SHARED_BINDING_SURFACES, true ) || self::SITE_CHROME_PLACEMENT === ( $entity['placement'] ?? null );
		if ( is_callable( $shared ) && $chrome ) {
			$markup = call_user_func( $shared, $entity, $result );
			return is_string( $markup ) ? trim( $markup ) : '';
		}
		return self::binding_block_markup( $adapter, $entity, $result );
	}

	/**
	 * Build exact provider-owned block replacements without consulting diagnostics.
	 *
	 * @param array<string,mixed> $lifecycle Planned runtime lifecycle.
	 * @param array<string,mixed> $reports   Provider reports keyed by declaration id.
	 * @param array<string,array{group:string,index:int|string}> $documents Plan documents a binding may target, keyed by
	 *                                                                      source path (see runtime_binding_documents()).
	 *                                                                      A binding into a shared surface uses the
	 *                                                                      adapter's shared-surface markup when it has one.
	 */
	public static function block_bindings( array $lifecycle, array $reports, array $documents = array() ) {
		$bindings = array();
		foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
			$manifest = is_array( $prepared['manifest'] ?? null ) ? $prepared['manifest'] : array();
			$report   = is_array( $reports[ $declaration_id ] ?? null ) ? $reports[ $declaration_id ] : array();
			if ( 'waived' === ( $report['status'] ?? '' ) ) {
				continue;
			}
			$entity_key        = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			$manifest_entities = is_array( $manifest[ $entity_key ] ?? null ) ? $manifest[ $entity_key ] : array();
			$result_entities   = is_array( $report[ $entity_key ] ?? null ) ? $report[ $entity_key ] : array();
			$results           = array();
			foreach ( $result_entities as $result ) {
				if ( is_array( $result ) ) {
					$key             = 'products' === $entity_key ? (string) ( $result['slug'] ?? '' ) : ( 'external_metrics' === $entity_key ? (string) ( $result['id'] ?? '' ) : self::form_entity_key( $result ) );
					$results[ $key ] = $result;
				}
			}

			// Group individual bindings — not whole entities — that declare one
			// shared `commerce_collection` anchor (a detected product grid,
			// where every member product's own binding for that grid points at
			// the same one preserved source-page region) so that shared anchor
			// resolves to exactly one replacement instead of racing N per-product
			// replacements against the same source-page occurrence. Grouping by
			// individual binding, rather than by an entity's full binding list,
			// is what lets one product legitimately belong to more than one grid
			// at once: it then carries one `commerce_collection` binding per
			// grid, each judged and coalesced against its own grid's members
			// independently of how many other anchors that same entity also
			// claims. Every other binding (forms, single products) keeps its
			// established one-binding-one-resolution, unchanged.
			$groups      = array();
			$group_order = array();
			foreach ( $manifest_entities as $entity ) {
				if ( ! is_array( $entity ) || empty( $entity['bindings'] ) || ! is_array( $entity['bindings'] ) ) {
					continue;
				}
				$key    = 'products' === $entity_key ? (string) ( $entity['slug'] ?? '' ) : ( 'external_metrics' === $entity_key ? (string) ( $entity['id'] ?? '' ) : self::form_entity_key( $entity ) );
				$result = is_array( $results[ $key ] ?? null ) ? $results[ $key ] : array();
				if ( self::entity_result_declined( $result ) ) {
					continue;
				}
				foreach ( $entity['bindings'] as $binding ) {
					if ( ! is_array( $binding ) ) {
						continue;
					}
					$is_collection = 'commerce_collection' === ( $binding['role'] ?? '' );
					$group_key     = $is_collection
						? 'collection:' . (string) ( $binding['source_path'] ?? '' ) . "\n" . hash( 'sha256', (string) ( $binding['search_block_markup'] ?? '' ) ) . "\n" . (string) ( $binding['occurrence'] ?? '' )
						: 'single:' . $key . ':' . count( $groups );
					if ( ! isset( $groups[ $group_key ] ) ) {
						$groups[ $group_key ] = array();
						$group_order[]        = $group_key;
					}
					$groups[ $group_key ][] = array(
						'key'     => $key,
						'entity'  => $entity,
						'binding' => $binding,
						'result'  => $result,
					);
				}
			}

			foreach ( $group_order as $group_key ) {
				$members = $groups[ $group_key ];
				if ( 1 === count( $members ) || ! str_starts_with( $group_key, 'collection:' ) ) {
					foreach ( $members as $member ) {
						$entity = $member['entity'];
						if ( 'commerce_collection' === ( $member['binding']['role'] ?? '' ) ) {
							$entity = array_merge( $entity, $member['binding']['product_grid_fallback'] ?? array() );
						}
						$prepare = $prepared['adapter']['binding_entity_callback'] ?? null;
						if ( is_callable( $prepare ) ) {
							$entity = $prepare( $entity, $member['binding'] );
						}
						$surface     = (string) ( $documents[ (string) ( $member['binding']['source_path'] ?? '' ) ]['group'] ?? '' );
						$replacement = self::surface_binding_block_markup( $prepared['adapter'], $entity, $member['result'], $surface );
						if ( '' === $replacement ) {
							return new WP_Error(
								'static_site_importer_runtime_binding_unresolved',
								'A required provider entity did not produce binding block markup.',
								array(
									'declaration_id' => $declaration_id,
									'entity_key'     => $member['key'],
								)
							);
						}
						$record   = self::block_binding_record( $declaration_id, $member['binding'], $replacement, $entity, $prepared['adapter'] );
						$decorate = $prepared['adapter']['binding_receipt_callback'] ?? null;
						if ( is_callable( $decorate ) ) {
							$record = $decorate( $record, $entity );
						}
						$bindings[] = $record;
					}
					continue;
				}

				// A shared product-grid anchor: resolve every member's own seeded
				// result into one grid entity and produce exactly one replacement
				// for the whole shared preserved-region occurrence.
				$product_ids = array();
				foreach ( $members as $member ) {
					$id = isset( $member['result']['id'] ) ? (int) $member['result']['id'] : 0;
					if ( $id > 0 ) {
						$product_ids[] = $id;
					}
				}
				$anchor_binding = $members[0]['binding'];
				$grid_entity    = array(
					'entity_kind' => 'product_grid',
					'product_ids' => $product_ids,
				);
				$grid_entity    = array_merge( $grid_entity, $anchor_binding['product_grid_fallback'] ?? array() );
				$replacement    = self::binding_block_markup( $prepared['adapter'], $grid_entity, array() );
				if ( '' === $replacement ) {
					return new WP_Error(
						'static_site_importer_runtime_binding_unresolved',
						'A required provider entity did not produce binding block markup.',
						array(
							'declaration_id' => $declaration_id,
							'entity_key'     => 'product_grid:' . (string) ( $anchor_binding['source_path'] ?? '' ),
						)
					);
				}
				$bindings[] = self::block_binding_record( $declaration_id, $anchor_binding, $replacement, $grid_entity, $prepared['adapter'] );
			}
		}
		return $bindings;
	}

	/** Build one canonical block-binding replacement record for one resolved anchor. */
	private static function block_binding_record( string $declaration_id, array $binding, string $replacement, array $entity, array $adapter ): array {
		// An order lookup is a source form fallback the shop provider owns, so its
		// receipt carries the same form fallback reconciliation identity and hash
		// a form binding does.
		$is_grid          = in_array( $binding['role'], array( 'commerce_collection', 'commerce_product_grid' ), true );
		$is_form_contract = in_array( $binding['role'], array( 'form', 'order_lookup', 'commerce_add_to_cart_form' ), true );
		// A canonical product-grid binding records the grid's own source selector so
		// quality reconciliation can join the detected grid finding to this receipt
		// by the one evidence both sides carry, instead of a preserved-region hash
		// the finding no longer derives (Automattic/blocks-engine#3088). A store
		// listing that adopted a grid replaces that grid inside its own region (see
		// provider region adoption),
		// so its receipt answers for the grid.
		// A cart or checkout binding replaces its whole commerce view the same way
		// and joins its finding by the view's own selector.
		$grid_entity                       = in_array( $binding['role'], array( 'commerce_product_grid', 'commerce_cart', 'commerce_checkout' ), true ) ? $entity : ( 'commerce_collection' === $binding['role'] ? ( $binding['product_grid_fallback'] ?? array() ) : ( 'commerce_listing' === $binding['role'] ? ( is_array( $entity['grid'] ?? null ) ? $entity['grid'] : ( ! empty( $entity['empty_listing'] ) ? array( 'selector' => $entity['grid_selector'] ?? '' ) : array() ) ) : array() ) );
		$grid_selector                     = is_string( $grid_entity['selector'] ?? null ) ? trim( (string) $grid_entity['selector'] ) : '';
		list( $grid_identity, $grid_hash ) = '' === $grid_selector ? array( '', '' ) : Static_Site_Importer_Commerce_Region_Identity::page_region_fallback_identity( Static_Site_Importer_Commerce_Region_Identity::fallback_region( $binding['role'] ), (string) $binding['source_path'], $grid_selector );
		return array(
			'schema'                           => 'static-site-importer/runtime-entity-binding/v1',
			'source_path'                      => $binding['source_path'],
			'search_block_markup'              => $binding['search_block_markup'],
			'replacement_block_markup'         => $replacement,
			'occurrence'                       => $binding['occurrence'],
			'role'                             => $binding['role'],
			'declaration_id'                   => $declaration_id,
			'selector'                         => $is_form_contract ? (string) ( $entity['selector'] ?? '' ) : $grid_selector,
			'reconciliation_identity'          => hash( 'sha256', "static-site-importer/runtime-entity-binding/v1\n{$declaration_id}\n{$binding['source_path']}\n{$binding['occurrence']}\n" . hash( 'sha256', $binding['search_block_markup'] ) ),
			'fallback_reconciliation_identity' => $is_form_contract ? Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $entity ) : ( '' !== $grid_selector ? $grid_identity : ( $is_grid ? Static_Site_Importer_Commerce_Region_Identity::product_grid_fallback_reconciliation_identity( $binding ) : '' ) ),
			'fallback_hash'                    => $is_form_contract ? Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $entity ) : ( '' !== $grid_selector ? $grid_hash : ( $is_grid ? hash( 'sha256', $binding['search_block_markup'] ) : '' ) ),
			'materialized_block_hash'          => $is_form_contract || $is_grid || '' !== $grid_selector ? hash( 'sha256', $replacement ) : '',
			'provider'                         => $adapter['provider'] ?? '',
			'superseded_runtime_selectors'     => $binding['superseded_runtime_selectors'] ?? array(),
			'replaced_fallback_identities'     => $is_form_contract || 'commerce_listing' === $binding['role'] ? self::replaced_fallback_identities( $entity ) : array(),
		);
	}

	/**
	 * Source form fallbacks one shared provider form stands for. A producer that
	 * moved identical chrome into a template part keeps one entity and lists the
	 * fallback of every page it replaced, its own included.
	 *
	 * @param array<string,mixed> $entity Form entity.
	 * @return array<int,string>
	 */
	public static function replaced_fallback_identities( array $entity ): array {
		$identities = array();
		foreach ( is_array( $entity['replaced_fallback_identities'] ?? null ) ? $entity['replaced_fallback_identities'] : array() as $identity ) {
			if ( is_string( $identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $identity ) ) {
				$identities[ $identity ] = true;
			}
		}
		return array_keys( $identities );
	}

	/** A catalog row with no declared placement can seed without a classic binding. */
	public static function is_catalog_only_product( string $collection, array $entity ): bool {
		return 'products' === $collection && '' === (string) ( $entity['selector'] ?? '' ) && empty( $entity['bindings'] );
	}

	/** Build classic bindings from canonical entity selectors. */
	public static function classic_bindings( array $lifecycle, array $reports ) {
		$bindings = array();
		foreach ( $lifecycle['entities'] ?? array() as $declaration_id => $prepared ) {
			$manifest = is_array( $prepared['manifest'] ?? null ) ? $prepared['manifest'] : array();
			$report   = is_array( $reports[ $declaration_id ] ?? null ) ? $reports[ $declaration_id ] : array();
			if ( 'waived' === ( $report['status'] ?? '' ) ) {
				continue;
			}
			if ( ! is_callable( $prepared['adapter']['classic_binding_callback'] ?? null ) ) {
				return new WP_Error( 'static_site_importer_classic_provider_render_unavailable', 'Classic provider entity lacks an adapter-owned server render callback.', array( 'declaration_id' => $declaration_id ) );
			}
			$key     = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			$results = array();
			foreach ( $report[ $key ] ?? array() as $result ) {
				if ( is_array( $result ) ) {
					$results[ 'products' === $key ? (string) ( $result['slug'] ?? '' ) : self::form_entity_key( $result ) ] = $result;
				}
			}
			foreach ( $manifest[ $key ] ?? array() as $entity ) {
				if ( ! is_array( $entity ) || ! empty( $entity['classic_binding_omitted'] ) || self::is_catalog_only_product( $key, $entity ) ) {
					continue;
				}
				$entity_key = 'products' === $key ? (string) ( $entity['slug'] ?? '' ) : self::form_entity_key( $entity );
				$result     = is_array( $results[ $entity_key ] ?? null ) ? $results[ $entity_key ] : array();
				if ( self::entity_result_declined( $result ) ) {
					continue;
				}
				$render    = self::binding_classic_render( $prepared['adapter'], $entity, $result );
				$source    = (string) ( $entity['source_path'] ?? '' );
				$selectors = array_filter( array( $entity['selector'] ?? '' ) );
				if ( empty( $render ) || '' === $source || empty( $selectors ) ) {
					return new WP_Error( 'static_site_importer_classic_html_binding_unresolved', 'A required provider entity lacks adapter-owned server render output or a canonical HTML source selector.', array( 'declaration_id' => $declaration_id ) );
				}
				foreach ( $selectors as $index => $selector ) {
					if ( ! is_string( $selector ) || '' === trim( $selector ) ) {
						return new WP_Error( 'static_site_importer_classic_html_binding_invalid', 'Classic provider source selector is invalid.' );
					}
					$id         = hash( 'sha256', "static-site-importer/classic-html-binding/v1\n{$declaration_id}\n{$source}\n{$selector}\n" . ( $index + 1 ) );
					$bindings[] = array(
						'schema'                  => 'static-site-importer/classic-html-binding/v1',
						'source_path'             => $source,
						'selector'                => $selector,
						'occurrence'              => 1,
						'replacement_html'        => '<div class="static-site-importer-runtime-binding" data-static-site-importer-binding="' . $id . '"><!--static-site-importer-binding:' . $id . '--></div>',
						'render'                  => $render,
						'reconciliation_identity' => $id,
						'declaration_id'          => $declaration_id,
						'provider'                => $prepared['adapter']['provider'] ?? '',
						'status'                  => 'completed',
					);
				}
			}
		}
		return $bindings;
	}

	/** Return a form's producer identity without collapsing responsive variants. */
	public static function form_entity_key( array $form ): string {
		$identity = $form['fallback_identity'] ?? $form['source_fallback_identity'] ?? $form['fallback_reconciliation_identity'] ?? '';
		if ( is_string( $identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $identity ) ) {
			return $identity;
		}
		return (string) ( $form['source_path'] ?? '' ) . "\n" . (string) ( $form['selector'] ?? '' );
	}

	/** Collect structured overlays emitted by successful form adapters. */
	public static function provider_layout_overlays( array $reports ): array {
		$overlays = array();
		foreach ( $reports as $report ) {
			foreach ( is_array( $report['forms'] ?? null ) ? $report['forms'] : array() as $form ) {
				// A declined form leaves no provider block in the page, so its overlay
				// would target selectors that were never materialized.
				if ( ! empty( $form['runtime_mapped'] ) && is_array( $form['provider_layout_overlay_css'] ?? null ) && ! empty( $form['provider_layout_overlay_css'] ) ) {
					$overlays[] = $form['provider_layout_overlay_css'];
				}
			}
		}
		return $overlays;
	}

	/**
	 * Find a module callback for a provider extension point.
	 *
	 * @param string $name Extension point name.
	 */
	public static function operation( string $name ): ?callable {
		$operations = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_provider_operations', array() ) : array();
		$callback   = is_array( $operations ) ? ( $operations[ $name ] ?? null ) : null;
		return is_callable( $callback ) ? $callback : null;
	}

	/**
	 * Apply a provider operation, retaining the portable value if none is registered.
	 *
	 * @template T
	 * @param string $name      Extension point name.
	 * @param T      $value     Portable default.
	 * @param mixed  ...$context Read-only inputs to the operation.
	 * @return T
	 */
	public static function filter( string $name, mixed $value, mixed ...$context ): mixed {
		$callback = self::operation( $name );
		return null === $callback ? $value : $callback( $value, ...$context );
	}

	/**
	 * Collect registered entity materializers from their owning seeders.
	 *
	 * @param bool $for_packaging Load built-in companion owners even when scaffolding without the plugin bootstrap.
	 * @return array<string,array<string,mixed>>
	 */
	public static function adapters( bool $for_packaging = false ): array {
		$adapters = array();
		if ( $for_packaging || class_exists( 'Static_Site_Importer_External_Metric_Runtime', false ) ) {
			require_once __DIR__ . '/integrations/external-metrics/class-static-site-importer-external-metrics-runtime-adapter.php';
		}
		// A capability's first adapter is its default; collection adapters follow it.
		foreach ( array( Static_Site_Importer_External_Metrics_Runtime_Adapter::class ) as $owner ) {
			// Seeders may be absent or stubbed in standalone harnesses.
			// @phpstan-ignore-next-line booleanNot.alwaysFalse -- Optional classes are stubbed in standalone coverage harnesses.
			if ( ! is_callable( array( $owner, 'adapter' ) ) ) {
				continue;
			}
			$adapter = call_user_func( array( $owner, 'adapter' ) );
			// @phpstan-ignore-next-line function.alreadyNarrowedType -- Adapter shape is not guaranteed when a harness stubs the seeder.
			if ( ! is_array( $adapter ) ) {
				continue;
			}
			$id = (string) ( $adapter['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$adapters[ $id ] = $adapter;
		}

		/**
		 * Filters registered SSI entity materializers.
		 *
		 * @param array<string,array<string,mixed>> $adapters Adapter definitions keyed by id.
		 */
		/** @var mixed $filtered */
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_entity_materializers', $adapters ) : $adapters;
		if ( ! is_array( $filtered ) ) {
			return $adapters;
		}
		foreach ( $filtered as $id => $adapter ) {
			if ( ! is_array( $adapter ) || (string) ( $adapter['id'] ?? '' ) !== (string) $id ) {
				unset( $filtered[ $id ] );
				continue;
			}
			$collection = is_string( $adapter['entity_collection'] ?? null ) ? trim( $adapter['entity_collection'] ) : '';
			if ( '' === $collection ) {
				$collection = 'shop' === ( $adapter['capability'] ?? null ) ? 'products' : 'forms';
			}
			$adapter['entity_collection'] = $collection;
			$filtered[ $id ]              = $adapter;
		}
		return $filtered;
	}

	/**
	 * Return distinct import argument names declared by the registered adapters.
	 *
	 * An optional `waiver_arg` is a snake_case boolean input; the CLI uses
	 * the same name with hyphens. Shared waivers appear only once.
	 *
	 * @return list<string>
	 */
	public static function waiver_args(): array {
		$args = array();
		foreach ( self::adapters() as $adapter ) {
			$arg = $adapter['waiver_arg'] ?? '';
			if ( is_string( $arg ) && preg_match( '/^[a-z][a-z0-9_]*$/D', $arg ) ) {
				$args[ $arg ] = true;
			}
		}
		return array_keys( $args );
	}

	/**
	 * Register runtime classes once per phase, in adapter order.
	 *
	 * @param string $phase Bootstrap phase. The default is after layout hooks.
	 */
	public static function register_runtimes( string $phase = 'after_layout' ): void {
		$registered = array();
		foreach ( self::adapters() as $adapter ) {
			$runtime = $adapter['runtime'] ?? array();
			$class   = $runtime['class'] ?? '';
			if ( ( $runtime['phase'] ?? 'after_layout' ) !== $phase || ! is_string( $class ) || isset( $registered[ $class ] ) ) {
				continue;
			}
			if ( isset( $runtime['source'] ) ) {
				require_once $runtime['source'];
			}
			$register = array( $class, 'register' );
			if ( is_callable( $register ) ) {
				$registered[ $class ] = true;
				$register();
			}
		}
	}

	/**
	 * Register the frontend presentation for every adapter that declares one.
	 *
	 * Each adapter may name a `Static_Site_Importer_Provider_Presentation`
	 * subclass under its `presentation` key. This keeps a provider fully described
	 * in one place — materialization, binding, reporting, and presentation — and
	 * lets the plugin bootstrap register all of them without hardcoding each.
	 *
	 * @return void
	 */
	public static function register_presentations(): void {
		$registered = array();
		foreach ( self::adapters() as $adapter ) {
			$presentation = isset( $adapter['presentation'] ) ? (string) $adapter['presentation'] : '';
			if ( '' === $presentation || isset( $registered[ $presentation ] ) ) {
				continue;
			}
			if ( ! class_exists( $presentation ) || ! is_subclass_of( $presentation, 'Static_Site_Importer_Provider_Presentation' ) ) {
				continue;
			}

			$registered[ $presentation ] = true;
			call_user_func( array( $presentation, 'register' ) );
		}
	}

	/** Let native providers retain portable runtime state through the shared export. */
	public static function export_runtime_features( array $artifact, array $args ) {
		foreach ( self::adapters() as $adapter ) {
			$callback = $adapter['export_callback'] ?? null;
			if ( ! is_callable( $callback ) ) {
				continue; }
			$artifact = call_user_func( $callback, $artifact, $args );
			if ( is_wp_error( $artifact ) ) {
				return $artifact; }
			if ( ! is_array( $artifact ) ) {
				return new WP_Error( 'static_site_importer_provider_export_invalid', 'A native provider returned no portable export artifact.' );
			}
		}
		return $artifact;
	}

	/**
	 * A producer runtime-binding position as a [start, end) byte span.
	 *
	 * @param mixed $position Producer position.
	 * @return array{0:int,1:int}|null
	 */
	public static function source_span( mixed $position ): ?array {
		if ( ! is_array( $position ) || ! is_int( $position['offset'] ?? null ) || ! is_int( $position['length'] ?? null ) || $position['offset'] < 0 || $position['length'] < 1 ) {
			return null;
		}
		return array( $position['offset'], $position['offset'] + $position['length'] );
	}

	/** @return array<string,mixed>|null */
	public static function normalize_block_binding( mixed $binding ): ?array {
		if ( null === $binding ) {
			return array();
		}
		if ( ! is_array( $binding ) || 'generic/block-binding/v1' !== ( $binding['schema'] ?? null ) || ! is_int( $binding['occurrence'] ?? null ) || $binding['occurrence'] < 1 || ! is_string( $binding['source_path'] ?? null ) || ! preg_match( '#^(?!/)(?!.*(?:^|/)\.\.(?:/|$))[^\x00-\x1f]+$#', $binding['source_path'] ) || ! is_string( $binding['search_block_markup'] ?? null ) || '' === trim( $binding['search_block_markup'] ) || strlen( $binding['search_block_markup'] ) > self::RUNTIME_DECLARATION_PAYLOAD_MAX_BYTES || ! is_string( $binding['role'] ?? null ) || ! in_array( $binding['role'], array( 'commerce_controls', 'commerce_collection', 'commerce_product_grid', 'commerce_listing', 'commerce_listing_control', 'commerce_cart', 'commerce_checkout', 'commerce_cart_link', 'order_lookup', 'commerce_add_to_cart_form', 'form' ), true ) || ( isset( $binding['control'] ) && ( ! is_string( $binding['control'] ) || '' === $binding['control'] ) ) ) {
			return null;
		}
		$normalized = array(
			'schema'              => 'generic/block-binding/v1',
			'source_path'         => $binding['source_path'],
			'search_block_markup' => $binding['search_block_markup'],
			'occurrence'          => $binding['occurrence'],
			'role'                => $binding['role'],
		);
		if ( isset( $binding['control'] ) ) {
			$normalized['control'] = $binding['control'];
		}
		// The producer's pre-projection anchor hash names which source fallback
		// this placement replaces, so keep it through normalization.
		$source_block_hash = $binding['projected_anchor']['source_block_hash'] ?? null;
		if ( is_string( $source_block_hash ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $source_block_hash ) ) {
			$normalized['projected_anchor'] = array( 'source_block_hash' => $source_block_hash );
			$source_occurrence              = $binding['projected_anchor']['source_occurrence'] ?? null;
			if ( is_int( $source_occurrence ) && $source_occurrence > 0 ) {
				$normalized['projected_anchor']['source_occurrence'] = $source_occurrence;
			}
			// Its span in the source document places the control inside its form.
			$source_span = self::source_span( $binding['projected_anchor']['source_position'] ?? null );
			if ( null !== $source_span ) {
				$normalized['projected_anchor']['source_position'] = array(
					'offset' => $source_span[0],
					'length' => $source_span[1] - $source_span[0],
				);
			}
		}
		if ( isset( $binding['superseded_runtime_selectors'] ) ) {
			if ( ! is_array( $binding['superseded_runtime_selectors'] ) || array() === $binding['superseded_runtime_selectors'] ) {
				return null;
			}
			$selectors = array_values( array_unique( $binding['superseded_runtime_selectors'] ) );
			foreach ( $selectors as $selector ) {
				if ( ! is_string( $selector ) || '' === trim( $selector ) || strlen( $selector ) > 1024 ) {
					return null;
				}
			}
			$normalized['superseded_runtime_selectors'] = $selectors;
		}
		return $normalized;
	}
}
