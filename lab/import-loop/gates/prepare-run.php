<?php
/**
 * Redo a retained import's shared and page preparation with another engine,
 * into a new run directory prepared-page.php reads.
 * Usage: prepare-run.php <autoload> <retained run> <new run> <page>...
 * Prints whether the shared plan changed.
 */
declare(strict_types=1);

[, $autoload, $run, $out] = $argv;
$pages                    = array_slice( $argv, 4 );
require $autoload;
require __DIR__ . '/prepared-page.php';

$write    = static function ( string $relative, array $record ) use ( $out ): array {
	$raw = json_encode( $record, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR );
	if ( ! is_dir( dirname( $out . '/' . $relative ) ) ) {
		mkdir( dirname( $out . '/' . $relative ), 0777, true );
	}
	if ( strlen( $raw ) !== file_put_contents( $out . '/' . $relative, $raw ) ) {
		throw new RuntimeException( 'Could not write ' . $relative );
	}
	return array(
		'file'   => $relative,
		'sha256' => hash( 'sha256', $raw ),
	);
};
$compiler = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
$artifact = import_loop_sharded( $run, 'artifact' );
$reader   = import_loop_payloads( $run );
$shared   = $compiler->prepareShared( $artifact, $reader );
$plans    = $compiler->preparePages( $artifact, $shared, $reader );
$refs     = array();
foreach ( $pages as $page ) {
	$refs[ $page ] = $write(
		'page-plans/' . hash( 'sha256', $page ) . '.json',
		array( 'payload' => array( 'plan' => $plans[ $page ] ?? throw new RuntimeException( 'Preparation dropped the page ' . $page ) ) )
	);
}
$shards = array();
foreach ( $shared['artifact']['files'] as $index => $file ) {
	$shards[] = $write( sprintf( 'shared-files/%05d.json', $index ), array( 'file' => $file ) );
}
$digest                      = $shared['digest'];
$shared['artifact']['files'] = array();
$ref                         = $write(
	'shared-plan.json',
	array(
		'payload' => array( 'plan' => $shared ),
		'shards'  => $shards,
	)
);
$write(
	'run.json',
	array(
		'payload' => array(
			'refs' => array(
				'shared' => $ref,
				'pages'  => $refs,
			),
		),
	)
);
symlink( realpath( $run ) . '/payloads', $out . '/payloads' );
echo import_loop_sharded( $run, 'shared' )['digest'] === $digest ? "identical\n" : "changed\n";
