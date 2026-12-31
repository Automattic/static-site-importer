<?php
/**
 * Keeps the generated theme's functions.php short.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves the parts of a large theme bootstrap into files of their own.
 *
 * The bootstrap arrives as one file: its producers append to it, and each part
 * starts with a comment line that names it. Here every part becomes
 * `inc/<name>.php`, which functions.php loads in the same order and the same
 * scope, so nothing changes for the code. A long function that takes no
 * arguments (a callback that runs once per request, or a table one reads) goes
 * one step further: its body is read from disk only when it runs, so a front
 * end request never parses the editor's data.
 */
final class Static_Site_Importer_Theme_Bootstrap_Files {
	/** The size up to which functions.php stays one file, like a hand-made theme's. */
	private const MAX_SINGLE_FILE_BYTES = 8192;

	/** The size from which a function body that may load on use does so. */
	private const MIN_BODY_BYTES = 4096;

	private const DIRECTORY = 'inc';

	/** What code cannot do from another file, or would do differently there. */
	private const PLACE_BOUND = array( T_FILE, T_DIR, T_LINE );

	/**
	 * Split a bootstrap.
	 *
	 * @param string $php Complete functions.php.
	 * @return array<string,string> Files by theme-relative path, functions.php included; empty when it stays as it is.
	 */
	public static function split( string $php ): array {
		if ( strlen( $php ) <= self::MAX_SINGLE_FILE_BYTES ) {
			return array();
		}
		try {
			$tokens = PhpToken::tokenize( $php, TOKEN_PARSE );
		} catch ( ParseError $error ) {
			return array();
		}
		$sections = self::sections( $tokens );
		if ( count( $sections ) < 2 ) {
			return array();
		}
		$files     = array();
		$functions = "<?php\n/**\n * Theme functions. Each file in inc/ is one part of the theme's code; a part can\n * use what an earlier one defined, so their order matters.\n */\n\n";
		foreach ( $sections as $section ) {
			$path     = self::path( $section['name'], $files );
			$contents = self::with_bodies_on_use( $section['tokens'], $path, $files );
			if ( self::holds( $section['tokens'], self::PLACE_BOUND ) ) {
				$functions .= trim( $contents, "\n" ) . "\n";
				unset( $files[ $path ] );
				continue;
			}
			$files[ $path ] = "<?php\n" . trim( $contents, "\n" ) . "\n";
			$functions     .= "require __DIR__ . '/" . $path . "';\n";
		}
		return array( 'functions.php' => $functions ) + $files;
	}

	/**
	 * Whether the theme holds exactly the files a bootstrap splits into, so
	 * writing it again changes nothing.
	 *
	 * @param string $theme_dir Theme directory.
	 * @param string $php       Complete functions.php.
	 */
	public static function holds_source( string $theme_dir, string $php ): bool {
		$files = self::split( $php );
		foreach ( $files as $path => $content ) {
			if ( ! is_file( $theme_dir . '/' . $path ) || file_get_contents( $theme_dir . '/' . $path ) !== $content ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads generated theme files.
				return false;
			}
		}
		return array() !== $files;
	}

	/**
	 * The bootstrap as written, its parts included.
	 *
	 * @param string $theme_dir Theme directory.
	 */
	public static function source( string $theme_dir ): string {
		$source = '';
		foreach ( array_merge( array( $theme_dir . '/functions.php' ), (array) glob( $theme_dir . '/' . self::DIRECTORY . '/*.php' ) ) as $file ) {
			$source .= is_string( $file ) && is_file( $file ) ? (string) file_get_contents( $file ) . "\n" : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads generated theme files.
		}
		return $source;
	}

