<?php
/**
 * Smoke coverage for dependency activation after WordPress lifecycle hooks fired.
 *
 * @package StaticSiteImporter
 */

$tmp = sys_get_temp_dir() . '/ssi-plugin-lifecycle-' . getmypid();
define( 'ABSPATH', $tmp . '/wordpress/' );
define( 'WP_PLUGIN_DIR', $tmp . '/plugins' );
// Run the original WP-CLI lifecycle cases by default and the native cases below
// in a separate invocation, since the WP_CLI constant cannot be unset.
if ( '--native' !== ( $argv[1] ?? '' ) ) {
	define( 'WP_CLI', true );
}
mkdir( WP_PLUGIN_DIR . '/late-plugin', 0777, true );
file_put_contents( WP_PLUGIN_DIR . '/late-plugin/late-plugin.php', "<?php\n" );

class WP_Error {
	public function __construct( private string $code, private string $message, private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
class Plugin_Upgrader {
	public function __construct( mixed $skin = null ) {}
	public function install( string $download_link ): bool|WP_Error {
		++$GLOBALS['ssi_install_attempts'];
		if ( 'retry' === $GLOBALS['ssi_install_outcome'] && 1 === $GLOBALS['ssi_install_attempts'] ) {
			return new WP_Error( 'download_failed', 'Download failed.', 'Service Unavailable' );
		}
		mkdir( WP_PLUGIN_DIR . '/absent-plugin', 0777, true );
		file_put_contents( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php', "<?php\n" );
		return true;
	}
}
class Automatic_Upgrader_Skin {}
class WP_CLI {
	public static array $commands = array();
	public static function runcommand( string $command, array $options ): mixed {
		self::$commands[] = array( 'command' => $command, 'options' => $options );
		if ( true !== ( $options['launch'] ?? false ) || false !== ( $options['exit_error'] ?? true ) || 'all' !== ( $options['return'] ?? false ) ) {
			throw new RuntimeException( 'WP-CLI installation command must request a child return code without exiting the parent.' );
		}
		++$GLOBALS['ssi_install_attempts'];
		if ( 'install_failure' === $GLOBALS['ssi_install_outcome'] ) {
			return (object) array( 'return_code' => 1, 'stdout' => '', 'stderr' => '' );
		}
		mkdir( WP_PLUGIN_DIR . '/absent-plugin', 0777, true );
		file_put_contents( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php', "<?php\n" );
		if ( 'install_leaves_maintenance' === $GLOBALS['ssi_install_outcome'] ) {
			// The child upgrader entered maintenance mode and never left it.
			if ( ! is_dir( ABSPATH ) ) {
				mkdir( ABSPATH, 0777, true );
			}
			file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . '; ?>' );
		}
		// Upgraders can persist the entrypoint before reporting a failure. A
		// launched install cannot update this process's cached plugin inventory.
		return (object) array(
			'return_code' => 'install_reconcile' === $GLOBALS['ssi_install_outcome'] ? 1 : 0,
			'stdout'      => '',
			'stderr'      => 'install_reconcile' === $GLOBALS['ssi_install_outcome'] ? 'Download failed: HTTP 503' : '',
		);
	}
}
class SSI_Test_Hook {
	public array $callbacks = array();
}

$GLOBALS['wp_filter']         = array();
$GLOBALS['wp_actions']        = array( 'plugins_loaded' => 1, 'init' => 1, 'wp_loaded' => 1 );
$GLOBALS['wp_current_filter'] = array();
$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_runtime_ready'] = false;
$GLOBALS['ssi_replay_order']  = array();
$GLOBALS['ssi_existing_runs'] = 0;
$GLOBALS['ssi_prepared']      = false;
$GLOBALS['ssi_activation_outcome'] = 'success';
$GLOBALS['ssi_activation_attempts'] = 0;
$GLOBALS['ssi_install_attempts'] = 0;
$GLOBALS['ssi_api_attempts'] = 0;
$GLOBALS['ssi_install_outcome'] = 'success';
$GLOBALS['ssi_plugin_cache_cleans'] = 0;
$GLOBALS['ssi_plugin_cache_deletes'] = 0;
$GLOBALS['ssi_plugin_inventory_cache'] = null;
$GLOBALS['ssi_activation_seen_inventory'] = array();
$GLOBALS['ssi_preparation_calls'] = 0;

function ssi_test_callback_id( callable $callback ): string {
	if ( is_string( $callback ) ) return $callback;
	if ( is_array( $callback ) ) return ( is_object( $callback[0] ) ? spl_object_hash( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
	return spl_object_hash( $callback );
}
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['wp_filter'][ $hook ] ??= new SSI_Test_Hook();
	$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ ssi_test_callback_id( $callback ) ] = array( 'function' => $callback, 'accepted_args' => $accepted_args );
	return true;
}
function remove_action( string $hook, callable $callback, int $priority = 10 ): bool {
	$id = ssi_test_callback_id( $callback );
	if ( ! isset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] ) ) return false;
	unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
	return true;
}
function did_action( string $hook ): int { return (int) ( $GLOBALS['wp_actions'][ $hook ] ?? 0 ); }
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function is_plugin_active( string $plugin_file ): bool { return $GLOBALS['ssi_plugin_active']; }
function plugins_api( string $action, array $args ): object {
	unset( $action );
	++$GLOBALS['ssi_api_attempts'];
	if ( 'unknown-plugin' === $args['slug'] ) {
		return new WP_Error( 'plugins_api_failed', 'Plugin not found.' );
	}
	return (object) array( 'download_link' => 'https://example.test/absent-plugin.zip' );
}
/**
 * Scan plugin entrypoints on disk the way core get_plugins() does.
 *
 * @return array<string,array<string,mixed>>
 */
function ssi_test_scan_plugins(): array {
	$found = array();
	foreach ( (array) glob( WP_PLUGIN_DIR . '/*/*.php' ) as $file ) {
		$basename = basename( dirname( $file ) ) . '/' . basename( $file );
		$found[ $basename ] = array( 'Name' => basename( dirname( $file ) ) );
	}
	return $found;
}
/**
 * Mirror core get_plugins(): scan once, then serve the request-local inventory.
 *
 * @return array<string,array<string,mixed>>
 */
function get_plugins( string $plugin_folder = '' ): array {
	unset( $plugin_folder );
	if ( null === $GLOBALS['ssi_plugin_inventory_cache'] ) {
		$GLOBALS['ssi_plugin_inventory_cache'] = ssi_test_scan_plugins();
	}
	return $GLOBALS['ssi_plugin_inventory_cache'];
}
function wp_cache_delete( string $key, string $group = '' ): bool {
	if ( 'plugins' === $key && 'plugins' === $group ) {
		$GLOBALS['ssi_plugin_inventory_cache'] = null;
	}
	++$GLOBALS['ssi_plugin_cache_deletes'];
	return true;
}
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
	unset( $clear_update_cache );
	++$GLOBALS['ssi_plugin_cache_cleans'];
	wp_cache_delete( 'plugins', 'plugins' );
}
function activate_plugin( string $plugin_file ) {
	++$GLOBALS['ssi_activation_attempts'];
	// Core validate_plugin() checks the request-local inventory before loading.
	$inventory = get_plugins();
	$GLOBALS['ssi_activation_seen_inventory'][] = array(
		'plugin_file' => $plugin_file,
		'known'       => isset( $inventory[ $plugin_file ] ),
	);
	if ( ! isset( $inventory[ $plugin_file ] ) ) {
		return new WP_Error( 'no_plugin_header', 'The plugin does not have a valid header.' );
	}
	if ( 'throw_without_state_change' !== $GLOBALS['ssi_activation_outcome'] ) {
		$GLOBALS['ssi_plugin_active'] = true;
	}
	if ( 'throw_after_state_change' === $GLOBALS['ssi_activation_outcome'] || 'throw_without_state_change' === $GLOBALS['ssi_activation_outcome'] ) {
		throw new RuntimeException( 'Activation callback threw.' );
	}
	if ( 'error_after_state_change' === $GLOBALS['ssi_activation_outcome'] ) {
		return new WP_Error( 'activation_callback_failed', 'Activation callback failed after persistent activation.' );
	}
	add_action(
		'plugins_loaded',
		static function (): void {
			$GLOBALS['ssi_replay_order'][] = 'plugins_loaded';
			add_action(
				'init',
				static function (): void {
					$GLOBALS['ssi_replay_order'][] = 'init';
					if ( ! empty( $GLOBALS['ssi_replay_should_throw'] ) ) {
						// Models a dependency whose own init-time bootstrap was never
						// written to tolerate running outside WordPress's normal
						// per-request lifecycle order (e.g. WooCommerce's real shape).
						throw new RuntimeException( 'Dependency init bootstrap is incompatible with out-of-band replay.' );
					}
					$GLOBALS['ssi_runtime_ready'] = true;
				}
			);
		}
	);
	return null;
}

