<?php
/**
 * Form provider manifest validation.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-presentation-overlay.php';
}
if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}

/**
 * Validates the forms manifest, and the producer layout, presentation,
 * topology and sibling-relation graphs each form carries, that the entity
 * materializer registry dispatches to.
 */
class Static_Site_Importer_Form_Manifest_Validator {
	/**
	 * Validate detected form runtime islands into a normalized forms manifest.
	 *
	 * Each form carries the preserved <form> fallback metadata (action/method
	 * form attributes plus the source control list). A form is only seedable when
	 * it exposes at least one control the provider can map; submit-only forms are
	 * rejected because they cannot reach feature parity.
	 *
	 * @param mixed $data Forms manifest data.
	 * @return array{forms:array<int,array<string,mixed>>,errors:array<int,array<string,string>>}
	 */
	public static function validate_forms_manifest( mixed $data ): array {
		$forms      = array();
		$errors     = array();
		$seen_forms = array();

		if ( ! is_array( $data ) ) {
			return array(
				'forms'  => array(),
				'errors' => array(
					array(
						'path'    => '$',
						'message' => 'forms_manifest must be an object or array of forms.',
					),
				),
			);
		}

		$rows = isset( $data['forms'] ) && is_array( $data['forms'] ) ? $data['forms'] : $data;

		$index = 0;
		foreach ( $rows as $form ) {
			$path_prefix = '$.forms[' . $index . ']';
			++$index;
			if ( ! is_array( $form ) ) {
				$errors[] = array(
					'path'    => $path_prefix,
					'message' => 'Form must be an object.',
				);
				continue;
			}

			if ( 'form' !== Static_Site_Importer_Form_Fallback_Contract::route( $form ) ) {
				continue; // Non-contact intents retain their commerce or preserved runtime route.
			}

			$controls = isset( $form['controls'] ) && is_array( $form['controls'] ) ? array_values( array_filter( $form['controls'], 'is_array' ) ) : array();
			$mappable = array_filter(
				$controls,
				static function ( array $control ): bool {
					$type = strtolower( trim( (string) ( $control['type'] ?? '' ) ) );
					$tag  = strtolower( trim( (string) ( $control['tag'] ?? '' ) ) );
					return ! in_array( $type, array( 'submit', 'hidden', 'reset', 'image', 'file', 'button' ), true ) && '' !== ( $type . $tag );
				}
			);

			if ( empty( $mappable ) ) {
				$errors[] = array(
					'path'    => $path_prefix . '.controls',
					'message' => 'Form must declare at least one mappable input control.',
				);
				continue;
			}

			$row = array(
				'selector'    => isset( $form['selector'] ) && is_scalar( $form['selector'] ) ? (string) $form['selector'] : '',
				'source_path' => isset( $form['source_path'] ) && is_scalar( $form['source_path'] ) ? (string) $form['source_path'] : '',
				'form'        => isset( $form['form'] ) && is_array( $form['form'] ) ? $form['form'] : array(),
				'controls'    => $controls,
				'form_intent' => Static_Site_Importer_Form_Fallback_Contract::intent( $form ),
			);
			foreach ( array( 'readable_blocks', 'choice_groups' ) as $fact ) {
				if ( is_array( $form[ $fact ] ?? null ) ) {
					$row[ $fact ] = $form[ $fact ];
				}
			}
			// Source HTML is inspected, never rendered, to retain description classes
			// that older producers omit from control metadata.
			if ( is_string( $form['html'] ?? null ) ) {
				$row['html'] = $form['html'];
			}
			$fallback_identity = $form['fallback_identity'] ?? $form['source_fallback_identity'] ?? $form['fallback_reconciliation_identity'] ?? '';
			if ( is_string( $fallback_identity ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $fallback_identity ) ) {
				$row['fallback_identity'] = $fallback_identity;
			}
			$replaced = Static_Site_Importer_Entity_Materializer_Registry::replaced_fallback_identities( $form );
			if ( array() !== $replaced ) {
				$row['replaced_fallback_identities'] = $replaced;
			}
			if ( array_key_exists( 'control_topology', $form ) ) {
				$topology = self::normalize_form_control_topology( $form['control_topology'], count( $controls ) );
				if ( isset( $topology['error'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.control_topology',
						'message' => $topology['error'],
					);
					continue;
				}
				if ( ! array_key_exists( 'topology', $topology ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.control_topology',
						'message' => 'Control topology normalization did not produce a topology.',
					);
					continue;
				}
				$row['control_topology'] = $topology['topology'];
			}
			if ( array_key_exists( 'sibling_relations', $form ) ) {
				$relations = self::normalize_form_sibling_relations( $form['sibling_relations'], count( $controls ) );
				if ( isset( $relations['error'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.sibling_relations',
						'message' => $relations['error'],
					);
					continue;
				}
				if ( ! array_key_exists( 'relations', $relations ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.sibling_relations',
						'message' => 'Sibling relation normalization did not produce relations.',
					);
					continue;
				}
				$row['sibling_relations'] = $relations['relations'];
			}
			if ( array_key_exists( 'layout_graph', $form ) ) {
				$graph = self::normalize_computed_layout_graph( $form['layout_graph'] );
				if ( isset( $graph['error'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.layout_graph',
						'message' => $graph['error'],
					);
					continue;
				}
				if ( ! array_key_exists( 'graph', $graph ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.layout_graph',
						'message' => 'Computed layout normalization did not produce a graph.',
					);
					continue;
				}
				$row['layout_graph'] = $graph['graph'];
			}
			if ( array_key_exists( 'steps', $form ) ) {
				$steps = self::normalize_form_steps( $form['steps'], $row['layout_graph'] ?? null );
				if ( ! isset( $steps['steps'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.steps',
						'message' => $steps['error'] ?? 'Form step normalization did not produce steps.',
					);
					continue;
				}
				$row['steps'] = $steps['steps'];
			}
			if ( array_key_exists( 'source_contract_losses', $form ) ) {
				// The producer withheld an exhausted source graph and named why. Carry
				// those names so the materializer reports a partial contract as partial.
				$source_losses = $form['source_contract_losses'];
				if ( ! is_array( $source_losses ) || ! array_is_list( $source_losses ) || array() === $source_losses || count( $source_losses ) > 32 || array_filter( $source_losses, static fn( $loss ): bool => ! is_string( $loss ) || '' === trim( $loss ) || strlen( $loss ) > 1100 ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.source_contract_losses',
						'message' => 'source_contract_losses must be a bounded list of producer diagnostics.',
					);
					continue;
				}
				$row['source_contract_losses'] = array_values( array_unique( $source_losses ) );
			}
			if ( array_key_exists( 'presentation_graph', $form ) ) {
				$presentation = self::normalize_form_presentation_graph( $form['presentation_graph'] );
				if ( isset( $presentation['error'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.presentation_graph',
						'message' => $presentation['error'],
					);
					continue;
				}
				if ( ! array_key_exists( 'graph', $presentation ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.presentation_graph',
						'message' => 'Form presentation normalization did not produce a graph.',
					);
					continue;
				}
				$row['presentation_graph'] = $presentation['graph'];
			}
			$form_key = Static_Site_Importer_Entity_Materializer_Registry::form_entity_key( $row );
			if ( isset( $seen_forms[ $form_key ] ) ) {
				$errors[] = array(
					'path'    => $path_prefix,
					'message' => 'fallback identity, or source_path and selector when unavailable, must identify one unique form.',
				);
				continue;
			}
			$seen_forms[ $form_key ] = true;
			if ( isset( $form['bindings'] ) ) {
				if ( ! is_array( $form['bindings'] ) || ! array_is_list( $form['bindings'] ) || empty( $form['bindings'] ) ) {
					$errors[] = array(
						'path'    => $path_prefix . '.bindings',
						'message' => 'bindings must be a non-empty list of canonical source-page replacement anchors.',
					);
					continue;
				}
				$bindings = array();
				foreach ( $form['bindings'] as $binding_index => $candidate ) {
					$binding = Static_Site_Importer_Entity_Materializer_Registry::normalize_block_binding( $candidate );
					if ( null === $binding || empty( $binding ) ) {
						$errors[] = array(
							'path'    => $path_prefix . '.bindings[' . $binding_index . ']',
							'message' => 'binding must be a canonical generic/block-binding/v1 source-page replacement anchor.',
						);
						continue;
					}
					$bindings[] = $binding;
				}
				if ( ! empty( $bindings ) ) {
					$row['bindings'] = $bindings;
				}
			}
			$forms[] = $row;
		}

		// Forms validate per row: a single unmappable form (for example a
		// submit-only search form) is rejected without discarding the other
		// mappable forms, so partial feature parity is still materialized.
		return array(
			'forms'  => $forms,
			'errors' => $errors,
		);
	}

	/**
	 * Admit a producer form layout graph.
	 *
	 * Blocks Engine owns the graph contract and validates it with
	 * FormLayoutGraphBuilder::assertValid(), including safe source identity.
	 * The importer adds only its own materialization policy: a truncated graph
	 * is incomplete evidence, presentation facts must be ones the provider can
	 * express, and diagnostics are bounded.
	 *
	 * @return array{graph?:array<string,mixed>,error?:string}
	 */
	private static function normalize_computed_layout_graph( mixed $candidate ): array {
		if ( ! is_array( $candidate ) ) {
			return array( 'error' => 'layout_graph must be a producer computed-layout graph.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid( $candidate );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'layout_graph violates the producer contract: ' . $error->getMessage() );
		}
		if ( $candidate['truncated'] ) {
			return array( 'error' => 'layout_graph is truncated.' );
		}
		$nodes = array();
		foreach ( $candidate['nodes'] as $node ) {
			$clean = array(
				'id'         => $node['id'],
				'kind'       => $node['kind'],
				'parent'     => $node['parent'] ?? null,
				'order'      => $node['order'],
				'source'     => $node['source'],
				'layout'     => $node['layout'],
				'provenance' => $node['provenance'],
			);
			if ( array_key_exists( 'presentation', $node ) ) {
				// Resolved presentation belongs to a source container element, never to
				// the provider-owned form root or a native control.
				$presentation = 'form' !== $node['id'] ? self::normalize_element_presentation( $node['presentation'] ) : array( 'error' => 'layout_graph presentation may only describe a source container element.' );
				if ( ! isset( $presentation['presentation'] ) ) {
					return array( 'error' => $presentation['error'] ?? 'layout_graph presentation normalization did not produce presentation facts.' );
				}
				$clean['presentation'] = $presentation['presentation'];
			}
			if ( array_key_exists( 'content', $node ) ) {
				$clean['content'] = $node['content'];
			}
			if ( isset( $node['for_control'] ) ) {
				$clean['for_control'] = $node['for_control'];
			}
			if ( array_key_exists( 'in_flow_children', $node ) ) {
				$clean['in_flow_children'] = $node['in_flow_children'];
			}
			if ( array_key_exists( 'foreign_content', $node ) ) {
				$clean['foreign_content'] = $node['foreign_content'];
			}
			if ( is_array( $node['sizing'] ?? null ) ) {
				$clean['sizing'] = $node['sizing'];
			}
			$nodes[] = $clean;
		}
		return array(
			'graph' => array(
				'schema'      => $candidate['schema'],
				'basis'       => $candidate['basis'],
				'truncated'   => false,
				'limits'      => $candidate['limits'],
				'nodes'       => $nodes,
				'variants'    => $candidate['variants'],
				'diagnostics' => array_slice( $candidate['diagnostics'], 0, 32 ),
			),
		);
	}

	/**
	 * Admit a producer step track (FormStepTrackDetector::assertValid()), whose
	 * track, panels and navigation name nodes of the form's own layout graph.
	 *
	 * @return array{steps?:array<string,mixed>,error?:string}
	 */
	private static function normalize_form_steps( mixed $candidate, ?array $layout_graph ): array {
		if ( ! is_array( $candidate ) || null === $layout_graph ) {
			return array( 'error' => 'steps must be a producer step track beside the layout_graph it references.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormStepTrackDetector::assertValid( $candidate, $layout_graph );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'steps violates the producer contract: ' . $error->getMessage() );
		}
		return array( 'steps' => $candidate );
	}

	/**
	 * Admit a producer form presentation graph.
	 *
	 * Blocks Engine owns the graph contract and validates it with
	 * FormPresentationGraphBuilder::assertValid(). The importer adds only its
	 * own materialization policy: a truncated graph is incomplete evidence, and
	 * every style fact must be one the provider layout overlay can express.
	 *
	 * @return array{graph?:array<string,mixed>,error?:string}
	 */
	private static function normalize_form_presentation_graph( mixed $candidate ): array {
		if ( ! is_array( $candidate ) ) {
			return array( 'error' => 'presentation_graph must be a producer form presentation graph.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid( $candidate );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'presentation_graph violates the producer contract: ' . $error->getMessage() );
		}
		if ( true === $candidate['truncated'] ) {
			return array( 'error' => 'presentation_graph is truncated and cannot be materialized.' );
		}
		$properties = Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map();
		$roles      = array_merge(
			...array_map(
				static fn( array $row ): array => array_values( array_intersect_key( $row, array_flip( array( 'control', 'label', 'required_marker' ) ) ) ),
				$candidate['controls']
			)
		);
		$roles      = array_merge( $roles, $candidate['control_containers'] ?? array() );
		// Control-row facts describe shared row geometry for native layouts (for
		// example product purchase rows); the provider overlay never paints them.
		$variants = array_filter( $candidate['variants'], static fn( array $variant ): bool => ! in_array( $variant['role'] ?? null, array( 'control_row', 'control_row_item' ), true ) );
		$styles   = array_merge( array_column( $roles, 'styles' ), array_column( $variants, 'style_patch' ) );
		foreach ( $styles as $role_styles ) {
			foreach ( array_keys( $role_styles ) as $key ) {
				if ( ! isset( $properties[ $key ] ) ) {
					return array( 'error' => 'presentation_graph contains a style fact the provider cannot materialize.' );
				}
			}
		}

		return array( 'graph' => $candidate );
	}

	/**
	 * Admit a producer control topology.
	 *
	 * Blocks Engine owns the contract (FormControlTopologyBuilder::assertValid());
	 * the importer refuses a truncated topology, which cannot preserve parentage.
	 *
	 * @return array{topology?:array<string,mixed>,error?:string}
	 */
	private static function normalize_form_control_topology( mixed $candidate, int $control_count ): array {
		if ( ! is_array( $candidate ) ) {
			return array( 'error' => 'control_topology must be a producer control topology.' );
		}
		if ( true === ( $candidate['truncated'] ?? false ) ) {
			return array( 'error' => 'control_topology is truncated and cannot preserve source control parentage.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertValid( $candidate, $control_count );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'control_topology violates the producer contract: ' . $error->getMessage() );
		}
		foreach ( $candidate['nodes'] as $index => $node ) {
			if ( isset( $node['legend'] ) ) {
				$candidate['nodes'][ $index ]['legend'] = trim( preg_replace( '/\s+/', ' ', $node['legend'] ) ?? '' );
			}
			$candidate['nodes'][ $index ]['parent'] = $node['parent'] ?? null;
		}
		return array( 'topology' => $candidate );
	}

	/**
	 * Admit producer sibling relations (FormControlTopologyBuilder::assertSiblingRelations());
	 * the importer refuses truncated relations, which cannot preserve adjacency.
	 *
	 * @return array{relations?:array<string,mixed>,error?:string}
	 */
	private static function normalize_form_sibling_relations( mixed $candidate, int $control_count ): array {
		if ( ! is_array( $candidate ) ) {
			return array( 'error' => 'sibling_relations must be producer sibling relations.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertSiblingRelations( $candidate, $control_count );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'sibling_relations violates the producer contract: ' . $error->getMessage() );
		}
		if ( $candidate['truncated'] ) {
			return array( 'error' => 'sibling_relations is truncated and cannot preserve direct source adjacency.' );
		}
		return array( 'relations' => $candidate );
	}

	/**
	 * Admit the resolved source presentation a v3 graph attaches to a container.
	 *
	 * Blocks Engine owns the envelope contract through
	 * FormPresentationGraphBuilder::assertElement(); the importer refuses a
	 * truncated presentation and any style the provider overlay cannot express.
	 *
	 * @return array{presentation?:array<string,mixed>,error?:string}
	 */
	private static function normalize_element_presentation( mixed $candidate ): array {
		if ( ! is_array( $candidate ) ) {
			return array( 'error' => 'layout_graph element presentation must be a producer element presentation.' );
		}
		try {
			\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertElement( $candidate );
		} catch ( InvalidArgumentException $error ) {
			return array( 'error' => 'layout_graph element presentation violates the producer contract: ' . $error->getMessage() );
		}
		if ( false !== $candidate['truncated'] ) {
			return array( 'error' => 'layout_graph element presentation is truncated.' );
		}
		$properties = Static_Site_Importer_Form_Presentation_Overlay::presentation_property_map();
		foreach ( array_merge( array( $candidate['styles'] ), array_column( $candidate['variants'], 'styles' ) ) as $styles ) {
			if ( array_diff_key( $styles, $properties ) ) {
				return array( 'error' => 'layout_graph element presentation contains a style the provider cannot materialize.' );
			}
		}
		return array( 'presentation' => $candidate );
	}
}
