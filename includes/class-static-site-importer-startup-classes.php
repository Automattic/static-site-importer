<?php
/**
 * Shows the content that a class from a dropped startup script hides.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Takes out the rules that hide a page's content only while `<body>` has a startup class.
 *
 * A script marks `<body>` as it starts (`js`), and `.js .answer{display:none}` hides what a script shows later. The
 * import keeps the class and drops the script, so nothing shows it again (#4631).
 *
 * First omit startup classes that blank the document or main content, regardless of which root has them. For the
 * remaining body classes, keep the existing #4662 repair for text hidden within the main part.
 *
 * @phpstan-type StartupRule array{key:string,selector:string,parsed:array<string,mixed>,does:list<string>,goes:bool,fades:bool,blocks:bool,conditions:list<string>,visibility:list<array{name:string,value:string}>}
 */
final class Static_Site_Importer_Startup_Classes {

	private const MAX_CSS_BYTES = 4194304;

	/**
	 * Leave out script classes that would blank the page or its main content.
	 * Partial hiding (menus, panels, answers) is handled separately from a page-wide gate.
	 *
	 * @param string                     $html    Page markup.
	 * @param array<string,list<string>> $classes Startup classes by root.
	 * @param array<int,string>          $sheets  Linked stylesheet bytes keyed by link offset.
	 * @return array<string,list<string>>
	 */
	public static function visible( string $html, array $classes, array $sheets ): array {
		foreach ( HtmlTagScanner::scan( $html, 'style' ) as $style ) {
			$attributes = HtmlTagScanner::attributes( $style['tag'] );
			$media      = strtolower( trim( $attributes['media'] ?? '' ) );
			if ( empty( $style['inert'] ) && StyleTagScanner::isCssType( $attributes['type'] ?? '' ) && 'not all' !== $media && ! preg_match( '/^(?:only\s+)?print\b/i', $media ) ) {
				$sheets[ $style['offset'] ] = $style['content'];
			}
		}
		ksort( $sheets );
		$rules  = array_merge( array(), ...array_map( array( self::class, 'rules' ), array_values( $sheets ) ) );
		$hiding = array_filter( $rules, static fn( array $rule ): bool => $rule['blocks'] );
		if ( ! $hiding ) {
			return $classes;
		}
		$document = self::document( $html );
		$content  = array_values( self::content_ancestors( $document ) );
		$roots    = array();
		foreach ( $classes as $tag => $names ) {
			$root = $document->getElementsByTagName( $tag )->item( 0 );
			if ( $root instanceof DOMElement ) {
				$roots[ $tag ]   = $root;
				$classes[ $tag ] = array_values( array_diff( $names, self::tokens( $root ) ) );
				if ( $classes[ $tag ] ) {
					$root->setAttribute( 'class', trim( $root->getAttribute( 'class' ) . ' ' . implode( ' ', $classes[ $tag ] ) ) );
				}
			}
		}
		foreach ( $hiding as $order => $rule ) {
			$covered = self::matching( $content, $rule['parsed'] );
			foreach ( $covered ? $roots : array() as $tag => $root ) {
				foreach ( $classes[ $tag ] as $index => $name ) {
					// Compare against the same page with just this script token absent.
					$with  = $root->getAttribute( 'class' );
					$plain = implode( ' ', array_diff( self::tokens( $root ), array( $name ) ) );
					self::set_class( $root, $plain );
					$without = self::matching( $content, $rule['parsed'] );
					$changed = array_diff_key( $covered, $without );
					$root->setAttribute( 'class', $with );
					if ( array_filter( $changed, static fn( DOMElement $element ): bool => self::blocks_content( $element, $rules, $order ) ) ) {
						self::set_class( $root, $plain );
						unset( $classes[ $tag ][ $index ] );
						$covered = $without;
					}
				}
			}
		}
		return array_filter( array_map( 'array_values', $classes ) );
	}

