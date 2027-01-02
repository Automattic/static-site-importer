/**
 * Shows visitors what became of their message, thanks or an error.
 *
 * The page is new after sending. Where the form can be seen again, the words in
 * it are brought into view. Where it cannot, such as in a pop-up that is closed
 * now, they are shown on the page itself.
 */

/* global getComputedStyle, innerWidth, MutationObserver */
( function () {
	const usable = 'button,a,summary,label,[role=button],[role=tab],[role=menuitem],[role=link],[onclick],input[type=button],input[type=checkbox],input[type=radio]';
	const wait = ( time ) => new Promise( ( done ) => setTimeout( done, time ) );

	// Resolves to whether something became true in time.
	async function until( test, time ) {
		const end = performance.now() + time;
		while ( ! test() ) {
			if ( performance.now() > end ) {
				return false;
			}
			await wait( 40 );
		}
		return true;
	}

	// Whether a node is drawn, and not cut off by a folded or shifted part around it.
	function isShown( node ) {
		if ( getComputedStyle( node ).display === 'contents' ) {
			return [ ...node.children ].some( isShown );
		}
		const box = node.getBoundingClientRect();
		if ( box.width <= 1 || box.height <= 1 || box.right <= 1 || box.left >= innerWidth - 1 || ( node.checkVisibility && ! node.checkVisibility( { visibilityProperty: true, opacityProperty: true } ) ) ) {
			return false;
		}
		for ( let part = node.parentElement; part && part !== document.body; part = part.parentElement ) {
			const style = getComputedStyle( part );
			if ( /hidden|clip/.test( style.overflowX + style.overflowY ) ) {
				const edge = part.getBoundingClientRect();
				if ( Math.min( box.right, edge.right ) - Math.max( box.left, edge.left ) <= 1 || Math.min( box.bottom, edge.bottom ) - Math.max( box.top, edge.top ) <= 1 ) {
					return false;
				}
			}
			if ( style.position === 'fixed' || part.matches( ':modal' ) ) {
				break;
			}
		}
		return true;
	}

	// Whether the words of a node can be read where the page now stands: nothing over them, not dimmed.
	function isRead( node ) {
		let solid = 1;
		for ( let part = node; part; part = part.parentElement ) {
			solid *= getComputedStyle( part ).opacity;
		}
		const range = document.createRange();
		range.selectNodeContents( node );
		const line = [ ...range.getClientRects() ].find( ( box ) => box.width > 1 && box.height > 1 );
		if ( ! line || solid < 0.6 || ! isShown( node ) ) {
			return false;
		}
		const isPassedThrough = getComputedStyle( node ).pointerEvents === 'none';
		return [ 0.1, 0.5, 0.9 ].every( ( part ) => {
			const top = document.elementFromPoint( line.left + line.width * part, line.top + line.height / 2 );
			return top && ( node.contains( top ) || ( isPassedThrough && top.contains( node ) ) );
		} );
	}

	// The browser also scrolls parts that hide what does not fit, such as for an address with a `#`, and no visitor can scroll those back.
	// Puts the parts around a node back, and gives how far that moved it down the page.
	function putBack( node ) {
		let shift = 0;
		for ( let part = node.parentElement; part && part !== document.body; part = part.parentElement ) {
			const { overflowX, overflowY, position } = getComputedStyle( part );
			if ( overflowY === 'hidden' ) {
				shift += part.scrollTop;
				part.scrollTo( { top: 0, behavior: 'instant' } );
			}
			if ( overflowX === 'hidden' ) {
				part.scrollTo( { left: 0, behavior: 'instant' } );
			}
			if ( position === 'fixed' ) {
				return 0;
			}
		}
		return shift;
	}

	function bring( node ) {
		node.scrollIntoView( { block: 'center', behavior: 'instant' } );
		window.scrollBy( { top: putBack( node ), behavior: 'instant' } );
	}

	const isGrid = ( { display } ) => display.endsWith( 'grid' );
	const isRow = ( { display, flexDirection } ) => display.endsWith( 'flex' ) && flexDirection.startsWith( 'row' );
	const isBesideOthers = ( part ) => part !== document.body && [ isRow, isGrid, ( { display } ) => display === 'contents' ].some( ( test ) => test( getComputedStyle( part.parentElement ) ) );
	// As wide as what it stands in, which does not get wider for it.
	const fill = ( line ) => Object.assign( line.style, { boxSizing: 'border-box', width: '0', minWidth: '100%' } );
	// What a row of a form looked like before it got a line below it.
	const rows = new WeakMap();

	// Gives a line the full width below the fields, in a form that is a row. Not when that changes the fields or what stands beside the form.
	function wrap( line, form ) {
		const parts = [ ...form.children, ...form.parentElement.children ].filter( ( part ) => part !== line );
		const measure = () => parts.map( ( part ) => {
			const { x, width, height } = part.getBoundingClientRect();
			return [ x, width, part.parentElement === form ? height : 0 ];
		} );
		const before = measure();
		const { alignItems, columnGap, width } = getComputedStyle( form );
		const own = form.getAttribute( 'style' );
		form.append( line );
		fill( line );
		Object.assign( line.style, { flex: '0 0 100%', marginInlineEnd: `calc(-1 * ${ columnGap === 'normal' ? '0px' : columnGap })` } );
		form.style.setProperty( 'flex-wrap', 'wrap', 'important' );
		form.style.setProperty( 'align-content', /center|end/.test( alignItems ) ? alignItems : 'flex-start', 'important' );
		rows.set( line, () => ( own === null ? form.removeAttribute( 'style' ) : form.setAttribute( 'style', own ) ) );
		const isSame = () => {
			const after = measure();
			return form.offsetWidth && before.every( ( sizes, part ) => sizes.every( ( size, i ) => Math.abs( size - after[ part ][ i ] ) <= 1 ) );
		};
		if ( isSame() ) {
			return true;
		}
		// A row that may wrap can also get narrower than its fields, which it could not before.
		form.style.setProperty( 'min-width', width, 'important' );
		if ( isSame() ) {
			return true;
		}
		takeAway( line );
		return false;
	}

	function takeAway( line ) {
		line?.remove();
		line?.removeAttribute( 'style' );
		rows.get( line )?.();
		rows.delete( line );
	}

	// Puts a line below the fields of a form. In a row it would take their room.
	function putBelow( line, form ) {
		takeAway( line );
		const style = getComputedStyle( form );
		if ( isRow( style ) && isBesideOthers( form ) && wrap( line, form ) ) {
			return;
		}
		form.append( line );
		for ( let part = form; part !== document.body; part = part.parentElement ) {
			const around = getComputedStyle( part );
			if ( isGrid( around ) && ! around.gridAutoFlow.startsWith( 'column' ) ) {
				fill( line );
				line.style.gridColumn = '1 / -1';
				return;
			}
			if ( around.display !== 'contents' && ! isGrid( around ) && ! isRow( around ) ) {
				if ( part === form && isBesideOthers( form ) ) {
					fill( line );
				}
				return;
			}
			part.after( line );
		}
	}

	// Whether the form is in view, or comes into it once it is scrolled to, as some designs have it.
	async function reveal( form ) {
		for ( let part = form.parentElement; part; part = part.parentElement ) {
			if ( part.localName === 'details' ) {
				part.open = true;
			}
		}
		if ( ! isShown( form ) && form.getBoundingClientRect().height > 1 ) {
			bring( form );
			await until( () => isShown( form ), 500 );
		}
		return isShown( form );
	}

	// The words on the page itself, over everything else.
	function notice( words, close ) {
		const box = document.createElement( 'div' );
		const text = document.createElement( 'span' );
		const button = document.createElement( 'button' );
		text.textContent = words;
		text.setAttribute( 'role', 'status' );
		button.type = 'button';
		button.textContent = '×';
		button.setAttribute( 'aria-label', close );
		button.onclick = () => box.remove();
		box.append( text, button );
		const set = ( node, style ) => Object.entries( style ).forEach( ( [ name, value ] ) => node.style.setProperty( name, value, 'important' ) );
		const plain = { all: 'initial', 'box-sizing': 'border-box', color: '#1e1e1e', 'font-family': 'inherit', 'font-size': '16px', 'line-height': '1.5' };
		set( box, { ...plain, 'font-family': getComputedStyle( document.body ).fontFamily, position: 'fixed', inset: '24px 16px auto', margin: '0 auto', width: 'fit-content', 'max-width': 'min(560px, calc(100vw - 32px))', 'max-height': '60vh', overflow: 'auto', display: 'flex', gap: '16px', 'align-items': 'flex-start', padding: '16px 20px', background: '#fff', border: '1px solid #1e1e1e', 'border-radius': '4px', 'box-shadow': '0 4px 24px rgb(0 0 0 / 30%)', 'z-index': '2147483647' } );
		set( text, { ...plain, display: 'block' } );
		set( button, { ...plain, 'font-size': '24px', 'line-height': '24px', width: '24px', 'text-align': 'center', cursor: 'pointer', 'flex-shrink': '0' } );
		document.body.append( box );
		if ( box.showPopover ) {
			box.popover = 'manual';
			box.showPopover();
		}
		return box;
	}

	// The line each form got from us.
	const lines = new WeakMap();
	// Ends what was said before.
	let stop = () => {};

	// Say what became of the message. The design's script may write in the same
	// place when the page starts, or a moment later, so the words are kept there
	// until the visitor uses the form again. Then the place is the design's.
	function say( words, close, form = document.querySelector( 'form[data-answered]' ) ) {
		if ( ! form ) {
			return;
		}
		stop();
		// A line with more than words in it is the design's to fill.
		const find = () => [ ...form.querySelectorAll( '[role=status]' ) ].find( ( node ) => node !== own && ! node.children.length );
		let last = words;
		let left = 1000;
		let isOver = false;
		let isShared = false;
		let own = lines.get( form ) || form.querySelector( '[data-message][data-imported]' );
		let box;
		// The theme marks the line when it writes the page.
		let line = form.querySelector( '[data-message]:not([data-imported])' ) || find();
		if ( own ) {
			own.textContent = words;
			putBelow( own, form );
			lines.set( form, own );
		}
		const watch = new MutationObserver( () => keep() );

		// Whether a line of the form can be seen once the form is.
		function hasPlace( node ) {
			for ( let part = node; part !== form; part = part.parentElement ) {
				const style = getComputedStyle( part );
				if ( style.display === 'none' || style.visibility !== getComputedStyle( form ).visibility || style.opacity === '0' ) {
					return false;
				}
			}
			return ! isShown( form ) || isShown( node );
		}

		function write( text ) {
			last = text;
			if ( line.textContent.trim() !== text ) {
				line.textContent = text;
			}
		}

		function addOwn() {
			if ( ! own?.isConnected ) {
				own = document.createElement( 'p' );
				own.setAttribute( 'role', 'status' );
				own.textContent = words;
				putBelow( own, form );
				lines.set( form, own );
			}
		}

		function keep() {
			if ( isOver || isShared ) {
				return;
			}
			if ( ! line?.isConnected ) {
				line = find();
			}
			if ( line && line.textContent.trim() !== last && --left < 0 ) {
				// Two scripts that keep correcting each other would never end. Then the words get a place of their own.
				isShared = true;
				watch.disconnect();
				addOwn();
				return;
			}
			if ( line ) {
				write( words );
			}
			if ( line && hasPlace( line ) ) {
				takeAway( own );
			} else {
				if ( line ) {
					write( '' );
				}
				addOwn();
			}
			watch.takeRecords();
		}

		const events = [ 'input', 'change', 'submit', 'click' ];
		function release( event ) {
			const part = form.closest( 'dialog' ) || form;
			const node = event.target;
			if ( ! event.isTrusted || ! node.closest || ! ( part.contains( node ) || node.form === form ) || ( event.type === 'click' && ! node.closest( usable + ',input[type=submit],input[type=reset],input[type=image]' ) ) ) {
				return;
			}
			stop();
			if ( own?.isConnected && line ) {
				const next = new MutationObserver( () => {
					if ( line.textContent.trim() && isShown( line ) ) {
						takeAway( own );
						next.disconnect();
					}
				} );
				next.observe( line, { childList: true, characterData: true, subtree: true, attributes: true } );
			}
		}

		stop = () => {
			isOver = true;
			watch.disconnect();
			events.forEach( ( name ) => window.removeEventListener( name, release, true ) );
			box?.remove();
		};

		const now = () => ( own?.isConnected ? own : line );
		let isMoving = false;
		const move = ( event ) => ( isMoving = isMoving || event.isTrusted );

		async function isSeen( time ) {
			return until( () => {
				if ( isOver || isRead( now() ) ) {
					return true;
				}
				if ( ! isMoving ) {
					bring( now() );
				}
				return isRead( now() );
			}, time );
		}

		async function show() {
			await wait( 0 );
			[ 'wheel', 'touchmove', 'keydown' ].forEach( ( name ) => window.addEventListener( name, move, { capture: true, passive: true } ) );
			putBack( form );
			const isInView = await reveal( form );
			keep();
			if ( isInView && ! isOver && ! isMoving ) {
				bring( now() );
			}
			if ( ! isInView || ! ( await isSeen( 1200 ) ) ) {
				if ( ! isOver ) {
					box = notice( words, close );
				}
				return;
			}
			// The design's script may still be starting, and fold the form away again.
			await wait( 900 );
			if ( ! isOver && ! isMoving && ! ( await isSeen( 300 ) ) ) {
				box = notice( words, close );
			}
		}

		watch.observe( form, { childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: [ 'class', 'hidden', 'style' ] } );
		events.forEach( ( name ) => window.addEventListener( name, release, true ) );
		keep();
		if ( document.readyState === 'complete' ) {
			show();
		} else {
			window.addEventListener( 'load', show );
		}
	}

	window.importedDesignMessage = { say };
} )();
