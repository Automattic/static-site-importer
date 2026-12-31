<?php
/**
 * Project registered adapter runtimes into standalone generated packages.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Companion runtime projection.
 *
 * @phpstan-type RuntimeFile array{source?:string,classes?:array<string,string>,include_paths?:array<string,string>,content?:(callable():string),enqueue?:(callable(string):list<string>),inline_capture?:bool,constants?:list<string>,register?:string,config?:string,late?:int}
 */
final class Static_Site_Importer_Companion_Runtimes {
	/**
	 * Collect companion declarations in feature report order.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function declarations(): array {
		require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
		// These runtimes serve core document features, not entity providers.
		$runtimes = array(
			array(
				'feature'                   => 'html_section_editor',
				'theme_hooks_require_files' => true,
				'files'                     => array(
					'editor/html-section-canvas.css' => array(
						'source' => __DIR__ . '/editor/html-section-canvas.css',
					),
				),
				'theme_hooks'               => static fn ( string $prefix ): array => array(
					"add_action( 'after_setup_theme', static function () {",
					"\tif ( {$prefix}_is_current_owner() ) {",
					"\t\tadd_theme_support( 'editor-styles' );",
					"\t\tadd_editor_style( 'ssi-runtime/editor/html-section-canvas.css' );",
					"\t}",
					'} );',
				),
				'plugin_hooks'              => static fn ( string $prefix ): array => array(
					"add_filter( 'block_editor_settings_all', static function ( \$settings ) {",
					"\tif ( {$prefix}_is_current_owner() ) {",
					"\t\t\$settings['styles'][] = array( 'css' => (string) file_get_contents( __DIR__ . '/editor/html-section-canvas.css' ) );",
					"\t}",
					"\treturn \$settings;",
					'} );',
				),
				'editor_scripts'            => array(
					array(
						'handle'       => 'ssi-html-sections',
						'src'          => 'editor/ssi-html-sections.js',
						'source'       => __DIR__ . '/editor/html-sections.js',
						'dependencies' => array( 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-hooks', 'wp-i18n' ),
					),
				),
			),
			array(
				'feature' => 'interactions',
				'order'   => 20,
				'files'   => array(
					'includes/internal-link-runtime.php' => array(
						'source'         => __DIR__ . '/class-static-site-importer-internal-link-runtime.php',
						'classes'        => array( Static_Site_Importer_Internal_Link_Runtime::class => '_Internal_Link_Runtime' ),
						'register'       => '_Internal_Link_Runtime',
						'inline_capture' => true,
					),
				),
			),
			array(
				'feature'     => 'post_source_routes',
				'payload_key' => 'post_source_routes',
				'order'       => 50,
				'files'       => array(
					'includes/post-source-route-runtime.php' => array(
						'source'   => __DIR__ . '/class-static-site-importer-post-source-route-runtime.php',
						'classes'  => array( Static_Site_Importer_Post_Source_Route_Runtime::class => '_Post_Source_Route_Runtime' ),
						'register' => '_Post_Source_Route_Runtime',
						'late'     => 10,
					),
				),
			),
		);
		foreach ( Static_Site_Importer_Entity_Materializer_Registry::adapters( true ) as $adapter ) {
			if ( is_array( $adapter['runtime']['companion'] ?? null ) ) {
				$runtimes[] = $adapter['runtime']['companion'];
			}
		}
		usort( $runtimes, static fn ( array $a, array $b ): int => ( $a['order'] ?? 100 ) <=> ( $b['order'] ?? 100 ) );
		return $runtimes;
	}

	/**
	 * Map the files of runtimes selected by the given payload.
	 *
	 * @param array<string,mixed> $payload Companion payload.
	 * @param string              $owner   Runtime owner: theme or plugin.
	 * @return array<string,RuntimeFile>
	 */
	public static function selected_files( array $payload, string $owner = 'plugin' ): array {
		$files    = array();
		$runtimes = self::declarations();
		usort( $runtimes, static fn ( array $a, array $b ): int => ( $a['file_order'] ?? $a['order'] ?? 100 ) <=> ( $b['file_order'] ?? $b['order'] ?? 100 ) );
		foreach ( $runtimes as $runtime ) {
			if ( ( 'theme' === $owner || empty( $runtime['theme_only'] ) ) && self::is_selected( $runtime, $payload ) ) {
				$files += $runtime['files'];
			}
		}
		return $files;
	}