	/** Match a bare root without fabricating a class attribute. */
	private static function set_class( DOMElement $root, string $value ): void {
		if ( '' === $value ) {
			$root->removeAttribute( 'class' );
		} else {
			$root->setAttribute( 'class', $value );
		}
	}

	/**
	 * Check for a more specific or later declaration that defeats this hiding rule.
	 *
	 * @param DOMElement        $element Content ancestor matched by the hiding rule.
	 * @param list<StartupRule> $rules   Page rules in source order.
	 * @param int               $order   Index of the hiding rule.
	 */
	private static function blocks_content( DOMElement $element, array $rules, int $order ): bool {
		$rule  = $rules[ $order ];
		$facts = array();
		foreach ( $rules as $index => $other ) {
			if ( ( $other['conditions'] && $other['conditions'] !== $rule['conditions'] ) || ! $other['visibility'] || ! self::matching( array( $element ), $other['parsed'] ) ) {
				continue;
			}
			self::visibility_facts( $facts, $other['visibility'], $index, CssSelectorMatcher::specificityCounts( $other['parsed'] ) );
		}
		self::visibility_facts( $facts, CssRuleAnalyzer::declarationList( $element->getAttribute( 'style' ) ), -1, array( 0, 0, 0 ), true );
		$values = array_column( $facts, 'value', 'property' );
		$hidden = array_filter( $facts, static fn( array $fact ): bool => $order === $fact['order'] && self::hides( array( $fact['property'] => $fact['value'] ) ) );
		return self::hides( array_diff_key( array_column( $hidden, 'value', 'property' ), array_flip( array( 'height', 'max-height' ) ) ) )
			|| ( $hidden && in_array( $values['overflow'] ?? '', array( 'hidden', 'clip' ), true ) );
	}

	/** Collect the winning author declarations for the limited set of visibility properties. */
	private static function visibility_facts( array &$facts, array $declarations, int $order, array $specificity, bool $inline = false ): void {
		foreach ( $declarations as $declaration ) {
			$property = $declaration['name'];
			if ( ! in_array( $property, array( 'display', 'visibility', 'opacity', 'height', 'max-height', 'overflow' ), true ) ) {
				continue;
			}
			$value     = $declaration['value'];
			$important = 1 === preg_match( '/!\s*important\s*$/i', $value );
			$value     = strtolower( trim( (string) preg_replace( '/!\s*important\s*$/i', '', $value ) ) );
			DeclarationCascade::apply(
				$facts,
				$property,
				array(
					'property'    => $property,
					'value'       => $value,
					'important'   => $important,
					'inline'      => $inline,
					'specificity' => $specificity,
					'order'       => $order,
				)
			);
		}
	}

	/**
	 * Find the rules to take out of every page at once, since pages share stylesheets.
	 *
	 * @param array<string,array{html:string,classes:list<string>}> $pages  Pages whose scripts add a class to `<body>`, by path.
	 * @param array<string,string>                                  $sheets Stylesheet files by path.
	 * @param list<string>                                          $marked Pages whose `<html>` or `<body>` has a class of its own.
	 * @return array{css:array<string,string>,html:array<string,string>} Stylesheets and pages to replace.
	 */
	public static function resolve( array $pages, array $sheets, array $marked ): array {
		if ( ! $pages ) {
			return array(
				'css'  => array(),
				'html' => array(),
			);
		}
		$drop   = array();
		$keep   = array();
		$html   = array();
		$linked = array_merge( array(), ...array_map( array( self::class, 'rules' ), array_values( $sheets ) ) );
		foreach ( $pages as $path => $page ) {
			$styles = self::styles( $page['html'] );
			$rules  = array_merge( $linked, ...array_map( static fn( array $style ): array => self::rules( $style['content'] ), $styles ) );
			$found  = self::judge( $page['html'], $page['classes'], $rules );
			$drop  += array_filter( $found );
			$keep  += array_diff_key( $found, array_filter( $found ) );

			$html[ $path ] = self::without_in_page( $page['html'], $styles, array_filter( $found ) );
		}
		$drop = array_diff_key( $drop, $keep );
		foreach ( $drop ? $marked : array() as $page ) {
			$elements = iterator_to_array( self::document( $page )->getElementsByTagName( '*' ), false );
			$drop     = array_filter( $drop, static fn( string $key ): bool => ! self::matching( $elements, CssSelectorMatcher::parse( (string) strstr( $key, '{', true ) ) ), ARRAY_FILTER_USE_KEY );
		}
		return array(
			'css'  => array_diff_assoc( array_map( static fn( string $css ): string => self::without( $css, $drop ), $sheets ), $sheets ),
			'html' => array_diff_assoc( $html, array_map( static fn( array $page ): string => $page['html'], $pages ) ),
		);
	}

