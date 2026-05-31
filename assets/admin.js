( function () {
	'use strict';

	if ( typeof fwppPlanner === 'undefined' ) {
		return;
	}

	var state = {
		projects: [],
		plans: [],
		items: [],
		calendars: [],
		insights: [],
		meta: {},
		googleSettings: null,
		googleCalendars: [],
		planView: 'list',
		selectedPlanId: 0,
		calendarInstance: null,
	};

	function api( path, options ) {
		options = options || {};
		options.headers = Object.assign(
			{ 'X-WP-Nonce': fwppPlanner.nonce, 'Content-Type': 'application/json' },
			options.headers || {}
		);
		if ( options.body && typeof options.body !== 'string' ) {
			options.body = JSON.stringify( options.body );
		}
		return fetch( fwppPlanner.root + path, options ).then( function ( res ) {
			if ( ! res.ok ) {
				throw new Error( 'API error' );
			}
			return res.status === 204 ? null : res.json();
		} );
	}

	function loadAll() {
		return Promise.all( [
			api( 'projects' ),
			api( 'plans' ),
			api( 'items' ),
			api( 'calendars' ),
			api( 'insights' ),
			api( 'meta' ),
		] ).then( function ( data ) {
			state.projects = data[ 0 ] || [];
			state.plans = data[ 1 ] || [];
			state.items = data[ 2 ] || [];
			state.calendars = data[ 3 ] || [];
			state.insights = data[ 4 ] || [];
			state.meta = data[ 5 ] || {};
		} );
	}

	function refresh() {
		return loadAll().then( function () {
			if ( fwppPlanner.page === 'fwpp-calendars' ) {
				return loadGoogleData().then( renderCalendars );
			}
			renderPage();
		} );
	}

	function esc( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str == null ? '' : String( str );
		return div.innerHTML;
	}

	function projectOptions( selected ) {
		var html = '<option value="0">— Project —</option>';
		state.projects.forEach( function ( p ) {
			html += '<option value="' + p.id + '"' + ( String( p.id ) === String( selected ) ? ' selected' : '' ) + '>' + esc( p.title ) + '</option>';
		} );
		return html;
	}

	function planOptions( selected, projectId ) {
		var html = '<option value="0">— Plan —</option>';
		state.plans.forEach( function ( p ) {
			if ( projectId && String( p.project_id ) !== String( projectId ) ) {
				return;
			}
			html += '<option value="' + p.id + '"' + ( String( p.id ) === String( selected ) ? ' selected' : '' ) + '>' + esc( p.title ) + '</option>';
		} );
		return html;
	}

	function selectOptions( map, selected ) {
		var html = '';
		Object.keys( map || {} ).forEach( function ( key ) {
			html += '<option value="' + key + '"' + ( key === selected ? ' selected' : '' ) + '>' + esc( map[ key ] ) + '</option>';
		} );
		return html;
	}

	function platformCheckboxes( selected ) {
		selected = selected || [];
		var html = '<div class="fwpp-platforms">';
		Object.keys( state.meta.platforms || {} ).forEach( function ( key ) {
			html += '<label><input type="checkbox" name="platforms[]" value="' + key + '"' + ( selected.indexOf( key ) !== -1 ? ' checked' : '' ) + '> ' + esc( state.meta.platforms[ key ] ) + '</label> ';
		} );
		return html;
	}

	function getPlatforms( form ) {
		return Array.prototype.map.call( form.querySelectorAll( 'input[name="platforms[]"]:checked' ), function ( el ) {
			return el.value;
		} );
	}

	function itemForm( item ) {
		item = item || {};
		return (
			'<form class="fwpp-item-form">' +
			'<div class="fwpp-form-grid">' +
			'<label class="fwpp-full">Title<input type="text" name="title" required value="' + esc( item.title || '' ) + '"></label>' +
			'<label>Project<select name="project_id">' + projectOptions( item.project_id || 0 ) + '</select></label>' +
			'<label>Plan<select name="plan_id">' + planOptions( item.plan_id || 0, item.project_id ) + '</select></label>' +
			'<label>Type<select name="type">' + selectOptions( state.meta.item_types, item.type || 'strategy-task' ) + '</select></label>' +
			'<label>Status<select name="status">' + selectOptions( state.meta.item_statuses, item.status || 'idea' ) + '</select></label>' +
			'<label>Due date<input type="date" name="due_date" value="' + esc( item.due_date || '' ) + '"></label>' +
			'<label class="fwpp-full">Platforms' + platformCheckboxes( item.platforms || [] ) + '</label>' +
			'<label class="fwpp-full">Notes<textarea name="notes" rows="4">' + esc( item.notes || '' ) + '</textarea></label>' +
			'</div>' +
			( item.google_synced ? '<p><span class="fwpp-badge fwpp-badge--ready">Synced to Google</span></p>' : '' ) +
			( item.google_url ? '<p><a class="button button-secondary" href="' + esc( item.google_url ) + '" target="_blank" rel="noopener">' + esc( fwppPlanner.i18n.addGoogle ) + '</a></p>' : '' ) +
			'<div class="fwpp-modal__actions">' +
			( item.id ? '<button type="button" class="button button-link-delete fwpp-delete">Delete</button>' : '' ) +
			'<button type="button" class="button fwpp-cancel">Cancel</button>' +
			'<button type="submit" class="button button-primary">Save</button>' +
			'</div></form>'
		);
	}

	function planForm( plan ) {
		plan = plan || { period: 'weekly', status: 'active', start_date: new Date().toISOString().slice( 0, 10 ) };
		return (
			'<form class="fwpp-plan-form">' +
			'<div class="fwpp-form-grid">' +
			'<label class="fwpp-full">Title<input type="text" name="title" required value="' + esc( plan.title || '' ) + '"></label>' +
			'<label>Project<select name="project_id">' + projectOptions( plan.project_id || 0 ) + '</select></label>' +
			'<label>Period<select name="period">' + selectOptions( state.meta.plan_periods, plan.period || 'weekly' ) + '</select></label>' +
			'<label>Status<select name="status">' + selectOptions( state.meta.plan_statuses, plan.status || 'active' ) + '</select></label>' +
			'<label>Start date<input type="date" name="start_date" value="' + esc( plan.start_date || '' ) + '"></label>' +
			'<label>End date<input type="date" name="end_date" value="' + esc( plan.end_date || '' ) + '"><small>Auto-calculated if empty</small></label>' +
			'<label class="fwpp-full">Notes<textarea name="notes" rows="3">' + esc( plan.notes || '' ) + '</textarea></label>' +
			'</div>' +
			'<div class="fwpp-modal__actions">' +
			( plan.id ? '<button type="button" class="button button-link-delete fwpp-delete">Delete</button>' : '' ) +
			'<button type="button" class="button fwpp-cancel">Cancel</button>' +
			'<button type="submit" class="button button-primary">Save</button>' +
			'</div></form>'
		);
	}

	function openModal( title, html, onSubmit, onDelete ) {
		var modal = document.getElementById( 'fwpp-modal' );
		if ( ! modal ) {
			modal = document.createElement( 'div' );
			modal.id = 'fwpp-modal';
			modal.className = 'fwpp-modal';
			document.body.appendChild( modal );
		}
		modal.hidden = false;
		modal.innerHTML = '<div class="fwpp-modal__dialog"><h2>' + esc( title ) + '</h2>' + html + '</div>';
		modal.querySelector( '.fwpp-cancel' ).addEventListener( 'click', closeModal );
		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal ) {
				closeModal();
			}
		} );
		modal.querySelector( 'form' ).addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			onSubmit( e.target );
		} );
		if ( onDelete ) {
			modal.querySelector( '.fwpp-delete' ).addEventListener( 'click', onDelete );
		}
	}

	function closeModal() {
		var modal = document.getElementById( 'fwpp-modal' );
		if ( modal ) {
			modal.hidden = true;
		}
	}

	function openItemModal( item ) {
		openModal(
			item && item.id ? item.title : fwppPlanner.i18n.newItem,
			itemForm( item ),
			function ( form ) {
				var payload = {
					title: form.title.value.trim(),
					project_id: parseInt( form.project_id.value, 10 ) || 0,
					plan_id: parseInt( form.plan_id.value, 10 ) || 0,
					type: form.type.value,
					status: form.status.value,
					due_date: form.due_date.value,
					notes: form.notes.value,
					platforms: getPlatforms( form ),
				};
				var req = item && item.id
					? api( 'items/' + item.id, { method: 'PUT', body: payload } )
					: api( 'items', { method: 'POST', body: payload } );
				req.then( refresh ).then( closeModal ).catch( function () { alert( fwppPlanner.i18n.error ); } );
			},
			item && item.id ? function () {
				if ( confirm( fwppPlanner.i18n.confirmDel ) ) {
					api( 'items/' + item.id, { method: 'DELETE' } ).then( refresh ).then( closeModal );
				}
			} : null
		);
	}

	function openPlanModal( plan ) {
		openModal(
			plan && plan.id ? plan.title : fwppPlanner.i18n.newPlan,
			planForm( plan ),
			function ( form ) {
				var payload = {
					title: form.title.value.trim(),
					project_id: parseInt( form.project_id.value, 10 ) || 0,
					period: form.period.value,
					status: form.status.value,
					start_date: form.start_date.value,
					end_date: form.end_date.value,
					notes: form.notes.value,
				};
				var req = plan && plan.id
					? api( 'plans/' + plan.id, { method: 'PUT', body: payload } )
					: api( 'plans', { method: 'POST', body: payload } );
				req.then( refresh ).then( closeModal ).catch( function () { alert( fwppPlanner.i18n.error ); } );
			},
			plan && plan.id ? function () {
				if ( confirm( fwppPlanner.i18n.confirmDel ) ) {
					api( 'plans/' + plan.id, { method: 'DELETE' } ).then( refresh ).then( closeModal );
				}
			} : null
		);
	}

	function renderDashboard() {
		var el = document.getElementById( 'fwpp-dashboard' );
		if ( ! el ) {
			return;
		}
		var activePlans = state.plans.filter( function ( p ) { return p.status === 'active'; } );
		el.innerHTML =
			'<div class="fwpp-stats">' +
			'<div class="fwpp-stat"><strong>' + state.projects.length + '</strong><span>Projects</span></div>' +
			'<div class="fwpp-stat"><strong>' + activePlans.length + '</strong><span>Active plans</span></div>' +
			'<div class="fwpp-stat"><strong>' + state.items.length + '</strong><span>Items</span></div>' +
			'<div class="fwpp-stat"><strong>' + state.insights.length + '</strong><span>Insights</span></div>' +
			'<div class="fwpp-stat"><strong>' + state.calendars.length + '</strong><span>Calendars</span></div>' +
			'</div>';

		var quick = document.getElementById( 'fwpp-quick-add-form' );
		if ( quick ) {
			quick.innerHTML = itemForm( { project_id: state.projects[ 0 ] ? state.projects[ 0 ].id : 0, plan_id: activePlans[ 0 ] ? activePlans[ 0 ].id : 0 } );
			quick.querySelector( 'form' ).addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var f = e.target;
				api( 'items', {
					method: 'POST',
					body: {
						title: f.title.value.trim(),
						project_id: parseInt( f.project_id.value, 10 ) || 0,
						plan_id: parseInt( f.plan_id.value, 10 ) || 0,
						type: f.type.value,
						status: f.status.value,
						due_date: f.due_date.value,
						notes: f.notes.value,
						platforms: getPlatforms( f ),
					},
				} ).then( refresh );
			} );
			var cancel = quick.querySelector( '.fwpp-cancel' );
			if ( cancel ) {
				cancel.remove();
			}
			var actions = quick.querySelector( '.fwpp-modal__actions' );
			if ( actions ) {
				actions.querySelector( '.fwpp-cancel' ) && actions.querySelector( '.fwpp-cancel' ).remove();
			}
		}
	}

	function renderProjects() {
		var el = document.getElementById( 'fwpp-projects' );
		if ( ! el ) {
			return;
		}
		el.innerHTML =
			'<p><button type="button" class="button button-primary" id="fwpp-new-project">' + esc( fwppPlanner.i18n.newProject ) + '</button></p>' +
			'<table class="fwpp-table"><thead><tr><th>Project</th><th>Plans</th><th>Items</th><th>ICS feed</th><th></th></tr></thead><tbody>' +
			state.projects.map( function ( p ) {
				return '<tr><td><strong>' + esc( p.title ) + '</strong><br><small>' + esc( ( p.notes || '' ).substring( 0, 60 ) ) + '</small></td>' +
					'<td>' + p.plan_count + '</td><td>' + p.item_count + '</td>' +
					'<td><code style="font-size:11px">' + esc( p.ics_url ) + '</code></td>' +
					'<td><button type="button" class="button button-small fwpp-edit-project" data-id="' + p.id + '">Edit</button></td></tr>';
			} ).join( '' ) +
			'</tbody></table>';

		document.getElementById( 'fwpp-new-project' ).addEventListener( 'click', function () {
			openModal( fwppPlanner.i18n.newProject,
				'<form class="fwpp-project-form"><label>Title<input type="text" name="title" required></label><label>Notes<textarea name="notes" rows="3"></textarea></label><div class="fwpp-modal__actions"><button type="button" class="button fwpp-cancel">Cancel</button><button type="submit" class="button button-primary">Save</button></div></form>',
				function ( f ) {
					api( 'projects', { method: 'POST', body: { title: f.title.value, notes: f.notes.value } } ).then( refresh ).then( closeModal );
				}
			);
		} );

		el.querySelectorAll( '.fwpp-edit-project' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var p = state.projects.find( function ( x ) { return String( x.id ) === btn.getAttribute( 'data-id' ); } );
				openModal( p.title,
					'<form class="fwpp-project-form"><label>Title<input type="text" name="title" required value="' + esc( p.title ) + '"></label><label>Notes<textarea name="notes" rows="3">' + esc( p.notes || '' ) + '</textarea></label><div class="fwpp-modal__actions"><button type="button" class="button button-link-delete fwpp-delete">Delete</button><button type="button" class="button fwpp-cancel">Cancel</button><button type="submit" class="button button-primary">Save</button></div></form>',
					function ( f ) {
						api( 'projects/' + p.id, { method: 'PUT', body: { title: f.title.value, notes: f.notes.value } } ).then( refresh ).then( closeModal );
					},
					function () {
						if ( confirm( fwppPlanner.i18n.confirmDel ) ) {
							api( 'projects/' + p.id, { method: 'DELETE' } ).then( refresh ).then( closeModal );
						}
					}
				);
			} );
		} );
	}

	function renderPlans() {
		var toolbar = document.getElementById( 'fwpp-plans-toolbar' );
		var content = document.getElementById( 'fwpp-plans-content' );
		if ( ! content ) {
			return;
		}

		if ( toolbar ) {
			toolbar.innerHTML =
				'<button type="button" class="button button-primary" id="fwpp-new-plan">' + esc( fwppPlanner.i18n.newPlan ) + '</button>' +
				'<span class="fwpp-view-tabs">' +
				'<button type="button" class="button fwpp-view-tab' + ( state.planView === 'list' ? ' button-primary' : '' ) + '" data-view="list">' + esc( fwppPlanner.i18n.viewList ) + '</button>' +
				'<button type="button" class="button fwpp-view-tab' + ( state.planView === 'week' ? ' button-primary' : '' ) + '" data-view="week">' + esc( fwppPlanner.i18n.viewWeek ) + '</button>' +
				'<button type="button" class="button fwpp-view-tab' + ( state.planView === 'month' ? ' button-primary' : '' ) + '" data-view="month">' + esc( fwppPlanner.i18n.viewMonth ) + '</button>' +
				'</span>' +
				'<select id="fwpp-plan-filter"><option value="0">All plans</option>' +
				state.plans.map( function ( p ) {
					return '<option value="' + p.id + '"' + ( state.selectedPlanId === p.id ? ' selected' : '' ) + '>' + esc( p.title ) + '</option>';
				} ).join( '' ) +
				'</select>';

			document.getElementById( 'fwpp-new-plan' ).addEventListener( 'click', function () { openPlanModal( null ); } );
			toolbar.querySelectorAll( '.fwpp-view-tab' ).forEach( function ( btn ) {
				btn.addEventListener( 'click', function () {
					state.planView = btn.getAttribute( 'data-view' );
					renderPlans();
				} );
			} );
			document.getElementById( 'fwpp-plan-filter' ).addEventListener( 'change', function ( e ) {
				state.selectedPlanId = parseInt( e.target.value, 10 ) || 0;
				renderPlans();
			} );
		}

		if ( state.planView === 'list' ) {
			content.innerHTML =
				'<table class="fwpp-table"><thead><tr><th>Plan</th><th>Project</th><th>Period</th><th>Dates</th><th>Status</th><th>Items</th><th></th></tr></thead><tbody>' +
				state.plans.map( function ( p ) {
					return '<tr><td><strong>' + esc( p.title ) + '</strong></td><td>' + esc( p.project ) + '</td><td>' + esc( p.period_label ) + '</td>' +
						'<td>' + esc( p.start_date ) + ' → ' + esc( p.end_date ) + '</td><td><span class="fwpp-badge">' + esc( p.status_label ) + '</span></td>' +
						'<td>' + p.item_count + '</td><td><button type="button" class="button button-small fwpp-edit-plan" data-id="' + p.id + '">Edit</button></td></tr>';
				} ).join( '' ) +
				'</tbody></table>';
			content.querySelectorAll( '.fwpp-edit-plan' ).forEach( function ( btn ) {
				btn.addEventListener( 'click', function () {
					var p = state.plans.find( function ( x ) { return String( x.id ) === btn.getAttribute( 'data-id' ); } );
					openPlanModal( p );
				} );
			} );
			return;
		}

		var filteredItems = state.items.filter( function ( i ) {
			if ( ! i.due_date ) {
				return false;
			}
			if ( state.selectedPlanId && i.plan_id !== state.selectedPlanId ) {
				return false;
			}
			return true;
		} );

		content.innerHTML = '<div id="fwpp-plan-calendar" style="min-height:640px"></div>';

		if ( typeof FullCalendar === 'undefined' ) {
			content.innerHTML = '<p>Calendar view loading… refresh the page.</p>';
			return;
		}

		if ( state.calendarInstance ) {
			state.calendarInstance.destroy();
		}

		var calEl = document.getElementById( 'fwpp-plan-calendar' );
		state.calendarInstance = new FullCalendar.Calendar( calEl, {
			initialView: state.planView === 'week' ? 'timeGridWeek' : 'dayGridMonth',
			headerToolbar: { left: 'prev,next today', center: 'title', right: '' },
			height: 'auto',
			events: filteredItems.map( function ( i ) {
				return {
					id: String( i.id ),
					title: i.title,
					start: i.due_date,
					allDay: true,
					extendedProps: i,
					backgroundColor: i.status === 'done' || i.status === 'published' ? '#646970' : '#2271b1',
				};
			} ),
			eventClick: function ( info ) {
				openItemModal( info.event.extendedProps );
			},
			dateClick: function ( info ) {
				openItemModal( { due_date: info.dateStr, status: 'planned', plan_id: state.selectedPlanId || ( state.plans[ 0 ] ? state.plans[ 0 ].id : 0 ), project_id: state.projects[ 0 ] ? state.projects[ 0 ].id : 0 } );
			},
		} );
		state.calendarInstance.render();
	}

	function renderItems() {
		var toolbar = document.getElementById( 'fwpp-items-toolbar' );
		var board = document.getElementById( 'fwpp-items-board' );
		if ( ! board ) {
			return;
		}

		if ( toolbar ) {
			toolbar.innerHTML =
				'<button type="button" class="button button-primary" id="fwpp-new-item">' + esc( fwppPlanner.i18n.newItem ) + '</button>' +
				'<select id="fwpp-filter-project"><option value="0">All projects</option>' + state.projects.map( function ( p ) {
					return '<option value="' + p.id + '">' + esc( p.title ) + '</option>';
				} ).join( '' ) + '</select>' +
				'<select id="fwpp-filter-plan"><option value="0">All plans</option>' + state.plans.map( function ( p ) {
					return '<option value="' + p.id + '">' + esc( p.title ) + '</option>';
				} ).join( '' ) + '</select>';
			document.getElementById( 'fwpp-new-item' ).addEventListener( 'click', function () { openItemModal( null ); } );
			toolbar.querySelector( '#fwpp-filter-project' ).addEventListener( 'change', renderItemsBoard );
			toolbar.querySelector( '#fwpp-filter-plan' ).addEventListener( 'change', renderItemsBoard );
		}

		renderItemsBoard();
	}

	function renderItemsBoard() {
		var board = document.getElementById( 'fwpp-items-board' );
		var projectFilter = document.getElementById( 'fwpp-filter-project' );
		var planFilter = document.getElementById( 'fwpp-filter-plan' );
		var projectId = projectFilter ? projectFilter.value : '0';
		var planId = planFilter ? planFilter.value : '0';

		var items = state.items.filter( function ( i ) {
			if ( projectId !== '0' && String( i.project_id ) !== projectId ) {
				return false;
			}
			if ( planId !== '0' && String( i.plan_id ) !== planId ) {
				return false;
			}
			return true;
		} );

		var statuses = Object.keys( state.meta.item_statuses || {} );
		board.innerHTML = '<div class="fwpp-board">' + statuses.map( function ( status ) {
			var col = items.filter( function ( i ) { return i.status === status; } );
			return '<div class="fwpp-column"><h3>' + esc( state.meta.item_statuses[ status ] ) + ' (' + col.length + ')</h3>' +
				col.map( function ( item ) {
					return '<div class="fwpp-card" data-id="' + item.id + '"><strong>' + esc( item.title ) + '</strong><small>' + esc( item.project ) + ( item.plan ? ' · ' + esc( item.plan ) : '' ) + '</small>' +
						( item.due_date ? '<small><br>' + esc( item.due_date ) + '</small>' : '' ) + '</div>';
				} ).join( '' ) + '</div>';
		} ).join( '' ) + '</div>';

		board.querySelectorAll( '.fwpp-card' ).forEach( function ( card ) {
			card.addEventListener( 'click', function () {
				var item = state.items.find( function ( i ) { return String( i.id ) === card.getAttribute( 'data-id' ); } );
				openItemModal( item );
			} );
		} );
	}

	function renderInsights() {
		var el = document.getElementById( 'fwpp-insights' );
		if ( ! el ) {
			return;
		}
		if ( ! state.insights.length ) {
			el.innerHTML = '<p>No insights right now — good sign.</p>';
			return;
		}
		el.innerHTML = state.insights.map( function ( ins ) {
			return '<div class="fwpp-insight fwpp-insight--' + esc( ins.level ) + '">' + esc( ins.message ) +
				( ins.item_id ? ' <button type="button" class="button-link fwpp-insight-item" data-id="' + ins.item_id + '">Open</button>' : '' ) + '</div>';
		} ).join( '' );
		el.querySelectorAll( '.fwpp-insight-item' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var item = state.items.find( function ( i ) { return i.id === parseInt( btn.getAttribute( 'data-id' ), 10 ); } );
				if ( item ) {
					openItemModal( item );
				}
			} );
		} );
	}

	function renderCalendars() {
		var el = document.getElementById( 'fwpp-calendars' );
		if ( ! el ) {
			return;
		}

		var gs = state.googleSettings || { connected: false, client_id: '', redirect_uri: '' };
		var notice = '';
		var params = new URLSearchParams( window.location.search );
		if ( params.get( 'fwpp_google_done' ) === '1' ) {
			notice = '<div class="notice notice-success"><p>Google Calendar connected.</p></div>';
		} else if ( params.get( 'fwpp_google_done' ) === '0' ) {
			notice = '<div class="notice notice-error"><p>' + esc( params.get( 'fwpp_google_msg' ) || 'Connection failed.' ) + '</p></div>';
		}

		el.innerHTML = notice +
			'<div class="fwpp-panel"><h2>Google Calendar API</h2>' +
			'<p class="description">Items with a due date sync automatically to Google when saved. See GOOGLE-SETUP.md in the plugin folder.</p>' +
			'<form id="fwpp-google-settings" class="fwpp-form-grid">' +
			'<label class="fwpp-full">Client ID<input type="text" name="client_id" value="' + esc( gs.client_id || '' ) + '"></label>' +
			'<label class="fwpp-full">Client Secret<input type="password" name="client_secret" value="' + esc( gs.has_secret ? '********' : '' ) + '" placeholder="Paste secret"></label>' +
			'<label class="fwpp-full">Redirect URI (copy to Google Cloud Console)<br><code>' + esc( gs.redirect_uri || '' ) + '</code></label>' +
			'<p>' +
			( gs.connected
				? '<span class="fwpp-badge fwpp-badge--ready">Connected' + ( gs.email ? ': ' + esc( gs.email ) : '' ) + '</span> '
					+ '<button type="button" class="button" id="fwpp-google-disconnect">Disconnect</button> '
					+ '<button type="button" class="button button-primary" id="fwpp-google-sync-all">Sync all items now</button>'
				: '<button type="button" class="button button-primary" id="fwpp-google-connect">Connect Google Account</button>' ) +
			' <button type="submit" class="button">Save credentials</button></p></form></div>' +
			'<div class="fwpp-panel"><h2>Calendar connections</h2>' +
			'<p><button type="button" class="button button-primary" id="fwpp-new-calendar">' + esc( fwppPlanner.i18n.newCalendar ) + '</button></p>' +
			'<table class="fwpp-table"><thead><tr><th>Label</th><th>Project</th><th>Google calendar</th><th>Sync</th><th>ICS</th><th></th></tr></thead><tbody>' +
			state.calendars.map( function ( c ) {
				return '<tr><td><strong>' + esc( c.label ) + '</strong></td><td>' + esc( c.project || 'All' ) + '</td>' +
					'<td><code>' + esc( c.google_calendar_id || 'primary' ) + '</code></td>' +
					'<td>' + ( c.sync_enabled ? 'Yes' : 'No' ) + '</td>' +
					'<td><code style="font-size:11px">' + esc( c.ics_url ) + '</code></td>' +
					'<td><button type="button" class="button button-small fwpp-edit-cal" data-id="' + esc( c.id ) + '">Edit</button> ' +
					'<button type="button" class="button button-small fwpp-del-cal" data-id="' + esc( c.id ) + '">Remove</button></td></tr>';
			} ).join( '' ) +
			'</tbody></table></div>';

		document.getElementById( 'fwpp-google-settings' ).addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var f = e.target;
			api( 'google/settings', {
				method: 'POST',
				body: { client_id: f.client_id.value, client_secret: f.client_secret.value },
			} ).then( function ( settings ) {
				state.googleSettings = settings;
				alert( fwppPlanner.i18n.saved );
			} );
		} );

		var connectBtn = document.getElementById( 'fwpp-google-connect' );
		if ( connectBtn ) {
			connectBtn.addEventListener( 'click', function () {
				api( 'google/auth-url' ).then( function ( data ) {
					window.location.href = data.url;
				} ).catch( function () { alert( fwppPlanner.i18n.error ); } );
			} );
		}

		var disconnectBtn = document.getElementById( 'fwpp-google-disconnect' );
		if ( disconnectBtn ) {
			disconnectBtn.addEventListener( 'click', function () {
				api( 'google/disconnect', { method: 'POST' } ).then( refresh );
			} );
		}

		var syncAllBtn = document.getElementById( 'fwpp-google-sync-all' );
		if ( syncAllBtn ) {
			syncAllBtn.addEventListener( 'click', function () {
				syncAllBtn.disabled = true;
				api( 'google/sync-all', { method: 'POST' } ).then( function ( result ) {
					alert( 'Synced: ' + result.synced + ', failed: ' + result.failed );
					syncAllBtn.disabled = false;
					refresh();
				} );
			} );
		}

		document.getElementById( 'fwpp-new-calendar' ).addEventListener( 'click', function () {
			openCalendarModal( null );
		} );

		el.querySelectorAll( '.fwpp-edit-cal' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var cal = state.calendars.find( function ( c ) { return c.id === btn.getAttribute( 'data-id' ); } );
				openCalendarModal( cal );
			} );
		} );

		el.querySelectorAll( '.fwpp-del-cal' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				if ( confirm( fwppPlanner.i18n.confirmDel ) ) {
					api( 'calendars/' + btn.getAttribute( 'data-id' ), { method: 'DELETE' } ).then( refresh );
				}
			} );
		} );
	}

	function openCalendarModal( cal ) {
		var googleOptions = '<option value="primary">primary (default)</option>';
		state.googleCalendars.forEach( function ( g ) {
			var sel = cal && cal.google_calendar_id === g.id ? ' selected' : '';
			googleOptions += '<option value="' + esc( g.id ) + '"' + sel + '>' + esc( g.summary ) + ( g.primary ? ' (primary)' : '' ) + '</option>';
		} );

		openModal(
			cal ? cal.label : fwppPlanner.i18n.newCalendar,
			'<form class="fwpp-cal-form">' +
			'<label>Label<input type="text" name="label" required value="' + esc( cal && cal.label || '' ) + '"></label>' +
			'<label>Project<select name="project_id">' + projectOptions( cal && cal.project_id || 0 ) + '</select></label>' +
			'<label>Provider<select name="provider">' + selectOptions( state.meta.calendar_providers, cal && cal.provider || 'google' ) + '</select></label>' +
			'<label>Google calendar ID<select name="google_calendar_id">' + googleOptions + '</select></label>' +
			'<label><input type="checkbox" name="sync_enabled"' + ( ! cal || cal.sync_enabled ? ' checked' : '' ) + '> Enable Google sync for this project</label>' +
			'<label><input type="checkbox" name="ics_enabled"' + ( ! cal || cal.ics_enabled ? ' checked' : '' ) + '> Enable ICS export</label>' +
			'<div class="fwpp-modal__actions"><button type="button" class="button fwpp-cancel">Cancel</button><button type="submit" class="button button-primary">Save</button></div></form>',
			function ( f ) {
				api( 'calendars', {
					method: 'POST',
					body: {
						id: cal ? cal.id : '',
						label: f.label.value,
						project_id: parseInt( f.project_id.value, 10 ) || 0,
						provider: f.provider.value,
						google_calendar_id: f.google_calendar_id.value,
						sync_enabled: f.sync_enabled.checked,
						ics_enabled: f.ics_enabled.checked,
					},
				} ).then( refresh ).then( closeModal );
			}
		);
	}

	function loadGoogleData() {
		return api( 'google/settings' ).then( function ( settings ) {
			state.googleSettings = settings;
			if ( settings.connected ) {
				return api( 'google/calendar-list' ).then( function ( list ) {
					state.googleCalendars = list || [];
				} ).catch( function () {
					state.googleCalendars = [];
				} );
			}
			state.googleCalendars = [];
		} );
	}

	function renderPage() {
		var page = fwppPlanner.page;
		if ( page === 'fwpp-planner' ) {
			renderDashboard();
		}
		if ( page === 'fwpp-projects' ) {
			renderProjects();
		}
		if ( page === 'fwpp-plans' ) {
			renderPlans();
		}
		if ( page === 'fwpp-items' ) {
			renderItems();
		}
		if ( page === 'fwpp-insights' ) {
			renderInsights();
		}
		if ( page === 'fwpp-calendars' ) {
			loadGoogleData().then( renderCalendars );
			return;
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		loadAll()
			.then( function () {
				if ( fwppPlanner.page === 'fwpp-calendars' ) {
					return loadGoogleData().then( renderCalendars );
				}
				renderPage();
			} )
			.catch( function () {
				alert( fwppPlanner.i18n.error );
			} );
	} );
} )();
