<?php
/**
 * Opt-in frontend runtime for walled client scripts.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renders a single runtime instance without interpolating design code into executable HTML. */
final class Static_Site_Importer_Walled_Script {
	public const META_KEY = '_static_site_importer_walled_script';

	/** Register from the destination-owned runtime; never from the editor. */
	public static function register( string $runtime_url, callable $is_owner ): void {
		add_action(
			'wp_footer',
			static function () use ( $runtime_url, $is_owner ): void {
				if ( ! $is_owner() || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_preview() || ! is_singular() ) {
					return;
				}
				$id = get_queried_object_id();
				if ( post_password_required( $id ) || ! get_option( 'static_site_importer_walled_scripts', true ) || ! apply_filters( 'static_site_importer_walled_scripts_enabled', true, $id ) ) {
					return;
				}
				$payload = json_decode( (string) get_post_meta( $id, self::META_KEY, true ), true );
				if ( ! is_string( $payload['code'] ?? null ) || ! is_array( $payload['map'] ?? null ) ) {
					return;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes its JSON and URL.
				echo self::markup( $payload['code'], $payload['map'], $runtime_url, $payload['data'] ?? array(), $payload['lengths'] ?? array() );
			},
			99
		);
	}

	/**
	 * Render once per page, after the page markup.
	 *
	 * @param string $script      Untrusted classic script text.
	 * @param array  $hook_map    Hook map shaped as {hooks: [{class, attributes}]}.
	 * @param string $runtime_url Trusted URL of the shipped includes/walled-script.js asset.
	 * @param array  $data_blocks Design-owned data for the mirror only, as [{id, type, text}].
	 * @param list<int> $lengths     Byte lengths of the source scripts in the concatenated text.
	 * @return string Runtime markup, or an empty string if the payload cannot be encoded.
	 */
	public static function markup( string $script, array $hook_map, string $runtime_url, array $data_blocks = array(), array $lengths = array() ): string {
		$hooks = array();
		foreach ( $hook_map['hooks'] ?? array() as $class => $row ) {
			if ( is_array( $row ) ) {
				$hooks[] = $row + array( 'class' => $class );
			}
		}
		$scripts = array();
		$offset  = 0;
		foreach ( $lengths as $length ) {
			$scripts[] = substr( $script, $offset, $length );
			$offset   += $length;
		}
		$data    = array(
			'code'     => array() !== $scripts ? $scripts : array( $script ),
			'hooks'    => $hooks,
			'unplaced' => $hook_map['unplaced'] ?? array(),
			'data'     => $data_blocks,
		);
		$flags   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$payload = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data, $flags ) : json_encode( $data, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The local browser fixture does not bootstrap WordPress.
		if ( false === $payload ) {
			return '';
		}

		return '<script type="application/json" data-ssi-wall-config>' . $payload . '</script>'
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Portable markup keeps the runtime adjacent to its inert JSON config without a WordPress enqueue context.
			. '<script defer src="' . htmlspecialchars( $runtime_url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"></script>';
	}
}
