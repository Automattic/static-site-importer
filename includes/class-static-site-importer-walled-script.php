<?php
/**
 * Opt-in markup for the walled client-script runtime. Not used during import.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renders a single runtime instance without interpolating design code into executable HTML. */
final class Static_Site_Importer_Walled_Script {
	/**
	 * Render once per page, after the page markup.
	 *
	 * @param string $script      Untrusted classic script text.
	 * @param array  $hook_map    Hook map shaped as {hooks: [{class, attributes}]}.
	 * @param string $runtime_url Trusted URL of the shipped includes/walled-script.js asset.
	 * @param array  $data_blocks Design-owned data for the mirror only, as [{id, type, text}].
	 * @return string Runtime markup, or an empty string if the payload cannot be encoded.
	 */
	public static function markup( string $script, array $hook_map, string $runtime_url, array $data_blocks = array() ): string {
		$data    = array(
			'code'  => $script,
			'hooks' => $hook_map['hooks'] ?? array(),
			'data'  => $data_blocks,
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
