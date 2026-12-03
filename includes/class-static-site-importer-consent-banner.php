<?php
/**
 * Producer-neutral consent intent.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Consent_Banner {
	public const PATH = 'website/consent-banner.json';

	/** Extract evidence before compile, including referenced artifact payloads. */
	public static function extract( array &$artifact, array &$args, ?object $reader = null ): void {
		foreach ( $artifact['files'] ?? array() as $index => $file ) {
			if ( self::PATH !== ( $file['path'] ?? '' ) ) {
				continue;
			}
			unset( $artifact['files'][ $index ] );
			try {
				$bytes = $file['content'] ?? null;
				if ( isset( $file['content_base64'] ) ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Artifact transport.
					$bytes = base64_decode( $file['content_base64'], true );
				} elseif ( isset( $file['payload_reference'] ) && null !== $reader && method_exists( $reader, 'read' ) ) {
					$bytes = $reader->read( $file['payload_reference'] );
				}
				$fact  = is_string( $bytes ) && strlen( $bytes ) <= 1048576 ? json_decode( $bytes, true, 16 ) : null;
				$valid = is_array( $fact ) && 'static-site-importer/consent-banner/v1' === ( $fact['schema'] ?? '' );
				foreach ( array( 'text', 'accept_label' ) as $key ) {
					$valid = $valid && is_string( $fact[ $key ] ?? null ) && '' !== trim( $fact[ $key ] );
				}
				if ( $valid ) {
					$args['consent_banner'] = $fact;
				} else {
					$args = Static_Site_Importer_Content_Policy::with_intake_findings( $args, array( self::finding( 'consent_banner_unreadable', 'Invalid schema or missing text or accept_label.' ) ) );
				}
			} catch ( Throwable $error ) {
				$args = Static_Site_Importer_Content_Policy::with_intake_findings( $args, array( self::finding( 'consent_banner_unreadable', $error->getMessage() ) ) );
			}
		}
		$artifact['files'] = array_values( $artifact['files'] ?? array() );
	}

	public static function finding( string $code, string $message ): array {
		return array(
			'code'         => $code,
			'severity'     => 'warning',
			'message'      => $message,
			'source_path'  => self::PATH,
			'stage'        => 'materialization',
			'owning_layer' => 'static-site-importer',
			'loss_class'   => 'degraded_unit',
			'unit'         => 'item',
		);
	}
}
