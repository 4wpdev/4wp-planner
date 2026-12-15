/* global fwppProductsOrder, jQuery, wp */
/**
 * Products: order of the list by dragging, or with the arrow keys on the handle.
 * The same order as the Swimlanes list (term meta _fwpp_menu_order).
 */
( function () {
	'use strict';

	var list = document.getElementById( 'the-list' );
	if ( ! list || ! list.querySelector( '.fwpp-sort' ) ) {
		return;
	}

	function rows() {
		return Array.prototype.filter.call( list.children, function ( row ) {
			return /^tag-\d+$/.test( row.id );
		} );
	}

	function save() {
		var ids = rows().map( function ( row ) {
			return Number( row.id.replace( 'tag-', '' ) );
		} );
		window.fetch( fwppProductsOrder.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': fwppProductsOrder.nonce },
			body: JSON.stringify( { ids: ids } )
		} ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( res.status );
			}
			list.classList.remove( 'is-unsaved' );
			wp.a11y.speak( fwppProductsOrder.saved );
		} ).catch( function () {
			list.classList.add( 'is-unsaved' );
			list.setAttribute( 'data-message', fwppProductsOrder.unsaved );
			wp.a11y.speak( fwppProductsOrder.unsaved, 'assertive' );
		} );
	}

	jQuery( list ).sortable( {
		items: '> tr[id^="tag-"]',
		axis: 'y',
		handle: '.fwpp-sort button',
		cancel: '',
		placeholder: 'fwpp-sort-place',
		forcePlaceholderSize: true,
		helper: function ( e, row ) {
			row.children().each( function () {
				jQuery( this ).width( jQuery( this ).width() );
			} );
			return row;
		},
		start: function ( e, ui ) {
			ui.placeholder.html( '<td colspan="' + ui.item.children( ':visible' ).length + '"></td>' ).height( ui.item.outerHeight() );
		},
		stop: function ( e, ui ) {
			ui.item.children().css( 'width', '' );
		},
		update: save
	} );

	list.addEventListener( 'keydown', function ( e ) {
		var button = e.target.closest( '.fwpp-sort button' );
		var row = button && button.closest( 'tr' );
		if ( ! row || ( 'ArrowUp' !== e.key && 'ArrowDown' !== e.key ) ) {
			return;
		}
		e.preventDefault();
		var all = rows();
		var i = all.indexOf( row );
		if ( 'ArrowUp' === e.key && i > 0 ) {
			list.insertBefore( row, all[ i - 1 ] );
		} else if ( 'ArrowDown' === e.key && i > -1 && i < all.length - 1 ) {
			list.insertBefore( all[ i + 1 ], row );
		} else {
			return;
		}
		button.focus();
		save();
	} );
}() );
