<?php
/**
 * Jetpack form submission evidence driver.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

final class Static_Site_Importer_Jetpack_Submission {
	public static function jetpack_can_accept(): bool {
		$class = 'Automattic\\Jetpack\\Forms\\ContactForm\\Contact_Form';
		return Static_Site_Importer_Jetpack_Forms_Runtime::runtime_static_method_exists( $class, 'process_submission' );
	}

	/**
	 * @param array<string,mixed> $form Form.
	 * @param string              $mode Mode.
	 * @return array<string,mixed>
	 */
	public static function submit_jetpack( array $form, string $mode ): array {
		$class = 'Automattic\\Jetpack\\Forms\\ContactForm\\Contact_Form';
		if ( ! class_exists( $class ) || ! self::jetpack_can_accept() ) {
			return array(
				'ok'                  => false,
				'ui'                  => '',
				'local_receipt_count' => 0,
			);
		}
		if ( 'provider_failure' === $mode ) {
			return array(
				'ok'                  => false,
				'ui'                  => 'provider_error',
				'local_receipt_count' => 0,
			);
		}
		$previous = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Evidence posts into the provider runtime.
		$_POST    = array(
			'action'          => 'grunion-contact-form',
			'contact-form-id' => (string) ( $form['form_id'] ?? 'ssi-evidence' ),
			'email'           => 'required_field_failure' === $mode ? '' : 'owner@example.com',
		);
		try {
			$instance = new $class();
			if ( ! method_exists( $instance, 'process_submission' ) ) {
				$_POST = $previous;
				return array(
					'ok'                  => false,
					'ui'                  => 'provider_submission_unavailable',
					'local_receipt_count' => 0,
				);
			}
			$instance->process_submission();
		} catch ( Throwable $error ) {
			$_POST = $previous;
			return array(
				'ok'                  => false,
				'ui'                  => $error->getMessage(),
				'local_receipt_count' => 0,
			);
		}
		$_POST = $previous;
		$id    = self::latest_feedback_id();
		$hash  = '' !== $id ? hash( 'sha256', $id ) : '';
		if ( 'required_field_failure' === $mode ) {
			return array(
				'ok'                  => false,
				'ui'                  => 'validation_error',
				'local_receipt_count' => '' === $id ? 0 : 1,
			);
		}
		if ( 'duplicate' === $mode ) {
			return array(
				'ok'                  => false,
				'ui'                  => 'success',
				'local_receipt_count' => '' === $id ? 0 : 1,
				'receipt_sha256'      => $hash,
				'receipt_id'          => $id,
			);
		}
		return array(
			'ok'                  => '' !== $id,
			'ui'                  => '' !== $id ? 'success' : '',
			'receipt_id'          => $id,
			'receipt_sha256'      => $hash,
			'local_receipt_count' => '' === $id ? 0 : 1,
		);
	}

	public static function cleanup_feedback( string $receipt_id ): void {
		$id = (int) $receipt_id;
		if ( $id > 0 && function_exists( 'wp_delete_post' ) ) {
			wp_delete_post( $id, true );
		}
	}

	private static function latest_feedback_id(): string {
		if ( function_exists( 'get_posts' ) ) {
			$posts = get_posts(
				array(
					'post_type'      => 'feedback',
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'fields'         => 'ids',
				)
			);
			if ( isset( $posts[0] ) ) {
				return (string) $posts[0];
			}
		}
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_provider_submission_receipt_id', '' ) : '';
		return is_string( $filtered ) ? $filtered : '';
	}


	/** Report the runtime version when the provider supplies it. */
	public static function version(): ?string {
		return defined( 'JETPACK__VERSION' ) ? (string) JETPACK__VERSION : null;
	}
}
