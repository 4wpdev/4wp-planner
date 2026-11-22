/**
 * Playbook page: live "one day" preview, range outputs, ordered lists. No REST: the form posts normally.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'fwpp-pb-form' );
	if ( ! form ) {
		return;
	}

	var day = document.getElementById( 'fwpp-pb-day' );
	var facts = document.getElementById( 'fwpp-pb-facts' );

	function val( name ) {
		var el = form.querySelector( '[name="' + name + '"]' );
		return el ? el : null;
	}

	function num( name ) {
		var el = val( name );
		return el ? parseInt( el.value, 10 ) || 0 : 0;
	}

	function labelsOf( selector ) {
		return Array.prototype.map.call( form.querySelectorAll( selector ), function ( input ) {
			return input.nextElementSibling ? input.nextElementSibling.textContent.trim() : input.value;
		} );
	}

	function li( text ) {
		var el = document.createElement( 'li' );
		el.textContent = text;
		return el;
	}

	function render() {
		var total = num( 'per_day_total' );
		var n = num( 'videos_then_text' );
		var videoNames = labelsOf( 'input[name="video_types[]"]:checked' );
		var status = ( val( 'status_order' ).value || '' ).split( ',' );
		var order = ( val( 'order' ).value || '' ).split( ',' );

		day.innerHTML = '';
		var slots = [];
		while ( slots.length < total ) {
			for ( var i = 0; i < n && slots.length < total; i++ ) {
				slots.push( 'video' );
			}
			if ( slots.length < total ) {
				slots.push( 'text' );
			}
			if ( ! n && ! slots.length ) {
				break;
			}
		}
		slots.forEach( function ( kind ) {
			var row = document.createElement( 'li' );
			row.className = 'is-' + kind;
			var icon = document.createElement( 'span' );
			icon.className = 'dashicons ' + ( 'video' === kind ? 'dashicons-video-alt3' : 'dashicons-media-text' );
			var name = document.createElement( 'span' );
			name.className = 'fwpp-pb-day__kind';
			name.textContent = 'video' === kind ? ( videoNames.join( ' / ' ) || 'Video' ) : 'Text';
			var meta = document.createElement( 'span' );
			meta.className = 'fwpp-pb-day__meta';
			meta.textContent = 'first: ' + ( status[ 0 ] || '—' );
			row.append( icon, name, meta );
			day.appendChild( row );
		} );

		facts.innerHTML = '';
		facts.append(
			li( 'Up to ' + num( 'per_platform_per_day' ) + ' per platform, ' + num( 'per_series_per_day' ) + ' of one series on a platform' ),
			li( 'In a series: ' + order.join( ' → ' ) ),
			li( val( 'require_site_url' ).checked ? 'Only materials with a page on the site' : 'Materials without a site page allowed' ),
			li( val( 'published_at_not_future' ).checked ? 'Future site dates wait' : 'Future site dates allowed' )
		);
	}

	form.addEventListener( 'input', function ( e ) {
		if ( 'range' === e.target.type ) {
			var out = e.target.parentNode.querySelector( 'output' );
			if ( out ) {
				out.textContent = e.target.value;
			}
		}
		render();
	} );

	form.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-move]' );
		if ( ! btn ) {
			return;
		}
		var item = btn.closest( 'li' );
		var list = item.parentNode;
		if ( '-1' === btn.getAttribute( 'data-move' ) && item.previousElementSibling ) {
			list.insertBefore( item, item.previousElementSibling );
		} else if ( '1' === btn.getAttribute( 'data-move' ) && item.nextElementSibling ) {
			list.insertBefore( item.nextElementSibling, item );
		}
		Array.prototype.forEach.call( list.children, function ( child, i ) {
			child.querySelector( '.fwpp-pb-sort__n' ).textContent = i + 1;
		} );
		var keys = Array.prototype.map.call( list.children, function ( child ) {
			return child.getAttribute( 'data-key' );
		} );
		val( list.getAttribute( 'data-sort' ) ).value = keys.join( ',' );
		render();
	} );

	render();
} )();
