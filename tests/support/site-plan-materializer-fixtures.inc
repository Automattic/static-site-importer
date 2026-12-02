<?php
/**
 * Block registration and reusable compiler fixtures for site-plan materialization.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime as Blocks_Engine_WordPress_Runtime;

$block_runtime = new Blocks_Engine_WordPress_Runtime();
// The standalone transformer runtime parses blocks but does not own registrations.
$register_document_blocks = static function ( array $blocks ) use ( &$register_document_blocks ): void {
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$name = $block['blockName'] ?? null;
		if ( is_string( $name ) && '' !== $name && ! WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			WP_Block_Type_Registry::get_instance()->register( $name, array() );
		}
		if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$register_document_blocks( $block['innerBlocks'] );
		}
	}
};

$register_plan_blocks = static function ( array $candidate ) use ( $register_document_blocks, $block_runtime ): void {
	foreach ( array( 'pages', 'templates', 'template_parts' ) as $group ) {
		foreach ( $candidate[ $group ] ?? array() as $document ) {
			$register_document_blocks( $block_runtime->parseBlocks( (string) ( $document['canonical_block_markup'] ?? '' ) ) );
		}
	}
};

$compile_basic_plan = static function () use ( $register_plan_blocks ): array {
	$artifact = array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'      => '<html><head><link rel="stylesheet" href="/assets/site.css"></head><body><header><p>Header</p></header><main><img src="assets/logo.svg"><h1>Home</h1></main></body></html>',
			'about.html'      => '<main><h1>About</h1></main>',
			'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
			'assets/site.css' => 'main { background: url(assets/logo.svg); }',
		),
	);
	$result   = ( new ArtifactCompiler() )->compile( $artifact )->toArray();
	$plan     = $result['source_reports']['wordpress_site_plan'];

	$register_plan_blocks( $plan );
	return array( $artifact, $result, $plan );
};

$compile_classic_projection = static function (): array {
	$artifact = array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'      => '<html><head><link rel="stylesheet" href="assets/site.css"></head><body><header><a href="about.html">Nav</a></header><main><img src="assets/logo.svg" onerror="alert(1)"><a href="javascript:alert(1)">Unsafe</a><h1>Home</h1></main><footer>Footer</footer><script>alert(1)</script></body></html>',
			'about.html'      => '<main><h1>About</h1><img src="assets/logo.svg"></main>',
			'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
			'assets/site.css' => 'main{background:url(logo.svg)}',
		),
	);
	$plan = ( new ArtifactCompiler() )->compile( $artifact )->toArray()['source_reports']['wordpress_site_plan'];
	return array( $plan, Static_Site_Importer_Classic_Theme_Projection::build( $artifact, $plan ) );
};
