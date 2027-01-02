<?php
/**
 * Client-script policy contract coverage.
 *
 * Run from the repository root:
 * php tests/smoke-client-script-policy.php
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-client-script-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-diagnostic-projection.php';

$assertions = 0;
$failures   = array();
$assert     = static function ( bool $condition, string $label ) use ( &$assertions, &$failures ): void {
	++$assertions;
	if ( ! $condition ) {
		$failures[] = 'FAIL [' . $label . ']';
	}
};

$artifact = array(
	'schema'     => 'blocks-engine/php-transformer/site-artifact/v1',
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array(
			'path'      => 'website/index.html',
			'mime_type' => 'text/html',
			'content'   => '<link rel="preload" href="assets/app.js" as="script"><link rel="modulepreload" href="assets/module.mjs"><link rel="stylesheet" href="assets/site.css"><link rel="preload" href="assets/font.woff2" as="font"><main>Safe content</main><script>window.inline=true</script><script src="assets/app.js"></script><script src="https://cdn.example.test/app.js"></script><script type="module" src="assets/module.mjs"></script><script type="application/ld+json">{"@type":"Organization"}</script><script src="data:text/javascript,alert(1)"></script><script>window.gtag("config", "UA-test")</script>',
		),
		array(
			'path'      => 'website/assets/app.js',
			'mime_type' => 'application/javascript',
			'content'   => 'window.local=true;',
		),
		array(
			'path'      => 'website/assets/module.mjs',
			'mime_type' => 'text/javascript',
			'content'   => 'export default true;',
		),
		array(
			'path'      => 'website/assets/site.css',
			'mime_type' => 'text/css',
			'content'   => 'main{color:green}',
		),
	),
);

$inert      = Static_Site_Importer_Client_Script_Policy::apply( $artifact, array() );
$inert_html = (string) ( $inert['artifact']['files'][0]['content'] ?? '' );
$inert_rows = array_merge( $inert['report']['dropped'], $inert['report']['quarantined'] );
$classes    = array_column( $inert_rows, 'class' );
sort( $classes, SORT_STRING );
$paths = array_column( $inert['artifact']['files'], 'path' );

$assert( 'inert' === $inert['report']['policy'], 'default-is-inert' );
$assert( str_contains( $inert_html, 'Safe content' ) && ! str_contains( $inert_html, '<script' ), 'inert-removes-executable-and-data-markup' );
$assert( ! in_array( 'website/assets/app.js', $paths, true ) && ! in_array( 'website/assets/module.mjs', $paths, true ) && in_array( 'website/assets/site.css', $paths, true ), 'inert-removes-local-script-assets-only' );
$assert( ! str_contains( $inert_html, 'modulepreload' ) && ! str_contains( $inert_html, 'as="script"' ) && str_contains( $inert_html, 'stylesheet' ) && str_contains( $inert_html, 'as="font"' ), 'inert-removes-script-preloads-only' );
$assert( array( 'data', 'data', 'inline', 'local', 'local', 'local', 'module', 'preload', 'preload', 'remote', 'telemetry' ) === $classes, 'inert-classifies-inline-local-remote-module-data-telemetry-and-preloads' );
$assert( 2 === count( $inert['report']['quarantined'] ) && 'data' === $inert['report']['quarantined'][0]['class'], 'data-is-quarantined-and-never-executed' );
$structured = $inert['artifact']['files'][0]['metadata']['structured_data'] ?? array();
$assert( 1 === count( $structured ) && 'Organization' === $structured[0]['data']['@type'] && 'application/ld+json' === $structured[0]['type'], 'quarantined-jsonld-facts-remain-available-to-the-provider-neutral-producer' );
$invalid_data = Static_Site_Importer_Client_Script_Policy::apply(
	array(
		'files' => array(
			array(
				'path'    => 'index.html',
				'content' => '<script type="application/ld+json">invalid</script><script type="application/ld+json" src="https://example.test/data">{"@type":"Event"}</script>',
			),
		),
	),
	array()
);
$assert( empty( $invalid_data['artifact']['files'][0]['metadata']['structured_data'] ) && ! str_contains( $invalid_data['artifact']['files'][0]['content'], '<script' ), 'invalid-and-externally-sourced-data-do-not-become-structured-facts' );

$unproven = Static_Site_Importer_Client_Script_Policy::apply(
	$artifact,
	array(
		'client_script_policy'     => 'isolated_preview',
		'client_script_provenance' => array( 'ref' => 'upload:sha256:abc123' ),
	)
);
$assert( 'inert' === $unproven['report']['policy'] && empty( $unproven['report']['preserved'] ), 'isolated-policy-without-runtime-isolation-remains-inert' );

$preview      = Static_Site_Importer_Client_Script_Policy::apply(
	$artifact,
	array(
		'client_script_policy'     => 'isolated_preview',
		'client_script_isolated'   => true,
		'client_script_provenance' => array( 'ref' => 'upload:sha256:abc123' ),
	)
);
$preview_html = (string) ( $preview['artifact']['files'][0]['content'] ?? '' );
$assert( 'isolated_preview' === $preview['report']['policy'] && 'untrusted_imported_code' === $preview['report']['trust'] && 'upload:sha256:abc123' === $preview['report']['provenance'], 'isolated-policy-requires-and-records-provenance' );
$assert( str_contains( $preview_html, 'window.inline=true' ) && str_contains( $preview_html, 'modulepreload' ) && 11 === count( $preview['report']['preserved'] ) && empty( $preview['report']['dropped'] ) && empty( $preview['report']['quarantined'] ), 'isolated-preview-preserves-scripts-and-preloads-without-granting-trust' );

$base64_html     = '<main>Base64 content</main><script src="js/main.js"></script>';
$base64_script   = 'window.base64Script=true;';
$base64_artifact = array(
	'schema'     => 'blocks-engine/php-transformer/site-artifact/v1',
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array(
			'path'           => 'website/index.html',
			'mime_type'      => 'text/html',
			'content_base64' => base64_encode( $base64_html ),
		),
		array(
			'path'           => 'website/js/main.js',
			'mime_type'      => 'application/javascript',
			'content_base64' => base64_encode( $base64_script ),
		),
	),
);
$base64_inert    = Static_Site_Importer_Client_Script_Policy::apply( $base64_artifact, array() );
$base64_files    = array_column( $base64_inert['artifact']['files'], null, 'path' );
$base64_dropped  = array_column( $base64_inert['report']['dropped'], null, 'path' );
$base64_filtered = base64_decode( (string) ( $base64_files['website/index.html']['content_base64'] ?? '' ), true );

$assert( is_string( $base64_filtered ) && str_contains( $base64_filtered, 'Base64 content' ) && ! str_contains( $base64_filtered, '<script' ) && ! isset( $base64_files['website/index.html']['content'] ), 'inert-filters-base64-html-in-place' );
$assert( ! isset( $base64_files['website/js/main.js'] ), 'inert-removes-base64-script-assets' );
$assert( hash( 'sha256', $base64_script ) === ( $base64_dropped['website/js/main.js']['sha256'] ?? '' ), 'base64-script-report-hashes-decoded-bytes' );

$base64_preview = Static_Site_Importer_Client_Script_Policy::apply(
	$base64_artifact,
	array(
		'client_script_policy'     => 'isolated_preview',
		'client_script_isolated'   => true,
		'client_script_provenance' => 'fixture:base64',
	)
);
$assert( $base64_artifact['files'] === $base64_preview['artifact']['files'], 'isolated-preview-preserves-base64-artifact-bytes' );

$dynamic_html     = '<main>Dynamic assets</main><script src="js/runtime.js"></script><script>window.inlineDynamic = document.createElement("script"); document.body.appendChild(document.createElement("img"));</script><script src="js/proven.js"></script>';
$dynamic_script   = 'var img = document.createElement("img"); img.src = "assets/built.png"; document.body.appendChild(img);';
$dynamic_artifact = array(
	'schema'     => 'blocks-engine/php-transformer/site-artifact/v1',
	'entrypoint' => 'website/index.html',
	'files'      => array(
		array(
			'path'      => 'website/index.html',
			'mime_type' => 'text/html',
			'content'   => $dynamic_html,
		),
		array(
			'path'      => 'website/js/runtime.js',
			'mime_type' => 'application/javascript',
			'content'   => $dynamic_script,
		),
		array(
			'path'      => 'website/js/proven.js',
			'mime_type' => 'application/javascript',
			'content'   => 'window.proven = true;',
		),
	),
);
$dynamic_plan     = array(
	'reference_semantics' => array( 'dynamic_client_assets' => array( 'status' => 'not_proven' ) ),
	'reference_tokens'    => array(
		array(
			'token'       => 'asset-aaaaaaaaaaaaaaaa',
			'target_path' => 'assets/js/runtime.js',
		),
	),
	'assets'              => array(
		array(
			'target_path' => 'assets/js/runtime.js',
			'source_path' => 'website/js/runtime.js',
		),
	),
	'pages'               => array(
		array(
			'source_path'       => 'website/index.html',
			'document_metadata' => array(
				'scripts' => array(
					array(
						'order'           => 0,
						'asset_reference' => '{{wordpress-site-plan:asset:asset-aaaaaaaaaaaaaaaa}}',
					),
					array( 'order' => 1 ),
					array(
						'order'           => 2,
						'asset_reference' => '{{wordpress-site-plan:asset:asset-bbbbbbbbbbbbbbbb}}',
					),
				),
			),
		),
	),
	'diagnostics'         => array(
		array(
			'code'        => 'wordpress_site_plan_script_dynamic_references',
			'source_path' => 'website/index.html#0',
		),
		array(
			'code'        => 'wordpress_site_plan_script_dynamic_references',
			'source_path' => 'website/index.html#1',
		),
		array(
			'code'        => 'wordpress_site_plan_script_external_unproven',
			'source_path' => 'website/index.html#2',
		),
	),
);
$dynamic_loss     = Static_Site_Importer_Client_Script_Policy::drop_unproven_dynamic_scripts( $dynamic_artifact, $dynamic_plan );
$dynamic_files    = array_column( $dynamic_loss['artifact']['files'], null, 'path' );
$filtered_html    = (string) ( $dynamic_files['website/index.html']['content'] ?? '' );
$loss_rows        = $dynamic_loss['dropped'];
$asset_rows       = array_values( array_filter( $loss_rows, static fn( array $row ): bool => 'asset' === ( $row['type'] ?? '' ) ) );
$inline_rows      = array_values( array_filter( $loss_rows, static fn( array $row ): bool => 'inline' === ( $row['type'] ?? '' ) ) );

$assert( ! isset( $dynamic_files['website/js/runtime.js'] ) && isset( $dynamic_files['website/js/proven.js'] ), 'loss-pass-removes-only-the-unproven-script-file' );
$assert( ! str_contains( $filtered_html, 'runtime.js' ) && ! str_contains( $filtered_html, 'inlineDynamic' ) && str_contains( $filtered_html, 'js/proven.js' ) && str_contains( $filtered_html, 'Dynamic assets' ), 'loss-pass-strips-only-the-unproven-script-tags' );
$assert( 1 === count( $asset_rows ) && 'website/js/runtime.js' === $asset_rows[0]['path'] && 'website/index.html' === $asset_rows[0]['source_document'] && 'js/runtime.js' === $asset_rows[0]['src'] && hash( 'sha256', $dynamic_script ) === $asset_rows[0]['sha256'], 'loss-pass-reports-the-unproven-asset-row' );
$assert( 1 === count( $inline_rows ) && 'website/index.html' === $inline_rows[0]['path'] && 'inline' === $inline_rows[0]['type'], 'loss-pass-reports-the-unproven-inline-row' );
$assert( array( 'path', 'class', 'type', 'source_document', 'sha256' ) === array_keys( $inline_rows[0] ), 'loss-rows-keep-the-closed-report-row-shape' );
$dynamic_summary = Static_Site_Importer_Diagnostic_Projection::import_report_summary(
	array( 'client_script_policy' => array( 'dropped' => $loss_rows ) ),
	array()
);
$assert( 2 === ( $dynamic_summary['removed_script_count'] ?? null ), 'summary-counts-unproven-dynamic-asset-and-inline-rows' );

$proven_plan       = array( 'reference_semantics' => array( 'dynamic_client_assets' => array( 'status' => 'proven' ) ) );
$proven_plan_input = Static_Site_Importer_Client_Script_Policy::drop_unproven_dynamic_scripts( $dynamic_artifact, $proven_plan );
$assert( $dynamic_artifact === $proven_plan_input['artifact'] && array() === $proven_plan_input['dropped'], 'proven-plans-take-no-loss' );

// A capture producer that records one document per device keeps every device stylesheet inert and generates two
// scripts that select the matching device document: one activates its styles, viewport and <html> attributes, the
// other its <body> attributes. The policy accepts each accepted producer form byte for byte (table below):
// - current:  tests/fixtures/device-selection/, generated from the current producer by
//             tools/regenerate-device-selection-fixture.mjs (data-liberation-agent v0.49.4: replaceChild activation and
//             the device-class step);
// - previous: tests/fixtures/device-selection-previous/, the earlier generated form (node.after activation, no
//             device-class step) that frozen corpus captures still contain;
// - capture:  tests/fixtures/device-selection-capture/, both scripts copied byte for byte from a real v0.49.4 capture.
$markers      = array( Static_Site_Importer_Capture_Evidence::DEVICE_SELECTION, Static_Site_Importer_Capture_Evidence::DEVICE_BODY );
$run_policy   = static function ( string $html ): array {
	$result = Static_Site_Importer_Client_Script_Policy::apply(
		array(
			'entrypoint' => 'website/index.html',
			'files'      => array( array( 'path' => 'website/index.html', 'mime_type' => 'text/html', 'content' => $html ) ),
		),
		array()
	);
	return array( (string) $result['artifact']['files'][0]['content'], $result['report'] );
};
$kept_markers = static function ( string $html ) use ( $markers ): array {
	return array_values( array_filter( $markers, static fn( string $marker ): bool => str_contains( $html, '<script ' . $marker ) ) );
};
$mutate       = static function ( string $html, string $from, string $to ) use ( $assert ): string {
	$assert( '' !== $from && 1 === substr_count( $html, $from ), 'mutation-target-is-unique: ' . substr( $from, 0, 40 ) );
	return '' === $from ? $html : str_replace( $from, $to, $html );
};

// The roots data is embedded in both the selection and the body script; change only the body script's copy.
$mutate_in_body_script = static function ( string $html, string $from, string $to ) use ( $mutate ): string {
	$offset = (int) strpos( $html, '<script ' . Static_Site_Importer_Capture_Evidence::DEVICE_BODY );
	return substr( $html, 0, $offset ) . $mutate( substr( $html, $offset ), $from, $to );
};

$replace_activation = 'node.parentNode.replaceChild(copy,node);}';
$after_activation   = 'node.after(copy);}';
$class_step         = 'document.querySelectorAll(\'[data-blocks-engine-capture-device-class]\')';
$device_forms       = array(
	'current'  => array(
		'dir'        => 'device-selection',
		'activation' => $replace_activation,
		'class_step' => true,
		'generated'  => true,
	),
	'previous' => array(
		'dir'        => 'device-selection-previous',
		'activation' => $after_activation,
		'class_step' => false,
		'generated'  => true,
	),
	'capture'  => array(
		'dir'        => 'device-selection-capture',
		'activation' => $replace_activation,
		'class_step' => true,
		'generated'  => false,
	),
);

foreach ( $device_forms as $form => $spec ) {
	$device_page   = (string) file_get_contents( __DIR__ . '/fixtures/' . $spec['dir'] . '/index.html' );
	$device_source = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/' . $spec['dir'] . '/source.json' ), true );
	$label         = static fn( string $name ): string => $form . ': ' . $name;

	// Drift guard: the producer's scripts must be accepted byte for byte. Changing the template means updating the
	// policy's template pieces and regenerating the fixture together.
	$drift_hint = ' (fixture from ' . ( $device_source['producer'] ?? '?' ) . ( $spec['generated'] ? '; run tools/regenerate-device-selection-fixture.mjs)' : ')' );
	$assert( 1 === substr_count( $device_page, '<script ' . $markers[0] ) && 1 === substr_count( $device_page, '<script ' . $markers[1] ) && 2 === substr_count( $device_page, '<script' ), $label( 'device-fixture-has-exactly-the-producer-scripts' ) . $drift_hint );
	$assert( 1 === substr_count( $device_page, $spec['activation'] . '})();</script>' ) && ( $spec['class_step'] ? 1 : 0 ) === substr_count( $device_page, $class_step ), $label( 'device-fixture-is-the-declared-form' ) );
	if ( ! $spec['generated'] ) {
		preg_match_all( '#<script data-blocks-engine-capture-device-(selection|body)="">.*?</script>#s', $device_page, $copied );
		$assert( ( $device_source['scripts_sha256'] ?? null ) === array_combine( array_map( static fn( string $kind ): string => 'device-' . $kind, $copied[1] ), array_map( static fn( string $tag ): string => hash( 'sha256', $tag ), $copied[0] ) ), $label( 'capture-fixture-scripts-match-the-recorded-capture-bytes' ) );
	}

	list( $device_html, $device_report ) = $run_policy( $device_page );
	$assert( $markers === $kept_markers( $device_html ), $label( 'producer-device-scripts-match-the-policy-template' ) . $drift_hint );
	$assert( $device_page === $device_html, $label( 'device-selection-page-is-unchanged' ) );
	$assert( array() === $device_report['dropped'] && array() === $device_report['quarantined'] && 2 === count( $device_report['preserved'] ) && array( 'device_selection' ) === array_values( array_unique( array_column( $device_report['preserved'], 'class' ) ) ), $label( 'device-selection-scripts-are-reported-as-preserved' ) );

	// A retired template (the scalar device-style check from before the token-list marker) is dropped.
	$scalar_check                        = 'if(node.getAttribute(\'' . Static_Site_Importer_Capture_Evidence::DEVICE_STYLE . '\')!==key)continue;';
	$token_check                         = 'if(node.getAttribute(\'' . Static_Site_Importer_Capture_Evidence::DEVICE_STYLE . '\').split(/\\s+/).indexOf(key)===-1)continue;';
	list( $scalar_html, $scalar_report ) = $run_policy( $mutate( $device_page, $token_check, $scalar_check ) );
	$assert( array( $markers[1] ) === $kept_markers( $scalar_html ) && 1 === count( $scalar_report['dropped'] ), $label( 'retired-scalar-device-selection-tail-is-dropped' ) );

	// Only the published capture vocabulary is trusted: the same scripts under producer-specific names are dropped.
	list( $foreign_html, $foreign_report ) = $run_policy( str_replace( 'data-blocks-engine-capture-', 'data-producer-', $device_page ) );
	$assert( ! str_contains( $foreign_html, '<script' ) && 2 === count( $foreign_report['dropped'] ), $label( 'device-scripts-under-other-names-are-dropped' ) );

	// Every other script on the same page is still dropped, including a marker lookalike.
	list( $mixed_html, $mixed_report ) = $run_policy( str_replace( '</body>', '<script>window.tracker=1;</script><script data-blocks-engine-capture-device-selection="">window.evil=1;</script></body>', $device_page ) );
	$assert( $markers === $kept_markers( $mixed_html ) && ! str_contains( $mixed_html, 'window.tracker' ) && ! str_contains( $mixed_html, 'window.evil' ), $label( 'unrelated-and-marker-lookalike-scripts-are-still-dropped' ) );
	$assert( 2 === count( $mixed_report['dropped'] ), $label( 'unrelated-and-marker-lookalike-scripts-are-reported-as-dropped' ) );

	// Retired producer templates are not accepted: the pre-#652 styles activator (document.write re-parse) is dropped.
	$retired_styles                        = '<script data-blocks-engine-capture-device-styles="">(function(){var node=document.currentScript.previousElementSibling,key=document.documentElement.getAttribute(\'data-blocks-engine-capture-selected-document\');if(node.getAttribute(\'data-blocks-engine-capture-device-style\')!==key)return;var copy=node.cloneNode(true);copy.setAttribute(\'media\',node.getAttribute(\'data-blocks-engine-capture-source-media\'));copy.removeAttribute(\'data-blocks-engine-capture-device-style\');document.write(copy.outerHTML);})();</script>';
	list( $retired_html, $retired_report ) = $run_policy( str_replace( '</head>', $retired_styles . '</head>', $device_page ) );
	$assert( ! str_contains( $retired_html, 'data-blocks-engine-capture-device-styles' ) && ! str_contains( $retired_html, 'document.write' ) && 1 === count( $retired_report['dropped'] ), $label( 'retired-device-styles-script-is-dropped' ) );

	// A near miss of the template, or data outside the allowlist, falls back to dropping the script.
	$selection_tail = $spec['activation'] . '})();</script>';
	$style_start    = (int) strpos( $device_page, 'var styles=document.querySelectorAll' );
	$style_runtime  = substr( $device_page, $style_start, (int) strpos( $device_page, $selection_tail ) + strlen( $spec['activation'] ) - $style_start );
	$selection_open = '<script data-blocks-engine-capture-device-selection="">';
	$rejected       = array(
		'retired-selection-template-without-style-activation' => array( $markers[0], $mutate( $device_page, $style_runtime, '' ) ),
		'appended-code-after-the-template'        => array( $markers[0], $mutate( $device_page, $selection_tail, $spec['activation'] . "fetch('//example.test/x');})();</script>" ) ),
		'prepended-code-before-the-template'      => array( $markers[0], $mutate( $device_page, $selection_open . '(function(){', $selection_open . 'fetch("//example.test/x");(function(){' ) ),
		'extra-script-attribute'                  => array( $markers[0], $mutate( $device_page, $selection_open, '<script data-blocks-engine-capture-device-selection="" type="module">' ) ),
		'external-source'                         => array( $markers[0], $mutate( $device_page, $selection_open, '<script data-blocks-engine-capture-device-selection="" src="https://example.test/x.js">' ) ),
		'unknown-top-level-config-key'            => array( $markers[0], $mutate( $device_page, '{"selection":', '{"extra":1,"selection":' ) ),
		'activation-near-miss-argument-order'     => array( $markers[0], $mutate( $device_page, $selection_tail, 'node.parentNode.replaceChild(node,copy);}})();</script>' ) ),
		'activation-near-miss-insert-before'      => array( $markers[0], $mutate( $device_page, $selection_tail, 'node.before(copy);}})();</script>' ) ),
		'token-list-tail-near-miss-comparison'    => array( $markers[0], $mutate( $device_page, '.split(/\\s+/).indexOf(key)===-1', '.split(/\\s+/).indexOf(key)<0' ) ),
		'token-list-tail-near-miss-regex'         => array( $markers[0], $mutate( $device_page, '.split(/\\s+/).indexOf(key)===-1', '.split(/ +/).indexOf(key)===-1' ) ),
		'retired-selected-viewport-marker-lookup' => array( $markers[0], $mutate( $device_page, 'meta[name="viewport"]', 'meta[data-blocks-engine-capture-selected-viewport]' ) ),
		'body-default-document-outside-roots'     => array( $markers[1], $mutate_in_body_script( $device_page, '\'+"desktop"+\'', '\'+"tablet"+\'' ) ),
		'appended-code-after-the-body-template'   => array( $markers[1], $mutate( $device_page, '});})();</script>', "});fetch('//example.test/x');})();</script>" ) ),
	);
	if ( $spec['class_step'] ) {
		$rejected['device-class-step-near-miss-method'] = array( $markers[1], $mutate( $device_page, 'node.classList.add(token);});});});})();', 'node.classList.toggle(token);});});});})();' ) );
		$rejected['device-class-step-near-miss-guard']  = array( $markers[1], $mutate( $device_page, 'if(!Object.prototype.hasOwnProperty.call(classes,key))return;', '' ) );
	} else {
		$rejected['foreign-step-in-place-of-device-class'] = array( $markers[1], $mutate( $device_page, 'node.setAttribute(\'style\',styles[key]);});});})();', 'node.setAttribute(\'style\',styles[key]);});document.body.setAttribute(\'onload\',\'x\');});})();' ) );
	}
	if ( $spec['generated'] ) {
		$rejected += array(
			'unknown-viewport-attribute-name'       => array( $markers[0], $mutate( $device_page, '"id":"mobile-viewport"', '"http-equiv":"refresh"' ) ),
			'catastrophic-backtracking-pattern'     => array( $markers[0], $mutate( $device_page, 'Mobile|Android|iPhone', '(a+)+$' ) ),
			'regexp-flag-outside-producer-set'      => array( $markers[0], $mutate( $device_page, '"flags":"i"', '"flags":"is"' ) ),
			'literal-less-than-in-embedded-data'    => array( $markers[0], $mutate( $device_page, '"evidence":"neutral fixture"', '"evidence":"<!--<script>"' ) ),
			'unknown-root-attribute'                => array( $markers[1], $mutate_in_body_script( $device_page, '"body":{"class":"body-mobile"}', '"body":{"onload":"x"}' ) ),
			'literal-less-than-in-body-script-data' => array( $markers[1], $mutate_in_body_script( $device_page, '"body":{"class":"body-mobile"}', '"body":{"class":"<!--"}' ) ),
		);
	}
	foreach ( $rejected as $case_label => $case ) {
		list( $marker, $html ) = $case;
		list( $filtered_html ) = $run_policy( $html );
		$assert( ! in_array( $marker, $kept_markers( $filtered_html ), true ), $label( 'device-script-rejected: ' . $case_label ) );
		$assert( array_values( array_diff( $markers, array( $marker ) ) ) === $kept_markers( $filtered_html ), $label( 'device-script-rejection-is-scoped: ' . $case_label ) );
	}
}

// A script body larger than PCRE's backtrack limit must not erase the page around it (#2797).
$large_script = Static_Site_Importer_Client_Script_Policy::apply(
	array(
		'files' => array(
			array(
				'path'      => 'website/index.html',
				'mime_type' => 'text/html',
				'content'   => '<main><h1>Bakery</h1><p>Fresh bread.</p></main><script>var DATA="' . str_repeat( 'A', 1100 * 1024 ) . '";</script>',
			),
		),
	),
	array()
);
$large_html   = (string) ( $large_script['artifact']['files'][0]['content'] ?? '' );
$assert( '<main><h1>Bakery</h1><p>Fresh bread.</p></main>' === $large_html, 'large-inline-script-is-dropped-without-erasing-the-page' );

// The class a dropped script gave the root at startup stays, so rules that need it still apply (blocks-engine#10443).
foreach (
	array(
		'added at startup'      => array( '<html lang="en">', "document.documentElement.classList.add('js'); const b=1;", '<html class="js" data-blocks-engine-capture-script-class="js" lang="en">' ),
		'beside its own class'  => array( '<html class="wide" lang="en">', 'const f=()=>{go()};document.documentElement.classList.add("js","ready")', '<html class="wide js ready" data-blocks-engine-capture-script-class="js ready" lang="en">' ),
		'already there'         => array( '<html class="js">', "document.documentElement.classList.add('js')", '<html class="js">' ),
		'added later'           => array( '<html lang="en">', "b.onclick=()=>{\ndocument.documentElement.classList.add('menu-open')}", '<html lang="en">' ),
		'on the body'           => array( '<html lang="en">', "document.body.classList.add('enhanced')", '<html lang="en">', '<body class="enhanced">' ),
		'taken away again'      => array( '<html lang="en">', "document.body.classList.add('loading');\nonload=()=>document.body.classList.remove('loading')", '<html lang="en">' ),
		'added on a condition'  => array( '<html lang="en">', "if(dark)\ndocument.documentElement.classList.add('dark')", '<html lang="en">' ),
		'quoted and commented' => array( '<html lang="en">', "const text = \";document.documentElement.classList.add('fake');\"; /* document.body.className='fake'; */", '<html lang="en">' ),
		'IIFE not invoked'      => array( '<html lang="en">', "(() => { document.documentElement.classList.add('fake'); });", '<html lang="en">' ),
		'body class assignment' => array( '<html lang="en">', "document.body.classList.add('old'); document.body.className = 'new ready';", '<html lang="en">', '<body class="new ready">' ),
		'add after load handler' => array( '<html lang="en">', "onload=()=>document.body.classList.remove('old'); document.body.classList.add('ready');", '<html lang="en">', '<body class="ready">' ),
	) as $case_label => $root_case
) {
	list( $root_tag, $script_body, $expected_tag ) = $root_case;
	$root_result = Static_Site_Importer_Client_Script_Policy::apply(
		array(
			'files' => array(
				array(
					'path'      => 'website/index.html',
					'mime_type' => 'text/html',
					'content'   => $root_tag . '<head></head><body><p>Hi</p><script>' . $script_body . '</script></body></html>',
				),
			),
		),
		array()
	);
	$assert( $expected_tag . '<head></head>' . ( $root_case[3] ?? '<body>' ) . '<p>Hi</p></body></html>' === ( $root_result['artifact']['files'][0]['content'] ?? '' ), 'startup-root-class: ' . $case_label );
}

