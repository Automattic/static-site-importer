<?php
/**
 * Shared URL transport fixtures.
 *
 * @package StaticSiteImporter
 */

/**
 * Adapt HTTP response fixtures to the URL fetcher's transport interface.
 *
 * @param callable $respond Supplies a response for a validated URL and request options.
 * @return array
 */
function ssi_fixture_url_transport( callable $respond ): array {
	return array(
		'start'  => static fn ( array $target, array $options ): array => array( $target, $options ),
		'poll'   => static function ( array $handle ) use ( $respond ) {
			$response = $respond( $handle[0]['url'], $handle[1] );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			return array(
				'status_code' => $response['response']['code'],
				'headers'     => array_map( static fn ( $value ): array => (array) $value, $response['headers'] ?? array() ),
				'body'        => $response['body'],
			);
		},
		'cancel' => static function (): void {},
	);
}
