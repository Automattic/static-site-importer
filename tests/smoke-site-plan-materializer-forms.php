<?php
/**
 * Form declarations, overlays and persisted fallback receipts.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require __DIR__ . '/support/site-plan-materializer-harness.inc';
require __DIR__ . '/support/site-plan-materializer-fixtures.inc';
require __DIR__ . '/fixtures/core-html-api.php';

$plan = $compile_basic_plan()[2];

$overlay_css        = "/* Static Site Importer provider layout overlay: abcdef123456 */\n.ssi-form-123456789abc > form.jetpack-contact-form__form{display:flex;gap:1rem}\n";
$overlay            = array(
	'schema' => Static_Site_Importer_Form_Presentation_Overlay::OVERLAY_SCHEMA,
	'css'    => $overlay_css,
	'sha256' => hash( 'sha256', $overlay_css ),
	'bytes'  => strlen( $overlay_css ),
);
$collect_overlays   = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'provider_layout_overlays' );
$collected_overlays = $collect_overlays->invoke( null, array( array( 'forms' => array( array( 'runtime_mapped' => true, 'provider_layout_overlay_css' => array() ), array( 'runtime_mapped' => true, 'provider_layout_overlay_css' => $overlay ), array( 'runtime_mapped' => true, 'provider_layout_overlay_css' => array( 'malformed' => true ) ) ) ) ) );
$assert( array( $overlay, array( 'malformed' => true ) ) === $collected_overlays, 'provider layout collection omits empty absence sentinels without hiding non-empty overlays from strict validation' );
$declined_overlays = $collect_overlays->invoke( null, array( array( 'forms' => array( array( 'status' => 'skipped', 'reason' => 'form_receipt_loss_unaccepted', 'runtime_mapped' => false, 'provider_layout_overlay_css' => $overlay ) ) ) ) );
$assert( array() === $declined_overlays, 'a declined form contributes no provider layout overlay because no provider block was materialized' );
$overlay_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'                     => 'provider-overlay-plan',
		'provider_layout_overlays' => array( $overlay, $overlay ),
	)
);
$overlay_root    = $GLOBALS['ssi_plan_root'] . '/provider-overlay-plan';
$assert( 'completed' === $overlay_receipt['status'] && 'completed' === ( $overlay_receipt['completed']['provider_layout_overlays']['status'] ?? '' ), 'provider layout receipt is applied only after stylesheet writes complete' );
$overlay_form_target = 'assets/css/form-overlays-ssi-form-123456789abc.css';
$overlay_functions   = Static_Site_Importer_Theme_Bootstrap_Files::source( $overlay_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated local fixture.
$assert( 1 === substr_count( (string) file_get_contents( $overlay_root . '/' . $overlay_form_target ), '.ssi-form-123456789abc > form.jetpack-contact-form__form{display:flex;gap:1rem}' ) && ! str_contains( (string) file_get_contents( $overlay_root . '/style.css' ), 'ssi-form-123456789abc' ) && str_contains( (string) file_get_contents( $overlay_root . '/assets/css/editor-style.css' ), 'provider layout overlay: abcdef123456' ), 'the plan delivers the deduplicated form rule in its own overlay stylesheet and in the editor stylesheet' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated local fixtures.
$assert( str_contains( $overlay_functions, $overlay_form_target ) && ! str_contains( $overlay_functions, 'render_block_jetpack/contact-form' ) && ! str_contains( $overlay_functions, "wp_add_inline_style( 'static-site-importer-form-overlays" ), 'the plan references the external overlay without a block render filter or inline injection' );
$assert( in_array( $overlay_form_target, array_column( $overlay_receipt['completed']['files'] ?? array(), 'target_path' ), true ), 'the form stylesheet is recorded in the file receipt' );
// Forms are seeded after preparation, so the prepared bootstrap must be composed again to load
// their stylesheets. No media is uploaded here: an attachment rebind would hide a stale one.
$staged = Static_Site_Importer_Prepared_Plan_Application::materialize(
	Static_Site_Importer_Site_Plan_Preparation::prepare_for_materialization(
		$plan,
		array(
			'slug'                 => 'provider-overlay-staged',
			'font_materialization' => array(),
		)
	),
	array(
		'dependencies' => array(),
		'entities'     => array(
			'form' => array(
				'adapter'  => array(
					'provider'     => 'jetpack',
					'materializer' => static fn( array $manifest ): array => array(
						'status' => 'completed',
						'forms'  => array(
							$manifest['forms'][0] + array(
								'status'                      => 'mapped',
								'runtime_mapped'              => true,
								'provider_layout_overlay_css' => $overlay,
							),
						),
					),
				),
				'manifest' => array( 'forms' => array( array( 'source_path' => 'index.html' ) ) ),
			),
		),
	),
	null,
	array(),
	array()
);
$assert( ! is_wp_error( $staged ) && str_contains( Static_Site_Importer_Theme_Bootstrap_Files::source( $GLOBALS['ssi_plan_root'] . '/provider-overlay-staged' ), $overlay_form_target ), 'a theme prepared before its forms were seeded still loads their stylesheets' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the generated local fixture.
$overlay_manifest = Static_Site_Importer_Receipt_Projection::compose( $overlay_receipt, array(), array(), array(), array(), 'provider-overlay-plan', array(), array() )['manifest'];
$manifest_files   = array_column( $overlay_manifest['desired']['files'], null, 'path' );
$assert(
	'static-site-importer' === ( $manifest_files[ $overlay_form_target ]['producer'] ?? '' )
	&& 'generated' === ( $manifest_files[ $overlay_form_target ]['origin'] ?? '' )
	&& 'static-site-importer' === ( $manifest_files['style.css']['producer'] ?? '' )
	&& 'generated' === ( $manifest_files['style.css']['origin'] ?? '' )
	&& count( $manifest_files ) === count( array_column( $manifest_files, 'producer' ) )
	&& count( $manifest_files ) === count( array_column( $manifest_files, 'origin' ) ),
	'the theme manifest records producer and origin for every file, including the generated form stylesheet and scaffold'
);
$resumed_overlay_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'                     => 'provider-overlay-plan',
		'provider_layout_overlays' => array( $overlay ),
	)
);
$resumed_overlay_files   = $resumed_overlay_receipt['completed']['provider_layout_overlays']['files'] ?? array();
$assert( 'completed' === $resumed_overlay_receipt['status'] && 'already_satisfied' === ( $resumed_overlay_receipt['completed']['provider_layout_overlays']['status'] ?? '' ) && 4 === count( $resumed_overlay_files ) && array() === array_filter( $resumed_overlay_files, static fn( array $file ): bool => 'already_satisfied' !== ( $file['status'] ?? '' ) ), 'resumed provider overlay reconciles byte-identical stylesheet and delivery state with receipt evidence' );
$canonical_overlay_targets = array( 'style.css', 'assets/css/editor-style.css', 'functions.php', $overlay_form_target );
$canonical_overlay_entries = static fn( array $receipt ): array => array_values( array_filter( $receipt['generated_files'] ?? array(), static fn( array $file ): bool => in_array( $file['target_path'] ?? '', $canonical_overlay_targets, true ) ) );
$initial_overlay_entries   = $canonical_overlay_entries( $overlay_receipt );
$resumed_overlay_entries   = $canonical_overlay_entries( $resumed_overlay_receipt );
$assert( 4 === count( $initial_overlay_entries ) && $initial_overlay_entries === $resumed_overlay_entries && $initial_overlay_entries === array_values( array_filter( $overlay_receipt['completed']['files'] ?? array(), static fn( array $file ): bool => in_array( $file['target_path'] ?? '', $canonical_overlay_targets, true ) ) ) && $resumed_overlay_entries === array_values( array_filter( $resumed_overlay_receipt['completed']['files'] ?? array(), static fn( array $file ): bool => in_array( $file['target_path'] ?? '', $canonical_overlay_targets, true ) ) ), 'overlay resume preserves compatible canonical stylesheet and delivery entries in completed and legacy file receipts' );
$assert( array() === array_filter( $resumed_overlay_entries, static fn( array $file ): bool => ! isset( $file['reconciliation_identity'], $file['hash'], $file['payload_hash'] ) || isset( $file['status'] ) ) && array() === array_filter( $resumed_overlay_entries, static fn( array $file ): bool => ! in_array( $file['hash'], array( hash_file( 'sha256', $overlay_root . '/style.css' ), hash_file( 'sha256', $overlay_root . '/assets/css/editor-style.css' ), hash_file( 'sha256', $overlay_root . '/functions.php' ), hash_file( 'sha256', $overlay_root . '/' . $overlay_form_target ) ), true ) ), 'canonical stylesheet and delivery receipts preserve reconciliation compatibility with final overlay bytes' );
$overlay_hashes                = array(
	'style.css'                   => hash_file( 'sha256', $overlay_root . '/style.css' ),
	'assets/css/editor-style.css' => hash_file( 'sha256', $overlay_root . '/assets/css/editor-style.css' ),
	'functions.php'               => hash_file( 'sha256', $overlay_root . '/functions.php' ),
	$overlay_form_target          => hash_file( 'sha256', $overlay_root . '/' . $overlay_form_target ),
);
$conflicting_overlay           = $overlay;
$conflicting_overlay['css']    = str_replace( 'gap:1rem', 'gap:2rem', $overlay['css'] );
$conflicting_overlay['sha256'] = hash( 'sha256', $conflicting_overlay['css'] );
$conflicting_overlay['bytes']  = strlen( $conflicting_overlay['css'] );
$conflicting_overlay_receipt   = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'                     => 'provider-overlay-plan',
		'provider_layout_overlays' => array( $conflicting_overlay ),
	)
);
$assert( 'rejected' === $conflicting_overlay_receipt['status'] && 'provider_layout_overlay_rejected' === ( $conflicting_overlay_receipt['diagnostics'][0]['reason_code'] ?? '' ) && $overlay_hashes['style.css'] === hash_file( 'sha256', $overlay_root . '/style.css' ) && $overlay_hashes['assets/css/editor-style.css'] === hash_file( 'sha256', $overlay_root . '/assets/css/editor-style.css' ) && $overlay_hashes['functions.php'] === hash_file( 'sha256', $overlay_root . '/functions.php' ) && $overlay_hashes[ $overlay_form_target ] === hash_file( 'sha256', $overlay_root . '/' . $overlay_form_target ), 'conflicting provider overlay is rejected before stylesheet or delivery bootstrap changes' );
$forged_overlay        = $overlay;
$forged_overlay['css'] = "/* Static Site Importer provider layout overlay: abcdef123456 */\nbody{background:url(https://example.test/x)}\n";
$forged_root           = $GLOBALS['ssi_plan_root'] . '/forged-provider-overlay-plan';
$forged_receipt        = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$plan,
	array(
		'slug'                     => 'forged-provider-overlay-plan',
		'provider_layout_overlays' => array( $forged_overlay ),
	)
);
$assert( 'rejected' === $forged_receipt['status'] && 'provider_layout_overlay_rejected' === ( $forged_receipt['diagnostics'][0]['reason_code'] ?? '' ) && 'not_requested' === ( $forged_receipt['completed']['provider_layout_overlays']['status'] ?? '' ) && ! file_exists( $forged_root ), 'forged provider overlay is rejected before any write claim or file mutation' );