// A rule that only hides the page's text while `<body>` has a startup class goes, and any other rule stays (#4631).
$startup_pages = static function ( array $pages, string $linked = '' ): array {
	$files = array();
	foreach ( $pages as $index => list( $css, $body, $script ) ) {
		$files[] = array(
			'path'    => 'website/' . $index . '.html',
			'content' => '<html><head><link rel="stylesheet" href="site.css"><style>' . $css . '</style></head><body>' . $body . '<script>' . $script . '</script></body></html>',
		);
	}
	$files[] = array(
		'path'    => 'website/site.css',
		'content' => $linked,
	);
	$results = array();
	foreach ( Static_Site_Importer_Client_Script_Policy::apply( array( 'files' => $files ), array() )['artifact']['files'] as $file ) {
		preg_match( '~<(html[^>]*)>.*<style>(.*)</style>.*<(body[^>]*)>~s', (string) $file['content'], $found );
		$results[] = $found ? array( trim( ( 'html' === $found[1] ? '' : $found[1] ) . ' ' . ( 'body' === $found[3] ? '' : $found[3] ) ), $found[2] ) : (string) $file['content'];
	}
	return $results;
};
$startup_menu = '<header><nav id="n"><a href="#a">Menu</a></nav><button aria-controls="n">Open</button></header>';
$startup_main = '<main><h1>Cafe</h1><section class="answer"><p>Yes, cash is fine.</p></section></main>';
$startup_tabs = '<main><h1>Cafe</h1><p class="panel on">Soup</p><p class="panel">Steak</p></main>';
$startup_over = '<div class="over"><p>Search the menu</p></div>' . $startup_main;
$startup_pics = '<main><p>Hi</p><img class="day" src="a.png" alt="Day"><img class="night" src="b.png" alt="Night"></main>';
$startup_body = "document.body.classList.add('js');";
foreach (
	array(
		'answers'                                  => array( '.js .answer{display:none}.js .open .answer{display:block}', '.js .open .answer{display:block}' ),
		'answers by their height'                  => array( '.js .answer{max-height:0;overflow:hidden;transition:max-height .3s}.js .open .answer{max-height:200px}', '.js .open .answer{max-height:200px}' ),
		'all tab panels but one'                   => array( '.js .panel{display:none}.js .panel.on{display:block}', '.js .panel.on{display:block}', $startup_tabs ),
		'a section until it scrolls into view'     => array( '.js .answer{visibility:hidden}.js .answer.in{visibility:visible}', '.js .answer.in{visibility:visible}' ),
		'a section in a list with a menu'          => array( '.js nav,.js .answer{display:none}', '.js nav{display:none}', $startup_menu . $startup_main ),
	) as $case_label => $startup_case
) {
	$startup_result = $startup_pages( array( array( $startup_case[0], $startup_case[2] ?? $startup_main, $startup_case[3] ?? $startup_body ) ) );
	$assert( array( 'body class="js"', $startup_case[1] ) === $startup_result[0], 'startup-class: hides ' . $case_label );
}
foreach (
	array(
		'a menu'                              => array( '.js nav{display:none}', $startup_menu . $startup_main ),
		'links outside the main part'         => array( '.js .answer{display:none}', '<div class="answer"><a href="#a">Visit</a></div><main><h1>Cafe</h1></main>' ),
		'an icon in a button'                 => array( '.js .icon{display:none}', '<main><h1>Cafe</h1><button><span class="icon">+</span>More</button></main>' ),
		'a tab panel the import converts'     => array( '.js .panel{display:none}', '<main><h1>Cafe</h1><div class="panel" role="tabpanel">Soup</div></main>' ),
		'a popup'                             => array( '.over{position:fixed;inset:0}.over{background:#fff}.js .over{display:none}', $startup_over ),
		'a panel laid over the page'          => array( '.over{position:absolute;inset:0;background:#fff}.js .over{display:none}', $startup_over ),
		'a wrapper around a dialog'           => array( '.js .answer{display:none}.js .answer div{position:fixed;inset:0}', '<main><h1>Cafe</h1><div class="answer"><p>Hi</p><div role="dialog">Open daily</div></div></main>' ),
		'a dialog with a drawn backdrop'      => array( '.answer::before{content:"";position:fixed;inset:0}.js .answer{display:none}' ),
		'a dialog over pictures'              => array( '.js .panel{display:none}.panel div{position:fixed;inset:0}', '<header><h1>Art</h1></header><main><img src="a.jpg" alt="Sea"><div class="panel"><div role="dialog"><img src="a.jpg" alt="Sea"><button>Close</button></div></div></main>' ),
		'slides stacked by their start'       => array( '.answer{grid-row-start:1;grid-column-start:1}.js .answer{display:none}' ),
		'a caption in a stacked slide'        => array( 'section{grid-area:1/1}.js p{display:none}' ),
		'nothing, for want of overflow'       => array( '.js .answer{max-height:0}' ),
		'a section stacked on another'        => array( '.answer{grid-area:1/1}.js .answer{display:none}' ),
		'a section a pointer shows'           => array( '.js .answer{display:none}.js main:hover .answer{display:block}' ),
		'a section on phones only'            => array( '@media(max-width:600px){.js .answer{display:none}}' ),
		'what is hidden without it too'       => array( '.answer{display:none}.js .answer{display:none}.js .answer.on{display:block}' ),
		'slides it also lays out'             => array( '.slide{display:none}.js .slide{display:grid;visibility:hidden}.js .slide.on{visibility:visible}', '<main><h1>News</h1><p class="slide on">Today</p><p class="slide">Later</p></main>' ),
		'one text for another'                => array( '.spin{display:none}.js .answer{display:none}.js .spin{display:block}', '<main><h1>Cafe</h1><p class="spin">Loading</p><p class="answer">Yes</p></main>' ),
		'one picture for another'             => array( '.js{color:#fff}.night,.js .day{display:none}.js .night{display:block}', $startup_pics ),
		'nothing, and shows the page'         => array( 'body{visibility:hidden}body.js{visibility:visible;overflow:hidden}' ),
		'nothing, and fixes an opening'       => array( '.intro{display:none}.js .intro{display:grid;position:fixed;inset:0;background:#fff}', '<main><div class="intro"><h1>Cafe</h1></div><p>Visit us</p></main>' ),
		'nothing, and shows it by a variable' => array( '.js{--v:block}main{display:var(--v,none)}' ),
	) as $case_label => $startup_case
) {
	$assert( array( 'body class="js"', $startup_case[0] ) === $startup_pages( array( array( $startup_case[0], $startup_case[1] ?? $startup_main, $startup_body ) ) )[0], 'startup-class: stays when it hides ' . $case_label );
}
// #4661: keep the initial dark theme, but not a class that blanks the page. Use the same rule on both roots.
foreach ( array( 'documentElement' => 'html', 'body' => 'body' ) as $target => $tag ) {
	$root             = 'document.' . $target;
	$dark_script      = $root . ".classList.add('dark');";
	$dark_tag         = 'html' === $tag ? 'html class="dark" data-blocks-engine-capture-script-class="dark"' : 'body class="dark"';
	$dark_css         = 'html' === $tag ? '.dark body{background:#111;color:#eee}' : 'body.dark{background:#111;color:#eee}';
	$dark_body        = '<main><h1>Cafe</h1><p>Open every day.</p><button type="button" id="t">Theme</button></main>';
	$loading_body     = '<main><h1>Cafe</h1><p>Open every day.</p></main>';
	$loading_script   = $root . ".classList.add('loading');";
	$loading_css      = '.loading main{visibility:hidden}';
	foreach (
		array(
			'theme button'            => array( $dark_css, $dark_body, $dark_script . "document.getElementById('t').onclick=()=>" . $root . ".classList.toggle('dark');", $dark_tag ),
			'unrelated remove'        => array( $dark_css, $dark_body, $dark_script . "document.querySelector('main').classList.remove('dark');", $dark_tag ),
			'conditional remove'      => array( $dark_css, $dark_body, $dark_script . "if (light) {" . $root . ".classList.remove('dark');}", $dark_tag ),
			'loading clears on load'  => array( $loading_css, $loading_body, $loading_script . "window.addEventListener('load',()=>{" . $root . ".className=''});", '' ),
			'loading never clears'    => array( $loading_css, $loading_body, $loading_script, '' ),
			'loading fades'           => array( '.loading main{opacity:0;transition:opacity .3s}', $loading_body, $loading_script, '' ),
			'loading hides the root'  => array( $tag . '.loading{display:none;background:#111}', $loading_body, $loading_script, '' ),
			'loading collapses main'  => array( 'main{overflow:hidden}.loading main{height:0}', $loading_body, $loading_script, '' ),
			'hiding rule overridden'  => array( '.dark main{display:none;color:inherit}.dark main{display:block}' . $dark_css, $dark_body, $dark_script, $dark_tag ),
			'theme removed at startup' => array( $dark_css, $dark_body, $dark_script . $root . ".classList.remove('dark');", '' ),
			'theme cleared at startup' => array( $dark_css, $dark_body, $dark_script . $root . ".className='';", '' ),
			'theme added back'        => array( $dark_css, $dark_body, $dark_script . $root . ".classList.remove('dark');" . $dark_script, $dark_tag ),
		) as $label => $case
	) {
		$assert( array( $case[3], $case[0] ) === $startup_pages( array( array_slice( $case, 0, 3 ) ) )[0], 'startup class on ' . $tag . ': ' . $label );
	}
	$linked = $startup_pages( array( array( '', $loading_body, $loading_script ) ), $loading_css );
	$assert( array( array( '', '' ), $loading_css ) === $linked, 'startup class on ' . $tag . ': linked stylesheet hides main' );
}

