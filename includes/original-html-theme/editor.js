/**
 * Helps the editor's canvas only; the page and its blocks do not need it.
 */
( function ( wp ) {
	const { select, dispatch, subscribe } = wp.data;
	const BLOCKS = 'core/block-editor';
	const prepared = new WeakSet();
	let shown = [];
	let selected = null;
	let timer;

	const canvas = () => document.querySelector( 'iframe[name="editor-canvas"]' )?.contentDocument;

	/** The design's attributes on html and body, so its rules for them apply. */
	function frame( doc ) {
		for ( const [ element, attributes ] of [ [ doc.documentElement, window.importedDesign.html ], [ doc.body, window.importedDesign.body ] ] ) {
			for ( const [ name, value ] of Object.entries( attributes ) ) {
				if ( name === 'class' ) {
					element.classList.add( ...value.split( /\s+/ ).filter( Boolean ) );
				} else if ( ! [ 'id', 'style' ].includes( name ) && ! name.startsWith( 'on' ) ) {
					element.setAttribute( name, value );
				}
			}
		}
		// Only the icons' drawings are needed here, nothing that runs.
		const icons = new DOMParser().parseFromString( window.importedDesign.sprite, 'text/html' ).body;
		icons.querySelectorAll( 'script, iframe, object, embed, foreignObject' ).forEach( ( node ) => node.remove() );
		for ( const node of icons.querySelectorAll( '*' ) ) {
			for ( const { name, value } of [ ...node.attributes ] ) {
				if ( name.startsWith( 'on' ) || /^\s*javascript:/i.test( value ) ) {
					node.removeAttribute( name );
				}
			}
		}
		const box = doc.createElement( 'div' );
		box.append( ...icons.childNodes );
		doc.body.append( box );
	}

	/**
	 * An HTML block has no box of its own, as that would change the layout. It
	 * answers with the box of what is inside, so the toolbar and scrolling find it.
	 */
	function measure( doc ) {
		const element = doc.defaultView.Element.prototype;
		const { getBoundingClientRect, scrollIntoView } = element;
		const inner = ( node ) => {
			if ( ! node.dataset?.block || doc.defaultView.getComputedStyle( node ).display !== 'contents' ) {
				return node;
			}
			return (
				[ ...node.querySelectorAll( '*' ) ].find( ( child ) => {
					const box = getBoundingClientRect.call( child );
					return box.width > 0 && box.height > 0;
				} ) || node
			);
		};
		element.getBoundingClientRect = function () {
			return getBoundingClientRect.call( inner( this ) );
		};
		element.scrollIntoView = function ( ...options ) {
			return scrollIntoView.apply( inner( this ), options );
		};
	}

	/**
	 * A photo of the design has the size the design gives it. Core's block writes
	 * `height:auto` and the file's own size on every photo; the page has neither.
	 */
	function photo( image ) {
		const block = select( BLOCKS ).getBlockAttributes( image.closest( '[data-block]' )?.dataset.block );
		const original = block?.metadata?.original;
		if ( ! original?.src ) {
			return;
		}
		image.toggleAttribute( 'data-design-photo', true );
		const own = image.ownerDocument.createElement( 'img' );
		own.style.cssText = original.attrs?.style ?? '';
		for ( const name of new Set( [ 'width', 'height', 'aspect-ratio', 'object-fit', 'object-position', ...own.style ] ) ) {
			const value = own.style.getPropertyValue( name );
			// What is marked important was put there to show a hidden photo.
			if ( ! image.style.getPropertyPriority( name ) && image.style.getPropertyValue( name ) !== value ) {
				image.style.setProperty( name, value );
			}
		}
		// Core's stylesheet overrules a height written on the tag; editor.css gives it back.
		const height = block.url === original.src ? original.attrs?.height : image.hasAttribute( 'height' ) && original.attrs?.height && image.getAttribute( 'height' );
		const wanted = height ? String( height ).replace( /^\d+(\.\d+)?$/, '$&px' ) : '';
		if ( image.style.getPropertyValue( '--design-photo-height' ) !== wanted ) {
			image.style.setProperty( '--design-photo-height', wanted );
		}
		for ( const side of [ 'width', 'height' ] ) {
			const value = original.attrs?.[ side ];
			if ( value === undefined ) {
				image.removeAttribute( side );
			} else if ( block.url === original.src && image.getAttribute( side ) !== value ) {
				image.setAttribute( side, value );
			}
		}
	}

	/**
	 * Words and a tag side by side in a row are one text here, so the row would
	 * have one thing in it. Such a text is a row itself, like the one it is in.
	 */
	function rows( doc ) {
		const styles = doc.defaultView.getComputedStyle;
		for ( const text of doc.querySelectorAll( '.is-inline-text' ) ) {
			const things = [ ...text.childNodes ].filter( ( node ) => ( node.nodeType === 1 ? ! node.matches( 'br,[data-rich-text-placeholder]' ) : node.nodeType === 3 && node.data.replace( /\ufeff/g, '' ).trim() ) );
			const slot = text.parentElement;
			let row = slot;
			while ( row && styles( row ).display === 'contents' ) {
				row = row.parentElement;
			}
			const kind = things.length > 1 && things.some( ( node ) => node.nodeType === 1 ) && /^(inline-)?(flex|grid)$/.exec( styles( row ).display )?.[ 2 ];
			const alone = slot.matches( 'wp-inner-block-slot' ) && [ ...row.childNodes ].every( ( node ) => node.contains( text ) || ( node.nodeType === 3 ? ! node.data.trim() : node.nodeType !== 1 ) );
			const value = kind && ( alone || kind === 'flex' ) ? kind + ( alone ? ' alone' : '' ) : null;
			if ( text.getAttribute( 'data-design-row' ) !== value ) {
				if ( value ) {
					text.setAttribute( 'data-design-row', value );
				} else {
					text.removeAttribute( 'data-design-row' );
				}
			}
		}
	}

	/** Core lets every text it edits break over lines. One the design keeps on a line stays on it. */
	function lines( doc ) {
		const texts = [ ...doc.querySelectorAll( '[data-block].rich-text,[data-block] .rich-text' ) ].map( ( node ) => [ node, node.style.whiteSpace ] );
		texts.forEach( ( [ node ] ) => ( node.style.whiteSpace = '' ) );
		const kept = texts.map( ( [ node ] ) => /^(nowrap|pre)$/.test( doc.defaultView.getComputedStyle( node ).whiteSpace ) );
		texts.forEach( ( [ node, value ], index ) => {
			node.style.whiteSpace = value;
			node.toggleAttribute( 'data-design-line', kept[ index ] );
		} );
	}

	/** Keep photos and rows as the page has them, also after core draws a block again. */
	function match( doc ) {
		const view = doc.defaultView;
		const all = '.wp-block-image img';
		let wait;
		const shape = () => {
			lines( doc );
			rows( doc );
		};
		const later = () => {
			view.clearTimeout( wait );
			wait = view.setTimeout( shape, 50 );
		};
		doc.querySelectorAll( all ).forEach( photo );
		shape();
		new view.MutationObserver( ( changes ) => {
			const found = new Set();
			for ( const { target, type, addedNodes } of changes ) {
				if ( type === 'attributes' ) {
					if ( target.matches( all ) ) {
						found.add( target );
					}
					continue;
				}
				later();
				for ( const node of addedNodes ) {
					if ( node.nodeType === 1 ) {
						( node.matches( all ) ? [ node ] : node.querySelectorAll( all ) ).forEach( ( image ) => found.add( image ) );
					}
				}
			}
			found.forEach( photo );
		} ).observe( doc.body, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'style', 'width', 'height', 'src' ] } );
		view.addEventListener( 'resize', later );
		doc.addEventListener( 'load', ( event ) => event.target.matches?.( 'link' ) && later(), true );
	}

	/**
	 * Chrome moves words typed at either end of a link out of it, and Enter does
	 * nothing where a block cannot be split. Put the words in ourselves.
	 */
	function type( doc, event, text ) {
		const { clientId, attributeKey, offset } = select( BLOCKS ).getSelectionStart();
		const end = select( BLOCKS ).getSelectionEnd();
		if ( ! clientId || attributeKey !== 'content' || end.clientId !== clientId || end.offset !== offset ) {
			return;
		}
		const element = doc.querySelector( `[data-block="${ clientId }"]` );
		if ( ! element ) {
			return;
		}
		const rich = wp.richText;
		const value = rich.create( { html: String( select( BLOCKS ).getBlockAttributes( clientId ).content ) } );
		const length = value.text.length;
		if ( text === '\n' ) {
			const parent = select( BLOCKS ).getBlockRootClientId( clientId );
			if ( parent && select( BLOCKS ).canInsertBlockType( 'core/paragraph', parent ) ) {
				return;
			}
		} else {
			const isLink = ( formats ) => ( formats ?? [] ).some( ( format ) => format.type === 'core/link' );
			const atEdge = length && ( offset === 0 || offset === length );
			if ( ! atEdge || ! ( element.parentElement?.closest( 'a[href]' ) || isLink( value.formats[ 0 ] ) || isLink( value.formats[ length - 1 ] ) ) ) {
				return;
			}
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		const added = rich.create( { text } );
		const formats = value.formats[ offset ? offset - 1 : 0 ];
		if ( formats ) {
			for ( let i = 0; i < added.text.length; i++ ) {
				added.formats[ i ] = formats;
			}
		}
		const html = rich.toHTMLString( { value: rich.insert( value, added, offset, offset ) } );
		dispatch( BLOCKS ).updateBlockAttributes( clientId, { content: rich.RichTextData ? rich.RichTextData.fromHTMLString( html ) : html } );
		dispatch( BLOCKS ).selectionChange( clientId, 'content', offset + added.text.length, offset + added.text.length );
	}

	function prepare( doc ) {
		frame( doc );
		measure( doc );
		match( doc );
		const view = doc.defaultView;

		// Links and buttons are edited here, not followed.
		doc.addEventListener( 'click', ( event ) => event.target.closest?.( 'a,button,summary,label' ) && event.preventDefault(), true );
		doc.addEventListener( 'beforeinput', ( event ) => event.inputType === 'insertText' && event.data && type( doc, event, event.data ), true );
		doc.addEventListener( 'keydown', ( event ) => event.key === 'Enter' && ! event.metaKey && ! event.ctrlKey && type( doc, event, '\n' ), true );

		// A space typed in a button's words is a space, not a press.
		for ( const name of [ 'keydown', 'keyup' ] ) {
			doc.addEventListener(
				name,
				( event ) => {
					if ( event.key !== ' ' || ! event.target.isContentEditable || ! event.target.closest( 'button,summary' ) ) {
						return;
					}
					event.preventDefault();
					if ( name === 'keydown' ) {
						doc.execCommand( 'insertText', false, ' ' );
					}
				},
				true
			);
		}

		// A click on something lying over a photo picks the photo.
		doc.addEventListener( 'click', ( event ) => {
			if ( event.target.closest?.( '[contenteditable=true],img' ) ) {
				return;
			}
			const photo = [ ...( event.target.querySelectorAll?.( '.wp-block-image img' ) ?? [] ) ]
				.filter( ( image ) => {
					const box = image.getBoundingClientRect();
					const within = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
					return within && +view.getComputedStyle( image ).opacity > 0.1;
				} )
				.pop();
			if ( photo ) {
				setTimeout( () => dispatch( BLOCKS ).selectBlock( photo.closest( '[data-block]' ).dataset.block ) );
			}
		} );

		// The header and footer can be edited in the page.
		const loosen = () =>
			doc.querySelectorAll( '[data-block][inert]' ).forEach( ( node ) => {
				if ( select( BLOCKS ).getBlockEditingMode( node.dataset.block ) === 'default' ) {
					node.removeAttribute( 'inert' );
				}
			} );
		loosen();
		[ 300, 1000, 2500 ].forEach( ( delay ) => setTimeout( loosen, delay ) );
		new view.MutationObserver( loosen ).observe( doc.body, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'inert' ] } );

		// Parts the design's script would fade in stay visible, as no script runs here.
		setTimeout( () => {
			for ( const node of doc.querySelectorAll( '.is-root-container *' ) ) {
				const style = view.getComputedStyle( node );
				if ( +style.opacity < 0.1 && ! [ 'absolute', 'fixed' ].includes( style.position ) ) {
					node.style.setProperty( 'opacity', '1', 'important' );
					node.style.setProperty( 'transform', 'none', 'important' );
				}
			}
		}, 1500 );
	}

	/** What is picked is shown, even if the page hides it until a script opens it. */
	function reveal( doc, clientId ) {
		shown.forEach( ( [ node, css ] ) => ( node.style.cssText = css ) );
		shown = [];
		const block = clientId && doc.querySelector( `[data-block="${ clientId }"]` );
		if ( ! block ) {
			return;
		}
		for ( let node = ( block.matches( '.wp-block-image' ) && block.querySelector( 'img' ) ) || block; node && node !== doc.body; node = node.parentElement ) {
			const style = doc.defaultView.getComputedStyle( node );
			const changes = {};
			if ( style.display === 'none' ) {
				changes.display = 'block';
			}
			if ( +style.opacity < 0.1 ) {
				changes.opacity = '1';
				if ( style.position === 'absolute' ) {
					changes[ 'z-index' ] = '1';
				}
			}
			if ( style.visibility === 'hidden' ) {
				changes.visibility = 'visible';
			}
			if ( Object.keys( changes ).length ) {
				shown.push( [ node, node.style.cssText ] );
				for ( const name in changes ) {
					node.style.setProperty( name, changes[ name ], 'important' );
				}
			}
		}
	}

	wp.domReady( () =>
		subscribe( () => {
			clearTimeout( timer );
			timer = setTimeout( () => {
				const doc = canvas();
				if ( ! doc?.body ) {
					return;
				}
				if ( ! prepared.has( doc ) ) {
					prepared.add( doc );
					prepare( doc );
				}
				const clientId = select( BLOCKS ).getSelectedBlockClientId();
				if ( clientId !== selected ) {
					selected = clientId;
					reveal( doc, clientId );
				}
			}, 60 );
		} )
	);
} )( window.wp );
