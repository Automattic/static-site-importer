<?php
/**
 * Content-only boundary for untrusted website artifacts.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! class_exists( 'Static_Site_Importer_Runtime_Capabilities' ) ) {
	require_once __DIR__ . '/class-static-site-importer-runtime-capabilities.php';
	require_once __DIR__ . '/class-static-site-importer-url-fetcher.php';
}
if ( ! class_exists( 'Static_Site_Importer_Inert_Asset_Policy' ) ) {
	require_once __DIR__ . '/class-static-site-importer-inert-asset-policy.php';
}

/**
 * @phpstan-import-type Preview_Evidence from Static_Site_Importer_Theme_Screenshot
 */
final class Static_Site_Importer_Content_Policy {
	/** Files that can be copied from an untrusted static-site artifact. */
	private const STATIC_EXTENSIONS = array(
		'html',
		'htm',
		'css',
		'js',
		'mjs',
		'json',
		'webmanifest',
		'map',
		'xml',
		'txt',
		'md',
		'markdown',
		'svg',
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'avif',
		'ico',
		'cur',
		'bmp',
		'woff',
		'woff2',
		'ttf',
		'otf',
		'eot',
		'mp3',
		'mp4',
		'mov',
		'webm',
		'ogg',
		'wav',
		'pdf',
		'docx',
		'xlsx',
		'pptx',
		'zip',
		'gz',
		'tgz',
		'7z',
		'rtf',
	);

	/** Static formats treated as text during import. */
	private const TEXTUAL_EXTENSIONS = array( 'html', 'htm', 'css', 'js', 'mjs', 'json', 'webmanifest', 'map', 'xml', 'txt', 'md', 'markdown', 'svg' );

	/** Assets that a compiler may carry into a generated companion plugin. */
	private const COMPANION_ASSET_EXTENSIONS = array( 'js', 'mjs', 'css', 'json', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'cur', 'woff', 'woff2', 'ttf', 'otf', 'eot' );

	/**
	 * Root-level Netlify `_redirects` manifests are bounded import metadata, not pages.
	 *
	 * Rules are parsed and validated one line at a time, so the bound only caps
	 * memory: 2 MiB holds tens of thousands of rules (a 3000-tag blog is ~350 KB).
	 */
	public const REDIRECTS_MANIFEST_MAX_BYTES = 2097152;

	/** Portable extensions for downloaded assets whose URL paths carry no filename extension. */
	private const PORTABLE_CONTENT_TYPE_EXTENSIONS = array(
		'text/css'                    => 'css',
		'text/javascript'             => 'js',
		'application/javascript'      => 'js',
		'application/json'            => 'json',
		'application/manifest+json'   => 'json',
		'image/jpeg'                  => 'jpg',
		'image/png'                   => 'png',
		'image/gif'                   => 'gif',
		'image/webp'                  => 'webp',
		'image/avif'                  => 'avif',
		'image/svg+xml'               => 'svg',
		'image/bmp'                   => 'bmp',
		'image/x-icon'                => 'ico',
		'image/vnd.microsoft.icon'    => 'ico',
		'font/woff'                   => 'woff',
		'application/font-woff'       => 'woff',
		'font/woff2'                  => 'woff2',
		'font/ttf'                    => 'ttf',
		'font/otf'                    => 'otf',
		'video/mp4'                   => 'mp4',
		'video/quicktime'             => 'mov',
		'video/webm'                  => 'webm',
		'audio/mpeg'                  => 'mp3',
		'audio/ogg'                   => 'ogg',
		'audio/wav'                   => 'wav',
		'application/pdf'             => 'pdf',
		'application/zip'             => 'zip',
		'application/gzip'            => 'gz',
		'application/x-7z-compressed' => '7z',
		'application/rtf'             => 'rtf',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
	);

