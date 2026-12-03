<?php
/**
 * Rewrites source route and link references in materialized content.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Internal_Link_Runtime' ) ) {
	require_once __DIR__ . '/class-static-site-importer-internal-link-runtime.php';
}

/** Resolves portable source links to final WordPress references in markup. */
final class Static_Site_Importer_Route_Link_Rewriter {
	private const PANEL_SNAPSHOTS  = array( 'data-blocks-engine-capture-dialog-panel-state', 'data-blocks-engine-capture-existing-panel' );
	private const PANEL_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
	// Blocks Engine generators whose blocks carry captured panels.
	public const PANEL_BLOCK_TYPES = array( 'authored-button', 'layout-shell', 'accessible-link' );
	private const ROUTE_PATTERNS   = array(
		'/(\b(?:href|action|data-[a-z0-9_-]*url)\s*=\s*["\'])([^"\']+)(["\'])/i',
		'/(\b(?:href|action|data-[a-z0-9_-]*url)\s*=\s*\\\\")([^"\\\\]*)(\\\\")/i',
		'/(\b(?:href|action|data-[a-z0-9_-]*url)\s*=\s*\\\\u0022)(.*?)(\\\\u0022)/i',
		'/(\b(?:href|action|data-[a-z0-9_-]*url)\s*=\s*\\\\u005cu0022)(.*?)(\\\\u005cu0022)/i',
		'/("(?:url|href|action)"\s*:\s*")((?:[^"\\\\]|\\\\.)*)(")/i',
		'/(\'(?:url|href|action)\'\s*:\s*\')([^\']+)(\')/i',
	);

	/**
	 * Rewrite portable identities in HTML attributes and serialized block attributes.
	 *
	 * @param string                 $content Document markup.
	 * @param array<string,string>   $routes Route references.
	 * @param array<int,string>|null $unresolved Unresolved targets.
	 * @param string                 $source_url Source origin URL.
	 * @param array<string,string>   $product_routes Canonical product references.
	 * @param string                 $document_path Current document path.
	 * @param array                  $anchors Anchor ids by target.
	 * @param array|null             $fragments Unresolved fragments.
	 * @param string[]               $panel_blocks Exact names of this import's Blocks Engine panel block types.
	 */
	public static function rewrite_route_references( string $content, array $routes, ?array &$unresolved = null, string $source_url = '', array $product_routes = array(), string $document_path = '/', array $anchors = array(), ?array &$fragments = null, array $panel_blocks = array() ): string {
		// The local reference for one decoded link value, or null to leave it as written.
		$resolve_route = static function ( string $value, string $attribute ) use ( $routes, &$unresolved, $source_url, $product_routes, $document_path, $anchors, &$fragments ): ?string {
			// Unlike href/action, data attributes may be flags or identifiers, not links.
			if ( preg_match( '/^data-[a-z0-9_-]*url\b/i', $attribute ) && ( is_numeric( $value ) || ! preg_match( '~^(?:[a-z][a-z0-9+.-]*:|[?#])|[/.]~i', $value ) ) ) {
				return null;
			}
			$is_local = (bool) preg_match( '~^[#?]~', $value );
			if ( '' === $value ) {
				return null;
			}
			if ( $is_local ) {
				$value = $document_path . $value;
			}
			if ( preg_match( '~^(?:[a-z][a-z0-9+.-]*:|//)~i', $value ) ) {
				if ( ! self::same_source_origin( $value, $source_url ) ) {
					return null;
				}
				$value = (string) preg_replace( '~^(?:https?:)?//[^/]+~i', '', $value );
			} elseif ( ! str_starts_with( $value, '/' ) ) {
				$value = rtrim( dirname( $document_path ), '/' ) . '/' . $value;
			}
			$suffix = '';
			if ( preg_match( '/^([^?#]*)(.*)$/', $value, $parts ) ) {
				$value  = $parts[1];
				$suffix = $parts[2];
			}
			$route = self::normalized_route_path( $value );
			// A route qualified by one query parameter (`/cart.php?product_id=7`) names its own target, which replaces the query.
			if ( str_starts_with( $suffix, '?' ) ) {
				parse_str( (string) wp_parse_url( $suffix, PHP_URL_QUERY ), $query );
				foreach ( $query as $name => $parameter ) {
					if ( is_string( $parameter ) && isset( $routes[ $route . '?' . $name . '=' . $parameter ] ) ) {
						return $is_local ? null : $routes[ $route . '?' . $name . '=' . $parameter ];
					}
				}
			}
			$target = $routes[ $route ] ?? self::scoped_product_reference( $route, $product_routes );
			if ( null !== $target ) {
				$fragment = rawurldecode( (string) ( wp_parse_url( $suffix )['fragment'] ?? '' ) );
				if ( is_array( $fragments ) && '' !== $fragment && 'top' !== $fragment && isset( $anchors[ $target ] ) && ! isset( $anchors[ $target ]['ids'][ $fragment ] ) ) {
					$fragments[] = array(
						'route'    => $anchors[ $target ]['route'],
						'fragment' => $fragment,
					);
				}
				return $is_local ? null : Static_Site_Importer_Internal_Link_Runtime::join_reference_suffix( $target, $suffix );
			}
			if ( '/search' === $route && function_exists( 'wc_get_page_id' ) ) {
				parse_str( ltrim( $suffix, '?' ), $query );
				return wp_make_link_relative( home_url( '/?s=' . rawurlencode( is_string( $query['q'] ?? null ) ? $query['q'] : '' ) . '&post_type=product' ) );
			}
			if ( is_array( $unresolved ) && self::is_document_route( $route ) ) {
				$unresolved[] = $route;
			}
			return null;
		};
		$replace       = static function ( array $matches ) use ( $resolve_route ): string {
			// A JSON string value, or markup embedded in one (`href=\"` / `href=\u0022`), is JSON-escaped:
			// `--` arrives as `\u002d\u002d`, `&` as `\u0026`.
			$is_json = (bool) preg_match( '/^"(?:url|href|action)"\s*:\s*"$|(?:\\\\"|\\\\u0022)$/i', $matches[1] );
			$value   = $is_json ? json_decode( '"' . $matches[2] . '"' ) : str_replace( '\\/', '/', (string) $matches[2] );
			if ( ! is_string( $value ) ) {
				return $matches[0];
			}
			$reference = $resolve_route( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ), $matches[1] );
			if ( null === $reference ) {
				return $matches[0];
			}
			if ( ! preg_match( '/^"(?:url|href|action)"/i', $matches[1] ) ) {
				// Every form but a plain JSON value is written into markup, possibly
				// JSON-escaped. The value was entity-decoded to resolve it, so a
				// quote or angle bracket must not end the attribute or tag it is
				// written back into. An apostrophe only ends a single-quoted
				// attribute; inside a `'url':'…'` script value it stays as written.
				$escape = array(
					'"' => '&quot;',
					'<' => '&lt;',
					'>' => '&gt;',
				);
				if ( "'" === $matches[3] && preg_match( '/^(?:href|action|data-)/i', $matches[1] ) ) {
					$escape["'"] = '&#039;';
				}
				$reference = strtr( $reference, $escape );
			}
			if ( $is_json ) {
				// Match serialize_block_attributes(), including comment-delimiter protection.
				$json      = (string) wp_json_encode( $reference, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				$reference = substr( str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json ), 1, -1 );
			}
			return $matches[1] . $reference . $matches[3];
		};
		$rewrite       = static function ( string $text ) use ( $replace ): string {
			foreach ( self::ROUTE_PATTERNS as $pattern ) {
				$text = preg_replace_callback( $pattern, $replace, $text ) ?? $text;
			}
			return $text;
		};

