<?php
/**
 * Destination-owned runtime package. Producer payloads remain untrusted data;
 * only the validated scaffold emits executable PHP from audited SSI primitives.
 *
 * @package StaticSiteImporter
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'Static_Site_Importer_Companion_Plugin' ) ) {
	require_once __DIR__ . '/class-static-site-importer-companion-plugin.php';
}

final class Static_Site_Importer_Generated_Runtime_Package {
	public const DIRECTORY = 'ssi-runtime';

	/**
	 * Merge the runtime features that selected provider adapters declare into a
	 * payload's own `runtime_features` declaration.
	 *
	 * A provider adapter that emits a document needing an optional runtime (a
	 * form or commerce provider) declares it as `runtime_features` on its adapter
	 * definition. Nothing is inferred from content: a payload without its own
	 * declaration is left for payload validation to reject.
	 *
	 * @param array<string,mixed> $payload   Runtime payload.
	 * @param array<string,mixed> $lifecycle Runtime lifecycle with selected provider adapters.
	 * @return array<string,mixed>
	 */
	public static function with_declared_features( array $payload, array $lifecycle = array() ): array {
		if ( ! is_array( $payload['runtime_features'] ?? null ) ) {
			return $payload;
		}
		$adapters = array();
		foreach ( array( 'dependencies', 'entities' ) as $kind ) {
			foreach ( is_array( $lifecycle[ $kind ] ?? null ) ? $lifecycle[ $kind ] : array() as $entry ) {
				$features = is_array( $entry ) ? ( $entry['adapter']['runtime_features'] ?? array() ) : array();
				$adapters = array_merge( $adapters, is_array( $features ) ? $features : array() );
			}
		}
		$adapters                    = array_intersect( Static_Site_Importer_Companion_Plugin::runtime_features(), $adapters );
		$payload['runtime_features'] = array_values( array_unique( array_merge( $payload['runtime_features'], $adapters ), SORT_REGULAR ) );
		return $payload;
	}

	/**
	 * Scope a theme runtime payload to what the site uses: merge the runtime
	 * features its producers and provider adapters declare, and keep only the
	 * generated blocks that a materialized block document references.
	 *
	 * Selected provider entities count as documents: their bindings render the
	 * entity's readable fallback (a form's preserved source wrappers, say) into
	 * a page after this runtime is packaged, so blocks they carry must ship.
	 *
	 * @param array<string,mixed> $payload   Theme runtime payload.
	 * @param array<mixed>        $content   Resolved plan and other documents the theme renders.
	 * @param array<string,mixed> $lifecycle Runtime lifecycle with selected provider adapters.
	 * @return array<string,mixed>
	 */
	public static function scoped_payload( array $payload, array $content, array $lifecycle = array() ): array {
		$entities    = array_map( static fn( $entity ) => is_array( $entity ) ? ( $entity['manifest'] ?? array() ) : array(), is_array( $lifecycle['entities'] ?? null ) ? $lifecycle['entities'] : array() );
		$used_blocks = array_flip( self::referenced_block_names( array( $content, $entities ) ) );
		$namespace   = Static_Site_Importer_Companion_Plugin::block_namespace( $payload );
		$blocks      = array();
		foreach ( is_array( $payload['blocks'] ?? null ) ? $payload['blocks'] : array() as $block ) {
			if ( ! is_array( $block ) ) {
				$blocks[] = $block; // Left for payload validation to reject.
				continue;
			}
			$declared = is_string( $block['block_json']['name'] ?? null ) ? $block['block_json']['name'] : '';
			$name     = '' !== $declared ? $declared : $namespace . '/' . ( is_string( $block['name'] ?? null ) ? $block['name'] : '' );
			if ( isset( $used_blocks[ $name ] ) ) {
				// Filtering can remove the declaration that supplied the fallback namespace.
				if ( '' === $declared ) {
					$block['block_json']['name'] = $name;
				}
				$blocks[] = $block;
			}
		}
		if ( array_key_exists( 'blocks', $payload ) ) {
			$payload['blocks'] = $blocks;
		}
		return self::with_declared_features( $payload, $lifecycle );
	}

	/** Declare the visual editor only for resolved documents that actually carry raw HTML. */
	public static function with_html_section_editor( array $payload, array $resolved ): array {
		$documents = array();
		foreach ( array( 'pages', 'templates', 'template_parts', 'synced_patterns' ) as $group ) {
			foreach ( $resolved[ $group ] ?? array() as $document ) {
				if ( empty( $document['skip_materialization'] ) ) {
					$documents[] = $document['materialized_block_markup'] ?? $document['resolved_block_markup'] ?? '';
				}
			}
		}
		foreach ( $resolved['writes'] ?? array() as $write ) {
			if ( in_array( $write['kind'] ?? '', array( 'theme_template', 'theme_template_part' ), true ) ) {
				$documents[] = Static_Site_Importer_Site_Plan_Persistence::payload_data( $write );
			}
		}
		foreach ( $documents as $markup ) {
			if ( ! is_string( $markup ) || ( ! str_contains( $markup, 'wp:html' ) && ! str_contains( $markup, 'wp:core/html' ) ) ) {
				continue;
			}
			if ( self::has_visible_html( parse_blocks( $markup ) ) ) {
				$payload['runtime_features'] = array_values( array_unique( array_merge( $payload['runtime_features'] ?? array(), array( 'html_section_editor' ) ) ) );
				break;
			}
		}
		return $payload;
	}

	/** Recognize visible text or visual elements, not comments, placeholders or CSS/JS-only blocks. */
	private static function has_visible_html( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( 'core/html' === ( $block['blockName'] ?? null ) ) {
				$html = (string) ( $block['innerHTML'] ?? '' );
				$html = preg_replace( '~<!--.*?-->|<(script|style|template|noscript|title)\b[^>]*>.*?</\1\s*>~is', '', $html ) ?? '';
				if ( preg_match( '~<(?:img|svg|video|audio|canvas|iframe|object|embed|hr|input|select|textarea|button)\b~i', $html ) || '' !== trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \n\r\t\v\xC2\xA0" ) ) {
					return true;
				}
			}
			if ( self::has_visible_html( $block['innerBlocks'] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block names that block documents reference: serialized documents by their
	 * block delimiters, parsed blocks by their `blockName`. Core blocks are
	 * returned with their `core/` namespace.
	 *
	 * @param array<mixed> $content Documents, plans or other nested values.
	 * @return array<int,string>
	 */
	public static function referenced_block_names( array $content ): array {
		$names = array();
		array_walk_recursive(
			$content,
			static function ( $value, $key ) use ( &$names ): void {
				if ( 'blockName' === $key && is_string( $value ) && preg_match( '~^[a-z][a-z0-9-]*/[a-z0-9-]+$~', $value ) ) {
					$names[ $value ] = true;
					return;
				}
				if ( ! is_string( $value ) || ! str_contains( $value, 'wp:' ) ) {
					return;
				}
				if ( preg_match_all( '~wp:([a-z][a-z0-9-]*)\\\\?/([a-z0-9-]+)~', $value, $matches, PREG_SET_ORDER ) ) {
					foreach ( $matches as $match ) {
						$names[ $match[1] . '/' . $match[2] ] = true;
					}
				}
				if ( preg_match_all( '~<!--\s+wp:([a-z][a-z0-9-]*)\s~', $value, $matches ) ) {
					foreach ( $matches[1] as $core ) {
						$names[ 'core/' . $core ] = true;
					}
				}
			}
		);
		return array_keys( $names );
	}

	/**
	 * Generated runtime files the package ships, for the import report.
	 *
	 * @param array<string,mixed> $package Theme runtime package.
	 * @return array<int,string>
	 */
	public static function shipped_files( array $package ): array {
		$files = array_map( 'strval', array_keys( $package['files'] ?? array() ) );
		sort( $files );
		return $files;
	}

	/**
	 * Runtime features a scoped payload declares the site uses: its declared
	 * `runtime_features` plus the payload-data features it carries.
	 *
	 * @param array<string,mixed> $payload Scoped runtime payload.
	 * @return array<int,string>
	 */
	public static function used_features( array $payload ): array {
		return array_values( array_unique( array_column( array_filter( Static_Site_Importer_Companion_Runtimes::declarations(), static fn ( array $runtime ): bool => Static_Site_Importer_Companion_Runtimes::is_selected( $runtime, $payload ) ), 'feature' ) ) );
	}

	/**
	 * Shipped runtime files the site does not use: an optional runtime file
	 * whose feature the site does not use, or a generated block directory for
	 * a block the package does not register.
	 *
	 * @param array<int,string> $shipped     Shipped files, as `shipped_files()` lists them.
	 * @param array<int,string> $features    Runtime features the site uses.
	 * @param array<int,string> $block_names Generated block names the site uses.
	 * @return array<int,string>
	 */
	public static function unused_files( array $shipped, array $features, array $block_names ): array {
		$prefix = self::DIRECTORY . '/';
		$owners = array();
		foreach ( Static_Site_Importer_Companion_Runtimes::declarations() as $runtime ) {
			$paths = array_merge( array_keys( $runtime['files'] ), array_column( $runtime['editor_scripts'] ?? array(), 'src' ) );
			foreach ( $paths as $file ) {
				$owners[ $prefix . $file ] = $runtime['feature'];
			}
		}
		$blocks = array_flip( array_map( static fn( $name ): string => substr( (string) strrchr( '/' . $name, '/' ), 1 ), $block_names ) );
		$unused = array();
		foreach ( $shipped as $file ) {
			$file = (string) $file;
			if ( isset( $owners[ $file ] ) ) {
				if ( ! in_array( $owners[ $file ], $features, true ) ) {
					$unused[] = $file;
				}
				continue;
			}
			if ( 1 === preg_match( '~^' . preg_quote( $prefix, '~' ) . 'blocks/([^/]+)/~', $file, $match ) && ! isset( $blocks[ $match[1] ] ) ) {
				$unused[] = $file;
			}
		}
		return $unused;
	}

	/** Build the same validated runtime for the theme destination, without a plugin or loader. */
	public static function theme( array $payload, string $owner_slug = '' ) {
		$package = Static_Site_Importer_Companion_Plugin::scaffold( $payload, 'theme', $owner_slug );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		$files = array();
		foreach ( $package['files'] as $path => $bytes ) {
			$files[ self::DIRECTORY . '/' . substr( $path, strlen( $package['slug'] ) + 1 ) ] = $bytes;
		}
		$package['files']      = $files;
		$package['entrypoint'] = self::DIRECTORY . '/runtime.php';
		unset( $package['plugin_file'], $package['mu_plugin'], $package['loader_file'] );
		return $package;
	}

	/** Compose trusted file writes into the resolved projection, keeping normal conflict/journal protections. */
	public static function with_writes( array $resolved, array $package ): array {
		$bootstrap = "\n/* Static Site Importer block runtime. */\nrequire_once get_theme_file_path( 'ssi-runtime/runtime.php' );\n";
		$found     = false;
		$targets   = array();
		foreach ( $resolved['writes'] as &$write ) {
			$target             = (string) ( $write['target_path'] ?? '' );
			$targets[ $target ] = true;
			if ( 'functions.php' !== $target ) {
				continue;
			}
			$content = Static_Site_Importer_Site_Plan_Persistence::payload_data( $write );
			if ( ! str_contains( $content, $bootstrap ) ) {
				$content .= $bootstrap;
			}
			$write['payload']      = array(
				'encoding' => 'utf8',
				'data'     => $content,
			);
			$write['payload_hash'] = hash( 'sha256', $content );
			$found                 = true;
		}
		unset( $write );
		if ( ! $found ) {
			$resolved['writes'][] = self::write( 'functions.php', "<?php\n" . $bootstrap, 'theme_bootstrap' );
		}
		foreach ( $package['files'] as $path => $bytes ) {
			if ( isset( $targets[ $path ] ) ) {
				// ssi-error-class: integrity
				throw new InvalidArgumentException( 'generated_runtime_file_collision' );
			}
			$resolved['writes'][] = self::write( $path, $bytes, 'theme_bootstrap' );
		}
		return $resolved;
	}

	private static function write( string $path, string $bytes, string $kind ): array {
		$binary = 1 !== preg_match( '//u', $bytes );
		return array(
			'kind'                    => $kind,
			'producer'                => 'static-site-importer',
			'origin'                  => 'generated',
			'source_path'             => '',
			'target_path'             => $path,
			'payload'                 => array(
				'encoding' => $binary ? 'base64' : 'utf8',
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary artifact payloads use explicit base64 transport encoding.
				'data'     => $binary ? base64_encode( $bytes ) : $bytes,
			),
			'payload_hash'            => hash( 'sha256', $bytes ),
			'reconciliation_identity' => hash( 'sha256', 'theme-runtime:' . $path ),
		);
	}

	/** Require exact destination ownership for reuse; namespaces are never ownership proof. */
	public static function preflight_blocks( array $package, string $directory ) {
		$registry = class_exists( 'WP_Block_Type_Registry' ) ? WP_Block_Type_Registry::get_instance() : null;
		foreach ( $package['block_names'] as $name ) {
			if ( ! $registry || ! $registry->is_registered( $name ) ) {
				continue;
			}
			$owner = $GLOBALS['static_site_importer_runtime_block_owners'][ $name ] ?? array();
			if ( 'theme' !== ( $owner['owner'] ?? '' ) || ( $owner['path'] ?? '' ) !== $directory . '/' . $package['entrypoint'] ) {
				return new WP_Error( 'static_site_importer_runtime_block_name_collision', 'Generated block name is already owned by another destination.', array( 'block_name' => $name ) );
			}
		}
		return true;
	}

	/** Snapshot new and previously owned registrations for this destination. */
	public static function registration_snapshot( array $package, string $directory ): array {
		$names = $package['block_names'];
		foreach ( $GLOBALS['static_site_importer_runtime_block_owners'] ?? array() as $name => $owner ) {
			if ( 'theme' === ( $owner['owner'] ?? '' ) && ( $owner['path'] ?? '' ) === $directory . '/' . $package['entrypoint'] ) {
				$names[] = $name;
			}
		}
		$registry = WP_Block_Type_Registry::get_instance();
		$snapshot = array();
		foreach ( array_unique( $names ) as $name ) {
			$snapshot[ $name ] = array(
				'block' => $registry->get_registered( $name ),
				'owner' => $GLOBALS['static_site_importer_runtime_block_owners'][ $name ] ?? null,
			);
		}
		return $snapshot;
	}

	/** Restore only the registrations touched by this destination transaction. */
	public static function restore_registration( array $snapshot ): void {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( $snapshot as $name => $before ) {
			if ( $registry->is_registered( $name ) ) {
				$registry->unregister( $name );
			}
			unset( $GLOBALS['static_site_importer_runtime_block_owners'][ $name ] );
			if ( $before['block'] ) {
				$registry->register( $before['block'] );
			}
			if ( null !== $before['owner'] ) {
				$GLOBALS['static_site_importer_runtime_block_owners'][ $name ] = $before['owner'];
			}
		}
	}

	/** Load the installed theme package immediately for page-ready/editor admission. */
	public static function register( array $package, string $directory ) {
		$callback  = $package['registration_callback'];
		$collision = self::preflight_blocks( $package, $directory );
		if ( is_wp_error( $collision ) ) {
			return $collision;
		}
		if ( ! is_callable( $callback ) ) {
			require $directory . '/' . $package['entrypoint'];
		}
		if ( ! is_string( $callback ) || ! is_callable( $callback ) ) {
			return new WP_Error( 'static_site_importer_theme_runtime_registration_missing', 'Theme runtime registration callback is unavailable.' );
		}
		$callback_file = ( new ReflectionFunction( $callback ) )->getFileName();
		if ( false === $callback_file || realpath( $callback_file ) !== realpath( $directory . '/' . $package['entrypoint'] ) ) {
			return new WP_Error( 'static_site_importer_theme_runtime_callback_collision', 'Theme runtime callback belongs to another destination.' );
		}
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( self::registration_snapshot( $package, $directory ) as $name => $before ) {
			if ( $registry->is_registered( $name ) ) {
				$registry->unregister( $name );
			}
			unset( $GLOBALS['static_site_importer_runtime_block_owners'][ $name ] );
		}
		call_user_func( $callback );
		foreach ( $package['block_names'] as $name ) {
			if ( ! $registry->is_registered( $name ) ) {
				return new WP_Error( 'static_site_importer_theme_runtime_registration_incomplete', 'Theme runtime did not register every generated block.' );
			}
		}
		return true;
	}
}
