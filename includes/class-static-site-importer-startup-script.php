<?php
/**
 * Read literal root class changes from startup scripts without executing JavaScript.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A deliberately small recognizer for direct DOM writes, not a JavaScript interpreter.
 *
 * @phpstan-type StartupChanges array{immediate:list<array{string,string,list<string>}>,ready:list<array{string,string,list<string>}>}
 */
final class Static_Site_Importer_Startup_Script {
	/**
	 * Collect writes in order, separating ready/load cleanup from immediate writes.
	 *
	 * @return StartupChanges
	 */
	public static function changes( string $code ): array {
		$result = array(
			'immediate' => array(),
			'ready'     => array(),
		);
		if ( strlen( $code ) > 262144 || ! str_contains( $code, 'document' ) ) {
			return $result;
		}
		// Quoted text and comments cannot introduce a write or change the nesting level.
		$pattern = <<<'REGEX'
~\s+|/\*.*?\*/|//[^\r\n]*|"(?:[^"\\]|\\.)*+"|'(?:[^'\\]|\\.)*+'|`(?:[^`\\]|\\.)*+`|[\w$]+|=>|[^\s]~s
REGEX;
		preg_match_all( $pattern, $code, $matches );
		$tokens = array();
		$breaks = array();
		$pairs  = array();
		$stack  = array();
		$closes = array(
			')' => '(',
			']' => '[',
			'}' => '{',
		);
		$line   = false;
		foreach ( $matches[0] as $token ) {
			if ( '' === trim( $token ) || str_starts_with( $token, '//' ) || str_starts_with( $token, '/*' ) ) {
				$line = $line || str_contains( $token, "\n" ) || str_contains( $token, "\r" );
				continue;
			}
			$i        = count( $tokens );
			$tokens[] = $token;
			$breaks[] = $line;
			$line     = false;
			if ( in_array( $token, $closes, true ) ) {
				$stack[] = $i;
			} elseif ( isset( $closes[ $token ] ) ) {
				$open = array_pop( $stack );
				if ( null === $open || $tokens[ $open ] !== $closes[ $token ] ) {
					return $result;
				}
				$pairs[ $open ] = $i;
			}
		}
		if ( ! $stack ) {
			self::statements( $tokens, $breaks, $pairs, 0, count( $tokens ), $result );
		}
		return $result;
	}

	/**
	 * Read direct statements and skip other functions, conditions and event handlers.
	 *
	 * @param list<string>        $tokens Tokens in the script.
	 * @param list<bool>          $breaks Whether each token starts on a new line.
	 * @param array<int,int>      $pairs  Closing offsets by opening offset.
	 * @param int                $start  First token to read.
	 * @param int                $end    Exclusive end of the statement range.
	 * @param StartupChanges     $result Accumulated writes.
	 * @param 'immediate'|'ready' $phase  When the statements run.
	 * @param int                $depth  Recursion depth.
	 */
	private static function statements( array $tokens, array $breaks, array $pairs, int $start, int $end, array &$result, string $phase = 'immediate', int $depth = 0 ): void {
		if ( $depth >= 16 ) {
			return;
		}
		$first = true;
		for ( $i = $start; $i < $end; ++$i ) {
			$token = $tokens[ $i ];
			if ( $first ) {
				$write = self::write_at( $tokens, $breaks, $pairs, $i, $end );
				if ( null !== $write ) {
					$result[ $phase ][] = $write;
				}
				$body = $i + 5;
				if ( array( '(', '(', ')', '=>', '{' ) === array_slice( $tokens, $i, 5 ) && isset( $pairs[ $i ], $pairs[ $i + 4 ] ) && $pairs[ $i ] === $pairs[ $i + 4 ] + 1 && array( '(', ')' ) === array_slice( $tokens, $pairs[ $i ] + 1, 2 ) ) {
					self::statements( $tokens, $breaks, $pairs, $body, $pairs[ $i + 4 ], $result, $phase, $depth + 1 );
				} elseif ( 'immediate' === $phase ) {
					$callback = self::ready_callback( $tokens, $breaks, $pairs, $i, $end );
					if ( null !== $callback ) {
						self::statements( $tokens, $breaks, $pairs, $callback[0], $callback[1], $result, 'ready', $depth + 1 );
					}
				}
			}
			// Jump across nested expressions. Only a semicolon, the end of a block,
			// or a plausible ASI line break can introduce another direct statement.
			$guard = '(' === $token && in_array( $tokens[ $i - 1 ] ?? '', array( 'if', 'for', 'while', 'with', 'switch', 'catch' ), true );
			$i     = $pairs[ $i ] ?? $i;
			$last  = $tokens[ $i ];
			$first = ';' === $last || ( '}' === $last && ! in_array( $tokens[ $i + 1 ] ?? '', array( 'else', 'catch', 'finally' ), true ) )
				|| ( ! $guard && ! empty( $breaks[ $i + 1 ] ) && 1 === preg_match( '~^(?:[\w$]+|[\])\x22\x27`].*|\+\+|--)$~s', $last ) && ! in_array( $last, array( 'else', 'do' ), true ) );
		}
	}

