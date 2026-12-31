<?php
/**
 * Validates provider entity bindings before any runtime materialization begins.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-static-site-importer-classic-theme-projection.php';
require_once __DIR__ . '/class-static-site-importer-diagnostic-loss-classes.php';

final class Static_Site_Importer_Runtime_Entity_Binding_Validation {
	/**
	 * Validate classic source identities, giving preflight declarations priority over recovered fallbacks.
	 *
	 * @param array      $projection         Original classic source projection.
	 * @param array      $lifecycle          Lifecycle with all current declarations.
	 * @param array      $args               Materialization arguments.
	 * @param array|null $preflight_entities Declarations retained before seeding, or null for initial preflight.
	 */
	public static function preflight_classic_runtime_entity_bindings( array $projection, array $lifecycle, array $args, ?array $preflight_entities = null ) {
		// Classic fallback recovery adds synthetic declarations, not new selectors
		// to existing declarations. Skip a second DOM walk when nothing was added.
		if ( null !== $preflight_entities && ! array_diff_key( $lifecycle['entities'], $preflight_entities ) ) {
			return true;
		}
		$claims = array();
		foreach ( $lifecycle['entities'] as $declaration_id => $prepared ) {
			$waiver_arg = (string) ( $prepared['adapter']['waiver_arg'] ?? '' );
			if ( '' !== $waiver_arg && ! empty( $args[ $waiver_arg ] ) ) {
				continue;
			}
			$collection = $prepared['adapter']['entity_collection'] ?? ( isset( $prepared['manifest']['products'] ) ? 'products' : 'forms' );
			foreach ( $prepared['manifest'][ $collection ] ?? array() as $entity_index => $entity ) {
				if ( ! is_array( $entity ) || ! empty( $entity['classic_binding_omitted'] ) || Static_Site_Importer_Entity_Materializer_Registry::is_catalog_only_product( $collection, $entity ) ) {
					continue;
				}
				$source   = (string) ( $entity['source_path'] ?? '' );
				$selector = (string) ( $entity['selector'] ?? '' );
				if ( '' === $source || '' === $selector ) {
					return new WP_Error( 'static_site_importer_classic_html_binding_invalid', 'Classic provider entity lacks a canonical leaf source selector.' );
				}
				$binding  = array(
					'source_path' => $source,
					'occurrence'  => 1,
				);
				$claims[] = self::claim( $prepared, $collection, $declaration_id, $entity_index, null, $entity, $binding ) + array(
					'recovered' => null !== $preflight_entities && ! isset( $preflight_entities[ $declaration_id ] ),
				);
			}
		}
		$ranges = Static_Site_Importer_Classic_Theme_Projection::binding_ranges( $projection, $claims );
		if ( is_wp_error( $ranges ) ) {
			return $ranges;
		}
		$result = self::arbitrate( $lifecycle, $ranges );
		foreach ( ( $result['lifecycle'] ?? $lifecycle )['entities'] as $id => $prepared ) {
			$waiver_arg = (string) ( $prepared['adapter']['waiver_arg'] ?? '' );
			if ( '' !== $waiver_arg && ! empty( $args[ $waiver_arg ] ) ) {
				continue;
			}
			if ( ! is_callable( $prepared['adapter']['classic_binding_callback'] ?? null ) ) {
				return new WP_Error( 'static_site_importer_classic_provider_render_unavailable', 'Classic provider entity lacks an adapter-owned server render callback.', array( 'declaration_id' => $id ) );
			}
		}
		return $result;
	}

	/** Verify every source anchor, then return true or a pruned lifecycle with loss diagnostics. */
	public static function preflight_runtime_entity_binding_anchors( array $plan, array $lifecycle, array $args ) {
		$documents = Static_Site_Importer_Site_Plan_Preparation::runtime_binding_documents( $plan );
		$ranges    = array();
		foreach ( $lifecycle['entities'] as $declaration_id => $prepared ) {
			$waiver_arg = (string) ( $prepared['adapter']['waiver_arg'] ?? '' );
			if ( '' !== $waiver_arg && ! empty( $args[ $waiver_arg ] ) ) {
				continue;
			}
			$collection = (string) ( $prepared['adapter']['entity_collection'] ?? '' );
			foreach ( $prepared['manifest'][ $collection ] ?? array() as $entity_index => $entity ) {
				$entity_bindings = is_array( $entity ) && is_array( $entity['bindings'] ?? null ) ? $entity['bindings'] : array();
				foreach ( $entity_bindings as $binding_index => $binding ) {
					if ( empty( $binding ) ) {
						continue;
					}
					$source   = $binding['source_path'];
					$document = $documents[ $source ] ?? null;
					$page     = null === $document ? array() : $plan[ $document['group'] ][ $document['index'] ];
					if ( ! empty( $page['skip_materialization'] ) ) {
						return new WP_Error(
							'static_site_importer_runtime_binding_target_protected',
							'A provider binding targets a protected page that cannot be materialized.',
							array(
								'status'         => 'rejected',
								'declaration_id' => $declaration_id,
							)
						);
					}
					$content    = (string) ( $page['resolved_block_markup'] ?? '' );
					$search     = (string) $binding['search_block_markup'];
					$length     = strlen( $search );
					$start      = 0;
					$end        = 0;
					$occurrence = (int) $binding['occurrence'];
					for ( $i = 0; $i < $occurrence; ++$i ) {
						$start = '' === $search ? false : strpos( $content, $search, $end );
						if ( false === $start ) {
							return new WP_Error(
								'static_site_importer_runtime_binding_cardinality_mismatch',
								'A canonical provider binding does not have its declared source-page occurrence.',
								array(
									'status'         => 'rejected',
									'declaration_id' => $declaration_id,
								)
							);
						}
						$end = $start + $length;
					}
					$ranges[] = self::claim( $prepared, $collection, $declaration_id, $entity_index, $binding_index, $entity, $binding ) + array(
						'document'  => $source,
						'start'     => $start,
						'end'       => $end,
						'shared'    => 'commerce_collection' === ( $binding['role'] ?? '' ) ? $occurrence : 0,
						'recovered' => ! empty( $binding['recovered_product_form_anchor'] ),
					);
				}
			}
		}
		return self::arbitrate( $lifecycle, $ranges );
	}

	/** Describe an individual claim, retaining its original manifest position. */
	private static function claim( array $prepared, string $collection, string $declaration_id, int|string $entity_index, int|string|null $binding_index, array $entity, array $binding ): array {
		return array(
			'declaration_id' => $declaration_id,
			'collection'     => $collection,
			'entity_index'   => $entity_index,
			'binding_index'  => $binding_index,
			'entity_type'    => (string) ( $prepared['adapter']['entity_type'] ?? $collection ),
			'source_path'    => $binding['source_path'],
			'occurrence'     => $binding['occurrence'],
			'selector'       => (string) ( $binding['selector'] ?? $binding['product_form_fallback']['selector'] ?? $binding['product_grid_fallback']['selector'] ?? $entity['selector'] ?? $binding['superseded_runtime_selectors'][0] ?? $entity['source_selectors'][0] ?? '' ),
		);
	}

	/** Select largest first; PHP's stable sort keeps declaration order for equal sizes. */
	private static function arbitrate( array $lifecycle, array $ranges ) {
		// Late catalog-only recovery must not displace a preflight winner whose
		// provider already ran. Original declarations still compete by size.
		usort(
			$ranges,
			static function ( array $a, array $b ): int {
				$recovery_order = (int) ( $a['recovered'] ?? false ) <=> (int) ( $b['recovered'] ?? false );
				return 0 !== $recovery_order ? $recovery_order : ( $b['end'] - $b['start'] ) <=> ( $a['end'] - $a['start'] );
			}
		);
		$accepted    = array();
		$affected    = array();
		$diagnostics = array();
		foreach ( $ranges as $claim ) {
			$document = $claim['document'];
			foreach ( $accepted[ $document ] ?? array() as $winner ) {
				if ( $claim['start'] >= $winner['end'] || $claim['end'] <= $winner['start'] ) {
					continue;
				}
				// Shared collection members represent one replacement, not rival controls.
				if ( ! empty( $claim['shared'] ) && ( $winner['shared'] ?? 0 ) === $claim['shared'] && $claim['start'] === $winner['start'] && $claim['end'] === $winner['end'] ) {
					continue 2;
				}
				$diagnostics[]                        = self::omit_claim( $lifecycle, $claim, $winner );
				$affected[ $claim['declaration_id'] ] = $claim['collection'];
				continue 2;
			}
			$accepted[ $document ][] = $claim;
		}
		if ( empty( $diagnostics ) ) {
			return true;
		}
		foreach ( $affected as $id => $collection ) {
			$entities =& $lifecycle['entities'][ $id ]['manifest'][ $collection ];
			if ( empty( $entities ) ) {
				// Do not dispatch a provider whose last row was omitted.
				unset( $lifecycle['entities'][ $id ] );
				continue;
			}
			$entities = array_values( $entities );
			foreach ( $entities as &$entity ) {
				if ( is_array( $entity['bindings'] ?? null ) ) {
					$entity['bindings'] = array_values( $entity['bindings'] );
				}
			}
			unset( $entity );
		}
		return array(
			'lifecycle'   => $lifecycle,
			'diagnostics' => $diagnostics,
		);
	}

	/** Identity of an exact block occurrence, independent of its provider role. */
	public static function block_anchor_key( array $binding ): string {
		return hash( 'sha256', $binding['source_path'] . "\n" . $binding['occurrence'] . "\n" . $binding['search_block_markup'] );
	}

	/** Remove the losing control before the provider sees its manifest. */
	private static function omit_claim( array &$lifecycle, array $claim, array $winner ): array {
		$declaration_id = $claim['declaration_id'];
		$collection     = $claim['collection'];
		$entity_index   = $claim['entity_index'];
		$binding_index  = $claim['binding_index'];
		$entities       =& $lifecycle['entities'][ $declaration_id ]['manifest'][ $collection ];
		if ( null === $binding_index ) {
			// Classic binds the entity selector itself. A catalog product can still seed.
			if ( 'products' === $collection ) {
				$entities[ $entity_index ]['classic_binding_omitted'] = true;
			} else {
				unset( $entities[ $entity_index ] );
			}
		} else {
			$binding = $entities[ $entity_index ]['bindings'][ $binding_index ];
			if ( 'products' === $collection && empty( $claim['recovered'] ) ) {
				$lifecycle['omitted_product_anchors'][ self::block_anchor_key( $binding ) ] = true;
			}
			unset( $entities[ $entity_index ]['bindings'][ $binding_index ] );
			if ( empty( $entities[ $entity_index ]['bindings'] ) && 'products' !== $collection ) {
				unset( $entities[ $entity_index ] );
			}
		}
		$code  = Static_Site_Importer_Diagnostic_Loss_Classes::OVERLAPPING_PROVIDER_BINDING;
		$phase = empty( $claim['recovered'] ) ? 'declared' : 'recovered';
		return array(
			'id'               => $code . '-' . hash( 'sha256', "$phase\n$declaration_id\n$entity_index\n$binding_index" ),
			'code'             => $code,
			'type'             => 'static-site-importer',
			'severity'         => 'error',
			'stage'            => 'entity_materialization',
			'source_path'      => $claim['source_path'],
			'entity_type'      => $claim['entity_type'],
			'selector'         => $claim['selector'],
			'kept_entity_type' => $winner['entity_type'],
			'kept_selector'    => $winner['selector'],
			'reason_code'      => $code,
			'message'          => "Skipped the {$claim['entity_type']} binding ({$claim['selector']}) in {$claim['source_path']} because it overlaps the {$winner['entity_type']} binding ({$winner['selector']}).",
		);
	}
}