add_action( 'plugins_loaded', static function (): void { ++$GLOBALS['ssi_existing_runs']; } );
add_action( 'init', static function (): void { ++$GLOBALS['ssi_existing_runs']; } );

require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-plugin-materializer.php';

if ( ! defined( 'WP_CLI' ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-dependency-manager.php';
	$empty = Static_Site_Importer_Dependency_Manager::materialize_lifecycle_dependencies( array(), array( 'materialize_dependencies' => true ) );
	if ( array() !== $empty || 0 !== $GLOBALS['ssi_api_attempts'] || 0 !== $GLOBALS['ssi_install_attempts'] ) {
		throw new RuntimeException( 'An import with no plugin dependencies must make no install requests.' );
	}
	$unknown = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin( 'unknown-plugin', 'unknown-plugin/unknown-plugin.php' );
	$GLOBALS['ssi_install_outcome'] = 'retry';
	$limit = ini_set( 'max_execution_time', '1' );
	$started = $_SERVER['REQUEST_TIME_FLOAT'];
	$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 1;
	$expired = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin( 'absent-plugin', 'absent-plugin/absent-plugin.php' );
	$_SERVER['REQUEST_TIME_FLOAT'] = $started;
	ini_set( 'max_execution_time', $limit );
	if ( 1 !== $GLOBALS['ssi_install_attempts'] || 'failed' !== ( $expired['status'] ?? '' ) || ! str_contains( $expired['error']['message'] ?? '', '(1 attempt)' ) ) {
		throw new RuntimeException( 'A transient failure must not launch another attempt when there is no request budget left.' );
	}
	$GLOBALS['ssi_install_attempts'] = 0;
	$retry = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin( 'absent-plugin', 'absent-plugin/absent-plugin.php', static fn (): bool => $GLOBALS['ssi_plugin_active'] );
	foreach ( glob( WP_PLUGIN_DIR . '/*/*.php' ) ?: array() as $file ) {
		unlink( $file );
		rmdir( dirname( $file ) );
	}
	rmdir( WP_PLUGIN_DIR );
	rmdir( $tmp );
	if ( 4 !== $GLOBALS['ssi_api_attempts'] || 2 !== $GLOBALS['ssi_install_attempts'] || 'installed_activated' !== ( $retry['status'] ?? '' ) || 'failed' !== ( $unknown['status'] ?? '' ) || ! str_contains( $unknown['error']['message'] ?? '', 'Plugin not found in the WordPress.org directory (1 attempt)' ) ) {
		throw new RuntimeException( 'Native dependency setup must skip empty imports, stop on an unknown plugin and recover from a transient download failure.' );
	}
	echo "Plugin materializer native retry smoke test passed.\n";
	exit( 0 );
}

$report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => $GLOBALS['ssi_runtime_ready'],
	static function (): bool {
		$GLOBALS['ssi_prepared'] = true;
		++$GLOBALS['ssi_preparation_calls'];
		return true;
	}
);