	/**
	 * Which rules that hide something with a class can go.
	 *
	 * @param string       $html    Page.
	 * @param list<string> $classes Classes its scripts add to `<body>`.
	 * @param list<StartupRule> $rules   Rules of its stylesheets.
	 * @return array<string,bool> By rule key: true to take it out, false when this page needs it.
	 */
	private static function judge( string $html, array $classes, array $rules ): array {
		$document = self::document( $html );
		$body     = $document->getElementsByTagName( 'body' )->item( 0 );
		$names    = $body instanceof DOMElement ? array_diff( $classes, self::tokens( $body ) ) : array();
		$named    = array_filter( $rules, static fn( array $rule ): bool => (bool) array_filter( $names, static fn( string $name ): bool => str_contains( $rule['selector'], '.' . $name ) ) );
		$hiding   = array_filter( $named, static fn( array $rule ): bool => $rule['goes'] );
		if ( ! $body instanceof DOMElement || ! $hiding ) {
			return array();
		}
		$own      = $body->getAttribute( 'class' );
		$marked   = trim( $own . ' ' . implode( ' ', $names ) );
		$elements = iterator_to_array( $document->getElementsByTagName( '*' ), false );
		$all      = self::content_ancestors( $document );
		$match    = static fn( array $rule ): array => self::matching( $elements, $rule['parsed'] );
		$before   = array_map( $match, $hiding );
		$body->setAttribute( 'class', $marked );
		$after = array_map( $match, $hiding );
		$shown = self::effects( $elements, array_values( $named ), array( 'shown' ) )['shown'];
		$near  = $shown;
		foreach ( $after as $matched ) {
			foreach ( $matched as $id => $element ) {
				$near += self::ancestors( $element ) + ( isset( $all[ $id ] ) ? array() : self::descendants( $element ) );
			}
		}
		$near = array_values( $near );
		$with = self::effects( $near, $rules, array( 'over', 'placed', 'opens', 'covers' ) );
		$body->setAttribute( 'class', $own );
		$plain = self::effects( $near, $rules, array( 'hidden' ) );
		$shows = (bool) array_diff_key( array_intersect_key( $plain['hidden'], $shown ), $all );
		$found = array();
		foreach ( $hiding as $index => $rule ) {
			$matched = $after[ $index ];
			if ( ! $matched ) {
				continue;
			}
			$ok = ! array_intersect_key( $matched, $before[ $index ] + $plain['hidden'] + $with['opens'] );
			foreach ( $ok ? $matched : array() as $id => $element ) {
				$around = self::ancestors( $element );
				if ( isset( $all[ $id ] ) ) {
					$ok = $ok && ! array_intersect_key( $around, $with['over'] );
				} else {
					$inside = array_diff_key( $around, $all ) + self::descendants( $element );
					$ok     = $ok && ! $rule['fades'] && ! $shows && self::is_content( $element ) && ! array_intersect_key( $around + $inside, $with['over'] ) && ! array_intersect_key( $inside, $with['placed'] ) && ! array_intersect_key( self::descendants( $element ) + array( $id => $element ), $with['covers'] );
				}
			}
			$found[ $rule['key'] ] = $ok && ( $found[ $rule['key'] ] ?? true );
		}
		return $found;
	}