$scope_a                = 'ssi-form-123456789abc';
$scope_b                = 'ssi-form-contact--2';
$second_css             = str_replace( array( $scope_a, 'gap:1rem' ), array( $scope_b, 'gap:2rem' ), $overlay_css );
$second_overlay         = array(
	'schema' => $overlay['schema'],
	'css'    => $second_css,
	'sha256' => hash( 'sha256', $second_css ),
	'bytes'  => strlen( $second_css ),
);
$second_form_target     = 'assets/css/form-overlays-ssi-form-contact--2.css';
$explicit_styles_root   = $GLOBALS['ssi_plan_root'] . '/explicit-canonical-styles';
$explicit_styles        = new ReflectionMethod( Static_Site_Importer_Site_Plan_Persistence::class, 'provider_layout_stylesheet_writes' );
$explicit_styles_writes = $explicit_styles->invoke(
	null,
	array(
		'theme_dir' => $explicit_styles_root,
		'theme'     => array( 'slug' => 'explicit-canonical-styles' ),
		'resolved'  => array(
			'writes' => array(
				array(
					'target_path' => 'style.css',
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => 'body{color:black}',
					),
				),
				array(
					'target_path' => 'assets/css/editor-style.css',
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => '.editor-styles-wrapper{color:black}',
					),
				),
				array(
					'target_path' => 'functions.php',
					'payload'     => array(
						'encoding' => 'utf8',
						'data'     => '<?php',
					),
				),
			),
		),
	),
	array( $overlay, $second_overlay )
);
$assert( is_array( $explicit_styles_writes ) && str_contains( $explicit_styles_writes[ $explicit_styles_root . '/style.css' ] ?? '', 'body{color:black}' ) && str_contains( $explicit_styles_writes[ $explicit_styles_root . '/assets/css/editor-style.css' ] ?? '', '.editor-styles-wrapper{color:black}' ) && ! str_contains( $explicit_styles_writes[ $explicit_styles_root . '/style.css' ] ?? '', 'provider layout overlay: abcdef123456' ) && str_contains( $explicit_styles_writes[ $explicit_styles_root . '/' . $overlay_form_target ] ?? '', 'provider layout overlay: abcdef123456' ) && str_contains( $explicit_styles_writes[ $explicit_styles_root . '/assets/css/editor-style.css' ] ?? '', 'provider layout overlay: abcdef123456' ) && str_contains( $explicit_styles_writes[ $explicit_styles_root . '/functions.php' ] ?? '', 'static-site-importer-theme' ), 'explicit canonical frontend and editor stylesheet payloads derive independent overlay-composed writes with frontend delivery' );

$assert( trim( $overlay_css ) === trim( $explicit_styles_writes[ $explicit_styles_root . '/' . $overlay_form_target ] ?? '' ) && trim( $second_css ) === trim( $explicit_styles_writes[ $explicit_styles_root . '/' . $second_form_target ] ?? '' ), 'each frontend stylesheet contains only its own form scope rules' );

// Exercise the generated enqueue callbacks with WordPress's head/footer
// ordering. Jetpack queues its styles during block rendering, which happens
// before the head for a block theme and after it for a classic theme.
$run_style_hook = static function ( string $hook, int $before ): void {
	$callbacks = $GLOBALS['ssi_plan_hooks'][ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $priority => $group ) {
		if ( $priority >= $before ) {
			break;
		}
		foreach ( $group as $callback ) {
			$callback();
		}
	}
};
/** Return the current simulated theme type. */
function wp_is_block_theme(): bool {
	return $GLOBALS['ssi_plan_block_theme'];
}
/** Supply the generated theme's version to the style API. */
function wp_get_theme(): object {
	return new class() {
		/**
		 * Read the requested theme header.
		 *
		 * @param string $field Header name.
		 */
		public function get( string $field ): string {
			return 'Version' === $field ? '1.0' : '';
		}
	};
}
/** Return the fixture's root stylesheet URI. */
function get_stylesheet_uri(): string {
	return get_theme_file_uri( 'style.css' );
}
/**
 * Resolve a generated theme file URI.
 *
 * @param string $path Theme-relative path.
 */