$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) $failures[] = $label;
};
$assert( 'activated' === ( $report['status'] ?? '' ), 'dependency-activated' );
$assert( true === $GLOBALS['ssi_runtime_ready'], 'late-runtime-became-available' );
$assert( true === $GLOBALS['ssi_prepared'], 'runtime-preparation-ran' );
$assert( array( 'plugins_loaded', 'init' ) === $GLOBALS['ssi_replay_order'], 'lifecycle-replayed-in-order' );
$assert( 0 === $GLOBALS['ssi_existing_runs'], 'existing-callbacks-not-replayed' );
$assert( 1 === did_action( 'plugins_loaded' ) && 1 === did_action( 'init' ) && 1 === did_action( 'wp_loaded' ), 'action-counts-restored' );
$assert( 1 === ( $report['lifecycle_replay']['plugins_loaded'] ?? 0 ), 'plugins-loaded-replay-reported' );
$assert( 1 === ( $report['lifecycle_replay']['init'] ?? 0 ), 'init-replay-reported' );
$assert( 0 === $GLOBALS['ssi_install_attempts'], 'installed-inactive-does-not-install' );

// A dependency's own init-time bootstrap can throw when replayed out-of-band
// inside this request even though WordPress's active_plugins state already
// reflects a genuinely successful activation (the false-negative this smoke
// test guards: a real install+activation must never be reported as failed
// just because same-request readiness replay could not be proven).
$GLOBALS['ssi_activation_attempts']  = 0;
$GLOBALS['ssi_plugin_active']        = false;
$GLOBALS['ssi_runtime_ready']        = false;
$GLOBALS['ssi_replay_order']         = array();
$GLOBALS['ssi_preparation_calls']    = 0;
$GLOBALS['ssi_replay_should_throw']  = true;
$replay_throw_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => $GLOBALS['ssi_runtime_ready'],
	static function (): bool {
		++$GLOBALS['ssi_preparation_calls'];
		return true;
	}
);
$assert( 'activated_pending_fresh_runtime' === ( $replay_throw_report['status'] ?? '' ), 'lifecycle-replay-throw-defers-to-fresh-runtime-instead-of-failing' );
$assert( true === ( $replay_throw_report['active'] ?? false ) && true === $GLOBALS['ssi_plugin_active'], 'lifecycle-replay-throw-still-reports-the-real-successful-activation' );
$assert( 'static_site_importer_plugin_lifecycle_replay_failed' === ( $replay_throw_report['lifecycle_replay_error']['code'] ?? '' ), 'lifecycle-replay-throw-records-its-cause-as-a-diagnostic-not-a-failure' );
$assert( false === $GLOBALS['ssi_runtime_ready'], 'lifecycle-replay-throw-leaves-readiness-genuinely-unproven-this-request' );
$GLOBALS['ssi_replay_should_throw'] = false;

