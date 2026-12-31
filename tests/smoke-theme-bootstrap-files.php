<?php
/**
 * A long functions.php is split into the parts its headings name. The split
 * theme registers the same callbacks in the same order and returns the same
 * values, and reads a long body only when it runs.
 *
 * Run from the repository root: php tests/smoke-theme-bootstrap-files.php
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-bootstrap-files.php';

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
};

function sanitize_title( string $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' );
}
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	$GLOBALS['hooks'][] = array( $hook, $priority, $args, $callback );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	add_action( $hook, $callback, $priority, $args );
}
function record( string $value ): void {
	$GLOBALS['record'][] = $value;
}

$rows  = var_export( array_combine( array_map( static fn( int $row ): string => 'row-' . $row, range( 1, 300 ) ), range( 1, 300 ) ), true );
$calls = str_repeat( "\trecord( 'style ' . \$prefix );\n", 200 );
$php   = <<<PHP
<?php
\$prefix = 'a';
function sample_name(): string {
	/* A comment inside a function names no part. */
	return 'sample';
}
/* Theme runtime: page styles. */
\$count = 0;
add_action( 'enqueue', static function () use ( \$prefix, &\$count ): void {
	if ( \$count > 1 ) return;
	++\$count;
{$calls}}, 5 );
/* Theme runtime: lookup_table. */
\$table = static function (): array {
	return {$rows};
};
add_filter( 'lookup', static function ( string \$key ) use ( \$table ): int {
	static \$rows;
	\$rows ??= \$table();
	return \$rows[ \$key ] ?? 0;
} );
function counted(): int {
	static \$calls = 0;
	\$unused = {$rows};
	return ++\$calls;
}

/* Static Site Importer language ownership: said in a sentence. */
if ( isset( \$count ) ) {
	\$prefix = 'b';
}
/* Not a part: the statement goes on. */
else {
	\$prefix = 'c';
}
/* Static Site Importer files beside this one. */
\$beside = basename( __DIR__ ) . '/' . basename( __FILE__ );
/* Theme runtime: page styles. */
add_filter( 'last', static fn( string \$value ): string => \$value . \$prefix . sample_name() );
PHP;

$files = Static_Site_Importer_Theme_Bootstrap_Files::split( $php );
$assert(
	array( 'functions.php', 'inc/runtime.php', 'inc/page-styles.php', 'inc/page-styles-enqueue.php', 'inc/lookup-table.php', 'inc/lookup-table-table.php', 'inc/language-ownership.php', 'inc/page-styles-2.php' ) === array_keys( $files ),
	'Each heading names a file, and so does each long body: ' . implode( ' ', array_keys( $files ) )
);
$assert( strlen( $files['functions.php'] ?? '' ) < 1024, 'functions.php only loads its parts.' );
$assert( str_contains( $files['functions.php'] ?? '', '__FILE__' ), 'Code that asks for its own path stays in functions.php.' );
$assert( str_contains( $files['inc/lookup-table.php'] ?? '', 'static $calls = 0;' ), 'A function that remembers its last call stays whole.' );

$run = static function ( array $files, string $directory ): array {
	mkdir( $directory . '/inc', 0777, true );
	foreach ( $files as $path => $content ) {
		file_put_contents( $directory . '/' . $path, $content );
	}
	$GLOBALS['hooks']  = array();
	$GLOBALS['record'] = array();
	( static function () use ( $directory ): void {
		require $directory . '/functions.php';
		record( 'beside ' . ( basename( dirname( $directory . '/functions.php' ) ) . '/functions.php' === $beside ? 'same' : $beside ) );
		record( (string) counted() . counted() );
	} )();
	$loaded  = count( array_filter( get_included_files(), static fn( string $file ): bool => str_starts_with( $file, realpath( $directory ) . '/' ) ) );
	$results = array();
	foreach ( $GLOBALS['hooks'] as [ $hook, $priority, $args, $callback ] ) {
		$results[] = array( $hook, $priority, $args, 'enqueue' === $hook ? array( $callback(), $callback(), $callback() ) : array( $callback( 'row-7' ), $callback( 'row-300' ), $callback( 'none' ) ) );
	}
	return array( $results, $GLOBALS['record'], $loaded );
};
$root  = sys_get_temp_dir() . '/ssi-bootstrap-files-' . bin2hex( random_bytes( 6 ) );
$split = $run( $files, $root . '/split' );
// The same functions cannot be declared twice in one process: rename them for the whole file.
$one   = $run( array( 'functions.php' => str_replace( array( 'function sample_name', 'function counted', 'sample_name()' ), array( 'function whole_name', 'function whole_counted', 'whole_name()' ), $php ) ), $root . '/whole' );
$one[1][1] = $split[1][1];
$assert( $one[0] === $split[0], 'Both register the same callbacks in the same order, with the same results.' );
$assert( $one[1] === $split[1], 'Both do the same when they run.' );
$assert( 6 === $split[2], 'Loading the theme leaves the long bodies unread: ' . $split[2] . ' files.' );

$source = Static_Site_Importer_Theme_Bootstrap_Files::source( $root . '/split' );
$assert( str_contains( $source, "record( 'style ' . \$prefix );" ) && str_contains( $source, 'language ownership' ), 'The whole source can still be read.' );

// A repeated import recognises its own theme, and one with a changed part as changed.
$assert( Static_Site_Importer_Theme_Bootstrap_Files::holds_source( $root . '/split', $php ), 'The files of a bootstrap are known again.' );
file_put_contents( $root . '/split/inc/runtime.php', "\n// Changed by hand.\n", FILE_APPEND );
$assert( ! Static_Site_Importer_Theme_Bootstrap_Files::holds_source( $root . '/split', $php ), 'A changed part is not the bootstrap anymore.' );

$assert( array() === Static_Site_Importer_Theme_Bootstrap_Files::split( "<?php\n/* Theme runtime: one. */\nadd_action( 'a', 'b' );\n/* Theme runtime: two. */\nadd_action( 'c', 'd' );\n" ), 'A short bootstrap stays one file.' );
foreach ( array( 'namespace Example;', 'return;', 'use Example\Name;' ) as $statement ) {
	$assert( array() === Static_Site_Importer_Theme_Bootstrap_Files::split( "<?php\n{$statement}\n" . substr( $php, 6 ) ), "A file with a top-level `{$statement}` stays whole." );
}
$assert( array() === Static_Site_Importer_Theme_Bootstrap_Files::split( $php . "\nif (" ), 'A file that does not parse is left for the parse check to report.' );

foreach ( array( 'split', 'whole' ) as $directory ) {
	array_map( 'unlink', array_merge( glob( "{$root}/{$directory}/inc/*" ), glob( "{$root}/{$directory}/*.php" ) ) );
	rmdir( "{$root}/{$directory}/inc" );
	rmdir( "{$root}/{$directory}" );
}
rmdir( $root );
if ( $failures > 0 ) {
	exit( 1 );
}
fwrite( STDOUT, "smoke-theme-bootstrap-files: ok\n" );
