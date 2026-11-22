/* global fwppPlanner */
/**
 * Gaps page — visualises publish-hub gaps.json (material × platform). Read-only.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'fwpp-gaps' );
	if ( ! root ) {
		return;
	}

	var data = null;
	var filter = { q: '', series: '', type: '', view: 'drafts' };
	var KNOWN = [ 'posted', 'ready', 'draft', 'missing' ];
	var collapsed = {};
	try {
		collapsed = JSON.parse( window.localStorage.getItem( 'fwppGapsCollapsed' ) || '{}' ) || {};
	} catch ( e ) {
		collapsed = {};
	}

	function saveCollapsed() {
		try {
			window.localStorage.setItem( 'fwppGapsCollapsed', JSON.stringify( collapsed ) );
		} catch ( e ) {}
	}

	function esc( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str == null ? '' : String( str );
		return div.innerHTML;
	}

	function load( refresh ) {
		root.setAttribute( 'aria-busy', 'true' );
		return fetch( fwppPlanner.root + 'gaps' + ( refresh ? '?refresh=1' : '' ), {
			headers: { 'X-WP-Nonce': fwppPlanner.nonce },
		} )
			.then( function ( res ) {
				return res.json().then( function ( body ) {
					if ( ! res.ok ) {
						throw new Error( body && body.message ? body.message : 'API error' );
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				data = body;
				render();
			} )
			.catch( function ( err ) {
				root.innerHTML = '<div class="notice notice-error inline"><p>' + esc( err.message ) + '</p></div>';
			} )
			.finally( function () {
				root.removeAttribute( 'aria-busy' );
			} );
	}

	function sync( button ) {
		button.disabled = true;
		button.textContent = 'Syncing…';
		fetch( fwppPlanner.root + 'gaps/sync', {
			method: 'POST',
			headers: { 'X-WP-Nonce': fwppPlanner.nonce },
		} )
			.then( function ( res ) {
				return res.json().then( function ( body ) {
					if ( ! res.ok ) {
						throw new Error( body && body.message ? body.message : 'API error' );
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				data = body;
				render();
			} )
			.catch( function ( err ) {
				button.disabled = false;
				button.textContent = 'Sync platforms';
				window.console.error( err );
				var note = document.createElement( 'span' );
				note.className = 'fwpp-gaps__sync-error';
				note.textContent = err.message;
				button.after( note );
			} );
	}

	function platforms() {
		return Object.keys( data.summary || {} );
	}

	function statusClass( s ) {
		return 'fwpp-gap--' + ( KNOWN.indexOf( s ) > -1 ? s : 'other' );
	}

	function counts() {
		var c = { posted: 0, ready: 0, draft: 0, missing: 0, other: 0 };
		data.items.forEach( function ( it ) {
			Object.keys( it.platforms || {} ).forEach( function ( p ) {
				var s = it.platforms[ p ];
				c[ KNOWN.indexOf( s ) > -1 ? s : 'other' ]++;
			} );
		} );
		return c;
	}

	function hasDraft( it ) {
		return Object.keys( it.platforms || {} ).some( function ( p ) {
			var s = it.platforms[ p ];
			return s !== 'posted' && s !== 'missing';
		} );
	}

	function visible() {
		var q = filter.q.toLowerCase();
		return data.items.filter( function ( it ) {
			if ( filter.series && ( it.series || '—' ) !== filter.series ) {
				return false;
			}
			if ( filter.type && it.type !== filter.type ) {
				return false;
			}
			if ( filter.view === 'drafts' && ! hasDraft( it ) ) {
				return false;
			}
			if ( filter.view === 'gaps' && ! ( it.missing || [] ).length ) {
				return false;
			}
			if ( q && ( ( it.package || '' ) + ' ' + ( it.path || '' ) ).toLowerCase().indexOf( q ) === -1 ) {
				return false;
			}
			return true;
		} );
	}

	function options( values, current, allLabel ) {
		var html = '<option value="">' + esc( allLabel ) + '</option>';
		values.forEach( function ( v ) {
			html += '<option value="' + esc( v ) + '"' + ( v === current ? ' selected' : '' ) + '>' + esc( v ) + '</option>';
		} );
		return html;
	}

	function uniq( key ) {
		var seen = {};
		data.items.forEach( function ( it ) {
			seen[ it[ key ] || '—' ] = true;
		} );
		return Object.keys( seen ).sort();
	}

	function renderStats() {
		var c = counts();
		var html = '<div class="fwpp-gaps__stats">';
		html += '<div class="fwpp-gaps__stat"><strong>' + esc( data.total ) + '</strong><span>materials</span></div>';
		[ 'posted', 'ready', 'draft', 'missing' ].forEach( function ( s ) {
			html += '<div class="fwpp-gaps__stat ' + statusClass( s ) + '"><strong>' + c[ s ] + '</strong><span>' + s + '</span></div>';
		} );
		return html + '</div>';
	}

	function renderBars() {
		var html = '<table class="fwpp-gaps__bars"><tbody>';
		platforms().forEach( function ( p ) {
			var s = data.summary[ p ];
			var total = ( s.posted + s.pending + s.missing ) || 1;
			html += '<tr><th>' + esc( p ) + '</th><td><div class="fwpp-gaps__bar">';
			[ [ 'posted', s.posted ], [ 'ready', s.pending ], [ 'missing', s.missing ] ].forEach( function ( part ) {
				if ( part[ 1 ] ) {
					html += '<span class="' + statusClass( part[ 0 ] ) + '" style="width:' + ( part[ 1 ] / total * 100 ) + '%" title="' + esc( part[ 0 ] === 'ready' ? 'pending' : part[ 0 ] ) + ': ' + part[ 1 ] + '">' + part[ 1 ] + '</span>';
				}
			} );
			html += '</div></td></tr>';
		} );
		return html + '</tbody></table>';
	}

	function renderToolbar() {
		var views = [ [ 'drafts', 'With drafts' ], [ 'gaps', 'With gaps' ], [ 'all', 'All' ] ];
		var html = '<div class="fwpp-gaps__toolbar">';
		html += '<input type="search" class="regular-text" data-f="q" placeholder="Search package / path" value="' + esc( filter.q ) + '">';
		html += '<select data-f="series">' + options( uniq( 'series' ), filter.series, 'All series' ) + '</select>';
		html += '<select data-f="type">' + options( uniq( 'type' ), filter.type, 'All types' ) + '</select>';
		html += '<span class="fwpp-gaps__views">';
		views.forEach( function ( v ) {
			html += '<button type="button" class="button' + ( filter.view === v[ 0 ] ? ' button-primary' : '' ) + '" data-view="' + v[ 0 ] + '">' + v[ 1 ] + '</button>';
		} );
		html += '</span>';
		html += '<button type="button" class="button" data-refresh>Refresh</button>';
		if ( data.can_sync ) {
			html += '<button type="button" class="button" data-sync title="Dev only: platforms.json from 4WP Social → Platforms, then gaps.py">Sync platforms</button>';
		}
		return html + '</div>';
	}

	function head( p ) {
		var icon = ( data.icons || {} )[ p ];
		return icon ? '<span class="fwpp-gaps__icon">' + icon + '</span>' : esc( p.replace( /\.(com|to|dev|app|social)$/, '' ) );
	}

	function typeIcon( type ) {
		var t = ( data.type_icons || {} )[ type ];
		if ( ! t ) {
			return esc( type );
		}
		return '<span class="dashicons ' + esc( t.icon ) + '" title="' + esc( t.label + ' (' + type + ')' ) + '" aria-label="' + esc( t.label ) + '"></span>';
	}

	function renderMatrix() {
		var rows = visible();
		var cols = platforms();
		var html = '<p class="fwpp-gaps__count">' + rows.length + ' / ' + data.items.length + '</p>';
		html += '<table class="widefat striped fwpp-gaps__matrix"><colgroup><col class="fwpp-gaps__c-material"><col class="fwpp-gaps__c-series"><col class="fwpp-gaps__c-type">';
		cols.forEach( function () {
			html += '<col>';
		} );
		html += '</colgroup><thead><tr><th>Material</th><th>Series</th><th>Type</th>';
		cols.forEach( function ( p ) {
			html += '<th class="fwpp-gaps__col" title="' + esc( p ) + '">' + head( p ) + '</th>';
		} );
		html += '</tr></thead><tbody>';

		var groups = {};
		var orderKeys = [];
		rows.forEach( function ( it ) {
			if ( ! groups[ it.type ] ) {
				groups[ it.type ] = [];
				orderKeys.push( it.type );
			}
			groups[ it.type ].push( it );
		} );
		var prefer = [ 'video', 'post', 'page', 'lms_course' ];
		orderKeys.sort( function ( a, b ) {
			var ia = prefer.indexOf( a ), ib = prefer.indexOf( b );
			return ( ia < 0 ? 99 : ia ) - ( ib < 0 ? 99 : ib ) || ( a < b ? -1 : 1 );
		} );

		orderKeys.forEach( function ( type ) {
			var t = ( data.type_icons || {} )[ type ];
			var closed = !! collapsed[ type ];
			html += '<tr class="fwpp-gaps__group' + ( closed ? ' is-collapsed' : '' ) + '"><th colspan="' + ( 3 + cols.length ) + '">'
				+ '<button type="button" class="fwpp-gaps__toggle" data-group="' + esc( type ) + '" aria-expanded="' + ( closed ? 'false' : 'true' ) + '">'
				+ '<span class="dashicons dashicons-arrow-' + ( closed ? 'right' : 'down' ) + '-alt2" aria-hidden="true"></span>'
				+ typeIcon( type ) + ' ' + esc( t ? t.label : type ) + ' <span class="fwpp-gaps__group-count">' + groups[ type ].length + '</span></button></th></tr>';
			if ( ! closed ) {
				groups[ type ].forEach( renderRow );
			}
		} );

		return html + '</tbody></table>';

		function renderRow( it ) {
			var label = it.title || it.package || it.path;
			var name = it.url
				? '<a href="' + esc( it.url ) + '" target="_blank" rel="noopener">' + esc( label ) + '</a>'
				: esc( label );
			html += '<tr><td class="fwpp-gaps__material"><code>' + esc( it.package || it.path ) + '</code><strong>' + name + '</strong></td>';
			html += '<td>' + esc( it.series || '—' ) + '</td><td class="fwpp-gaps__type">' + typeIcon( it.type ) + '</td>';
			cols.forEach( function ( p ) {
				var s = ( it.platforms || {} )[ p ];
				html += s
					? '<td class="fwpp-gap ' + statusClass( s ) + '" title="' + esc( p + ': ' + s ) + '">' + esc( s ) + '</td>'
					: '<td class="fwpp-gap fwpp-gap--na" title="' + esc( p ) + ': n/a">·</td>';
			} );
			html += '</tr>';
		}
	}

	function render() {
		var meta = '<p class="description">Generated: ' + esc( data.generated_at ) + ' · platforms snapshot: ' + esc( data.platforms_snapshot || '—' ) + ' · <code>' + esc( data.source ) + '</code></p>';
		root.innerHTML = meta + renderStats() + renderBars() + renderToolbar() + '<div data-matrix>' + renderMatrix() + '</div>';
	}

	root.addEventListener( 'input', function ( e ) {
		var f = e.target.getAttribute( 'data-f' );
		if ( f ) {
			filter[ f ] = e.target.value;
			root.querySelector( '[data-matrix]' ).innerHTML = renderMatrix();
		}
	} );

	root.addEventListener( 'click', function ( e ) {
		var toggle = e.target.closest( '[data-group]' );
		if ( toggle ) {
			var g = toggle.getAttribute( 'data-group' );
			if ( collapsed[ g ] ) {
				delete collapsed[ g ];
			} else {
				collapsed[ g ] = true;
			}
			saveCollapsed();
			root.querySelector( '[data-matrix]' ).innerHTML = renderMatrix();
			return;
		}
		var view = e.target.getAttribute( 'data-view' );
		if ( view ) {
			filter.view = view;
			render();
			return;
		}
		if ( e.target.hasAttribute( 'data-sync' ) ) {
			sync( e.target );
			return;
		}
		if ( e.target.hasAttribute( 'data-refresh' ) ) {
			load( true );
		}
	} );

	load( false );
} )();
