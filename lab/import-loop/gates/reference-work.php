<?php
/**
 * A fixed amount of PHP work shaped like a page compile: it tokenizes markup,
 * matches selectors against elements, resolves declarations and serializes the
 * result. page-compile-alone.mjs counts its instructions to compare PHP builds
 * (reference-rate.json). Changing anything here invalidates that record.
 * Usage: wp eval-file reference-work.php <rounds>
 */

final class Import_Loop_Reference_Element {
	public array $children = array();
	public function __construct( public string $tag, public array $attributes, public ?self $parent ) {}
	public function classes(): array {
		return preg_split( '/\s+/', $this->attributes['class'] ?? '', -1, PREG_SPLIT_NO_EMPTY );
	}
}

final class Import_Loop_Reference_Work {
	private array $matches = array();

	public function run( int $round ): string {
		$this->matches = array();
		$elements      = $this->parse( $this->markup( $round ) );
		$rules         = $this->rules( $this->stylesheet( $round ) );
		$out           = array();
		foreach ( $elements as $element ) {
			$style = array();
			foreach ( $rules as $order => $rule ) {
				if ( ! $this->matches( $element, $rule['selector'] ) ) {
					continue;
				}
				foreach ( $rule['declarations'] as $property => $value ) {
					if ( ! isset( $style[ $property ] ) || $style[ $property ]['weight'] <= $rule['weight'] ) {
						$style[ $property ] = array( 'value' => $value, 'weight' => $rule['weight'], 'order' => $order );
					}
				}
			}
			ksort( $style );
			$out[] = '<!-- wp:' . $element->tag . ' ' . json_encode( array_map( static fn( array $entry ): string => $entry['value'], $style ) ) . ' -->';
		}
		return hash( 'sha256', implode( "\n", $out ) );
	}

	private function markup( int $round ): string {
		$html = '<body class="page">';
		for ( $i = 0; $i < 120; $i++ ) {
			$html .= sprintf( '<section id="s%d" class="section tone-%d"><div class="grid cols-%d"><h2 class="title size-%d">Heading %d</h2><p class="text tone-%d">Text %d &amp; more</p><a class="button" href="/r/%d/">Go</a></div></section>', $i, $i % 7, $i % 4, $i % 5, $i + $round, $i % 3, $i, $i );
		}
		return $html . '</body>';
	}

	private function stylesheet( int $round ): string {
		$css = '';
		for ( $i = 0; $i < 160; $i++ ) {
			$css .= sprintf( '.section.tone-%d .size-%d, #s%d > .grid .text { color: rgb(%d, 20, 30); margin: %dpx auto; font-size: %dpx }', $i % 7, $i % 5, $i, ( $i + $round ) % 255, $i % 40, 12 + $i % 20 );
		}
		return $css;
	}

	private function parse( string $html ): array {
		$elements = array();
		$open     = null;
		preg_match_all( '/<(\/?)([a-z][a-z0-9]*)((?:\s+[a-z-]+="[^"]*")*)>/i', $html, $tags, PREG_SET_ORDER );
		foreach ( $tags as $tag ) {
			if ( '/' === $tag[1] ) {
				$open = $open->parent;
				continue;
			}
			$attributes = array();
			preg_match_all( '/([a-z-]+)="([^"]*)"/i', $tag[3], $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $pair ) {
				$attributes[ strtolower( $pair[1] ) ] = html_entity_decode( $pair[2] );
			}
			$element = new Import_Loop_Reference_Element( strtolower( $tag[2] ), $attributes, $open );
			if ( $open ) {
				$open->children[] = $element;
			}
			$elements[] = $element;
			$open       = $element;
		}
		return $elements;
	}

	private function rules( string $css ): array {
		$rules = array();
		foreach ( explode( '}', $css ) as $block ) {
			if ( ! str_contains( $block, '{' ) ) {
				continue;
			}
			[ $selectors, $body ] = explode( '{', $block, 2 );
			$declarations         = array();
			foreach ( explode( ';', $body ) as $declaration ) {
				[ $property, $value ]              = explode( ':', $declaration, 2 );
				$declarations[ trim( $property ) ] = trim( $value );
			}
			foreach ( explode( ',', $selectors ) as $selector ) {
				$rules[] = array(
					'selector'     => trim( $selector ),
					'weight'       => 100 * substr_count( $selector, '#' ) + 10 * substr_count( $selector, '.' ),
					'declarations' => $declarations,
				);
			}
		}
		return $rules;
	}

	private function matches( Import_Loop_Reference_Element $element, string $selector ): bool {
		$parts = preg_split( '/\s*(>)\s*|\s+/', $selector, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( ! $this->matches_compound( $element, array_pop( $parts ) ) ) {
			return false;
		}
		while ( $parts ) {
			$direct = '>' === end( $parts );
			if ( $direct ) {
				array_pop( $parts );
			}
			$compound = array_pop( $parts );
			do {
				$element = $element->parent;
			} while ( $element && ! $direct && ! $this->matches_compound( $element, $compound ) );
			if ( ! $element || ( $direct && ! $this->matches_compound( $element, $compound ) ) ) {
				return false;
			}
		}
		return true;
	}

	private function matches_compound( Import_Loop_Reference_Element $element, string $compound ): bool {
		$key = spl_object_id( $element ) . '|' . $compound;
		if ( isset( $this->matches[ $key ] ) ) {
			return $this->matches[ $key ];
		}
		preg_match_all( '/([.#]?)([a-z0-9_-]+)/i', $compound, $simple, PREG_SET_ORDER );
		$classes = $element->classes();
		foreach ( $simple as [ , $kind, $name ] ) {
			$found = match ( $kind ) {
				'.'     => in_array( $name, $classes, true ),
				'#'     => ( $element->attributes['id'] ?? '' ) === $name,
				default => $element->tag === strtolower( $name ),
			};
			if ( ! $found ) {
				return $this->matches[ $key ] = false;
			}
		}
		return $this->matches[ $key ] = true;
	}
}

$rounds = (int) ( $args[0] ?? $argv[1] );
$usage  = static function (): float {
	$now = getrusage();
	return ( $now['ru_utime.tv_sec'] + $now['ru_stime.tv_sec'] ) * 1000 + ( $now['ru_utime.tv_usec'] + $now['ru_stime.tv_usec'] ) / 1000;
};
$start  = $usage();
$digest = '';
for ( $round = 0; $round < $rounds; $round++ ) {
	$digest = hash( 'sha256', $digest . ( new Import_Loop_Reference_Work() )->run( $round ) );
}
echo json_encode( array( 'cpu_ms' => $usage() - $start, 'sha256' => $digest ) ), "\n";