function get_theme_file_uri( string $path ): string {
	return '/generated-theme/' . $path;
}
/**
 * Record a stylesheet registration.
 *
 * @param string   $handle Style handle.
 * @param string   $src    Stylesheet URI.
 * @param string[] $deps   Dependency handles.
 * @param string   $version Stylesheet version.
 */
function wp_register_style( string $handle, string $src, array $deps, string $version ): void {
	$GLOBALS['ssi_plan_style_registry'][ $handle ] = array( $src, $deps, $version );
}
/**
 * Record an enqueue in the order WordPress receives it.
 *
 * @param string   $handle Style handle.
 * @param string   $src    Stylesheet URI.
 * @param string[] $deps   Dependency handles.
 * @param string   $version Stylesheet version.
 */
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {
	if ( '' !== $src ) {
		wp_register_style( $handle, $src, $deps, $version );
	}
	$GLOBALS['ssi_plan_style_queue'][] = $handle;
}
$delivery_file = $overlay_root . '/test-style-delivery.php';
file_put_contents( $delivery_file, $explicit_styles_writes[ $explicit_styles_root . '/functions.php' ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Execute the generated local fixture.
$saved_hooks   = $GLOBALS['ssi_plan_hooks'] ?? array();
$saved_filters = $GLOBALS['ssi_plan_filters'] ?? array();
$overlay_styles = array(
	$scope_a => array( 'static-site-importer-form-overlays-' . $scope_a, $overlay_form_target ),
	$scope_b => array( 'static-site-importer-form-overlays-' . $scope_b, $second_form_target ),
);
$render_form   = static function ( string $scope ) use ( $assert ): void {
	wp_enqueue_style( 'grunion.css' );
	$html = '<div class="jetpack-contact-form-container ' . $scope . '"><form class="jetpack-contact-form__form"><div class="wp-block-jetpack-contact-form ' . $scope . '"><input name="email"></div></form></div>';
	$assert( apply_filters( 'jetpack_contact_form_html', $html ) === $html, 'the overlay leaves rendered form markup unchanged' );
	wp_enqueue_style( 'jetpack-forms-layout' );
};
foreach ( array( true, false ) as $is_block_theme ) {
	foreach ( array( array(), array( 'ssi-form-unrelated--0' ), array( $scope_a ), array( $scope_b, $scope_a, $scope_b ) ) as $scopes ) {
		$GLOBALS['ssi_plan_hooks']          = array();
		$GLOBALS['ssi_plan_filters']        = array();
		$GLOBALS['ssi_plan_style_registry'] = array();
		$GLOBALS['ssi_plan_style_queue']    = array();
		$GLOBALS['ssi_plan_block_theme']    = $is_block_theme;
		require $delivery_file;
		$expected = array();
		foreach ( $scopes as $scope ) {
			if ( $is_block_theme ) {
				$render_form( $scope );
			}
			array_push( $expected, 'grunion.css', 'jetpack-forms-layout' );
		}
		$expected_overlays = array_intersect_key( $overlay_styles, array_flip( $scopes ) );
		$expected_queue    = array_merge( $expected, array_column( $expected_overlays, 0 ) );
		$run_style_hook( 'wp_enqueue_scripts', PHP_INT_MAX );
		$queue = array_values( array_diff( $GLOBALS['ssi_plan_style_queue'], array( 'static-site-importer-theme' ) ) );
		$assert( ( $is_block_theme ? $expected_queue : array() ) === $queue, 'block themes enqueue only rendered scopes in the head, and classic themes wait for the footer' );
		if ( ! $is_block_theme ) {
			foreach ( $scopes as $scope ) {
				$render_form( $scope );
			}
		}
		$run_style_hook( 'wp_footer', 20 );
		$queue = array_values( array_diff( $GLOBALS['ssi_plan_style_queue'], array( 'static-site-importer-theme' ) ) );
		$assert( $expected_queue === $queue, 'rendering scope A alone enqueues A and not B, two rendered scopes enqueue both once, and untargeted routes enqueue neither' );
		foreach ( $expected_overlays as list( $handle, $target ) ) {
			$assert( array( '/generated-theme/' . $target, array( 'static-site-importer-theme' ), '1.0' ) === ( $GLOBALS['ssi_plan_style_registry'][ $handle ] ?? null ), 'each enqueued overlay serves its scope-specific stylesheet with the theme dependency and version' );
		}
	}
}
// The product stylesheet follows the same rule: only where a product's block renders.
foreach ( array( true, false ) as $is_block_theme ) {
	foreach ( array( '<p>Cart</p>' => false, '<form class="cart ssi-product-123456789abc"></form>' => true ) as $html => $has_product ) {
		$GLOBALS['ssi_plan_hooks']       = array();
		$GLOBALS['ssi_plan_filters']     = array();
		$GLOBALS['ssi_plan_style_queue'] = array();
		$GLOBALS['ssi_plan_block_theme'] = $is_block_theme;
		file_put_contents( $delivery_file, '<?php' . Static_Site_Importer_Product_Overlay_Delivery::delivery( '', 'assets/css/product-overlays.css' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Execute the generated local fixture.
		require $delivery_file;
		$assert( apply_filters( 'render_block', $html ) === $html, 'the product stylesheet leaves block markup unchanged' );
		$run_style_hook( 'wp_enqueue_scripts', PHP_INT_MAX );
		$run_style_hook( 'wp_footer', 20 );
		$assert( ( $has_product ? array( 'static-site-importer-product-overlays' ) : array() ) === $GLOBALS['ssi_plan_style_queue'], 'only a page that renders a product loads the product stylesheet' );
	}
}
$GLOBALS['ssi_plan_hooks']   = $saved_hooks;
$GLOBALS['ssi_plan_filters'] = $saved_filters;
unlink( $delivery_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the generated local fixture.

$form_declaration_id                       = 'form-topology-runtime';
$topology_form                             = array(
	'selector'         => 'form.contact',
	'source_path'      => 'index.html',
	'form'             => array(
		'class'               => 'contact',
		'context_before'      => array(
			array(
				'type'  => 'heading',
				'level' => 2,
				'text'  => 'Contact Me',
			),
			array(
				'type' => 'paragraph',
				'text' => '* Indicates required field',
			),
		),
		'submit_presentation' => array(
			'text'    => 'Send',
			'classes' => array( 'wsite-button' ),
		),
	),
	'controls'         => array(
		array(
			'tag'   => 'input',
			'type'  => 'text',
			'name'  => 'name',
			'label' => 'Name',
		),
		array(
			'tag'    => 'textarea',
			'type'   => 'textarea',
			'name'   => 'message',
			'label'  => 'Message',
			'height' => '200px',
		),
		array(
			'tag'   => 'button',
			'type'  => 'submit',
			'label' => 'Send',
		),
	),
	'control_topology' => array(
		'schema'    => 'generic/form-control-topology/v1',
		'max_depth' => 8,
		'max_nodes' => 128,
		'truncated' => false,
		'nodes'     => array(
			array(
				'id'        => 'wrapper-0',
				'kind'      => 'wrapper',
				'parent'    => null,
				'order'     => 0,
				'depth'     => 0,
				'tag'       => 'section',
				'class'     => 'row-2',
				'source_id' => 'contact-row',
			),
			array(
				'id'      => 'control-0',
				'kind'    => 'control',
				'parent'  => 'wrapper-0',
				'order'   => 0,
				'depth'   => 1,
				'control' => 0,
			),
			array(
				'id'      => 'control-1',
				'kind'    => 'control',
				'parent'  => null,
				'order'   => 1,
				'depth'   => 0,
				'control' => 1,
			),
			array(
				'id'      => 'control-2',
				'kind'    => 'control',
				'parent'  => null,
				'order'   => 2,
				'depth'   => 0,
				'control' => 2,
			),
		),
	),
	'bindings'         => array(
		array(
			'schema'                       => 'generic/block-binding/v1',
			'source_path'                  => 'index.html',
			'search_block_markup'          => '<!-- wp:html --><form class="contact"><h2>Contact Me</h2><label class="required-note">* Indicates required field</label><input name="name"><textarea name="message" style="height:200px"></textarea><button type="submit" class="wsite-button">Send</button></form><!-- /wp:html -->',
			'occurrence'                   => 1,
			'role'                         => 'form',
		),
	),
);
$runtime_form_plan                         = $plan;
$runtime_form_plan['runtime_declarations'] = array(
	array(
		'kind'                    => 'dependency',
		'capability'              => 'form',
		'source_path'             => 'index.html',
		'required_for'            => array( 'entity_collection:forms' ),
		'reconciliation_identity' => 'form-topology-dependency',
	),
	array(
		'kind'                    => 'entity_collection',
		'type'                    => 'forms',
		'source_path'             => 'index.html',
		'reconciliation_identity' => $form_declaration_id,
		'payload'                 => array(
			'schema'   => 'generic/forms/v1',
			'entities' => array( $topology_form ),
		),
	),
);
$prepare_lifecycle      = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'plan_runtime_lifecycle' );
$runtime_form_lifecycle = $prepare_lifecycle->invoke( null, $runtime_form_plan, array() );
$assert( ! is_wp_error( $runtime_form_lifecycle ), 'canonical form binding presentation passes runtime declaration validation' . ( is_wp_error( $runtime_form_lifecycle ) ? ': ' . $runtime_form_lifecycle->get_error_code() . ' ' . wp_json_encode( $runtime_form_lifecycle->get_error_data() ) : '' ) );
$runtime_form_manifest = is_wp_error( $runtime_form_lifecycle ) ? array() : ( $runtime_form_lifecycle['entities'][ $form_declaration_id ]['manifest']['forms'][0] ?? array() );
$assert( 'section' === ( $runtime_form_manifest['control_topology']['nodes'][0]['tag'] ?? '' ), 'runtime declarations retain validated form topology' );
$assert( 'Contact Me' === ( $runtime_form_manifest['form']['context_before'][0]['text'] ?? '' ) && '* Indicates required field' === ( $runtime_form_manifest['form']['context_before'][1]['text'] ?? '' ), 'canonical form bindings preserve ordered heading and required-note context before provider validation' );
$assert( '200px' === ( $runtime_form_manifest['controls'][1]['height'] ?? '' ) && 'Send' === ( $runtime_form_manifest['form']['submit_presentation']['text'] ?? '' ) && in_array( 'wsite-button', $runtime_form_manifest['form']['submit_presentation']['classes'] ?? array(), true ), 'canonical form bindings preserve textarea sizing and visible submit presentation before provider validation' );
$large_binding_form                                        = $topology_form;
$large_binding_form['bindings'][0]['search_block_markup'] .= str_repeat( ' ', 300000 );
$large_binding_validation                                  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $large_binding_form ) ) );
$assert( empty( $large_binding_validation['errors'] ) && 262144 < strlen( $large_binding_validation['forms'][0]['bindings'][0]['search_block_markup'] ?? '' ), 'runtime form bindings use the producer declaration payload bound instead of an incompatible 256 KiB consumer cap' );
$prepared_form_lifecycle = $prepare_lifecycle->invoke( null, $runtime_form_plan, array( 'runtime_lifecycle_phase' => 'prepare' ) );
$prepared_form_manifest  = is_wp_error( $prepared_form_lifecycle ) ? array() : ( $prepared_form_lifecycle['entities'][ $form_declaration_id ]['manifest']['forms'][0] ?? array() );
$assert( 'form.contact' === ( $prepared_form_manifest['selector'] ?? '' ) && ! empty( $prepared_form_manifest['bindings'] ) && 'textarea' === ( $prepared_form_manifest['controls'][1]['tag'] ?? '' ), 'dependency preparation retains declared form bindings for the durable resume lifecycle' );
$presentation_conflicts = array(
	str_replace( 'Contact Me', 'Write Me', $topology_form['bindings'][0]['search_block_markup'] ),
	str_replace( '</form>', '<p class="help-note">After</p></form>', $topology_form['bindings'][0]['search_block_markup'] ),
	str_replace( '<textarea', '<p class="help-note">Between</p><textarea', $topology_form['bindings'][0]['search_block_markup'] ),
	str_replace( 'class="wsite-button"', 'class="alternate-button"', $topology_form['bindings'][0]['search_block_markup'] ),
	str_replace( 'height:200px', 'height:300px', $topology_form['bindings'][0]['search_block_markup'] ),
);
foreach ( $presentation_conflicts as $conflicting_markup ) {
	$conflicting_presentation_form               = $topology_form;
	$conflicting_presentation_form['bindings'][] = array_replace( $topology_form['bindings'][0], array( 'search_block_markup' => $conflicting_markup ) );
	$assert( 'Contact Me' === ( Static_Site_Importer_Entity_Materializer_Registry::prepare_form_entity( $conflicting_presentation_form )['form']['context_before'][0]['text'] ?? '' ), 'producer form presentation is not re-derived from binding HTML' );
}
$many_textarea_controls = array();
$many_textareas_full    = '<form>';
$many_textareas_partial = '<form>';
for ( $index = 0; $index < 17; ++$index ) {
	$many_textarea_controls[] = array( 'tag' => 'textarea', 'type' => 'textarea', 'name' => 'message-' . $index );
	$many_textareas_full     .= '<textarea name="message-' . $index . '" style="height:200px"></textarea>';
	$many_textareas_partial  .= '<textarea name="message-' . $index . '"' . ( 16 === $index ? '' : ' style="height:200px"' ) . '></textarea>';
}
$many_textarea_controls[] = array( 'tag' => 'button', 'type' => 'submit' );
$many_textareas_full     .= '<button type="submit">Send</button></form>';
$many_textareas_partial  .= '<button type="submit">Send</button></form>';
$many_textarea_form       = array(
	'controls' => $many_textarea_controls,
	'bindings' => array(
		array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'index.html', 'search_block_markup' => $many_textareas_full, 'occurrence' => 1, 'role' => 'form' ),
		array( 'schema' => 'generic/block-binding/v1', 'source_path' => 'index.html', 'search_block_markup' => $many_textareas_partial, 'occurrence' => 1, 'role' => 'form' ),
	),
);
$assert( ! isset( Static_Site_Importer_Entity_Materializer_Registry::prepare_form_entity( $many_textarea_form )['controls'][0]['height'] ), 'producer metadata without textarea heights does not invent control heights from binding HTML' );
$reordered_presentation_form             = $topology_form;
$reordered_presentation_form['controls'] = array_reverse( $reordered_presentation_form['controls'] );
$assert( 'Contact Me' === ( Static_Site_Importer_Entity_Materializer_Registry::prepare_form_entity( $reordered_presentation_form )['form']['context_before'][0]['text'] ?? '' ), 'producer form presentation is independent of declaration control order versus binding HTML' );
$invalid_presentation_form                          = $topology_form;
$invalid_presentation_form['bindings'][0]['schema'] = 'generic/block-binding/invalid';
$assert( 'Contact Me' === ( Static_Site_Importer_Entity_Materializer_Registry::prepare_form_entity( $invalid_presentation_form )['form']['context_before'][0]['text'] ?? '' ), 'producer form presentation does not depend on canonical binding HTML' );
$scalar_bindings_form             = $topology_form;
$scalar_bindings_form['bindings'] = 'invalid';
$assert( $scalar_bindings_form === Static_Site_Importer_Entity_Materializer_Registry::prepare_form_entity( $scalar_bindings_form ), 'malformed binding collections remain unchanged for structured provider validation' );
$malformed_entity_plan = $runtime_form_plan;
$malformed_entity_plan['runtime_declarations'][1]['payload']['entities'] = array( 'invalid' );
// A form row the provider cannot admit never reaches it: the declaration is
// skipped with one finding naming the rejected row, and the import continues.
$form_row_rejected = static function ( $lifecycle ) use ( $form_declaration_id ): array {
	if ( is_wp_error( $lifecycle ) || isset( $lifecycle['entities'][ $form_declaration_id ] ) ) {
		return array();
	}
	return array_values( array_filter( $lifecycle['diagnostics'] ?? array(), static fn( $row ): bool => is_array( $row ) && 'runtime_declaration_rejected' === ( $row['code'] ?? '' ) && $form_declaration_id === ( $row['declaration_id'] ?? '' ) ) )[0] ?? array();
};
$malformed_entity_lifecycle = $prepare_lifecycle->invoke( null, $malformed_entity_plan, array() );
$malformed_entity_finding   = $form_row_rejected( $malformed_entity_lifecycle );
$assert( '$.forms[0]' === ( $malformed_entity_finding['path'] ?? '' ), 'malformed form entities are rejected before provider traversal' );
$assert( 'forms' === ( $malformed_entity_finding['entity_collection'] ?? '' ) && 1 === count( $malformed_entity_finding['errors'] ?? array() ) && 1 === ( $malformed_entity_finding['rejected_count'] ?? 0 ), 'a rejected form row states which collection it belongs to and how many findings it carries' );

