<?php
/**
 * WordPress and persistence stubs for canonical import ability tests.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone stubs replace the WordPress bootstrap.
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'STATIC_SITE_IMPORTER_PATH', dirname( __DIR__, 2 ) . '/' );
$GLOBALS['ssi_filters']         = array();
$GLOBALS['ssi_can']             = array(
	'edit_posts'    => true,
	'switch_themes' => false,
);
$GLOBALS['ssi_runtime_sources'] = array();
function __( $value ) {
	return $value; }
function wp_json_encode( $value ) {
	return json_encode( $value ); }
function wp_salt( $scheme = 'auth' ) {
	return 'plan-test-salt-' . $scheme;
}
function get_current_blog_id(): int {
	return 1;
}
function wp_generate_uuid4() {
	return '00000000-0000-4000-8000-000000000001'; }
function do_action( $hook ) {
	$GLOBALS['ssi_actions'][] = $hook;
}
function doing_action() {
	return false; }
function did_action() {
	return 0; }
function add_action() {}
function wp_register_ability( $name, $definition ) {
	$GLOBALS['ssi_test_abilities'][ $name ] = $definition;
}
function current_user_can( $capability ) {
	return ! empty( $GLOBALS['ssi_can'][ $capability ] ); }
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
}
function sanitize_text_field( $value ) {
	return (string) $value; }
function apply_filters( $hook, $value, ...$args ) {
	return isset( $GLOBALS['ssi_filters'][ $hook ] ) ? $GLOBALS['ssi_filters'][ $hook ]( $value, ...$args ) : $value; }
class WP_Error {
	private $code;
	private $message;
	private $data;
	function __construct( $code, $message, $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	} function get_error_code() {
		return $this->code;
	} function get_error_message() {
		return $this->message;
	} function get_error_data() {
		return $this->data; }
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error; }
function static_site_importer_source_runtime( $source ) {
	$GLOBALS['ssi_runtime_sources'][] = $source;
	if ( isset( $source['html'] ) ) {
		$files = array(
			array(
				'path'    => 'website/index.html',
				'content' => $source['html'],
			),
		);
	} elseif ( isset( $source['files'] ) ) {
		$files = $source['files'];
	} else {
		$files = array(
			array(
				'path'    => 'website/index.html',
				'content' => '<h1>ZIP</h1>',
			),
		);
	}
	return array(
		'artifact'        => array(
			'schema'          => 'blocks-engine/php-transformer/site-artifact/v1',
			'entrypoint'      => $source['entrypoint'] ?? 'website/index.html',
			'compiler_limits' => $source['metadata']['compiler_limits'] ?? array(),
			'files'           => $files,
		),
		'provider'        => 'canonical-source-test',
		'source_metadata' => array(),
	);
}
function static_site_importer_staged_archive_files( $archive, $return_payload_references = false, ?array &$skipped = null ) {
	$GLOBALS['ssi_staged_archives'][] = $archive;
	if ( 'mixed.zip' === ( $archive['name'] ?? '' ) ) {
		$skipped[] = array(
			'code'        => 'static_site_importer_non_static_file_skipped',
			'source_path' => 'website/assets/style.php',
		);
	}
	return array(
		array(
			'path'    => 'website/index.html',
			'content' => '<h1>Staged ZIP</h1>',
		),
	);
}
function static_site_importer_staged_archive_compiler_limits() {
	return array(
		'max_files'       => 4242,
		'max_file_bytes'  => 10485760,
		'max_total_bytes' => 262144000,
	);
}
function static_site_importer_staged_archive_payload_reader( $archive ) {
	$GLOBALS['ssi_staged_reader_archives'][] = $archive;
	return new class() {
		public function read( array $reference ): string {
			return 'staged bytes'; }
	};
}
class Static_Site_Importer_Compilation_Preparation {
	public static $compiled = 0;
	public static $last_args = array();
	public static $last_artifact = array();
	public static $compiler_diagnostics = array();
	public static $plan_diagnostics = array( array( 'code' => 'planned' ) );
	public static function compile_website_artifact( $artifact, $args ) {
		++self::$compiled;
		self::$last_artifact = $artifact;
		self::$last_args     = $args;
		$plan = array(
			'schema'        => 'blocks-engine/wordpress-site-plan/v2',
			'plan_identity' => array(
				'schema' => 'blocks-engine/wordpress-site-plan-identity/v1',
				'hash'   => hash( 'sha256', 'canonical-import-ability-plan' ),
			),
			'quality'       => array( 'pass' => true ),
			'writes'        => array( array( 'target_path' => 'functions.php' ) ),
			'diagnostics'   => self::$plan_diagnostics,
		);
		if ( 'classic' === ( $args['theme_materialization'] ?? '' ) ) {
			$args['classic_theme_projection'] = Static_Site_Importer_Classic_Theme_Projection::build( $artifact, $plan );
		}
		$args['compiler_diagnostics'] = self::$compiler_diagnostics ?: array(
			array( 'code' => 'normalizer_limit_warning', 'severity' => 'warning', 'message' => 'A normalizer limit was reached after successful compilation.' ),
		);
		return array(
			'artifact'             => $artifact,
			'args'                 => $args,
			'compiled'             => array(),
			'plan'                 => $plan,
			'gutenberg_gaps'       => array(),
			'companion_payload'    => null,
			'materialization_plan' => array(),
		); }
}
class Static_Site_Importer_Theme_Generator {
	public static $applied  = 0;
	public static $last_args = array();
	public static $last_artifact = array();
	public static $drift    = false;
	public static $quality = array( 'pass' => true );
	public static function import_website_artifact( $artifact, $args ) {
		if ( self::$drift && isset( $args['approved_classic_plan_identity'] ) ) {
			return new WP_Error( 'static_site_importer_approved_classic_plan_changed', 'drift' );
		} ++self::$applied;
		self::$last_artifact = $artifact;
		self::$last_args = $args;
		if ( ! empty( $args['report'] ) ) {
			file_put_contents( $args['report'], '{}' );
		}
		return array(
			'report_path'           => $args['report'] ?? '',
			'quality'               => self::$quality,
			'import_report_summary' => array( 'status' => 'completed' ),
		); }
}
// This smoke isolates the service/ability boundary; the real run is covered by smoke-direct-artifact-import.php.
class Static_Site_Importer_Direct_Artifact_Import {
	public static function find_resumable( ...$unused ): string { return ''; }
	public static function start( $artifact, $args, $type, $operation, $provenance, $reader = null ): array|WP_Error {
		if ( $reader ) { $args['_static_site_importer_payload_reader'] = $reader; }
		if ( 'plan' === $operation ) {
			return Static_Site_Importer_Canonical_Import_Service::plan_artifact( $artifact, $args, $type, $provenance );
		}
		$result = Static_Site_Importer_Theme_Generator::import_website_artifact( $artifact, $args );
		return is_wp_error( $result ) ? $result : Static_Site_Importer_Canonical_Import_Service::success( $result, array(), false );
	}
	public static function resume( $id, $args, $type, $operation, $source ): array|WP_Error {
		return self::start( array(), $args, $type, $operation, array() );
	}
}
class Static_Site_Importer_Classic_Theme_Projection {
	public static function build( $artifact, $plan ) {
		return array(
			'schema'   => 'static-site-importer/classic-theme-projection/v1',
			'artifact' => $artifact['entrypoint'] ?? '',
			'plan'     => $plan['schema'] ?? '',
		); }
}
class Static_Site_Importer_Site_Plan_Persistence {
	public static $plans     = array();
	public static $completed = array();
	public static $status    = 'completed';
	public static function materialize( $plan, $args ) {
		self::$plans[] = array(
			'plan' => $plan,
			'args' => $args,
		);
		return array(
			'status'         => self::$status,
			'completed'      => self::$completed,
			'receipt_schema' => 'static-site-importer/materialization-receipt/v2',
			'plan'          => $plan + array(
				'pages'          => array(),
				'source'         => array( 'source_hash' => 'approved', 'provenance' => array() ),
				'template_parts' => array(),
				'assets'         => array(),
			),
			'theme'         => array( 'slug' => 'approved-plan', 'dir' => '/tmp/approved-plan' ),
		);
	}
}
class Static_Site_Importer_URL_Import_Runtime {
	public static array $summary = array();
	public static function run_operation() {
		return array(
			'import_id'             => 'url-import-1',
			'import_report_summary' => self::$summary,
			'continuation'          => false,
			'url_batch_run'         => array( 'diagnostics' => array() ),
			'terminal_batch_result' => array(
				'plan'        => array( 'schema' => 'blocks-engine/wordpress-site-plan/v2' ),
				'diagnostics' => array(),
				'quality'     => array( 'pass' => true ),
			),
		);
	}
}
require dirname( __DIR__, 2 ) . '/includes/abilities.php';