// #4724: only artifact-local script bytes supply classes. The CSS still switches the phone menu layout.
$phone_css  = '.burger{display:none}@media(max-width:860px){.on nav{display:none;position:absolute}nav.open{display:grid}.on .burger{display:grid}}';
$phone_body = '<header><a href="#one">Brand</a><nav id="menu"><a href="#one">One</a><a href="#two">Two</a></nav><button class="burger" aria-controls="menu">Menu</button></header><main><section id="one"><h1>One</h1></section><section id="two"><h2>Two</h2></section></main>';
foreach (
	array(
		'inline control'          => array( 'documentElement', '', '', false, 'inline' ),
		'end of body'             => array( 'documentElement', '', '', false, '../site.js?v=1' ),
		'classic head'            => array( 'documentElement', '', 'head', false, '../site.js' ),
		'deferred head'           => array( 'body', ' defer', 'head', true, '../site.js' ),
		'module head'             => array( 'documentElement', ' type="module"', 'head', true, '../site.js', true ),
		'IIFE add'                => array( 'body', '', '', false, '../site.js', true ),
		'body assignment'         => array( 'body', '', '', true, '../site.js', true ),
		'missing file'            => array( 'body', '', '', false, 'missing.js' ),
		'root relative'           => array( 'documentElement', '', '', false, '/site.js' ),
		'same origin URL'         => array( 'documentElement', '', '', false, 'https://cafe.example/site.js', false, false, 'https://cafe.example/site.js' ),
		'foreign script URL'      => array( 'documentElement', '', '', false, 'https://cdn.example/site.js', false, false, 'https://cdn.example/site.js' ),
		'foreign protocol relative URL' => array( 'documentElement', '', '', false, '//cdn.example/site.js', false, false, 'https://cdn.example/site.js' ),
		'localized foreign file'  => array( 'documentElement', '', '', false, '../site.js', false, false, 'https://cdn.example/site.js' ),
		'non-JavaScript type'      => array( 'documentElement', ' type="application/json"', '', false, '../site.js' ),
		'loading removed again'   => array( 'body', '', '', false, '../site.js', false, true ),
	) as $label => $case
) {
	list( $target, $attributes, $placement, $assignment, $src ) = $case;
	$root = 'document.' . $target;
	$code = $root . ( $assignment ? ".className = 'on';" : ".classList.add('on');" );
	if ( ! empty( $case[5] ) ) {
		$code = '(() => {' . $code . '})();';
	}
	$code  .= "const b=document.querySelector('.burger'),n=document.querySelector('nav');b.onclick=()=>{const o=n.classList.toggle('open');b.setAttribute('aria-expanded',o)};";
	$code  .= empty( $case[6] ) ? '' : $root . ".classList.add('loading');" . $root . ".classList.remove('loading');";
	$script = 'inline' === $src ? '<script>' . $code . '</script>' : '<script src="' . $src . '"' . $attributes . '></script>';
	$head   = '<head><link rel="stylesheet" href="../style.css">' . ( 'head' === $placement ? $script : '' ) . '</head>';
	$result = Static_Site_Importer_Client_Script_Policy::apply(
		array(
			'provenance' => array( 'source_url' => 'https://cafe.example/pages/index.html' ),
			'files'      => array(
				array( 'path' => 'website/pages/index.html', 'content' => '<html>' . $head . '<body>' . $phone_body . ( '' === $placement ? $script : '' ) . '</body></html>' ),
				array( 'path' => 'website/site.js', 'content' => $code, 'source_url' => $case[7] ?? '' ),
				array( 'path' => 'website/style.css', 'content' => $phone_css ),
			),
		),
		array()
	);
	$files = $result['artifact']['files'];
	$keep  = ! in_array( $label, array( 'missing file', 'foreign script URL', 'foreign protocol relative URL', 'localized foreign file', 'non-JavaScript type' ), true );
	$html  = $keep && 'documentElement' === $target ? '<html class="on" data-blocks-engine-capture-script-class="on">' : '<html>';
	$body  = $keep && 'body' === $target ? '<body class="on">' : '<body>';
	$assert( $html . '<head><link rel="stylesheet" href="../style.css"></head>' . $body . $phone_body . '</body></html>' === $files[0]['content'], 'phone menu startup: ' . $label );
	$assert( array( 'website/pages/index.html', 'website/style.css' ) === array_column( $files, 'path' ) && $phone_css === $files[1]['content'], 'phone menu assets stay inert: ' . $label );
}

