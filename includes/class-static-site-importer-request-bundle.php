<?php
/**
 * Request-bundle preparation for imports staged beside an explicit request.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

require_once __DIR__ . '/class-static-site-importer-box-tree-binding.php';
require_once __DIR__ . '/class-static-site-importer-deferred-media-stage.php';
require_once __DIR__ . '/class-static-site-importer-site-identity.php';

if ( ! class_exists( 'Static_Site_Importer_Client_Script_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-client-script-policy.php';
}

if ( ! class_exists( 'Static_Site_Importer_Embedded_Document' ) ) {
	require_once __DIR__ . '/class-static-site-importer-embedded-document.php';
}

/**
 * Resolves `request-bundle:` source references beside an import request and
 * projects the staged files as bounded, metadata-only payload references.
 */
final class Static_Site_Importer_Request_Bundle {

	/** Largest capture receipt read from a zip, matching the directory form. */
	private const CAPTURE_RECEIPT_MAX_BYTES = 32 * 1024 * 1024;

	/** Files that supply import data or define the source layout, even if declared as reports. */
	private const ESSENTIAL_REPORTS = array(
		'capture-receipt.json',
		'image-assets.json',
		'commerce-catalog.json',
		'content-index.json',
		'consent-banner.json',
		'_redirects',
		'.static-site-importer-source.json',
	);