	/**
	 * Elements by what the rules do to them, as effects_of() names it.
	 *
	 * @param list<DOMElement> $elements Elements.
	 * @param list<StartupRule> $rules    Rules.
	 * @param list<string>     $wanted   Effects to look for.
	 * @return array<string,array<int,DOMElement>> By object id.
	 */
	private static function effects( array $elements, array $rules, array $wanted ): array {
		$found = array(
			'hidden' => array(),
			'shown'  => array(),
			'over'   => array(),
			'placed' => array(),
			'opens'  => array(),
			'covers' => array(),
		);
		foreach ( $rules as $rule ) {
			$effects  = array_intersect( $rule['does'], $wanted );
			$matching = $effects ? self::matching( $elements, $rule['parsed'] ) : array();
			foreach ( $effects as $effect ) {
				$found[ $effect ] += $matching;
			}
		}
		foreach ( $elements as $element ) {
			$style = $element->getAttribute( 'style' );
			if ( 1 === preg_match( '/position\s*:\s*(?:fixed|absolute)/i', $style ) ) {
				$found['over'][ spl_object_id( $element ) ] = $element;
			}
			if ( 1 === preg_match( '/grid-(?:area|row|column)/i', $style ) ) {
				$found['placed'][ spl_object_id( $element ) ] = $element;
			}
		}
		return $found;
	}

	/**
	 * Whether an element is text in the page's main part, and not a control, menu, dialog or tab panel.
	 */
	private static function is_content( DOMElement $element ): bool {
		$xpath = new DOMXPath( $element->ownerDocument );
		$skip  = 'self::nav or self::dialog or self::form or self::button or self::label or self::select or self::summary or self::details or @aria-modal or @role';
		if ( '' === trim( $element->textContent ) || ! $xpath->evaluate( 'boolean(ancestor::main) and not(ancestor-or-self::*[not(self::main) and not(descendant::main)][' . $skip . '] or descendant::nav or descendant::form)', $element ) ) {
			return false;
		}
		$links = 0;
		foreach ( $element->getElementsByTagName( 'a' ) as $link ) {
			$links += strlen( trim( $link->textContent ) );
		}
		return 'a' !== $element->tagName && 2 * $links < strlen( trim( $element->textContent ) );
	}

	/**
	 * Elements that hold all the text, pictures and controls of the page's main part, or of the page when it has none.
	 *
	 * @return array<int,DOMElement> By object id.
	 */
	private static function content_ancestors( DOMDocument $document ): array {
		$xpath = new DOMXPath( $document );
		foreach ( array( '//main', '//body' ) as $part ) {
			$shared = null;
			$items  = $xpath->query( $part . '//node()[self::text()[normalize-space()] or self::img or self::svg or self::video or self::canvas or self::iframe or self::button or self::a or self::input][not(ancestor::script or ancestor::style or ancestor::template or ancestor::noscript)]' );
			foreach ( false === $items ? array() : $items as $item ) {
				$ancestors = $item->parentNode instanceof DOMElement ? self::ancestors( $item->parentNode ) : array();
				$shared    = null === $shared ? $ancestors : array_intersect_key( $shared, $ancestors );
			}
			if ( $shared ) {
				return $shared;
			}
		}
		return array();
	}

