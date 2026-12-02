<?php
/**
 * Smoke test: URL imports run through the resumable batch boundary.
 *
 * Run from the repository root:
 * php tests/smoke-url-import-runtime.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once __DIR__ . '/fixtures/core-html-api.php';

$assertions = 0;
$failures   = array();

$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']' . ( '' !== $detail ? ': ' . $detail : '' );
	}
};

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private mixed $data;

		public function __construct( string $code, string $message, mixed $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string {
		return $text;
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $path ): string {
		return rtrim( $path, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		return '00000000-0000-4000-8000-000000000000';
	}
}

$GLOBALS['ssi_url_import_filters'] = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook_name, callable $callback ): void {
		$GLOBALS['ssi_url_import_filters'][ $hook_name ][] = $callback;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook_name, callable $callback ): void {
		$GLOBALS['ssi_url_import_filters'][ $hook_name ][] = $callback;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['ssi_url_import_filters'][ $hook_name ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}

		return $value;
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $hook_name ): int {
		return 0;
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( string $hook_name ): bool {
		return false;
	}
}

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-url-import-runtime.php';
require_once dirname( __DIR__ ) . '/includes/abilities.php';

$missing = Static_Site_Importer_URL_Import_Runtime::run_operation( array() );
$assert( is_wp_error( $missing ), 'missing-url-errors' );
$assert( 'static_site_importer_missing_url' === $missing->get_error_code(), 'missing-url-error-code' );

$import_args = Static_Site_Importer_URL_Import_Runtime::batch_import_args(
	array(
		'url'                                  => 'https://private.example.test/',
		'slug'                                 => 'private-import',
		'overwrite'                            => true,
		'site_title'                           => 'Private Import',
		'stale_page_action'                    => 'draft',
		'require_proven_dynamic_client_assets' => false,
		'source_metadata'                      => array( 'requested_by' => 'external-caller' ),
	),
	array(
		'provider'        => 'test-private-runtime',
		'source_metadata' => array( 'visibility' => 'private' ),
	)
);
$assert( 'Private Import' === $import_args['site_title'], 'url-import-forwards-site-title' );
$assert( 'draft' === $import_args['stale_page_action'], 'url-import-forwards-stale-page-action' );
$assert( 'private-import' === $import_args['slug'], 'url-import-forwards-slug' );
$assert( true === ( $import_args['overwrite'] ?? null ), 'import-args-preserved' );
$assert( false === ( $import_args['require_proven_dynamic_client_assets'] ?? null ), 'url-import-forwards-dynamic-client-policy' );
$assert( 'external-caller' === ( $import_args['source_metadata']['requested_by'] ?? '' ), 'caller-metadata-preserved' );
$assert( 'private' === ( $import_args['source_metadata']['visibility'] ?? '' ), 'provider-metadata-merged' );
$assert( 'test-private-runtime' === ( $import_args['source_metadata']['url_import_provider'] ?? '' ), 'provider-recorded' );

// URL sources materialize only through the resumable batch run and its direct artifact import.
$assert( ! method_exists( 'Static_Site_Importer_URL_Import_Runtime', 'import_url' ), 'provider-shortcut-import-removed' );

$assert( ! method_exists( 'Static_Site_Importer_URL_Import_Runtime', 'website_artifact_from_url' ), 'website-artifact-from-url-removed' );

$client_shell_html = '<!doctype html><html><head><title>App</title>' . str_repeat( '<script src="/app.js"></script>', 25 ) . '</head><body><div id="root"></div></body></html>' . str_repeat( ' ', 120000 );
$client_shell_diagnostic = Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $client_shell_html );
$assert( 'client_rendered_app_shell' === ( $client_shell_diagnostic['type'] ?? '' ), 'client-rendered-shell-diagnostic-detected' );
$assert( 'browser_rendered_capture_required' === ( $client_shell_diagnostic['repair_bucket'] ?? '' ), 'client-rendered-shell-repair-bucket' );
$unbuilt_app_html = '<!doctype html><html lang="en"><head><meta charset="UTF-8" /><title>App</title></head><body><div id="root"></div><script type="module" src="/src/main.tsx"></script></body></html>';
$unbuilt_app_diagnostic = Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $unbuilt_app_html );
$assert( 'client_rendered_app_shell' === ( $unbuilt_app_diagnostic['type'] ?? '' ), 'unbuilt-single-module-app-shell-detected' );
$reduced_capture_html = '<!doctype html><html><head><script type="application/ld+json">{}</script><script>1</script><script>2</script></head><body><div id="app"><button data-x="<span><!-- icon --></span>">Menu</button><main><h1>Server-rendered heading</h1><p>' . str_repeat( 'Visible body text. ', 30 ) . '</p></main></div></body></html>';
$reduced_capture_diagnostic = Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $reduced_capture_html );
$assert( array() === $reduced_capture_diagnostic, 'attribute-comment-does-not-truncate-visible-page-text' );

$server_rendered_diagnostic = Static_Site_Importer_URL_Fetcher::html_source_diagnostic( '<!doctype html><html><head><title>Server</title></head><body><main><h1>Server rendered</h1><p>' . str_repeat( 'Useful page content. ', 80 ) . '</p></main><script src="/tracking.js"></script></body></html>' );
$assert( array() === $server_rendered_diagnostic, 'server-rendered-html-not-flagged-as-client-shell' );
$framework_server_rendered_html = '<!doctype html><html><head>' . str_repeat( '<script src="/framework.js"></script>', 42 ) . str_repeat( ' ', 100000 ) . '</head><body><main><article><h1>Billboard</h1><p>' . str_repeat( 'Server content. ', 50 ) . '</p></article></main></body></html>';
$assert( array() === Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $framework_server_rendered_html ), 'framework-heavy-server-html-not-flagged-as-client-shell' );
$image_gallery_html = '<!doctype html><html><head>' . str_repeat( '<script src="/gallery.js"></script>', 25 ) . str_repeat( ' ', 100000 ) . '</head><body>' . str_repeat( '<figure><img src="/photo.jpg" alt=""></figure>', 10 ) . '</body></html>';
$assert( array() === Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $image_gallery_html ), 'script-heavy-image-gallery-not-flagged-as-client-shell' );

$assert( function_exists( 'static_site_importer_ability_import' ), 'canonical-url-ability-is-available' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo sprintf( "URL import runtime smoke passed (%d assertions).\n", $assertions );