$unknown_topology_form                                  = $topology_form;
$unknown_topology_form['control_topology']['untrusted'] = 'reject-me';
$unknown_topology_plan                                  = $runtime_form_plan;
$unknown_topology_plan['runtime_declarations'][1]['payload']['entities'] = array( $unknown_topology_form );
$unknown_topology_lifecycle = $prepare_lifecycle->invoke( null, $unknown_topology_plan, array() );
$assert( '$.forms[0].control_topology' === ( $form_row_rejected( $unknown_topology_lifecycle )['path'] ?? '' ), 'unknown runtime topology keys are rejected before provider traversal' );

$self_referential_form = $topology_form;
$self_referential_form['control_topology']['nodes'][0]['parent'] = 'wrapper-0';
$self_referential_plan = $runtime_form_plan;
$self_referential_plan['runtime_declarations'][1]['payload']['entities'] = array( $self_referential_form );
$self_referential_lifecycle = $prepare_lifecycle->invoke( null, $self_referential_plan, array() );
$assert( '$.forms[0].control_topology' === ( $form_row_rejected( $self_referential_lifecycle )['path'] ?? '' ), 'self-referential runtime topology is rejected before provider traversal' );

$duplicate_topology_form                                       = $topology_form;
$duplicate_topology_form['control_topology']['nodes'][1]['id'] = 'wrapper-0';
$duplicate_topology_form['control_topology']['nodes'][1]['kind'] = 'wrapper';
unset( $duplicate_topology_form['control_topology']['nodes'][1]['control'] );
$duplicate_topology_plan = $runtime_form_plan;
$duplicate_topology_plan['runtime_declarations'][1]['payload']['entities'] = array( $duplicate_topology_form );
$duplicate_topology_lifecycle = $prepare_lifecycle->invoke( null, $duplicate_topology_plan, array() );
$assert( '$.forms[0].control_topology' === ( $form_row_rejected( $duplicate_topology_lifecycle )['path'] ?? '' ), 'duplicate runtime topology identifiers are rejected before provider traversal' );