	/** Server-rendered page formats: a file with one of these extensions is a page, not an asset. */
	private const SERVER_PAGE_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'asp', 'aspx', 'jsp', 'jspx', 'cfm', 'cgi', 'shtml' );

	/** Document names a server answers a directory request with; at the site root they are the entrypoint. */
	private const ENTRY_DOCUMENT_NAMES = array( 'index', 'default', 'home' );

	/** Finding for a non-static asset left out of the import. */
	public const FILE_SKIPPED = 'static_site_importer_non_static_file_skipped';

	/** Finding for an SVG kept as inert artwork after its active content was removed. */
	public const SVG_SANITIZED = 'static_site_importer_svg_active_content_removed';

	/** Exclusion reason for a browser-rendered XML document. */
	public const ACTIVE_MARKUP = 'active_markup_document';

	/** Finding for a non-entry page left out of the import because it is not static content. */
	public const PAGE_DROPPED = 'static_site_importer_non_static_page_dropped';

	/** Exclusion reason for a page that only mounts a JavaScript app. */
	private const APP_SHELL = 'client_rendered_app_shell';

	/**
	 * Admit an untrusted website artifact: the one static-content decision.
	 *
	 * Every intake (REST files and archives, staged archives, CLI request
	 * bundles, provided artifacts) reaches this once, at the boundary where the
	 * artifact is frozen for compilation. A file that is not static content, or
	 * whose source carries server-side code, is left out:
	 *
	 * - an asset is skipped with a {@see FILE_SKIPPED} finding, so references to
	 *   it resolve like any other missing asset;
	 * - a non-entry page is dropped with a {@see PAGE_DROPPED} finding, and the
	 *   remaining pages import. A page that only mounts a JavaScript app is
	 *   not static content either: it has no page content until a browser
	 *   runs its scripts;
	 * - the entrypoint (the declared one, or a root index/default/home
	 *   document; only the HTML one when there is one) and the root
	 *   `_redirects` manifest fail closed, because the site cannot be
	 *   imported without them.
	 *
	 * Every file admitted here may be published on the site origin, so no
	 * admitted file is an active document: an SVG is replaced by its inert
	 * sanitization (reported with {@see SVG_SANITIZED} when anything active was
	 * removed) or skipped when it cannot be sanitized, and XML documents are
	 * skipped. This holds for inline, base64 and reference-backed files.
	 *
	 * @param array<string,mixed> $artifact            Website artifact.
	 * @param object|null         $payload_reader      Canonical source payload reader.
	 * @param callable|null       $retain_text_payload Optional freeze-boundary consumer of verified referenced bytes.
	 * @return array{artifact:array<string,mixed>,findings:array<int,array<string,mixed>>,preview_evidence:Preview_Evidence|null}|WP_Error
	 */
	public static function admit_artifact( array $artifact, ?object $payload_reader = null, ?callable $retain_text_payload = null ) {
		$files = $artifact['files'] ?? null;
		if ( ! is_array( $files ) ) {
			return new WP_Error( 'static_site_importer_artifact_files_invalid', 'Website artifacts must declare files as an array.' );
		}
		$entrypoint     = is_scalar( $artifact['entrypoint'] ?? null ) ? (string) $artifact['entrypoint'] : '';
		$paths          = array_map( static fn( mixed $file ): string => is_array( $file ) && is_scalar( $file['path'] ?? null ) ? (string) $file['path'] : '', $files );
		$has_html_home  = self::has_html_home( $paths );
		$has_html_entry = $has_html_home || ( self::is_html_path( $entrypoint ) && in_array( self::site_path( $entrypoint ), array_map( self::site_path( ... ), $paths ), true ) );

		$admitted         = array();
		$findings         = array();
		$preview_evidence = null;
		require_once __DIR__ . '/class-static-site-importer-theme-screenshot.php';
		$preview_path = Static_Site_Importer_Theme_Screenshot::source_path( $artifact );
		require_once __DIR__ . '/class-static-site-importer-compiler-limits.php';
		require_once __DIR__ . '/class-static-site-importer-request-bundle.php';
		$reports         = Static_Site_Importer_Request_Bundle::declared_reports( is_array( $artifact['reports'] ?? null ) ? $artifact['reports'] : array() );
		$route_documents = 0;
		$report_bytes    = 0;
		foreach ( $files as $file ) {
			$path = is_array( $file ) && is_scalar( $file['path'] ?? null ) ? (string) $file['path'] : '';
			if ( Static_Site_Importer_Request_Bundle::is_declared_report( $path, $reports ) ) {
				$report_bytes += max( 0, self::declared_bytes( $file ) ?? 0 );
			} elseif ( preg_match( '/\.html?$/i', $path ) ) {
				++$route_documents;
			}
		}
		$report_limits = Static_Site_Importer_Request_Bundle::limits( $route_documents );
		if ( $report_bytes > $report_limits['max_report_total_bytes'] ) {
			return Static_Site_Importer_Request_Bundle::report_total_error( $report_bytes, $report_limits['max_report_total_bytes'] );
		}
		// Carry the same report contract into normalization, including REST artifacts
		// whose caller did not supply CLI compiler limits. Preserve other budgets.
		$artifact['compiler_limits'] = array_merge(
			is_array( $artifact['compiler_limits'] ?? null ) ? $artifact['compiler_limits'] : array(),
			array(
				'max_report_file_bytes'  => $report_limits['max_report_file_bytes'],
				'max_report_total_bytes' => $report_limits['max_report_total_bytes'],
			)
		);
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) || ! isset( $file['path'] ) || ! is_scalar( $file['path'] ) ) {
				return new WP_Error( 'static_site_importer_artifact_file_invalid', 'Website artifacts must declare a path for every file.' );
			}
			$path   = (string) $file['path'];
			$format = self::source_format( $path );
			if ( null !== $format && ! self::has_server_page_extension( $path ) && ! Static_Site_Importer_Runtime_Capabilities::supports_source_format( $format ) ) {
				// Unsupported source twins are optional when HTML supplies the entry
				// document. An explicitly declared unsupported entry still fails.
				if ( self::fails_closed( $path, $entrypoint, $has_html_entry ) ) {
					return new WP_Error(
						'static_site_importer_source_format_unsupported',
						sprintf( 'The current runtime does not include the %s conversion capability required by %s.', $format, $path ),
						array(
							'path'   => $path,
							'format' => $format,
						)
					);
				}
				$findings[] = self::exclusion_finding( $path, 'unsupported_source_format' );
				continue;
			}
			$metrics   = array();
			$sanitized = null;
			$reason    = self::exclusion_reason( $file, $path, $payload_reader, $retain_text_payload, Static_Site_Importer_Request_Bundle::is_declared_report( $path, $reports ), $metrics, $sanitized );
			if ( $reason instanceof WP_Error ) {
				if ( $preview_path === $path && ! self::fails_closed( $path, $entrypoint, $has_html_home ) && in_array( $reason->get_error_code(), array( 'static_site_importer_payload_reader_missing', 'static_site_importer_payload_reference_unavailable' ), true ) ) {
					// Preserve the optional preview diagnostic without passing unchecked bytes downstream.
					$preview_evidence = Static_Site_Importer_Theme_Screenshot::unavailable_reference_evidence( $path );
					continue;
				}
				return $reason;
			}
			if ( '' === $reason ) {
				if ( null !== $sanitized ) {
					$file = $sanitized['file'];
					if ( $sanitized['removed'] ) {
						$findings[] = self::svg_sanitized_finding( $path );
					}
				}
				$admitted[] = $file;
				continue;
			}
			if ( self::fails_closed( $path, $entrypoint, $has_html_home ) && self::APP_SHELL === $reason ) {
				return new WP_Error(
					'static_site_importer_client_rendered_app_shell',
					sprintf( '%s only mounts a JavaScript app, so it has no page content until a browser runs its scripts. Send it as HTML that contains the page content: prerender it to static HTML, or write it as plain HTML.', $path ),
					array(
						'path'    => $path,
						'metrics' => $metrics,
					)
				);
			}
			if ( self::fails_closed( $path, $entrypoint, $has_html_home ) ) {
				return new WP_Error(
					'static_site_importer_executable_source_rejected',
					sprintf( 'Untrusted artifact file %s is not static content, and the site cannot be imported without it.', $path ),
					array(
						'path'        => $path,
						'reason_code' => $reason,
					)
				);
			}
			$findings[] = self::exclusion_finding( $path, $reason, $metrics );
		}
		$artifact['files'] = $admitted;

		return array(
			'artifact'         => $artifact,
			'findings'         => $findings,
			'preview_evidence' => $preview_evidence,
		);
	}

	/**
	 * Carry admission findings into import args, where Receipt_Projection::compose() reports them.
	 *
	 * @param array<string,mixed>            $args     Import args.
	 * @param array<int,array<string,mixed>> $findings Admission findings.
	 * @return array<string,mixed>
	 */
	public static function with_intake_findings( array $args, array $findings ): array {
		if ( array() === $findings ) {
			return $args;
		}
		$args['source_metadata']                    = is_array( $args['source_metadata'] ?? null ) ? $args['source_metadata'] : array();
		$args['source_metadata']['intake_findings'] = array_merge(
			is_array( $args['source_metadata']['intake_findings'] ?? null ) ? $args['source_metadata']['intake_findings'] : array(),
			$findings
		);

		return $args;
	}

	/**
	 * Whether the site root has an HTML home page (index, default or home).
	 *
	 * @param array<int|string,string> $paths Artifact paths.
	 */
	public static function has_html_home( array $paths ): bool {
		foreach ( $paths as $path ) {
			if ( self::is_html_path( $path ) && self::fails_closed( $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file that is not static content fails the whole import.
	 *
	 * Only the entrypoint and the root redirects manifest do: every other file
	 * is left out with a finding. A root `index.xml` feed or `index.php` beside
	 * an HTML home page only shares its name, so it is left out too.
	 *
	 * @param string $path          Artifact path.
	 * @param string $entrypoint    Declared artifact entrypoint, or '' when none is known yet.
	 * @param bool   $has_html_home Whether HTML supplies the home page (has_html_home()).
	 */
	public static function fails_closed( string $path, string $entrypoint = '', bool $has_html_home = false ): bool {
		if ( self::is_redirects_manifest_path( $path ) ) {
			return true;
		}
		$site_path = self::site_path( $path );
		if ( '' !== $entrypoint && self::site_path( $entrypoint ) === $site_path ) {
			return true;
		}
		if ( $has_html_home && ! self::is_html_path( $path ) ) {
			return false;
		}

		return ! str_contains( $site_path, '/' ) && in_array( strtolower( pathinfo( $site_path, PATHINFO_FILENAME ) ), self::ENTRY_DOCUMENT_NAMES, true );
	}

	/** Whether a path names an HTML document. */
	private static function is_html_path( string $path ): bool {
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'html', 'htm' ), true );
	}

	/**
	 * Why a file is left out of the import, or '' when it is admitted.
	 *
	 * Static file bytes are checked here; admitted referenced bytes go to the
	 * freeze-boundary consumer in the same read.
	 *
	 * @param array<string,mixed> $file                Artifact file.
	 * @param string              $path                Artifact path.
	 * @param object|null         $payload_reader      Canonical source payload reader.
	 * @param callable|null       $retain_text_payload Optional freeze-boundary consumer of verified referenced bytes.
	 * @param bool                $declared_report     Whether the artifact declares this path as a capture report.
	 * @param array<string,mixed> $metrics             Set to the measurements behind an app-shell exclusion.
	 * @param array|null          $sanitized           Set to the admitted SVG file carrying its sanitized bytes, and whether active content was removed.
	 * @return string|WP_Error
	 */
	private static function exclusion_reason( array $file, string $path, ?object $payload_reader, ?callable $retain_text_payload, bool $declared_report, array &$metrics, ?array &$sanitized = null ) {
		if ( ! self::is_static_path( $path ) ) {
			return 'non_static_extension';
		}
		$redirects = self::is_redirects_manifest_path( $path );
		if ( $redirects ) {
			$bytes = self::declared_bytes( $file );
			if ( null !== $bytes && $bytes > self::REDIRECTS_MANIFEST_MAX_BYTES ) {
				return new WP_Error(
					'static_site_importer_redirects_manifest_too_large',
					sprintf( 'Redirects manifest %1$s is %2$d bytes, exceeding the maximum of %3$d bytes.', $path, $bytes, self::REDIRECTS_MANIFEST_MAX_BYTES ),
					array(
						'path'        => $path,
						'reason_code' => 'redirects_manifest_too_large',
						'bytes'       => $bytes,
						'max_bytes'   => self::REDIRECTS_MANIFEST_MAX_BYTES,
					)
				);
			}
		}
		$content = self::file_bytes( $file, $payload_reader, $declared_report );
		if ( $content instanceof WP_Error ) {
			return $content;
		}
		if ( null === $content ) {
			return $redirects ? 'redirects_manifest_unreadable' : '';
		}
		if ( self::path_contains_server_code( $path, $content ) ) {
			return 'server_side_code';
		}
		if ( ! self::is_textual_path( $path ) ) {
			return self::retain_reference( $file, $content, $retain_text_payload );
		}
		if ( self::is_active_markup_path( $path ) ) {
			return self::ACTIVE_MARKUP;
		}
		if ( Static_Site_Importer_Svg_Sanitizer::is_svg( $path ) ) {
			$result = Static_Site_Importer_Svg_Sanitizer::inert_document( $content );
			if ( null === $result['svg'] ) {
				return $result['reason_code'];
			}
			if ( $result['changed'] ) {
				// Sanitized bytes replace the source inline: a payload
				// reference would still name the unsanitized bytes.
				$sanitized = array(
					'file'    => self::with_sanitized_content( $file, $content, $result['svg'] ),
					'removed' => true,
				);
				return '';
			}
		}
		// Measured with core's HTML API, like the server-code check above.
		if ( self::is_page_path( $path ) && class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$diagnostic = Static_Site_Importer_URL_Fetcher::html_source_diagnostic( $content );
			if ( 'error' === ( $diagnostic['severity'] ?? '' ) ) {
				$metrics = array_intersect_key( $diagnostic, array_flip( array( 'script_count', 'text_chars', 'markup_bytes', 'mount_id' ) ) );
				return self::APP_SHELL;
			}
		}
		return self::retain_reference( $file, $content, $retain_text_payload );
	}

	/**
	 * Retain verified bytes from the same read used to make the admission decision.
	 *
	 * @param array<string,mixed> $file           Artifact file.
	 * @param string              $content        Verified bytes.
	 * @param callable|null       $retain_payload Freeze-boundary consumer.
	 */
	private static function retain_reference( array $file, string $content, ?callable $retain_payload ): string|WP_Error {
		if ( null !== $retain_payload && ( isset( $file['payload_reference'] ) || isset( $file['payload']['reference'] ) ) ) {
			$retained = $retain_payload( $file, $content );
			if ( $retained instanceof WP_Error ) {
				return $retained;
			}
		}

		return '';
	}

	/**
	 * The finding for a file left out of the import.
	 *
	 * @param string $path   Artifact path.
	 * @param string $reason  Exclusion reason code.
	 * @param array  $metrics Measurements behind the exclusion, when it has any.
	 * @return array<string,mixed>
	 */
	private static function exclusion_finding( string $path, string $reason, array $metrics = array() ): array {
		$page    = self::is_page_path( $path );
		$details = array(
			'server_side_code'  => 'its source contains server-side code',
			self::APP_SHELL     => 'it only mounts a JavaScript app and has no page content until a browser runs its scripts',
			self::ACTIVE_MARKUP => 'a browser would open it as an active document',
			Static_Site_Importer_Svg_Sanitizer::UNSANITIZABLE => 'it could not be read as SVG artwork, so it could not be made inert',
			Static_Site_Importer_Svg_Sanitizer::UNAVAILABLE => 'the SVG sanitizer is not available in this runtime',
		);
		$detail  = $details[ $reason ] ?? 'it is not static content';
		$finding = array(
			'code'        => $page ? self::PAGE_DROPPED : self::FILE_SKIPPED,
			'type'        => 'static-site-importer',
			'severity'    => 'warning',
			'stage'       => 'content_policy',
			'source_path' => $path,
			'path'        => $path,
			'reason_code' => $reason,
			'message'     => $page
				? sprintf( 'Dropped page %1$s because %2$s; the remaining pages import.', $path, $detail )
				: sprintf( 'Skipped %1$s because %2$s, so references to it are unresolved.', $path, $detail ),
		);
		if ( array() !== $metrics ) {
			$finding['metrics'] = $metrics;
		}

		return $finding;
	}

	/**
	 * The finding for an SVG whose script or other active content was removed.
	 *
	 * @param string $path Artifact path.
	 * @return array<string,mixed>
	 */
	private static function svg_sanitized_finding( string $path ): array {
		return array(
			'code'        => self::SVG_SANITIZED,
			'type'        => 'static-site-importer',
			'severity'    => 'warning',
			'stage'       => 'content_policy',
			'source_path' => $path,
			'path'        => $path,
			'reason_code' => 'svg_active_content_removed',
			'message'     => sprintf( 'Removed script and other active content from %s; its artwork imports.', $path ),
		);
	}

	/**
	 * An admitted SVG file carrying sanitized bytes in its original encoding.
	 *
	 * A reference-backed file becomes inline text. The source digest stays on
	 * the file as `sanitized_from_sha256`, so capture records that identify the
	 * original bytes still find it.
	 *
	 * @param array<string,mixed> $file     Artifact file.
	 * @param string              $original Source bytes.
	 * @param string              $content  Sanitized bytes.
	 * @return array<string,mixed>
	 */
	private static function with_sanitized_content( array $file, string $original, string $content ): array {
		$base64 = ! isset( $file['content'] ) && isset( $file['content_base64'] );
		unset( $file['content'], $file['content_base64'], $file['payload_reference'] );
		if ( is_array( $file['payload'] ?? null ) && array_key_exists( 'reference', $file['payload'] ) ) {
			unset( $file['payload'] );
		}
		if ( $base64 ) {
			$file['content_base64'] = base64_encode( $content ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps the declared artifact encoding.
		} else {
			$file['content'] = $content;
			unset( $file['encoding'], $file['binary'] );
		}
		if ( array_key_exists( 'bytes', $file ) ) {
			$file['bytes'] = strlen( $content );
		}
		foreach ( array( 'sha256', 'hash' ) as $digest ) {
			if ( is_string( $file[ $digest ] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $file[ $digest ] ) ) {
				$file[ $digest ] = hash( 'sha256', $content );
			}
		}
		$file['sanitized_from_sha256'] = $file['sanitized_from_sha256'] ?? hash( 'sha256', $original );
		return $file;
	}

	/**
	 * Whether a path names a browser-rendered XML document.
	 *
	 * @param string $path Artifact path.
	 */
	public static function is_active_markup_path( string $path ): bool {
		return Static_Site_Importer_Inert_Asset_Policy::is_active_markup_path( $path );
	}

	/**
	 * Whether an artifact path names a page document rather than an asset.
	 *
	 * @param string $path Artifact path.
	 */
	private static function is_page_path( string $path ): bool {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return in_array( $extension, array( 'html', 'htm' ), true ) || in_array( $extension, self::SERVER_PAGE_EXTENSIONS, true );
	}

	/**
	 * An artifact path relative to the website root.
	 *
	 * @param string $path Artifact path.
	 */
	private static function site_path( string $path ): string {
		$normalized = ltrim( str_replace( '\\', '/', $path ), '/' );
		return str_starts_with( $normalized, 'website/' ) ? substr( $normalized, strlen( 'website/' ) ) : $normalized;
	}

	private static function source_format( string $path ): ?string {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return match ( $extension ) {
			'md', 'markdown' => 'markdown',
			'mdx'            => 'mdx',
			default          => null,
		};
	}

	public static function is_static_path( string $path ): bool {
		if ( self::is_redirects_manifest_path( $path ) ) {
			return true;
		}
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return in_array( $extension, self::STATIC_EXTENSIONS, true ) && ! self::has_server_page_extension( $path );
	}

	/**
	 * Whether any extension segment in a basename names a server page.
	 *
	 * @param string $path Artifact or companion asset path.
	 */
	private static function has_server_page_extension( string $path ): bool {
		$basename = basename( str_replace( '\\', '/', $path ) );
		$segments = explode( '.', strtolower( $basename ) );
		return array() !== array_intersect( array_slice( $segments, 1 ), self::SERVER_PAGE_EXTENSIONS );
	}

	public static function is_redirects_manifest_path( string $path ): bool {
		return '_redirects' === self::site_path( $path );
	}

	/**
	 * Infer a portable, import-safe extension for a downloaded asset whose URL
	 * path carries no filename extension, such as Google Fonts /css2 or CDN
	 * photo endpoints. Unknown or non-static content types return an empty
	 * string so the static-content boundary keeps rejecting them.
	 *
	 * @param string $content_type Fetched content type, optionally with parameters.
	 * @return string Portable extension with no leading dot, or '' when none applies.
	 */
	public static function portable_extension( string $content_type ): string {
		$normalized = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );
		$extension  = self::PORTABLE_CONTENT_TYPE_EXTENSIONS[ $normalized ] ?? '';
		return '' !== $extension && in_array( $extension, self::STATIC_EXTENSIONS, true ) ? $extension : '';
	}

	public static function is_textual_path( string $path ): bool {
		if ( self::is_redirects_manifest_path( $path ) ) {
			return true;
		}
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return '' !== $extension && in_array( $extension, self::TEXTUAL_EXTENSIONS, true );
	}

	public static function is_companion_asset_path( string $path ): bool {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		return in_array( $extension, self::COMPANION_ASSET_EXTENSIONS, true ) && ! self::has_server_page_extension( $path );
	}

	public static function contains_server_code( string $content ): bool {
		return preg_match( '/<\?(?:php|=|[[:space:]])/i', $content ) === 1;
	}

	/** Only HTML honors inert markup; opaque bytes are screened according to format. */
	public static function path_contains_server_code( string $path, string $content ): bool {
		if ( ! self::is_textual_path( $path ) ) {
			if ( 1 === preg_match( '/<\?php(?:[ \t\r\n]|\z)/i', $content ) || 1 === preg_match( '/\A[ \t\r\n]*+<\?(?:=|[ \t\r\n])/', $content ) ) {
				return true;
			}

			// Even a bounded, printable short tag can occur in compressed pixels.
			// Ignore that heuristic only when the image header agrees with the path.
			return 1 === preg_match( '/<\?(?:=|[ \t\r\n])[\t\r\n\x20-\x7e]{0,255}\?>/', $content )
				&& ! self::matches_raster_image_extension( $path, $content );
		}
		if ( ! self::contains_server_code( $content ) ) {
			return false;
		}
		if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'html', 'htm' ), true ) ) {
			return true;
		}
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return true;
		}

		// Preserve encoded examples when core decodes text nodes. This does not
		// change tag/comment boundaries, and raw-text bodies are never decoded.
		$tokens = new WP_HTML_Tag_Processor( str_replace( '&', '&amp;', $content ) );
		while ( $tokens->next_token() ) {
			$type = $tokens->get_token_type();
			// Core 7.1 exposes PHP-style instructions separately from bogus
			// comments. Their target is part of the original server-code opener.
			if ( '#processing-instruction' === $type && self::contains_server_code( '<?' . $tokens->get_tag() ) ) {
				return true;
			}
			if ( '#comment' === $type ) {
				// Only actual HTML comments are inert. PHP processing instructions
				// become bogus comments in HTML, but remain active source here.
				if ( in_array( $tokens->get_comment_type(), array( WP_HTML_Tag_Processor::COMMENT_AS_HTML_COMMENT, WP_HTML_Tag_Processor::COMMENT_AS_ABRUPTLY_CLOSED_COMMENT ), true ) ) {
					continue;
				}
				if ( self::contains_server_code( '<' . $tokens->get_full_comment_text() ) ) {
					return true;
				}
			}
			// Completed tag syntax (including attribute values) is inert. Core
			// exposes SCRIPT/STYLE and other raw-text bodies on the tag token,
			// so these must be scanned even though next_token skips their markup.
			if ( self::contains_server_code( $tokens->get_modifiable_text() ) ) {
				return true;
			}
		}
		// A marker in incomplete markup cannot establish an inert context.
		return $tokens->paused_at_incomplete_token();
	}

	/** Whether the raster header matches a supported non-server asset filename. */
	private static function matches_raster_image_extension( string $path, string $content ): bool {
		$expected = match ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png'         => 'image/png',
			'gif'         => 'image/gif',
			'webp'        => 'image/webp',
			'avif'        => 'image/avif',
			default       => null,
		};
		if ( null === $expected || self::has_server_page_extension( $path ) ) {
			return false;
		}
		require_once __DIR__ . '/class-static-site-importer-image-assets.php';
		$size = Static_Site_Importer_Image_Assets::raster_image_size( $content );
		return is_array( $size ) && $expected === $size['mime'] && $size[0] > 0 && $size[1] > 0;
	}

	/**
	 * Read a file's bytes, verifying a payload reference against its bounded size and digest.
	 *
	 * @param array<string,mixed> $file           Artifact file.
	 * @param object|null         $payload_reader Canonical source payload reader.
	 * @param bool                $declared_report Whether the artifact declares this path as a capture report.
	 * @return string|null|WP_Error Bytes, null when the file carries none, or the verification error.
	 */
	public static function file_bytes( array $file, ?object $payload_reader, bool $declared_report = false ) {
		if ( ! array_key_exists( 'payload_reference', $file ) && ! ( is_array( $file['payload'] ?? null ) && array_key_exists( 'reference', $file['payload'] ) ) ) {
			return self::file_content( $file );
		}
		require_once __DIR__ . '/class-static-site-importer-site-plan-persistence.php';
		require_once __DIR__ . '/class-static-site-importer-compiler-limits.php';
		$reference = Static_Site_Importer_Site_Plan_Persistence::payload_reference( $file );
		require_once __DIR__ . '/class-static-site-importer-request-bundle.php';
		$path    = (string) $file['path'];
		$maximum = match ( true ) {
			self::is_redirects_manifest_path( $path ) => self::REDIRECTS_MANIFEST_MAX_BYTES,
			$declared_report                        => Static_Site_Importer_Request_Bundle::limits()['max_report_file_bytes'],
			self::is_textual_path( $path )           => Static_Site_Importer_Compiler_Limits::resolve()['max_file_bytes'],
			default                                 => Static_Site_Importer_Request_Bundle::limits()['max_media_file_bytes'],
		};
		$data = array(
			'path'      => (string) $file['path'],
			'bytes'     => $reference['bytes'] ?? null,
			'max_bytes' => $maximum,
		);
		if ( ! Static_Site_Importer_Site_Plan_Persistence::valid_payload_reference( $reference ) || ! is_int( $reference['bytes'] ?? null ) ) {
			return new WP_Error( 'static_site_importer_payload_reference_invalid', 'Source payload references require a bounded byte count and SHA-256 digest.', $data );
		}
		if ( $reference['bytes'] > $maximum ) {
			return new WP_Error( 'static_site_importer_payload_file_too_large', sprintf( 'Source payload %1$s declares %2$d bytes, exceeding the maximum of %3$d bytes.', $file['path'], $reference['bytes'], $maximum ), $data );
		}
		return Static_Site_Importer_Site_Plan_Persistence::write_payload_bytes( $file, $payload_reader );
	}

	/** @param array<string,mixed> $file */
	private static function declared_bytes( array $file ): ?int {
		$content = self::file_content( $file );
		if ( null !== $content ) {
			return strlen( $content );
		}
		$reference = isset( $file['payload_reference'] ) && is_array( $file['payload_reference'] ) ? $file['payload_reference'] : null;
		if ( null === $reference || ! isset( $reference['bytes'] ) || ! is_numeric( $reference['bytes'] ) ) {
			return null;
		}

		return (int) $reference['bytes'];
	}

	/** @param array<string,mixed> $file */
	private static function file_content( array $file ): ?string {
		if ( isset( $file['content'] ) && is_scalar( $file['content'] ) ) {
			return (string) $file['content'];
		}
		if ( ! isset( $file['content_base64'] ) || ! is_scalar( $file['content_base64'] ) ) {
			return null;
		}
		$decoded = base64_decode( (string) $file['content_base64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Validates untrusted artifact bytes.
		return false === $decoded ? null : $decoded;
	}
}
