/* global fwppPlanner */
/**
 * Content Publish Plan — hub plan.json (plan.py) with edits written back to the hub:
 * queue for launch, remove, add a packaged material; copy an agent prompt for unpackaged ones.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'fwpp-publish-plan' );
	if ( ! root ) {
		return;
	}

	var state = null;

	function esc( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str == null ? '' : String( str );
		return div.innerHTML;
	}

	function api( path, body ) {
		var opts = { headers: { 'X-WP-Nonce': fwppPlanner.nonce } };
		if ( body ) {
			opts.method = 'POST';
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return fetch( fwppPlanner.root + path, opts ).then( function ( res ) {
			return res.json().then( function ( data ) {
				if ( ! res.ok ) {
					throw new Error( data && data.message ? data.message : 'API error' );
				}
				return data;
			} );
		} );
	}

	function platformIcon( key ) {
		var icon = ( state.icons || {} )[ key ];
		return icon ? '<span class="fwpp-gaps__icon">' + icon + '</span>' : '';
	}

	function typeIcon( type ) {
		var t = ( state.type_icons || {} )[ type ];
		return t ? '<span class="dashicons ' + esc( t.icon ) + '" title="' + esc( t.label ) + '" aria-label="' + esc( t.label ) + '"></span>' : esc( type );
	}

	function dayLabel( date ) {
		var d = new Date( date + 'T00:00:00Z' );
		return isNaN( d ) ? date : d.toLocaleDateString( undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' } );
	}

	function sourceUrl( it ) {
		return state.repo_url && it.path ? state.repo_url + it.path.split( '/' ).map( encodeURIComponent ).join( '/' ) : '';
	}

	function prompt( it ) {
		var src = sourceUrl( it );
		return [
			'Підготуй пакет публікації для платформи ' + it.platform + '.',
			'',
			'Матеріал: ' + ( it.title || it.package ),
			'Тип: ' + it.type + ( it.series ? ', серія: ' + it.series : '' ),
			'Джерело в хабі: ' + ( src || it.path ) + ' (original.md + meta.json)',
			it.url ? 'На сайті: ' + it.url : '',
			'',
			'Зроби:',
			'1. Текст ' + it.platform + '.md у папці матеріалу за правилами платформи.',
			'2. Перевір медіа для платформи в meta.json → platforms["' + it.platform + '"].',
			'3. Постав platforms["' + it.platform + '"].status = "ready".',
		].filter( function ( l, i, a ) {
			return l !== '' || ( a[ i - 1 ] !== '' );
		} ).join( '\n' );
	}

	function copy( text, btn ) {
		var done = function () {
			var old = btn.textContent;
			btn.textContent = 'Copied';
			setTimeout( function () {
				btn.textContent = old;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done );
			return;
		}
		var ta = document.createElement( 'textarea' );
		ta.value = text;
		document.body.appendChild( ta );
		ta.select();
		document.execCommand( 'copy' );
		ta.remove();
		done();
	}

	function inPlan() {
		var set = {};
		( state.days || [] ).forEach( function ( d ) {
			( d.items || [] ).forEach( function ( it ) {
				set[ it.package + '|' + it.platform ] = true;
			} );
		} );
		return set;
	}

	function left() {
		var taken = inPlan();
		return ( state.candidates || [] ).filter( function ( c ) {
			return ! taken[ c.package + '|' + c.platform ];
		} );
	}

	function toolbar() {
		var html = '<div class="fwpp-plan__toolbar">';
		if ( state.can_regenerate ) {
			html += '<label>Days <input type="number" min="1" max="31" value="' + Math.max( 1, ( state.days || [] ).length || 7 ) + '" class="small-text" data-days></label>'
				+ '<button type="button" class="button" data-regenerate>Regenerate plan</button>';
		}
		if ( ! state.can_edit ) {
			html += '<span class="description">Read-only: 4WP Drive and 4WP Social must be active.</span>';
		}
		return html + '</div>';
	}

	function dateInput( value ) {
		return '<input type="date" class="fwpp-plan__date" data-to value="' + esc( value || '' ) + '">';
	}

	function timeInput( value ) {
		return '<input type="time" class="fwpp-plan__time" data-time value="' + esc( value || '' ) + '">';
	}

	function actions( day, it, idx ) {
		var ref = ' data-date="' + esc( day.date ) + '" data-idx="' + idx + '"';
		var html = '';
		if ( it.status === 'scheduled' ) {
			if ( ! state.can_edit ) {
				return '<span class="description">' + esc( it.run_time || '' ) + '</span>';
			}
			return dateInput( it.run_date || day.date ) + ' ' + timeInput( it.run_time )
				+ ( it.approved
					? ' <button type="button" class="button button-small fwpp-plan__ok is-on" data-act="unapprove"' + ref + ' title="Approved — click to undo" aria-label="Undo approve">✓</button> '
					: ' <button type="button" class="button button-small button-primary fwpp-plan__ok" data-act="reschedule"' + ref + ' title="Approve with this date/time" aria-label="Approve">✓</button> ' )
				+ ( state.can_edit ? '<button type="button" class="button button-small button-link-delete" data-act="cancel"' + ref + ' title="Cancel in 4WP Social and remove" aria-label="Cancel">✕</button>' : '' );
		}
		if ( ! it.packaged ) {
			html += '<button type="button" class="button button-small" data-prompt' + ref + '>Copy prompt</button> ';
		}
		if ( state.can_edit ) {
			html += dateInput( day.date ) + ' ' + timeInput( it.time );
			html += ' <button type="button" class="button button-small button-primary fwpp-plan__ok" data-act="queue"' + ref + ( it.packaged ? ' title="Approve"' : ' disabled title="Not packaged yet"' ) + ' aria-label="Approve">✓</button>';
			html += ' <button type="button" class="button button-small button-link-delete" data-act="remove"' + ref + ' title="Remove" aria-label="Remove">✕</button>';
		}
		return html;
	}

	function dayAdd( day ) {
		if ( ! state.can_edit ) {
			return '';
		}
		return '<div class="fwpp-plan__day-add" data-day="' + esc( day.date ) + '">' + addButton() + '</div>';
	}

	function addButton() {
		return '<button type="button" class="fwpp-plan__add-btn" data-open-add><span class="dashicons dashicons-plus-alt2"></span> Add to this day</button>';
	}

	function platformOptions() {
		var count = {};
		left().forEach( function ( c ) {
			count[ c.platform ] = ( count[ c.platform ] || 0 ) + 1;
		} );
		return '<option value="">Platform…</option>' + Object.keys( count ).sort().map( function ( k ) {
			return '<option value="' + esc( k ) + '">' + esc( k ) + ' (' + count[ k ] + ')</option>';
		} ).join( '' );
	}

	function materialOptions( platform ) {
		if ( ! platform ) {
			return '<option value="">Pick a platform first</option>';
		}
		var groups = {};
		left().forEach( function ( c, i ) {
			if ( c.platform !== platform ) {
				return;
			}
			var g = c.series || 'No series';
			( groups[ g ] = groups[ g ] || [] ).push( '<option value="' + esc( c.package ) + '">' + esc( c.title ) + ' · ' + esc( c.type ) + '</option>' );
		} );
		return '<option value="">Material…</option>' + Object.keys( groups ).sort().map( function ( g ) {
			return '<optgroup label="' + esc( g ) + '">' + groups[ g ].join( '' ) + '</optgroup>';
		} ).join( '' );
	}

	function dayAddForm( date ) {
		return '<select data-add-platform>' + platformOptions() + '</select> '
			+ '<select data-add-item class="fwpp-plan__material" disabled>' + materialOptions( '' ) + '</select> '
			+ dateInput( date ) + ' ' + timeInput( '' )
			+ ' <button type="button" class="button button-small button-primary" data-add aria-label="Add">✓</button>'
			+ ' <button type="button" class="button button-small" data-close-add aria-label="Close">✕</button>';
	}

	function render() {
		var total = 0;
		var html = toolbar() + '<p class="description">Generated: ' + esc( state.generated_at ) + ( state.edited_at ? ' · edited: ' + esc( state.edited_at ) : '' )
			+ ' · scheduled: ' + esc( state.scheduled_at || '—' ) + ' · <code>' + esc( state.source ) + '</code></p>';

		html += '<div class="fwpp-plan__days">';
		( state.days || [] ).forEach( function ( day ) {
			var items = day.items || [];
			total += items.length;
			html += '<section class="fwpp-plan__day"><h2>' + esc( dayLabel( day.date ) ) + ' <span class="fwpp-gaps__group-count">' + items.length + '</span></h2>';
			if ( ! items.length ) {
				html += '<p class="description">Nothing to publish.</p>' + dayAdd( day ) + '</section>';
				return;
			}
			html += '<table class="widefat striped fwpp-plan__table"><tbody>';
			items.forEach( function ( it, idx ) {
				var title = it.title || it.package;
				var name = it.url ? '<a href="' + esc( it.url ) + '" target="_blank" rel="noopener">' + esc( title ) + '</a>' : esc( title );
				var status = it.status || 'missing';
				var src = sourceUrl( it );
				var links = ( src ? '<a href="' + esc( src ) + '" target="_blank" rel="noopener">source</a>' : '' )
					+ ( it.post_id ? ( src ? ' · ' : '' ) + '<a href="post.php?post=' + encodeURIComponent( it.post_id ) + '&action=edit">edit</a>' : '' );
				html += '<tr class="' + ( it.packaged ? '' : 'fwpp-plan__row--raw' ) + '">'
					+ '<td class="fwpp-plan__platform">' + platformIcon( it.platform ) + ' ' + esc( it.platform ) + '</td>'
					+ '<td class="fwpp-plan__status"><span class="fwpp-plan__chip fwpp-gap--' + esc( status ) + '">' + esc( status ) + '</span></td>'
					+ '<td class="fwpp-plan__type">' + typeIcon( it.type ) + '</td>'
					+ '<td class="fwpp-plan__series">' + esc( it.series || '—' ) + '</td>'
					+ '<td class="fwpp-plan__title"><strong>' + name + '</strong><code>' + esc( it.path ) + '</code>' + ( links ? ' <span class="fwpp-plan__links">' + links + '</span>' : '' ) + '</td>'
					+ '<td class="fwpp-plan__actions">' + actions( day, it, idx ) + '</td>'
					+ '</tr>';
			} );
			html += '</tbody></table>' + dayAdd( day ) + '</section>';
		} );
		html += '</div>';

		root.innerHTML = '<p class="fwpp-gaps__count">' + total + ' items · ' + ( state.days || [] ).length + ' day(s)</p>' + html;
	}

	function notice( msg ) {
		var el = document.createElement( 'div' );
		el.className = 'notice notice-error inline';
		el.innerHTML = '<p>' + esc( msg ) + '</p>';
		root.insertBefore( el, root.firstChild );
	}

	function run( promise ) {
		root.classList.add( 'is-busy' );
		promise.then( function ( data ) {
			state = data;
			render();
		} ).catch( function ( err ) {
			notice( err.message );
		} ).then( function () {
			root.classList.remove( 'is-busy' );
		} );
	}

	root.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( 'button' );
		if ( ! btn || btn.disabled ) {
			return;
		}
		var day, it;
		if ( btn.dataset.date ) {
			day = state.days.filter( function ( d ) {
				return d.date === btn.dataset.date;
			} )[ 0 ];
			it = day && day.items[ +btn.dataset.idx ];
		}
		var box;
		if ( btn.hasAttribute( 'data-prompt' ) && it ) {
			copy( prompt( it ), btn );
		} else if ( btn.dataset.act && it ) {
			var cell = btn.closest( 'td' );
			var tm = cell.querySelector( '[data-time]' );
			var to = cell.querySelector( '[data-to]' );
			run( api( 'publish-plan/item', { action: btn.dataset.act, date: day.date, package: it.package, platform: it.platform, time: tm ? tm.value : '', to: to ? to.value : '' } ) );
		} else if ( btn.hasAttribute( 'data-open-add' ) ) {
			box = btn.parentNode;
			box.classList.add( 'is-open' );
			box.innerHTML = dayAddForm( box.dataset.day );
			box.querySelector( '[data-add-platform]' ).focus();
		} else if ( btn.hasAttribute( 'data-close-add' ) ) {
			box = btn.parentNode;
			box.classList.remove( 'is-open' );
			box.innerHTML = addButton();
		} else if ( btn.hasAttribute( 'data-add' ) ) {
			box = btn.parentNode;
			var plat = box.querySelector( '[data-add-platform]' ).value;
			var pkg = box.querySelector( '[data-add-item]' ).value;
			var c = left().filter( function ( x ) {
				return x.platform === plat && x.package === pkg;
			} )[ 0 ];
			if ( ! c ) {
				notice( 'Pick a material from the list.' );
				return;
			}
			var addDate = box.querySelector( '[data-to]' ).value || box.dataset.day;
			run( api( 'publish-plan/item', { action: 'add', date: addDate, package: c.package, platform: c.platform, time: box.querySelector( '[data-time]' ).value } ) );
		} else if ( btn.hasAttribute( 'data-regenerate' ) ) {
			run( api( 'publish-plan/regenerate', { days: +root.querySelector( '[data-days]' ).value || 7 } ) );
		}
	} );

	root.addEventListener( 'change', function ( e ) {
		if ( ! e.target.hasAttribute( 'data-add-platform' ) ) {
			return;
		}
		var sel = e.target.parentNode.querySelector( '[data-add-item]' );
		sel.innerHTML = materialOptions( e.target.value );
		sel.disabled = ! e.target.value;
	} );

	run( api( 'publish-plan' ) );
} )();