	/** @return array{string,string,list<string>}|null */
	private static function write_at( array $tokens, array $breaks, array $pairs, int $i, int $end ): ?array {
		if ( 'document' !== $tokens[ $i ] || '.' !== ( $tokens[ $i + 1 ] ?? '' ) || '.' !== ( $tokens[ $i + 3 ] ?? '' ) ) {
			return null;
		}
		$root = array(
			'documentElement' => 'html',
			'body'            => 'body',
		)[ $tokens[ $i + 2 ] ] ?? null;
		if ( null === $root ) {
			return null;
		}
		if ( array( 'className', '=' ) === array_slice( $tokens, $i + 4, 2 ) && $i + 6 < $end ) {
			$value = $tokens[ $i + 6 ];
			$next  = $i + 7;
			if ( 1 === preg_match( '~^(["\'])([\w\s-]*)\1$~D', $value, $match ) && self::statement_ends( $tokens, $breaks, $next, $end ) ) {
				$names = preg_split( '/\s+/', trim( $match[2] ), -1, PREG_SPLIT_NO_EMPTY );
				return array( $root, 'set', false === $names ? array() : $names );
			}
			return null;
		}
		$op    = $tokens[ $i + 6 ] ?? '';
		$close = $pairs[ $i + 7 ] ?? $end;
		if ( array( 'classList', '.' ) !== array_slice( $tokens, $i + 4, 2 ) || ! in_array( $op, array( 'add', 'remove', 'toggle', 'replace' ), true ) || '(' !== ( $tokens[ $i + 7 ] ?? '' ) || $close >= $end ) {
			return null;
		}
		$names = array();
		for ( $j = $i + 8; $j < $close; $j += 2 ) {
			$arg = $tokens[ $j ];
			if ( 'toggle' === $op && 1 === count( $names ) && $j + 1 === $close && in_array( $arg, array( 'true', 'false' ), true ) ) {
				return array( $root, 'true' === $arg ? 'add' : 'remove', $names );
			}
			if ( 1 !== preg_match( '~^(["\'])([\w-]+)\1$~D', $arg, $match ) || ( $j + 1 < $close && ',' !== $tokens[ $j + 1 ] ) ) {
				return null;
			}
			$names[] = $match[2];
		}
		return ( 'replace' === $op && 2 !== count( $names ) ) || ( 'toggle' === $op && 1 !== count( $names ) ) ? null : array( $root, $op, $names );
	}

	private static function statement_ends( array $tokens, array $breaks, int $next, int $end ): bool {
		return $next >= $end || ';' === $tokens[ $next ] || ( ! empty( $breaks[ $next ] ) && 1 === preg_match( '/^[\w$]+$/D', $tokens[ $next ] ) && ! in_array( $tokens[ $next ], array( 'in', 'instanceof' ), true ) );
	}

	/** Recognize a direct load/DOMContentLoaded registration with a literal callback. */
	private static function ready_callback( array $tokens, array $breaks, array $pairs, int $i, int $end ): ?array {
		if ( array( 'window', '.' ) === array_slice( $tokens, $i, 2 ) ) {
			$i += 2;
		}
		if ( array( 'onload', '=' ) === array_slice( $tokens, $i, 2 ) ) {
			$start = $i + 2;
		} else {
			if ( array( 'document', '.' ) === array_slice( $tokens, $i, 2 ) ) {
				$i += 2;
			}
			if ( array( 'addEventListener', '(' ) !== array_slice( $tokens, $i, 2 ) || ! in_array( $tokens[ $i + 2 ] ?? '', array( '"load"', "'load'", '"DOMContentLoaded"', "'DOMContentLoaded'" ), true ) || ',' !== ( $tokens[ $i + 3 ] ?? '' ) ) {
				return null;
			}
			$end   = $pairs[ $i + 1 ];
			$start = $i + 4;
		}
		if ( array( '(', ')', '=>' ) === array_slice( $tokens, $start, 3 ) || array( 'function', '(', ')' ) === array_slice( $tokens, $start, 3 ) ) {
			$start += 3;
			if ( '{' === ( $tokens[ $start ] ?? '' ) ) {
				return array( $start + 1, $pairs[ $start ] );
			}
			// An expression-bodied callback does not own the statements after it.
			for ( $last = $start; $last < $end; ++$last ) {
				if ( ',' === $tokens[ $last ] || ';' === $tokens[ $last ] || ( $last > $start && self::statement_ends( $tokens, $breaks, $last, $end ) ) ) {
					break;
				}
				$last = $pairs[ $last ] ?? $last;
			}
			return array( $start, $last );
		}
		return null;
	}
}