$binding_artifact = array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => '<main><h1>Binding</h1><p>Replace me</p><a href="/">Home</a></main>' ),
);
$binding_plan     = ( new ArtifactCompiler() )->compile( $binding_artifact )->toArray()['source_reports']['wordpress_site_plan'];
$register_plan_blocks( $binding_plan );
$binding_search      = '<!-- wp:paragraph --><p>Replace me</p><!-- /wp:paragraph -->';

// A form fallback resolves only from the persisted runtime-binding receipt. The
// quality report never trusts a provider result before the replacement page write.
$form_fallback          = array(
	'type'            => 'unsupported_html_fallback',
	'diagnostic_code' => 'html_form_fallback',
	'source_path'     => 'index.html',
	'selector'        => 'form.newsletter',
	'form'            => array( 'class' => 'newsletter' ),
	'controls'        => array(
		array(
			'tag'  => 'input',
			'type' => 'email',
			'name' => 'email',
		),
	),
);
$form_fallback_identity = Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $form_fallback );
$form_fallback_hash     = Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $form_fallback );
WP_Block_Type_Registry::get_instance()->register( 'jetpack/contact-form', array() );
$form_binding         = array(
	'schema'                           => 'static-site-importer/runtime-entity-binding/v1',
	'source_path'                      => 'index.html',
	'search_block_markup'              => $binding_search,
	'replacement_block_markup'         => '<!-- wp:jetpack/contact-form -->newsletter<!-- /wp:jetpack/contact-form -->',
	'occurrence'                       => 1,
	'role'                             => 'form',
	'declaration_id'                   => 'forms',
	'reconciliation_identity'          => hash( 'sha256', 'form-fallback-binding' ),
	'fallback_reconciliation_identity' => $form_fallback_identity,
	'fallback_hash'                    => $form_fallback_hash,
	'materialized_block_hash'          => hash( 'sha256', '<!-- wp:jetpack/contact-form -->newsletter<!-- /wp:jetpack/contact-form -->' ),
	'provider'                         => 'jetpack',
);
$form_binding_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'form-fallback-binding-plan',
		'runtime_entity_bindings' => array( $form_binding ),
	)
);
$form_binding_report  = reset( $form_binding_receipt['completed']['runtime_declarations']['entity_bindings'] );
$form_quality_report  = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$form_quality_report->merge_quality( array( 'fallback_count' => 1 ) );
$form_quality_report['diagnostics']             = array( $form_fallback );
$form_quality_report['materialization_receipt'] = $form_binding_receipt;
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $form_quality_report );
$assert( 'completed' === ( $form_binding_report['status'] ?? '' ) && ( $form_binding_report['materialized_content_hash'] ?? '' ) === hash( 'sha256', $form_binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ?? '' ), 'form quality receipt is emitted after the persisted page replacement' );
$assert( str_contains( (string) ( $form_binding_receipt['completed']['materialized_pages']['index.html']['block_markup'] ?? '' ), 'href="/home/"' ), 'form quality receipt retains final route-rewritten page content' );
$assert( 0 === ( $form_quality_report['quality']['fallback_count'] ?? -1 ) && 1 === ( $form_quality_report['quality']['source_fallback_count'] ?? 0 ) && 'resolved_by_provider' === ( $form_quality_report['quality_resolutions']['resolutions'][0]['state'] ?? '' ), 'persisted form receipt resolves only its identity-and-hash-bound source fallback' );
$resolved_form_quality    = Static_Site_Importer_Quality_Gates::finalize_quality_report( $form_quality_report, array( 'fail_on_quality' => true ) );
$resolved_form_validation = Static_Site_Importer_Diagnostic_Projection::import_validation_result( $form_quality_report, $resolved_form_quality );
$assert( true === ( $resolved_form_quality['pass'] ?? false ) && false === ( $resolved_form_quality['fail_import'] ?? true ) && array() === ( $resolved_form_quality['failure_reasons'] ?? null ) && 'passed' === ( $resolved_form_validation['status'] ?? '' ), 'receipt-resolved form fallback clears derived quality gates and validation status' );
// #2216: use the real compiler/seeder result, then persist its replacement
// through the same runtime binding path the import quality gate consumes.
$nested_name = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/nested-name-row-fixture.php' ) ), true );
$assert( 'mapped' === ( $nested_name['status'] ?? '' ) && empty( $nested_name['row']['form_receipt_unaccepted_losses'] ), 'nested-floated-name-row-maps-without-topology-loss' );
preg_match_all( '/<!-- wp:([^\s]+)(?:\s|\/|-->)/', $nested_name['markup'], $nested_blocks );
foreach ( array_unique( $nested_blocks[1] ) as $nested_block ) {
	WP_Block_Type_Registry::get_instance()->register( str_contains( $nested_block, '/' ) ? $nested_block : 'core/' . $nested_block, array() );
}
$nested_name['fallback']['source_path'] = 'index.html';
$nested_binding = array_replace( $form_binding, array(
	'replacement_block_markup' => $nested_name['markup'],
	'fallback_reconciliation_identity' => Static_Site_Importer_Form_Fallback_Contract::reconciliation_identity( $nested_name['fallback'] ),
	'fallback_hash' => Static_Site_Importer_Form_Fallback_Contract::reconciliation_hash( $nested_name['fallback'] ),
	'materialized_block_hash' => hash( 'sha256', $nested_name['markup'] ),
) );
$nested_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize( $binding_plan, array( 'slug' => 'nested-name-row', 'runtime_entity_bindings' => ! empty( $nested_name['row']['runtime_mapped'] ) ? array( $nested_binding ) : array() ) );
$nested_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$nested_report->merge_quality( array( 'fallback_count' => 1 ) );
$nested_report['diagnostics'] = array( $nested_name['fallback'] );
$nested_report['materialization_receipt'] = $nested_receipt;
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $nested_report );
$nested_quality = Static_Site_Importer_Quality_Gates::finalize_quality_report( $nested_report, array( 'fail_on_quality' => true ) );
$assert( true === ( $nested_quality['pass'] ?? false ) && false === ( $nested_quality['fail_import'] ?? true ) && empty( $nested_quality['failure_reasons'] ), 'nested-floated-name-row-import-passes-quality-gate', wp_json_encode( $nested_quality ) );
$other_failure_report = Static_Site_Importer_Import_Report::from_array( $form_quality_report->to_array() );
$other_failure_report->merge_quality( array( 'core_html_block_count' => 1 ) );
$other_failure_quality    = Static_Site_Importer_Quality_Gates::finalize_quality_report( $other_failure_report, array( 'fail_on_quality' => true ) );
$other_failure_validation = Static_Site_Importer_Diagnostic_Projection::import_validation_result( $other_failure_report, $other_failure_quality );
$assert( 0 === ( $other_failure_quality['fallback_count'] ?? -1 ) && false === ( $other_failure_quality['pass'] ?? true ) && false === ( $other_failure_quality['fail_import'] ?? true ) && array( 'core_html_block' ) === ( $other_failure_quality['failure_reasons'] ?? null ) && 'reported' === ( $other_failure_validation['status'] ?? '' ), 'receipt reconciliation preserves unrelated quality failures and validation status' );
$tampered_fragment_receipt = $form_binding_receipt;
$tampered_fragment_receipt['completed']['runtime_declarations']['entity_bindings'][ hash( 'sha256', 'form-fallback-binding' ) ]['persisted_fragment_hash'] = hash( 'sha256', 'tampered fragment' );
$tampered_fragment_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$tampered_fragment_report->merge_quality( array( 'fallback_count' => 1 ) );
$tampered_fragment_report['diagnostics']             = array( $form_fallback );
$tampered_fragment_report['materialization_receipt'] = $tampered_fragment_receipt;
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $tampered_fragment_report );
$assert( 1 === ( $tampered_fragment_report['quality']['fallback_count'] ?? 0 ) && 'unresolved' === ( $tampered_fragment_report['quality_resolutions']['resolutions'][0]['state'] ?? '' ), 'tampered persisted fragment digest cannot resolve a fallback' );
$tampered_content_receipt = $form_binding_receipt;
$tampered_content_receipt['completed']['runtime_declarations']['entity_bindings'][ hash( 'sha256', 'form-fallback-binding' ) ]['materialized_content_hash'] = hash( 'sha256', 'tampered page' );
$tampered_content_report = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$tampered_content_report->merge_quality( array( 'fallback_count' => 1 ) );
$tampered_content_report['diagnostics']             = array( $form_fallback );
$tampered_content_report['materialization_receipt'] = $tampered_content_receipt;
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $tampered_content_report );
$assert( 1 === ( $tampered_content_report['quality']['fallback_count'] ?? 0 ) && 'unresolved' === ( $tampered_content_report['quality_resolutions']['resolutions'][0]['state'] ?? '' ), 'tampered persisted page digest cannot resolve a fallback' );
$deferred_form_plan                           = $binding_plan;
$deferred_form_receipt                        = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$deferred_form_plan,
	array(
		'slug'                       => 'deferred-form-quality-plan',
		'runtime_entity_bindings'    => array( $form_binding ),
		'defer_materialization_commit' => true,
	)
);
$deferred_form_receipt['plan']['quality']     = array(
	'pass'            => false,
	'metrics'         => array( 'fallback_count' => 1 ),
	'failure_reasons' => array( 'unsupported_html_fallback' ),
);
$deferred_form_receipt['plan']['diagnostics'] = array( $form_fallback );
$deferred_form_receipt['completed']['runtime_declarations']['entity_bindings'][ hash( 'sha256', 'form-fallback-binding' ) ]['persisted_fragment_hash'] = hash( 'sha256', 'tampered deferred fragment' );
$provider_materializations = 0;
$provider_rollbacks        = 0;
$deferred_form_lifecycle   = array(
	'entities' => array(
		'forms' => array(
			'adapter' => array(
				'capability'        => 'form',
				'provider'          => 'lifecycle-test',
				'materializer'      => static function ( array $manifest ) use ( &$provider_materializations ): array {
					++$provider_materializations;
					return array( 'status' => 'completed', 'counts' => array( 'created' => count( $manifest['forms'] ?? array() ) ), 'forms' => array_map( static fn( array $form ): array => array_merge( $form, array( 'status' => 'mapped' ) ), $manifest['forms'] ?? array() ) );
				},
				'rollback_callback' => static function ( array $report ) use ( &$provider_rollbacks ): array {
					++$provider_rollbacks;
					return array( 'status' => 'rolled_back' );
				},
			),
			'manifest' => array( 'forms' => array( array( 'source_path' => 'index.html', 'selector' => 'form.newsletter' ) ) ),
		),
	),
);
$materialize_entities      = new ReflectionMethod( Static_Site_Importer_Entity_Materializer_Registry::class, 'materialize_lifecycle_entities' );
$deferred_entities         = $materialize_entities->invoke( null, $deferred_form_lifecycle, array() );
$final_quality_gate        = new ReflectionMethod( Static_Site_Importer_Theme_Generator::class, 'public_result_from_wordpress_site_plan_receipt' );
$final_quality_error       = $final_quality_gate->invoke(
	null,
	$deferred_form_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$deferred_form_lifecycle,
	array(),
	$deferred_entities['reports']
);
$final_quality_receipt     = $deferred_form_receipt;
$entity_compensation       = $final_quality_receipt['entity_compensation'] ?? array();
$assert( ! is_wp_error( $final_quality_error ) && 1 === $provider_materializations && 0 === $provider_rollbacks && 'completed' === ( $final_quality_receipt['status'] ?? '' ), 'unresolved provider quality remains reported without rolling back materialized entities or the site-plan transaction' );
$final_quality_receipt['plan']['quality']     = $deferred_form_receipt['plan']['quality'];
$final_quality_receipt['plan']['diagnostics'] = $deferred_form_receipt['plan']['diagnostics'];
$retried_quality_error                        = $final_quality_gate->invoke(
	null,
	$final_quality_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$deferred_form_lifecycle,
	array(),
	$deferred_entities['reports']
);
$retried_quality_receipt                      = $final_quality_receipt;
$assert( ! is_wp_error( $retried_quality_error ) && 0 === $provider_rollbacks && $entity_compensation === ( $retried_quality_receipt['entity_compensation'] ?? array() ), 'repeated quality reporting does not invoke destructive rollback callbacks' );
$cross_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$deferred_form_plan,
	array(
		'slug'                        => 'deferred-form-quality-cross-receipt',
		'runtime_entity_bindings'     => array( $form_binding ),
		'defer_materialization_commit' => true,
	)
);
$cross_receipt['completed']['runtime_declarations']['entity_bindings'][ hash( 'sha256', 'form-fallback-binding' ) ]['persisted_fragment_hash'] = hash( 'sha256', 'tampered cross receipt fragment' );
$cross_receipt['plan']['quality']     = $deferred_form_receipt['plan']['quality'];
$cross_receipt['plan']['diagnostics'] = $deferred_form_receipt['plan']['diagnostics'];
$cross_receipt['entity_compensation'] = $entity_compensation;
$cross_receipt['failure_context']     = $final_quality_receipt['failure_context'] ?? array();
$cross_quality_error                  = $final_quality_gate->invoke(
	null,
	$cross_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$deferred_form_lifecycle,
	array(),
	$deferred_entities['reports']
);
$cross_quality_receipt                = $cross_receipt;
$assert( ! is_wp_error( $cross_quality_error ) && 0 === $provider_rollbacks && empty( $cross_quality_receipt['entity_compensation'] ), 'quality reporting does not create cross-receipt compensation work' );
$nonce_only_cross_receipt                        = $final_quality_receipt;
$nonce_only_cross_receipt['receipt_instance_id'] = str_repeat( 'a', 64 );
$nonce_only_quality_error                        = $final_quality_gate->invoke(
	null,
	$nonce_only_cross_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$deferred_form_lifecycle,
	array(),
	$deferred_entities['reports']
);
$nonce_only_quality_receipt                      = $nonce_only_cross_receipt;
$assert( ! is_wp_error( $nonce_only_quality_error ) && 0 === $provider_rollbacks, 'quality reporting does not mutate receipt identities to bind compensation' );
$nonce_only_quality_receipt['plan']['quality']               = $deferred_form_receipt['plan']['quality'];
$nonce_only_quality_receipt['plan']['diagnostics']           = $deferred_form_receipt['plan']['diagnostics'];
$required_changed_lifecycle                                  = $deferred_form_lifecycle;
$required_changed_lifecycle['entities']['forms']['required'] = true;
$required_changed_quality_error                              = $final_quality_gate->invoke(
	null,
	$nonce_only_quality_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$required_changed_lifecycle,
	array(),
	$deferred_entities['reports']
);
$assert( ! is_wp_error( $required_changed_quality_error ) && 0 === $provider_rollbacks, 'a changed lifecycle declaration does not turn quality reporting into compensation' );
$ordered_rollback_plan                                     = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'ordered-rollback/index.html',
		'files'      => array(
			'ordered-rollback/index.html' => '<main><h1>Rollback home</h1></main>',
			'ordered-rollback/child.html' => '<main><h1>Rollback child</h1></main>',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$ordered_rollback_options                                  = array(
	'stylesheet'    => 'before-child-theme',
	'template'      => 'before-parent-theme',
	'show_on_front' => 'posts',
	'page_on_front' => 71,
	'blogname'      => 'Before rollback',
	'use_smilies'   => true,
);
$GLOBALS['ssi_plan_options']                               = $ordered_rollback_options;
$GLOBALS['ssi_plan_theme_templates']['before-child-theme'] = 'before-parent-theme';
$ordered_rollback_receipt                                  = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$ordered_rollback_plan,
	array(
		'slug'                       => 'ordered-production-rollback',
		'activate'                   => true,
		'defer_materialization_commit' => true,
	)
);
$ordered_rollback_receipt['plan']['quality']               = $deferred_form_receipt['plan']['quality'];
$ordered_rollback_receipt['plan']['diagnostics']           = $deferred_form_receipt['plan']['diagnostics'];
$ordered_post_ids = array_column( $ordered_rollback_receipt['transaction']->state['applied']['posts'] ?? array(), 'id' );
$assert( 'completed' === ( $ordered_rollback_receipt['status'] ?? '' ) && 2 <= count( $ordered_post_ids ), 'production rollback fixture creates a deferred active theme with parent and child posts' );
$GLOBALS['ssi_plan_posts'][ $ordered_post_ids[1] ]['post_parent'] = $ordered_post_ids[0];
$ordered_provider_calls              = array();
$ordered_lifecycle                   = array(
	'entities' => array(
		'not_materialized' => array(
			'adapter' => array(
				'provider'          => 'not-materialized',
				'rollback_callback' => static function () use ( &$ordered_provider_calls ): array {
					$ordered_provider_calls[] = 'not_materialized';
					return array( 'status' => 'rolled_back' );
				},
			),
		),
		'skipped'          => array(
			'adapter' => array(
				'provider'          => 'skipped',
				'rollback_callback' => static function () use ( &$ordered_provider_calls ): array {
					$ordered_provider_calls[] = 'skipped';
					return array( 'status' => 'rolled_back' );
				},
			),
		),
		'waived'           => array(
			'adapter' => array(
				'provider'          => 'waived',
				'rollback_callback' => static function () use ( &$ordered_provider_calls ): array {
					$ordered_provider_calls[] = 'waived';
					return array( 'status' => 'rolled_back' );
				},
			),
		),
		'mutated'          => array(
			'adapter' => array(
				'provider'          => 'mutated',
				'rollback_callback' => static function () use ( &$ordered_provider_calls ): array {
					$ordered_provider_calls[]               = 'mutated';
					$GLOBALS['ssi_plan_rollback_events'][] = 'provider:mutated';
					return array( 'status' => 'rolled_back' );
				},
			),
		),
	),
);
$ordered_reports                     = array(
	'not_materialized' => array( 'status' => 'not_materialized' ),
	'skipped'          => array( 'status' => 'completed', 'forms' => array( array( 'status' => 'skipped' ) ) ),
	'waived'           => array( 'status' => 'waived' ),
	'mutated'          => array( 'status' => 'mutated', 'counts' => array( 'created' => 1 ), 'mutations' => array( array( 'status' => 'mutated' ) ) ),
);
$GLOBALS['ssi_plan_rollback_events'] = array();
$ordered_quality_error               = $final_quality_gate->invoke(
	null,
	$ordered_rollback_receipt,
	array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ),
	$ordered_lifecycle,
	array(),
	$ordered_reports
);
$ordered_quality_receipt             = $ordered_rollback_receipt;
$ordered_events                      = $GLOBALS['ssi_plan_rollback_events'];
$file_events                         = array_values( array_filter( $ordered_events, static fn( string $event ): bool => str_starts_with( $event, 'file:' ) ) );
$first_file                          = empty( $file_events ) ? false : array_search( $file_events[0], $ordered_events, true );
$post_events                         = array_values( array_filter( $ordered_events, static fn( string $event ): bool => str_starts_with( $event, 'post:' ) ) );
$assert( ! is_wp_error( $ordered_quality_error ) && array() === $ordered_events && array() === $ordered_provider_calls && isset( $GLOBALS['ssi_plan_posts'][ $ordered_post_ids[0] ], $GLOBALS['ssi_plan_posts'][ $ordered_post_ids[1] ] ), 'failed quality reporting leaves the completed site and provider state intact' );
$events_before_ordered_retry                    = $ordered_events;
$ordered_quality_receipt['plan']['quality']     = $deferred_form_receipt['plan']['quality'];
$ordered_quality_receipt['plan']['diagnostics'] = $deferred_form_receipt['plan']['diagnostics'];
$ordered_retry_error                            = $final_quality_gate->invoke( null, $ordered_quality_receipt, array( 'fail_on_quality' => true, '_static_site_importer_deferred_form_quality_admission' => true ), $ordered_lifecycle, array(), $ordered_reports );
$assert( ! is_wp_error( $ordered_retry_error ) && $events_before_ordered_retry === $GLOBALS['ssi_plan_rollback_events'] && array() === $ordered_provider_calls, 'repeated quality reporting remains non-destructive' );
unset( $GLOBALS['ssi_plan_rollback_events'] );
$resumed_form_binding_receipt = Static_Site_Importer_Site_Plan_Persistence::materialize(
	$binding_plan,
	array(
		'slug'                    => 'form-fallback-binding-plan',
		'runtime_entity_bindings' => array( $form_binding ),
	)
);
$resumed_form_quality_report  = Static_Site_Importer_Report_Diagnostics::new_conversion_report( 'index.html' );
$resumed_form_quality_report->merge_quality( array( 'fallback_count' => 1 ) );
$resumed_form_quality_report['diagnostics']             = array( $form_fallback );
$resumed_form_quality_report['materialization_receipt'] = $resumed_form_binding_receipt;
Static_Site_Importer_Quality_Gates::reconcile_provider_materialized_fallbacks( $resumed_form_quality_report );
$assert( $form_quality_report['quality_resolutions'] === $resumed_form_quality_report['quality_resolutions'], 'form quality resolution receipts remain deterministic on retry' );