	/** Whether the payload requests this runtime through declarations or a data field. */
	public static function is_selected( array $runtime, array $payload ): bool {
		$key = $runtime['payload_key'] ?? null;
		return null !== $key ? ! empty( $payload[ $key ] ) : in_array( $runtime['feature'], Static_Site_Importer_Companion_Plugin::declared_runtime_features( $payload, array( $runtime['feature'] ) ), true );
	}

	/** Emit owner-specific hooks declared by the runtime adapters. */
	public static function owner_hooks( string $owner, string $fn_prefix, array $files ): array {
		$lines = array();
		foreach ( self::declarations() as $runtime ) {
			$callback       = $runtime[ $owner . '_hooks' ] ?? null;
			$requires_files = 'plugin' === $owner || ! empty( $runtime['theme_hooks_require_files'] );
			if ( is_callable( $callback ) && ( ! $requires_files || array_intersect_key( $files, $runtime['files'] ) ) ) {
				$lines = array_merge( $lines, $callback( $fn_prefix ) );
			}
		}
		return $lines;
	}

	/**
	 * Render one file, isolating its class names from the importer and other packages.
	 *
	 * @param array  $file File declaration.
	 * @param string $class_prefix Generated owner class prefix.
	 * @phpstan-param RuntimeFile $file
	 */
	public static function render( array $file, string $class_prefix ): string {
		$content = $file['content'] ?? null;
		if ( is_callable( $content ) ) {
			return $content();
		}
		if ( ! isset( $file['source'] ) || ! is_readable( $file['source'] ) ) {
			return '';
		}
		$source   = (string) file_get_contents( $file['source'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Trusted adapter runtime source.
		$classes  = $file['classes'] ?? array();
		$source   = str_replace( array_keys( $classes ), array_map( static fn ( string $suffix ): string => $class_prefix . $suffix, array_values( $classes ) ), $source );
		$literals = array();
		foreach ( $file['constants'] ?? array() as $name ) {
			$literals[ $name ] = var_export( constant( $name ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generates PHP source from trusted adapter constants.
		}
		$source = strtr( $source, $literals + ( $file['include_paths'] ?? array() ) );
		return ! empty( $file['inline_capture'] ) ? Static_Site_Importer_Capture_Evidence::inline( $source ) : $source;
	}

	/**
	 * Generate runtime loads, hooks and configuration refreshes for the entrypoint.
	 *
	 * @param array<string,RuntimeFile> $files Selected file declarations.
	 * @param string                    $class_prefix Generated owner class prefix.
	 * @param string                    $fn_prefix Generated function prefix.
	 * @return array{bootstrap:list<string>,refresh:list<string>,editor:list<string>}
	 */
	public static function entrypoint( array $files, string $class_prefix, string $fn_prefix ): array {
		$requires  = array();
		$registers = array();
		$late      = array();
		$refresh   = array();
		$editor    = array();
		foreach ( $files as $path => $file ) {
			$enqueue = $file['enqueue'] ?? null;
			if ( is_callable( $enqueue ) ) {
				$editor = array_merge( $editor, $enqueue( $fn_prefix ) );
			}
			if ( ! isset( $file['register'] ) ) {
				continue;
			}
			$require = 'require_once __DIR__ . ' . var_export( '/' . $path, true ) . ';'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Emit a quoted PHP literal.
			$class   = $class_prefix . $file['register'];
			$calls   = array();
			if ( isset( $file['config'] ) ) {
				$configure = $class . '::configure( ' . $fn_prefix . '_config()[' . var_export( $file['config'], true ) . '] ?? array() );'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Emit a quoted PHP literal.
				$calls[]   = $configure;
				$refresh[] = "\t" . $configure;
			}
			$calls[] = $class . '::register();';
			if ( isset( $file['late'] ) ) {
				$late[ $file['late'] ] = array_merge( $late[ $file['late'] ] ?? array(), array( $require ), $calls );
			} else {
				$requires[] = $require;
				$registers  = array_merge( $registers, $calls );
			}
		}
		ksort( $late );
		return array(
			'bootstrap' => array_merge( $requires, $registers, ...array_values( $late ) ),
			'refresh'   => $refresh,
			'editor'    => $editor,
		);
	}
}