$GLOBALS['ssi_activation_attempts'] = 0;
$GLOBALS['ssi_plugin_active'] = true;
$active_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => true
);
$assert( 'already_available' === ( $active_report['status'] ?? '' ) && 0 === $GLOBALS['ssi_activation_attempts'], 'active-provider-is-not-reactivated' );

$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_activation_outcome'] = 'error_after_state_change';
$activation_error_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => false,
	static fn (): bool => true
);
$assert( 'activated_pending_fresh_runtime' === ( $activation_error_report['status'] ?? '' ), 'activation-side-effect-reconciled' );
$assert( true === ( $activation_error_report['active'] ?? false ) && in_array( 'reconciled_activated', $activation_error_report['actions'] ?? array(), true ), 'activation-reconciliation-evidence' );

$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_activation_outcome'] = 'throw_after_state_change';
$activation_throw_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => false,
	static fn (): bool => true
);
$assert( 'activated_pending_fresh_runtime' === ( $activation_throw_report['status'] ?? '' ) && true === ( $activation_throw_report['active'] ?? false ) && in_array( 'reconciled_activated', $activation_throw_report['actions'] ?? array(), true ), 'thrown-activation-side-effect-reconciled' );

$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_activation_outcome'] = 'success';
$preparation_pending_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => false,
	static fn () => new WP_Error( 'late_plugin_init_pending', 'Initialization requires a fresh request.' )
);
$assert( 'activated_pending_fresh_runtime' === ( $preparation_pending_report['status'] ?? '' ) && true === ( $preparation_pending_report['active'] ?? false ) && in_array( 'activated', $preparation_pending_report['actions'] ?? array(), true ), 'activation-preparation-pending-fresh-runtime' );

$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_activation_outcome'] = 'throw_without_state_change';
$activation_throw_failure = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'late-plugin',
	'late-plugin/late-plugin.php',
	static fn (): bool => false,
	static fn (): bool => true
);
$assert( 'failed' === ( $activation_throw_failure['status'] ?? '' ) && 'static_site_importer_plugin_activation_failed' === ( $activation_throw_failure['error']['code'] ?? '' ), 'genuine-thrown-activation-failure-rejected' );
$assert( 'late-plugin' === ( $activation_throw_failure['slug'] ?? '' ) && in_array( 'activate', $activation_throw_failure['attempted_actions'] ?? array(), true ) && false !== strpos( (string) ( $activation_throw_failure['error']['message'] ?? '' ), 'Activation callback threw.' ), 'activation-failure-evidence' );