$startup_hide = '.js .answer{display:none}';
$startup_root = "document.documentElement.classList.add('js');";
$assert( array( 'html class="js" data-blocks-engine-capture-script-class="js"', $startup_hide ) === $startup_pages( array( array( $startup_hide, $startup_main, $startup_root ) ) )[0], 'startup-class: rules for a class on the html tag stay' );
$assert( array( '', $startup_hide ) === $startup_pages( array( array( $startup_hide, $startup_main, $startup_body . "onload=()=>document.body.classList.toggle('js',false)" ) ) )[0], 'startup-class: a class a script takes away is not kept' );
$startup_page = array( '', $startup_main, $startup_body );
$assert( '.js nav{display:none}' === $startup_pages( array( $startup_page ), '.js nav{display:none}' . $startup_hide )[1], 'startup-class: a rule goes from a linked stylesheet' );
$assert( $startup_hide === $startup_pages( array( $startup_page, array( '.answer{position:fixed}', $startup_main, $startup_body ) ), $startup_hide )[2], 'startup-class: a shared rule stays when another page needs it' );
$assert( $startup_hide === $startup_pages( array( $startup_page, array( '', '</body><body class="js">' . $startup_main, '' ) ), $startup_hide )[2], 'startup-class: a shared rule stays when another page has the class itself' );
$assert( $startup_hide === $startup_pages( array( $startup_page, array( '.answer{position:fixed}', $startup_main, $startup_root ) ), $startup_hide )[2], 'startup-class: a shared rule stays when another page has the class on its html tag' );
$assert( 'body class="js"' === $startup_pages( array( array( '', $startup_main, $startup_body . "function f(){w.document.write('<body>'+a+'</body>')}" ) ) )[0][0], 'startup-class: the page keeps the class when a script writes another page' );