		$rewritten = $rewrite( $content );
		$edits     = self::panel_snapshot_edits( $content, $rewritten, $panel_blocks, $resolve_route );
		if ( array() === $edits ) {
			return $rewritten;
		}
		// The route patterns' output stays as it is; only the snapshot values of
		// blocks the patterns left untouched around them are written again.
		$pieces = array();
		$at     = 0;
		foreach ( $edits as list( $start, $length, $text ) ) {
			$pieces[] = substr( $rewritten, $at, $start - $at );
			$pieces[] = $text;
			$at       = $start + $length;
		}
		$pieces[] = substr( $rewritten, $at );
		unset( $rewritten, $edits );

		return implode( '', $pieces );
	}

	/**
	 * Captured dialog panels keep HTML snapshots as JSON in data attributes, once in
	 * the block comment and once on the saved tag, where the route patterns can only
	 * patch the escaped text. For each block of one of the given Blocks Engine panel
	 * types whose comment and saved markup hold the same valid snapshots, and whose
	 * bytes around those values the route patterns left unchanged, each value in the
	 * patterns' output is replaced with the snapshot rewritten from its decoded
	 * structure. Any other block keeps the patterns' output.
	 *
	 * @param string   $content Document markup.
	 * @param string   $rewritten The same markup after the route patterns.
	 * @param string[] $panel_blocks Exact names of the Blocks Engine panel block types.
	 * @param Closure  $resolve Link resolver: (decoded value, attribute name) => reference or null.
	 * @return array<int,array{int,int,string}> Replacements in the patterns' output, sorted by offset: offset, length, text.
	 */
	private static function panel_snapshot_edits( string $content, string $rewritten, array $panel_blocks, Closure $resolve ): array {
		if ( array() === $panel_blocks || ! class_exists( 'WP_Block_Processor' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! self::mentions_panel_snapshot( $content ) ) {
			return array();
		}
		$openers = '~<!--\s+wp:(?:' . implode( '|', array_map( static fn( string $name ): string => preg_quote( $name, '~' ), $panel_blocks ) ) . ')\s~';
		if ( ! preg_match( $openers, $content ) ) {
			return array();
		}
		// Blocks are paired in the order they close; the patterns never add or
		// remove a block delimiter of these types, or the pairing stops.
		$before = self::panel_slots( $content, $panel_blocks );
		$after  = self::panel_slots( $rewritten, $panel_blocks );
		$edits  = array();
		$sorted = true;
		$cache  = array();
		foreach ( $before as $slot ) {
			if ( ! $after->valid() ) {
				return array();
			}
			$other = $after->current();
			$after->next();
			if ( null === $slot || null === $other ) {
				continue;
			}
			foreach ( self::panel_slot_edits( $content, $slot, $rewritten, $other, $resolve, $cache ) as $edit ) {
				$sorted  = $sorted && ( array() === $edits || end( $edits )[0] < $edit[0] );
				$edits[] = $edit;
			}
		}
		if ( $after->valid() ) {
			return array();
		}
		if ( ! $sorted ) {
			usort( $edits, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		}

		return $edits;
	}

	/**
	 * Every block of the given types, in the order they close, with its span and the
	 * snapshot values in its comment and own saved markup, or null for a block whose
	 * snapshots cannot be read.
	 *
	 * @param string   $content Document markup.
	 * @param string[] $panel_blocks Exact block type names.
	 * @return Generator<int,array{type:string,start:int,end:int,values:array<int,array{int,int,string,bool}>}|null>
	 */
	private static function panel_slots( string $content, array $panel_blocks ): Generator {
		$blocks = new WP_Block_Processor( $content );
		/** @var array<int,array{type:string,start:int,end:int|null,opener:array{int,int},spans:list<array{int,int}>}|null> $open */
		$open = array();
		while ( true ) {
			$more  = $blocks->next_token();
			$depth = 0;
			$type  = null;
			$span  = $more ? $blocks->get_span() : null;
			if ( $more ) {
				if ( null === $span ) {
					continue;
				}
				$depth = $blocks->get_depth();
				if ( $blocks->is_html() ) {
					if ( isset( $open[ $depth - 2 ] ) ) {
						$open[ $depth - 2 ]['spans'][] = array( $span->start, $span->length );
					}
					continue;
				}
				$type = $blocks->get_delimiter_type();
				if ( WP_Block_Processor::CLOSER === $type && isset( $open[ $depth ] ) ) {
					$open[ $depth ]['end'] = $span->start + $span->length;
				}
				$depth = WP_Block_Processor::CLOSER === $type ? $depth : $depth - 1;
			}
			for ( $remaining = count( $open ); $remaining > $depth; --$remaining ) {
				$frame = array_pop( $open );
				if ( null !== $frame ) {
					yield self::panel_slot( $content, $frame );
				}
			}
			if ( ! $more ) {
				return;
			}
			if ( WP_Block_Processor::CLOSER === $type ) {
				continue;
			}
			$name = (string) $blocks->get_block_type();
			if ( ! in_array( $name, $panel_blocks, true ) ) {
				$open[] = null;
			} elseif ( WP_Block_Processor::VOID === $type ) {
				yield null;
			} else {
				$open[] = array(
					'type'   => $name,
					'start'  => $span->start,
					'end'    => null,
					'opener' => array( $span->start, $span->length ),
					'spans'  => array(),
				);
			}
		}
	}

	/**
	 * One block's snapshot values, comment copies flagged true, sorted by offset, or
	 * null when they cannot be read or the block is not closed.
	 *
	 * @param string $content Document markup.
	 * @param array  $frame Block frame from panel_slots().
	 * @return array{type:string,start:int,end:int,values:array<int,array{int,int,string,bool}>}|null
	 */
	private static function panel_slot( string $content, array $frame ): ?array {
		if ( null === $frame['end'] ) {
			return null;
		}
		list( $start, $length ) = $frame['opener'];
		$delimiter              = substr( $content, $start, $length );
		$open                   = strpos( $delimiter, '{' );
		$close                  = strrpos( $delimiter, '}' );
		if ( ! self::mentions_panel_snapshot( $delimiter ) || false === $open || false === $close || $close < $open ) {
			return null;
		}
		$comment = self::json_snapshot_values( substr( $delimiter, $open, $close - $open + 1 ), $start + $open );
		if ( null === $comment || array() === $comment ) {
			return null;
		}
		$values = array();
		foreach ( $comment as list( $at, $size, $value ) ) {
			$values[] = array( $at, $size, $value, true );
		}
		foreach ( $frame['spans'] as list( $at, $size ) ) {
			$markup = self::markup_snapshot_values( substr( $content, $at, $size ), $at );
			if ( null === $markup ) {
				return null;
			}
			foreach ( $markup as list( $value_at, $value_size, $value ) ) {
				$values[] = array( $value_at, $value_size, $value, false );
			}
		}
		usort( $values, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		return array(
			'type'   => $frame['type'],
			'start'  => $frame['start'],
			'end'    => $frame['end'],
			'values' => $values,
		);
	}

	/**
	 * Replacements in the route patterns' output for one panel block, or none when
	 * its snapshot copies are not all valid and identical, when the patterns changed
	 * any byte of the block outside those values, or when no link in them changes.
	 *
	 * @param string  $content Document markup.
	 * @param array   $before The block in the document, from panel_slot().
	 * @param string  $rewritten The route patterns' output.
	 * @param array   $after The same block in that output.
	 * @param Closure $resolve Link resolver.
	 * @param array   $cache Rewritten snapshots and value texts already written, by value.
	 * @return array<int,array{int,int,string}>
	 */
	private static function panel_slot_edits( string $content, array $before, string $rewritten, array $after, Closure $resolve, array &$cache ): array {
		if ( $before['type'] !== $after['type'] || count( $before['values'] ) !== count( $after['values'] ) ) {
			return array();
		}
		$from = $before['start'];
		$to   = $after['start'];
		foreach ( $before['values'] as $index => $value ) {
			$other = $after['values'][ $index ];
			if ( $value[3] !== $other[3] || $value[0] - $from !== $other[0] - $to || ! self::same_bytes( $content, $from, $rewritten, $to, $value[0] - $from ) ) {
				return array();
			}
			$from = $value[0] + $value[1];
			$to   = $other[0] + $other[1];
		}
		if ( $before['end'] - $from !== $after['end'] - $to || ! self::same_bytes( $content, $from, $rewritten, $to, $before['end'] - $from ) ) {
			return array();
		}
		$comment = array();
		$saved   = array();
		foreach ( $before['values'] as $value ) {
			if ( $value[3] ) {
				$comment[] = $value[2];
			} else {
				$saved[] = $value[2];
			}
		}
		sort( $comment );
		sort( $saved );
		if ( $comment !== $saved ) {
			return array();
		}
		$snapshots = array();
		foreach ( array_unique( $comment ) as $value ) {
			$snapshot = $cache[ 's' . $value ] ??= self::rewrite_snapshot( $value, $resolve );
			if ( null === $snapshot ) {
				return array();
			}
			$snapshots[ $value ] = $snapshot;
		}
		if ( array_keys( $snapshots ) === array_values( $snapshots ) ) {
			return array();
		}
		$edits = array();
		foreach ( $before['values'] as $index => list( $start, $length, $value, $in_comment ) ) {
			list( $at, $size ) = $after['values'][ $index ];
			$raw               = substr( $content, $start, $length );
			$editor            = str_contains( $raw, '\\\\' );
			$text              = $value === $snapshots[ $value ] ? $raw : ( $cache[ ( $in_comment ? ( $editor ? 'e' : 'c' ) : 'm' ) . $value ] ??= ( $in_comment ? substr( self::block_attribute_json( (string) wp_json_encode( $snapshots[ $value ], self::PANEL_JSON_FLAGS ), $editor ), 1, -1 ) : self::escape_attribute( $snapshots[ $value ] ) ) );
			if ( substr( $rewritten, $at, $size ) !== $text ) {
				$edits[] = array( $at, $size, $text );
			}
		}

		return $edits;
	}

	/**
	 * Whether two strings hold the same bytes over a range, compared in slices.
	 *
	 * @param string $a First string.
	 * @param int    $a_at Offset in the first string.
	 * @param string $b Second string.
	 * @param int    $b_at Offset in the second string.
	 * @param int    $length Bytes to compare.
	 */
	private static function same_bytes( string $a, int $a_at, string $b, int $b_at, int $length ): bool {
		for ( $done = 0; $done < $length; $done += 65536 ) {
			$size = min( 65536, $length - $done );
			if ( substr( $a, $a_at + $done, $size ) !== substr( $b, $b_at + $done, $size ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Snapshot strings in block attribute JSON: values keyed by a snapshot name, and
	 * values of name/value entries naming one, with their raw offsets in the document.
	 * A snapshot name anywhere else, such as inside an HTML field, leaves the copies
	 * ambiguous. The scan is linear, without regular expressions.
	 *
	 * @param string $json Attribute JSON text.
	 * @param int    $base Offset of the JSON text in the document.
	 * @return array<int,array{int,int,string}>|null Offset, length and decoded value of each, or null for invalid or ambiguous JSON.
	 */
	private static function json_snapshot_values( string $json, int $base ): ?array {
		$values   = array();
		$mentions = array();
		/** @var list<array<string,mixed>|null> $stack */
		$stack  = array();
		$length = strlen( $json );
		$at     = 0;
		while ( $at < $length ) {
			$char = $json[ $at ];
			$top  = count( $stack ) - 1;
			if ( '"' === $char ) {
				$end = $at + 1;
				while ( true ) {
					$end += strcspn( $json, '"\\', $end );
					if ( $end >= $length ) {
						return null;
					}
					if ( '\\' !== $json[ $end ] ) {
						break;
					}
					$end += 2;
				}
				$token = substr( $json, $at, $end - $at + 1 );
				$start = $at;
				$at    = $end + 1;
				if ( $top < 0 ) {
					continue;
				}
				$string = json_decode( $token );
				if ( ! is_string( $string ) ) {
					return null;
				}
				$named = in_array( strtolower( $string ), self::PANEL_SNAPSHOTS, true );
				if ( ! is_array( $stack[ $top ] ) ) {
					if ( self::mentions_panel_snapshot( $string ) ) {
						return null;
					}
				} elseif ( null === $stack[ $top ]['key'] ) {
					$stack[ $top ]['key'] = $string;
					if ( ! $named && self::mentions_panel_snapshot( $string ) ) {
						return null;
					}
				} else {
					$stack[ $top ]['members'][ $stack[ $top ]['key'] ] = array( $base + $start + 1, strlen( $token ) - 2, $string );
					if ( ! ( $named && 'name' === $stack[ $top ]['key'] ) && self::mentions_panel_snapshot( $string ) ) {
						$mentions[] = $base + $start + 1;
					}
				}
				continue;
			}
			++$at;
			if ( '{' === $char || '[' === $char ) {
				$stack[] = '{' === $char ? array(
					'key'     => null,
					'members' => array(),
				) : null;
			} elseif ( '}' === $char || ']' === $char ) {
				$frame = array_pop( $stack );
				if ( is_array( $frame ) ) {
					foreach ( $frame['members'] as $key => $member ) {
						if ( in_array( strtolower( (string) $key ), self::PANEL_SNAPSHOTS, true ) ) {
							$values[] = $member;
						}
					}
					if ( isset( $frame['members']['name'], $frame['members']['value'] ) && in_array( strtolower( $frame['members']['name'][2] ), self::PANEL_SNAPSHOTS, true ) ) {
						$values[] = $frame['members']['value'];
					}
				}
			} elseif ( ',' === $char && $top >= 0 && is_array( $stack[ $top ] ) ) {
				$stack[ $top ]['key'] = null;
			}
		}
		usort( $values, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		return array() === $stack && array() === array_diff( $mentions, array_column( $values, 0 ) ) ? $values : null;
	}

	/**
	 * Snapshot attribute values on the tags of saved block markup, with the raw
	 * offsets of the quoted value bytes.
	 *
	 * @param string $html HTML fragment.
	 * @param int    $base Offset of the fragment in the document.
	 * @return array<int,array{int,int,string}>|null Offset, length and decoded value of each, or null when one cannot be read.
	 */
	private static function markup_snapshot_values( string $html, int $base ): ?array {
		if ( ! self::mentions_panel_snapshot( $html ) ) {
			return array();
		}
		$tags   = new class( $html ) extends WP_HTML_Tag_Processor {
			/** The span of an attribute as written, which set_attribute() records for replacement. */
			public function attribute_span( string $name ): ?array {
				if ( ! $this->set_attribute( $name, '' ) || ! isset( $this->lexical_updates[ $name ] ) ) {
					return null;
				}
				$span = array( $this->lexical_updates[ $name ]->start, $this->lexical_updates[ $name ]->length );
				unset( $this->lexical_updates[ $name ] );
				return $span;
			}
		};
		$values = array();
		while ( $tags->next_tag() ) {
			foreach ( $tags->get_attribute_names_with_prefix( 'data-blocks-engine-capture-' ) ?? array() as $name ) {
				if ( ! in_array( $name, self::PANEL_SNAPSHOTS, true ) ) {
					continue;
				}
				$span = $tags->attribute_span( $name );
				if ( null === $span ) {
					return null;
				}
				// Only the bytes between the quotes are replaced; `name = "…"` keeps its spacing.
				$written = substr( $html, $span[0], $span[1] );
				$equals  = strpos( $written, '=' );
				$quote   = false === $equals ? false : $equals + 1 + strspn( $written, " \t\n\r\f", $equals + 1 );
				if ( false === $quote || ! in_array( $written[ $quote ] ?? '', array( '"', "'" ), true ) || $written[ $quote ] !== $written[ $span[1] - 1 ] || $quote === $span[1] - 1 ) {
					return null;
				}
				$raw   = substr( $written, $quote + 1, $span[1] - $quote - 2 );
				$value = self::decode_escaped_attribute( $raw ) ?? $tags->get_attribute( $name );
				if ( ! is_string( $value ) ) {
					return null;
				}
				$values[] = array( $base + $span[0] + $quote + 1, strlen( $raw ), $value );
			}
		}

		return $values;
	}

	/**
	 * A quoted attribute value decoded without the HTML API when its only character
	 * references are the ones attribute escaping writes, which decode the same way
	 * there, or null when the HTML API has to read it.
	 *
	 * @param string $raw Attribute value bytes between the quotes.
	 */
	private static function decode_escaped_attribute( string $raw ): ?string {
		$references = array(
			'&quot;' => '"',
			'&apos;' => "'",
			'&#039;' => "'",
			'&#39;'  => "'",
			'&lt;'   => '<',
			'&gt;'   => '>',
			'&amp;'  => '&',
		);
		$counted    = 0;
		foreach ( array_keys( $references ) as $reference ) {
			$counted += substr_count( $raw, $reference );
		}
		if ( substr_count( $raw, '&' ) !== $counted || strlen( $raw ) !== strcspn( $raw, "\0\r" ) ) {
			return null;
		}

		return strtr( $raw, $references );
	}

	/**
	 * Whether text names a captured panel snapshot attribute.
	 *
	 * @param string $text Markup or attribute JSON.
	 */
	private static function mentions_panel_snapshot( string $text ): bool {
		foreach ( self::PANEL_SNAPSHOTS as $name ) {
			if ( str_contains( $text, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A snapshot with its links rewritten, encoded the way it was written. A snapshot
	 * is a JSON object holding captured HTML in an `html` string, which encodes back
	 * to the same bytes; anything else gives null.
	 *
	 * @param string  $value Snapshot JSON.
	 * @param Closure $resolve Link resolver.
	 * @return string|null The rewritten snapshot JSON, the given value when nothing changed, or null.
	 */
	private static function rewrite_snapshot( string $value, Closure $resolve ): ?string {
		$snapshot = json_decode( $value, false, 512, JSON_BIGINT_AS_STRING );
		$flags    = self::snapshot_json_flags( $value );
		if ( ! $snapshot instanceof stdClass || ! self::holds_html( $snapshot ) || wp_json_encode( $snapshot, $flags ) !== $value ) {
			return null;
		}
		$changed  = false;
		$failed   = false;
		$snapshot = self::rewrite_structure_links( $snapshot, $resolve, $changed, $failed );
		$json     = $changed ? wp_json_encode( $snapshot, $flags ) : $value;

		return $failed || ! is_string( $json ) ? null : $json;
	}

	/**
	 * JSON flags that write snapshot JSON in the style it was written: slashes and
	 * non-ASCII characters escaped or not.
	 *
	 * @param string $json Snapshot JSON.
	 */
	private static function snapshot_json_flags( string $json ): int {
		$flags = JSON_PRESERVE_ZERO_FRACTION;
		if ( ! str_contains( $json, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( 1 !== preg_match( '/\\\\u(?!00[0-7][0-9a-f])[0-9a-f]{4}/i', $json ) || 1 === preg_match( '/[\x80-\xff]/', $json ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		return $flags;
	}

	/**
	 * Whether a decoded snapshot holds captured HTML in an `html` string.
	 *
	 * @param mixed $node Decoded JSON value.
	 */
	private static function holds_html( $node ): bool {
		if ( $node instanceof stdClass && is_string( $node->html ?? null ) ) {
			return true;
		}
		foreach ( ( is_array( $node ) || $node instanceof stdClass ) ? (array) $node : array() as $item ) {
			if ( self::holds_html( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rewrite the link-bearing values of decoded snapshot JSON: name/value attribute
	 * entries and keyed attributes that name a link, `url` keys, links in HTML under
	 * `html`, and nested snapshots. Every other value stays as written.
	 *
	 * @param mixed   $node Decoded JSON value.
	 * @param Closure $resolve Link resolver.
	 * @param bool    $changed Set when a value changes.
	 * @param bool    $failed Set when a rewritten value cannot be written.
	 * @return mixed
	 */
	private static function rewrite_structure_links( $node, Closure $resolve, bool &$changed, bool &$failed ) {
		if ( is_array( $node ) ) {
			foreach ( $node as $index => $item ) {
				$node[ $index ] = self::rewrite_structure_links( $item, $resolve, $changed, $failed );
			}
			return $node;
		}
		if ( ! $node instanceof stdClass ) {
			return $node;
		}
		$entry = is_string( $node->name ?? null ) && is_string( $node->value ?? null );
		if ( $entry ) {
			$value = self::rewrite_attribute_value( $node->name, $node->value, $resolve, $failed );
			if ( null !== $value ) {
				$node->value = $value;
				$changed     = true;
			}
		}
		foreach ( get_object_vars( $node ) as $key => $value ) {
			$key = (string) $key;
			if ( $entry && ( 'name' === $key || 'value' === $key ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				if ( 'html' === $key ) {
					$value = self::rewrite_tag_links( $value, $resolve, $failed );
				} else {
					$value = self::rewrite_attribute_value( 0 === strcasecmp( $key, 'url' ) ? 'href' : $key, $value, $resolve, $failed );
				}
				if ( null !== $value ) {
					$node->$key = $value;
					$changed    = true;
				}
			} elseif ( is_array( $value ) || $value instanceof stdClass ) {
				$node->$key = self::rewrite_structure_links( $value, $resolve, $changed, $failed );
			}
		}
		return $node;
	}

	/**
	 * The rewritten value of one attribute inside a snapshot, or null when it stays
	 * as written. Only links and nested snapshots change.
	 *
	 * @param string  $name Attribute name.
	 * @param string  $value Decoded attribute value.
	 * @param Closure $resolve Link resolver.
	 * @param bool    $failed Set when a nested snapshot cannot be rewritten.
	 */
	private static function rewrite_attribute_value( string $name, string $value, Closure $resolve, bool &$failed ): ?string {
		if ( in_array( strtolower( $name ), self::PANEL_SNAPSHOTS, true ) ) {
			$snapshot = json_decode( $value, false, 512, JSON_BIGINT_AS_STRING );
			if ( ! is_array( $snapshot ) && ! $snapshot instanceof stdClass ) {
				return null;
			}
			$flags = self::snapshot_json_flags( $value );
			if ( wp_json_encode( $snapshot, $flags ) !== $value ) {
				$failed = true;
				return null;
			}
			$changed  = false;
			$snapshot = self::rewrite_structure_links( $snapshot, $resolve, $changed, $failed );
			$json     = $changed ? wp_json_encode( $snapshot, $flags ) : false;
			$failed   = $failed || ( $changed && ! is_string( $json ) );
			return is_string( $json ) ? $json : null;
		}
		$attribute = self::link_attribute( $name );
		if ( null === $attribute ) {
			return null;
		}
		$reference = self::local_reference( $resolve( $value, $attribute ) );
		return $reference === $value ? null : $reference;
	}

	/**
	 * The part of an attribute name the route patterns match as a link, which the
	 * resolver reads: href or action (also namespaced or prefixed, like xlink:href)
	 * and data-*url, or null for any other attribute.
	 *
	 * @param string $name Attribute name.
	 */
	private static function link_attribute( string $name ): ?string {
		return 1 === preg_match( '/(?:^|\W)(href|action|data-[a-z0-9_-]*url)$/i', $name, $match ) ? $match[1] : null;
	}

	/**
	 * Resolver output written inside a snapshot must stay on this site as a browser
	 * reads it, after removing tabs and newlines and trimming the ends: a
	 * root-relative path or a query, with no backslash in the path. The reference
	 * itself is written exactly as resolved.
	 *
	 * @param string|null $reference Resolved reference.
	 */
	private static function local_reference( ?string $reference ): ?string {
		if ( null === $reference ) {
			return null;
		}
		$read = trim( str_replace( array( "\t", "\n", "\r" ), '', $reference ), "\x00..\x20" );
		$path = (string) preg_replace( '/[?#].*$/s', '', $read );

		return str_starts_with( $read, '?' ) || ( str_starts_with( $path, '/' ) && ! str_starts_with( $path, '//' ) && ! str_contains( $path, '\\' ) ) ? $reference : null;
	}

	/**
	 * Double-quoted attribute value escaping, as the HTML API writes it.
	 *
	 * @param string $value Decoded value.
	 */
	private static function escape_attribute( string $value ): string {
		return strtr(
			$value,
			array(
				'<' => '&lt;',
				'>' => '&gt;',
				'&' => '&amp;',
				'"' => '&quot;',
				"'" => '&apos;',
			)
		);
	}

	/**
	 * Block-attribute JSON escaping, as Blocks Engine's BlockAttributes::escapeJson()
	 * writes it: serialize_block_attributes() plus escaped backslashes, or as the
	 * block editor writes it, without them.
	 *
	 * @param string $json JSON text.
	 * @param bool   $editor Whether to keep backslashes, as the block editor does.
	 */
	private static function block_attribute_json( string $json, bool $editor = false ): string {
		return strtr(
			$json,
			array(
				'\\\\' => $editor ? '\\\\' : '\\u005c',
				'--'   => '\\u002d\\u002d',
				'<'    => '\\u003c',
				'>'    => '\\u003e',
				'&'    => '\\u0026',
				'\\"'  => '\\u0022',
			)
		);
	}

	/**
	 * Rewrite link attributes and nested panel snapshots on every tag of an HTML
	 * fragment. Other attributes and text stay as written.
	 *
	 * @param string  $html HTML fragment.
	 * @param Closure $resolve Link resolver.
	 * @param bool    $failed Set when a rewritten value cannot be written.
	 * @return string|null Updated HTML, or null when nothing changed.
	 */
	private static function rewrite_tag_links( string $html, Closure $resolve, bool &$failed ): ?string {
		if ( ! str_contains( $html, '<' ) ) {
			return null;
		}
		$tags    = new class( $html ) extends WP_HTML_Tag_Processor {
			/** Replace a value with plain attribute escaping, where set_attribute() would apply esc_url(). */
			public function replace_value( string $name, string $escaped ): bool {
				$key = strtolower( $name );
				if ( ! $this->set_attribute( $name, '#' ) || ! isset( $this->lexical_updates[ $key ] ) ) {
					return false;
				}
				$this->lexical_updates[ $key ]->text = $name . '="' . $escaped . '"';
				return true;
			}
		};
		$changed = false;
		while ( $tags->next_tag() ) {
			foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$value = $tags->get_attribute( $name );
				$value = is_string( $value ) ? self::rewrite_attribute_value( $name, $value, $resolve, $failed ) : null;
				if ( null === $value ) {
					continue;
				}
				if ( ! $tags->replace_value( $name, self::escape_attribute( $value ) ) ) {
					$failed = true;
					continue;
				}
				$changed = true;
			}
		}

		return $changed ? $tags->get_updated_html() : null;
	}

	/**
	 * Match only a trailing canonical product path, using its own resource segment.
	 *
	 * @param string               $route Target path.
	 * @param array<string,string> $product_routes Canonical product references.
	 */
	public static function scoped_product_reference( string $route, array $product_routes ): ?string {
		foreach ( $product_routes as $product_route => $reference ) {
			$segments = explode( '/', trim( $product_route, '/' ) );
			if ( count( $segments ) >= 2 && str_ends_with( $route, '/' . implode( '/', array_slice( $segments, -2 ) ) ) ) {
				return $reference;
			}
		}
		return null;
	}

	/**
	 * Compare scheme, host and effective port; paths never establish origin.
	 *
	 * @param string $url Target URL.
	 * @param string $source_url Import source URL.
	 */
	public static function same_source_origin( string $url, string $source_url ): bool {
		$source = wp_parse_url( $source_url );
		$target = wp_parse_url( str_starts_with( $url, '//' ) ? ( $source['scheme'] ?? 'https' ) . ':' . $url : $url );
		if ( ! is_array( $source ) || ! is_array( $target ) || empty( $source['host'] ) || empty( $target['host'] ) ) {
			return false;
		}
		$port = static fn( array $parts ): int => (int) ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 ) );
		return strtolower( $source['host'] ) === strtolower( $target['host'] ) && ( $source['scheme'] ?? '' ) === ( $target['scheme'] ?? '' ) && $port( $source ) === $port( $target );
	}

	public static function is_document_route( string $route ): bool {
		if ( '' === $route || '/' === $route || str_starts_with( $route, '/?' ) ) {
			return false;
		}
		$leaf = basename( $route );
		return ! str_contains( $leaf, '.' ) || (bool) preg_match( '/\.html?$/i', $leaf );
	}

	/**
	 * Each catalog category's source route mapped to its seeded product category archive.
	 *
	 * @param array<int,array{path:array<int,string>,source_route:string}> $categories Content-index catalog categories.
	 * @return array<string,string> Normalized source route => relative term link.
	 */
	public static function product_category_routes( array $categories ): array {
		$routes = array();
		if ( ! class_exists( 'Static_Site_Importer_Woo_Product_Seeder' ) ) {
			return $routes;
		}
		foreach ( $categories as $category ) {
			$route   = self::normalized_route_path( $category['source_route'] );
			$term_id = '' === $route ? 0 : Static_Site_Importer_Woo_Product_Seeder::category_term_id( $category['path'] );
			$link    = $term_id > 0 ? get_term_link( $term_id, 'product_cat' ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}

	/**
	 * Brand listing routes mapped to their seeded `product_brand` archives.
	 *
	 * @param array<int,array{name:string,source_route:string}> $brands Declared brands.
	 * @return array<string,string>
	 */
	public static function product_brand_routes( array $brands ): array {
		$routes = array();
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return $routes;
		}
		foreach ( $brands as $brand ) {
			$route = self::normalized_route_path( $brand['source_route'] );
			$term  = '' === $route ? null : term_exists( $brand['name'], 'product_brand' );
			$link  = is_array( $term ) ? get_term_link( (int) $term['term_id'], 'product_brand' ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$routes[ $route ] = wp_make_link_relative( $link );
			}
		}
		return $routes;
	}

	/**
	 * Store page routes mapped to the destination store's cart and account pages.
	 *
	 * The conventional `/cart` and `/account` routes are always included; a
	 * producer adds its platform's own (BigCommerce `/cart.php`, for one).
	 *
	 * @param array<int,array{role:string,route:string}> $pages Declared store pages.
	 * @return array<string,string>
	 */
	public static function store_page_routes( array $pages ): array {
		$routes = array();
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return $routes;
		}
		$pages[] = array(
			'role'  => 'cart',
			'route' => '/cart',
		);
		$pages[] = array(
			'role'  => 'account',
			'route' => '/account',
		);
		foreach ( $pages as $page ) {
			if ( 'add_to_cart' === $page['role'] ) {
				continue;
			}
			$route = self::normalized_route_path( $page['route'] );
			$id    = (int) wc_get_page_id( 'account' === $page['role'] ? 'myaccount' : 'cart' );
			if ( '' !== $route && $id > 0 ) {
				$routes[ $route ] = wp_make_link_relative( (string) get_permalink( $id ) );
			}
		}
		return $routes;
	}

	/**
	 * Add-to-cart links that name a product by its source id
	 * (`/cart.php?product_id=7`) add the seeded product through the store's cart.
	 *
	 * @param array<int,array{role:string,route:string,product_parameter?:string}> $pages   Store pages from the content index.
	 * @param array<int,array<string,mixed>>                                         $reports Materialized entity reports.
	 * @return array<string,string> Query-qualified source routes to local add-to-cart links.
	 */
	public static function add_to_cart_routes( array $pages, array $reports ): array {
		$routes = array();
		$cart   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'cart' ) : 0;
		if ( $cart <= 0 ) {
			return $routes;
		}
		$products = array();
		foreach ( $reports as $report ) {
			foreach ( $report['products'] ?? array() as $product ) {
				if ( (int) ( $product['id'] ?? 0 ) > 0 && is_string( $product['source_id'] ?? null ) ) {
					$products[ $product['source_id'] ] = (int) $product['id'];
				}
			}
		}
		foreach ( $pages as $page ) {
			$route     = self::normalized_route_path( $page['route'] );
			$parameter = $page['product_parameter'] ?? '';
			if ( 'add_to_cart' !== $page['role'] || '' === $route || '' === $parameter ) {
				continue;
			}
			foreach ( $products as $source_id => $id ) {
				$routes[ $route . '?' . $parameter . '=' . $source_id ] = wp_make_link_relative( add_query_arg( 'add-to-cart', $id, (string) get_permalink( $cart ) ) );
			}
		}
		return $routes;
	}

	public static function normalized_route_path( string $path ): string {
		if ( '' === $path || ! str_starts_with( $path, '/' ) ) {
			return '';
		}
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $segments );
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$segments[] = $segment;
			}
		}
		$normalized = '/' . implode( '/', $segments );
		$normalized = preg_replace( '#/index\.html?$#i', '', $normalized ) ?? $normalized;
		$normalized = '' === $normalized ? '/' : $normalized;
		return '/' === $path ? '/' : $normalized;
	}
}
