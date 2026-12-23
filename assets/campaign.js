/* global fwppSwimlanes, fwppCampaign, wp */
/**
 * Plan: the date of a material changes by dragging its card to another week or with the date button; + adds a material.
 */
( function () {
	'use strict';

	var plan = document.querySelector( '.fwpp-cp-plan[data-swimlane]' );
	var note = document.querySelector( '.fwpp-cp-note' );
	var KEY = 'fwppCampaignSaved';
	var dragged = null;
	var busy = false;

	if ( ! plan || ! note ) {
		return;
	}

	function say( text, failed ) {
		note.textContent = text;
		note.classList.toggle( 'is-failed', !! failed );
		wp.a11y.speak( text, failed ? 'assertive' : 'polite' );
	}

	function save( card, date ) {
		if ( busy || ! date || date === card.dataset.date ) {
			return;
		}
		busy = true;
		card.classList.add( 'is-busy' );
		window.fetch( fwppCampaign.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': fwppSwimlanes.nonce },
			body: JSON.stringify( { swimlane: Number( plan.dataset.swimlane ), material: card.dataset.material, date: date } )
		} ).then( function ( res ) {
			return res.json().then( function ( data ) {
				if ( ! res.ok ) {
					throw new Error( data.message );
				}
			} );
		} ).then( function () {
			var day = date.slice( 8 ) + '.' + date.slice( 5, 7 );
			try {
				window.sessionStorage.setItem( KEY, card.lastElementChild.textContent + ' → ' + day + '. ' + fwppCampaign.saved );
			} catch ( err ) {} // Without storage only the message is lost.
			window.location.reload();
		} ).catch( function ( err ) {
			busy = false;
			card.classList.remove( 'is-busy' );
			say( err.message || fwppCampaign.failed, true );
		} );
	}

	// The same weekday in another week, but not before today.
	function dayIn( week, date ) {
		var at = new Date( date + 'T00:00:00Z' );
		var to = new Date( week + 'T00:00:00Z' );
		to.setUTCDate( to.getUTCDate() + ( at.getUTCDay() + 6 ) % 7 );
		var text = to.toISOString().slice( 0, 10 );
		return text < plan.dataset.today ? plan.dataset.today : text;
	}

	function target( e ) {
		var cell = dragged && e.target.closest( 'td[data-week]' );
		return cell && cell.parentNode === dragged.closest( 'tr' ) && cell !== dragged.closest( 'td' ) && cell.dataset.open ? cell : null;
	}

	function mark( cell ) {
		plan.querySelectorAll( '.is-over' ).forEach( function ( el ) {
			el.classList.remove( 'is-over' );
		} );
		if ( cell ) {
			cell.classList.add( 'is-over' );
		}
	}

	plan.querySelectorAll( '.fwpp-cp-card[draggable] a' ).forEach( function ( link ) {
		link.draggable = false; // The card is dragged, not its link.
	} );
	plan.addEventListener( 'dragstart', function ( e ) {
		dragged = e.target.closest( '.fwpp-cp-card[draggable]' );
		if ( dragged ) {
			e.dataTransfer.effectAllowed = 'move';
			e.dataTransfer.setData( 'text/plain', dragged.dataset.material );
			dragged.classList.add( 'is-dragged' );
			dragged.closest( 'tr' ).classList.add( 'is-moving' );
		}
	} );
	plan.addEventListener( 'dragover', function ( e ) {
		var cell = target( e );
		mark( cell );
		if ( cell ) {
			e.preventDefault();
		}
	} );
	plan.addEventListener( 'drop', function ( e ) {
		var cell = target( e );
		if ( cell ) {
			e.preventDefault();
			save( dragged, dayIn( cell.dataset.week, dragged.dataset.date ) );
		}
	} );
	plan.addEventListener( 'dragend', function () {
		mark( null );
		if ( dragged ) {
			dragged.classList.remove( 'is-dragged' );
			dragged.closest( 'tr' ).classList.remove( 'is-moving' );
			dragged = null;
		}
	} );

	plan.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.fwpp-cp-date button' );
		if ( button ) {
			button.nextElementSibling.showPicker();
		}
	} );
	plan.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '.fwpp-cp-date input' ) ) {
			save( e.target.closest( '.fwpp-cp-card' ), e.target.value );
		}
	} );

	// New material: the + of a cell gives the query and the first free day of the week.
	var dialog = document.querySelector( '.fwpp-cp-dialog' );
	if ( dialog ) {
		var form = dialog.querySelector( 'form' );
		var fail = dialog.querySelector( '.fwpp-cp-error' );
		var submit = form.querySelector( '[type="submit"]' );
		plan.addEventListener( 'click', function ( e ) {
			var add = e.target.closest( '.fwpp-cp-add' );
			if ( add ) {
				form.reset();
				fail.textContent = '';
				form.elements.date.value = add.dataset.day;
				dialog.querySelector( '.fwpp-cp-lane' ).textContent = add.dataset.lane;
				dialog.showModal();
				form.elements.title.focus();
			}
		} );
		dialog.querySelector( '[data-close]' ).addEventListener( 'click', function () {
			dialog.close();
		} );
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			if ( submit.disabled ) {
				return;
			}
			submit.disabled = true;
			fail.textContent = '';
			window.fetch( fwppCampaign.create, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': fwppSwimlanes.nonce },
				body: JSON.stringify( {
					swimlane: Number( plan.dataset.swimlane ),
					lane: dialog.querySelector( '.fwpp-cp-lane' ).textContent,
					title: form.elements.title.value,
					keyword: form.elements.keyword.value,
					date: form.elements.date.value,
					type: form.elements.type.value
				} )
			} ).then( function ( res ) {
				return res.json().then( function ( data ) {
					if ( ! res.ok ) {
						throw new Error( data.message );
					}
					try {
						window.sessionStorage.setItem( KEY, data.id + ' → ' + data.folder + '. ' + fwppCampaign.saved );
					} catch ( err ) {} // Without storage only the message is lost.
					window.location.reload();
				} );
			} ).catch( function ( err ) {
				submit.disabled = false;
				fail.textContent = err.message || fwppCampaign.failed;
			} );
		} );
	}

	try {
		if ( window.sessionStorage.getItem( KEY ) ) {
			say( window.sessionStorage.getItem( KEY ) );
			window.sessionStorage.removeItem( KEY );
		}
	} catch ( err ) {}
}() );
