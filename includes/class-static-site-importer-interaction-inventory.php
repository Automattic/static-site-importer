<?php
/**
 * Captured-interaction inventory for import diagnostics.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Diagnostic_Projection' ) ) {
	require_once __DIR__ . '/class-static-site-importer-diagnostic-projection.php';
}

/**
 * Counts captured interaction states from the Data Liberation sidecar and
 * diagnoses the members the imported representation omitted.
 */
final class Static_Site_Importer_Interaction_Inventory {
	private const SOURCE_INTERACTIVITY_SCHEMA = 'blocks-engine-capture/source-interactivity/v1';

	/**
	 * Count captured interaction states from the Data Liberation sidecar and
	 * diagnose members the imported representation omitted.
	 *
	 * Absence, an empty envelope, a legacy schema string, or malformed JSON are
	 * not errors: they yield a zero count and no diagnostic. Residual loss is
	 * counted once per omitted member: Blocks Engine per-member diagnostics win
	 * when present, otherwise the sidecar and materialized `core/tab-panel`
	 * counts are reconciled. Capture-side `click-failed` stays a gap. A
	 * selectable-set `no-dialog` probe disproved a shared region, so the static
	 * HTML already holds the content and it is not an unsupported loss. Other
	 * `no-dialog` outcomes remain capture gaps, distinct from importer-side
	 * unmaterialized captured members.
	 *
	 * @param array<string,mixed> $artifact Source website artifact.
	 * @param array<string,mixed> $plan     Canonical WordPress site plan.
	 * @param object|null         $reader   Source payload reader.
	 * @param array<int,array<string,mixed>> $dropped Dropped script rows.
	 * @return array{recorded_state_count:int,captured_state_count:int,unrepresented_member_count:int,status_counts:array<string,int>,diagnostics:array<int,array<string,mixed>>}
	 */
	public static function captured_interaction_inventory( array $artifact, array $plan = array(), ?object $reader = null, array $dropped = array() ): array {
		$inventory = self::interaction_states_inventory( $artifact, $plan );
		$reports   = is_array( $artifact['reports'] ?? null ) ? $artifact['reports'] : array();
		if ( ! in_array( 'source-interactivity.json', $reports, true ) || ! in_array( 'capture-receipt.json', $reports, true ) ) {
			return $inventory;
		}

		$receipt = self::capture_report( $artifact, 'capture-receipt.json', $reader );
		if ( 'blocks-engine-capture/capture-receipt/v1' !== ( $receipt['schema'] ?? null )
			|| self::SOURCE_INTERACTIVITY_SCHEMA !== ( $receipt['sourceInteractivity']['schema'] ?? null )
			|| 'source-interactivity.json' !== ( $receipt['sourceInteractivity']['path'] ?? null )
			|| ! is_array( $receipt['routes'] ?? null ) ) {
			return $inventory;
		}
		$report = self::capture_report( $artifact, 'source-interactivity.json', $reader );
		if ( self::SOURCE_INTERACTIVITY_SCHEMA !== ( $report['schema'] ?? null ) || ! is_array( $report['pages'] ?? null ) ) {
			return $inventory;
		}

		$urls = array();
		foreach ( $report['pages'] as $page ) {
			if ( 'unreproduced' === ( $page['status'] ?? null ) && is_string( $page['url'] ?? null ) && '' !== $page['url'] ) {
				$urls[ $page['url'] ] = true;
			}
		}

		// Prefer specific interaction omissions and empty script targets on the same page.
		$covered = self::reported_interaction_candidate_paths( $plan );
		foreach ( $inventory['diagnostics'] as $row ) {
			$covered[ $row['source_path'] ] = true;
		}
		foreach ( $dropped as $row ) {
			if ( ! empty( $row['content_targets'] ) && is_string( $row['path'] ?? null ) ) {
				$covered[ $row['path'] ] = true;
			}
		}

		$imported = self::interaction_route_index( $plan )['by_source'];
		foreach ( $receipt['routes'] as $route ) {
			$path = $route['path'] ?? null;
			$url  = $route['url'] ?? null;
			if ( ! is_string( $url ) || ! is_string( $path ) || ! isset( $urls[ $url ], $imported[ $path ] ) || isset( $covered[ $path ] ) ) {
				continue;
			}
			$covered[ $path ]           = true;
			$inventory['diagnostics'][] = array(
				'type'        => 'source_interactivity_unreproduced',
				'code'        => 'source_interactivity_unreproduced',
				'severity'    => 'warning',
				'source_path' => $path,
				'message'     => 'Some interactions on this page may not work as expected. Before publishing, try the controls and compare the results with the original page.',
			);
		}
		return $inventory;
	}

