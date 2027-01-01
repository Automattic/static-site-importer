/**
 * Sends a form from the design's own review of the message.
 *
 * Some designs first show visitors what they wrote, with buttons to copy, save
 * or go back. That runs as the design made it, and one more button there sends
 * the message. Which part it is, is seen from what appears on the page. If
 * nothing to use appears, the message goes at that press.
 */
( function () {
	const forms = new WeakMap();
	const asked = 'imported-design-asked';
	const words = ( node ) => node.textContent.trim();

	function isSeen( node ) {
		const box = node.getBoundingClientRect();
		return (
			box.width > 1 &&
			box.height > 1 &&
			( ! node.checkVisibility || node.checkVisibility( { visibilityProperty: true, opacityProperty: true } ) )
		);
	}

	const seen = () => [ ...document.body.querySelectorAll( '*' ) ].filter( isSeen );

	/**
	 * Take the fields WordPress needs out of the form until it is sent. A design
	 * that lists everything in its form would show them to the visitor.
	 */
	function stateOf( form ) {
		let state = forms.get( form );
		if ( ! state ) {
			const ours = form.querySelector( '[data-imported]' );
			state = { turn: 0, ours: [ ...ours.children ].map( ( field ) => [ field.name, field.value ] ) };
			ours.remove();
			form.submit = () => send( form, state );
			forms.set( form, state );
		}
		return state;
	}

	/** Everything the visitor has filled in, then ours, with the names of the choices the form offers. */
	function values( form, state ) {
		state.asked = state.asked || window.importedDesignAsked( form );
		return [ ...new FormData( form ) ]
			.filter( ( pair ) => typeof pair[ 1 ] === 'string' )
			.concat( state.ours.map( ( [ name, value ] ) => [ name, name === asked ? state.asked : value ] ) );
	}

	function send( form, state ) {
		if ( state.going ) {
			return;
		}
		const now = values( form, state );
		state.going = true;
		if ( state.button ) {
			state.button.disabled = true;
		}
		// What was reviewed, unless the visitor has changed the form since. The design may have emptied it.
		const pairs = state.sent && ( JSON.stringify( now ) === state.after || ! state.after ) ? state.sent : now;
		const post = document.createElement( 'form' );
		post.method = 'post';
		post.action = form.getAttribute( 'action' );
		post.hidden = true;
		for ( const [ name, value ] of pairs ) {
			const input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			post.append( input );
		}
		document.body.append( post );
		HTMLFormElement.prototype.submit.call( post );
	}

	/** Buttons and links of a part. One in the middle of a sentence or in a corner, such as a cross, is no neighbour. */
	function controls( part, own ) {
		return [ ...part.querySelectorAll( 'button,a[href]' ) ].filter(
			( node ) =>
				node !== own &&
				isSeen( node ) &&
				/\p{L}/u.test( words( node ) ) &&
				! /absolute|fixed/.test( getComputedStyle( node ).position ) &&
				! [ ...node.parentNode.childNodes ].some( ( next ) => next.nodeType === 3 && next.data.trim() )
		);
	}

	function makeButton( form ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.textContent = form.dataset.sendLabel || window.importedDesignSend || 'Send message';
		return button;
	}

	/** Look like the form's own button, which other rules of the design may apply to. */
	function dress( button, form ) {
		const model = form.querySelector( 'button:not([type=button]):not([type=reset]),input[type=submit]' );
		if ( ! model ) {
			return;
		}
		button.className = model.className;
		const icon = model.querySelector( 'svg,img' );
		if ( icon && ! button.querySelector( 'svg,img' ) ) {
			const first = [ ...model.childNodes ].find( ( node ) => node.nodeType === 1 || node.data?.trim() );
			button[ first === icon ? 'prepend' : 'append' ]( ...( first === icon ? [ icon.cloneNode( true ), ' ' ] : [ ' ', icon.cloneNode( true ) ] ) );
		}
	}

	function place( button, part, form ) {
		button.remove();
		const near = controls( part, button );
		const last = near.pop();
		const widths = () => [ ...near, last ].map( ( node ) => Math.round( node?.getBoundingClientRect().width ) ).join();
		const was = widths();
		const text = part.querySelector( 'textarea[readonly]' );
		if ( last ) {
			last.after( button );
		} else if ( text && isSeen( text ) ) {
			( text.closest( 'label' ) || text ).after( button );
		} else {
			return false;
		}
		button.style.cssText = 'margin:0;width:auto;max-width:100%;position:static;float:none';
		button.style.flexShrink = '0';
		dress( button, form );
		if ( last ) {
			const row = last.parentElement;
			if ( row !== part && ( widths() !== was || row.scrollWidth > row.clientWidth + 1 || button.getBoundingClientRect().right > document.documentElement.clientWidth ) ) {
				row.after( button );
			}
			const next = last.getBoundingClientRect();
			const bottom = Math.max( ...[ ...near, last ].map( ( node ) => node.getBoundingClientRect().bottom ) );
			const box = button.getBoundingClientRect();
			if ( box.top < next.bottom - 4 ) {
				button.style.marginInlineStart = Math.max( 0, 12 - Math.abs( box.left - next.right ) ) + 'px';
			}
			if ( button.getBoundingClientRect().top >= bottom - 4 ) {
				button.style.marginInlineStart = '0';
				button.style.marginTop = Math.max( 0, 12 - ( button.getBoundingClientRect().top - bottom ) ) + 'px';
			}
		} else {
			button.style.marginTop = '12px';
		}
		return isSeen( button );
	}

	/** Whether this form is sent from its review. Called when it is submitted, before the design's script. */
	window.importedDesignReview = function ( event ) {
		const form = event.target;
		const state = stateOf( form );
		if ( state.going ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			return true;
		}
		const turn = ++state.turn;
		const before = new Set( seen() );
		const wasValid = ! form.matches( ':invalid' );
		state.asked = window.importedDesignAsked( form );
		state.sent = values( form, state );
		state.after = '';

		const look = ( wait ) => {
			if ( turn !== state.turn || state.going ) {
				return;
			}
			if ( ! event.defaultPrevented ) {
				send( form, state );
				return;
			}
			state.after = state.after || JSON.stringify( values( form, state ) );
			const now = seen();
			const fresh = now.filter( ( node ) => ! before.has( node ) );
			// The design did not take it.
			if ( ( wasValid && form.matches( ':invalid' ) ) || form.querySelector( '[aria-invalid=true]' ) || fresh.some( ( node ) => node.getAttribute( 'role' ) === 'alert' ) ) {
				return;
			}
			if ( state.button && isSeen( state.button ) ) {
				state.button.disabled = false;
				return;
			}
			const added = new Set( fresh );
			for ( const part of fresh ) {
				if ( added.has( part.parentElement ) || part.contains( form ) ) {
					continue;
				}
				const button = state.button || makeButton( form );
				if ( place( button, part, form ) ) {
					button.disabled = false;
					state.button = button;
					button.onclick = ( press ) => {
						press.stopPropagation();
						send( form, state );
					};
					return;
				}
				button.remove();
			}
			if ( wait.length ) {
				setTimeout( look, wait[ 0 ], wait.slice( 1 ) );
			} else {
				send( form, state );
			}
		};
		// The browser must not send it by itself, as the choices would be missing.
		window.addEventListener(
			'submit',
			( last ) => {
				if ( last === event && ! event.defaultPrevented ) {
					event.preventDefault();
					send( form, state );
				}
			},
			{ once: true }
		);
		setTimeout( look, 0, [ 100, 300, 600 ] );
		return true;
	};

	document.querySelectorAll( 'form[data-send=wordpress][data-send-step=review]' ).forEach( stateOf );

	// Back from the next page: the same message cannot go again, a new one can.
	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted ) {
			for ( const form of document.forms ) {
				const state = forms.get( form );
				if ( state ) {
					state.going = false;
				}
			}
		}
	} );
} )();
