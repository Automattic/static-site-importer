<?php
/**
 * A ZIP of a capture root keeps its declared reports where the files source
 * keeps them, through the uploaded and the staged ZIP path (#1940).
 *
 * Run from the repository root:
 * php tests/smoke-zip-capture-report-paths.php
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Standalone smoke builds real archives.

require_once __DIR__ . '/fixtures/direct-import-harness.php';

$failures = array();
$assert   = static function ( bool $ok, string $label, $detail = null ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = 'FAIL [' . $label . '] ' . json_encode( $detail );
	}
};

$capture = array();
foreach ( array( 'capture-receipt.json', 'interaction-states.json', 'website/index.html' ) as $path ) {
	$capture[ $path ] = (string) file_get_contents( __DIR__ . '/fixtures/captured-menu/' . $path );
}
$receipt = static fn( array $changes ): string => (string) json_encode( array_merge( json_decode( $capture['capture-receipt.json'], true ), $changes ) );
$binary  = "\x89PNG\r\n\x1a\n" . str_repeat( "\x00\xff", 32 );
$root    = array( 'capture-receipt.json', 'interaction-states.json', 'website/index.html' );
$moved   = array( 'website/capture-receipt.json', 'website/index.html', 'website/interaction-states.json' );

$no_receipt = $capture;
unset( $no_receipt['capture-receipt.json'] );

// Each case: archive entries, source metadata, archive limits, artifact paths, declared reports.
$cases = array(
	'capture reports stay at the root'         => array( $capture, array(), array(), $root, array( 'capture-receipt.json', 'interaction-states.json' ) ),
	'nested, missing, unsafe and undeclared'   => array(
		array(
			'capture-receipt.json' => $receipt( array( 'reports' => array( './reports/evidence.json', 'missing.json', '../escape.json', '/abs.json', 'reports/shot.png' ) ) ),
			'reports/evidence.json' => '{}',
			'reports/shot.png'      => $binary,
			'notes.json'            => '{}',
			'../escape.json'        => '{}',
		) + $capture,
		array(),
		array(),
		array( 'reports/evidence.json', 'reports/shot.png', 'website/capture-receipt.json', 'website/escape.json', 'website/index.html', 'website/interaction-states.json', 'website/notes.json' ),
		array( 'reports/evidence.json', 'reports/shot.png' ),
	),
	'caller-declared reports win'              => array( $capture, array( 'reports' => array( 'interaction-states.json' ) ), array(), array( 'interaction-states.json', 'website/capture-receipt.json', 'website/index.html' ), array( 'interaction-states.json' ) ),
	'receipt without reports'                  => array( array( 'capture-receipt.json' => $receipt( array( 'reports' => null ) ) ) + $capture, array(), array(), $moved, null ),
	'receipt with another schema'              => array( array( 'capture-receipt.json' => $receipt( array( 'schema' => 'other/receipt/v1' ) ) ) + $capture, array(), array(), 'image_resource_unresolved', null ),
	'no receipt'                               => array( $no_receipt, array(), array(), array( 'website/index.html', 'website/interaction-states.json' ), null ),
	'no receipt, caller-declared reports'      => array( $no_receipt, array( 'reports' => array( 'interaction-states.json' ) ), array(), array( 'website/index.html', 'website/interaction-states.json' ), array( 'interaction-states.json' ) ),
	'receipt over the entry limit is not read' => array( array( 'capture-receipt.json' => $receipt( array( 'pad' => bin2hex( random_bytes( 2048 ) ) ) ) ) + $capture, array(), array( 'max_entry_uncompressed_bytes' => 2048 ), array( 'website/index.html', 'website/interaction-states.json' ), null ),
	'entry count limit'                        => array( $capture, array(), array( 'max_entries' => 2 ), 'static_site_importer_archive_entry_count_exceeded', null ),
	'total size limit'                         => array( $capture, array(), array( 'max_total_uncompressed_bytes' => 1024 ), 'static_site_importer_archive_total_uncompressed_bytes_exceeded', null ),
);

$limits = array();
foreach ( array( 'static_site_importer_archive_limits', 'static_site_importer_staged_archive_limits' ) as $hook ) {
	add_filter( $hook, static function ( array $configured ) use ( &$limits ): array {
		return array_merge( $configured, $limits );
	} );
}
$archive_path = $GLOBALS['test_root'] . '/capture.zip';
add_filter(
	'static_site_importer_resolve_source_reference',
	static fn( $resolved, string $reference ) => 'staged-capture' === $reference ? array( 'source' => array( 'zip' => array( 'name' => 'capture.zip', 'staged_path' => $archive_path ) ) ) : $resolved
);
$import = static function ( array $source ): array {
	$count  = count( $GLOBALS['ssi_harness_imports'] );
	$result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'zip-capture', 'source' => $source ) );
	return array( $result, $count < count( $GLOBALS['ssi_harness_imports'] ) ? end( $GLOBALS['ssi_harness_imports'] ) : null );
};
// Captured dialog evidence, once projected into the plan.
$dialog = static fn( ?array $imported ): bool => str_contains( (string) json_encode( $imported['plan'] ?? null, JSON_UNESCAPED_SLASHES ), 'blocksEngineDialog' );
$markup = static fn( ?array $imported ): array => array_map( static fn( string $documents ): array => array_column( $imported['plan'][ $documents ] ?? array(), 'canonical_block_markup' ), array( 'pages', 'templates', 'template_parts' ) );

try {
	foreach ( $cases as $label => list( $entries, $metadata, $limits, $expected, $reports ) ) {
		$zip = new ZipArchive();
		$zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		foreach ( $entries as $path => $content ) {
			$zip->addFromString( $path, $content );
		}
		$zip->close();
		$sources = array(
			'uploaded' => array( 'zip' => array( 'name' => 'capture.zip', 'content_base64' => base64_encode( (string) file_get_contents( $archive_path ) ) ) ),
			'staged'   => array( 'ref' => 'staged-capture' ),
		);
		foreach ( $sources as $transport => $source ) {
			$name = $label . ':' . $transport;
			list( $result, $imported ) = $import( $source + array( 'type' => 'zip', 'metadata' => $metadata ) );
			if ( is_string( $expected ) ) {
				$assert( $expected === ( $result['error']['code'] ?? null ), $name, $result['error'] ?? $result );
				continue;
			}
			$paths = array_column( $imported['artifact']['files'] ?? array(), 'path' );
			sort( $paths );
			$assert( $expected === $paths, $name . ':paths', array( $paths, $result['error'] ?? null ) );
			$assert( $reports === ( $imported['artifact']['reports'] ?? null ), $name . ':reports', $imported['artifact']['reports'] ?? null );
			foreach ( $imported['artifact']['files'] ?? array() as $file ) {
				if ( 'reports/shot.png' === $file['path'] && 'staged' === $transport ) {
					$reader = static_site_importer_staged_archive_payload_reader( array( 'name' => 'capture.zip', 'staged_path' => $archive_path ) );
					$assert( isset( $file['payload_reference'] ) && $binary === $reader->read( $file['payload_reference'] ), $name . ':payload-reference', $file );
				}
			}
			if ( $entries === $capture && array() === $metadata ) {
				$files = array_map( static fn( string $path ): array => array( 'path' => $path, 'content' => $capture[ $path ] ), array_keys( $capture ) );
				list( , $equivalent ) = $import( array( 'type' => 'files', 'files' => $files, 'metadata' => array( 'reports' => $reports ) ) );
				$assert( $dialog( $equivalent ) && $dialog( $imported ), $name . ':capture-evidence-is-projected' );
				$assert( $markup( $equivalent ) === $markup( $imported ), $name . ':blocks-match-the-files-source' );
			}
		}
	}

	// Test the readers directly so archive admission is independent of compilation.
	$limits = array( 'max_entries' => 5000 );
	// The capture receipt is also a file, and the website root is a directory entry.
	foreach ( array( 'folders' => array( 3000, 3000 ), 'file limit' => array( 5000, 0 ), 'raw limit' => array( 5000, 5000 ) ) as $label => list( $page_count, $directory_count ) ) {
		$zip = new ZipArchive();
		$zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( 'capture-receipt.json', $receipt( array( 'reports' => array() ) ) );
		$zip->addEmptyDir( 'website' );
		for ( $i = 0; $i < $directory_count; $i++ ) {
			$zip->addEmptyDir( 'website/dir-' . $i );
		}
		for ( $i = 0; $i < $page_count; $i++ ) {
			$folder = $i < $directory_count ? 'dir-' . $i . '/' : '';
			$zip->addFromString( 'website/' . $folder . 'page-' . $i . '.html', '<p>Archive page</p>' );
		}
		$zip->close();
		$bundle = Static_Site_Importer_Request_Bundle::prepare(
			array( 'source' => array( 'type' => 'zip', 'ref' => 'request-bundle:capture.zip' ) ),
			dirname( $archive_path ) . '/request.json'
		);
		$staged   = static_site_importer_staged_archive_files( array( 'name' => 'capture.zip', 'staged_path' => $archive_path ) );
		$uploaded = static_site_importer_rest_archive_files( array( 'name' => 'capture.zip', 'content_base64' => base64_encode( (string) file_get_contents( $archive_path ) ) ) );
		if ( 'folders' === $label ) {
			$resolved = apply_filters( 'static_site_importer_resolve_source_reference', null, 'request-bundle:capture.zip', 'files' );
			$assert( is_array( $bundle ) && 3000 === count( $resolved['source']['files'] ?? array() ), 'folders:request-bundle retains all pages' );
			foreach ( array( 'staged' => $staged, 'uploaded' => $uploaded ) as $transport => $files ) {
				$pages = is_array( $files ) ? array_filter( array_column( $files, 'path' ), static fn( string $path ): bool => str_ends_with( $path, '.html' ) ) : array();
				$assert( 3000 === count( $pages ), 'folders:' . $transport . ' ZIP retains all pages' );
			}
			continue;
		}
		$measured = 'file limit' === $label ? '5001 files' : '10002 entries';
		$maximum  = 'file limit' === $label ? '5000 files' : '10001 entries';
		foreach ( array( 'request-bundle' => $bundle, 'staged' => $staged, 'uploaded' => $uploaded ) as $reader => $result ) {
			$message = is_wp_error( $result ) ? $result->get_error_message() : '';
			$assert( is_wp_error( $result ) && 'static_site_importer_archive_entry_count_exceeded' === $result->get_error_code(), $label . ':' . $reader . ':code' );
			$assert( str_contains( $message, $measured ) && str_contains( $message, $maximum ), $label . ':' . $reader . ':message', $message );
		}
	}
} finally {
	ssi_harness_cleanup();
}

if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "ZIP capture report paths smoke passed.\n";
