<?php
/**
 * Font, SVG and asset publication for site plan persistence.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Publishes font overlays and verifies asset publications and SVG font materialization receipts. */
final class Static_Site_Importer_Asset_Publication {
	/** @param array<mixed> $state @param array{writes:array<int,array<string,string>>,diagnostics:array<int,array<string,string>>} $overlay */
	public static function apply_font_overlay( array &$state, array $overlay ) {
		$reports = array();
		foreach ( $overlay['writes'] as $write ) {
			$target  = (string) ( $write['target_path'] ?? '' );
			$content = 'base64' === ( $write['encoding'] ?? 'utf8' ) ? base64_decode( (string) ( $write['content'] ?? '' ), true ) : (string) ( $write['content'] ?? '' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the declared font overlay payload for idempotent reconciliation.
			if ( false === $content ) {
				return new WP_Error( 'static_site_importer_font_materialization_payload_invalid' );
			}
			if ( str_ends_with( strtolower( $target ), '.svg' ) && ! empty( $overlay['svg_consumers'] ) && ! self::valid_svg_font_receipt( $overlay['svg_receipts'] ?? array(), $state['resolved']['writes'], $write ) ) {
				return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
			}
			if ( ! Static_Site_Importer_Site_Plan_Persistence::safe_destination( $state['theme_dir'], $target ) ) {
				return new WP_Error( 'static_site_importer_font_materialization_destination_invalid' );
			}
			$provenance = array(
				'producer' => 'static-site-importer',
				'origin'   => 'generated',
			);
			$path       = $state['theme_dir'] . '/' . $target;
			if ( is_file( $path ) && Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ) === hash( 'sha256', $content ) ) {
				$result    = array(
					'target_path'             => $target,
					'hash'                    => Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ),
					'payload_hash'            => hash( 'sha256', $content ),
					'reconciliation_identity' => hash( 'sha256', "font-materialization\n" . $target ),
					'source_path'             => (string) ( $write['source_path'] ?? $target ),
					'status'                  => 'already_satisfied',
				) + $provenance;
				$reports[] = $result;
				$file      = $result;
				unset( $file['status'] );
				$replaced = false;
				foreach ( $state['applied']['files'] as $index => $applied_file ) {
					if ( ( $applied_file['target_path'] ?? null ) === $target ) {
						$state['applied']['files'][ $index ] = $file;
						$replaced                            = true;
						break;
					}
				}
				if ( ! $replaced ) {
					$state['applied']['files'][] = $file;
				}
				continue;
			}
			Static_Site_Importer_Persistence_Journal::journal_file( $state, $path );
			$result = Static_Site_Importer_Site_Plan_Persistence::write_file(
				$state['theme_dir'],
				array(
					'target_path'             => $target,
					'source_path'             => (string) ( $write['source_path'] ?? $target ),
					'payload'                 => array(
						'encoding' => (string) ( $write['encoding'] ?? 'utf8' ),
						'data'     => (string) ( $write['content'] ?? '' ),
					),
					'payload_hash'            => 'base64' === ( $write['encoding'] ?? 'utf8' ) ? hash( 'sha256', (string) base64_decode( (string) ( $write['content'] ?? '' ), true ) ) : hash( 'sha256', (string) ( $write['content'] ?? '' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Hashes decoded declared font payload bytes.
					'reconciliation_identity' => hash( 'sha256', "font-materialization\n" . $target ),
				) + $provenance,
				null,
				null,
				$state['runtime_asset_tokens'] ?? array()
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$result               += $provenance;
			$result['source_path'] = (string) ( $write['source_path'] ?? $target );
			$reports[]             = $result;
			$replaced              = false;
			foreach ( $state['applied']['files'] as $index => $file ) {
				if ( ( $file['target_path'] ?? null ) === $target ) {
					$state['applied']['files'][ $index ] = $result;
					$replaced                            = true;
					break;
				}
			}
			if ( ! $replaced ) {
				$state['applied']['files'][] = $result;
			}
		}
		return array(
			'status'         => array_filter( $reports, static fn( array $report ): bool => 'already_satisfied' !== ( $report['status'] ?? '' ) ) ? 'completed' : 'already_satisfied',
			'files'          => $reports,
			'diagnostics'    => $overlay['diagnostics'],
			'faces'          => $overlay['faces'] ?? array(),
			'required_faces' => $overlay['required_faces'] ?? array(),
			'svg_receipts'   => $overlay['svg_receipts'] ?? array(),
			'svg_consumers'  => $overlay['svg_consumers'] ?? array(),
		);
	}

	/** @return array<string,string> */
	public static function font_overlay_writes( string $theme_dir, array $overlay ): array {
		$writes = array();
		foreach ( $overlay['writes'] ?? array() as $write ) {
			$target  = (string) ( $write['target_path'] ?? '' );
			$content = 'base64' === ( $write['encoding'] ?? 'utf8' ) ? base64_decode( (string) ( $write['content'] ?? '' ), true ) : (string) ( $write['content'] ?? '' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the declared font overlay payload for preflight hashing.
			if ( '' !== $target && is_string( $content ) ) {
				$writes[ $theme_dir . '/' . $target ] = $content;
			}
		}
		return $writes;
	}

	/**
	 * Where an asset lands within a receipt.
	 *
	 * Generated-theme imports publish into the theme they own. Existing-theme
	 * imports publish through the companion plugin primitive, so the receipt
	 * names a theme-independent location for every asset that lands there.
	 */
	public static function asset_publication_receipt( array $destination, string $asset_dir, string $asset_uri, string $kind ): array {
		unset( $kind );
		$mode = Static_Site_Importer_Import_Destination::EXISTING_THEME === ( $destination['mode'] ?? '' )
			? 'global_styles'
			: 'generated_theme';
		return array(
			'mode' => $mode,
			'dir'  => $asset_dir,
			'uri'  => $asset_uri,
		);
	}

	/** Verify every canonical asset publication against its resolved write and references. */
	public static function verify_asset_publications( array &$state ) {
		$writes = array();
		foreach ( $state['resolved']['writes'] as $write ) {
			$writes[ $write['reconciliation_identity'] ] = $write;
		}
		$files = array();
		foreach ( $state['applied']['files'] as $file ) {
			$files[ $file['reconciliation_identity'] ] = $file;
		}
		$references = array();
		foreach ( $state['resolved']['resolution']['asset_publication_references'] ?? array() as $reference ) {
			$references[ $reference['declaration_reconciliation_identity'] ][] = $reference;
		}

		foreach ( $state['resolved']['runtime_declarations'] as $declaration ) {
			if ( 'asset_publication' !== ( $declaration['kind'] ?? '' ) ) {
				continue;
			}
			$id    = $declaration['reconciliation_identity'];
			$write = null;
			foreach ( $state['resolved']['writes'] as $candidate ) {
				if ( ( $candidate['source_path'] ?? '' ) === $declaration['source_path'] && ( $candidate['kind'] ?? '' ) === 'theme_asset' ) {
					$write = $candidate;
					break;
				}
			}
			$applied     = is_array( $write ) ? ( $files[ $write['reconciliation_identity'] ] ?? null ) : null;
			$svg_receipt = self::svg_receipt_for_write( $state['applied']['font_materialization']['svg_receipts'] ?? array(), $write );
			$valid       = is_array( $write ) && is_array( $applied )
				&& ( is_array( $svg_receipt )
					? self::valid_svg_font_receipt_binding( $svg_receipt, $write ) && $svg_receipt['output_sha256'] === $applied['hash']
					: ( $write['canonical_payload_hash'] ?? $write['payload_hash'] ) === $declaration['expected_content_hash'] && $applied['hash'] === $write['payload_hash'] );
			foreach ( $references[ $id ] ?? array() as $reference ) {
				$target         = $writes[ $reference['write_reconciliation_identity'] ] ?? null;
				$target_path    = is_array( $target ) ? $state['theme_dir'] . '/' . $target['target_path'] : '';
				$target_content = '' !== $target_path && is_file( $target_path ) ? file_get_contents( $target_path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verifies the final declared theme write.
				$valid          = $valid && is_array( $target )
					&& $reference['target_path'] === $target['target_path']
					&& is_string( $target_content )
					&& hash( 'sha256', $target_content ) === $target['payload_hash']
					&& substr_count( $target_content, $reference['expected_resolved_url'] ) === $reference['count'];
			}
			$state['applied']['runtime_declarations']['asset_publications'][ $id ] = array(
				'status'                        => $valid ? 'completed' : 'failed',
				'capability'                    => $declaration['destination']['capability'],
				'source_path'                   => $declaration['source_path'],
				'target_path'                   => is_array( $write ) ? $write['target_path'] : '',
				'write_reconciliation_identity' => is_array( $write ) ? $write['reconciliation_identity'] : '',
				'expected_content_hash'         => $declaration['expected_content_hash'],
				'actual_content_hash'           => is_array( $applied ) ? $applied['hash'] : '',
				'publication_mode'              => (string) ( $state['theme']['asset_publication']['mode'] ?? '' ),
				'publication_dir'               => $state['theme_dir'],
				'publication_uri'               => (string) ( $state['theme']['uri'] ?? '' ),
				'references'                    => $references[ $id ] ?? array(),
			);
			if ( ! $valid ) {
				return new WP_Error( 'static_site_importer_asset_publication_verification_failed' );
			}
		}
		return true;
	}

	public static function svg_receipt_for_write( array $receipts, mixed $write ): ?array {
		if ( ! is_array( $write ) ) {
			return null;
		}
		foreach ( $receipts as $receipt ) {
			if ( is_array( $receipt ) && ( $write['target_path'] ?? null ) === ( $receipt['target_path'] ?? null ) && ( $write['reconciliation_identity'] ?? null ) === ( $receipt['write_reconciliation_identity'] ?? null ) ) {
				return $receipt;
			}
		}
		return null;
	}

	/** Verify required SVG receipts even when no asset-publication declaration exists. */
	public static function verify_svg_font_materialization( array $state ) {
		$receipts  = $state['applied']['font_materialization']['svg_receipts'] ?? array();
		$consumers = $state['applied']['font_materialization']['svg_consumers'] ?? array();
		$files     = $state['applied']['font_materialization']['files'] ?? array();
		$seen      = array();
		foreach ( $receipts as $receipt ) {
			if ( ! is_array( $receipt ) ) {
				return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
			}
			$write = null;
			foreach ( $state['resolved']['writes'] as $candidate ) {
				if ( is_array( $candidate ) && ( $receipt['write_reconciliation_identity'] ?? null ) === ( $candidate['reconciliation_identity'] ?? null ) ) {
					$write = $candidate;
					break;
				}
			}
			if ( ! self::valid_svg_font_receipt_binding( $receipt, $write ?? array() ) || isset( $seen[ $receipt['consumer_id'] ?? '' ] ) ) {
				return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
			}
			$seen[ $receipt['consumer_id'] ] = true;
			$path                            = $state['theme_dir'] . '/' . $receipt['target_path'];
			$file                            = array_values( array_filter( $files, static fn( mixed $row ): bool => is_array( $row ) && ( $receipt['target_path'] ?? null ) === ( $row['target_path'] ?? null ) ) )[0] ?? null;
			if ( ! is_array( $file ) || ! is_file( $path ) || Static_Site_Importer_Site_Plan_Persistence::file_hash( $path ) !== $receipt['output_sha256'] || ( $file['hash'] ?? null ) !== $receipt['output_sha256'] ) {
				return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
			}
		}
		$required_ids = array();
		foreach ( $consumers as $consumer ) {
			if ( is_array( $consumer ) && true === ( $consumer['required'] ?? null ) && is_string( $consumer['id'] ?? null ) ) {
				$required_ids[] = $consumer['id'];
			}
		}
		sort( $required_ids, SORT_STRING );
		$receipt_ids = array_keys( $seen );
		sort( $receipt_ids, SORT_STRING );
		if ( $required_ids !== $receipt_ids ) {
			return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
		}
		if ( ! empty( $consumers ) ) {
			foreach ( $files as $file ) {
				if ( is_array( $file ) && str_ends_with( strtolower( (string) ( $file['target_path'] ?? '' ) ), '.svg' ) && ! self::svg_receipt_for_target( $receipts, $file['target_path'] ?? '' ) ) {
					return new WP_Error( 'static_site_importer_font_materialization_svg_receipt_invalid' );
				}
			}
		}
		return true;
	}

	public static function svg_receipt_for_target( array $receipts, string $target ): bool {
		foreach ( $receipts as $receipt ) {
			if ( is_array( $receipt ) && ( $receipt['target_path'] ?? null ) === $target ) {
				return true;
			}
		}
		return false;
	}

	public static function valid_svg_font_receipt_binding( array $receipt, array $write ): bool {
		return 'static-site-importer/svg-font-materialization-receipt/v1' === ( $receipt['schema'] ?? null )
			&& ( $write['target_path'] ?? null ) === ( $receipt['target_path'] ?? null )
			&& ( $write['reconciliation_identity'] ?? null ) === ( $receipt['write_reconciliation_identity'] ?? null )
			&& hash( 'sha256', Static_Site_Importer_Site_Plan_Persistence::payload_data( $write ) ) === ( $receipt['input_sha256'] ?? null )
			&& preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['output_sha256'] ?? '' ) )
			&& true === ( $receipt['required'] ?? null )
			&& ! empty( $receipt['face_ids'] ) && is_array( $receipt['observed_font_sha256'] ?? null ) && ! empty( $receipt['observed_font_sha256'] );
	}

	/** Validate the only permitted post-canonical SVG mutation. */
	public static function valid_svg_font_receipt( array $receipts, array $canonical_writes, array $overlay_write ): bool {
		$target  = $overlay_write['target_path'] ?? null;
		$content = (string) ( $overlay_write['content'] ?? '' );
		foreach ( $receipts as $receipt ) {
			if ( ! is_array( $receipt ) || 'static-site-importer/svg-font-materialization-receipt/v1' !== ( $receipt['schema'] ?? null ) || true !== ( $receipt['required'] ?? null ) || ( $receipt['target_path'] ?? null ) !== $target || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['input_sha256'] ?? '' ) ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $receipt['output_sha256'] ?? '' ) ) || ! is_array( $receipt['face_ids'] ?? null ) || empty( $receipt['face_ids'] ) || ! is_array( $receipt['receipt_ids'] ?? null ) || count( $receipt['face_ids'] ) !== count( $receipt['receipt_ids'] ) || ! is_array( $receipt['observed_font_sha256'] ?? null ) || empty( $receipt['observed_font_sha256'] ) ) {
				continue;
			}
			foreach ( $canonical_writes as $canonical ) {
				if ( ( $receipt['write_reconciliation_identity'] ?? null ) === ( $canonical['reconciliation_identity'] ?? null ) && ( $canonical['target_path'] ?? null ) === $target && hash( 'sha256', Static_Site_Importer_Site_Plan_Persistence::payload_data( $canonical ) ) === $receipt['input_sha256'] && hash( 'sha256', $content ) === $receipt['output_sha256'] && str_contains( $content, 'data:font/' ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
