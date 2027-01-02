<?php
/**
 * Client script trust policy for imported website artifacts.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy_Report' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy-report.php';
}

if ( ! class_exists( 'Static_Site_Importer_Capture_Evidence' ) ) {
	require_once __DIR__ . '/class-static-site-importer-capture-evidence.php';
}

if ( ! class_exists( 'Static_Site_Importer_Box_Tree_Binding' ) ) {
	require_once __DIR__ . '/class-static-site-importer-box-tree-binding.php';
}

if ( ! class_exists( 'Static_Site_Importer_Startup_Classes' ) ) {
	require_once __DIR__ . '/class-static-site-importer-startup-classes.php';
}

if ( ! class_exists( 'Static_Site_Importer_Startup_Script' ) ) {
	require_once __DIR__ . '/class-static-site-importer-startup-script.php';
}

if ( ! class_exists( 'Static_Site_Importer_Embedded_Document' ) ) {
	require_once __DIR__ . '/class-static-site-importer-embedded-document.php';
}

/** Applies an explicit, provenance-bound client-script policy before compilation. */
class Static_Site_Importer_Client_Script_Policy {
	/**
	 * Make executable client code inert unless an isolated preview explicitly opts in.
	 *
	 * Reference-backed HTML is read through the payload reader and filtered like
	 * inline HTML; its filtered bytes replace the reference. Under `inert`, a
	 * reference-backed document that cannot be read is dropped and reported, so
	 * unfiltered bytes never reach compilation.
	 *
	 * @param array<string,mixed> $artifact       Website artifact.
	 * @param array<string,mixed> $args           Import args.
	 * @param object|null         $payload_reader Reader for reference-backed files; defaults to the args' reader.
	 * @return array{artifact:array<string,mixed>,report:array<string,mixed>}
	 */
	public static function apply( array $artifact, array $args, ?object $payload_reader = null ): array {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$args = self::force_inert( $args );
		}
		$payload_reader = $payload_reader ?? ( is_object( $args['_static_site_importer_payload_reader'] ?? null ) ? $args['_static_site_importer_payload_reader'] : null );
		$policy         = self::policy_name( $args );
		if ( 'walled' === $policy && empty( $args['_static_site_importer_forced_inert'] ) && self::walled_source( $artifact, $args ) ) {
			return self::apply_walled( $artifact, $payload_reader );
		}
		if ( 'walled' === $policy || 'walled' === ( $args['_static_site_importer_forced_inert'] ?? '' ) ) {
			unset( $artifact['script_hooks'] );
			foreach ( $artifact['files'] ?? array() as $key => $file ) {
				if ( is_array( $file ) ) {
					unset( $artifact['files'][ $key ]['script_hooks'], $artifact['files'][ $key ]['walled_data'] );
				}
			}
		}
		$provenance = self::provenance( $args );
		$preserve   = 'isolated_preview' === $policy && ! empty( $args['client_script_isolated'] ) && '' !== $provenance;
		$report     = new Static_Site_Importer_Client_Script_Policy_Report(
			$preserve ? 'isolated_preview' : 'inert',
			'untrusted_imported_code',
			$preserve ? $provenance : ''
		);
		$files      = isset( $artifact['files'] ) && is_array( $artifact['files'] ) ? $artifact['files'] : array();
		$filtered   = array();
		$rewrites   = array();
		$startup    = $preserve ? array() : self::startup( $files, $payload_reader, $artifact['provenance']['source_url'] ?? null );

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$path = isset( $file['path'] ) && is_scalar( $file['path'] ) ? (string) $file['path'] : '';
			if ( self::is_isolated_document( $file, $payload_reader ) ) {
				$filtered[] = $file;
				continue;
			}
			if ( self::is_script_file( $file ) ) {
				self::record( $report, $preserve ? 'preserved' : 'dropped', self::file_row( $path, $file ) );
				if ( ! $preserve ) {
					continue;
				}
			}
			if ( self::is_html_file( $file ) ) {
				$referenced = self::is_reference_backed( $file );
				$source     = $referenced ? self::referenced_content( $file, $payload_reader ) : self::file_content( $file );
				if ( null === $source ) {
					if ( $preserve ) {
						$filtered[] = $file;
						continue;
					}
					self::record(
						$report,
						'dropped',
						array(
							'path'  => $path,
							'class' => 'unreadable_document',
							'type'  => 'document',
						)
					);
					continue;
				}
				$structured_data = self::structured_data( $source );
				if ( ! empty( $structured_data ) ) {
					$file['metadata']                    = is_array( $file['metadata'] ?? null ) ? $file['metadata'] : array();
					$file['metadata']['structured_data'] = $structured_data;
				}
				$content = self::filter_html( $startup['html'][ $path ] ?? $source, $path, $preserve, $report );
				$plain   = $content;
				foreach ( $startup['classes'][ $path ] ?? array() as $root => $names ) {
					$content = self::with_root_classes( $content, $root, $names );
				}
				if ( $content !== $plain ) {
					$content = self::filter_html( $content, $path, $preserve, clone $report );
				}
				if ( ! $preserve && ( ! $referenced || $content !== $source ) ) {
					$file              = $referenced ? self::with_text_payload( $file, $content ) : self::with_file_content( $file, $content );
					$rewrites[ $path ] = array( hash( 'sha256', $source ), hash( 'sha256', $content ) );
				}
			} elseif ( isset( $startup['css'][ $path ] ) ) {
				$file = self::is_reference_backed( $file ) ? self::with_text_payload( $file, $startup['css'][ $path ] ) : self::with_file_content( $file, $startup['css'][ $path ] );
			}
			$filtered[] = $file;
		}

		// Capture box-tree evidence follows the inert document Blocks Engine compiles.
		$artifact['files'] = Static_Site_Importer_Box_Tree_Binding::carry( $filtered, $rewrites, $payload_reader );
		return array(
			'artifact' => $artifact,
			'report'   => self::report_downgrade( $report->to_array(), 'walled' === $policy ? self::force_inert( $args ) : $args ),
		);
	}

	/**
	 * Keep a downgrade visible without changing legacy inert results.
	 *
	 * @param array<string,mixed> $args Import arguments.
	 * @return array<string,mixed>
	 */
	public static function force_inert( array $args ): array {
		$requested = $args['client_script_policy'] ?? $args['script_policy'] ?? '';
		if ( 'walled' === $requested ) {
			$args['_static_site_importer_forced_inert'] = 'walled';
			// Original HTML is a separate mode that publishes the source scripts.
			$args['conversion'] = 'blocks';
		}
		$args['client_script_policy']     = 'inert';
		$args['client_script_isolated']   = false;
		$args['client_script_provenance'] = array();
		return $args;
	}

	/**
	 * Add the downgrade to a report from either compiler transport.
	 *
	 * @param array<string,mixed> $report Policy report.
	 * @param array<string,mixed> $args Import arguments.
	 * @return array<string,mixed>
	 */
	public static function report_downgrade( array $report, array $args ): array {
		if ( isset( $args['_static_site_importer_forced_inert'] ) ) {
			$report['policy']           = 'inert';
			$report['requested_policy'] = $args['_static_site_importer_forced_inert'];
			$report['reason']           = 'source_requires_inert';
		}
		return $report;
	}

	/**
	 * Whether this source can opt into the walled runtime.
	 *
	 * @param array<string,mixed> $artifact Source artifact.
	 * @param array<string,mixed> $args Import arguments.
	 */
	private static function walled_source( array $artifact, array $args ): bool {
		$live = array( 'url', 'capture', 'live_capture' );
		return in_array( $args['_static_site_importer_source_type'] ?? 'files', array( 'files', 'zip' ), true )
			&& empty( $args['source_metadata']['url_import_provider'] )
			&& ! in_array( $args['source_metadata']['source_type'] ?? '', $live, true )
			&& ! in_array( $artifact['provenance']['source_type'] ?? '', $live, true )
			&& ! isset( $artifact['reports']['capture-receipt.json'] );
	}

	/**
	 * Extract walled code independently of the inert policy's startup heuristics.
	 *
	 * @param array<string,mixed> $artifact Source artifact.
	 * @return array{artifact:array<string,mixed>,report:array<string,mixed>}
	 */
	private static function apply_walled( array $artifact, ?object $reader ): array {
		$report   = new Static_Site_Importer_Client_Script_Policy_Report( 'walled', 'untrusted_imported_code', '' );
		$scripts  = array();
		$filtered = array();
		$rewrites = array();
		unset( $artifact['script_hooks'] );
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( is_array( $file ) && self::is_script_file( $file ) ) {
				$scripts[ $file['path'] ] = $file;
			}
		}
		foreach ( $artifact['files'] ?? array() as $file ) {
			if ( ! is_array( $file ) || self::is_script_file( $file ) ) {
				continue;
			}
			unset( $file['script_hooks'], $file['walled_data'] );
			$path = (string) ( $file['path'] ?? '' );
			if ( self::is_html_file( $file ) ) {
				$source = self::is_reference_backed( $file ) ? self::referenced_content( $file, $reader ) : self::file_content( $file );
				if ( null === $source ) {
					$report->record(
						'dropped',
						array(
							'path'  => $path,
							'class' => 'unreadable_document',
							'type'  => 'document',
						)
					);
					continue;
				}
				$page = self::walled_document( $source, $path, $scripts, $reader, $report );
				$file = self::with_text_payload( $file, $page['html'] );
				if ( '' !== $page['code'] ) {
					$file['script_hooks'] = $page['code'];
					$file['walled_data']  = array(
						'blocks'  => $page['data'],
						'lengths' => $page['lengths'],
					);
				}
				$rewrites[ $path ] = array( hash( 'sha256', $source ), hash( 'sha256', $page['html'] ) );
			}
			$filtered[] = $file;
		}
		$artifact['files'] = Static_Site_Importer_Box_Tree_Binding::carry( $filtered, $rewrites, $reader );
		return array(
			'artifact' => $artifact,
			'report'   => $report->to_array(),
		);
	}

	/**
	 * Collect source-ordered classic scripts and bounded, mirror-only design data.
	 *
	 * @param array<string,array<string,mixed>> $scripts Local script files indexed by path.
	 * @return array{html:string,code:string,data:list<array{id:string,type:string,text:string}>,lengths:list<int>}
	 */
	private static function walled_document( string $html, string $path, array $scripts, ?object $reader, Static_Site_Importer_Client_Script_Policy_Report $report ): array {
		$code    = '';
		$data    = array();
		$lengths = array();
		$bytes   = 0;
		$keep    = static function ( array $row, string $text, string $reason = '' ) use ( &$bytes, $report ): bool {
			$size = strlen( $text );
			if ( '' === $reason && $bytes + $size > 262144 ) {
				$reason = 'page_byte_limit';
			}
			if ( '' !== $reason ) {
				$report->record( 'dropped', $row + array( 'reason' => $reason ) );
				return false;
			}
			$bytes += $size;
			$report->record( 'preserved', $row );
			return true;
		};
		$spans   = array();
		$base    = HtmlTagScanner::scan( $html, 'base' )[0] ?? null;
		$href    = is_array( $base ) ? trim( HtmlTagScanner::attributes( $base['tag'] )['href'] ?? '' ) : '';
		foreach ( HtmlTagScanner::scan( $html, 'script' ) as $tag ) {
			$attrs = HtmlTagScanner::attributes( $tag['tag'] );
			$src   = isset( $attrs['src'] ) ? trim( $attrs['src'] ) : null;
			$type  = strtolower( trim( $attrs['type'] ?? '' ) );
			$id    = $attrs['id'] ?? '';
			$text  = $tag['content'];
			$class = self::script_class( $src, $type, $text );
			$row   = array(
				'path'   => $path,
				'class'  => $class,
				'type'   => empty( $type ) ? 'classic' : $type,
				'sha256' => hash( 'sha256', $text ),
			);
			if ( null !== $src ) {
				$row['src'] = $src;
			}
			$reason = '';
			if ( ! empty( $tag['inert'] ) ) {
				$reason = 'inert_template';
			} elseif ( null !== $src && str_starts_with( strtolower( $src ), 'data:' ) ) {
				$reason = 'data_url';
			} elseif ( 'module' === $type || 'telemetry' === $class ) {
				$reason = $class;
			} elseif ( null === $src && in_array( $type, array( 'application/json', 'application/ld+json', 'text/template', 'text/html', 'text/x-template' ), true ) ) {
				if ( $keep( $row, $text, self::walled_data_id( $id ) ? '' : 'missing_or_invalid_id' ) ) {
					$data[] = compact( 'id', 'type', 'text' );
				}
				$spans[] = $tag;
				continue;
			} elseif ( '' !== $type && ! preg_match( '~^(?:text|application)/(?:x-)?(?:java|ecma)script(?:1\.[0-5])?$~', $type ) ) {
				$reason = 'unsupported_type';
			} elseif ( null !== $src ) {
				$local = in_array( $href, array( '', './', '.' ), true ) ? self::startup_asset_path( $path, $src, $scripts ) : null;
				if ( null === $local || ! empty( $scripts[ $local ]['source_url'] ) ) {
					$reason = preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//)~i', $src ) || null !== $local || '' !== $href ? 'remote' : 'missing_local_script';
				} else {
					$file = $scripts[ $local ];
					$text = self::is_reference_backed( $file ) ? self::referenced_content( $file, $reader ) : self::file_content( $file );
					if ( null === $text ) {
						$reason = 'unreadable_local_script';
					} elseif ( 'telemetry' === self::script_class( $src, $type, $text ) ) {
						$reason = 'telemetry';
					}
				}
			}
			$text = (string) $text . "\n";
			if ( $keep( $row, $text, $reason ) ) {
				$lengths[] = strlen( $text );
				$code     .= $text;
			}
			$spans[] = $tag;
		}
		$cursor = 0;
		$clean  = '';
		foreach ( $spans as $tag ) {
			$clean .= substr( $html, $cursor, $tag['offset'] - $cursor );
			$cursor = $tag['end_offset'];
		}
		$html = $clean . substr( $html, $cursor );
		// Templates are inert data; remove them from compiler markup, including their children.
		$html = (string) preg_replace_callback(
			'~<template\b((?:"[^"]*"|\x27[^\x27]*\x27|[^>"\x27])*)>((?:(?!</?template\b).|(?R))*)</template\s*>~is',
			static function ( array $matches ) use ( $path, $keep, &$data ): string {
				$id   = HtmlTagScanner::attributes( '<template' . $matches[1] . '>' )['id'] ?? '';
				$text = $matches[2];
				$row  = array(
					'path'   => $path,
					'class'  => 'data',
					'type'   => 'template',
					'sha256' => hash( 'sha256', $text ),
				);
				if ( $keep( $row, $text, self::walled_data_id( $id ) ? '' : 'missing_or_invalid_id' ) ) {
					$data[] = array(
						'id'   => $id,
						'type' => 'template',
						'text' => $text,
					);
				}
				return '';
			},
			$html
		);
		foreach ( array_reverse( HtmlTagScanner::scan( $html, '*' ) ) as $tag ) {
			$clean = preg_replace_callback(
				'~\s+([^\s=/>]+)(?:\s*=\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s>]+))?~',
				static function ( array $matches ) use ( $path, $report ): string {
					if ( ! str_starts_with( strtolower( $matches[1] ), 'on' ) ) {
						return $matches[0];
					}
					$report->record(
						'dropped',
						array(
							'path'   => $path,
							'class'  => 'handler',
							'type'   => strtolower( $matches[1] ),
							'reason' => 'attribute_handler',
						)
					);
					return '';
				},
				$tag['tag']
			);
			if ( null !== $clean && $clean !== $tag['tag'] ) {
				$html = substr_replace( $html, $clean, $tag['offset'], strlen( $tag['tag'] ) );
			}
		}
		$html = self::filter_html( $html, $path, false, $report, false );
		return compact( 'html', 'code', 'data', 'lengths' );
	}

	/** An addressable design data block. */
	private static function walled_data_id( string $id ): bool {
		return strlen( $id ) <= 256 && 1 === preg_match( '/^[^\s]+$/D', $id );
	}

	/**
	 * Drop the client scripts a compiled plan cannot prove, as typed losses.
	 *
	 * The producer marks a plan `not_proven` when a local document script builds
	 * asset URLs at runtime (dynamic imports, script injection, runtime URL
	 * construction) and therefore cannot be rewritten onto the theme's asset
	 * surface. Those scripts are removed from the artifact, their `<script>`
	 * tags and script preloads are stripped, and each unproven reference is
	 * returned as a `unproven_dynamic` row so the import receipt can report the
	 * loss instead of failing materialization. Recompiling the filtered
	 * artifact yields a proven plan; proven scripts and every non-script file
	 * are untouched.
	 *
	 * @param array<string,mixed> $artifact       Artifact about to be compiled.
	 * @param array<string,mixed> $plan           Compiled WordPress site plan.
	 * @param object|null         $payload_reader Reader for reference-backed box-tree sidecars.
	 * @return array{artifact:array<string,mixed>,dropped:array<int,array<string,mixed>>}
	 */
	public static function drop_unproven_dynamic_scripts( array $artifact, array $plan, ?object $payload_reader = null ): array {
		if ( 'not_proven' !== ( $plan['reference_semantics']['dynamic_client_assets']['status'] ?? '' ) || ! is_array( $artifact['files'] ?? null ) ) {
			return array(
				'artifact' => $artifact,
				'dropped'  => array(),
			);
		}
		$tokens = array();
		foreach ( is_array( $plan['reference_tokens'] ?? null ) ? $plan['reference_tokens'] : array() as $reference ) {
			if ( is_array( $reference ) && is_string( $reference['token'] ?? null ) && is_string( $reference['target_path'] ?? null ) ) {
				$tokens[ $reference['token'] ] = $reference['target_path'];
			}
		}
		$asset_sources = array();
		foreach ( is_array( $plan['assets'] ?? null ) ? $plan['assets'] : array() as $asset ) {
			if ( is_array( $asset ) && is_string( $asset['target_path'] ?? null ) && is_string( $asset['source_path'] ?? null ) ) {
				$asset_sources[ $asset['target_path'] ] = $asset['source_path'];
			}
		}
		$pages = array();
		foreach ( is_array( $plan['pages'] ?? null ) ? $plan['pages'] : array() as $page ) {
			if ( is_array( $page ) && is_string( $page['source_path'] ?? null ) ) {
				$pages[ $page['source_path'] ] = $page;
			}
		}
		$script_files  = array();
		$inline_orders = array();
		$dropped       = array();
		foreach ( $plan['diagnostics'] ?? array() as $diagnostic ) {
			if ( ! is_array( $diagnostic ) || 'wordpress_site_plan_script_dynamic_references' !== ( $diagnostic['code'] ?? null ) || ! is_string( $diagnostic['source_path'] ?? null ) || ! str_contains( $diagnostic['source_path'], '#' ) ) {
				continue;
			}
			list( $page_path, $order ) = explode( '#', $diagnostic['source_path'], 2 );
			$declaration               = null;
			foreach ( $pages[ $page_path ]['document_metadata']['scripts'] ?? array() as $script ) {
				if ( is_array( $script ) && (string) ( $script['order'] ?? '' ) === $order ) {
					$declaration = $script;
					break;
				}
			}
			if ( null === $declaration ) {
				continue;
			}
			$row = array(
				'path'            => $page_path,
				'class'           => 'unproven_dynamic',
				'type'            => 'inline',
				'source_document' => $page_path,
				'@order'          => (int) $order,
			);
			if ( is_string( $declaration['asset_reference'] ?? null ) && preg_match( '/^\{\{wordpress-site-plan:asset:([^}]+)\}\}/', $declaration['asset_reference'], $match ) && isset( $tokens[ $match[1] ], $asset_sources[ $tokens[ $match[1] ] ] ) ) {
				$script_path                  = $asset_sources[ $tokens[ $match[1] ] ];
				$script_files[ $script_path ] = true;
				$row['type']                  = 'asset';
				$row['path']                  = $script_path;
				$dropped[]                    = $row;
			} elseif ( isset( $pages[ $page_path ] ) ) {
				$inline_orders[ $page_path ][] = (int) $order;
				$dropped[]                     = $row;
			}
		}
		if ( array() === $script_files && array() === $inline_orders ) {
			return array(
				'artifact' => $artifact,
				'dropped'  => array(),
			);
		}
		$contents = self::artifact_file_contents( $artifact['files'] );
		$rewrites = array();
		foreach ( $contents as $path => $content ) {
			if ( ! self::is_html_path( $path ) ) {
				continue;
			}
			$contents[ $path ] = self::strip_unproven_dynamic_markup( $content, $path, $script_files, $inline_orders[ $path ] ?? array(), $dropped );
			$rewrites[ $path ] = array( hash( 'sha256', $content ), hash( 'sha256', $contents[ $path ] ) );
		}
		foreach ( $dropped as $index => $row ) {
			if ( 'asset' === $row['type'] ) {
				$dropped[ $index ]['sha256'] = hash( 'sha256', (string) ( $contents[ $row['path'] ] ?? '' ) );
				unset( $dropped[ $index ]['@order'] );
				continue;
			}
			if ( isset( $row['@order'] ) ) {
				$dropped[ $index ]['sha256'] = hash( 'sha256', (string) ( $row['@tag'] ?? '' ) );
				unset( $dropped[ $index ]['@order'], $dropped[ $index ]['@tag'] );
			}
		}
		foreach ( array_keys( $script_files ) as $script_path ) {
			unset( $contents[ $script_path ] );
		}
		return array(
			'artifact' => array_merge( $artifact, array( 'files' => Static_Site_Importer_Box_Tree_Binding::carry( self::artifact_files_from_contents( $artifact['files'], $contents ), $rewrites, $payload_reader ) ) ),
			'dropped'  => $dropped,
		);
	}

	/** @param array<int|string,mixed> $files @return array<string,string> */
	private static function artifact_file_contents( array $files ): array {
		$contents = array();
		foreach ( $files as $key => $file ) {
			if ( is_array( $file ) ) {
				$path = isset( $file['path'] ) && is_scalar( $file['path'] ) ? (string) $file['path'] : '';
				if ( '' !== $path ) {
					$contents[ $path ] = self::file_content( $file );
				}
			} elseif ( is_string( $file ) && is_string( $key ) ) {
				$contents[ $key ] = $file;
			}
		}
		return $contents;
	}

	/** @param array<int|string,mixed> $files @param array<string,string> $contents @return array<int|string,mixed> */
	private static function artifact_files_from_contents( array $files, array $contents ) {
		if ( array() !== $files && ! isset( $files[0] ) && ! is_numeric( key( $files ) ) ) {
			return $contents;
		}
		$filtered = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$path = isset( $file['path'] ) && is_scalar( $file['path'] ) ? (string) $file['path'] : '';
			if ( ! isset( $contents[ $path ] ) ) {
				continue;
			}
			$filtered[] = self::with_file_content( $file, $contents[ $path ] );
		}
		return $filtered;
	}

	private static function is_html_path( string $path ): bool {
		$path = strtolower( $path );
		return str_ends_with( $path, '.html' ) || str_ends_with( $path, '.htm' );
	}

	/**
	 * @param array<string,true>             $script_files  Artifact paths of dropped script files.
	 * @param array<int,int>                 $inline_orders Document-order indexes of dropped inline scripts.
	 * @param array<int,array<string,mixed>> $dropped       Loss rows, stamped in place.
	 */
	private static function strip_unproven_dynamic_markup( string $html, string $path, array $script_files, array $inline_orders, array &$dropped ): string {
		$index = -1;
		$html  = self::replace_scripts(
			$html,
			static function ( array $matches ) use ( $path, $script_files, $inline_orders, &$index, &$dropped ): string {
				++$index;
				$source   = self::attribute( $matches[1], 'src' );
				$resolved = null === $source ? null : self::resolve_artifact_path( $path, $source );
				if ( null !== $resolved && isset( $script_files[ $resolved ] ) ) {
					foreach ( $dropped as $row_index => $row ) {
						if ( 'asset' === ( $row['type'] ?? '' ) && ( $row['path'] ?? '' ) === $resolved && ( $row['source_document'] ?? '' ) === $path && ! isset( $row['src'] ) ) {
							$dropped[ $row_index ]['src'] = $source;
						}
					}
					return '';
				}
				if ( null === $source && in_array( $index, $inline_orders, true ) ) {
					foreach ( $dropped as $row_index => $row ) {
						if ( 'inline' === ( $row['type'] ?? '' ) && ( $row['source_document'] ?? '' ) === $path && (int) ( $row['@order'] ?? -1 ) === $index ) {
							$dropped[ $row_index ]['@tag'] = $matches[0];
						}
					}
					return '';
				}
				return $matches[0];
			}
		);
		return (string) preg_replace_callback(
			'#<link\b([^>]*)/?>#is',
			static function ( array $matches ) use ( $path, $script_files ): string {
				$attributes = $matches[1];
				$relation   = strtolower( trim( (string) self::attribute( $attributes, 'rel' ) ) );
				$as         = strtolower( trim( (string) self::attribute( $attributes, 'as' ) ) );
				$script     = 'modulepreload' === $relation || ( 'preload' === $relation && 'script' === $as );
				if ( ! $script ) {
					return $matches[0];
				}
				$href     = self::attribute( $attributes, 'href' );
				$resolved = null === $href ? null : self::resolve_artifact_path( $path, $href );
				return null !== $resolved && isset( $script_files[ $resolved ] ) ? '' : $matches[0];
			},
			$html
		);
	}

	/** Resolve a document-relative reference to an artifact path, or null when it leaves the artifact. */
	private static function resolve_artifact_path( string $document_path, string $reference ): ?string {
		if ( '' === $reference || preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//|#|\?)~i', $reference ) ) {
			return null;
		}
		$reference = (string) preg_replace( '~[?#].*$~', '', $reference );
		if ( '' === $reference ) {
			return null;
		}
		$base = str_starts_with( $reference, '/' ) ? array() : array_filter( explode( '/', str_replace( '\\', '/', dirname( $document_path ) ) ), static fn( string $segment ): bool => '' !== $segment && '.' !== $segment );
		foreach ( explode( '/', str_replace( '\\', '/', $reference ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $base );
				continue;
			}
			$base[] = $segment;
		}
		$path = implode( '/', $base );
		return '' === $path ? null : $path;
	}

	private static function policy_name( array $args ): string {
		$policy = $args['client_script_policy'] ?? '';
		return in_array( $policy, array( 'isolated_preview', 'walled' ), true ) ? $policy : 'inert';
	}

	private static function provenance( array $args ): string {
		$provenance = $args['client_script_provenance'] ?? null;
		if ( is_scalar( $provenance ) ) {
			return trim( (string) $provenance );
		}
		if ( is_array( $provenance ) && isset( $provenance['ref'] ) && is_scalar( $provenance['ref'] ) ) {
			return trim( (string) $provenance['ref'] );
		}
		return '';
	}

	/** Whether a file is an intact captured frame document, which Blocks Engine isolates. */
	private static function is_isolated_document( array $file, ?object $payload_reader ): bool {
		$path = is_string( $file['path'] ?? null ) ? $file['path'] : '';
		if ( ! Static_Site_Importer_Embedded_Document::is_isolated_path( $path ) ) {
			return false;
		}
		$content = self::is_reference_backed( $file ) ? self::referenced_content( $file, $payload_reader ) : self::file_content( $file );
		return null !== $content && Static_Site_Importer_Embedded_Document::is_intact( $path, $content );
	}

	private static function is_html_file( array $file ): bool {
		$path = strtolower( (string) ( $file['path'] ?? '' ) );
		$mime = strtolower( (string) ( $file['mime_type'] ?? '' ) );
		return str_ends_with( $path, '.html' ) || str_ends_with( $path, '.htm' ) || str_contains( $mime, 'html' );
	}

	private static function is_script_file( array $file ): bool {
		$path = strtolower( (string) ( $file['path'] ?? '' ) );
		$mime = strtolower( (string) ( $file['mime_type'] ?? '' ) );
		return (bool) preg_match( '/\.(?:js|mjs|cjs)$/', $path ) || str_contains( $mime, 'javascript' ) || str_contains( $mime, 'ecmascript' );
	}

	/** Preserve bounded non-executable JSON-LD facts for the producer before stripping script markup. */
	private static function structured_data( string $html ): array {
		$records = array();
		$bytes   = 0;
		foreach ( array_slice( HtmlTagScanner::scan( $html, 'script' ), 0, 32 ) as $script ) {
			if ( null !== self::attribute( $script['attributes'], 'src' ) || 'application/ld+json' !== strtolower( trim( (string) self::attribute( $script['attributes'], 'type' ) ) ) || strlen( $script['content'] ) > 262144 ) {
				continue;
			}
			$data = json_decode( $script['content'], true, 24 );
			if ( is_array( $data ) ) {
				$bytes += strlen( $script['content'] );
				if ( $bytes > 262144 ) {
					break;
				}
				$records[] = array(
					'type' => 'application/ld+json',
					'data' => $data,
				);
			}
		}
		return $records;
	}

	private static function filter_html( string $html, string $path, bool $preserve, Static_Site_Importer_Client_Script_Policy_Report $report, bool $keep_device = true ): string {
		$empty_ids = null;
		$html      = self::replace_scripts(
			$html,
			static function ( array $matches ) use ( $html, &$empty_ids, $path, $preserve, $report, $keep_device ): string {
				$attributes = $matches[1];
				$source     = self::attribute( $attributes, 'src' );
				$type       = strtolower( trim( (string) self::attribute( $attributes, 'type' ) ) );
				$row        = array(
					'path'   => $path,
					'class'  => self::script_class( $source, $type, $matches[2] ),
					'type'   => '' !== $type ? $type : 'classic',
					'sha256' => hash( 'sha256', $matches[0] ),
				);
				if ( null !== $source ) {
					$row['src'] = $source;
				}
				if ( $preserve ) {
					self::record( $report, 'preserved', $row );
					return $matches[0];
				}
				if ( $keep_device && null === $source && self::is_generated_device_selection_script( $attributes, $matches[2] ) ) {
					$row['class'] = 'device_selection';
					self::record( $report, 'preserved', $row );
					return $matches[0];
				}
				// An element left empty in the source that a dropped inline script selects imports empty.
				if ( null === $source && 'data' !== $row['class'] ) {
					$empty_ids ??= self::empty_element_ids( $html );
					$targets     = array_values( array_unique( array_intersect( $empty_ids, self::selected_ids( $matches[2] ) ) ) );
					if ( array() !== $targets ) {
						$row['content_targets'] = array_map( static fn( string $id ): string => '#' . $id, $targets );
					}
				}
				self::record( $report, 'data' === $row['class'] ? 'quarantined' : 'dropped', $row );
				return '';
			}
		);
		return (string) preg_replace_callback(
			'#<link\b([^>]*)/?>#is',
			static function ( array $matches ) use ( $path, $preserve, $report ): string {
				$attributes = $matches[1];
				$relation   = strtolower( trim( (string) self::attribute( $attributes, 'rel' ) ) );
				$as         = strtolower( trim( (string) self::attribute( $attributes, 'as' ) ) );
				$relations  = preg_split( '/\s+/', $relation );
				$relations  = false === $relations ? array() : $relations;
				$script     = in_array( 'modulepreload', $relations, true ) || ( in_array( 'preload', $relations, true ) && 'script' === $as );
				if ( ! $script ) {
					return $matches[0];
				}
				$row = array(
					'path'   => $path,
					'class'  => 'preload',
					'type'   => 'modulepreload' === $relation ? 'modulepreload' : 'preload',
					'href'   => (string) self::attribute( $attributes, 'href' ),
					'sha256' => hash( 'sha256', $matches[0] ),
				);
				self::record( $report, $preserve ? 'preserved' : 'dropped', $row );
				return $preserve ? $matches[0] : '';
			},
			$html
		);
	}

	/**
	 * Classes the dropped startup scripts leave on each page, and the pages and stylesheets that change with them.
	 *
	 * @param array<int|string,mixed> $files          Artifact files.
	 * @param object|null             $payload_reader Payload reader.
	 * @param mixed                   $source_url     Artifact source URL, if known.
	 * @return array{classes:array<string,array<string,list<string>>>,css:array<string,string>,html:array<string,string>}
	 */
	private static function startup( array $files, ?object $payload_reader, $source_url ): array {
		$classes = array();
		$pages   = array();
		$sheets  = array();
		$marked  = array();
		$scripts = array();
		$urls    = array();
		foreach ( $files as $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) && self::is_script_file( $file ) ) {
				$scripts[ $file['path'] ] = $file;
				if ( is_string( $file['source_url'] ?? null ) ) {
					$urls[ $file['source_url'] ] = $file['path'];
				}
			}
		}
		$script_changes = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || ! is_string( $file['path'] ?? null ) || ! self::is_html_file( $file ) ) {
				continue;
			}
			$content = (string) ( self::is_reference_backed( $file ) ? self::referenced_content( $file, $payload_reader ) : self::file_content( $file ) );
			$url     = $file['source_url'] ?? $source_url;
			$added   = self::startup_root_classes( $content, $file['path'], is_string( $url ) ? $url : '', $scripts, $urls, $script_changes, $payload_reader );
			if ( $added && ! self::is_isolated_document( $file, $payload_reader ) ) {
				$classes[ $file['path'] ] = $added;
				$pages[ $file['path'] ]   = $content;
			}
			if ( 1 === preg_match( '~<(?:html|body)\b[^>]*\sclass\b~i', $content ) ) {
				$marked[] = $content;
			}
		}
		foreach ( $pages ? $files : array() as $file ) {
			if ( is_array( $file ) && is_string( $file['path'] ?? null ) && ( str_ends_with( strtolower( $file['path'] ), '.css' ) || str_contains( strtolower( (string) ( $file['mime_type'] ?? '' ) ), 'text/css' ) ) ) {
				$sheets[ $file['path'] ] = (string) ( self::is_reference_backed( $file ) ? self::referenced_content( $file, $payload_reader ) : self::file_content( $file ) );
			}
		}
		$body_pages = array();
		foreach ( $pages as $path => $html ) {
			$linked           = self::startup_stylesheets( $html, $path, $sheets );
			$classes[ $path ] = Static_Site_Importer_Startup_Classes::visible( $html, $classes[ $path ], $linked );
			if ( isset( $classes[ $path ]['html'] ) ) {
				$marked[] = self::with_root_classes( $html, 'html', $classes[ $path ]['html'] );
			}
			if ( isset( $classes[ $path ]['body'] ) ) {
				$body_pages[ $path ] = array(
					'html'    => $html,
					'classes' => $classes[ $path ]['body'],
				);
			}
		}
		return array( 'classes' => $classes ) + Static_Site_Importer_Startup_Classes::resolve( $body_pages, $sheets, $marked );
	}

	/**
	 * @param string               $html   Page markup.
	 * @param string               $path   Page artifact path.
	 * @param array<string,string> $sheets Stylesheet bytes by artifact path.
	 * @return array<int,string> Stylesheet bytes keyed by the position of each link.
	 */
	private static function startup_stylesheets( string $html, string $path, array $sheets ): array {
		$linked = array();
		foreach ( HtmlTagScanner::scan( $html, 'link' ) as $link ) {
			$attributes = HtmlTagScanner::attributes( $link['tag'] );
			$relations  = preg_split( '/\s+/', strtolower( trim( $attributes['rel'] ?? '' ) ) );
			$media      = strtolower( trim( $attributes['media'] ?? '' ) );
			$href       = $attributes['href'] ?? null;
			if ( ! empty( $link['inert'] ) || false === $relations || ! in_array( 'stylesheet', $relations, true ) || in_array( 'alternate', $relations, true ) || null === $href || 'not all' === $media || preg_match( '/^(?:only\s+)?print\b/i', $media ) ) {
				continue;
			}
			$resolved = self::startup_asset_path( $path, $href, $sheets );
			if ( null !== $resolved && isset( $sheets[ $resolved ] ) ) {
				$linked[ $link['offset'] ] = $sheets[ $resolved ];
			}
		}
		return $linked;
	}

	/**
	 * Classes left by literal startup writes, before checking the page's styles.
	 *
	 * @param string                        $html           Page markup.
	 * @param string                        $path           Page artifact path.
	 * @param string                        $url            Page source URL if available.
	 * @param array<string,array>            $scripts        Declared script files by artifact path.
	 * @param array<string,string>           $urls           Script paths by recorded source URL.
	 * @param array<string,array>            $script_changes Cached analysis of referenced scripts.
	 * @param object|null                   $payload_reader Verified payload reader.
	 * @return array<string,list<string>> Classes by root tag name.
	 */
	private static function startup_root_classes( string $html, string $path, string $url, array $scripts, array $urls, array &$script_changes, ?object $payload_reader ): array {
		$classes = array();
		$defer   = array();
		$ready   = array();
		$base    = '';
		foreach ( HtmlTagScanner::scan( $html, 'base' ) as $tag ) {
			$href = HtmlTagScanner::attributes( $tag['tag'] )['href'] ?? null;
			if ( empty( $tag['inert'] ) && null !== $href ) {
				$base = trim( $href );
				break;
			}
		}
		foreach ( HtmlTagScanner::scan( $html, 'script' ) as $script ) {
			$attributes = HtmlTagScanner::attributes( $script['tag'] );
			$type       = strtolower( trim( $attributes['type'] ?? '' ) );
			if ( ! empty( $script['inert'] ) || ( '' !== $type && 'module' !== $type && ! preg_match( '~^(?:text|application)/(?:x-)?(?:java|ecma)script$~', $type ) ) ) {
				continue;
			}
			$src = $attributes['src'] ?? null;
			if ( null === $src ) {
				if ( self::is_generated_device_selection_script( $script['attributes'], $script['content'] ) ) {
					continue;
				}
				$changes = Static_Site_Importer_Startup_Script::changes( $script['content'] );
			} else {
				$src   = trim( $src );
				$src   = str_starts_with( $src, '//' ) ? ( self::startup_url_parts( $url )['scheme'] ?? '' ) . ':' . $src : $src;
				$asset = preg_match( '~^https?://~i', $src ) ? ( $urls[ explode( '#', $src, 2 )[0] ] ?? null ) : null;
				// A relative src under an explicit base is not necessarily an artifact path.
				if ( null === $asset && in_array( $base, array( '', './', '.' ), true ) ) {
					$asset = self::startup_asset_path( $path, $src, $scripts );
				}
				if ( null === $asset || ! self::local_script_source( $scripts[ $asset ], $url ) ) {
					continue;
				}
				if ( ! isset( $script_changes[ $asset ] ) ) {
					$file                     = $scripts[ $asset ];
					$code                     = self::is_reference_backed( $file ) ? self::referenced_content( $file, $payload_reader ) : self::file_content( $file );
					$script_changes[ $asset ] = Static_Site_Importer_Startup_Script::changes( $code ?? '' );
				}
				$changes = $script_changes[ $asset ];
			}
			if ( 'module' === $type || ( null !== $src && isset( $attributes['defer'] ) ) ) {
				$defer[] = $changes;
			} else {
				self::apply_startup_writes( $classes, $changes['immediate'] );
				$ready[] = $changes['ready'];
			}
		}
		foreach ( $defer as $changes ) {
			self::apply_startup_writes( $classes, $changes['immediate'] );
			$ready[] = $changes['ready'];
		}
		foreach ( $ready as $writes ) {
			self::apply_startup_writes( $classes, $writes, true );
		}
		// Do not fabricate a root tag for an HTML fragment.
		return array_filter( $classes, static fn( array $names, string $root ): bool => $names && 1 === preg_match( '~<' . $root . '\b[^>]*>~i', $html ), ARRAY_FILTER_USE_BOTH );
	}

	/** Resolve only to a declared file. Captures commonly store site-root URLs under website/. */
	private static function startup_asset_path( string $path, string $reference, array $files ): ?string {
		$reference = trim( $reference );
		if ( str_contains( $reference, '\\' ) || preg_match( '/[\x00-\x1f]/', $reference ) ) {
			return null;
		}
		$resolved = self::resolve_artifact_path( $path, $reference );
		if ( null !== $resolved && str_starts_with( $path, 'website/' ) && str_starts_with( $reference, '/' ) && isset( $files[ 'website/' . $resolved ] ) ) {
			return 'website/' . $resolved;
		}
		return null !== $resolved && isset( $files[ $resolved ] ) ? $resolved : null;
	}

	/** Parse a source URL, including in standalone imports without WordPress loaded. */
	private static function startup_url_parts( string $url ): array {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone imports run without WordPress URL helpers.
		return is_array( $parts ) ? $parts : array();
	}

	/** A localized foreign asset is still foreign when the capture records its source. */
	private static function local_script_source( array $file, string $url ): bool {
		$source = $file['source_url'] ?? '';
		if ( ! is_string( $source ) || '' === $source ) {
			return true;
		}
		$origin = static function ( string $value ): ?array {
			$parts  = self::startup_url_parts( $value );
			$scheme = strtolower( $parts['scheme'] ?? '' );
			return isset( $parts['host'] ) && in_array( $scheme, array( 'http', 'https' ), true ) ? array( $scheme, strtolower( $parts['host'] ), $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) ) : null;
		};
		$page   = $origin( $url );
		return null !== $page && $page === $origin( $source );
	}

	/**
	 * @param array<string,list<string>>              $classes      Script-supplied classes, by root.
	 * @param list<array{string,string,list<string>}> $writes       Recognized writes.
	 * @param bool                                   $cleanup_only Whether to model only removal of startup classes.
	 */
	private static function apply_startup_writes( array &$classes, array $writes, bool $cleanup_only = false ): void {
		foreach ( $writes as list( $root, $op, $names ) ) {
			$before = $classes[ $root ] ?? array();
			switch ( $op ) {
				case 'set':
					$after = $names;
					break;
				case 'remove':
					$after = array_diff( $before, $names );
					break;
				case 'toggle':
					$after = in_array( $names[0], $before, true ) ? array_diff( $before, $names ) : $before;
					break;
				case 'replace':
					$after = in_array( $names[0], $before, true ) ? array_merge( array_diff( $before, array( $names[0] ) ), array( $names[1] ) ) : $before;
					break;
				default:
					$after = array_merge( $before, $names );
			}
			$classes[ $root ] = array_values( array_unique( $cleanup_only ? array_intersect( $before, $after ) : $after ) );
		}
	}

	/** @param list<string> $classes */
	private static function with_root_classes( string $html, string $tag_name, array $classes ): string {
		if ( array() === $classes || ! preg_match( '~<' . $tag_name . '\b([^>]*)>~i', $html, $root, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$own     = (string) self::attribute( $root[1][0], 'class' );
		$present = preg_split( '/\s+/', trim( $own ), -1, PREG_SPLIT_NO_EMPTY );
		$added   = array_diff( array_unique( $classes ), false === $present ? array() : $present );
		if ( array() === $added ) {
			return $html;
		}
		$rest = (string) preg_replace( '~\sclass\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)~i', '', $root[1][0], 1 );
		// Blocks Engine reads which classes of the document root only this script set.
		$named = 'html' === $tag_name ? ' ' . Static_Site_Importer_Capture_Evidence::SCRIPT_CLASS . '="' . htmlspecialchars( implode( ' ', $added ), ENT_QUOTES, 'UTF-8' ) . '"' : '';
		$tag   = '<' . $tag_name . ' class="' . htmlspecialchars( trim( $own . ' ' . implode( ' ', $added ) ), ENT_QUOTES, 'UTF-8' ) . '"' . $named . $rest . '>';
		return substr_replace( $html, $tag, $root[0][1], strlen( $root[0][0] ) );
	}

	/**
	 * Is this one of the two generated scripts that select a captured device document?
	 *
	 * A capture producer that records one document per device keeps every device stylesheet inert
	 * (`media="not all"`) and relies on the selection script to activate the matching document's styles,
	 * viewport, and root attributes. The policy still treats imported
	 * code as untrusted: a script is kept only when its attributes are exactly one marker, its body is one of the
	 * accepted generated templates byte for byte, and the data embedded in it passes a strict allowlist. Anything
	 * else, including a near miss, is dropped like every other script.
	 *
	 * @param string $attributes Raw attribute string of the script tag.
	 * @param string $body       Script body.
	 */
	private static function is_generated_device_selection_script( string $attributes, string $body ): bool {
		$markers = preg_quote( Static_Site_Importer_Capture_Evidence::DEVICE_SELECTION, '/' ) . '|' . preg_quote( Static_Site_Importer_Capture_Evidence::DEVICE_BODY, '/' );
		if ( strlen( $body ) > 262144 || 1 !== preg_match( '/^\s+(' . $markers . ')(?:=(?:""|\'\'))?\s*$/', $attributes, $marker ) ) {
			return false;
		}
		$open = '(function(){' . self::device_overlay_runtime();
		if ( Static_Site_Importer_Capture_Evidence::DEVICE_SELECTION === $marker[1] ) {
			foreach ( self::device_selection_tails() as $tail ) {
				$config = self::device_script_data( $body, $open . 'var c=', $tail );
				if ( null !== $config ) {
					return self::is_valid_device_config( $config );
				}
			}
			return false;
		}
		// The body tail embeds the default document key, which the roots data must declare.
		foreach ( self::device_body_tails() as list( $tail_start, $tail_end ) ) {
			if ( ! str_ends_with( $body, $tail_end ) ) {
				continue;
			}
			$head = substr( $body, 0, -strlen( $tail_end ) );
			if ( 1 !== preg_match( '/"([a-z][a-z0-9_-]{0,63})"$/', $head, $default ) ) {
				return false;
			}
			$roots = self::device_script_data( substr( $head, 0, -strlen( $default[0] ) ), $open . 'var roots=', $tail_start );
			return null !== $roots && isset( $roots[ $default[1] ] ) && self::is_valid_device_roots( $roots, null );
		}
		return false;
	}

	/**
	 * Decode the JSON object a generated script embeds between its fixed prefix and suffix.
	 *
	 * The producer escapes every `<` in the data as `\u003c`, so a literal `<` can only come from a forged
	 * script; rejecting it keeps sequences such as `<!--` or `</script` from changing where the browser ends
	 * the script relative to what was validated here.
	 *
	 * @return array<string,mixed>|null Null unless the whole middle section is one JSON object.
	 */
	private static function device_script_data( string $body, string $prefix, string $suffix ): ?array {
		if ( strlen( $body ) <= strlen( $prefix ) + strlen( $suffix ) || ! str_starts_with( $body, $prefix ) || ! str_ends_with( $body, $suffix ) ) {
			return null;
		}
		$json = substr( $body, strlen( $prefix ), -strlen( $suffix ) );
		if ( str_contains( $json, '<' ) ) {
			return null;
		}
		$data = json_decode( $json, true, 8 );
		return is_array( $data ) ? $data : null;
	}

	/** @param array<string,mixed> $config Data embedded in the selection script. */
	private static function is_valid_device_config( array $config ): bool {
		$selection = $config['selection'] ?? null;
		if ( array( 'roots', 'selection', 'viewports' ) !== self::sorted_keys( $config ) || ! is_array( $selection ) || ! self::keys_within( $selection, array( 'kind', 'id', 'rules', 'defaultDocument', 'documents', 'evidence' ) ) ) {
			return false;
		}
		$documents = $selection['documents'] ?? null;
		if ( 'device' !== ( $selection['kind'] ?? null ) || ! self::is_device_key( $selection['defaultDocument'] ?? null ) || ! self::is_bounded_list( $documents, 16 ) || ! in_array( $selection['defaultDocument'], $documents, true ) ) {
			return false;
		}
		foreach ( $documents as $key ) {
			if ( ! self::is_device_key( $key ) ) {
				return false;
			}
		}
		$field_limits = array(
			'id'       => 128,
			'evidence' => 4096,
		);
		foreach ( $field_limits as $field => $limit ) {
			if ( isset( $selection[ $field ] ) && ( ! is_string( $selection[ $field ] ) || strlen( $selection[ $field ] ) > $limit ) ) {
				return false;
			}
		}
		if ( ! self::is_bounded_list( $selection['rules'] ?? null, 32 ) ) {
			return false;
		}
		foreach ( $selection['rules'] as $rule ) {
			if ( ! is_array( $rule ) || ! self::keys_within( $rule, array( 'userAgent', 'flags', 'document' ) ) || ! self::is_safe_user_agent_pattern( $rule['userAgent'] ?? null )
				|| ( isset( $rule['flags'] ) && ( ! is_string( $rule['flags'] ) || 1 !== preg_match( '/^[im]*$/', $rule['flags'] ) ) )
				|| ! in_array( $rule['document'] ?? null, $documents, true ) ) {
				return false;
			}
		}
		$viewports = $config['viewports'];
		if ( ! is_array( $viewports ) || ! self::keys_within( $viewports, $documents ) ) {
			return false;
		}
		foreach ( $viewports as $viewport ) {
			// Only these names are ever passed to setAttribute() on the viewport <meta>.
			if ( ! is_array( $viewport ) || ! self::keys_within( $viewport, array( 'name', 'content', 'id' ) ) || ( isset( $viewport['name'] ) && 'viewport' !== $viewport['name'] )
				|| ! is_string( $viewport['content'] ?? null ) || strlen( $viewport['content'] ) > 512 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $viewport['content'] )
				|| ( isset( $viewport['id'] ) && ( ! is_string( $viewport['id'] ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9:._-]{0,127}$/', $viewport['id'] ) ) ) ) {
				return false;
			}
		}
		return self::is_valid_device_roots( $config['roots'], $documents );
	}

	/**
	 * Root attributes the overlay applies to <html> and <body>.
	 *
	 * @param mixed                  $roots     Decoded roots map.
	 * @param array<int,string>|null $documents Declared document keys, when known.
	 */
	private static function is_valid_device_roots( $roots, ?array $documents ): bool {
		if ( ! is_array( $roots ) || count( $roots ) > 16 ) {
			return false;
		}
		foreach ( $roots as $key => $targets ) {
			if ( ! self::is_device_key( (string) $key ) || ( null !== $documents && ! in_array( (string) $key, $documents, true ) ) || ! is_array( $targets ) || ! self::keys_within( $targets, array( 'html', 'body' ) ) ) {
				return false;
			}
			foreach ( $targets as $attributes ) {
				if ( ! is_array( $attributes ) || ! self::keys_within( $attributes, array( 'class', 'style', 'lang', 'dir' ) ) ) {
					return false;
				}
				foreach ( $attributes as $name => $value ) {
					$limit = 'style' === $name ? 8192 : ( 'class' === $name ? 2048 : 35 );
					if ( ! is_string( $value ) || strlen( $value ) > $limit || ( 'lang' === $name && 1 !== preg_match( '/^[A-Za-z0-9-]*$/', $value ) ) || ( 'dir' === $name && ! in_array( $value, array( '', 'ltr', 'rtl', 'auto' ), true ) ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/** The pattern is compiled with `new RegExp()` in the visitor's browser, so keep it small and non-backtracking-prone. */
	private static function is_safe_user_agent_pattern( $pattern ): bool {
		return is_string( $pattern ) && '' !== $pattern && strlen( $pattern ) <= 512 && 1 !== preg_match( '/\)\s*(?:[+*]|\{\d)|\\\\[1-9k]|\(\?[=!<]/', $pattern );
	}

	/** @param mixed $key Candidate document key. */
	private static function is_device_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $key );
	}

	/** @param mixed $items Candidate list. */
	private static function is_bounded_list( $items, int $max ): bool {
		return is_array( $items ) && array() !== $items && count( $items ) <= $max && array_keys( $items ) === range( 0, count( $items ) - 1 );
	}

	/** @param array<int|string,mixed> $map Map to check. @param array<int,string> $allowed Allowed keys. */
	private static function keys_within( array $map, array $allowed ): bool {
		return array() === array_diff( array_map( 'strval', array_keys( $map ) ), $allowed );
	}

	/** @param array<int|string,mixed> $map Map to inspect. @return array<int,string> */
	private static function sorted_keys( array $map ): array {
		$keys = array_map( 'strval', array_keys( $map ) );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * Template pieces of the generated device-selection scripts.
	 *
	 * This is the device-selection contract (docs/contracts/website-artifact-evidence.md, "Device selection
	 * scripts"): a producer emits these pieces byte for byte, naming attributes from
	 * {@see Static_Site_Importer_Capture_Evidence}. tests/fixtures/device-selection/index.html is a generated
	 * two-document page (tools/regenerate-device-selection-fixture.mjs) from the current producer form,
	 * tests/fixtures/device-selection-previous/ keeps the previous form, and the client-script policy smoke
	 * fails when either fixture's scripts differ from these pieces.
	 */
	private static function device_overlay_runtime(): string {
		return implode(
			"\n",
			array(
				'function overlayRoot(node,roots,kind,key){',
				'var selected=roots[key]&&roots[key][kind];if(!selected)return;',
				'var parser=document.createElement(\'div\');',
				'Object.keys(roots).forEach(function(id){var attrs=roots[id][kind];',
				'(attrs.class||\'\').split(/\\s+/).filter(Boolean).forEach(function(token){node.classList.remove(token);});',
				'parser.style.cssText=attrs.style||\'\';',
				'for(var i=0;i<parser.style.length;i++)node.style.removeProperty(parser.style.item(i));',
				'[\'lang\',\'dir\'].forEach(function(name){if(Object.prototype.hasOwnProperty.call(attrs,name))node.removeAttribute(name);});',
				'});',
				'(selected.class||\'\').split(/\\s+/).filter(Boolean).forEach(function(token){node.classList.add(token);});',
				'parser.style.cssText=selected.style||\'\';',
				'for(var i=0;i<parser.style.length;i++){var property=parser.style.item(i);node.style.setProperty(property,parser.style.getPropertyValue(property),parser.style.getPropertyPriority(property));}',
				'[\'lang\',\'dir\'].forEach(function(name){if(Object.prototype.hasOwnProperty.call(selected,name))node.setAttribute(name,selected[name]);});',
				'}',
			)
		);
	}

	/**
	 * The accepted selection-script bytes after the embedded config.
	 *
	 * Current form first: the activated copy replaces the inert stylesheet
	 * (`node.parentNode.replaceChild(copy,node)`). The previous form inserts it after the inert one
	 * (`node.after(copy)`); frozen captures still carry it, so it stays accepted until they are re-captured.
	 *
	 * @return array<int,string>
	 */
	private static function device_selection_tails(): array {
		$style = Static_Site_Importer_Capture_Evidence::DEVICE_STYLE;
		$head  = ',s=c.selection,ua=navigator.userAgent,key=s.defaultDocument;for(var i=0;i<s.rules.length;i++){var r=s.rules[i];if(new RegExp(r.userAgent,r.flags||\'\').test(ua)){key=r.document;break;}}var root=document.documentElement;root.setAttribute(\'' . Static_Site_Importer_Capture_Evidence::SELECTED_DOCUMENT . '\',key);var vp=c.viewports[key],meta=document.querySelector(\'meta[name="viewport"]\');meta.removeAttribute(\'content\');meta.removeAttribute(\'id\');if(vp){overlayRoot(root,c.roots,\'html\',key);Object.keys(vp).forEach(function(k){meta.setAttribute(k,vp[k]);});root.removeAttribute(\'' . Static_Site_Importer_Capture_Evidence::DOCUMENT_UNAVAILABLE . '\');}else{root.setAttribute(\'' . Static_Site_Importer_Capture_Evidence::DOCUMENT_UNAVAILABLE . '\',key);}var styles=document.querySelectorAll(\'[' . $style . ']\');for(var j=0;j<styles.length;j++){var node=styles[j];if(node.getAttribute(\'' . $style . '\').split(/\\s+/).indexOf(key)===-1)continue;var copy=node.cloneNode(true);copy.setAttribute(\'media\',node.getAttribute(\'' . Static_Site_Importer_Capture_Evidence::SOURCE_MEDIA . '\'));copy.removeAttribute(\'' . $style . '\');copy.setAttribute(\'blocking\',\'render\');';
		return array(
			$head . 'node.parentNode.replaceChild(copy,node);}})();',
			$head . 'node.after(copy);}})();',
		);
	}

	/**
	 * The accepted body-script bytes after the embedded roots, each split around the JSON-encoded default document key.
	 *
	 * Current form first: the script also applies per-device class tokens
	 * (`data-blocks-engine-capture-device-class`) after the per-device inline styles. The previous form, without
	 * that step, stays accepted for frozen captures.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function device_body_tails(): array {
		$document = Static_Site_Importer_Capture_Evidence::DEVICE_DOCUMENT;
		// Template bytes only: SSI never reads these attributes, so they are not capture-evidence names.
		$inline  = 'data-blocks-engine-capture-device-inline';
		$class   = 'data-blocks-engine-capture-device-class';
		$start   = ',key=document.documentElement.getAttribute(\'' . Static_Site_Importer_Capture_Evidence::SELECTED_DOCUMENT . '\');overlayRoot(document.body,roots,\'body\',key);document.addEventListener(\'DOMContentLoaded\',function(){var wrapper=document.querySelector(\'[' . $document . '="\'+key+\'"]\')||document.querySelector(\'[' . $document . '="\'+';
		$inlines = '+\'"]\');if(wrapper)overlayRoot(wrapper,roots,\'body\',key);document.querySelectorAll(\'[' . $inline . ']\').forEach(function(node){var styles=JSON.parse(node.getAttribute(\'' . $inline . '\'));if(Object.prototype.hasOwnProperty.call(styles,key))node.setAttribute(\'style\',styles[key]);});';
		$classes = 'document.querySelectorAll(\'[' . $class . ']\').forEach(function(node){var classes=JSON.parse(node.getAttribute(\'' . $class . '\')),tokens=function(value){return value.split(/\\s+/).filter(Boolean);};if(!Object.prototype.hasOwnProperty.call(classes,key))return;Object.keys(classes).forEach(function(id){tokens(classes[id]).forEach(function(token){node.classList.remove(token);});});tokens(classes[key]).forEach(function(token){node.classList.add(token);});});';
		$close   = '});})();';
		return array(
			array( $start, $inlines . $classes . $close ),
			array( $start, $inlines . $close ),
		);
	}

	/**
	 * Replace every `<script>` element in document order.
	 *
	 * Uses the Blocks Engine document scanner, so a script body of any size is
	 * found in one linear pass and scripts are counted exactly as the compiler
	 * counts them. The callback receives the element, its attribute text and
	 * its body, and returns the replacement.
	 *
	 * @param callable(array{0:string,1:string,2:string}):string $replace
	 */
	private static function replace_scripts( string $html, callable $replace ): string {
		$output = '';
		$cursor = 0;
		foreach ( HtmlTagScanner::scan( $html, 'script' ) as $script ) {
			$output .= substr( $html, $cursor, $script['offset'] - $cursor );
			$output .= $replace( array( substr( $html, $script['offset'], $script['end_offset'] - $script['offset'] ), $script['attributes'], $script['content'] ) );
			$cursor  = $script['end_offset'];
		}
		return $output . substr( $html, $cursor );
	}

	private static function attribute( string $attributes, string $name ): ?string {
		if ( ! preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $matches ) ) {
			return null;
		}
		if ( '' !== $matches[1] ) {
			return $matches[1];
		}
		if ( isset( $matches[2] ) && '' !== $matches[2] ) {
			return $matches[2];
		}
		return isset( $matches[3] ) ? $matches[3] : '';
	}

	/**
	 * Ids of body elements with no child element, no text and no media source, other than inputs, text areas, links and breaks.
	 *
	 * @return array<int,string>
	 */
	private static function empty_element_ids( string $html ): array {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$nodes = ( new DOMXPath( $dom ) )->query( '//body//*[@id][not(*)][normalize-space() = ""][not(@src or @srcset or @srcdoc or @poster or @data)][not(self::input or self::textarea or self::a or self::br or self::hr or self::wbr)]' );
		$ids   = array();
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			$id = $node instanceof DOMElement ? $node->getAttribute( 'id' ) : '';
			// Only plain ids: the ones selected_ids() can read, and safe in the report message.
			if ( 1 === preg_match( '/^[\w-]+$/', $id ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Ids a script selects: `getElementById()` arguments and `#id` parts of `querySelector()`, `querySelectorAll()`, `$()` and `jQuery()` selectors, outside block comments, whole-line comments and quoted attribute values.
	 *
	 * @return array<int,string>
	 */
	private static function selected_ids( string $script ): array {
		// Only comments that open a line: telling a later `//` from a URL in a string takes a JavaScript parser.
		$script = (string) preg_replace( array( '#/\*.*?\*/#s', '#^\s*//.*$#m' ), '', $script );
		preg_match_all( '/getElementById\(\s*([\'"`])([\w-]+)\1/', $script, $by_id );
		preg_match_all( '/(?:querySelector(?:All)?|(?<![\w$])\$|jQuery)\(\s*([\'"`])((?:(?!\1).)*)\1/', $script, $selectors );
		// `a[href="#top"]` selects the link, not #top. The quote may stay open: `'a[href="#' + id`.
		$selectors = (array) preg_replace( '/=(["\']).*?(?:\1|$)/', '', $selectors[2] );
		preg_match_all( '/#([\w-]+)/', implode( ' ', $selectors ), $in_selectors );
		return array_merge( $by_id[2], $in_selectors[1] );
	}

	private static function script_class( ?string $source, string $type, string $content ): string {
		if ( in_array( $type, array( 'application/json', 'application/ld+json', 'application/manifest+json' ), true ) || ( null !== $source && str_starts_with( strtolower( $source ), 'data:' ) ) ) {
			return 'data';
		}
		if ( 'module' === $type ) {
			return 'module';
		}
		if ( preg_match( '/(?:google-analytics|googletagmanager|gtag\s*\(|segment\.|mixpanel|hotjar|clarity|sentry|telemetry|analytics)/i', (string) $source . "\n" . $content ) ) {
			return 'telemetry';
		}
		if ( null === $source ) {
			return 'inline';
		}
		return preg_match( '#^(?:https?:)?//#i', $source ) ? 'remote' : 'local';
	}

	private static function file_row( string $path, array $file ): array {
		return array(
			'path'   => $path,
			'class'  => 'local',
			'type'   => 'asset',
			'sha256' => hash( 'sha256', self::file_content( $file ) ),
		);
	}

	/** @param array<string,mixed> $file */
	private static function is_reference_backed( array $file ): bool {
		return array_key_exists( 'payload_reference', $file ) || ( is_array( $file['payload'] ?? null ) && array_key_exists( 'reference', $file['payload'] ) );
	}

	/**
	 * Verified bytes behind a payload reference, or null when they cannot be read.
	 *
	 * @param array<string,mixed> $file           Artifact file.
	 * @param object|null         $payload_reader Payload reader.
	 */
	private static function referenced_content( array $file, ?object $payload_reader ): ?string {
		$reference = $file['payload_reference'] ?? ( is_array( $file['payload'] ?? null ) ? ( $file['payload']['reference'] ?? null ) : null );
		if ( ! is_array( $reference ) || ! is_string( $reference['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $reference['sha256'] ) || ! is_object( $payload_reader ) || ! is_callable( array( $payload_reader, 'read' ) ) ) {
			return null;
		}
		try {
			$bytes = $payload_reader->read( $reference );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_string( $bytes ) || ( isset( $reference['bytes'] ) && strlen( $bytes ) !== $reference['bytes'] ) || ! hash_equals( $reference['sha256'], hash( 'sha256', $bytes ) ) ) {
			return null;
		}
		return $bytes;
	}

	/**
	 * Publish filtered text as the file's only payload, replacing its reference.
	 *
	 * @param array<string,mixed> $file    Artifact file.
	 * @param string              $content Filtered bytes.
	 * @return array<string,mixed>
	 */
	private static function with_text_payload( array $file, string $content ): array {
		unset( $file['payload_reference'], $file['content_base64'], $file['encoding'], $file['binary'] );
		if ( is_array( $file['payload'] ?? null ) && array_key_exists( 'reference', $file['payload'] ) ) {
			unset( $file['payload'] );
		}
		$file['content'] = $content;
		if ( array_key_exists( 'bytes', $file ) ) {
			$file['bytes'] = strlen( $content );
		}
		return $file;
	}

	private static function file_content( array $file ): string {
		if ( isset( $file['content'] ) && is_scalar( $file['content'] ) ) {
			return (string) $file['content'];
		}
		if ( isset( $file['content_base64'] ) && is_scalar( $file['content_base64'] ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes declared artifact content before applying the script policy.
			$decoded = base64_decode( (string) $file['content_base64'], true );
			return false === $decoded ? '' : $decoded;
		}
		return '';
	}

	private static function with_file_content( array $file, string $content ): array {
		if ( array_key_exists( 'content_base64', $file ) && ! array_key_exists( 'content', $file ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Restores filtered declared artifact content to its original representation.
			$file['content_base64'] = base64_encode( $content );
			return $file;
		}
		$file['content'] = $content;
		unset( $file['content_base64'] );
		return $file;
	}

	private static function record( Static_Site_Importer_Client_Script_Policy_Report $report, string $disposition, array $row ): void {
		$report->record( $disposition, $row );
	}
}