	/**
	 * The parts of the bootstrap: a comment between two statements starts one.
	 * None when the file does something at its top level that only a whole file
	 * can do.
	 *
	 * @param array<int,PhpToken> $tokens Tokens of the bootstrap.
	 * @return list<array{name:string,tokens:list<PhpToken>}>
	 */
	private static function sections( array $tokens ): array {
		$names    = array( 'runtime' );
		$sections = array( array() );
		$depth    = 0;
		$between  = true;
		foreach ( $tokens as $index => $token ) {
			if ( 0 === $index ) {
				if ( ! $token->is( T_OPEN_TAG ) ) {
					return array();
				}
				continue;
			}
			if ( ( 0 === $depth && $token->is( array( T_NAMESPACE, T_DECLARE, T_RETURN, T_EXIT, T_CLOSE_TAG, T_INLINE_HTML, T_HALT_COMPILER ) ) ) || ( $between && $token->is( T_USE ) ) ) {
				return array();
			}
			if ( $between && $token->is( T_COMMENT ) && 1 === preg_match( '~^/\*\s*([^\n]+?)\s*\*/$~', $token->text, $heading ) && self::starts_statement( $tokens, $index + 1 ) ) {
				$names[]    = self::name( $heading[1] );
				$sections[] = array();
			}
			$sections[ count( $names ) - 1 ][] = $token;
			if ( $token->is( array( '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE ) ) ) {
				++$depth;
			} elseif ( $token->is( array( ')', ']', '}' ) ) ) {
				--$depth;
			}
			if ( ! $token->isIgnorable() ) {
				$between = 0 === $depth && $token->is( array( ';', '}' ) );
			}
		}
		$parts = array();
		foreach ( $sections as $index => $section ) {
			if ( array() !== array_filter( $section, static fn( PhpToken $token ): bool => ! $token->isIgnorable() ) ) {
				$parts[] = array(
					'name'   => $names[ $index ],
					'tokens' => $section,
				);
			}
		}
		return $parts;
	}

	/**
	 * Whether the code after an offset is a statement of its own, not the rest
	 * of the one before.
	 *
	 * @param array<int,PhpToken> $tokens Tokens of the bootstrap.
	 */
	private static function starts_statement( array $tokens, int $index ): bool {
		while ( isset( $tokens[ $index ] ) && $tokens[ $index ]->isIgnorable() ) {
			++$index;
		}
		return isset( $tokens[ $index ] ) && ! $tokens[ $index ]->is( array( T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY, T_WHILE, ';', ',', ')' ) );
	}

	/** A part's file name from the comment that names it, without its producer. */
	private static function name( string $heading ): string {
		$heading = (string) preg_replace( array( '/^(?:Theme runtime:|Static Site Importer)\s*/i', '/[.:].*$/' ), '', $heading );
		$name    = trim( substr( sanitize_title( str_replace( '_', '-', $heading ) ), 0, 48 ), '-' );
		return '' === $name ? 'runtime' : $name;
	}

	/**
	 * A free path in the theme for a name, reserved in the list.
	 *
	 * @param array<string,string> $files Files so far.
	 */
	private static function path( string $name, array &$files ): string {
		$path = self::DIRECTORY . '/' . $name . '.php';
		for ( $suffix = 2; isset( $files[ $path ] ); ++$suffix ) {
			$path = self::DIRECTORY . '/' . $name . '-' . $suffix . '.php';
		}
		$files[ $path ] = '';
		return $path;
	}

	/**
	 * The part's code, with each long body that may load on use moved to a file.
	 *
	 * @param list<PhpToken>       $tokens Tokens of the part.
	 * @param string               $path   The part's own path.
	 * @param array<string,string> $files  Files so far.
	 */
	private static function with_bodies_on_use( array $tokens, string $path, array &$files ): string {
		$code  = '';
		$count = count( $tokens );
		for ( $index = 0; $index < $count; ++$index ) {
			$body = $tokens[ $index ]->is( T_FUNCTION ) ? self::movable_body( $tokens, $index ) : null;
			if ( null === $body ) {
				$code .= $tokens[ $index ]->text;
				continue;
			}
			$file           = self::path( basename( $path, '.php' ) . '-' . self::owner( $tokens, $index ), $files );
			$files[ $file ] = "<?php\n" . trim( $body['code'], "\n" ) . "\n";
			$place          = self::holds( $tokens, self::PLACE_BOUND ) ? "'/" . $file . "'" : "'/" . basename( $file ) . "'";
			$code          .= $body['signature'] . "{\n" . ( $body['returns'] ? "\treturn require" : "\trequire" ) . ' __DIR__ . ' . $place . ";\n}";
			$index          = $body['end'];
		}
		return $code;
	}

	/**
	 * The body of the function at an offset, when it is long and gives the same
	 * result from a file: the function takes no arguments, states what it
	 * returns, and keeps nothing between two calls.
	 *
	 * @param list<PhpToken> $tokens Tokens of the part.
	 * @return array{signature:string,code:string,returns:bool,end:int}|null
	 */
	private static function movable_body( array $tokens, int $start ): ?array {
		$signature = '';
		$open      = $start;
		$count     = count( $tokens );
		while ( $open < $count && ! $tokens[ $open ]->is( array( '{', ';' ) ) ) {
			$signature .= $tokens[ $open ]->text;
			++$open;
		}
		if ( $open === $count || ';' === $tokens[ $open ]->text || 1 !== preg_match( '/^function\s*[A-Za-z0-9_]*\s*\(\s*\)\s*(?:use\s*\([^()]*\)\s*)?:\s*\??([\\\\A-Za-z0-9_|]+)\s*$/D', $signature, $match ) ) {
			return null;
		}
		$code  = '';
		$depth = 0;
		for ( $end = $open; $end < $count; ++$end ) {
			$token = $tokens[ $end ];
			if ( $token->is( array( '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
				++$depth;
			} elseif ( '}' === $token->text && 0 === --$depth ) {
				break;
			}
			if ( $end > $open ) {
				$code .= $token->text;
			}
		}
		$inside = array_slice( $tokens, $open, $end - $open );
		if ( strlen( $code ) < self::MIN_BODY_BYTES || self::holds( $inside, array_merge( self::PLACE_BOUND, array( T_FUNC_C, T_METHOD_C, T_YIELD, T_YIELD_FROM, T_INLINE_HTML ) ) ) ) {
			return null;
		}
		foreach ( $inside as $index => $token ) {
			// A static variable would start over each time the file runs.
			if ( $token->is( T_STATIC ) && isset( $inside[ $index + 2 ] ) && $inside[ $index + 2 ]->is( T_VARIABLE ) ) {
				return null;
			}
		}
		return array(
			'signature' => $signature,
			'code'      => $code,
			'returns'   => ! in_array( strtolower( $match[1] ), array( 'void', 'never' ), true ),
			'end'       => $end,
		);
	}

	/**
	 * What a function is for: its own name, the hook it is added to, or the
	 * variable it is kept in.
	 *
	 * @param list<PhpToken> $tokens Tokens of the part.
	 */
	private static function owner( array $tokens, int $start ): string {
		$name = $tokens[ $start + 2 ] ?? null;
		if ( null === $name || ! $name->is( T_STRING ) ) {
			for ( $index = $start - 1; $index >= 0; --$index ) {
				if ( $tokens[ $index ]->is( array( ';', '}' ) ) ) {
					break;
				}
				if ( $tokens[ $index ]->is( array( T_CONSTANT_ENCAPSED_STRING, T_VARIABLE ) ) ) {
					$name = $tokens[ $index ];
					break;
				}
			}
		}
		$words = null === $name ? '' : (string) preg_replace( '/^\$?(?:blocks_engine_)?/', '', trim( $name->text, '\'"' ) );
		return self::name( $words );
	}

	/**
	 * Whether any token is of one of the kinds.
	 *
	 * @param array<int,PhpToken> $tokens Tokens.
	 * @param array<int,int>      $kinds  Token kinds.
	 */
	private static function holds( array $tokens, array $kinds ): bool {
		foreach ( $tokens as $token ) {
			if ( $token->is( $kinds ) ) {
				return true;
			}
		}
		return false;
	}
}
