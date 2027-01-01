<?php
/** Run: php tests/smoke-url-tls-context.php */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', '/wordpress/' ); }
if ( ! defined( 'WPINC' ) ) { define( 'WPINC', 'wp-includes' ); }
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-url-fetcher.php';

if ( isset( $argv[1] ) ) {
	$context = ( new ReflectionMethod( Static_Site_Importer_URL_Fetcher::class, 'tls_context' ) )->invoke( null, 'example.com' );
	echo json_encode( stream_context_get_options( $context )['ssl'] ?? null );
	exit;
}

// PHP reads openssl.cafile at startup only, so each case is its own process.
$wordpress = '/wordpress/wp-includes/certificates/ca-bundle.crt';
foreach ( array(
	'no list of its own'        => array( '', $wordpress ),
	'a list that is not there'  => array( '/missing/ca-bundle.crt', $wordpress ),
	'a list of its own'         => array( __FILE__, __FILE__ ),
) as $server => list( $configured, $expected ) ) {
	$options = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d ' . escapeshellarg( 'openssl.cafile=' . $configured ) . ' ' . escapeshellarg( __FILE__ ) . ' case' ), true );
	if ( array( 'SNI_enabled' => true, 'peer_name' => 'example.com', 'verify_peer' => true, 'verify_peer_name' => true, 'cafile' => $expected ) !== $options ) {
		throw new RuntimeException( "IP-pinned HTTPS on a server with $server must verify peer and hostname against $expected: " . json_encode( $options ) );
	}
}

fwrite( STDOUT, "OK: URL TLS context trusts the server's certificate list, else WordPress's\n" );
