<?php
/**
 * URL intake rejects ambiguous hosts before resolving or connecting.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO,WordPress.Files.FileName, Squiz.Commenting -- Standalone WordPress stubs.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_data(): array {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function wp_json_encode( $value, int $options = 0 ) {
	return json_encode( $value, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone stub.
}
function wp_parse_url( string $url ) {
	return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone stub.
}
function apply_filters( string $hook, $value, ...$args ) {
	if ( 'static_site_importer_url_resolved_ips' === $hook ) {
		$GLOBALS['ssi_dns_hosts'][] = $args[0];
		return array( 'fonts.gstatic.com' === $args[0] ? '169.254.1.2' : '1.1.1.1' );
	}
	return 'static_site_importer_url_transport' === $hook ? $GLOBALS['ssi_url_driver'] ?? $value : $value;
}

require ABSPATH . 'includes/class-static-site-importer-url-fetcher.php';
require ABSPATH . 'includes/class-static-site-importer-font-materializer.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions are not rendered in WordPress.
	}
};

$invalid                  = array(
	'http://x%2ein.example.net/' => 'host',
	'http://ex%61mple.com/'      => 'host',
	"http://\u{FFFD}.test/"      => 'host',
	'http://exa mple.test/'      => 'host',
	'http://exa_mple.test/'      => 'host',
	'http://exa@mple.test/'      => 'credentials',
	'http://-example.test/'      => 'host',
	'http://example..test/'      => 'host',
	'http://localhost./'         => 'host',
);
$GLOBALS['ssi_dns_hosts'] = array();
foreach ( $invalid as $url => $expected_code ) {
	$result = Static_Site_Importer_URL_Fetcher::validate_url( $url );
	$assert( is_wp_error( $result ) && 'static_site_importer_url_' . $expected_code === $result->get_error_code(), 'URL validation must refuse invalid host: ' . $url );
	$result = Static_Site_Importer_URL_Fetcher::fetch( $url );
	$assert( is_wp_error( $result ) && 'static_site_importer_url_' . $expected_code === $result->get_error_code(), 'Single fetch must refuse invalid host: ' . $url );
}
$assert( array() === $GLOBALS['ssi_dns_hosts'], 'Invalid hosts must be refused before DNS.' );

$css_url  = 'https://fonts.googleapis.com/css2?family=Inter';
$font_url = 'https://fonts.gstatic.com/inter.woff2';
$starts   = array();
$driver   = array(
	'start' => static function ( array $target ) use ( &$starts ): string {
		$starts[] = $target['url'];
		return $target['url'];
	},
	'poll'  => static function ( string $url ) use ( $css_url, $font_url ): array {
		if ( $css_url === $url ) {
			return array(
				'status_code' => 200,
				'headers'     => array( 'content-type' => array( 'text/css' ) ),
				'body'        => "@font-face { font-family: 'Inter'; src: url({$font_url}) format('woff2'); }",
			);
		}
		return array(
			'status_code' => 302,
			'headers'     => array( 'location' => array( 'http://ex%61mple.com/' ) ),
			'body'        => '',
		);
	},
);
$results  = Static_Site_Importer_URL_Fetcher::fetch_many( array_keys( $invalid ), array( 'transport' => $driver ) );
foreach ( array_values( $invalid ) as $index => $expected_code ) {
	$assert( is_wp_error( $results[ $index ] ) && 'static_site_importer_url_' . $expected_code === $results[ $index ]->get_error_code(), 'Batch fetch must refuse invalid hosts.' );
}
$assert( array() === $starts && array() === $GLOBALS['ssi_dns_hosts'], 'Batch fetch must reject invalid hosts before DNS and transport.' );

$redirect_url = 'https://public.example.net/redirect';
foreach ( array( 'single', 'batch' ) as $fetch_mode ) {
	$GLOBALS['ssi_dns_hosts'] = array();
	$starts                   = array();
	$result                   = 'single' === $fetch_mode ? Static_Site_Importer_URL_Fetcher::fetch( $redirect_url, array( 'transport' => $driver ) ) : Static_Site_Importer_URL_Fetcher::fetch_many( array( 'redirect' => $redirect_url ), array( 'transport' => $driver ) )['redirect'];
	$assert( is_wp_error( $result ) && 'static_site_importer_url_host' === $result->get_error_code(), 'Invalid redirect host must be refused.' );
	$assert( array( 'public.example.net' ) === $GLOBALS['ssi_dns_hosts'] && array( $redirect_url ) === $starts, 'Only the initial redirect target should reach DNS or transport.' );
}

$valid = array(
	'https://Public.Example.net./' => 'public.example.net',
	'http://1.1.1.1/'              => '1.1.1.1',
	'http://[2606:4700::1111]/'    => '2606:4700::1111',
);
if ( function_exists( 'idn_to_ascii' ) ) {
	$valid['https://bücher.example/'] = 'xn--bcher-kva.example';
}
foreach ( $valid as $url => $host ) {
	$result = Static_Site_Importer_URL_Fetcher::validate_url( $url );
	$assert( ! is_wp_error( $result ) && $host === $result['host'] && ! empty( $result['ips'] ), 'Public host must validate: ' . $url );
}

$matches = new ReflectionMethod( Static_Site_Importer_URL_Fetcher::class, 'primary_ip_matches' );
foreach ( array(
	'1.1.1.1'                  => true,
	'2606:4700:0:0:0:0:0:1111' => true,
	'8.8.8.8'                  => false,
	''                         => false,
) as $peer => $expected ) {
	$assert( $expected === $matches->invoke( null, $peer, array( '1.1.1.1', '2606:4700::1111' ) ), 'Peer verification must match only validated IPs.' );
}

$GLOBALS['ssi_url_driver'] = $driver;
$GLOBALS['ssi_dns_hosts']  = array();
$starts                    = array();
$plan                      = array(
	'schema'      => 'blocks-engine/php-transformer/font-materialization-plan/v1',
	'provider'    => 'google_fonts',
	'fonts'       => array( array( 'family' => 'Inter' ) ),
	'stylesheets' => array(
		array(
			'path'    => 'assets/css/fonts.css',
			'content' => '@import url("' . $css_url . '");',
		),
	),
);
$overlay                   = Static_Site_Importer_Font_Materializer::prepare_overlay( $plan, array( 'writes' => array() ) );
$assert( ! is_wp_error( $overlay ), 'Unavailable font payloads must not stop the import.' );
$findings = array_values( array_filter( $overlay['diagnostics'], static fn ( array $row ): bool => 'font_payload_fetch_failed' === ( $row['reason_code'] ?? '' ) ) );
$assert( 'static_site_importer_url_private_ip' === ( $findings[0]['details']['fetch_error'] ?? '' ), 'Font fetch must report the importer private-IP error.' );
$assert( array( 'fonts.googleapis.com', 'fonts.gstatic.com' ) === $GLOBALS['ssi_dns_hosts'] && array( $css_url ) === $starts, 'The stylesheet may reach transport, but the link-local font download must not.' );

echo "URL fetcher host validation smoke passed.\n";
