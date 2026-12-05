<?php
/**
 * Streaming SHA-256 of compact JSON.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hashes the JSON that wp_json_encode() would produce without building an
 * artifact-sized string. Small subtrees encode natively; larger ones stream
 * fragments into a buffer that is hashed and cleared at BUFFER_BYTES.
 */
final class Static_Site_Importer_Json_Hash {

	private const BUFFER_BYTES = 1048576;

	/** Largest subtree, counted recursively, that encodes in one native call. */
	private const NATIVE_NODES = 256;

	/** Worst-case escaped string and key bytes a native subtree may carry. */
	private const NATIVE_BYTES = 65536;

	/**
	 * @param array<mixed> $value     JSON value.
	 * @param int          $flags     json_encode() flags for scalars and keys.
	 * @param bool         $sort_keys Whether object keys hash in string order.
	 */
	public static function sha256( array $value, int $flags = 0, bool $sort_keys = false ): string {
		$context = hash_init( 'sha256' );
		$buffer  = '';
		self::append( $context, $buffer, $value, $flags, $sort_keys );
		hash_update( $context, $buffer );
		return hash_final( $context );
	}

	/**
	 * @param HashContext $context   Hash context.
	 * @param string   $buffer    Pending JSON bytes.
	 * @param mixed    $value     JSON value.
	 * @param int      $flags     json_encode() flags.
	 * @param bool     $sort_keys Whether object keys hash in string order.
	 */
	private static function append( $context, string &$buffer, mixed $value, int $flags, bool $sort_keys ): void {
		$native = is_array( $value ) ? self::native_subtree( $value, $flags, $sort_keys ) : self::encode( $value, $flags );
		if ( null !== $native ) {
			$buffer .= $native;
		} elseif ( array_is_list( $value ) ) {
			$buffer .= '[';
			foreach ( $value as $index => $item ) {
				if ( 0 !== $index ) {
					$buffer .= ',';
				}
				self::append( $context, $buffer, $item, $flags, $sort_keys );
			}
			$buffer .= ']';
		} else {
			if ( $sort_keys ) {
				ksort( $value, SORT_STRING );
			}
			$buffer .= '{';
			$first   = true;
			foreach ( $value as $key => $item ) {
				if ( ! $first ) {
					$buffer .= ',';
				}
				$first   = false;
				$buffer .= self::encode( (string) $key, $flags ) . ':';
				self::append( $context, $buffer, $item, $flags, $sort_keys );
			}
			$buffer .= '}';
		}
		if ( strlen( $buffer ) >= self::BUFFER_BYTES ) {
			hash_update( $context, $buffer );
			$buffer = '';
		}
	}

	/**
	 * A small subtree's JSON from one native call, byte-identical to the
	 * fragment path; null when the subtree must stream instead.
	 *
	 * @param array<mixed> $value Subtree.
	 */
	private static function native_subtree( array $value, int $flags, bool $sort_keys ): ?string {
		if ( count( $value, COUNT_RECURSIVE ) > self::NATIVE_NODES ) {
			return null;
		}
		$budget = self::NATIVE_BYTES;
		$value  = self::native_copy( $value, $sort_keys, $budget );
		if ( null === $value ) {
			return null;
		}
		$encoded = json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Equals wp_json_encode() on success; failures stream through encode().
		return false === $encoded ? null : $encoded;
	}

	/**
	 * The subtree as native encoding needs it: object keys in string order at
	 * every depth when sorting, lists in their order. Null when its strings
	 * exceed the byte budget, or when sorting turns an object into a list,
	 * which would encode as an array.
	 *
	 * @param array<mixed> $value     Subtree.
	 * @param bool         $sort_keys Whether object keys hash in string order.
	 * @param int          $budget    Remaining escaped-byte budget.
	 */
	private static function native_copy( array $value, bool $sort_keys, int &$budget ): ?array {
		if ( $sort_keys && ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
			if ( array_is_list( $value ) ) {
				return null;
			}
		}
		foreach ( $value as $key => $item ) {
			$budget -= 6 * ( strlen( (string) $key ) + ( is_string( $item ) ? strlen( $item ) : 0 ) );
			if ( $budget < 0 ) {
				return null;
			}
			if ( is_array( $item ) ) {
				$item = self::native_copy( $item, $sort_keys, $budget );
				if ( null === $item ) {
					return null;
				}
				if ( $sort_keys ) {
					$value[ $key ] = $item;
				}
			}
		}
		return $value;
	}

	/** Native encoding, falling back to wp_json_encode()'s UTF-8 repair when it fails. */
	private static function encode( mixed $value, int $flags ): string {
		$encoded = json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Equals wp_json_encode() on success; it is the fallback below.
		if ( false === $encoded ) {
			$encoded = wp_json_encode( $value, $flags );
		}
		return is_string( $encoded ) ? $encoded : '';
	}
}
