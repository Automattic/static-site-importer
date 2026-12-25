<?php
/**
 * Capture box-tree evidence stays bound to the documents the importer rewrites.
 *
 * A box-tree sidecar binds its geometry to a document by `source_path` and the
 * SHA-256 of the captured bytes. The inert client-script policy rewrites every
 * captured page before Blocks Engine hashes it, so without rebinding no sidecar
 * matches and every evidence-guarded wrapper fold runs blind. Deferred media
 * intake rewrites documents before that policy, so it must rebind too.
 *
 * Run from the repository root:
 * php tests/smoke-box-tree-binding.php
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, int $options = 0 ) {
		return json_encode( $value, $options );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	$GLOBALS['ssi_box_tree_filters'] = array();
	function add_filter( string $hook, callable $callback ): void {
		$GLOBALS['ssi_box_tree_filters'][ $hook ][] = $callback;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['ssi_box_tree_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
require dirname( __DIR__ ) . '/includes/cli.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require dirname( __DIR__ ) . '/includes/rest.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $ok, string $message ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $ok ) {
		$failures[] = $message;
	}
};

/** Files keyed by path, with reference-backed bytes read through the bundle reader. */
$files_by_path = static function ( array $artifact, ?object $reader ): array {
	$files = array();
	foreach ( $artifact['files'] as $file ) {
		$bytes                   = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
		$files[ $file['path'] ] = array(
			'file'  => $file,
			'bytes' => is_string( $bytes ) ? $bytes : null,
		);
	}
	return $files;
};

/**
 * Blocks Engine's binding rule (ArtifactPageCompiler::boxTreeForSource): a
 * sidecar loads for the document whose path it names when its source_hash
 * equals the document's intake hash.
 */
$bound_sidecars = static function ( array $artifact, ?object $reader ): array {
	$normalized = ( new ArtifactNormalizer() )->normalize( $artifact );
	$intake     = array();
	foreach ( $normalized['files'] as $file ) {
		if ( 'html' === ( $file['kind'] ?? null ) && is_string( $file[ BoxTree::INTAKE_HASH_FIELD ] ?? null ) ) {
			$intake[ $file['path'] ] = $file[ BoxTree::INTAKE_HASH_FIELD ];
		}
	}
	$bound = array();
	foreach ( $artifact['files'] as $file ) {
		if ( ! BoxTree::isSidecarPath( (string) $file['path'] ) ) {
			continue;
		}
		$tree = BoxTree::read( json_decode( (string) Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true ), true ) );
		if ( is_array( $tree ) && isset( $intake[ $tree['source_path'] ] ) && hash_equals( $intake[ $tree['source_path'] ], strtolower( (string) $tree['source_hash'] ) ) ) {
			$bound[] = $file['path'];
		}
	}
	return $bound;
};