// Shared chrome can own a runtime entity: a footer whose newsletter form is the
// same on every page moves into one template part, and its binding names that
// part. The provider replacement lands in the part's resolved document and in
// the canonical write that becomes parts/footer.html, whose asset token stays
// intact; pages are untouched.
$part_form_search         = '<!-- wp:group {"className":"signup"} --><div class="wp-block-group signup"><!-- wp:paragraph --><p>Join</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$part_form_replacement    = '<!-- wp:paragraph --><p>Provider form</p><!-- /wp:paragraph -->';
$part_logo_canonical      = '<!-- wp:image {"url":"{{wordpress-site-plan:asset:asset-0123456789abcdef}}"} --><figure class="wp-block-image"><img src="{{wordpress-site-plan:asset:asset-0123456789abcdef}}" alt=""/></figure><!-- /wp:image -->';
$part_logo_resolved       = str_replace( '{{wordpress-site-plan:asset:asset-0123456789abcdef}}', 'https://example.test/wp-content/themes/captured/assets/logo.png', $part_logo_canonical );
$part_binding_plan        = array(
	'pages'          => array(
		array(
			'source_path'           => 'index.html',
			'resolved_block_markup' => '<!-- wp:paragraph --><p>Home</p><!-- /wp:paragraph -->' . $part_form_search,
		),
	),
	'template_parts' => array(
		array(
			'source_path'           => 'wordpress-site-plan/shared/footer#footer',
			'slug'                  => 'footer',
			'resolved_block_markup' => $part_logo_resolved . $part_form_search,
		),
	),
	'writes'         => array(
		array(
			'kind'        => 'theme_template_part',
			'target_path' => 'parts/footer.html',
			'payload'     => array(
				'encoding' => 'utf8',
				'data'     => $part_logo_canonical . $part_form_search,
			),
		),
	),
);
$part_binding             = array(
	'schema'                   => 'static-site-importer/runtime-entity-binding/v1',
	'source_path'              => 'wordpress-site-plan/shared/footer#footer',
	'search_block_markup'      => $part_form_search,
	'replacement_block_markup' => $part_form_replacement,
	'occurrence'               => 1,
	'role'                     => 'form',
	'reconciliation_identity'  => hash( 'sha256', 'part-form-binding' ),
);
$part_binding_reports     = array();
$part_binding_diagnostics = array();
$part_bound_plan          = $part_binding_plan;
Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $part_bound_plan, array( $part_binding ), $part_binding_reports, $part_binding_diagnostics );
$part_bound_write = $part_bound_plan['writes'][0];
$assert(
	$part_logo_resolved . $part_form_replacement === ( $part_bound_plan['template_parts'][0]['materialized_block_markup'] ?? null )
	&& $part_logo_canonical . $part_form_replacement === $part_bound_write['payload']['data']
	&& hash( 'sha256', $part_bound_write['payload']['data'] ) === ( $part_bound_write['payload_hash'] ?? null )
	&& ! isset( $part_bound_plan['pages'][0]['materialized_block_markup'] ),
	'a binding owned by a shared template part replaces the part document and its canonical write, keeping the part asset token and leaving pages untouched'
);
$part_report = $part_binding_reports[ $part_binding['reconciliation_identity'] ] ?? array();
$assert( 'wordpress-site-plan/shared/footer#footer' === ( $part_report['source_path'] ?? null ) && hash( 'sha256', $part_logo_resolved . $part_form_replacement ) === ( $part_report['materialized_content_hash'] ?? null ), 'the part binding report hashes the materialized part document' );
$part_lifecycle = array( 'entities' => array( 'forms' => array( 'adapter' => array(), 'manifest' => array( 'forms' => array( array( 'bindings' => array( array( 'source_path' => 'wordpress-site-plan/shared/footer#footer', 'search_block_markup' => $part_form_search, 'occurrence' => 1 ) ) ) ) ) ) ) );
$assert( true === Static_Site_Importer_Runtime_Entity_Binding_Validation::preflight_runtime_entity_binding_anchors( $part_binding_plan, $part_lifecycle, array() ), 'preflight accepts a binding anchored in a shared template part' );
$part_rejected = false;
try {
	$part_unknown_plan = $part_binding_plan;
	Static_Site_Importer_Site_Plan_Preparation::apply_runtime_entity_bindings( $part_unknown_plan, array( array( 'source_path' => 'wordpress-site-plan/shared/sidebar#sidebar' ) + $part_binding ), $part_binding_reports, $part_binding_diagnostics );
} catch ( InvalidArgumentException $error ) {
	$part_rejected = 'runtime_entity_binding_invalid' === $error->getMessage();
}
$assert( $part_rejected, 'a binding naming a document the plan does not render is rejected' );
$part_theme_dir = sys_get_temp_dir() . '/ssi-part-binding-' . bin2hex( random_bytes( 4 ) );
mkdir( $part_theme_dir . '/parts', 0777, true );
foreach ( array( 'completed' => $part_bound_write['payload']['data'], 'unresolved' => $part_logo_canonical . $part_form_search ) as $part_expected_status => $part_file ) {
	file_put_contents( $part_theme_dir . '/parts/footer.html', $part_file );
	$part_state = array(
		'theme_dir' => $part_theme_dir,
		'resolved'  => $part_bound_plan,
		'applied'   => array( 'runtime_declarations' => array( 'entity_bindings' => $part_binding_reports ) ),
	);
	Static_Site_Importer_Template_Writer::complete_template_part_entity_bindings( $part_state );
	$part_completed = $part_state['applied']['runtime_declarations']['entity_bindings'][ $part_binding['reconciliation_identity'] ];
	$assert( $part_expected_status === $part_completed['status'] && ( 'unresolved' === $part_expected_status || 'parts/footer.html' === ( $part_completed['template_part'] ?? null ) ), 'a part binding completes only when the written part file carries the provider fragment (' . $part_expected_status . ')' );
}

require __DIR__ . '/fixtures/assert-form-template-surfaces.php';

echo "Site plan materializer forms smoke passed.\n";