	/** Resolve a request-bundled path without trusting a caller-supplied filesystem path. */
	public static function path( string $request_path, string $reference ) {
		$prefix = 'request-bundle:';
		if ( ! str_starts_with( $reference, $prefix ) ) {
			return null;
		}
		$relative = substr( $reference, strlen( $prefix ) );
		$base     = realpath( dirname( $request_path ) );
		if ( false === $base || '' === $relative || str_starts_with( $relative, '/' ) || str_starts_with( $relative, '\\' ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle reference must name a source beneath the request directory.' );
		}

		$cursor   = $base;
		$segments = preg_split( '#[\\\\/]#', $relative );
		foreach ( is_array( $segments ) ? $segments : array() as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle reference must not contain empty or traversal segments.' );
			}
			$cursor .= DIRECTORY_SEPARATOR . $segment;
			if ( is_link( $cursor ) ) {
				return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source and its parent directories must not be symlinks.' );
			}
		}

		$resolved = realpath( $cursor );
		if ( false === $resolved || ! str_starts_with( $resolved, $base . DIRECTORY_SEPARATOR ) || ! is_readable( $resolved ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source must be readable and beneath the request directory.' );
		}
		return $resolved;
	}

	/**
	 * Return the bounded compiler contract for verified request-bundle files.
	 *
	 * The byte budgets come in pairs, because the compiler treats the two kinds
	 * of source differently. `max_file_bytes` and `max_total_bytes` bound what
	 * it reads and rewrites. `max_media_file_bytes` and `max_media_total_bytes`
	 * bound the opaque binaries it only copies: Blocks Engine keeps those closed
	 * behind their payload reference and never opens them, so their bytes cannot
	 * cause the parse cost the first pair exists to bound.
	 *
	 * `max_report_file_bytes` and `max_report_total_bytes` bound the capture
	 * reports the source manifest declares: Blocks Engine hydrates those, so
	 * they stay bounded, but it converts none of them, so the budget sized for
	 * page source does not describe what they cost.
	 *
	 * Reports receive 4 MiB per captured HTML route document, with a 64 MiB
	 * baseline and a 128 MiB hard ceiling (also the compiler's hard ceiling).
	 * Their aggregate is checked separately from the fixed 32 MiB file ceiling;
	 * media retains a per-file ceiling that shrinks to its remaining budget.
	 */
	public static function limits( int $route_documents = 0 ): array {
		$limits = array(
			'max_files'                => 5000,
			'max_media_files'          => 20000,
			'max_file_bytes'           => 10485760,
			'max_media_file_bytes'     => 104857600,
			'max_report_file_bytes'    => 33554432,
			'max_total_bytes'          => 268435456,
			'max_media_total_bytes'    => 1073741824,
			'max_report_total_bytes'   => max( 67108864, min( 32, max( 0, $route_documents ) ) * 4194304 ),
			'generated_bytes_headroom' => 67108864,
			'compiler_max_total_bytes' => 335544320,
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_cli_request_bundle_limits', $limits ) : $limits;
	}

	/**
	 * Does the compiler read and rewrite this request-bundle source?
	 *
	 * This is the same boundary Blocks Engine draws in
	 * `ArtifactNormalizer::isReferenceBackedBinary()`, reusing the textual-path
	 * rule the zip intake already applies in `rest.php`. Every extension Blocks
	 * Engine parses is textual here too, so the two cannot disagree about which
	 * budget a file belongs to; `tests/smoke-cli-import-continuation.php`
	 * asserts that containment against the Blocks Engine constant.
	 */
	public static function is_read_source( string $relative ): bool {
		if ( Static_Site_Importer_Embedded_Document::is_isolated_path( $relative ) ) {
			return false;
		}
		return ! class_exists( 'Static_Site_Importer_Content_Policy' ) || Static_Site_Importer_Content_Policy::is_textual_path( $relative );
	}

	/**
	 * Normalize the capture reports a source manifest declares into a lookup set.
	 *
	 * `source.metadata.reports` is the declaration this plugin already honours
	 * in `static_site_importer_rest_source_file_path()`, where it keeps a report
	 * addressable at the artifact root instead of rehoming it under the website
	 * tree. Reusing it here means one declaration decides both where a report
	 * lives and which budget bounds it.
	 *
	 * @param array<mixed> $reports Declared report paths.
	 * @return array<string,true>
	 */
	public static function declared_reports( array $reports ): array {
		$declared = array();
		foreach ( $reports as $report ) {
			if ( ! is_string( $report ) || '' === $report || str_starts_with( str_replace( '\\', '/', $report ), '/' ) ) {
				continue;
			}
			$segments = array();
			foreach ( explode( '/', str_replace( '\\', '/', $report ) ) as $segment ) {
				if ( '' === $segment || '.' === $segment ) {
					continue;
				}
				if ( '..' === $segment ) {
					// Matches the safe-relative-path rule Blocks Engine applies to
					// the same declaration, so both sides classify a report alike.
					$segments = array();
					break;
				}
				$segments[] = $segment;
			}
			if ( ! empty( $segments ) ) {
				$declared[ implode( '/', $segments ) ] = true;
			}
		}
		return $declared;
	}

	/**
	 * Is this request-bundle source a capture report the manifest declares?
	 *
	 * The declaration, not the extension or the directory, decides: a JSON file
	 * of the same shape that no manifest declares stays page source.
	 *
	 * @param array<string,true> $reports Declared report lookup set.
	 */
	public static function is_declared_report( string $relative, array $reports ): bool {
		return isset( $reports[ $relative ] );
	}

	/**
	 * The per-file byte ceiling for one request-bundle source file.
	 *
	 * `max_file_bytes` protects parse/expansion cost: the compiler reads and
	 * rewrites textual sources (HTML it converts to blocks, CSS/SVG it may
	 * inline, JS/JSON/etc. it inspects for server-side code), so that cost
	 * scales with bytes and stays tightly bounded. An opaque binary the
	 * compiler only copies — an image, font, or a photo/video site's video or
	 * audio clip — carries none of that cost, so it gets a much wider ceiling.
	 * That wider ceiling is still bounded on two sides: a flat cap
	 * (`max_media_file_bytes`) and whatever remains of the media budget
	 * (`max_media_total_bytes`) at this point in the walk, so one large file can
	 * spend a large share of the run's budget but never exceed it.
	 *
	 * A declared capture report is read, so it is not media, but it is evidence
	 * about the capture rather than page source: Blocks Engine hydrates it and
	 * only ever decodes the few reports a projector names, converting none of
	 * them. Its fixed per-file ceiling is independent of the route-scaled
	 * aggregate, checked after counting the captured documents.
	 *
	 * @param array<string,true> $reports Declared report lookup set.
	 */
	public static function file_byte_limit( string $relative, array $limits, int $media_bytes_used, int $report_bytes_used = 0, array $reports = array() ): int {
		if ( ! self::is_read_source( $relative ) ) {
			return min( $limits['max_media_file_bytes'], max( 0, $limits['max_media_total_bytes'] - $media_bytes_used ) );
		}
		if ( self::is_declared_report( $relative, $reports ) ) {
			return $limits['max_report_file_bytes'];
		}
		return $limits['max_file_bytes'];
	}

	/**
	 * Reject an essential report or record why optional evidence was left out.
	 *
	 * @param string                            $path     Declared report path.
	 * @param int                               $bytes    Actual size in bytes.
	 * @param int                               $maximum  Report limit in bytes.
	 * @param array<string,array<string,mixed>> $findings Warnings keyed by omitted path.
	 */
	private static function oversized_report( string $path, int $bytes, int $maximum, array &$findings ): ?WP_Error {
		if ( in_array( basename( $path ), self::ESSENTIAL_REPORTS, true ) ) {
			return new WP_Error(
				'static_site_importer_cli_request_bundle_report_file_too_large',
				sprintf( 'The declared capture report %1$s exceeds the %2$s report limit.', $path, self::mib( $maximum ) )
			);
		}
		$findings[ $path ] = array(
			'code'     => 'static_site_importer_capture_report_skipped',
			'severity' => 'warning',
			'stage'    => 'bundle_intake',
			'path'     => $path,
			'metrics'  => array(
				'bytes'     => $bytes,
				'max_bytes' => $maximum,
			),
			'message'  => sprintf( 'Skipped the declared capture report %1$s (%2$d bytes): it exceeds the %3$s report limit (%4$d bytes).', $path, $bytes, self::mib( $maximum ), $maximum ),
		);
		return null;
	}

	/** Report aggregate refusals with the full declared total, never a file remainder. */
	public static function report_total_error( int $bytes, int $maximum ): WP_Error {
		return new WP_Error(
			'static_site_importer_cli_request_bundle_report_total_too_large',
			sprintf( 'Declared capture reports total %1$s (%2$d bytes), exceeding the %3$s aggregate report budget (%4$d bytes).', self::mib( $bytes ), $bytes, self::mib( $maximum ), $maximum )
		);
	}

	/** Format a byte count as whole or one-decimal MiB for an error message. */
	private static function mib( int $bytes ): string {
		$decimals = 0 === $bytes % 1048576 ? 0 : 1;
		return number_format( $bytes / 1048576, $decimals ) . ' MiB';
	}

	/**
	 * Address the bounded HTML assets Blocks Engine will expand into generated files.
	 *
	 * This reserves budget against what Blocks Engine actually emits, so it
	 * mirrors ArtifactNormalizer: an inline style needs CSS content and a CSS
	 * `type`, an inline script needs an executable `type` and its own body
	 * rather than a `src`, and expansions are content-addressed, so a body
	 * repeated across pages is one generated file. Each key names one file; the
	 * caller reserves a slot per distinct key.
	 *
	 * @return list<string>
	 */
	public static function inline_expansion_keys( string $path ): array {
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a verified, bounded CLI request-bundle file.
		if ( false === $content ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'The request-bundle HTML payload is unavailable.' );
		}
		return array_merge(
			self::inline_style_expansion_keys( $content, $path ),
			self::inline_script_expansion_keys( $content )
		);
	}

	/** Content address of one generated file, as Blocks Engine addresses it. */
	private static function inline_expansion_key( string $intent, string $type, string $body ): string {
		return hash( 'sha256', $intent . "\0" . $type . "\0" . str_replace( array( "\r\n", "\r" ), "\n", $body ) );
	}

	/**
	 * Address the inline stylesheets Blocks Engine will expand out of an HTML payload.
	 *
	 * @return list<string>
	 */
	private static function inline_style_expansion_keys( string $content, string $path ): array {
		$keys = array();
		foreach ( StyleTagScanner::scan( $content ) as $style ) {
			$css  = trim( (string) $style['content'] );
			$type = StyleTagScanner::attribute( (string) $style['attributes'], 'type' );
			if ( '' === $css || ! StyleTagScanner::isCssType( $type ) ) {
				continue;
			}
			$keys[] = self::inline_expansion_key( 'style', $type, $css );
		}

		// Spacing authored inline on <body> is carried as generated CSS: its own
		// file when the document has no inline stylesheet, otherwise merged into
		// the last one. Either way that file is specific to this page.
		if ( self::inline_body_spacing_present( $content ) ) {
			$keys[ max( 0, count( $keys ) - 1 ) ] = 'page-body-style:' . $path;
		}
		return array_values( $keys );
	}

	/** Does inline `<body>` spacing exist that Blocks Engine carries as generated CSS? */
	private static function inline_body_spacing_present( string $content ): bool {
		if ( 1 !== preg_match( '/<body\b[^>]*\sstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $content, $matches ) ) {
			return false;
		}
		$style = html_entity_decode( '' !== $matches[1] ? $matches[1] : ( $matches[2] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $style ) || preg_match( '/[{}<>]/', $style ) ) {
			return false;
		}
		foreach ( explode( ';', $style ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			if ( '' !== trim( $parts[1] ) && 1 === preg_match( '/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', strtolower( trim( $parts[0] ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Address the inline scripts Blocks Engine will expand out of an HTML payload.
	 *
	 * @return list<string>
	 */
	private static function inline_script_expansion_keys( string $content ): array {
		$keys = array();
		foreach ( HtmlTagScanner::scan( $content, 'script' ) as $script ) {
			$attributes = $script['attributes'];
			$body       = trim( $script['content'] );
			$type       = StyleTagScanner::attribute( $attributes, 'type' );
			if ( '' === $body
				|| '' !== StyleTagScanner::attribute( $attributes, 'src' )
				|| ! self::is_executable_script_type( $type ) ) {
				continue;
			}
			$keys[] = self::inline_expansion_key( 'behavior', $type, $body );
		}
		return $keys;
	}

	/** Does a `<script>`'s `type` mark a body Blocks Engine expands into a file? */
	private static function is_executable_script_type( string $type ): bool {
		$type = strtolower( trim( $type ) );
		return '' === $type || in_array( $type, array( 'module', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript' ), true );
	}

	/**
	 * Project a local source tree as metadata-only payload references.
	 *
	 * When `$report_root` is given (a capture directory whose website tree is
	 * `$directory`), declared reports are read from that root at their
	 * root-relative paths instead of from the website tree.
	 *
	 * @param array<mixed> $declared_reports Capture reports the source manifest declares.
	 */
	public static function files( string $directory, array $declared_reports = array(), string $report_root = '' ) {
		if ( ! is_dir( $directory ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A files request-bundle reference must resolve to a directory.' );
		}
		$queue_root     = is_file( $directory . '/media-queue.json' ) ? $directory : dirname( $directory );
		$deferred       = Static_Site_Importer_Deferred_Media_Stage::queue( $queue_root );
		$limits         = self::limits();
		$reports        = self::declared_reports( $declared_reports );
		$walk           = array( array( $directory, false ) );
		$website_prefix = '';
		if ( '' !== $report_root && $report_root !== $directory ) {
			$walk           = array( array( $directory, true ) );
			$website_root   = (string) realpath( $directory );
			$website_prefix = str_starts_with( $website_root, $report_root . DIRECTORY_SEPARATOR ) ? str_replace( DIRECTORY_SEPARATOR, '/', substr( $website_root, strlen( $report_root ) + 1 ) ) . '/' : '';
			foreach ( array_keys( $reports ) as $report_path ) {
				$candidate = $report_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $report_path );
				if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
					continue;
				}
				$real = realpath( $candidate );
				if ( is_link( $candidate ) || false === $real || ! is_file( $real ) || ! str_starts_with( $real, $report_root . DIRECTORY_SEPARATOR ) ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', sprintf( 'The capture report %s must be a regular file inside the capture.', $report_path ) );
				}
				$walk[] = array( $report_root, $report_path );
			}
		}
		$files           = array();
		$paths           = array();
		$rewrites        = array();
		$intake_findings = array();
		$total_bytes     = 0;
		$media_bytes     = 0;
		$report_bytes    = 0;
		$route_documents = 0;
		$generated_files = array();
		$media_files     = 0;
		try {
			$items = static function () use ( $walk ): Generator {
				foreach ( $walk as list( $root, $selection ) ) {
					if ( is_string( $selection ) ) {
						// One capture report, read from the capture root.
						yield array( new SplFileInfo( $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $selection ) ), $root, false );
						continue;
					}
					$iterator = new RecursiveIteratorIterator(
						new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
						RecursiveIteratorIterator::LEAVES_ONLY
					);
					foreach ( $iterator as $item ) {
						yield array( $item, $root, $selection );
					}
				}
			};
			foreach ( $items() as list( $item, $root, $reports_elsewhere ) ) {
				if ( $item->isLink() ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'Request-bundle source trees must not contain symlinks.' );
				}
				if ( ! $item->isFile() || ! $item->isReadable() ) {
					continue;
				}
				$absolute = $item->getRealPath();
				$relative = false !== $absolute ? str_replace( DIRECTORY_SEPARATOR, '/', substr( $absolute, strlen( $root ) + 1 ) ) : '';
				if ( isset( $deferred[ $relative ] ) || 'media-queue.json' === $relative ) {
					continue;
				}
				// Declared reports come from the capture root, never the website tree,
				// including a report that lives inside the website tree.
				if ( $reports_elsewhere && ( self::is_declared_report( $relative, $reports ) || self::is_declared_report( $website_prefix . $relative, $reports ) ) ) {
					continue;
				}
				if ( '' === $relative || ( function_exists( 'static_site_importer_rest_artifact_path' ) && '' === static_site_importer_rest_artifact_path( $relative ) ) ) {
					continue;
				}
				if ( function_exists( 'static_site_importer_rest_should_include_artifact_file' ) && ! static_site_importer_rest_should_include_artifact_file( $relative ) ) {
					continue;
				}
				// Static-content admission is decided once, where the artifact is
				// frozen (Static_Site_Importer_Content_Policy::admit_artifact()).
				$bytes           = $item->getSize();
				$read_source     = self::is_read_source( $relative );
				$report          = $read_source && self::is_declared_report( $relative, $reports );
				$file_byte_limit = self::file_byte_limit( $relative, $limits, $media_bytes, $report_bytes, $reports );
				if ( ! $read_source && $bytes > max( 0, $limits['max_media_total_bytes'] - $media_bytes ) ) {
					return new WP_Error(
						'static_site_importer_cli_request_bundle_media_total_too_large',
						sprintf( 'The request bundle\'s media passes the %s media budget at %s. Capture large media sets with a media queue and import them with `wp static-site-importer media`.', self::mib( $limits['max_media_total_bytes'] ), $relative )
					);
				}
				if ( $bytes > $file_byte_limit ) {
					if ( $report ) {
						$error = self::oversized_report( $relative, $bytes, $file_byte_limit, $intake_findings );
						if ( null !== $error ) {
							return $error;
						}
						continue;
					}
					// ssi-error-class: operational
					return new WP_Error(
						$read_source ? 'static_site_importer_cli_request_bundle_file_too_large' : 'static_site_importer_cli_request_bundle_media_file_too_large',
						sprintf(
							$read_source ? 'A request-bundle source file exceeds the %s compiler limit.' : 'A request-bundle media file exceeds the %s media limit.',
							self::mib( $file_byte_limit )
						)
					);
				}
				if ( $read_source && ! $report && $total_bytes + $bytes > $limits['max_total_bytes'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_total_too_large', 'Request-bundle source files exceed the 256 MiB aggregate compiler limit.' );
				}
				$is_html           = $read_source && ! $report && (bool) preg_match( '/\.html?$/i', $relative );
				$inline_expansions = $is_html ? array_diff_key( array_flip( self::inline_expansion_keys( $absolute ) ), $generated_files ) : array();

				$route_documents += $is_html ? 1 : 0;
				// Media the compiler never opens has its own file budget; the
				// file budget bounds what it parses.
				$media = ! $read_source && ! $report;
				if ( $media && $media_files + 1 > $limits['max_media_files'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_media_file_limit_exceeded', 'Request-bundle media files exceed the 20,000-file compiler media limit.' );
				}
				if ( ! $media && count( $files ) - $media_files + 1 + count( $generated_files ) + count( $inline_expansions ) > $limits['max_files'] ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_file_limit_exceeded', 'Request-bundle source files and reserved inline expansion files exceed the 5,000-file compiler limit.' );
				}
				$digest = hash_file( 'sha256', $absolute );
				if ( false === $digest ) {
					return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A request-bundle source file could not be verified.' );
				}
				$id           = 'request-bundle-file:' . rawurlencode( $relative );
				$paths[ $id ] = $absolute;
				$files[]      = array(
					'path'              => $relative,
					'payload_reference' => array(
						'schema' => 'blocks-engine/payload-reference/v1',
						'id'     => $id,
						'bytes'  => $bytes,
						'sha256' => $digest,
					),
				);
				if ( $deferred && $read_source && preg_match( '/\.html?$/i', $relative ) ) {
					$content = Static_Site_Importer_Deferred_Media_Stage::source_references( (string) file_get_contents( $absolute ), $deferred ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded document only; never media bytes.

					$files[ array_key_last( $files ) ] = array(
						'path'    => $relative,
						'content' => $content,
					);
					// Sidecars name documents by artifact path, under `website/`.
					$rewrites[ str_starts_with( $relative, 'website/' ) ? $relative : 'website/' . $relative ] = array( $digest, hash( 'sha256', $content ) );
				}
				if ( $report ) {
					$report_bytes += $bytes;
				} elseif ( $read_source ) {
					$total_bytes += $bytes;
				} else {
					$media_bytes += $bytes;
					++$media_files;
				}
				$generated_files += $inline_expansions;
			}
		} catch ( UnexpectedValueException | RuntimeException $error ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', $error->getMessage() );
		}
		if ( empty( $files ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'The request-bundle source tree contains no static files.' );
		}
		$limits = self::limits( $route_documents );
		if ( $report_bytes > $limits['max_report_total_bytes'] ) {
			return self::report_total_error( $report_bytes, $limits['max_report_total_bytes'] );
		}
		usort( $files, static fn( array $left, array $right ): int => strcmp( $left['path'], $right['path'] ) );
		$bundle = array(
			'files'           => $files,
			'intake_findings' => $intake_findings,
			'compiler_limits' => array(
				'max_files'              => count( $files ) - $media_files + count( $generated_files ),
				'max_media_files'        => max( 1, $media_files ),
				'max_file_bytes'         => $limits['max_file_bytes'],
				'max_total_bytes'        => min( $limits['compiler_max_total_bytes'], $limits['max_total_bytes'] + min( $limits['generated_bytes_headroom'], $limits['max_total_bytes'] ) ),
				'max_media_file_bytes'   => $limits['max_media_file_bytes'],
				'max_media_total_bytes'  => $limits['max_media_total_bytes'],
				'max_report_file_bytes'  => $limits['max_report_file_bytes'],
				'max_report_total_bytes' => $limits['max_report_total_bytes'],
			),
			'payload_reader'  => new class( $paths ) implements \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader {
				/** @param array<string,string> $paths */
				public function __construct( private array $paths ) {}
				public function read( array $reference ): string {
					$id   = (string) $reference['id'];
					$path = $this->paths[ $id ] ?? '';
					$real = '' !== $path && ! is_link( $path ) ? realpath( $path ) : false;
					$data = $path === $real ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a verified CLI request-bundle payload on demand.
					if ( false === $data ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'The request-bundle payload is unavailable.' );
					}
					return $data;
				}
			},
		);
		// Capture box-tree evidence follows the documents whose media links changed.
		$bundle['files'] = Static_Site_Importer_Box_Tree_Binding::carry( $files, $rewrites, $bundle['payload_reader'] );
		return $bundle;
	}

	/**
	 * Resolve a Blocks Engine capture directory to the website tree its receipt declares.
	 *
	 * A capture directory holds the raw capture bundle beside its portable
	 * `websiteRoot` export; only the export is an importable site. Any other
	 * directory is returned unchanged.
	 *
	 * @return string|WP_Error
	 */
	private static function capture_website_root( string $directory ) {
		$receipt = static_site_importer_cli_capture_receipt( $directory );
		if ( null === $receipt ) {
			return $directory;
		}
		$root     = $receipt['websiteRoot'] ?? 'website';
		$segments = is_string( $root ) ? explode( '/', $root ) : array( '' );
		$resolved = realpath( $directory . DIRECTORY_SEPARATOR . ( is_string( $root ) ? $root : '' ) );
		if ( array_intersect( $segments, array( '', '.', '..' ) ) || false === $resolved || ! str_starts_with( $resolved, $directory . DIRECTORY_SEPARATOR ) || ! is_dir( $resolved ) || is_link( $directory . DIRECTORY_SEPARATOR . $root ) ) {
			return new WP_Error( 'static_site_importer_cli_capture_website_root_invalid', 'The capture receipt must declare websiteRoot as a website directory inside the capture.' );
		}
		return $resolved;
	}

	/**
	 * The capture receipt at the root of a zip archive, or null.
	 *
	 * A zip whose root holds a `capture-receipt.json` with the capture
	 * receipt schema is a zipped Data Liberation capture root; any other zip
	 * is a plain website archive.
	 *
	 * @param ZipArchive $zip Open ZIP archive whose entry count has been checked.
	 * @return array<string,mixed>|null
	 */
	public static function capture_archive_receipt( ZipArchive $zip ): ?array {
		$stat = $zip->statName( 'capture-receipt.json' );
		$json = is_array( $stat ) && (int) $stat['size'] <= self::CAPTURE_RECEIPT_MAX_BYTES ? $zip->getFromName( 'capture-receipt.json' ) : false;
		return is_string( $json ) ? static_site_importer_cli_decode_capture_receipt( $json ) : null;
	}

	/**
	 * The entry document HTML of a capture directory.
	 *
	 * @param string              $directory Capture directory.
	 * @param array<string,mixed> $receipt   Its capture receipt.
	 * @return string Empty when the entry document cannot be read.
	 */
	private static function capture_entry_html( string $directory, array $receipt ): string {
		$root  = is_string( $receipt['websiteRoot'] ?? null ) ? trim( $receipt['websiteRoot'], '/' ) : 'website';
		$entry = Static_Site_Importer_Site_Identity::normalize_route_path( is_string( $receipt['entrypoint'] ?? null ) ? $receipt['entrypoint'] : $root . '/index.html' );
		if ( '' === $entry ) {
			return '';
		}
		$path = $directory . DIRECTORY_SEPARATOR . $entry;
		return is_file( $path ) && ! is_link( $path ) && filesize( $path ) <= self::CAPTURE_RECEIPT_MAX_BYTES ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a bounded operator-staged capture document.
	}

	/**
	 * Stage a zipped capture root as a capture directory.
	 *
	 * Extracts only what the directory form reads: the receipt, the entries
	 * under its `websiteRoot` and the reports it declares. Evidence trees
	 * beside them stay in the archive. Entries are bounded by the staged
	 * archive limits; an entry past a per-entry limit is left out, as zip
	 * intake skips it, and the total fails closed. The directory is removed
	 * when the process ends: the import retains every payload it reads.
	 *
	 * @param string                            $archive         Zip path.
	 * @param array<string,true>|null           $explicit_reports Override paths relative to the website tree.
	 * @param array<string,array<string,mixed>> $intake_findings Reports skipped before extraction.
	 * @return string|WP_Error|null The staged capture directory, or null for a non-capture source.
	 */
	private static function stage_capture_archive( string $archive, ?array $explicit_reports, array &$intake_findings ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive ) ) {
			return null;
		}
		if ( false === $zip->statName( 'capture-receipt.json' ) ) {
			$zip->close();
			return null;
		}
		if ( ! function_exists( 'static_site_importer_staged_archive_limits' ) ) {
			$zip->close();
			return new WP_Error( 'static_site_importer_zip_unavailable', 'ZIP archive extraction is unavailable on this server.' );
		}
		$limits      = static_site_importer_staged_archive_limits();
		$count_error = static_site_importer_archive_count_error( $zip, $limits['max_entries'] );
		if ( null !== $count_error ) {
			$zip->close();
			return $count_error;
		}
		$receipt = self::capture_archive_receipt( $zip );
		if ( null === $receipt ) {
			$zip->close();
			return null;
		}
		$root    = is_string( $receipt['websiteRoot'] ?? null ) ? trim( $receipt['websiteRoot'], '/' ) : 'website';
		$reports = self::declared_reports( is_array( $receipt['reports'] ?? null ) ? $receipt['reports'] : array() );
		$base    = tempnam( sys_get_temp_dir(), 'ssi-capture-zip-' );
		if ( false === $base || ! unlink( $base ) || ! mkdir( $base, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- CLI stages a private temp directory.
			$zip->close();
			return new WP_Error( 'static_site_importer_archive_tempfile_failed', 'The ZIP archive could not be staged for extraction.' );
		}
		$base = (string) realpath( $base );
		register_shutdown_function( array( self::class, 'remove_tree' ), $base );
		$total        = 0;
		$report_limit = self::limits()['max_report_file_bytes'];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) ) {
				continue;
			}
			$entry = (string) $stat['name'];
			if ( '' === $entry || str_ends_with( $entry, '/' ) || str_contains( $entry, '\\' ) || str_starts_with( $entry, '/' ) || array_intersect( explode( '/', $entry ), array( '', '.', '..' ) ) ) {
				continue;
			}
			$in_website = '' !== $root && str_starts_with( $entry, $root . '/' );
			$selected   = 'capture-receipt.json' === $entry || isset( $reports[ $entry ] ) || $in_website;
			$size       = (int) $stat['size'];
			$packed     = (int) $stat['comp_size'];
			// Caller declarations are relative to the website tree, unlike the receipt's.
			$report = null === $explicit_reports ? $entry : ( $in_website ? substr( $entry, strlen( $root ) + 1 ) : '' );
			if ( $selected && $size > $report_limit && self::is_declared_report( $report, $explicit_reports ?? $reports ) && self::is_read_source( $report ) ) {
				$error = self::oversized_report( $report, $size, $report_limit, $intake_findings );
				if ( null !== $error ) {
					$zip->close();
					return $error;
				}
				continue;
			}
			if ( ! $selected || $size > $limits['max_entry_uncompressed_bytes'] || ( 0 === $packed ? $size > 0 : $size / $packed > $limits['max_compression_ratio'] ) ) {
				continue;
			}
			$total += $size;
			if ( $total > $limits['max_total_uncompressed_bytes'] ) {
				$zip->close();
				return static_site_importer_rest_archive_limit_error( 'total_uncompressed_bytes_exceeded', $total, $limits['max_total_uncompressed_bytes'] );
			}
			$bytes = $zip->getFromIndex( $i );
			$path  = $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $entry );
			if ( false === $bytes || strlen( $bytes ) !== $size || ( ! is_dir( dirname( $path ) ) && ! mkdir( dirname( $path ), 0700, true ) ) || false === file_put_contents( $path, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI stages verified archive entries in its private temp directory.
				$zip->close();
				return new WP_Error( 'static_site_importer_archive_entry_read_failed', 'A ZIP archive entry could not be read.' );
			}
		}
		$zip->close();
		return $base;
	}

	/**
	 * Remove a staged directory tree.
	 *
	 * @param string $directory Directory this class staged.
	 */
	public static function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the CLI's own temp staging.
		}
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the CLI's own temp staging.
	}

	/**
	 * The capture-root-relative report paths a capture receipt declares.
	 *
	 * Returns null when the source is not a capture or its receipt declares
	 * no `reports`; otherwise the safe-relative paths, normalized by the same
	 * rules as a caller's `metadata.reports`.
	 *
	 * @param array<string,mixed>|null $receipt Capture receipt of a directory or ZIP.
	 * @return array<int,string>|null
	 */
	public static function capture_receipt_reports( ?array $receipt ): ?array {
		if ( ! is_array( $receipt['reports'] ?? null ) ) {
			return null;
		}
		return array_keys( self::declared_reports( $receipt['reports'] ) );
	}

	/**
	 * The http(s) URL a capture receipt records as its source, or ''.
	 *
	 * Captured pages keep links to their own site as absolute URLs; the
	 * compiler resolves those against this origin only when it knows it.
	 */
	private static function capture_receipt_source_url( string $directory ): string {
		$url   = static_site_importer_cli_capture_receipt( $directory )['source']['url'] ?? null;
		$parts = is_string( $url ) ? parse_url( $url ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- CLI helpers run without WordPress URL helpers.
		return is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) && '' !== (string) ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) ? $url : '';
	}

	/** Register the server-owned resolver for a source staged beside the explicit request. */
	public static function prepare( array $input, string $request_path ) {
		$source    = isset( $input['source'] ) && is_array( $input['source'] ) ? $input['source'] : array();
		$reference = (string) ( $source['ref'] ?? '' );
		if ( ! str_starts_with( $reference, 'request-bundle:' ) ) {
			return $input;
		}
		$type = (string) ( $source['type'] ?? '' );
		if ( ! in_array( $type, array( 'files', 'zip', 'figma' ), true ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_type_invalid', 'Request-bundle references support files, zip, and figma sources.' );
		}
		$resolved_path = self::path( $request_path, $reference );
		if ( is_wp_error( $resolved_path ) ) {
			return $resolved_path;
		}
		$metadata = isset( $source['metadata'] ) && is_array( $source['metadata'] ) ? $source['metadata'] : array();
		// A source that declares its capture receipt as a report is already the
		// staged artifact: the receipt sits beside the website tree, so its
		// `websiteRoot` describes the original capture, not this directory.
		$explicit_reports = isset( $metadata['reports'] ) ? self::declared_reports( is_array( $metadata['reports'] ) ? $metadata['reports'] : array() ) : null;
		$receipt_declared = isset( $explicit_reports['capture-receipt.json'] );
		$report_root      = '';
		$intake_findings  = array();
		// A zipped capture root imports exactly like the capture directory: it
		// is staged as one and resolved through the same capture path below.
		// A plain website zip stays a staged archive. The prepared request
		// keeps naming the zip, now as a `files` source, so a continuation
		// step that prepares it again in a fresh runtime stages its own copy.
		$staged_capture = in_array( $type, array( 'zip', 'files' ), true ) && ! $receipt_declared && is_file( $resolved_path ) ? self::stage_capture_archive( $resolved_path, $explicit_reports, $intake_findings ) : null;
		if ( is_wp_error( $staged_capture ) ) {
			return $staged_capture;
		}
		if ( null !== $staged_capture ) {
			$resolved_path           = $staged_capture;
			$type                    = 'files';
			$input['source']['type'] = 'files';
		}
		if ( 'files' === $type && is_dir( $resolved_path ) && ! $receipt_declared ) {
			$capture_root  = (string) realpath( $resolved_path );
			$resolved_path = self::capture_website_root( $resolved_path );
			if ( is_wp_error( $resolved_path ) ) {
				return $resolved_path;
			}
			// A raw capture directory names its evidence sidecars in the receipt;
			// a caller-declared `metadata.reports` always wins over it.
			$capture_reports = ! isset( $metadata['reports'] ) ? self::capture_receipt_reports( static_site_importer_cli_capture_receipt( $capture_root ) ) : null;
			if ( null !== $capture_reports ) {
				$metadata['reports'] = $capture_reports;
				$report_root         = $capture_root;
			}
			// The capture's source origin travels as artifact provenance; a
			// caller-declared one always wins over it.
			$capture_source_url = self::capture_receipt_source_url( $capture_root );
			if ( '' !== $capture_source_url && ! isset( $metadata['provenance']['source_url'] ) ) {
				$metadata['provenance'] = array( 'source_url' => $capture_source_url ) + ( isset( $metadata['provenance'] ) && is_array( $metadata['provenance'] ) ? $metadata['provenance'] : array() );
			}
		}
		if ( 'walled' === ( $input['client_script_policy'] ?? '' ) && ( $receipt_declared || ( isset( $capture_root ) && $resolved_path !== $capture_root ) ) ) {
			$input = Static_Site_Importer_Client_Script_Policy::force_inert( $input );
		}
		// The title the capture recorded names the site; a caller-declared one
		// always wins over it.
		if ( isset( $capture_root ) && empty( $input['site_title'] ) ) {
			$receipt    = static_site_importer_cli_capture_receipt( $capture_root );
			$site_title = is_string( $receipt['title'] ?? null ) ? Static_Site_Importer_Site_Identity::site_title_from_capture_title( trim( $receipt['title'] ), self::capture_entry_html( $capture_root, $receipt ) ) : '';
			if ( '' !== $site_title ) {
				$input['site_title'] = $site_title;
			}
		}
		$queue_root = isset( $capture_root ) ? $capture_root : dirname( $resolved_path );
		if ( 'files' === $type && Static_Site_Importer_Deferred_Media_Stage::queue( $queue_root ) ) {
			$input['source_metadata']['deferred_media'] = array( 'root' => $queue_root );
		}
		$bundle = 'files' === $type ? self::files( $resolved_path, isset( $metadata['reports'] ) && is_array( $metadata['reports'] ) ? $metadata['reports'] : array(), $report_root ) : null;
		if ( is_wp_error( $bundle ) ) {
			return $bundle;
		}
		if ( is_array( $bundle ) ) {
			$intake_findings += $bundle['intake_findings'];
			if ( '' !== $report_root ) {
				// Declare only the reports the capture actually holds.
				$metadata['reports'] = array_values( array_intersect( $metadata['reports'], array_column( $bundle['files'], 'path' ) ) );
			} elseif ( $intake_findings ) {
				// Preserve caller declarations except for the reports we skipped.
				$metadata['reports'] = array_values( array_filter( $metadata['reports'], static fn( $report ): bool => ! array_intersect_key( self::declared_reports( array( $report ) ), $intake_findings ) ) );
			}
		}
		if ( in_array( $type, array( 'zip', 'figma' ), true ) && ! is_file( $resolved_path ) ) {
			return new WP_Error( 'static_site_importer_cli_request_bundle_invalid', 'A zip or figma request-bundle reference must resolve to a regular file.' );
		}
		if ( function_exists( 'add_filter' ) ) {
			add_filter(
				'static_site_importer_resolve_source_reference',
				static function ( $resolved, string $candidate, string $candidate_type ) use ( $reference, $resolved_path, $type, $bundle, $metadata, $intake_findings ) {
					if ( null !== $resolved || $reference !== $candidate || $type !== $candidate_type ) {
						return $resolved;
					}
					if ( 'files' === $type ) {
						$metadata['compiler_limits'] = $bundle['compiler_limits'];
						return array(
							'source'         => array(
								'type'     => 'files',
								'files'    => $bundle['files'],
								'metadata' => $metadata,
							),
							'payload_reader' => $bundle['payload_reader'],
							'provenance'     => array( 'transport' => 'cli-request-bundle' ),
						) + ( $intake_findings ? array( 'intake_findings' => array_values( $intake_findings ) ) : array() );
					}
					if ( 'figma' === $type ) {
						return array(
							'source'     => array(
								'type'       => 'figma',
								'figma_file' => array(
									'name'        => basename( $resolved_path ),
									'staged_path' => $resolved_path,
								),
							),
							'provenance' => array( 'transport' => 'cli-request-bundle' ),
						);
					}
					return array(
						'source'     => array(
							'type' => 'zip',
							'zip'  => array(
								'name'        => basename( $resolved_path ),
								'staged_path' => $resolved_path,
							),
						),
						'provenance' => array( 'transport' => 'cli-request-bundle' ),
					);
				},
				10,
				3
			);
		}
		$input['_cli_request_bundle_dir'] = realpath( dirname( $request_path ) );
		return $input;
	}
}
