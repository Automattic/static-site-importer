<?php
/** Count settings in the composed site plan without booting WordPress. */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

// Load engine classes from the selected source before falling back to Composer
// for the loop's installed dependencies (whose classmap may pin another engine).
$loader = require dirname( __DIR__, 3 ) . '/vendor/autoload.php';
$loader->unregister();
spl_autoload_register(
	static function ( string $class ) use ( $argv, $loader ): void {
		$prefix = 'Automattic\\BlocksEngine\\PhpTransformer\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $argv[1] . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		} else {
			$loader->loadClass( $class );
		}
	}
);

define( 'ABSPATH', __DIR__ );
define( 'SSI_CORPUS_STRUCTURE_LIBRARY', true );
require __DIR__ . '/../structure.php';
require dirname( __DIR__, 3 ) . '/includes/class-static-site-importer-content-policy.php';
require dirname( __DIR__, 3 ) . '/includes/class-static-site-importer-request-bundle.php';

$root = realpath( $argv[2] );
$receipt = json_decode( file_get_contents( $root . '/capture-receipt.json' ), true, 512, JSON_THROW_ON_ERROR );
$reports = Static_Site_Importer_Request_Bundle::capture_receipt_reports( $receipt ) ?? array();
$bundle = Static_Site_Importer_Request_Bundle::files( $root . '/website', $reports, $root );
if ( ! is_array( $bundle ) ) {
	throw new RuntimeException( 'Could not stage capture' );
}
$reader = $bundle['payload_reader'];
$artifact = array(
	'entrypoints'     => array( $receipt['entrypoint'] ?? 'website/index.html' ),
	'files'           => $bundle['files'],
	'compiler_limits' => $bundle['compiler_limits'],
	'reports'         => $reports,
	'provenance'      => array( 'source_url' => $receipt['source']['url'] ?? '' ),
);
$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared( $artifact, $reader );
$pages = $compiler->preparePages( $artifact, $shared, $reader );
$compiled = $compiler->compilePreparedPages( $shared, array_values( $pages ), $reader );
$plan = $compiler->compose( $shared, $compiled, $reader )->sourceReports['wordpress_site_plan'] ?? array();
if ( empty( $plan['pages'] ) ) {
	throw new RuntimeException( 'No composed pages' );
}
$documents = array();
foreach ( array( 'pages', 'templates', 'template_parts', 'synced_patterns' ) as $kind ) {
	array_push( $documents, ...array_column( $plan[ $kind ] ?? array(), 'canonical_block_markup' ) );
}
$runtime = new Runtime();
$counts = ssi_corpus_structure( $documents, array( $runtime, 'parseBlocks' ) );
echo json_encode( array_intersect_key( $counts, array( 'palette' => true, 'custom' => true ) ), JSON_THROW_ON_ERROR ) . "\n";
