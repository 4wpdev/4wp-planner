/* global fwppSwimlanes, jQuery, wp */
/**
 * Swimlanes: paths of later posts, tooltips, search pickers.
 */
( function () {
	'use strict';

	var board = document.querySelector( '.fwpp-sl-board' );

	// List: order of swimlanes, by dragging or with the arrow keys on the handle.
	var list = document.querySelector( '.fwpp-sl-list tbody' );

	function saveOrder() {
		var ids = Array.prototype.map.call( list.querySelectorAll( 'tr[data-id]' ), function ( row ) {
			return Number( row.dataset.id );
		} );
		window.fetch( fwppSwimlanes.order, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': fwppSwimlanes.nonce },
			body: JSON.stringify( { ids: ids } )
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( res.status );
			}
			list.classList.remove( 'is-unsaved' );
			wp.a11y.speak( fwppSwimlanes.saved );
		} ).catch( function () {
			list.classList.add( 'is-unsaved' );
			list.dataset.message = fwppSwimlanes.unsaved;
			wp.a11y.speak( fwppSwimlanes.unsaved, 'assertive' );
		} );
	}

	if ( list && list.querySelector( '.fwpp-sl-sort' ) ) {
		jQuery( list ).sortable( {
			axis: 'y',
			handle: '.fwpp-sl-sort button',
			cancel: '',
			placeholder: 'fwpp-sl-place',
			forcePlaceholderSize: true,
			// A row outside the table flow loses the widths of its cells.
			helper: function ( e, row ) {
				row.children().each( function () {
					jQuery( this ).width( jQuery( this ).width() );
				} );
				return row;
			},
			start: function ( e, ui ) {
				ui.placeholder.html( '<td colspan="' + ui.item.children().length + '"></td>' ).height( ui.item.outerHeight() );
			},
			stop: function ( e, ui ) {
				ui.item.children().css( 'width', '' );
			},
			update: saveOrder
		} );
		list.addEventListener( 'keydown', function ( e ) {
			var button = e.target.closest( '.fwpp-sl-sort button' );
			var row = button && button.closest( 'tr' );
			if ( ! row || ( 'ArrowUp' !== e.key && 'ArrowDown' !== e.key ) ) {
				return;
			}
			e.preventDefault();
			if ( 'ArrowUp' === e.key && row.previousElementSibling ) {
				list.insertBefore( row, row.previousElementSibling );
			} else if ( 'ArrowDown' === e.key && row.nextElementSibling ) {
				list.insertBefore( row.nextElementSibling, row );
			} else {
				return;
			}
			button.focus();
			saveOrder();
		} );
	}

	// Publications that lead to a page of this board: { path, dot, row, to }.
	var leads = [];

	// Dashed paths: from the row of a material on the site to its later posts on platforms.
	function drawPaths() {
		var ns = 'http://www.w3.org/2000/svg';
		var old = board.parentNode.querySelector( '.fwpp-sl-paths' );
		var svg = document.createElementNS( ns, 'svg' );
		var box = board.getBoundingClientRect();
		if ( old ) {
			old.remove();
		}
		svg.setAttribute( 'class', 'fwpp-sl-paths' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'width', box.width );
		svg.setAttribute( 'height', box.height );
		svg.style.left = board.offsetLeft + 'px';
		svg.style.top = board.offsetTop + 'px';
		board.querySelectorAll( 'tr.is-later' ).forEach( function ( row ) {
			var id = row.dataset.material;
			var from = board.querySelector( 'tr.is-origin[data-material="' + id + '"] .fwpp-sl-source' );
			if ( ! from || ! row.offsetParent || ! from.offsetParent ) {
				return; // Not on the board or filtered out.
			}
			var a = from.getBoundingClientRect();
			row.querySelectorAll( '.fwpp-sl-lane .fwpp-sl-dot' ).forEach( function ( dot ) {
				var b = dot.getBoundingClientRect();
				var x1 = a.right - box.left;
				var y1 = a.top + a.height / 2 - box.top;
				var x2 = b.left - box.left;
				var y2 = b.top + b.height / 2 - box.top;
				var bend = Math.max( 24, ( x2 - x1 ) / 2 );
				var path = document.createElementNS( ns, 'path' );
				path.setAttribute( 'd', 'M' + x1 + ' ' + y1 + ' C' + ( x1 + bend ) + ' ' + y1 + ' ' + ( x2 - bend ) + ' ' + y2 + ' ' + x2 + ' ' + y2 );
				path.setAttribute( 'data-material', id );
				svg.append( path );
			} );
		} );

		leads = [];
		svg.insertAdjacentHTML( 'afterbegin', '<defs><marker id="fwpp-sl-arrow" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M0 0L8 4L0 8z"/></marker></defs>' );
		board.querySelectorAll( '[data-promotes]' ).forEach( function ( dot ) {
			var to = board.querySelector( 'tr.is-origin[data-material="' + dot.dataset.promotes + '"]' );
			if ( ! to || ! to.offsetParent || ! dot.offsetParent ) {
				return;
			}
			var a = to.querySelector( '.fwpp-sl-source' ).getBoundingClientRect();
			var b = dot.getBoundingClientRect();
			var x1 = a.right - box.left;
			var y1 = a.top + a.height / 2 - box.top;
			var x2 = b.left + b.width / 2 - box.left;
			var y2 = ( b.top > a.top ? b.top : b.bottom ) - box.top;
			var path = document.createElementNS( ns, 'path' );
			path.setAttribute( 'class', 'is-promo' );
			path.setAttribute( 'marker-start', 'url(#fwpp-sl-arrow)' );
			path.setAttribute( 'd', 'M' + x1 + ' ' + y1 + ' C' + ( x1 + ( x2 - x1 ) * 0.7 ) + ' ' + y1 + ' ' + x2 + ' ' + ( y1 + ( y2 - y1 ) * 0.4 ) + ' ' + x2 + ' ' + y2 );
			svg.append( path );
			leads.push( { path: path, dot: dot, row: dot.closest( 'tr' ), to: to } );
		} );
		board.parentNode.append( svg );
	}

	// A dot shows its own page; a material shows all pages it leads to, a page shows all that lead to it.
	function highlight( id, dot ) {
		board.classList.toggle( 'has-on', !! id );
		board.parentNode.querySelectorAll( '[data-material]' ).forEach( function ( el ) {
			el.classList.toggle( 'is-on', !! id && el.getAttribute( 'data-material' ) === id );
		} );
		leads.forEach( function ( lead ) {
			var on = !! id && ( dot ? lead.dot === dot : lead.row.dataset.material === id || lead.to.dataset.material === id );
			lead.path.classList.toggle( 'is-on', on );
			if ( on ) {
				lead.row.classList.add( 'is-on' );
				lead.to.classList.add( 'is-on' );
			}
		} );
	}

	if ( board ) {
		var tip = document.createElement( 'div' );
		var pinned = null;
		var shift = { x: 0, y: 0 };
		tip.className = 'fwpp-sl-tip';
		tip.tabIndex = -1;
		tip.hidden = true;
		document.body.append( tip );

		var part = function ( tag, text, name ) {
			var el = document.createElement( tag );
			el.textContent = text;
			if ( name ) {
				el.className = name;
			}
			return el;
		};

		// Content: the card of a material or the lines of a dot; the last row is links and the pin hint.
		var fill = function ( el ) {
			var foot;
			// The dot of the Google index: keywords on hover, the whole card when pinned.
			var id = el.dataset.card || ( pinned === el && el.dataset.indexDot );
			tip.textContent = '';
			tip.classList.toggle( 'is-card', !! id );
			var head = !! el.closest( 'thead' );
			tip.classList.toggle( 'is-name', head );
			if ( head ) {
				tip.textContent = el.dataset.tip;
				return;
			}
			if ( id ) {
				var card = document.querySelector( '[data-card-of="' + id + '"]' ).cloneNode( true );
				tip.append.apply( tip, Array.from( card.childNodes ) );
				foot = tip.querySelector( '.fwpp-sl-foot' );
			} else {
				el.dataset.tip.split( '\n' ).forEach( function ( line, i ) {
					tip.append( part( i ? 'div' : 'strong', line ) );
				} );
				foot = part( 'p', '', 'fwpp-sl-foot' );
				if ( el.href ) {
					var link = part( 'a', fwppSwimlanes.open );
					link.href = el.href;
					link.target = '_blank';
					link.rel = 'noopener';
					foot.append( link );
				}
				tip.append( foot );
			}
			foot.append( part( 'span', fwppSwimlanes.pin, 'fwpp-sl-hint' ) );
		};

		var place = function ( el ) {
			var at = el.getBoundingClientRect();
			var size = tip.getBoundingClientRect();
			var left = Math.max( 8, Math.min( at.left + Math.min( at.width, 320 ) / 2 - size.width / 2, window.innerWidth - size.width - 8 ) );
			var top = at.bottom + 10;
			if ( top + size.height > window.innerHeight - 8 ) {
				top = at.top - size.height - 10;
				if ( top < 40 ) {
					// No room above or below: beside the element.
					top = Math.max( 40, window.innerHeight - size.height - 8 );
					left = at.right + 16 + size.width < window.innerWidth ? at.right + 16 : Math.max( 8, at.left - size.width - 16 );
				}
			}
			tip.style.left = left + 'px';
			tip.style.top = top + 'px';
			shift = { x: left - at.left, y: top - at.top };
		};

		var open = function ( el ) {
			var row = el.closest( 'tr[data-material]' );
			highlight( row ? row.dataset.material : '', el.closest( '[data-promotes]' ) );
			fill( el );
			tip.hidden = false;
			place( el );
		};

		var hide = function () {
			if ( ! pinned ) {
				tip.hidden = true;
				highlight( '' );
			}
		};

		var unpin = function () {
			var back = pinned && tip.contains( document.activeElement ) ? pinned : null;
			pinned = null;
			tip.classList.remove( 'is-pinned' );
			tip.removeAttribute( 'role' );
			hide();
			if ( back ) {
				back.focus();
				hide();
			}
		};

		var pin = function ( el, focus ) {
			pinned = el;
			open( el );
			tip.classList.add( 'is-pinned' );
			tip.setAttribute( 'role', 'dialog' );
			tip.setAttribute( 'aria-label', tip.querySelector( 'strong' ).textContent );
			var close = part( 'button', fwppSwimlanes.close );
			close.type = 'button';
			close.addEventListener( 'click', unpin );
			tip.querySelector( '.fwpp-sl-hint' ).replaceWith( close );
			if ( focus ) {
				tip.focus();
			}
		};

		var show = function ( e ) {
			if ( pinned ) {
				return;
			}
			var row = e.target.closest( 'tr[data-material]' );
			var el = e.target.closest( '[data-tip], [data-card]' );
			if ( el ) {
				open( el );
				return;
			}
			tip.hidden = true;
			highlight( row ? row.dataset.material : '' );
		};

		board.addEventListener( 'mouseover', show );
		board.addEventListener( 'focusin', show );
		board.addEventListener( 'mouseleave', hide );
		board.addEventListener( 'focusout', hide );
		board.addEventListener( 'keydown', function ( e ) {
			var el = e.target.closest( '[role="button"]' );
			if ( el && ( e.key === 'Enter' || e.key === ' ' ) ) {
				e.preventDefault();
				pin( el, true );
			}
		} );
		// Send a page to search engines: one from the card, all that are on from the row.
		var send = function ( button ) {
			var id = button.dataset.send;
			var body = { post_id: Number( id ) };
			if ( button.dataset.provider ) {
				body.provider = button.dataset.provider;
			}
			var same = function ( fn ) {
				document.querySelectorAll( button.dataset.provider ? '[data-send="' + id + '"][data-provider="' + button.dataset.provider + '"]' : '.fwpp-sl-tools [data-send="' + id + '"]' ).forEach( fn );
			};
			var done = function ( ok, lines, results ) {
				var text = lines.join( '\n' );
				same( function ( el ) {
					el.disabled = false;
					el.classList.remove( 'is-busy' );
				} );
				Object.keys( results ).forEach( function ( key ) {
					document.querySelectorAll( '[data-send="' + id + '"][data-provider="' + key + '"]' ).forEach( function ( el ) {
						el.classList.toggle( 'is-sent', results[ key ].ok );
						el.classList.toggle( 'is-failed', ! results[ key ].ok );
						el.title = results[ key ].message;
					} );
				} );
				document.querySelectorAll( '[data-send-of="' + id + '"]' ).forEach( function ( box ) {
					var note = box.querySelector( 'small' ) || box.appendChild( document.createElement( 'small' ) );
					note.textContent = text;
					note.title = text;
					note.classList.toggle( 'is-failed', ! ok );
				} );
				if ( ! button.dataset.provider ) {
					button.classList.toggle( 'is-sent', ok );
					button.classList.toggle( 'is-failed', ! ok );
					button.dataset.tip = text;
					button.removeAttribute( 'title' );
					if ( ! pinned ) {
						open( button );
					}
				}
				wp.a11y.speak( text, ok ? 'polite' : 'assertive' );
			};
			same( function ( el ) {
				el.disabled = true;
				el.classList.add( 'is-busy' );
			} );
			window.fetch( fwppSwimlanes.send, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': fwppSwimlanes.nonce },
				body: JSON.stringify( body )
			} ).then( function ( res ) {
				return res.json();
			} ).then( function ( data ) {
				var results = data.results || {};
				var keys = Object.keys( results );
				done( keys.length > 0 && keys.every( function ( key ) {
					return results[ key ].ok;
				} ), keys.length ? keys.map( function ( key ) {
					return ( results[ key ].ok ? '✓ ' : '✗ ' ) + fwppSwimlanes.engines[ key ] + ': ' + results[ key ].message;
				} ) : [ data.message || fwppSwimlanes.failed ], results );
			} ).catch( function () {
				done( false, [ fwppSwimlanes.failed ], {} );
			} );
		};

		// Check the Google index of a page now: Search Console URL inspection through 4WP SEO Helper.
		var check = function ( button ) {
			var id = button.dataset.check;
			var all = function ( selector, fn ) {
				document.querySelectorAll( selector ).forEach( fn );
			};
			var day = function ( value ) {
				var at = value ? new Date( value ) : null;
				return at && ! isNaN( at ) ? ( '0' + at.getDate() ).slice( -2 ) + '.' + ( '0' + ( at.getMonth() + 1 ) ).slice( -2 ) + '.' + at.getFullYear() : '—';
			};
			var done = function ( state, text, crawled ) {
				all( '[data-check="' + id + '"]', function ( el ) {
					el.disabled = false;
					el.classList.remove( 'is-busy' );
				} );
				all( '[data-index-of="' + id + '"]', function ( el ) {
					el.textContent = text;
					el.title = text;
					el.classList.toggle( 'is-failed', 'error' === state );
				} );
				if ( 'error' === state ) {
					wp.a11y.speak( text, 'assertive' );
					return state;
				}
				all( '[data-crawled-of="' + id + '"]', function ( el ) {
					el.textContent = day( crawled );
					el.title = el.textContent;
				} );
				all( '[data-index-dot="' + id + '"]', function ( el ) {
					el.classList.remove( 'is-good', 'is-failed', 'is-scheduled' );
					el.classList.add( 'is-' + state );
					var lines = ( el.dataset.tip || '' ).split( '\n' );
					lines[ lines.length - 1 ] = text;
					el.dataset.tip = lines.join( '\n' );
					el.setAttribute( 'aria-label', el.dataset.tip );
				} );
				wp.a11y.speak( text, 'polite' );
				return state;
			};
			all( '[data-check="' + id + '"]', function ( el ) {
				el.disabled = true;
				el.classList.add( 'is-busy' );
			} );
			return window.fetch( fwppSwimlanes.check + ( fwppSwimlanes.check.indexOf( '?' ) < 0 ? '?' : '&' ) + 'inspect=1&post_id=' + Number( id ), {
				headers: { 'X-WP-Nonce': fwppSwimlanes.nonce }
			} ).then( function ( res ) {
				return res.json();
			} ).then( function ( data ) {
				var found = data.inspect || {};
				var text = ( found.coverage || '' ) + ' ' + ( found.verdict || '' );
				if ( ! data.ready || ( found.error && ! found.coverage && ! found.verdict ) ) {
					return done( 'error', found.error || data.message || fwppSwimlanes.noCheck, '' );
				}
				var state = ! text.trim() ? 'scheduled' : ( /indexed/i.test( text ) && ! /not indexed|excluded/i.test( text ) ? 'good' : 'failed' );
				return done( state, fwppSwimlanes.index[ state ] + ( 'failed' === state && found.coverage ? ': ' + found.coverage : '' ), found.lastCrawl );
			} ).catch( function () {
				return done( 'error', fwppSwimlanes.noCheck, '' );
			} );
		};

		// The same check for every page that is not indexed or not checked yet, one after another.
		var recheck = board.querySelector( '.fwpp-sl-recheck' );
		if ( recheck ) {
			var waiting = function () {
				var found = {};
				board.querySelectorAll( '[data-index-dot]:not(.is-good)' ).forEach( function ( dot ) {
					var button = document.querySelector( '[data-check="' + dot.dataset.indexDot + '"]' );
					// Lessons take part only while they are open.
					if ( button && ! dot.closest( 'tr' ).hidden ) {
						found[ dot.dataset.indexDot ] = button;
					}
				} );
				return Object.keys( found ).map( function ( id ) {
					return found[ id ];
				} );
			};
			var label = function ( count, text ) {
				recheck.querySelector( 'span' ).textContent = count;
				recheck.dataset.tip = text;
				recheck.setAttribute( 'aria-label', text );
				if ( ! pinned && ! tip.hidden && recheck.matches( ':hover' ) ) {
					open( recheck );
				}
			};
			var ready = function ( note ) {
				var count = waiting().length;
				label( count, ( note ? note + '\n' : '' ) + fwppSwimlanes.recheck.replace( '%d', count ) );
				// Not "disabled": the tooltip with the result has to work.
				recheck.setAttribute( 'aria-disabled', String( ! count ) );
				return count;
			};
			recheck.hidden = ! ready( '' );
			recheck.addEventListener( 'click', function () {
				if ( 'true' === recheck.getAttribute( 'aria-disabled' ) ) {
					return;
				}
				var queue = waiting();
				var total = queue.length;
				var good = 0;
				var bad = 0;
				recheck.setAttribute( 'aria-disabled', 'true' );
				recheck.classList.add( 'is-busy' );
				var next = function () {
					var at = total - queue.length;
					var button = queue.shift();
					if ( ! button ) {
						var note = fwppSwimlanes.checked.replace( '%1$d', total - bad ).replace( '%2$d', good ).replace( '%3$d', bad );
						recheck.classList.remove( 'is-busy' );
						ready( note );
						wp.a11y.speak( note, 'polite' );
						return;
					}
					label( ( at + 1 ) + '/' + total, fwppSwimlanes.checking.replace( '%1$d', at + 1 ).replace( '%2$d', total ) );
					check( button ).then( function ( state ) {
						good += 'good' === state ? 1 : 0;
						bad += 'error' === state ? 1 : 0;
						next();
					} );
				};
				next();
			} );
		}

		// Lessons of a module: closed at first, the open ones are remembered in this browser.
		var kids = board.querySelectorAll( '.fwpp-sl-kids' );
		var opened = [];
		var setKids = function () {
			board.querySelectorAll( 'tr[data-kid-of]' ).forEach( function ( row ) {
				row.hidden = opened.indexOf( row.dataset.kidOf ) < 0;
			} );
			kids.forEach( function ( button ) {
				button.setAttribute( 'aria-expanded', String( button.dataset.kids.split( ',' ).every( function ( id ) {
					return opened.indexOf( id ) >= 0;
				} ) ) );
			} );
			if ( recheck && ! recheck.classList.contains( 'is-busy' ) ) {
				recheck.hidden = ! ready( '' );
			}
			drawPaths();
		};
		kids.forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var ids = button.dataset.kids.split( ',' );
				var close = 'true' === button.getAttribute( 'aria-expanded' );
				opened = opened.filter( function ( id ) {
					return ids.indexOf( id ) < 0;
				} ).concat( close ? [] : ids );
				setKids();
				try {
					window.localStorage.setItem( 'fwppSwimlaneLessons', opened.join( ',' ) );
				} catch ( err ) {} // Storage may be off: the buttons still work.
			} );
		} );
		if ( kids.length ) {
			try {
				opened = ( window.localStorage.getItem( 'fwppSwimlaneLessons' ) || '' ).split( ',' ).filter( Boolean );
			} catch ( err ) {}
			setKids();
		}

		// A click pins; the page opens from the tooltip or with Ctrl / Cmd + click.
		document.addEventListener( 'click', function ( e ) {
			var checker = e.target.closest( '[data-check]' );
			if ( checker ) {
				check( checker );
				return;
			}
			var button = e.target.closest( '[data-send]' );
			if ( button ) {
				send( button );
				return;
			}
			if ( tip.contains( e.target ) || e.ctrlKey || e.metaKey || e.shiftKey ) {
				return;
			}
			var el = board.contains( e.target ) ? e.target.closest( 'td [data-tip], [data-card]' ) : null;
			if ( ! el ) {
				if ( pinned ) {
					unpin();
				}
				return;
			}
			e.preventDefault();
			if ( pinned === el ) {
				unpin();
			} else {
				pin( el, e.detail === 0 );
			}
		} );
		window.addEventListener( 'scroll', function ( e ) {
			if ( ! pinned ) {
				hide();
			} else if ( ! tip.contains( e.target ) ) {
				// A pinned tooltip moves with its row.
				var at = pinned.getBoundingClientRect();
				tip.style.left = at.left + shift.x + 'px';
				tip.style.top = at.top + shift.y + 'px';
			}
		}, true );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				unpin();
			}
		} );
		new ResizeObserver( function () {
			drawPaths();
			if ( pinned ) {
				highlight( pinned.closest( 'tr' ).dataset.material, pinned.closest( '[data-promotes]' ) );
				place( pinned );
			}
		} ).observe( board );
	}

	// All, published or planned materials: remembered in this browser.
	var filters = document.querySelectorAll( '.fwpp-sl-filter button' );
	if ( board && filters.length ) {
		var setFilter = function ( value ) {
			board.classList.toggle( 'is-published-only', 'published' === value );
			board.classList.toggle( 'is-planned-only', 'planned' === value );
			filters.forEach( function ( button ) {
				button.setAttribute( 'aria-pressed', String( button.dataset.filter === value ) );
			} );
			drawPaths();
		};
		filters.forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				setFilter( button.dataset.filter );
				try {
					window.localStorage.setItem( 'fwppSwimlaneFilter', button.dataset.filter );
				} catch ( err ) {} // Storage may be off: the filter still works.
			} );
		} );
		try {
			setFilter( window.localStorage.getItem( 'fwppSwimlaneFilter' ) || '' );
		} catch ( err ) {}
	}

	// Page position and focus keyword: folded or not, remembered in this browser.
	var fold = document.querySelector( '.fwpp-sl-fold' );
	if ( board && fold ) {
		var setFold = function ( on ) {
			board.parentNode.classList.toggle( 'is-folded', on );
			fold.setAttribute( 'aria-expanded', String( ! on ) );
			fold.setAttribute( 'aria-label', on ? fold.dataset.show : fold.dataset.hide );
			drawPaths();
		};
		fold.addEventListener( 'click', function () {
			var on = ! board.parentNode.classList.contains( 'is-folded' );
			setFold( on );
			try {
				window.localStorage.setItem( 'fwppSwimlaneFold', on ? '1' : '' );
			} catch ( err ) {} // Storage may be off: the button still works.
		} );
		try {
			setFold( '1' === window.localStorage.getItem( 'fwppSwimlaneFold' ) );
		} catch ( err ) {}
	}

	// WordPress adds a product without a reload and clears only visible text fields: clear the rest.
	var addForm = document.getElementById( 'addtag' );
	if ( addForm ) {
		jQuery( document ).on( 'ajaxSuccess', function ( e, xhr, settings ) {
			if ( String( settings.data ).indexOf( 'action=add-tag' ) === -1 || xhr.responseText.indexOf( '<wp_error' ) !== -1 ) {
				return;
			}
			addForm.reset();
			addForm.querySelectorAll( '.fwpp-sl-picked' ).forEach( function ( el ) {
				el.textContent = '';
			} );
		} );
	}

	document.querySelectorAll( '.fwpp-sl-picker' ).forEach( function ( root ) {
		var input = root.querySelector( 'input[type="search"]' );
		var list = root.querySelector( '.fwpp-sl-results' );
		var picked = root.querySelector( '.fwpp-sl-picked' );
		var many = root.dataset.many === '1';
		var timer = 0;
		var turn = 0;

		function close() {
			list.hidden = true;
			list.textContent = '';
		}

		function message( text ) {
			list.textContent = '';
			var li = document.createElement( 'li' );
			li.textContent = text;
			list.append( li );
			list.hidden = false;
		}

		function pick( row ) {
			var has = Array.prototype.some.call( picked.querySelectorAll( 'input' ), function ( el ) {
				return el.value === row.value;
			} );
			if ( ! many ) {
				picked.textContent = '';
			}
			if ( ! has || ! many ) {
				var chip = document.createElement( 'span' );
				var field = document.createElement( 'input' );
				var remove = document.createElement( 'button' );
				chip.className = 'fwpp-sl-pick';
				chip.textContent = row.label;
				field.type = 'hidden';
				field.name = root.dataset.name + '[]';
				field.value = row.value;
				remove.type = 'button';
				remove.textContent = '×';
				remove.setAttribute( 'aria-label', fwppSwimlanes.remove );
				chip.append( field, remove );
				picked.append( chip );
			}
			input.value = '';
			close();
			// One value only: the field is hidden (CSS) until the value is removed.
			( many ? input : picked.querySelector( 'button' ) ).focus();
		}

		// Values that are already here: chips, terms found automatically, checked materials.
		function added() {
			var from = root.dataset.kind === 'term' ? '[name="fwpp_sl_auto[]"]:checked' : '[name="fwpp_sl_on[]"]:checked, [name="fwpp_sl_add[]"], [name="fwpp_sl_course[]"], [name="fwpp_sl_main[]"]';
			var fields = Array.from( picked.querySelectorAll( 'input' ) );
			// The main material may be one of the materials.
			if ( root.dataset.name !== 'fwpp_sl_main' ) {
				fields = fields.concat( Array.from( document.querySelectorAll( from ) ) );
			}
			return fields.map( function ( el ) {
				return el.value;
			} );
		}

		function search() {
			var mine = ++turn;
			var url = new URL( fwppSwimlanes.search );
			url.searchParams.set( 'q', input.value.trim() );
			url.searchParams.set( 'kind', root.dataset.kind );
			fetch( url, { headers: { 'X-WP-Nonce': fwppSwimlanes.nonce } } )
				.then( function ( res ) {
					if ( ! res.ok ) {
						throw new Error( res.status );
					}
					return res.json();
				} )
				.then( function ( rows ) {
					if ( mine !== turn ) {
						return;
					}
					if ( ! rows.length ) {
						message( fwppSwimlanes.nothing );
						return;
					}
					var have = added();
					rows = rows.filter( function ( row ) {
						return have.indexOf( row.value ) === -1;
					} );
					if ( ! rows.length ) {
						message( fwppSwimlanes.added );
						return;
					}
					list.textContent = '';
					rows.forEach( function ( row ) {
						var li = document.createElement( 'li' );
						var button = document.createElement( 'button' );
						button.type = 'button';
						button.textContent = row.label;
						button.addEventListener( 'click', function () {
							pick( row );
						} );
						li.append( button );
						list.append( li );
					} );
					list.hidden = false;
				} )
				.catch( function () {
					if ( mine === turn ) {
						message( fwppSwimlanes.error );
					}
				} );
		}

		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			turn++;
			if ( input.value.trim().length < 2 ) {
				close();
				return;
			}
			timer = setTimeout( search, 250 );
		} );
		input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				close();
			} else if ( e.key === 'Enter' && input.value.trim() !== '' ) {
				// Enter takes the first result instead of sending the form.
				e.preventDefault();
				var first = list.querySelector( 'button' );
				if ( first ) {
					first.click();
				}
			}
		} );
		picked.addEventListener( 'click', function ( e ) {
			if ( e.target.tagName === 'BUTTON' ) {
				e.target.parentNode.remove();
				input.focus();
			}
		} );
		document.addEventListener( 'click', function ( e ) {
			if ( ! root.contains( e.target ) ) {
				close();
			}
		} );
	} );
} )();