unlink( WP_PLUGIN_DIR . '/late-plugin/late-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/late-plugin' );
$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_activation_outcome'] = 'success';
$GLOBALS['ssi_prepared'] = false;
$GLOBALS['ssi_preparation_calls'] = 0;
$GLOBALS['ssi_install_attempts'] = 0;
$GLOBALS['ssi_plugin_cache_cleans'] = 0;
$GLOBALS['ssi_activation_seen_inventory'] = array();
$GLOBALS['ssi_plugin_inventory_cache'] = null;
// Model a request that scanned the plugin directory before the dependency
// existed. That pre-install inventory stays request-local until SSI refreshes it.
$pre_install_inventory = get_plugins();
$assert( ! isset( $pre_install_inventory['absent-plugin/absent-plugin.php'] ), 'pre-install-inventory-lacks-dependency' );
$absent_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'absent-plugin',
	'absent-plugin/absent-plugin.php',
	static fn (): bool => $GLOBALS['ssi_plugin_active'],
	static function (): bool {
		$GLOBALS['ssi_prepared'] = true;
		++$GLOBALS['ssi_preparation_calls'];
		return true;
	}
);
$assert( 'installed_activated' === ( $absent_report['status'] ?? '' ) && 1 === $GLOBALS['ssi_install_attempts'] && in_array( 'install', $absent_report['attempted_actions'] ?? array(), true ) && in_array( 'activate', $absent_report['attempted_actions'] ?? array(), true ), 'absent-provider-installs-then-activates' );
$assert( 1 === $GLOBALS['ssi_plugin_cache_cleans'], 'newly-installed-provider-refreshes-plugin-cache-before-activation' );
$assert( true === ( WP_CLI::$commands[0]['options']['launch'] ?? false ), 'wp-cli-install-launches-in-child-process' );
$assert( false === ( WP_CLI::$commands[0]['options']['exit_error'] ?? true ) && 'all' === ( WP_CLI::$commands[0]['options']['return'] ?? false ) && ! array_key_exists( 'exit_on_error', WP_CLI::$commands[0]['options'] ?? array() ), 'wp-cli-install-uses-recognized-child-status-options' );
$assert( true === ( $GLOBALS['ssi_activation_seen_inventory'][0]['known'] ?? false ), 'launched-install-refreshes-inventory-before-activation' );
$assert( true === ( $absent_report['active'] ?? false ), 'fresh-entrypoint-activates-in-same-execution' );
$assert( 1 === $GLOBALS['ssi_preparation_calls'] && in_array( 'prepare_runtime', $absent_report['attempted_actions'] ?? array(), true ), 'fresh-entrypoint-prepares-in-same-execution' );

unlink( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/absent-plugin' );
// A prior process installed the plugin: the entrypoint is on disk while this
// request's inventory predates it. Activation must refresh before validating.
$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_install_attempts'] = 0;
$GLOBALS['ssi_plugin_cache_cleans'] = 0;
$GLOBALS['ssi_activation_seen_inventory'] = array();
$GLOBALS['ssi_plugin_inventory_cache'] = null;
$prior_install_inventory = get_plugins();
$assert( ! isset( $prior_install_inventory['stale-plugin/stale-plugin.php'] ), 'prior-process-inventory-lacks-installed-plugin' );
mkdir( WP_PLUGIN_DIR . '/stale-plugin', 0777, true );
file_put_contents( WP_PLUGIN_DIR . '/stale-plugin/stale-plugin.php', "<?php\n" );
$stale_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'stale-plugin',
	'stale-plugin/stale-plugin.php',
	static fn (): bool => $GLOBALS['ssi_plugin_active']
);
$assert( 'activated' === ( $stale_report['status'] ?? '' ) && 0 === $GLOBALS['ssi_install_attempts'], 'prior-process-install-activates-without-reinstalling' );
$assert( 1 === $GLOBALS['ssi_plugin_cache_cleans'], 'prior-process-install-refreshes-plugin-cache-before-activation' );
$assert( true === ( $GLOBALS['ssi_activation_seen_inventory'][0]['known'] ?? false ), 'prior-process-install-refreshes-cached-inventory' );

