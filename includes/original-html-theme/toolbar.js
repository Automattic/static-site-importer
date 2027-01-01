/**
 * Keeps the top of the page clear of WordPress's toolbar, for people who are signed in.
 *
 * WordPress makes room with a margin on `html`. What a design places by the
 * window itself ignores that: a header on top of the first photo, or one that
 * stays in view. Those move down by the toolbar's height. Visitors who are not
 * signed in never get this file.
 */

/* global getComputedStyle, MutationObserver */
( function () {
	const bar = document.getElementById( 'wpadminbar' );
	const root = document.documentElement;
	if ( ! bar || ! document.body ) {
		return;
	}
	const ROOM = '--imported-design-toolbar';
	const moved = new Map();
	const styles = ( node ) => getComputedStyle( node );
	// The value as the design has it, such as `auto` or `50%`, not the pixels it comes to.
	const set = ( node, name ) => String( node.computedStyleMap?.().get( name ) ?? styles( node )[ name ] );

	// Whether what is placed by the window or the page is placed by this element instead.
	const holds = ( style, fixed ) =>
		( ! fixed && style.position !== 'static' ) ||
		[ 'transform', 'translate', 'rotate', 'scale', 'perspective', 'filter', 'backdropFilter' ].some( ( name ) => style[ name ] && style[ name ] !== 'none' ) ||
		/paint|layout|strict|content/.test( style.contain ) ||
		/transform|translate|rotate|scale|perspective|filter/.test( style.willChange );

	// How an element is placed by the top of the window ('fixed', 'sticky') or the page ('absolute'), if it is.
	function placed( node ) {
		const { position, zIndex } = styles( node );
		if ( ! [ 'absolute', 'fixed', 'sticky' ].includes( position ) || node.matches( ':modal,:popover-open' ) ) {
			return null;
		}
		const top = set( node, 'top' );
		// A backdrop behind the page has nothing to uncover; what stands in the middle of the window stays there.
		if ( top === 'auto' || ( position === 'fixed' && ( +zIndex < 0 || ( top.endsWith( '%' ) && parseFloat( top ) ) ) ) ) {
			return null;
		}
		for ( let parent = node.parentElement; parent; parent = parent.parentElement ) {
			const style = styles( parent );
			if ( position === 'sticky' ) {
				if ( parent !== root && parent !== document.body && /auto|scroll|hidden/.test( style.overflowY + style.overflowX ) ) {
					return null;
				}
			} else if ( holds( style, position === 'fixed' ) ) {
				return null;
			}
		}
		return position;
	}

	function restore( node ) {
		for ( const [ name, value, priority ] of moved.get( node ) ?? [] ) {
			node.style.setProperty( name, value, priority );
		}
		moved.delete( node );
	}

	function place( node ) {
		if ( bar.contains( node ) || ( ! moved.has( node ) && ! [ 'absolute', 'fixed', 'sticky' ].includes( styles( node ).position ) ) ) {
			return;
		}
		// Measured and moved at once, not in the design's own time.
		const wait = [ node.style.getPropertyValue( 'transition' ), node.style.getPropertyPriority( 'transition' ) ];
		node.style.setProperty( 'transition', 'none', 'important' );
		restore( node );
		const position = placed( node );
		const name = position === 'sticky' ? 'top' : 'margin-top';
		const now = position && set( node, name );
		if ( position && now !== 'auto' ) {
			const changes = { [ name ]: `calc(${ now } + ${ position === 'absolute' ? 'var(--wp-admin--admin-bar--height)' : `var(${ ROOM })` })` };
			if ( position === 'fixed' && ( set( node, 'height' ) === '100%' || parseFloat( styles( node ).height ) >= window.innerHeight ) ) {
				changes[ 'max-height' ] = `calc(100% - var(${ ROOM }))`;
			}
			moved.set( node, Object.keys( changes ).map( ( key ) => [ key, node.style.getPropertyValue( key ), node.style.getPropertyPriority( key ) ] ) );
			for ( const key in changes ) {
				node.style.setProperty( key, changes[ key ], 'important' );
			}
			void node.offsetTop;
		}
		node.style.setProperty( 'transition', ...wait );
	}

	// On a phone the toolbar scrolls away with the page.
	const room = () => {
		const value = Math.max( 0, bar.getBoundingClientRect().bottom ) + 'px';
		if ( root.style.getPropertyValue( ROOM ) !== value ) {
			root.style.setProperty( ROOM, value );
		}
	};
	const all = ( node ) => [ node, ...node.querySelectorAll( '*' ) ].forEach( place );

	room();
	all( document.body );
	window.addEventListener( 'scroll', room, { passive: true } );
	let width = window.innerWidth;
	window.addEventListener( 'resize', () => {
		room();
		if ( width !== window.innerWidth ) {
			width = window.innerWidth;
			all( document.body );
		}
	} );
	window.addEventListener( 'load', () => all( document.body ) );
	// A menu may get its place only when it opens.
	new MutationObserver( ( changes ) => {
		const nodes = new Set( changes.flatMap( ( { type, target, addedNodes } ) => ( type === 'attributes' ? [ target === root ? document.body : target ] : [ ...addedNodes ].filter( ( node ) => node.nodeType === 1 ) ) ) );
		for ( const node of nodes ) {
			if ( node.isConnected && ! bar.contains( node ) && ! [ ...nodes ].some( ( other ) => other !== node && other.contains( node ) ) ) {
				all( node );
			}
		}
	} ).observe( root, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'class', 'hidden', 'open', 'aria-expanded', 'aria-hidden' ] } );
} )();