// The public files request: the capture's pages and sidecars arrive as
// payload references read through the bundle's verified reader.
$capture = sys_get_temp_dir() . '/ssi-box-tree-binding-' . bin2hex( random_bytes( 6 ) );
mkdir( $capture . '/capture/website/box-tree', 0777, true );
copy( __DIR__ . '/fixtures/box-tree-binding/website/index.html', $capture . '/capture/website/index.html' );
copy( __DIR__ . '/fixtures/box-tree-binding/website/box-tree/index.json', $capture . '/capture/website/box-tree/index.json' );
file_put_contents( $capture . '/request.json', wp_json_encode( array( 'operation' => 'plan', 'client_script_policy' => 'inert', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:capture' ) ) ) );
$flags = array( 'request' => $capture . '/request.json' );
$input = Static_Site_Importer_Import_Command::prepare_request( Static_Site_Importer_Import_Command::resolve_input( array(), $flags ), $flags );
$assert( is_array( $input ), 'request-admitted' );
$resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:capture', 'files' );
$reader   = is_array( $resolved ) ? ( $resolved['payload_reader'] ?? null ) : null;
$runtime  = is_array( $resolved ) ? static_site_importer_source_runtime( $resolved['source'], $reader ) : $resolved;
$assert( is_array( $runtime ), 'runtime-admitted' );
$artifact = Static_Site_Importer_Content_Policy::admit_artifact( $runtime['artifact'], $reader )['artifact'];

$captured_tree = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/box-tree-binding/website/box-tree/index.json' ), true );
$assert( array( 'website/box-tree/index.json' ) === $bound_sidecars( $artifact, $reader ), 'the-captured-page-binds-its-sidecar-before-policy' );

$policy = Static_Site_Importer_Client_Script_Policy::apply( $artifact, array( 'client_script_policy' => 'inert' ), $reader );
$files  = $files_by_path( $policy['artifact'], $reader );
$html   = (string) $files['website/index.html']['bytes'];
$tree   = json_decode( (string) $files['website/box-tree/index.json']['bytes'], true );
$assert( ! str_contains( $html, 'viewerModel' ) && ! str_contains( $html, 'thunderbolt.js' ), 'inert-policy-still-removes-the-page-scripts' );
$assert( str_contains( $html, 'data-blocks-engine-node-id="n3"' ), 'inert-policy-keeps-capture-node-ids' );
$assert( hash( 'sha256', $html ) === ( $tree['source_hash'] ?? null ), 'sidecar-binds-the-inert-document' );
$assert( array_diff_key( $captured_tree, array( 'source_hash' => true ) ) === array_diff_key( (array) $tree, array( 'source_hash' => true ) ), 'sidecar-keeps-every-capture-observation' );
$assert( array( 'website/box-tree/index.json' ) === $bound_sidecars( $policy['artifact'], $reader ), 'blocks-engine-binds-the-sidecar-to-the-page-it-compiles' );

// A sidecar that never matched the captured bytes is not made to match.
$stale_artifact = $artifact;
foreach ( $stale_artifact['files'] as &$stale_file ) {
	if ( 'website/box-tree/index.json' === $stale_file['path'] ) {
		$stale_file = array(
			'path'    => $stale_file['path'],
			'content' => wp_json_encode( array_merge( $captured_tree, array( 'source_hash' => str_repeat( 'a', 64 ) ) ), JSON_UNESCAPED_SLASHES ),
		);
	}
}
unset( $stale_file );
$stale = Static_Site_Importer_Client_Script_Policy::apply( $stale_artifact, array( 'client_script_policy' => 'inert' ), $reader );
$assert( str_repeat( 'a', 64 ) === ( json_decode( (string) $files_by_path( $stale['artifact'], $reader )['website/box-tree/index.json']['bytes'], true )['source_hash'] ?? null ), 'a-stale-sidecar-stays-stale' );
$assert( array() === $bound_sidecars( $stale['artifact'], $reader ), 'blocks-engine-still-refuses-a-stale-sidecar' );

// Dropping an unproven dynamic script after compilation moves the binding again.
$preview = Static_Site_Importer_Client_Script_Policy::apply(
	$artifact,
	array(
		'client_script_policy'     => 'isolated_preview',
		'client_script_isolated'   => true,
		'client_script_provenance' => 'test',
	),
	$reader
);
$preview_files = $files_by_path( $preview['artifact'], $reader );
foreach ( $preview['artifact']['files'] as &$preview_file ) {
	$preview_file = array(
		'path'    => $preview_file['path'],
		'content' => (string) $preview_files[ $preview_file['path'] ]['bytes'],
	);
}
unset( $preview_file );
$plan    = array(
	'reference_semantics' => array( 'dynamic_client_assets' => array( 'status' => 'not_proven' ) ),
	'pages'               => array(
		array(
			'source_path'       => 'website/index.html',
			'document_metadata' => array( 'scripts' => array( array( 'order' => 0 ) ) ),
		),
	),
	'diagnostics'         => array(
		array(
			'code'        => 'wordpress_site_plan_script_dynamic_references',
			'source_path' => 'website/index.html#0',
		),
	),
);
$dropped = Static_Site_Importer_Client_Script_Policy::drop_unproven_dynamic_scripts( $preview['artifact'], $plan, $reader );
$assert( 1 === count( $dropped['dropped'] ), 'unproven-inline-script-is-dropped' );
$dropped_files = $files_by_path( $dropped['artifact'], $reader );
$assert( ! str_contains( (string) $dropped_files['website/index.html']['bytes'], 'viewerModel' ), 'unproven-inline-script-is-removed-from-the-page' );
$assert( array( 'website/box-tree/index.json' ) === $bound_sidecars( $dropped['artifact'], $reader ), 'blocks-engine-binds-the-sidecar-after-unproven-scripts-drop' );

// Deferred media intake rewrites a document's media links to their source URLs.
$source_url = 'https://source.example/garden.png';
$deferred   = $capture . '/deferred/website';
mkdir( $deferred . '/box-tree', 0777, true );
file_put_contents( $capture . '/deferred/capture-receipt.json', wp_json_encode( array( 'schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website' ) ) );
file_put_contents( $capture . '/deferred/media-queue.json', wp_json_encode( array( 'schema' => 'example/media-queue/v1', 'entries' => array( array( 'path' => 'deferred-media/a1/garden.png', 'status' => 'pending', 'url' => $source_url ) ) ) ) );
$fixture_html = (string) file_get_contents( __DIR__ . '/fixtures/box-tree-binding/website/index.html' );
$linked_html  = str_replace( '</h1>', '</h1><img src="/deferred-media/a1/garden.png" alt="Garden">', $fixture_html );
foreach ( array( 'index' => $linked_html, 'stale' => $linked_html, 'plain' => $fixture_html ) as $name => $page ) {
	file_put_contents( "{$deferred}/{$name}.html", $page );
	$page_tree = array( 'source_path' => "website/{$name}.html", 'source_hash' => 'stale' === $name ? str_repeat( 'a', 64 ) : hash( 'sha256', $page ) );
	file_put_contents( "{$deferred}/box-tree/{$name}.json", wp_json_encode( array_merge( $captured_tree, $page_tree ), JSON_UNESCAPED_SLASHES ) );
}
file_put_contents( $capture . '/deferred.json', wp_json_encode( array( 'operation' => 'plan', 'client_script_policy' => 'inert', 'source' => array( 'type' => 'files', 'ref' => 'request-bundle:deferred' ) ) ) );
$flags    = array( 'request' => $capture . '/deferred.json' );
$input    = Static_Site_Importer_Import_Command::prepare_request( Static_Site_Importer_Import_Command::resolve_input( array(), $flags ), $flags );
$assert( is_array( $input ), 'deferred-request-admitted' );
$resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:deferred', 'files' );
$reader   = $resolved['payload_reader'];
$artifact = Static_Site_Importer_Content_Policy::admit_artifact( static_site_importer_source_runtime( $resolved['source'], $reader )['artifact'], $reader )['artifact'];
$files    = $files_by_path( $artifact, $reader );
$assert( str_replace( '/deferred-media/a1/garden.png', $source_url, $linked_html ) === $files['website/index.html']['bytes'], 'deferred-intake-changes-only-the-media-url' );
$assert( array( 'website/box-tree/index.json', 'website/box-tree/plain.json' ) === $bound_sidecars( $artifact, $reader ), 'blocks-engine-binds-the-sidecar-after-deferred-intake-and-refuses-the-stale-one' );
$assert( file_get_contents( $deferred . '/box-tree/plain.json' ) === $files['website/box-tree/plain.json']['bytes'], 'a-page-without-deferred-media-keeps-its-sidecar' );
$policy = Static_Site_Importer_Client_Script_Policy::apply( $artifact, array( 'client_script_policy' => 'inert' ), $reader );
$assert( array( 'website/box-tree/index.json', 'website/box-tree/plain.json' ) === $bound_sidecars( $policy['artifact'], $reader ), 'the-binding-survives-deferred-intake-and-the-inert-policy' );

Static_Site_Importer_Request_Bundle::remove_tree( $capture );

if ( $failures ) {
	fwrite( STDERR, "Box-tree binding smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Box-tree binding smoke passed ({$assertions} assertions).\n";
