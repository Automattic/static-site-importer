<?php
/**
 * Writes one route's compiled output as plain files for compile-routes.sh.
 * The benchmark driver loads this in place of prepared-page.php, so the output
 * the import retained is written before the driver compiles anything.
 */
declare(strict_types=1);

require __DIR__ . '/prepared-page.php';

function import_loop_write_file( string $file, string $contents ): void {
	if ( ! is_dir( dirname( $file ) ) ) {
		mkdir( dirname( $file ), 0777, true );
	}
	if ( strlen( $contents ) !== file_put_contents( $file, $contents ) ) {
		throw new RuntimeException( 'Could not write ' . $file );
	}
}

function import_loop_write_route( array $receipt, string $dir ): void {
	$json = static fn ( $value ): string => json_encode( $value, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	// A receipt read back from its checkpoint has been through JSON: compare both sides that way.
	$receipt     = json_decode( $json( $receipt ), true, 512, JSON_THROW_ON_ERROR );
	$diagnostics = array( 'page' => $receipt['diagnostics'] ?? array() );
	foreach ( $receipt['compiled_documents'] as $path => &$document ) {
		$root = $path === $receipt['page_id'] ? $dir : $dir . '/documents/' . $path;
		import_loop_write_file( $root . '/blocks.html', $document['serialized_blocks'] );
		$diagnostics[ $path ] = array_intersect_key( $document, array_flip( array( 'diagnostics', 'fallbacks' ) ) );
		$written              = array();
		foreach ( array( 'author_stylesheet_projections', 'assets' ) as $list ) {
			foreach ( $document[ $list ] ?? array() as $index => $style ) {
				if ( ! is_string( $style['content'] ?? null ) || ( 'assets' === $list && 'css' !== ( $style['kind'] ?? '' ) ) ) {
					continue;
				}
				// A generated stylesheet is named by its content: without that
				// hash, a changed rule is a changed line, not another file.
				$name             = 'assets' === $list ? preg_replace( '/-[a-f0-9]{16}(?=\.css$)/', '', $style['path'] ) : $style['path'];
				$written[ $name ] = ( $written[ $name ] ?? 0 ) + 1;
				import_loop_write_file( $root . '/styles/' . $name . ( 1 < $written[ $name ] ? '.' . $written[ $name ] . '.css' : '' ), $style['content'] );
				unset( $document[ $list ][ $index ]['content'] );
			}
		}
		unset( $document['serialized_blocks'], $document['blocks'], $document['diagnostics'], $document['fallbacks'] );
	}
	unset( $document );
	import_loop_write_file( $dir . '/diagnostics.json', $json( $diagnostics ) );
	// What else the page hands to composition. `work` is timings, `artifact` the page's input.
	unset( $receipt['work'], $receipt['artifact'], $receipt['diagnostics'] );
	import_loop_write_file( $dir . '/facts.json', $json( $receipt ) );
}

import_loop_write_route( import_loop_page_checkpoint( (string) getenv( 'IMPORT_LOOP_RETAINED_RUN' ), 'receipts', $argv[2] )['receipt'], getenv( 'IMPORT_LOOP_ROUTE_OUT' ) . '/trunk' );