unlink( WP_PLUGIN_DIR . '/stale-plugin/stale-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/stale-plugin' );
// An upgrader can persist the entrypoint before reporting a terminal failure.
// The reconciled install must still refresh before activating that entrypoint.
$GLOBALS['ssi_plugin_active'] = false;
$GLOBALS['ssi_install_attempts'] = 0;
$GLOBALS['ssi_plugin_cache_cleans'] = 0;
$GLOBALS['ssi_activation_seen_inventory'] = array();
$GLOBALS['ssi_plugin_inventory_cache'] = null;
$GLOBALS['ssi_install_outcome'] = 'install_reconcile';
$reconciled_pre_install = get_plugins();
$assert( ! isset( $reconciled_pre_install['absent-plugin/absent-plugin.php'] ), 'reconciled-pre-install-inventory-lacks-dependency' );
$reconciled_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'absent-plugin',
	'absent-plugin/absent-plugin.php',
	static fn (): bool => $GLOBALS['ssi_plugin_active']
);
$assert( 'activated' === ( $reconciled_report['status'] ?? '' ) && true === ( $reconciled_report['active'] ?? false ) && in_array( 'reconciled_installed', $reconciled_report['actions'] ?? array(), true ), 'reconciled-install-activates-in-same-execution' );
$assert( 1 === $GLOBALS['ssi_install_attempts'], 'reconciled-install-does-not-retry-with-entrypoint-on-disk' );
$assert( 1 === $GLOBALS['ssi_plugin_cache_cleans'], 'reconciled-install-refreshes-plugin-cache-before-activation' );
$assert( true === ( $GLOBALS['ssi_activation_seen_inventory'][0]['known'] ?? false ), 'reconciled-install-refreshes-cached-inventory' );

unlink( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/absent-plugin' );
$GLOBALS['ssi_install_outcome'] = 'install_failure';
$install_failure_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'absent-plugin',
	'absent-plugin/absent-plugin.php',
	static fn (): bool => false
);
$assert( 'failed' === ( $install_failure_report['status'] ?? '' ) && 'absent-plugin' === ( $install_failure_report['slug'] ?? '' ) && in_array( 'install', $install_failure_report['attempted_actions'] ?? array(), true ) && 'static_site_importer_plugin_install_failed' === ( $install_failure_report['error']['code'] ?? '' ), 'installation-failure-evidence' );

// An install that leaves `.maintenance` behind is cleared and fails the dependency.
$GLOBALS['ssi_install_outcome'] = 'install_leaves_maintenance';
$GLOBALS['ssi_plugin_active']   = false;
$maintenance_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'absent-plugin',
	'absent-plugin/absent-plugin.php',
	static fn (): bool => false
);
$assert( ! file_exists( ABSPATH . '.maintenance' ), 'install-maintenance-marker-cleared' );
$assert( 'failed' === ( $maintenance_report['status'] ?? '' ) && 'static_site_importer_plugin_install_left_maintenance_mode' === ( $maintenance_report['error']['code'] ?? '' ) && true === ( $maintenance_report['maintenance_cleared'] ?? false ), 'install-leaving-maintenance-fails' );
$assert( false === ( $maintenance_report['installed'] ?? true ), 'install-leaving-maintenance-is-not-reconciled' );

unlink( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/absent-plugin' );
// A marker the install did not write is left to its owner.
file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = 1; ?>' );
$GLOBALS['ssi_install_outcome'] = 'success';
$preexisting_report = Static_Site_Importer_Plugin_Materializer::ensure_wp_org_plugin(
	'absent-plugin',
	'absent-plugin/absent-plugin.php',
	static fn (): bool => $GLOBALS['ssi_plugin_active']
);
$assert( file_exists( ABSPATH . '.maintenance' ) && 'failed' !== ( $preexisting_report['status'] ?? '' ), 'preexisting-maintenance-marker-untouched' );
unlink( ABSPATH . '.maintenance' );
rmdir( ABSPATH );
unlink( WP_PLUGIN_DIR . '/absent-plugin/absent-plugin.php' );
rmdir( WP_PLUGIN_DIR . '/absent-plugin' );

rmdir( WP_PLUGIN_DIR );
rmdir( $tmp );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, 'FAIL: ' . implode( ', ', $failures ) . "\n" );
	exit( 1 );
}

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --native', $native_status );
if ( 0 !== $native_status ) {
	exit( $native_status );
}
echo "Plugin materializer lifecycle smoke test passed.\n";
