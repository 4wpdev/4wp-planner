/* global fwppImport, wp */
/**
 * Group import of a swimlane: the ticked materials one after another.
 */
( function () {
	'use strict';

	var sync = document.querySelector( '.fwpp-imp-sync' );

	function fill( text, a, b ) {
		return text.replace( '%1$d', a ).replace( '%2$d', b );
	}

	if ( sync ) {
		sync.addEventListener( 'click', function () {
			var label = sync.textContent;
			sync.disabled = true;
			sync.textContent = fwppImport.reading;
			wp.apiFetch( { path: fwppImport.sync, method: 'POST' } ).then( function () {
				window.location.reload();
			} ).catch( function ( err ) {
				sync.disabled = false;
				sync.textContent = label;
				sync.insertAdjacentText( 'afterend', ' ' + ( ( err && err.message ) || fwppImport.failed ) );
			} );
		} );
	}

	/* The import list and the list of published records: each table with the button right after it. */
	document.querySelectorAll( '.fwpp-imp' ).forEach( function ( table ) {
		var run = table.nextElementSibling && table.nextElementSibling.querySelector( '.fwpp-imp-run' );
		if ( ! run ) {
			return;
		}
		var total = table.nextElementSibling.querySelector( '.fwpp-imp-total' );

		var all = table.querySelector( '.fwpp-imp-all' );

		function boxes( ticked ) {
			return Array.prototype.slice.call( table.querySelectorAll( '.fwpp-imp-one' + ( ticked ? ':checked' : '' ) ) );
		}

		function refresh() {
			var later = 0;
			var now = 0;
			boxes( true ).forEach( function ( box ) {
				var row = box.closest( 'tr' );
				later += Number( row.dataset.later );
				now += Number( row.dataset.now );
			} );
			if ( table.dataset.update ) {
				var count = boxes( true ).length;
				run.disabled = ! count;
				run.textContent = count ? fill( fwppImport.update, count ) : fwppImport.nothing;
				all.checked = boxes().length === count;
				return;
			}
			run.disabled = ! ( later + now );
			run.textContent = later + now ? fill( fwppImport.button, later, now ) : fwppImport.nothing;
			all.checked = boxes().length > 0 && boxes().length === boxes( true ).length;
		}

		table.addEventListener( 'change', function ( e ) {
			if ( e.target === all ) {
				boxes().forEach( function ( box ) {
					box.checked = all.checked;
				} );
			}
			refresh();
		} );

		run.addEventListener( 'click', function () {
			var queue = boxes( true );
			var ok = 0;
			var bad = 0;
			run.disabled = true;
			all.disabled = true;
			boxes().forEach( function ( box ) {
				box.disabled = true;
			} );

			function next() {
				var box = queue.shift();
				if ( ! box ) {
					total.textContent = fill( fwppImport.done, ok, bad );
					return;
				}
				var row = box.closest( 'tr' );
				var state = row.querySelector( '.fwpp-imp-state' );
				state.textContent = fwppImport.working;
				wp.apiFetch( { path: fwppImport.path, method: 'POST', data: { key: row.dataset.key } } ).then( function ( res ) {
					ok++;
					box.checked = false;
					state.textContent = '✓ ' + res.message + ' ';
					if ( res.edit ) {
						var link = document.createElement( 'a' );
						link.href = res.edit;
						link.textContent = '#';
						link.setAttribute( 'aria-label', row.querySelector( 'strong' ).textContent );
						state.appendChild( link );
					}
				} ).catch( function ( err ) {
					bad++;
					state.textContent = '✗ ' + ( ( err && err.message ) || fwppImport.failed );
				} ).then( next );
			}
			next();
		} );

		refresh();
	} );
}() );