	/** @return array<int,DOMElement> The element and its ancestors, by object id. */
	private static function ancestors( DOMElement $element ): array {
		$ancestors = array();
		for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
			$ancestors[ spl_object_id( $node ) ] = $node;
		}
		return $ancestors;
	}

	/** @return array<int,DOMElement> Elements inside an element, by object id. */
	private static function descendants( DOMElement $element ): array {
		$inside = array();
		foreach ( $element->getElementsByTagName( '*' ) as $node ) {
			$inside[ spl_object_id( $node ) ] = $node;
		}
		return $inside;
	}

	/**
	 * Elements a selector matches.
	 *
	 * @param list<DOMElement>    $elements Elements, held by the caller so their ids stay theirs.
	 * @param array<string,mixed> $selector Parsed selector.
	 * @return array<int,DOMElement> By object id.
	 */
	private static function matching( array $elements, array $selector ): array {
		$matched = array();
		foreach ( CssSelectorMatcher::filterMatching( $elements, $selector ) as $element ) {
			$matched[ spl_object_id( $element ) ] = $element;
		}
		return $matched;
	}

	/**
	 * Rules of a stylesheet that apply on a screen, one per selector.
	 *
	 * @return list<StartupRule>
	 */
	private static function rules( string $css ): array {
		$rules = array();
		if ( strlen( $css ) > self::MAX_CSS_BYTES ) {
			return $rules;
		}
		( new CssStylesheetTransformer() )->visitStyleRules(
			$css,
			static function ( string $prelude, string $body, array $conditions ) use ( &$rules ): void {
				if ( 1 !== preg_match( '/display|visibility|opacity|height|overflow|position|grid-/i', $body ) || preg_grep( '/^@media\s+(?:only\s+)?print\b/i', $conditions ) ) {
					return;
				}
				$list         = CssRuleAnalyzer::declarationList( $body );
				$declarations = array_map(
					static fn( string $value ): string => strtolower( trim( (string) preg_replace( '/!\s*important\s*$/i', '', $value ) ) ),
					array_column( $list, 'value', 'name' )
				);
				$goes         = ! $conditions && ! str_contains( $body, '{' ) && self::only_hides( $declarations );
				$fades        = ! array_diff_key( $declarations, array_flip( array( 'opacity', 'transition' ) ) );
				foreach ( CssStylesheetTransformer::splitSelectorList( $prelude ) ?? array() as $selector ) {
					// What a visitor points at or opens can show content without a script.
					$plain = (string) preg_replace( '/:(?:hover|focus-within|focus-visible|focus|active|target|checked)\b|\[open\]/i', '', $selector );
					$does  = self::effects_of( $declarations, $plain !== $selector );
					$drawn = CssStylesheetTransformer::namesPseudoElement( $selector );
					if ( $drawn ) {
						// A layer drawn with `::before` can lie over the page like an element.
						$plain = (string) preg_replace( '/::?(?:before|after)\b/i', '', $plain );
						$does  = in_array( 'over', $does, true ) && ! CssStylesheetTransformer::namesPseudoElement( $plain ) ? array( 'covers' ) : array();
					}
					if ( $does || isset( $declarations['overflow'] ) ) {
						$rules[] = array(
							'key'        => self::key( $selector, $body ),
							'selector'   => $selector,
							'parsed'     => CssSelectorMatcher::parse( trim( $plain ) ),
							'does'       => $does,
							'goes'       => $goes && ! $drawn && $plain === $selector,
							'fades'      => $fades,
							'blocks'     => in_array( 'hidden', $does, true ),
							'conditions' => $conditions,
							'visibility' => ! $drawn && $plain === $selector ? $list : array(),
						);
					}
				}
			}
		);
		return $rules;
	}

	/**
	 * What a rule does to an element: hide it, show it, lay it over the page, place it in a grid, or show it when a visitor opens it.
	 *
	 * @param array<string,string> $style  Declarations of the rule.
	 * @param bool                 $opened Whether it applies only to what a visitor points at or opens.
	 * @return list<string>
	 */
	private static function effects_of( array $style, bool $opened ): array {
		$hides = self::hides( $style );
		$shows = ! $hides && array_intersect_key( $style, array_flip( array( 'display', 'visibility', 'opacity', 'height', 'max-height' ) ) );
		return array_keys(
			array_filter(
				array(
					'hidden' => $hides && ! $opened,
					'shown'  => $shows && ! $opened,
					'over'   => in_array( $style['position'] ?? '', array( 'fixed', 'absolute' ), true ),
					'placed' => (bool) array_intersect_key( $style, array_flip( array( 'grid-area', 'grid-row', 'grid-column', 'grid-row-start', 'grid-column-start' ) ) ),
					'opens'  => $shows && $opened,
				)
			)
		);
	}

	/** Names one selector of one rule, whichever stylesheet it is in. */
	private static function key( string $selector, string $body ): string {
		return trim( (string) preg_replace( '~/\*.*?\*/~s', '', $selector ) ) . '{' . trim( $body ) . '}';
	}

	/** @param array<string,string> $declarations Declarations of one rule. */
	private static function hides( array $declarations ): bool {
		return 'none' === ( $declarations['display'] ?? '' ) || 'hidden' === ( $declarations['visibility'] ?? '' )
			|| (bool) preg_grep( '/^0(?:\.0+)?(?:px|%)?$/', array_intersect_key( $declarations, array_flip( array( 'opacity', 'height', 'max-height' ) ) ) );
	}

	/** @param array<string,string> $declarations Declarations of one rule. */
	private static function only_hides( array $declarations ): bool {
		$others = array_diff_key( $declarations, array_flip( array( 'transition' ) ) );
		foreach ( $others as $property => $value ) {
			if ( ! self::hides( array( $property => $value ) ) && ! ( 'overflow' === $property && 'hidden' === $value ) ) {
				return false;
			}
		}
		// Without a height, content still shows unless it is cut off.
		return self::hides( array_diff_key( $declarations, array_flip( array( 'height', 'max-height' ) ) ) ) || ( self::hides( $declarations ) && isset( $declarations['overflow'] ) );
	}

	/**
	 * A stylesheet without some of its rules.
	 *
	 * @param string             $css  Stylesheet.
	 * @param array<string,bool> $drop Rule keys.
	 */
	private static function without( string $css, array $drop ): string {
		if ( ! $drop || strlen( $css ) > self::MAX_CSS_BYTES ) {
			return $css;
		}
		$changed = false;
		$result  = ( new CssStylesheetTransformer() )->transform(
			$css,
			static function ( string $prelude, string $body, array $conditions ) use ( $drop, &$changed ) {
				$list = $conditions ? null : CssStylesheetTransformer::splitSelectorList( $prelude );
				$kept = array_filter( $list ?? array(), static fn( string $selector ): bool => ! isset( $drop[ self::key( $selector, $body ) ] ) );
				if ( null === $list || count( $kept ) === count( $list ) ) {
					return $prelude;
				}
				$changed = true;
				return $kept ? implode( ',', $kept ) : array();
			}
		);
		return $changed ? $result : $css;
	}

	/**
	 * A page without some of the rules in its own style tags.
	 *
	 * @param string                                                 $html   Page.
	 * @param list<array{content:string,offset:int,end_offset:int,...}> $styles Its style tags.
	 * @param array<string,bool>                                     $drop   Rule keys.
	 */
	private static function without_in_page( string $html, array $styles, array $drop ): string {
		foreach ( array_reverse( $styles ) as $style ) {
			$css = self::without( $style['content'], $drop );
			if ( $css !== $style['content'] ) {
				$tag   = substr( $html, $style['offset'], $style['end_offset'] - $style['offset'] );
				$start = $style['offset'] + (int) strpos( $tag, '>' . $style['content'] ) + 1;
				$html  = substr_replace( $html, $css, $start, strlen( $style['content'] ) );
			}
		}
		return $html;
	}

	/** @return list<array{attributes:string,content:string,offset:int,end_offset:int}> */
	private static function styles( string $html ): array {
		return array_values( array_filter( StyleTagScanner::scan( $html ), static fn( array $style ): bool => StyleTagScanner::isCssType( StyleTagScanner::attribute( $style['attributes'], 'type' ) ) ) );
	}

	private static function document( string $html ): DOMDocument {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $document;
	}

	/** @return list<string> */
	private static function tokens( DOMElement $element ): array {
		$tokens = preg_split( '/\s+/', $element->getAttribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY );
		return false === $tokens ? array() : $tokens;
	}
}
