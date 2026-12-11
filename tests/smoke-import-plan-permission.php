<?php
/**
 * Smoke test for the canonical import ability's permission callback.
 *
 * Run with: php tests/smoke-import-plan-permission.php
 *
 * @package StaticSiteImporter
 */

error_reporting( E_ALL );

define( 'ABSPATH', __DIR__ . '/' );

function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['ssi_smoke_caps'], true );
}

function doing_action( string $hook ): bool {
	return false;
}

function did_action( string $hook ): int {
	return 0;
}

function add_action( string $hook, callable|string $callback ): void {}

function apply_filters( string $hook, bool $allowed, array $input ): bool {
	$filter = $GLOBALS['ssi_smoke_filters'][ $hook ] ?? null;
	return $filter ? $filter( $allowed, $input ) : $allowed;
}

require_once dirname( __DIR__ ) . '/includes/abilities.php';

$actors = array(
	'edit_posts only' => array( array( 'edit_posts' ), false, false, false ),
	'theme switcher'  => array( array( 'edit_posts', 'switch_themes' ), false, true, false ),
	'administrator'   => array( array( 'edit_posts', 'switch_themes', 'install_themes' ), false, true, true ),
	'host opt-in'     => array( array( 'edit_posts' ), true, true, false ),
);
$failed = 0;
foreach ( $actors as $actor => list( $capabilities, $widen_plan, $can_plan, $can_apply ) ) {
	$GLOBALS['ssi_smoke_caps']    = $capabilities;
	$GLOBALS['ssi_smoke_filters'] = $widen_plan ? array(
		'static_site_importer_can_plan_imports' => static fn( bool $allowed, array $input ): bool => $allowed || ( 'plan' === $input['operation'] && current_user_can( 'edit_posts' ) ),
	) : array();
	foreach ( array( 'url', 'files', 'figma' ) as $source_type ) {
		foreach ( array( 'plan' => $can_plan, 'apply' => $can_apply ) as $operation => $expected ) {
			$allowed = static_site_importer_ability_import_permission_callback(
				array(
					'operation' => $operation,
					'source'    => array( 'type' => $source_type ),
				)
			);
			$passed  = $expected === $allowed;
			$failed += (int) ! $passed;
			printf( "%s: %s — %s (%s)\n", $passed ? 'PASS' : 'FAIL', $actor, $operation, $source_type );
		}
	}
}
exit( $failed ? 1 : 0 );
