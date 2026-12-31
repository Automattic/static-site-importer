<?php
/**
 * Prints the scripts the packaged form runtime adds to the block editor, keyed
 * by the WordPress script they follow.
 */
// phpcs:ignoreFile -- Standalone CLI fixture: a minimal WordPress hook and script queue.

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );

$hooks   = array();
$scripts = array();
function add_filter( string $hook, callable $callback ): void {
	$GLOBALS['hooks'][ $hook ][] = $callback;
}
function add_action( string $hook, callable $callback ): void {
	add_filter( $hook, $callback );
}
function wp_add_inline_script( string $handle, string $script, string $position = 'after' ): bool {
	$GLOBALS['scripts'][ $handle ][ $position ][] = $script;
	return true;
}

require dirname( __DIR__, 2 ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';
Static_Site_Importer_Provider_Form_Runtime_V1::register();
foreach ( $hooks['enqueue_block_editor_assets'] ?? array() as $callback ) {
	$callback();
}
echo json_encode( $scripts );