	/** Read optional evidence through the same bounded transport as the compiler. */
	private static function capture_report( array $artifact, string $path, ?object $reader ): array {
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ( $file['path'] ?? null ) === $path ) {
				$bytes = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
				$data  = is_string( $bytes ) ? json_decode( $bytes, true ) : null;
				return is_array( $data ) ? $data : array();
			}
		}
		return array();
	}

	/**
	 * Count only recorded states, independently of page-level source signals.
	 *
	 * @return array{recorded_state_count:int,captured_state_count:int,unrepresented_member_count:int,status_counts:array<string,int>,diagnostics:array<int,array<string,mixed>>}
	 */
	private static function interaction_states_inventory( array $artifact, array $plan ): array {
		$empty = array(
			'recorded_state_count'       => 0,
			'captured_state_count'       => 0,
			'unrepresented_member_count' => 0,
			'status_counts'              => array(
				'captured'     => 0,
				'click-failed' => 0,
				'no-dialog'    => 0,
			),
			'diagnostics'                => array(),
		);

		$route_index    = self::interaction_route_index( $plan );
		$reported_paths = self::reported_interaction_candidate_paths( $plan );
		$by_path        = array();
		$payload        = self::interaction_states_payload( $artifact );
		if ( null !== $payload ) {
			foreach ( self::interaction_state_pages( $payload ) as $page ) {
				if ( ! is_array( $page ) ) {
					continue;
				}
				$source_path = self::interaction_source_path( $page, $route_index );
				$states      = isset( $page['states'] ) && is_array( $page['states'] ) ? $page['states'] : array();
				foreach ( $states as $state ) {
					if ( ! is_array( $state ) ) {
						continue;
					}
					if ( ! isset( $by_path[ $source_path ] ) ) {
						$by_path[ $source_path ] = self::empty_interaction_path_row();
					}
					$status = self::interaction_state_status( $state );
					++$by_path[ $source_path ]['recorded'];
					$by_path[ $source_path ]['status_counts'][ $status ] = (int) ( $by_path[ $source_path ]['status_counts'][ $status ] ?? 0 ) + 1;
					$kind = isset( $state['kind'] ) && is_scalar( $state['kind'] ) ? sanitize_key( (string) $state['kind'] ) : '';
					if ( '' !== $kind ) {
						$by_path[ $source_path ]['kind_counts'][ $kind ] = (int) ( $by_path[ $source_path ]['kind_counts'][ $kind ] ?? 0 ) + 1;
					}
					if ( 'captured' === $status ) {
						++$by_path[ $source_path ]['captured'];
						if ( 'selectable-set' === $kind ) {
							++$by_path[ $source_path ]['captured_selectable'];
						}
					} elseif ( self::interaction_state_is_capture_gap( $status, $kind ) ) {
						++$by_path[ $source_path ]['capture_gap'];
					}
				}
			}
		}

		foreach ( self::interaction_producer_omission_counts( $plan, $route_index ) as $source_path => $omission ) {
			if ( ! isset( $by_path[ $source_path ] ) ) {
				$by_path[ $source_path ] = self::empty_interaction_path_row();
			}
			$by_path[ $source_path ]['be_failed']    = $omission['failed'];
			$by_path[ $source_path ]['be_truncated'] = $omission['truncated'];
			if ( 0 === (int) $by_path[ $source_path ]['recorded'] ) {
				foreach ( $omission['status_counts'] as $status => $count ) {
					if ( '' === $status || $count < 1 ) {
						continue;
					}
					$by_path[ $source_path ]['status_counts'][ $status ] = (int) ( $by_path[ $source_path ]['status_counts'][ $status ] ?? 0 ) + $count;
				}
			}
		}
		foreach ( self::interaction_tab_panel_counts( $plan ) as $source_path => $tab_panels ) {
			if ( ! isset( $by_path[ $source_path ] ) ) {
				$by_path[ $source_path ] = self::empty_interaction_path_row();
			}
			$by_path[ $source_path ]['tab_panels'] = $tab_panels;
		}

		if ( array() === $by_path ) {
			return $empty;
		}

		ksort( $by_path, SORT_STRING );

		$recorded      = 0;
		$captured      = 0;
		$status_counts = $empty['status_counts'];
		$diagnostics   = array();
		foreach ( $by_path as $source_path => $row ) {
			$recorded += $row['recorded'];
			$captured += $row['captured'];
			foreach ( $row['status_counts'] as $status => $count ) {
				$status_counts[ $status ] = (int) ( $status_counts[ $status ] ?? 0 ) + $count;
			}
			ksort( $row['status_counts'], SORT_STRING );
			ksort( $row['kind_counts'], SORT_STRING );

			$capture_gap          = $row['be_failed'] > 0 ? $row['be_failed'] : $row['capture_gap'];
			$other_unmaterialized = max( 0, $row['captured'] - $row['captured_selectable'] );
			if ( $row['tab_panels'] > 0 ) {
				$selectable_unmaterialized = $row['captured_selectable'] > 0
					? max( 0, $row['captured_selectable'] - $row['tab_panels'] )
					: $row['be_truncated'];
			} elseif ( $row['be_failed'] > 0 || $row['be_truncated'] > 0 ) {
				$selectable_unmaterialized = $row['be_truncated'];
			} elseif ( $row['captured_selectable'] > 0 ) {
				$selectable_unmaterialized = $row['captured_selectable'];
			} else {
				$selectable_unmaterialized = $row['captured'];
				$other_unmaterialized      = 0;
			}
			$importer_unmaterialized = $selectable_unmaterialized + $other_unmaterialized;

			if ( isset( $reported_paths[ $source_path ] ) ) {
				continue;
			}
			if ( $capture_gap > 0 ) {
				$diagnostics[] = self::interaction_candidate_diagnostic(
					$source_path,
					Static_Site_Importer_Report_Diagnostics::CAPTURED_INTERACTION_CAPTURE_GAP_REASON,
					sprintf(
						'Source path %1$s recorded %2$d capture-side interaction outcome(s) that did not produce region content.',
						$source_path,
						$capture_gap
					),
					0,
					$capture_gap,
					array(
						'status_counts'  => self::stable_interaction_status_counts( $row['status_counts'] ),
						'kind_counts'    => $row['kind_counts'],
						'omission_class' => 'capture_side',
					)
				);
			}
			if ( $importer_unmaterialized > 0 ) {
				$diagnostics[] = self::interaction_candidate_diagnostic(
					$source_path,
					Static_Site_Importer_Report_Diagnostics::CAPTURED_INTERACTION_UNMATERIALIZED_REASON,
					sprintf(
						'Source path %1$s captured %2$d interaction state(s) that conversion did not materialize.',
						$source_path,
						$importer_unmaterialized
					),
					$importer_unmaterialized,
					$importer_unmaterialized,
					array(
						'status_counts'  => self::stable_interaction_status_counts( $row['status_counts'] ),
						'kind_counts'    => $row['kind_counts'],
						'omission_class' => 'importer',
					)
				);
			}
		}

		ksort( $status_counts, SORT_STRING );

		$unrepresented = 0;
		foreach ( $diagnostics as $diagnostic ) {
			$unrepresented += max( 0, (int) ( $diagnostic['recorded_state_count'] ?? 0 ) );
		}

		return array(
			'recorded_state_count'       => $recorded,
			'captured_state_count'       => $captured,
			'unrepresented_member_count' => $unrepresented,
			'status_counts'              => $status_counts,
			'diagnostics'                => $diagnostics,
		);
	}

	/**
	 * Decode the captured-interactions sidecar from artifact files.
	 *
	 * @param array<string,mixed> $artifact Source website artifact.
	 * @return array<string,mixed>|null
	 */
	private static function interaction_states_payload( array $artifact ): ?array {
		$files = Static_Site_Importer_Diagnostic_Projection::artifact_file_contents( $artifact );
		$paths = array_keys( $files );
		sort( $paths, SORT_STRING );
		$chosen = '';
		foreach ( $paths as $path ) {
			$normalized = str_replace( '\\', '/', (string) $path );
			$base       = basename( $normalized );
			if ( 'interaction-states.json' === $base ) {
				$chosen = $path;
				break;
			}
		}
		if ( '' === $chosen || ! isset( $files[ $chosen ] ) ) {
			return null;
		}
		$raw = trim( (string) $files[ $chosen ] );
		if ( '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Normalize envelope, legacy page, or list-shaped captured-interaction payloads.
	 *
	 * @param array<array-key,mixed> $payload Decoded sidecar.
	 * @return array<int,mixed>
	 */
	private static function interaction_state_pages( array $payload ): array {
		if ( isset( $payload['pages'] ) && is_array( $payload['pages'] ) ) {
			return array_values( $payload['pages'] );
		}
		if ( isset( $payload['states'] ) && is_array( $payload['states'] ) ) {
			return array( $payload );
		}
		if ( array_is_list( $payload ) ) {
			return $payload;
		}

		return array();
	}

	/**
	 * Index plan pages so capture URLs can resolve to importer source paths.
	 *
	 * @param array<string,mixed> $plan Canonical WordPress site plan.
	 * @return array{by_route:array<string,string>,by_source:array<string,string>}
	 */
	private static function interaction_route_index( array $plan ): array {
		$index = array(
			'by_route'  => array(),
			'by_source' => array(),
		);
		foreach ( isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array() as $page ) {
			if ( ! is_array( $page ) || ! is_scalar( $page['source_path'] ?? null ) ) {
				continue;
			}
			$source_path                        = (string) $page['source_path'];
			$index['by_source'][ $source_path ] = $source_path;
			if ( is_array( $page['route'] ?? null ) && is_scalar( $page['route']['path'] ?? null ) ) {
				$index['by_route'][ self::canonical_interaction_route( (string) $page['route']['path'] ) ] = $source_path;
			}
		}

		return $index;
	}

	/**
	 * Source paths that already carry an interaction_candidate diagnostic.
	 *
	 * @param array<string,mixed> $plan Canonical WordPress site plan.
	 * @return array<string,true>
	 */
	private static function reported_interaction_candidate_paths( array $plan ): array {
		$paths = array();
		foreach ( isset( $plan['diagnostics'] ) && is_array( $plan['diagnostics'] ) ? $plan['diagnostics'] : array() as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$type = sanitize_key( (string) ( $diagnostic['type'] ?? $diagnostic['kind'] ?? $diagnostic['code'] ?? '' ) );
			if ( Static_Site_Importer_Report_Diagnostics::INTERACTION_CANDIDATE_TYPE !== $type ) {
				continue;
			}
			$source_path = isset( $diagnostic['source_path'] ) && is_scalar( $diagnostic['source_path'] ) ? (string) $diagnostic['source_path'] : '';
			if ( '' !== $source_path ) {
				$paths[ $source_path ] = true;
			}
		}

		return $paths;
	}

	/**
	 * @return array{recorded:int,captured:int,captured_selectable:int,capture_gap:int,be_failed:int,be_truncated:int,tab_panels:int,status_counts:array<string,int>,kind_counts:array<string,int>}
	 */
	private static function empty_interaction_path_row(): array {
		return array(
			'recorded'            => 0,
			'captured'            => 0,
			'captured_selectable' => 0,
			'capture_gap'         => 0,
			'be_failed'           => 0,
			'be_truncated'        => 0,
			'tab_panels'          => 0,
			'status_counts'       => array(),
			'kind_counts'         => array(),
		);
	}

	/**
	 * Count Blocks Engine per-member selectable-set omissions without double-counting
	 * the same producer row from plan and compiler diagnostic lists.
	 *
	 * @param array<string,mixed> $plan Canonical WordPress site plan.
	 * @param array{by_route:array<string,string>,by_source:array<string,string>} $index Plan route index.
	 * @return array<string,array{failed:int,truncated:int,status_counts:array<string,int>}>
	 */
	private static function interaction_producer_omission_counts( array $plan, array $index ): array {
		$counts = array();
		$seen   = array();
		foreach ( array( $plan['diagnostics'] ?? array(), $plan['compiler_diagnostics'] ?? array() ) as $list ) {
			if ( ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $offset => $diagnostic ) {
				if ( ! is_array( $diagnostic ) ) {
					continue;
				}
				$code = self::interaction_producer_omission_code( $diagnostic );
				if ( '' === $code || self::interaction_diagnostic_is_rejected_selectable_set( $diagnostic, $code ) ) {
					continue;
				}
				$source_path = self::interaction_diagnostic_source_path( $diagnostic, $index );
				$fingerprint = implode(
					"\0",
					array(
						$code,
						$source_path,
						(string) ( $diagnostic['message'] ?? '' ),
						(string) ( $diagnostic['id'] ?? $offset ),
					)
				);
				if ( isset( $seen[ $fingerprint ] ) ) {
					continue;
				}
				$seen[ $fingerprint ] = true;
				if ( ! isset( $counts[ $source_path ] ) ) {
					$counts[ $source_path ] = array(
						'failed'        => 0,
						'truncated'     => 0,
						'status_counts' => array(),
					);
				}
				$delta = self::interaction_diagnostic_member_count( $diagnostic );
				if ( 'captured_selectable_set_member_failed' === $code ) {
					$counts[ $source_path ]['failed'] += $delta;
				} else {
					$counts[ $source_path ]['truncated'] += $delta;
				}
				$status = self::interaction_diagnostic_status( $diagnostic );
				if ( '' !== $status ) {
					$counts[ $source_path ]['status_counts'][ $status ] = (int) ( $counts[ $source_path ]['status_counts'][ $status ] ?? 0 ) + $delta;
				}
			}
		}

		return $counts;
	}

	/**
	 * @param array<string,mixed> $plan Canonical WordPress site plan.
	 * @return array<string,int>
	 */
	private static function interaction_tab_panel_counts( array $plan ): array {
		$counts = array();
		foreach ( isset( $plan['pages'] ) && is_array( $plan['pages'] ) ? $plan['pages'] : array() as $page ) {
			if ( ! is_array( $page ) || ! is_scalar( $page['source_path'] ?? null ) ) {
				continue;
			}
			$source_path = (string) $page['source_path'];
			$markup      = '';
			foreach ( array( 'resolved_block_markup', 'canonical_block_markup', 'materialized_block_markup' ) as $field ) {
				if ( isset( $page[ $field ] ) && is_string( $page[ $field ] ) && '' !== $page[ $field ] ) {
					$markup = $page[ $field ];
					break;
				}
			}
			$tab_panels = self::interaction_tab_panel_count( $markup );
			if ( $tab_panels > 0 ) {
				$counts[ $source_path ] = $tab_panels;
			}
		}

		return $counts;
	}

	/**
	 * @param array<string,mixed> $diagnostic Producer or importer diagnostic.
	 */
	private static function interaction_producer_omission_code( array $diagnostic ): string {
		foreach ( array( 'code', 'reason_code', 'type', 'kind' ) as $key ) {
			if ( ! isset( $diagnostic[ $key ] ) || ! is_scalar( $diagnostic[ $key ] ) ) {
				continue;
			}
			$code = sanitize_key( (string) $diagnostic[ $key ] );
			if ( in_array(
				$code,
				array(
					'captured_selectable_set_member_failed',
					'captured_selectable_set_member_truncated',
					'captured_selectable_set_bounded',
				),
				true
			) ) {
				return $code;
			}
		}

		return '';
	}

	/**
	 * @param array<string,mixed> $diagnostic Producer diagnostic.
	 * @param array{by_route:array<string,string>,by_source:array<string,string>} $index Plan route index.
	 */
	private static function interaction_diagnostic_source_path( array $diagnostic, array $index ): string {
		$candidates = array();
		foreach ( array( 'source_path', 'source', 'path' ) as $key ) {
			if ( isset( $diagnostic[ $key ] ) && is_scalar( $diagnostic[ $key ] ) && '' !== trim( (string) $diagnostic[ $key ] ) ) {
				$candidates[] = trim( (string) $diagnostic[ $key ] );
			}
		}
		$context = isset( $diagnostic['context'] ) && is_array( $diagnostic['context'] ) ? $diagnostic['context'] : array();
		foreach ( array( 'source_path', 'sourcePath', 'path' ) as $key ) {
			if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) && '' !== trim( (string) $context[ $key ] ) ) {
				$candidates[] = trim( (string) $context[ $key ] );
			}
		}
		foreach ( $candidates as $path ) {
			if ( isset( $index['by_source'][ $path ] ) ) {
				return $index['by_source'][ $path ];
			}
			$route = self::canonical_interaction_route( $path );
			if ( isset( $index['by_route'][ $route ] ) ) {
				return $index['by_route'][ $route ];
			}
			$from_url = self::canonical_interaction_route( self::interaction_url_path( $path ) );
			if ( isset( $index['by_route'][ $from_url ] ) ) {
				return $index['by_route'][ $from_url ];
			}
		}
		foreach ( array( $diagnostic, $context ) as $row ) {
			foreach ( array( 'source_url', 'sourceUrl', 'url' ) as $key ) {
				if ( ! isset( $row[ $key ] ) || ! is_scalar( $row[ $key ] ) || '' === trim( (string) $row[ $key ] ) ) {
					continue;
				}
				$route = self::canonical_interaction_route( self::interaction_url_path( trim( (string) $row[ $key ] ) ) );
				if ( isset( $index['by_route'][ $route ] ) ) {
					return $index['by_route'][ $route ];
				}
			}
		}

		return $candidates[0] ?? 'unknown';
	}

	/**
	 * A selectable-set `no-dialog` probe proved no shared region varies.
	 *
	 * @param array<string,mixed> $diagnostic Producer diagnostic.
	 * @param string              $code       Producer omission code.
	 */
	private static function interaction_diagnostic_is_rejected_selectable_set( array $diagnostic, string $code ): bool {
		if ( 'captured_selectable_set_candidate_rejected' === $code ) {
			return true;
		}

		return 'captured_selectable_set_member_failed' === $code && 'no-dialog' === self::interaction_diagnostic_status( $diagnostic );
	}

	/**
	 * @param array<string,mixed> $diagnostic Producer diagnostic.
	 */
	private static function interaction_diagnostic_status( array $diagnostic ): string {
		$context = isset( $diagnostic['context'] ) && is_array( $diagnostic['context'] ) ? $diagnostic['context'] : array();
		foreach ( array( $context, $diagnostic ) as $row ) {
			if ( isset( $row['status'] ) && is_scalar( $row['status'] ) && '' !== trim( (string) $row['status'] ) ) {
				return sanitize_key( trim( (string) $row['status'] ) );
			}
		}

		return '';
	}

	/**
	 * Selectable-set `no-dialog` is a rejected candidate, not omitted content.
	 *
	 * @param string $status Captured interaction status.
	 * @param string $kind   Captured interaction kind.
	 */
	private static function interaction_state_is_capture_gap( string $status, string $kind ): bool {
		if ( 'click-failed' === $status ) {
			return true;
		}

		return 'no-dialog' === $status && 'selectable-set' !== $kind;
	}

	/**
	 * @param array<string,mixed> $diagnostic Producer diagnostic.
	 */
	private static function interaction_diagnostic_member_count( array $diagnostic ): int {
		foreach ( array( $diagnostic, isset( $diagnostic['context'] ) && is_array( $diagnostic['context'] ) ? $diagnostic['context'] : array() ) as $row ) {
			foreach ( array( 'omitted_member_count', 'member_count', 'recorded_state_count', 'count' ) as $key ) {
				if ( isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ) {
					return max( 1, (int) $row[ $key ] );
				}
			}
		}

		return 1;
	}

	/**
	 * @param string $markup Block markup.
	 */
	private static function interaction_tab_panel_count( string $markup ): int {
		$count  = 0;
		$offset = 0;
		$length = strlen( $markup );
		while ( $offset < $length ) {
			$pos = stripos( $markup, 'wp:tab-panel', $offset );
			$alt = stripos( $markup, 'wp:tabs/tab-panel', $offset );
			if ( false === $pos && false === $alt ) {
				break;
			}
			if ( false === $pos || ( false !== $alt && $alt < $pos ) ) {
				$before = $alt > 0 ? $markup[ $alt - 1 ] : '';
				if ( '/' !== $before ) {
					++$count;
				}
				$offset = $alt + 17;
				continue;
			}
			$before = $pos > 0 ? $markup[ $pos - 1 ] : '';
			$after  = $markup[ $pos + 12 ] ?? '';
			if ( '/' !== $before && 's' !== strtolower( $after ) ) {
				++$count;
			}
			$offset = $pos + 12;
		}

		return $count;
	}

	/**
	 * @param array<string,mixed> $context Extra context fields.
	 * @return array<string,mixed>
	 */
	private static function interaction_candidate_diagnostic( string $source_path, string $reason_code, string $message, int $captured_state_count, int $recorded_state_count, array $context ): array {
		return array(
			'type'                   => Static_Site_Importer_Report_Diagnostics::INTERACTION_CANDIDATE_TYPE,
			'code'                   => Static_Site_Importer_Report_Diagnostics::INTERACTION_CANDIDATE_TYPE,
			'kind'                   => Static_Site_Importer_Report_Diagnostics::INTERACTION_CANDIDATE_TYPE,
			'severity'               => 'warning',
			'source'                 => $source_path,
			'source_path'            => $source_path,
			'captured_state_count'   => $captured_state_count,
			'recorded_state_count'   => $recorded_state_count,
			'message'                => $message,
			'reason_code'            => $reason_code,
			'stage'                  => 'import',
			'loss_class'             => Static_Site_Importer_Diagnostic_Loss_Classes::UNSUPPORTED_LOSS,
			'repair_bucket'          => 'add_generic_pattern_recognizer',
			'materialization_status' => 'not_materialized',
			'context'                => array_merge(
				array(
					'source_path'          => $source_path,
					'captured_state_count' => $captured_state_count,
					'recorded_state_count' => $recorded_state_count,
				),
				$context
			),
		);
	}

	/**
	 * Resolve a capture page onto an importer source path.
	 *
	 * @param array<string,mixed>                  $page  Capture page envelope.
	 * @param array{by_route:array<string,string>,by_source:array<string,string>} $index Plan route index.
	 * @return string
	 */
	private static function interaction_source_path( array $page, array $index ): string {
		foreach ( array( 'source_path', 'sourcePath', 'path' ) as $key ) {
			if ( isset( $page[ $key ] ) && is_scalar( $page[ $key ] ) && '' !== trim( (string) $page[ $key ] ) ) {
				$path = trim( (string) $page[ $key ] );
				return $index['by_source'][ $path ] ?? $path;
			}
		}
		$url = '';
		foreach ( array( 'sourceUrl', 'source_url', 'url' ) as $key ) {
			if ( isset( $page[ $key ] ) && is_scalar( $page[ $key ] ) && '' !== trim( (string) $page[ $key ] ) ) {
				$url = trim( (string) $page[ $key ] );
				break;
			}
		}
		if ( '' === $url ) {
			return 'unknown';
		}
		$route = self::canonical_interaction_route( self::interaction_url_path( $url ) );

		return $index['by_route'][ $route ] ?? $route;
	}

	/**
	 * @param array<string,mixed> $state Captured interaction state.
	 */
	private static function interaction_state_status( array $state ): string {
		if ( ! isset( $state['status'] ) || ! is_scalar( $state['status'] ) ) {
			return '';
		}

		return sanitize_key( trim( (string) $state['status'] ) );
	}

	/**
	 * @param string $url Source URL or path.
	 */
	private static function interaction_url_path( string $url ): string {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone diagnostic tests run without WordPress URL helpers.
		if ( is_array( $parts ) && isset( $parts['path'] ) && '' !== $parts['path'] ) {
			return $parts['path'];
		}
		if ( is_array( $parts ) && isset( $parts['host'] ) ) {
			return '/';
		}

		return $url;
	}

	/**
	 * @param string $route Raw route or URL path.
	 */
	private static function canonical_interaction_route( string $route ): string {
		$route = trim( str_replace( '\\', '/', $route ) );
		if ( '' === $route ) {
			return '/';
		}
		if ( ! str_starts_with( $route, '/' ) ) {
			$route = '/' . $route;
		}
		return '/' . trim( $route, '/' );
	}

	/**
	 * @param array<string,int> $counts Status counts for one source path.
	 * @return array<string,int>
	 */
	private static function stable_interaction_status_counts( array $counts ): array {
		$stable = array(
			'captured'     => 0,
			'click-failed' => 0,
			'no-dialog'    => 0,
		);
		foreach ( $counts as $status => $count ) {
			$stable[ $status ] = (int) $count;
		}
		ksort( $stable, SORT_STRING );

		return $stable;
	}
}
