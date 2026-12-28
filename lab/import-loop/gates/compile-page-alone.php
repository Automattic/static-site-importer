<?php
/**
 * Compile one page of a retained import by itself and print the CPU time it took.
 * Usage: wp eval-file compile-page-alone.php <retained run> <page id>
 */

require __DIR__ . '/prepared-page.php';

[ $shared, $pages, $reader ] = import_loop_prepared_page( $args[0], $args[1] );

$cpu_ms = static function (): float {
	$usage = getrusage();
	return ( $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] ) * 1000 + ( $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'] ) / 1000;
};
$start    = $cpu_ms();
$receipts = ( new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compilePreparedPages( $shared, $pages, $reader );
$elapsed  = $cpu_ms() - $start;
if ( array( $args[1] ) !== array_keys( $receipts ) ) {
	throw new RuntimeException( 'The page did not compile.' );
}
echo json_encode( array( 'cpu_ms' => $elapsed ) ), "\n";
