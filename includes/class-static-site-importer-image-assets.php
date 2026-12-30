<?php
/**
 * Capture-owned resource identity at the importer boundary.
 *
 * The capture producer records images, fonts, documents and video under one
 * contract; this class keeps that single intake, identity and verification
 * path. Fonts stay theme-owned; eligible non-font resources become Media
 * Library attachments, while refused artwork retains its theme destination.
 *
 * @package StaticSiteImporter
 */
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Static_Site_Importer_Embedded_Document' ) ) {
	require_once __DIR__ . '/class-static-site-importer-embedded-document.php';
}

/** Carries verified capture records, not URL-shaped rendition guesses. */
final class Static_Site_Importer_Image_Assets {
	private const KINDS                  = array( 'image', 'font', 'document', 'video' );
	private const IMAGE_CONTENT_TYPES    = array( 'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'image/svg+xml' );
	private const FONT_CONTENT_TYPES     = array( 'font/woff2', 'font/woff', 'font/ttf', 'font/otf' );
	private const DOCUMENT_CONTENT_TYPES = array(
		'application/pdf',
		'application/zip',
		'application/gzip',
		'application/x-7z-compressed',
		'application/rtf',
		'text/plain',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
	);
	private const VIDEO_CONTENT_TYPES    = array( 'video/mp4', 'video/webm', 'video/ogg' );
	private const FONT_FACE_FIELDS       = array( 'family', 'weight', 'style', 'unicode_range', 'format' );

	/** Extract resource records, consuming only the dedicated image report. */
	public static function extract( array $artifact, ?object $reader = null ) {
		$records = null;
		$files   = array();
		foreach ( $artifact['files'] ?? array() as $file ) {
			$name = basename( (string) ( $file['path'] ?? '' ) );
			if ( ! in_array( $name, array( 'image-assets.json', 'capture-receipt.json' ), true ) ) {
				$files[] = $file;
				continue;
			}
			$bytes = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
			if ( $bytes instanceof WP_Error ) {
				return $bytes;
			}
			if ( ! is_string( $bytes ) || strlen( $bytes ) > 32 * 1024 * 1024 ) {
				return self::invalid( 'report_unreadable', (string) ( $file['path'] ?? '' ) );
			}
			$data = json_decode( $bytes, true );
			if ( ! is_array( $data ) ) {
				return self::invalid( 'report_not_json', (string) ( $file['path'] ?? '' ) );
			}
			if ( 'image-assets.json' === $name ) {
				if ( 1 !== ( $data['version'] ?? null ) || ! is_array( $data['images'] ?? null ) ) {
					return self::invalid( 'report_schema', (string) ( $file['path'] ?? '' ) );
				}
				$records = $data['images'];
			} else {
				// The receipt also owns route evidence used by compiler projectors.
				$files[] = $file;
				if ( null === $records ) {
					if ( 'blocks-engine-capture/capture-receipt/v1' !== ( $data['schema'] ?? null ) || ! is_array( $data['assets'] ?? null ) ) {
						return self::invalid( 'receipt_schema', (string) ( $file['path'] ?? '' ) );
					}
					$records = array_values( array_filter( $data['assets'], static fn( mixed $asset ): bool => is_array( $asset ) && array_key_exists( 'original', $asset ) ) );
				}
			}
		}
		$artifact['files'] = $files;
		if ( empty( $records ) ) {
			return array(
				'artifact' => $artifact,
				'records'  => array(),
			);
		}
		$mapped    = array();
		$aliases   = array();
		$by_hash   = array();
		$sanitized = array();
		foreach ( $files as $file ) {
			$reference = $file['payload_reference'] ?? $file['payload']['reference'] ?? null;
			$hash      = is_array( $reference ) ? ( $reference['sha256'] ?? '' ) : '';
			if ( '' === $hash ) {
				$bytes = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader );
				$hash  = is_string( $bytes ) ? hash( 'sha256', $bytes ) : '';
			}
			$by_hash[ $hash ][] = $file['path'];
			// Admission replaced this SVG with its inert sanitization. The capture
			// record names the source bytes; it now describes the sanitized ones.
			$source = $file['sanitized_from_sha256'] ?? null;
			if ( is_string( $source ) && $source !== $hash ) {
				$by_hash[ $source ][]       = $file['path'];
				$sanitized[ $file['path'] ] = $hash;
			}
		}
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				return self::invalid( 'record_invalid', $record, 'record' );
			}
			$field  = null;
			$detail = null;
			if ( ! self::record_is_valid( $record, $aliases, $field, $detail ) ) {
				return self::invalid( 'record_invalid', $record, $field, $detail );
			}
			foreach ( $record['source_urls'] as $url ) {
				$aliases[ $url ] = true;
			}
			$matches = $by_hash[ $record['original']['sha256'] ] ?? array();
			if ( isset( $record['path'] ) ) {
				// Receipt paths disambiguate distinct resources with equal bytes.
				$matches = array_values( array_filter( $matches, static fn( string $path ): bool => $path === $record['path'] || 'website/' . $record['path'] === $path || 'website/' . $path === $record['path'] ) );
			}
			if ( empty( $matches ) ) {
				return self::invalid( 'original_not_in_artifact', $record );
			}
			foreach ( $matches as $path ) {
				if ( isset( $mapped[ $path ] ) ) {
					return self::invalid( 'file_claimed_twice', $record + array( 'path' => $path ) );
				}
				$mapped[ $path ] = $record;
				if ( isset( $sanitized[ $path ] ) ) {
					$mapped[ $path ]['original']['sha256'] = $sanitized[ $path ];
				}
			}
		}
		$rewrites = array();
		foreach ( $artifact['files'] as &$file ) {
			if ( ! preg_match( '/\.html?$/i', $file['path'] ) || Static_Site_Importer_Embedded_Document::is_isolated_path( $file['path'] ) ) {
				continue;
			}
			$html = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader );
			if ( ! is_string( $html ) ) {
				return self::invalid( 'document_unreadable', (string) $file['path'] );
			}
			$tags = new WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
				$src           = (string) $tags->get_attribute( 'src' );
				$srcset        = (string) $tags->get_attribute( 'srcset' );
				$path          = self::reference_path( $src, $file['path'] );
				$candidates    = SrcsetParser::urls( $srcset );
				$same_resource = isset( $mapped[ $path ] );
				foreach ( $candidates as $candidate ) {
					$candidate_path = self::reference_path( $candidate, $file['path'] );
					$same_resource  = $same_resource && isset( $mapped[ $candidate_path ] ) && $mapped[ $candidate_path ]['original'] === $mapped[ $path ]['original'];
				}
				if ( ! $same_resource ) {
					continue;
				}
				if ( null !== $tags->get_attribute( 'width' ) || null !== $tags->get_attribute( 'height' ) ) {
					// Capture has exported the original; the destination owns responsive sizes.
					$tags->remove_attribute( 'srcset' );
					$tags->remove_attribute( 'sizes' );
				} elseif ( array_diff( $candidates, array( $src ) ) ) {
					// Descriptors can set intrinsic display size without HTML dimensions.
					// Bind every candidate through src without changing its descriptor.
					$tags->set_attribute( 'srcset', SrcsetParser::rewrite( $srcset, static fn(): string => $src ) );
				}
			}
			$updated = $tags->get_updated_html();
			if ( $updated !== $html ) {
				unset( $file['payload_reference'], $file['payload'], $file['content_base64'] );
				$file['content']           = $updated;
				$rewrites[ $file['path'] ] = array( hash( 'sha256', $html ), hash( 'sha256', $updated ) );
			}
		}
		unset( $file );
		if ( ! class_exists( 'Static_Site_Importer_Box_Tree_Binding' ) ) {
			require_once __DIR__ . '/class-static-site-importer-box-tree-binding.php';
		}
		// Keep capture box-tree evidence bound to the rewritten documents.
		$artifact['files'] = Static_Site_Importer_Box_Tree_Binding::carry( $artifact['files'], $rewrites, $reader );
		return array(
			'artifact' => $artifact,
			'records'  => $mapped,
		);
	}

	/** Validate a record, reporting the first refused field and any fixed diagnostic detail. */
	private static function record_is_valid( array $record, array $aliases, ?string &$field, ?string &$detail ): bool {
		$kind = self::kind( $record );
		if ( isset( $record['kind'] ) && ! in_array( $kind, self::KINDS, true ) ) {
			$field = 'kind';
			return false;
		}
		// Ownership is declared, never inferred: a font claiming the Media Library
		// (or an attachment-bound resource claiming theme ownership) is conflicting
		// evidence, and capture owns this decision.
		$owner = $record['destination_owner'] ?? ( 'font' === $kind ? 'theme' : 'media-library' );
		if ( self::destination_owner( $record ) !== $owner ) {
			$field = 'destination_owner';
			return false;
		}
		$original = $record['original'] ?? null;
		if ( ! is_array( $original ) ) {
			$field = 'original';
			return false;
		}
		$types = match ( $kind ) {
			'font'     => self::FONT_CONTENT_TYPES,
			'document' => self::DOCUMENT_CONTENT_TYPES,
			'video'    => self::VIDEO_CONTENT_TYPES,
			default    => self::IMAGE_CONTENT_TYPES,
		};
		if ( ! is_string( $original['source_url'] ?? null ) || ! filter_var( $original['source_url'], FILTER_VALIDATE_URL ) || ! preg_match( '#^https?://#', $original['source_url'] ) ) {
			$field = 'original_source_url';
			return false;
		}
		if ( ! is_string( $original['sha256'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/', $original['sha256'] ) ) {
			$field = 'original_sha256';
			return false;
		}
		if ( ! in_array( $original['content_type'] ?? null, $types, true ) ) {
			$field = 'original_content_type';
			return false;
		}
		if ( 'image' === $kind ) {
			foreach ( array( 'width', 'height' ) as $dimension ) {
				if ( ! is_int( $original[ $dimension ] ?? null ) || $original[ $dimension ] < 1 ) {
					$field = 'original_' . $dimension;
					return false;
				}
			}
			if ( ! is_bool( $original['alpha'] ?? null ) ) {
				$field = 'original_alpha';
				return false;
			}
		}
		if ( ! is_array( $record['source_urls'] ?? null ) || empty( $record['source_urls'] ) ) {
			$field = 'source_urls';
			return false;
		}
		if ( ! is_array( $record['references'] ?? null ) ) {
			$field = 'references';
			return false;
		}
		foreach ( $record['source_urls'] as $url ) {
			if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
				$field = 'source_urls';
				return false;
			}
			if ( isset( $aliases[ $url ] ) ) {
				$field  = 'source_urls';
				$detail = 'a source URL is already used by another record';
				return false;
			}
		}
		foreach ( $record['references'] as $reference ) {
			if ( ! is_array( $reference ) ) {
				$field = 'references';
				return false;
			}
			if ( ! in_array( $reference['kind'] ?? null, array( 'content', 'navigation', 'head', 'CSS' ), true ) ) {
				$field = 'reference_kind';
				return false;
			}
			foreach ( array( 'document_url', 'location' ) as $name ) {
				if ( ! is_string( $reference[ $name ] ?? null ) ) {
					$field = 'reference_' . $name;
					return false;
				}
			}
			if ( ! in_array( $reference['source_url'] ?? null, $record['source_urls'], true ) ) {
				$field = 'reference_source_url';
				return false;
			}
			// Font uses retain their declared @font-face descriptors.
			if ( isset( $reference['font_face'] ) ) {
				$face = $reference['font_face'];
				if ( ! is_array( $face ) || array_keys( $face ) !== array_filter( array_keys( $face ), static fn( string $name ): bool => in_array( $name, self::FONT_FACE_FIELDS, true ) ) ) {
					$field = 'reference_font_face';
					return false;
				}
				foreach ( self::FONT_FACE_FIELDS as $name ) {
					if ( isset( $face[ $name ] ) && ! is_string( $face[ $name ] ) ) {
						$field = 'reference_font_face_' . $name;
						return false;
					}
				}
			}
		}
		return true;
	}

	/** The capture-declared resource kind; records from before the contract defaulted to images. */
	public static function kind( array $record ): string {
		$kind = $record['kind'] ?? 'image';
		return in_array( $kind, self::KINDS, true ) ? $kind : 'image';
	}

	/** Fonts stay theme-owned design assets; every other recorded resource is attachment-bound. */
	public static function destination_owner( array $record ): string {
		return 'font' === self::kind( $record ) ? 'theme' : 'media-library';
	}

	/** Non-font resources follow plan consumers; fonts stay theme-owned. */
	public static function plan_destination( array $record, array $asset ): string {
		if ( 'font' === self::kind( $record ) ) {
			return 'theme';
		}
		foreach ( $asset['consumers'] ?? array() as $consumer ) {
			if ( 'block' === ( $consumer['kind'] ?? '' ) ) {
				return 'media_library';
			}
		}
		// The compiler proves a resource no plan member references; it has no
		// write. A resource the compiler refuses to carry has no plan row at
		// all, so nothing in the plan consumes it either.
		if ( array() === $asset || ( 'none' === ( $asset['destination'] ?? '' ) && empty( $asset['consumers'] ) ) ) {
			return 'none';
		}
		return 'theme';
	}

	/** Export-root-relative and document-relative references share one file key. */
	private static function reference_path( string $url, string $document ): string {
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$path = strtok( $url, '?#' );
			return ( str_starts_with( $document, 'website/' ) ? 'website/' : '' ) . ltrim( $path, '/' );
		}
		return \Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath::resolveRelativePath( $url, $document );
	}

	/** Verify capture integrity before writing, not destination eligibility (SVG dimensions only when inspectable). */
	public static function verify( string $file, array $record ): bool {
		$original = $record['original'];
		if ( hash_file( 'sha256', $file ) !== $original['sha256'] || filesize( $file ) < 1 ) {
			return false;
		}
		$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded staged capture bytes.
		if ( ! is_string( $bytes ) ) {
			return false;
		}
		if ( 'image' === self::kind( $record ) && 'image/svg+xml' !== $original['content_type'] ) {
			$size = wp_getimagesize( $file );
			return is_array( $size ) && $size[0] === $original['width'] && $size[1] === $original['height'] && ( $size['mime'] ?? '' ) === $original['content_type'] && ( ! $original['alpha'] || 'image/jpeg' !== $original['content_type'] );
		}
		return self::verify_bytes( $bytes, $record );
	}

	/** Verify digest and inspectable type/dimensions; SVG policy refusal is not an integrity fault. */
	public static function verify_bytes( string $bytes, array $record ): bool {
		$original = $record['original'];
		if ( '' === $bytes || ! hash_equals( $original['sha256'], hash( 'sha256', $bytes ) ) ) {
			return false;
		}
		if ( 'image' === self::kind( $record ) ) {
			if ( 'image/svg+xml' === $original['content_type'] ) {
				$svg = strlen( $bytes ) <= 2 * 1024 * 1024 ? \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\StandaloneSvgAsset::inspect( $bytes ) : array();
				// Unsupported artwork has no inspectable dimensions. Its digest still
				// proves capture identity; Media Library eligibility is separate.
				return 'supported' !== ( $svg['status'] ?? '' ) || ( ( $svg['width'] ?? null ) === $original['width'] && ( $svg['height'] ?? null ) === $original['height'] );
			}
			$size = self::raster_image_size( $bytes );
			return is_array( $size ) && $size[0] === $original['width'] && $size[1] === $original['height'] && $size['mime'] === $original['content_type'] && ( ! $original['alpha'] || 'image/jpeg' !== $original['content_type'] );
		}
		$sniffed = match ( self::kind( $record ) ) {
			'font'     => self::font_content_type( $bytes ),
			'document' => self::document_content_type( $bytes, (string) ( $original['source_url'] ?? '' ) ),
			'video'    => self::video_content_type( $bytes ),
			default    => null,
		};
		// Response headers and extensions are not evidence; the declared MIME must
		// match what the bytes themselves announce.
		return $sniffed === $original['content_type'];
	}

	/**
	 * Inspect raster image headers without decoding pixel data.
	 *
	 * @return array{0:int,1:int,2:int,3:string,mime:string,bits?:int,channels?:int}|false
	 */
	public static function raster_image_size( string $bytes ): array|false {
		return @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid captured image bytes fail inspection.
	}

	/** Refusal reason for intact recorded artwork, or null when attachment-eligible. */
	public static function media_library_unavailable_reason( string $file, array $record ): ?string {
		if ( 'image' !== self::kind( $record ) || 'image/svg+xml' !== $record['original']['content_type'] ) {
			return null;
		}
		if ( filesize( $file ) > 2 * 1024 * 1024 ) {
			return 'svg_size_limit_exceeded';
		}
		$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified staged capture bytes.
		$svg   = is_string( $bytes ) ? \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\StandaloneSvgAsset::inspect( $bytes ) : array( 'status' => 'invalid_svg' );
		return 'supported' === $svg['status'] ? null : $svg['status'];
	}

	/** First value unpacked from a fixed-width binary field, or -1 when unreadable. */
	private static function unpacked( string $format, string $bytes ): int {
		$values = unpack( $format, $bytes );
		return is_array( $values ) ? (int) $values[1] : -1;
	}

	/** Signature of WOFF/WOFF2/sfnt font bytes, mirroring the capture producer's verifier. */
	private static function font_content_type( string $bytes ): ?string {
		if ( strlen( $bytes ) < 12 ) {
			return null;
		}
		$tables = self::unpacked( 'n', substr( $bytes, 4, 2 ) );
		if ( strlen( $bytes ) >= 48 && self::unpacked( 'n', substr( $bytes, 12, 2 ) ) > 0 && strlen( $bytes ) === self::unpacked( 'N', substr( $bytes, 8, 4 ) ) ) {
			return 'wOF2' === substr( $bytes, 0, 4 ) ? 'font/woff2' : ( 'wOFF' === substr( $bytes, 0, 4 ) ? 'font/woff' : null );
		}
		if ( $tables > 0 && $tables <= 512 && strlen( $bytes ) >= 12 + $tables * 16 ) {
			if ( 'OTTO' === substr( $bytes, 0, 4 ) ) {
				return 'font/otf';
			}
			if ( 0x00010000 === self::unpacked( 'N', substr( $bytes, 0, 4 ) ) || 'true' === substr( $bytes, 0, 4 ) ) {
				return 'font/ttf';
			}
		}
		return null;
	}

	/** Signature of document and archive bytes; unknown downloads stay unresolved. */
	private static function document_content_type( string $bytes, string $source_url = '' ): ?string {
		if ( str_starts_with( $bytes, '%PDF-' ) && str_contains( substr( $bytes, -1024 ), '%%EOF' ) ) {
			return 'application/pdf';
		}
		if ( strlen( $bytes ) >= 22 && 0x04034b50 === self::unpacked( 'V', substr( $bytes, 0, 4 ) ) ) {
			// OOXML packages declare their document kind in the ZIP member inventory.
			if ( str_contains( $bytes, '[Content_Types].xml' ) ) {
				if ( str_contains( $bytes, 'word/document.xml' ) ) {
					return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
				}
				if ( str_contains( $bytes, 'xl/workbook.xml' ) ) {
					return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
				}
				if ( str_contains( $bytes, 'ppt/presentation.xml' ) ) {
					return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
				}
			}
			return 'application/zip';
		}
		if ( str_starts_with( $bytes, "\x1f\x8b" ) ) {
			return 'application/gzip';
		}
		if ( str_starts_with( $bytes, "\x37\x7a\xbc\xaf\x27\x1c" ) ) {
			return 'application/x-7z-compressed';
		}
		if ( str_starts_with( $bytes, '{\\rtf' ) ) {
			return 'application/rtf';
		}
		$path = (string) wp_parse_url( $source_url, PHP_URL_PATH );
		if ( preg_match( '/\\.(?:txt|csv)$/i', $path ) ) {
			$text = str_starts_with( $bytes, "\xef\xbb\xbf" ) ? substr( $bytes, 3 ) : $bytes;
			if ( '' !== $text && 1 === preg_match( '//u', $text ) && ! preg_match( '/[\\x00-\\x08\\x0b\\x0e-\\x1f]/', $text ) && ! preg_match( '/^\\s*<(?:!doctype\\s+html|html)(?:\\s|>)/i', $text ) ) {
				return 'text/plain';
			}
		}
		return null;
	}

	/** Signature of MP4/WebM/Theora bytes. */
	private static function video_content_type( string $bytes ): ?string {
		if ( strlen( $bytes ) >= 16 && 'ftyp' === substr( $bytes, 4, 4 ) ) {
			return 'video/mp4';
		}
		if ( strlen( $bytes ) >= 16 && 0x1a45dfa3 === self::unpacked( 'N', substr( $bytes, 0, 4 ) ) && str_contains( substr( $bytes, 0, 4096 ), 'webm' ) ) {
			return 'video/webm';
		}
		if ( strlen( $bytes ) >= 4 && 'OggS' === substr( $bytes, 0, 4 ) && str_contains( $bytes, 'theora' ) ) {
			return 'video/ogg';
		}
		return null;
	}

	/**
	 * A record is authoritative: never silently fall back to a rendition or placeholder.
	 * The error names why and, when there is one, which record or file failed.
	 */
	private static function invalid( string $reason, mixed $record = null, ?string $field = null, ?string $detail = null ): WP_Error {
		$data    = array( 'reason' => $reason );
		$message = 'Capture asset record failed (' . $reason;
		if ( null !== $field ) {
			$data['field'] = $field;
			$message      .= ': ' . $field;
		}
		if ( null !== $detail ) {
			$message .= ' — ' . $detail;
		}
		$message .= ')';
		if ( is_array( $record ) ) {
			$data['record'] = array_filter(
				array(
					'path'       => $record['path'] ?? null,
					'source_url' => $record['source_urls'][0] ?? null,
					'sha256'     => $record['original']['sha256'] ?? null,
				)
			);
		} elseif ( is_string( $record ) ) {
			$data['source_path'] = $record;
		}
		// The report is untrusted: only show path-shaped values, never URLs or query strings.
		$path = $data['record']['path'] ?? ( 'record_invalid' !== $reason ? ( $data['source_path'] ?? null ) : null );
		if ( is_string( $path ) && 1 === preg_match( '~\A/?(?!/)[\pL\pN_.% /-]+\z~u', $path ) ) {
			$message .= ' for ' . ( strlen( $path ) > 256 ? mb_strcut( $path, 0, 253, 'UTF-8' ) . '...' : $path );
		}
		return new WP_Error( 'image_resource_unresolved', $message . '.', $data );
	}
}