$startup_quoted = Static_Site_Importer_Client_Script_Policy::apply(
	array(
		'files' => array(
			array(
				'path'    => 'website/index.html',
				'content' => '<html title="<body ><script>go()</script>"><body><p>Hi</p><script>' . $startup_body . '</script></body></html>',
			),
		),
	),
	array()
)['artifact']['files'][0]['content'];
$assert( array() === \Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner::scan( (string) $startup_quoted, 'script' ), 'startup-class: a page with a long title' );

if ( $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

$wall_source = array(
	'files' => array(
		array(
			'path'    => 'index.html',
			'content' => '<button onclick="alert(1)" title=" onclick is text">Go</button>'
				. '<script>first()</script><script src="local.js"></script><script>last()</script>'
				. '<script src="https://example.test/remote.js"></script><script type="module">module()</script>'
				. '<script src="data:text/javascript,go()"></script><script>gtag("event")</script>'
				. '<script id="json" type="application/json">{"x":1}</script>'
				. '<script id="ld" type="application/ld+json">{"x":2}</script>'
				. '<script id="text" type="text/template"><b>Text</b></script>'
				. '<template id="template"><span>Template</span></template>'
				. '<script>/*' . str_repeat( 'x', 262144 ) . '*/</script>',
		),
		array( 'path' => 'local.js', 'content' => 'second()' ),
	),
);
$wall        = Static_Site_Importer_Client_Script_Policy::apply( $wall_source, array( 'client_script_policy' => 'walled' ) );
$wall_page   = $wall['artifact']['files'][0];
$assert( 'walled' === $wall['report']['policy'], 'walled policy is opt-in' );
$assert( 1 === count( $wall['artifact']['files'] ), 'walled scripts are not published as assets' );
$assert( "first()\nsecond()\nlast()\n" === $wall_page['script_hooks'], 'walled script hooks contain only source-ordered local classic code' );
$assert( array( 'json', 'ld', 'text', 'template' ) === array_column( $wall_page['walled_data']['blocks'], 'id' ), 'walled design data is kept separately' );
$assert( '<button title=" onclick is text">Go</button>' === $wall_page['content'], 'no scripts, data blocks or handlers in compiler markup' );
$reasons = array_column( $wall['report']['dropped'], 'reason' );
foreach ( array( 'attribute_handler', 'remote', 'module', 'data_url', 'telemetry', 'page_byte_limit' ) as $reason ) {
	$assert( in_array( $reason, $reasons, true ), 'walled refusal reason: ' . $reason );
}
foreach ( array( 'url', 'live_capture' ) as $source_type ) {
	$wall_refusal = Static_Site_Importer_Client_Script_Policy::apply( $wall_source, array( 'client_script_policy' => 'walled', 'source_metadata' => array( 'source_type' => $source_type ) ) );
	$assert( 'inert' === $wall_refusal['report']['policy'] && 'walled' === $wall_refusal['report']['requested_policy'] && ! isset( $wall_refusal['artifact']['files'][0]['script_hooks'] ), 'walled downgrade: ' . $source_type );
}
$rest_refusal = Static_Site_Importer_Client_Script_Policy::apply( $wall_source, Static_Site_Importer_Client_Script_Policy::force_inert( array( 'client_script_policy' => 'walled' ) ) );
$assert( 'inert' === $rest_refusal['report']['policy'] && 'walled' === $rest_refusal['report']['requested_policy'], 'REST downgrade is reported' );

printf( "Client script policy smoke passed (%d assertions).\n", $assertions );
