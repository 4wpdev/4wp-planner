( function () {
	'use strict';

	if ( typeof fwppPlanner === 'undefined' ) {
		return;
	}

	var state = {
		projects: [],
		plans: [],
		items: [],
		insights: [],
		meta: {},
		sources: { taxonomies: [], parents: [] },
		planView: 'list',
		selectedPlanId: 0,
		selectedProductId: 0,
		products: [],
		productEvents: {},
		productPeriod: '30d',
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
			api( 'insights' ),
			api( 'meta' ),
			api( 'sources' ).catch( function () { return { taxonomies: [], parents: [] }; } ),
			api( 'products' ).catch( function () { return []; } ),
		] ).then( function ( data ) {
			state.projects = data[ 0 ] || [];
			state.plans = data[ 1 ] || [];
			state.items = data[ 2 ] || [];
			state.insights = data[ 3 ] || [];
			state.meta = data[ 4 ] || {};
			state.sources = data[ 5 ] || { taxonomies: [], parents: [] };
			state.products = data[ 6 ] || [];
		} );
	}

	function refresh() {
		return loadAll().then( renderPage );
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
		var html = '<fieldset class="fwpp-full fwpp-checks"><legend>Platforms</legend>';
		Object.keys( state.meta.platforms || {} ).forEach( function ( key ) {
			html += '<label><input type="checkbox" name="platforms[]" value="' + key + '"' + ( selected.indexOf( key ) !== -1 ? ' checked' : '' ) + '> ' + esc( state.meta.platforms[ key ] ) + '</label>';
		} );
		return html + '</fieldset>';
	}

	// Entities sources of a project: several of any kind (Products, taxonomies, post types), stored comma-separated.
	function entitySources( project ) {
		var raw = ( project && project.entity_source ) || 'products';
		return raw.split( ',' ).filter( Boolean );
	}

	function sourceCheckboxes( selected, visible ) {
		var html = '<fieldset class="fwpp-full fwpp-checks fwpp-entity-src"' + ( visible ? '' : ' hidden' ) + '><legend>Entities sources</legend>';
		Object.keys( state.meta.entity_sources || {} ).forEach( function ( key ) {
			html += '<label><input type="checkbox" name="entity_source[]" value="' + esc( key ) + '"' + ( selected.indexOf( key ) !== -1 ? ' checked' : '' ) + '> ' + esc( state.meta.entity_sources[ key ] ) + '</label>';
		} );
		return html + '</fieldset>';
	}

	function getSources( form ) {
		var list = Array.prototype.map.call( form.querySelectorAll( 'input[name="entity_source[]"]:checked' ), function ( el ) {
			return el.value;
		} );
		return ( list.length ? list : [ 'products' ] ).join( ',' );
	}

	function getPlatforms( form ) {
		return Array.prototype.map.call( form.querySelectorAll( 'input[name="platforms[]"]:checked' ), function ( el ) {
			return el.value;
		} );
	}

	function num( v ) {
		return v === null || v === undefined || v === '' ? '—' : Number( v ).toLocaleString();
	}

	function pct( v ) {
		return v === null || v === undefined ? '—' : v + '%';
	}

	function metricOptions( selected ) {
		var html = '<option value="">— Metric —</option>';
		Object.keys( state.meta.goal_metrics || {} ).forEach( function ( key ) {
			html += '<option value="' + key + '"' + ( key === selected ? ' selected' : '' ) + '>' + esc( state.meta.goal_metrics[ key ] ) + '</option>';
		} );
		return html;
	}

	function reportCard( plan ) {
		var r = plan.report || {};
		var hl = ( r.t3_highlights || [] ).length
			? '<ol class="fwpp-highlights">' + r.t3_highlights.map( function ( h ) { return '<li>' + esc( h ) + '</li>'; } ).join( '' ) + '</ol>'
			: '<p class="description">—</p>';
		return '<div class="fwpp-report">' +
			'<h3>' + esc( plan.title ) + ' <span class="fwpp-type">' + esc( plan.start_date ) + ' → ' + esc( plan.end_date ) + ( r.metric_label ? ' · ' + esc( r.metric_label ) : '' ) + '</span></h3>' +
			'<div class="fwpp-stats">' +
			'<div class="fwpp-stat"><strong>' + num( r.t1_target ) + '</strong><span>T1 Target</span></div>' +
			'<div class="fwpp-stat"><strong>' + num( r.t2_record ) + '</strong><span>T2 Top record</span></div>' +
			'<div class="fwpp-stat"><strong>' + num( r.f1_fact ) + '</strong><span>F1 Fact' + ( r.f1_source === 'auto' ? ' · auto' : '' ) + '</span></div>' +
			'<div class="fwpp-stat"><strong>' + pct( r.f2_fact_qa ) + '</strong><span>F2 Fact QA</span></div>' +
			'</div>' +
			'<h4>T3 Top-3 highlights</h4>' + hl +
			'<h4>F5 Funnel — series activity in this period</h4>' + funnelTable( r.f5_funnel ) +
			'</div>';
	}

	/**
	 * Weekly trend (3T5F): F1 bars, T1 target ticks, T2 record line. One axis, inline SVG.
	 */
	function trendChart( metric, period, projectId ) {
		var rows = state.plans.filter( function ( p ) {
			if ( projectId && String( p.project_id ) !== String( projectId ) ) {
				return false;
			}
			return p.metric === metric && p.period === period && p.start_date;
		} ).sort( function ( a, b ) {
			return a.start_date < b.start_date ? -1 : 1;
		} );

		if ( ! rows.length ) {
			return '<p class="description">No plans with this metric yet.</p>';
		}

		var record = null;
		rows.forEach( function ( p ) {
			var f = p.report ? p.report.f1_fact : p.fact;
			if ( p.status === 'closed' && f !== null && f !== undefined && ( record === null || f > record ) ) {
				record = f;
			}
		} );

		var max = 0;
		rows.forEach( function ( p ) {
			max = Math.max( max, ( p.report && p.report.f1_fact ) || 0, p.target || 0 );
		} );
		max = Math.max( max, record || 0 ) * 1.12 || 1;

		// Full width of the work area; each column keeps a minimum width, extra columns scroll horizontally.
		var COL = 64, H = 280, L = 44, R = 16, T = 24, B = 40;
		var wrap = document.querySelector( '#wpbody-content .wrap' );
		var avail = Math.max( 600, ( wrap ? wrap.clientWidth : 960 ) - 64 );
		var W = Math.max( avail, L + R + COL * rows.length );
		var cw = ( W - L - R ) / rows.length;
		var bw = Math.min( 72, cw * 0.72 );
		var y = function ( v ) { return T + ( H - T - B ) * ( 1 - v / max ); };
		var svg = '<div class="fwpp-trend-scroll"><svg class="fwpp-trend" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Weekly trend">';

		[ 0, 0.25, 0.5, 0.75, 1 ].forEach( function ( f ) {
			var v = Math.round( max * f );
			svg += '<line class="fwpp-trend__grid" x1="' + L + '" x2="' + ( W - R ) + '" y1="' + y( v ) + '" y2="' + y( v ) + '"/>' +
				'<text class="fwpp-trend__axis" x="' + ( L - 6 ) + '" y="' + ( y( v ) + 4 ) + '" text-anchor="end">' + v + '</text>';
		} );

		if ( record !== null ) {
			svg += '<line class="fwpp-trend__record" x1="' + L + '" x2="' + ( W - R ) + '" y1="' + y( record ) + '" y2="' + y( record ) + '"/>' +
				'<text class="fwpp-trend__label" x="' + ( W - R ) + '" y="' + ( y( record ) - 6 ) + '" text-anchor="end">T2 record ' + record + '</text>';
		}

		rows.forEach( function ( p, i ) {
			var cx = L + cw * i + cw / 2;
			var fact = p.report ? p.report.f1_fact : p.fact;
			var tip = esc( p.title ) + ' — T1 ' + num( p.target ) + ', F1 ' + num( fact ) + ( p.report && p.report.f2_fact_qa !== null ? ' (' + p.report.f2_fact_qa + '%)' : '' );
			svg += '<g class="fwpp-trend__col is-clickable" data-plan="' + p.id + '" tabindex="0" role="button"><title>' + tip + '</title>' +
				'<rect class="fwpp-trend__hit" x="' + ( L + cw * i ) + '" y="' + T + '" width="' + cw + '" height="' + ( H - T - B ) + '"/>';
			if ( fact !== null && fact !== undefined ) {
				var h = Math.max( 1, y( 0 ) - y( fact ) );
				svg += '<path class="fwpp-trend__bar' + ( p.status === 'active' ? ' is-active' : '' ) + '" d="M' + ( cx - bw / 2 ) + ',' + y( 0 ) + ' V' + ( y( 0 ) - h + 4 ) + ' q0,-4 4,-4 H' + ( cx + bw / 2 - 4 ) + ' q4,0 4,4 V' + y( 0 ) + ' Z"/>' +
					// Value sits above the bar; inside it when the target label is too close.
					( p.target !== null && Math.abs( y( fact ) - y( p.target ) ) < 18 && h > 22
						? '<text class="fwpp-trend__value is-inside" x="' + cx + '" y="' + ( y( fact ) + 16 ) + '" text-anchor="middle">' + fact + '</text>'
						: '<text class="fwpp-trend__value" x="' + cx + '" y="' + ( y( fact ) - 6 ) + '" text-anchor="middle">' + fact + '</text>' );
			}
			if ( p.target !== null ) {
				svg += '<line class="fwpp-trend__target" x1="' + ( cx - bw / 2 - 6 ) + '" x2="' + ( cx + bw / 2 + 6 ) + '" y1="' + y( p.target ) + '" y2="' + y( p.target ) + '"/>' +
					'<text class="fwpp-trend__label" x="' + cx + '" y="' + ( y( p.target ) - 6 ) + '" text-anchor="middle">T1 ' + p.target + '</text>';
			}
			svg += '<text class="fwpp-trend__axis" x="' + cx + '" y="' + ( H - B + 18 ) + '" text-anchor="middle">' + esc( p.start_date.slice( 5 ) ) + '</text></g>';
		} );

		svg += '</svg></div>';

		return '<div class="fwpp-trend-legend">' +
			'<span><i class="fwpp-key fwpp-key--bar"></i>F1 Fact</span>' +
			'<span><i class="fwpp-key fwpp-key--target"></i>T1 Target</span>' +
			'<span><i class="fwpp-key fwpp-key--record"></i>T2 Record</span>' +
			'</div><div class="fwpp-trend-box">' + svg + '</div>';
	}

	/** Toolbar button: pull fresh statistics from GA and social sources, then redraw. */
	function refreshStats() {
		var buttons = document.querySelectorAll( '.fwpp-refresh-stats' );
		if ( buttons[ 0 ] && buttons[ 0 ].classList.contains( 'is-busy' ) ) {
			return;
		}
		buttons.forEach( function ( b ) { b.classList.add( 'is-busy' ); b.disabled = true; } );
		var done = function ( msg ) {
			document.querySelectorAll( '.fwpp-refresh-stats' ).forEach( function ( b ) { b.classList.remove( 'is-busy' ); b.disabled = false; } );
			if ( window.wp && wp.a11y ) {
				wp.a11y.speak( msg );
			}
		};
		api( 'stats/refresh', { method: 'POST' } ).then( function ( res ) {
			var errors = [];
			var r = ( res && res.results ) || {};
			if ( r.google && r.google !== 'ok' ) {
				errors.push( 'Google: ' + r.google );
			}
			Object.keys( r.social || {} ).forEach( function ( k ) {
				if ( r.social[ k ] !== 'ok' ) {
					errors.push( k + ': ' + r.social[ k ] );
				}
			} );
			return loadAll().then( renderPage ).then( function () {
				done( errors.length ? 'Statistics refreshed with errors' : 'Statistics refreshed' );
				if ( errors.length ) {
					document.querySelectorAll( '.fwpp-refresh-stats' ).forEach( function ( b ) { b.title = 'Last refresh: ' + errors.join( '; ' ); b.classList.add( 'has-error' ); } );
				}
			} );
		} ).catch( function () {
			done( 'Statistics refresh failed' );
		} );
	}

	/** Click on a week of the trend: day-by-day breakdown, total and change against the previous week. */
	function onTrendWeek( e ) {
		var refresh = e.target.closest( '.fwpp-refresh-stats' );
		if ( refresh ) {
			e.preventDefault();
			refreshStats();
			return;
		}
		var close = e.target.closest( '.fwpp-days__close' );
		if ( close ) {
			close.closest( '.fwpp-days' ).remove();
			return;
		}
		var col = e.target.closest( '.fwpp-trend__col.is-clickable' );
		if ( ! col ) {
			return;
		}
		e.preventDefault();
		var box = col.closest( '.fwpp-trend-box' );
		var plan = state.plans.find( function ( p ) { return String( p.id ) === col.getAttribute( 'data-plan' ); } );
		if ( ! box || ! plan ) {
			return;
		}
		box.querySelectorAll( '.fwpp-trend__col.is-selected' ).forEach( function ( c ) { c.classList.remove( 'is-selected' ); } );
		var old = box.querySelector( '.fwpp-days' );
		if ( old && old.getAttribute( 'data-plan' ) === String( plan.id ) ) {
			old.remove();
			return;
		}
		if ( old ) {
			old.remove();
		}
		col.classList.add( 'is-selected' );

		var pop = document.createElement( 'div' );
		pop.className = 'fwpp-days';
		pop.setAttribute( 'data-plan', plan.id );
		var colBox = col.getBoundingClientRect();
		var boxRect = box.getBoundingClientRect();
		var left = colBox.right - boxRect.left + 8;
		if ( left + 240 > boxRect.width ) {
			left = Math.max( 0, colBox.left - boxRect.left - 248 );
		}
		pop.style.left = left + 'px';
		pop.innerHTML = '<p class="description">Loading…</p>';
		box.appendChild( pop );

		var fact = function ( p ) { return p ? ( p.report ? p.report.f1_fact : p.fact ) : null; };
		var prevStart = new Date( plan.start_date + 'T00:00:00Z' );
		prevStart.setUTCDate( prevStart.getUTCDate() - 7 );
		prevStart = prevStart.toISOString().slice( 0, 10 );
		var prev = state.plans.find( function ( p ) {
			return p.metric === plan.metric && String( p.project_id ) === String( plan.project_id ) && p.start_date === prevStart;
		} );
		var names = [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ];

		api( 'plans/' + plan.id + '/days' ).then( function ( res ) {
			var days = ( res && res.days ) || [];
			var total = fact( plan );
			var before = fact( prev );
			var diff = '';
			if ( total !== null && total !== undefined && before !== null && before !== undefined ) {
				var d = total - before;
				var share = before ? ' (' + ( d >= 0 ? '+' : '' ) + Math.round( d / before * 100 ) + '%)' : '';
				diff = '<span class="fwpp-days__diff ' + ( d >= 0 ? 'is-up' : 'is-down' ) + '" title="vs ' + esc( prev.title ) + ': ' + before + '">' + ( d >= 0 ? '+' : '' ) + d + share + '</span>';
			}
			pop.innerHTML = '<button type="button" class="fwpp-days__close" aria-label="Close">×</button>' +
				'<strong class="fwpp-days__title">' + esc( plan.title ) + '</strong>' +
				'<table class="fwpp-days__table"><tbody>' +
				days.map( function ( day ) {
					return '<tr><td>' + names[ new Date( day.date + 'T00:00:00Z' ).getUTCDay() ] + ' <span class="fwpp-days__date">' + esc( day.date.slice( 5 ) ) + '</span></td><td>' + num( day.value ) + '</td></tr>';
				} ).join( '' ) +
				'</tbody><tfoot><tr><th>Total</th><th>' + num( total ) + ' ' + diff + '</th></tr></tfoot></table>';
		} ).catch( function () {
			pop.innerHTML = '<button type="button" class="fwpp-days__close" aria-label="Close">×</button><p class="description">Could not load days.</p>';
		} );
	}

	// Colour of a goal metric in grouped charts: platform colours, then a neutral palette.
	function metricColor( metric, i ) {
		var known = { youtube: '#d63638', tiktok: '#1d2327', facebook: '#2271b1', instagram: '#c13584', linkedin: '#0a66c2' };
		for ( var k in known ) {
			if ( metric.indexOf( k ) !== -1 ) {
				return known[ k ];
			}
		}
		return [ '#72aee6', '#00a32a', '#dba617', '#8c8f94', '#9b51e0' ][ i % 5 ];
	}

	function metricLabel( metric ) {
		return ( state.meta.goal_metrics || {} )[ metric ] || metric;
	}

	/** Current week of several metrics side by side: one card per platform with fact, target and change. */
	function metricsTable( currents ) {
		var fact = function ( p ) { return p ? ( p.report ? p.report.f1_fact : p.fact ) : null; };
		return '<div class="fwpp-platforms">' + currents.map( function ( p, i ) {
			var color = metricColor( p.metric, i );
			var parts = metricLabel( p.metric ).split( ' · ' );
			var name = parts.length > 1 ? parts.slice( 1 ).join( ' · ' ) : parts[ 0 ];
			var kind = parts.length > 1 ? parts[ 0 ] : '';
			var f = fact( p );
			var has = f !== null && f !== undefined;
			var pctDone = has && p.target ? Math.min( 100, Math.round( f / p.target * 100 ) ) : 0;
			var prevStart = new Date( p.start_date + 'T00:00:00Z' );
			prevStart.setUTCDate( prevStart.getUTCDate() - 7 );
			prevStart = prevStart.toISOString().slice( 0, 10 );
			var prev = state.plans.find( function ( x ) {
				return x.metric === p.metric && String( x.project_id ) === String( p.project_id ) && x.start_date === prevStart;
			} );
			var before = fact( prev );
			var delta = '';
			if ( has && before !== null && before !== undefined ) {
				var d = f - before;
				delta = '<span class="fwpp-platform__delta ' + ( d >= 0 ? 'is-up' : 'is-down' ) + '" title="vs ' + esc( prev.title ) + ': ' + before + '">' +
					( d >= 0 ? '▲ +' : '▼ ' ) + d + ( before ? ' (' + ( d >= 0 ? '+' : '' ) + Math.round( d / before * 100 ) + '%)' : '' ) + '</span>';
			}
			return '<div class="fwpp-platform" style="--fwpp-c:' + color + '">' +
				'<div class="fwpp-platform__head"><strong>' + esc( name ) + '</strong><span>' + esc( kind ) + '</span></div>' +
				'<div class="fwpp-platform__value">' + ( has ? num( f ) : '—' ) + '<small>' + ( p.target !== null && p.target !== undefined ? ' / ' + num( p.target ) : '' ) + '</small></div>' +
				'<div class="fwpp-platform__bar" title="' + pctDone + '% of T1"><i style="width:' + pctDone + '%"></i></div>' +
				'<div class="fwpp-platform__foot">' + ( delta || '<span class="fwpp-platform__delta">—</span>' ) +
				'<span title="' + esc( p.title ) + '">' + esc( p.start_date.slice( 5 ) ) + ' → ' + esc( p.end_date.slice( 5 ) ) + '</span></div>' +
				'</div>';
		} ).join( '' ) + '</div>';
	}

	/**
	 * Weekly trend of several metrics in one chart: per week a group of bars, one per metric, each with its T1 tick.
	 */
	function groupedTrendChart( metrics, period, projectId ) {
		var byWeek = {};
		var max = 0;
		state.plans.forEach( function ( p ) {
			if ( ( projectId && String( p.project_id ) !== String( projectId ) ) || metrics.indexOf( p.metric ) === -1 || p.period !== period || ! p.start_date ) {
				return;
			}
			byWeek[ p.start_date ] = byWeek[ p.start_date ] || {};
			byWeek[ p.start_date ][ p.metric ] = p;
			max = Math.max( max, ( p.report && p.report.f1_fact ) || 0, p.target || 0 );
		} );
		var weeks = Object.keys( byWeek ).sort().slice( -12 );
		if ( ! weeks.length ) {
			return '<p class="description">No plans with these metrics yet.</p>';
		}
		max = max * 1.12 || 1;

		var n = metrics.length;
		var COL = 40 + 26 * n, H = 280, L = 44, R = 16, T = 24, B = 40;
		var wrap = document.querySelector( '#wpbody-content .wrap' );
		var avail = Math.max( 600, ( wrap ? wrap.clientWidth : 960 ) - 64 );
		var W = Math.max( avail, L + R + COL * weeks.length );
		var cw = ( W - L - R ) / weeks.length;
		var bw = Math.min( 28, ( cw * 0.8 ) / n );
		var y = function ( v ) { return T + ( H - T - B ) * ( 1 - v / max ); };
		var svg = '<div class="fwpp-trend-scroll"><svg class="fwpp-trend" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Weekly trend by metric">';

		[ 0, 0.25, 0.5, 0.75, 1 ].forEach( function ( f ) {
			var v = Math.round( max * f );
			svg += '<line class="fwpp-trend__grid" x1="' + L + '" x2="' + ( W - R ) + '" y1="' + y( v ) + '" y2="' + y( v ) + '"/>' +
				'<text class="fwpp-trend__axis" x="' + ( L - 6 ) + '" y="' + ( y( v ) + 4 ) + '" text-anchor="end">' + v + '</text>';
		} );

		weeks.forEach( function ( week, wi ) {
			var cx = L + cw * wi + cw / 2;
			var x0 = cx - ( bw * n ) / 2;
			svg += '<g class="fwpp-trend__col">';
			metrics.forEach( function ( metric, mi ) {
				var p = byWeek[ week ][ metric ];
				if ( ! p ) {
					return;
				}
				var fact = p.report ? p.report.f1_fact : p.fact;
				var bx = x0 + bw * mi;
				var color = metricColor( metric, mi );
				svg += '<g><title>' + esc( metricLabel( metric ) ) + ' · ' + esc( p.title ) + ' — T1 ' + num( p.target ) + ', F1 ' + num( fact ) + '</title>' +
					'<rect class="fwpp-trend__hit" x="' + bx + '" y="' + T + '" width="' + bw + '" height="' + ( H - T - B ) + '"/>';
				if ( fact !== null && fact !== undefined ) {
					var h = Math.max( 1, y( 0 ) - y( fact ) );
					svg += '<rect x="' + ( bx + 1 ) + '" y="' + ( y( 0 ) - h ) + '" width="' + Math.max( 1, bw - 2 ) + '" height="' + h + '" rx="2" fill="' + color + '"' + ( p.status === 'active' ? '' : ' fill-opacity="0.55"' ) + '/>' +
						'<text class="fwpp-trend__value is-small" x="' + ( bx + bw / 2 ) + '" y="' + ( y( fact ) - 4 ) + '" text-anchor="middle">' + fact + '</text>';
				}
				if ( p.target !== null ) {
					svg += '<line class="fwpp-trend__target" x1="' + bx + '" x2="' + ( bx + bw ) + '" y1="' + y( p.target ) + '" y2="' + y( p.target ) + '"/>';
				}
				svg += '</g>';
			} );
			svg += '<text class="fwpp-trend__axis" x="' + cx + '" y="' + ( H - B + 18 ) + '" text-anchor="middle">' + esc( week.slice( 5 ) ) + '</text></g>';
		} );
		svg += '</svg></div>';

		return '<div class="fwpp-trend-legend">' + metrics.map( function ( metric, i ) {
			return '<span><i class="fwpp-key fwpp-key--swatch" style="background:' + metricColor( metric, i ) + '"></i>' + esc( metricLabel( metric ) ) + '</span>';
		} ).join( '' ) + '<span><i class="fwpp-key fwpp-key--target"></i>T1 Target</span></div>' + svg;
	}

	function sourceFields( item ) {
		var type = item.source_type || '';
		var taxOpts = '<option value="">— Taxonomy —</option>' + state.sources.taxonomies.map( function ( t ) {
			return '<option value="' + esc( t.name ) + '"' + ( t.name === item.source_taxonomy ? ' selected' : '' ) + '>' + esc( t.label ) + '</option>';
		} ).join( '' );
		var parentOpts = '<option value="0">— Parent —</option>' + state.sources.parents.map( function ( p ) {
			return '<option value="' + p.id + '"' + ( String( p.id ) === String( item.source_parent ) ? ' selected' : '' ) + '>' + esc( p.title ) + '</option>';
		} ).join( '' );
		return '<label>Series source<select name="source_type">' +
			'<option value="">None</option>' +
			'<option value="taxonomy"' + ( type === 'taxonomy' ? ' selected' : '' ) + '>Taxonomy term</option>' +
			'<option value="parent"' + ( type === 'parent' ? ' selected' : '' ) + '>Parent page</option>' +
			'<option value="post"' + ( type === 'post' ? ' selected' : '' ) + '>Record (page / CPT)</option>' +
			'</select></label>' +
			'<label class="fwpp-src fwpp-src--post"' + ( type === 'post' ? '' : ' hidden' ) + '>Record type<select name="source_post_type">' +
			'<option value="">— Type —</option>' + ( state.sources.post_types || [] ).map( function ( t ) {
				return '<option value="' + esc( t.name ) + '"' + ( t.name === item.source_post_type ? ' selected' : '' ) + '>' + esc( t.label ) + '</option>';
			} ).join( '' ) + '</select></label>' +
			'<label class="fwpp-src fwpp-src--post"' + ( type === 'post' ? '' : ' hidden' ) + '>Record<select name="source_post" data-selected="' + esc( item.source_post || 0 ) + '"><option value="0">— Record —</option></select></label>' +
			'<label class="fwpp-src fwpp-src--taxonomy"' + ( type === 'taxonomy' ? '' : ' hidden' ) + '>Taxonomy<select name="source_taxonomy">' + taxOpts + '</select></label>' +
			'<label class="fwpp-src fwpp-src--taxonomy"' + ( type === 'taxonomy' ? '' : ' hidden' ) + '>Term<select name="source_term">' + termOptions( item.source_taxonomy, item.source_term ) + '</select></label>' +
			'<label class="fwpp-src fwpp-src--parent"' + ( type === 'parent' ? '' : ' hidden' ) + '>Parent<select name="source_parent">' + parentOpts + '</select></label>';
	}

	function termOptions( taxonomy, selected ) {
		var tax = state.sources.taxonomies.find( function ( t ) { return t.name === taxonomy; } );
		var html = '<option value="0">— Term —</option>';
		( tax ? tax.terms : [] ).forEach( function ( t ) {
			html += '<option value="' + t.id + '"' + ( String( t.id ) === String( selected ) ? ' selected' : '' ) + '>' + esc( t.name ) + ' (' + t.count + ')</option>';
		} );
		return html;
	}

	function bindSourceFields( form ) {
		if ( ! form.source_type ) {
			return;
		}
		var sync = function () {
			var type = form.source_type.value;
			form.querySelectorAll( '.fwpp-src' ).forEach( function ( el ) {
				el.hidden = ! el.classList.contains( 'fwpp-src--' + type );
			} );
		};
		form.source_type.addEventListener( 'change', sync );
		form.source_taxonomy.addEventListener( 'change', function () {
			form.source_term.innerHTML = termOptions( form.source_taxonomy.value, 0 );
		} );
		var loadPosts = function () {
			var type = form.source_post_type.value;
			var selected = form.source_post.getAttribute( 'data-selected' ) || '0';
			form.source_post.innerHTML = '<option value="0">— Record —</option>';
			if ( ! type ) {
				return;
			}
			api( 'posts?post_type=' + encodeURIComponent( type ) ).then( function ( list ) {
				form.source_post.innerHTML = '<option value="0">— Record —</option>' + ( list || [] ).map( function ( p ) {
					return '<option value="' + p.id + '"' + ( String( p.id ) === String( selected ) ? ' selected' : '' ) + '>' + esc( p.title ) + '</option>';
				} ).join( '' );
			} );
		};
		form.source_post_type.addEventListener( 'change', function () {
			form.source_post.setAttribute( 'data-selected', '0' );
			loadPosts();
		} );
		loadPosts();
		sync();
	}

	function sourcePayload( form ) {
		return {
			source_type: form.source_type.value,
			source_taxonomy: form.source_taxonomy.value,
			source_term: parseInt( form.source_term.value, 10 ) || 0,
			source_parent: parseInt( form.source_parent.value, 10 ) || 0,
			source_post: parseInt( form.source_post.value, 10 ) || 0,
			product_id: form.product_id ? parseInt( form.product_id.value, 10 ) || 0 : 0,
		};
	}

	function itemLabel( i ) {
		var prefix = i.product || i.source_post_title;
		return ( prefix ? prefix + ' · ' : '' ) + i.title;
	}

	function seriesLine( stats ) {
		if ( ! stats ) {
			return '';
		}
		var w = stats.wp || {};
		var html = '<small class="fwpp-series">WP: ' + w.total + ' total · +' + w.published + ' new · ' + w.updated + ' updated' +
			( w.scheduled ? ' · ' + w.scheduled + ' scheduled' : '' ) + ( w.drafts ? ' · ' + w.drafts + ' drafts' : '' );
		if ( stats.social ) {
			var sc = stats.social;
			html += '<br>Social: ' + sc.published + ' published · ' + sc.scheduled + ' scheduled · ' + sc.waiting + ' waiting · ' + sc.failed + ' failed';
		}
		return html + '</small>';
	}

	var ACTION_LABEL = { published: 'Published', updated: 'Updated', scheduled: 'Scheduled' };

	function socialBadges( list ) {
		var counts = {};
		( list || [] ).forEach( function ( e ) {
			counts[ e.status ] = ( counts[ e.status ] || 0 ) + 1;
		} );
		return Object.keys( counts ).map( function ( k ) {
			return '<span class="fwpp-sbadge fwpp-sbadge--' + esc( k ) + '">' + esc( k ) + ' ' + counts[ k ] + '</span>';
		} ).join( ' ' );
	}

	function seriesBlock( plan ) {
		var series = state.items.filter( function ( i ) {
			return i.source_type && String( i.plan_id ) === String( plan.id );
		} );
		if ( ! series.length ) {
			return '';
		}
		return '<div class="fwpp-series-list">' + series.map( function ( it ) {
			var mats = ( it.series && it.series.materials ) || [];
			return '<details class="fwpp-series-item"><summary><strong>' + esc( it.title ) + '</strong> — ' + mats.length + ' materials in period</summary>' +
				( mats.length ? '<table class="widefat striped fwpp-materials"><thead><tr><th>Date</th><th>Material</th><th>Site</th><th>Social</th></tr></thead><tbody>' +
					mats.map( function ( m ) {
						return '<tr><td>' + esc( m.date ) + '</td><td><a href="' + esc( m.edit_url ) + '" target="_blank">' + esc( m.title ) + '</a> <span class="fwpp-type">' + esc( m.type ) + '</span></td>' +
							'<td>' + ( m.action ? '<span class="fwpp-badge fwpp-badge--' + esc( m.action ) + '">' + esc( ACTION_LABEL[ m.action ] || m.action ) + '</span>' : '—' ) + '</td>' +
							'<td>' + ( socialBadges( m.social ) || '—' ) + '</td></tr>';
					} ).join( '' ) + '</tbody></table>' : '<p class="description">Nothing published, updated or scheduled in this period.</p>' ) +
				'</details>';
		} ).join( '' ) + '</div>';
	}

	function materialEvents() {
		var out = [];
		state.items.forEach( function ( it ) {
			if ( ! it.source_type || ! it.series ) {
				return;
			}
			if ( state.selectedPlanId && it.plan_id !== state.selectedPlanId ) {
				return;
			}
			var short = it.title.replace( /^Series:\s*/i, '' );
			( it.series.materials || [] ).forEach( function ( m ) {
				var failed = ( m.social || [] ).some( function ( e ) { return e.status === 'failed'; } );
				out.push( {
					id: 'mat-' + it.id + '-' + m.id,
					title: short + ' · ' + m.title,
					start: m.date,
					allDay: true,
					order: 2,
					url: m.edit_url,
					classNames: [ 'fwpp-mat-event', 'fwpp-mat-event--' + ( failed ? 'failed' : ( m.action || 'social' ) ) ],
				} );
			} );
		} );
		return out;
	}

	function funnelTable( funnel ) {
		if ( ! funnel ) {
			return '<p class="description">No series bound to this plan. Add an Item with a series source.</p>';
		}
		var row = function ( title, wp, sc ) {
			sc = sc || {};
			return '<tr><td>' + title + '</td><td>' + ( wp.total || 0 ) + '</td><td>' + ( wp.published || 0 ) + '</td><td>' + ( wp.updated || 0 ) + '</td>' +
				'<td>' + ( sc.published || 0 ) + '</td><td>' + ( sc.scheduled || 0 ) + '</td><td>' + ( sc.waiting || 0 ) + '</td><td>' + ( sc.failed || 0 ) + '</td></tr>';
		};
		return '<table class="wp-list-table widefat striped fwpp-funnel"><thead><tr><th>Series</th><th>Total</th><th>New</th><th>Updated</th><th>Social ✓</th><th>Scheduled</th><th>Waiting</th><th>Failed</th></tr></thead><tbody>' +
			funnel.rows.map( function ( r ) { return row( esc( r.title ), r.wp, r.social ); } ).join( '' ) +
			( funnel.rows.length > 1 ? row( '<strong>Total</strong>', funnel.totals.wp, funnel.totals.social ) : '' ) +
			'</tbody></table>';
	}

	function itemForm( item ) {
		item = item || {};
		return (
			'<form class="fwpp-item-form">' +
			'<div class="fwpp-form-grid">' +
			'<label class="fwpp-full">Title<input type="text" name="title" required value="' + esc( item.title || '' ) + '"></label>' +
			'<label>Project<select name="project_id">' + projectOptions( item.project_id || 0 ) + '</select></label>' +
			'<label>Plan<select name="plan_id">' + planOptions( item.plan_id || 0, item.project_id ) + '</select></label>' +
			'<label class="fwpp-full">Product<select name="product_id"><option value="0">— None —</option>' + state.products.map( function ( pr ) {
				return '<option value="' + pr.id + '"' + ( String( pr.id ) === String( item.product_id ) ? ' selected' : '' ) + '>' + esc( pr.name ) + ' (' + esc( pr.slug ) + ')</option>';
			} ).join( '' ) + '</select></label>' +
			'<label>Type<select name="type">' + selectOptions( state.meta.item_types, item.type || 'strategy-task' ) + '</select></label>' +
			'<label>Status<select name="status"' + ( item.auto_status ? ' disabled' : '' ) + '>' + selectOptions( state.meta.item_statuses, item.status || 'idea' ) + '</select>' +
			( item.auto_status ? '<small>Series: set automatically from the plan dates</small>' : '' ) + '</label>' +
			'<label>Due date<input type="date" name="due_date" value="' + esc( item.due_date || '' ) + '"></label>' +
			sourceFields( item ) +
			platformCheckboxes( item.platforms || [] ) +
			'<label class="fwpp-full">Notes<textarea name="notes" rows="4">' + esc( item.notes || '' ) + '</textarea></label>' +
			'</div>' +
			( item.series ? '<p>' + seriesLine( item.series ) + '</p>' : '' ) +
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
			'<h3 class="fwpp-section">3T5F</h3>' +
			'<div class="fwpp-form-grid">' +
			'<label class="fwpp-full">Goal metric (outcome) <a href="edit-tags.php?taxonomy=fwpp_metric&amp;post_type=fwpp_plan" target="_blank">Edit list</a><select name="metric">' + metricOptions( plan.metric || '' ) + '</select></label>' +
			'<label>T1 Target<input type="number" min="0" name="target" value="' + esc( plan.target == null ? '' : plan.target ) + '"></label>' +
			'<label>F1 Fact<input type="number" min="0" name="fact" value="' + esc( plan.fact == null ? '' : plan.fact ) + '"><small>Manual until a metric provider is connected</small></label>' +
			[ 0, 1, 2 ].map( function ( i ) {
				return '<label class="fwpp-full">T3 Highlight ' + ( i + 1 ) + '<input type="text" name="highlight_' + i + '" value="' + esc( ( plan.highlights || [] )[ i ] || '' ) + '"></label>';
			} ).join( '' ) +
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
		bindSourceFields( modal.querySelector( 'form' ) );
		bindProjectForm();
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
				Object.assign( payload, sourcePayload( form ) );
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
					metric: form.metric.value,
					target: form.target.value,
					fact: form.fact.value,
					highlights: [ form.highlight_0.value, form.highlight_1.value, form.highlight_2.value ],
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
		var activePlans = state.plans.filter( function ( p ) { return p.status === 'active'; } );

		var goalEl = document.getElementById( 'fwpp-current-goal' );
		if ( goalEl ) {
			var today = new Date().toISOString().slice( 0, 10 );
			goalEl.innerHTML = state.projects.map( function ( project ) {
				var own = activePlans.filter( function ( p ) {
					return String( p.project_id ) === String( project.id ) && p.metric;
				} );
				// One current plan per metric: platforms (Views · YouTube, · TikTok…) stay separate, never merged.
				var metrics = [];
				own.forEach( function ( p ) {
					if ( metrics.indexOf( p.metric ) === -1 ) {
						metrics.push( p.metric );
					}
				} );
				var currents = metrics.map( function ( metric ) {
					var mine = own.filter( function ( p ) { return p.metric === metric; } );
					return mine.find( function ( p ) { return p.start_date <= today && p.end_date >= today; } ) ||
						mine.slice().sort( function ( a, b ) { return a.start_date < b.start_date ? -1 : 1; } )[ 0 ];
				} );
				var slot = project.project_type === 'entities' ? '<div class="fwpp-goal-head__tools" data-project="' + project.id + '"></div>' : '';
				var html = '<div class="fwpp-project-goal"><div class="fwpp-goal-head"><h2>' + esc( project.title ) + '</h2>' + slot + projectAdminLinks( project ) + '</div>';
				var entities = project.project_type === 'entities' ? '<div class="fwpp-entities" data-project="' + project.id + '"></div>' : '';
				if ( ! currents.length ) {
					return html + ( entities || '<p class="description">No active plan with a goal metric. <a href="admin.php?page=fwpp-plans">Set T1 on a plan →</a></p>' ) + '</div>';
				}
				if ( currents.length > 1 ) {
					// Several metrics (e.g. views per platform): one table and one grouped chart, never summed.
					return html + metricsTable( currents ) +
						'<h4>Weekly trend</h4>' +
						groupedTrendChart( metrics, 'weekly', project.id ) + entities + '</div>';
				}
				return html + reportCard( currents[ 0 ] ) +
					'<h4>' + esc( metricLabel( currents[ 0 ].metric ) ) + ' — weekly trend</h4>' + trendChart( currents[ 0 ].metric, 'weekly', project.id ) + entities + '</div>';
			} ).join( '' );
			if ( ! goalEl.dataset.daysBound ) {
				goalEl.dataset.daysBound = '1';
				goalEl.addEventListener( 'click', onTrendWeek );
				goalEl.addEventListener( 'keydown', function ( e ) {
					if ( e.key === 'Enter' || e.key === ' ' ) {
						onTrendWeek( e );
					}
				} );
			}
			goalEl.querySelectorAll( '.fwpp-entities' ).forEach( function ( box ) {
				var pr = state.projects.find( function ( x ) { return String( x.id ) === box.getAttribute( 'data-project' ); } );
				if ( pr ) {
					renderEntitiesPanel( box, pr );
				}
			} );
		}

		var quick = document.getElementById( 'fwpp-quick-add-form' );
		if ( quick ) {
			quick.innerHTML = itemForm( { project_id: state.projects[ 0 ] ? state.projects[ 0 ].id : 0, plan_id: activePlans[ 0 ] ? activePlans[ 0 ].id : 0 } );
			bindSourceFields( quick.querySelector( 'form' ) );
			quick.querySelector( 'form' ).addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				var f = e.target;
				api( 'items', {
					method: 'POST',
					body: Object.assign( sourcePayload( f ), {
						title: f.title.value.trim(),
						project_id: parseInt( f.project_id.value, 10 ) || 0,
						plan_id: parseInt( f.plan_id.value, 10 ) || 0,
						type: f.type.value,
						status: f.status.value,
						due_date: f.due_date.value,
						notes: f.notes.value,
						platforms: getPlatforms( f ),
					} ),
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

	function rowActions( cls, id ) {
		return '<div class="row-actions"><span class="edit"><button type="button" class="button-link ' + cls + '" data-id="' + id + '">Edit</button></span></div>';
	}

	// Drag handle cell: drag the row, or move it with the up and down arrow keys.
	function sortCell( title ) {
		return '<td class="fwpp-sort"><button type="button" aria-label="' + esc( 'Move ' + title + ': drag, or use the up and down arrow keys' ) + '"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button></td>';
	}

	/**
	 * Order of rows by dragging. Each item (tr or tbody) carries data-id; the order is saved to /order.
	 *
	 * @param {Element} box   Element whose direct children are the sortable items.
	 * @param {string}  type  project | plan.
	 * @param {Array}   list  state array to keep in the same order.
	 */
	function makeSortable( box, type, list ) {
		var save = function () {
			var ids = Array.prototype.map.call( box.querySelectorAll( ':scope > [data-id]' ), function ( el ) {
				return Number( el.getAttribute( 'data-id' ) );
			} );
			list.sort( function ( a, b ) { return ids.indexOf( Number( a.id ) ) - ids.indexOf( Number( b.id ) ); } );
			api( 'order', { method: 'POST', body: { type: type, ids: ids } } ).then( function () {
				box.classList.remove( 'is-unsaved' );
				wp.a11y && wp.a11y.speak( fwppPlanner.i18n.orderSaved );
			} ).catch( function () {
				box.classList.add( 'is-unsaved' );
				box.setAttribute( 'data-message', fwppPlanner.i18n.orderUnsaved );
				wp.a11y && wp.a11y.speak( fwppPlanner.i18n.orderUnsaved, 'assertive' );
			} );
		};
		if ( typeof jQuery !== 'undefined' && jQuery.fn.sortable ) {
			jQuery( box ).sortable( {
				items: '> [data-id]',
				axis: 'y',
				handle: '.fwpp-sort button',
				cancel: '',
				placeholder: 'fwpp-sort-place',
				forcePlaceholderSize: true,
				helper: function ( e, item ) {
					item.find( 'td' ).each( function () {
						jQuery( this ).width( jQuery( this ).width() );
					} );
					return item;
				},
				start: function ( e, ui ) {
					var cols = ui.item.is( 'tr' ) ? ui.item.children().length : ui.item.find( 'tr' ).first().children().length;
					var cell = '<td colspan="' + cols + '"></td>';
					ui.placeholder.html( ui.item.is( 'tr' ) ? cell : '<tr>' + cell + '</tr>' ).height( ui.item.outerHeight() );
				},
				stop: function ( e, ui ) {
					ui.item.find( 'td' ).css( 'width', '' );
				},
				update: save,
			} );
		}
		box.addEventListener( 'keydown', function ( e ) {
			var button = e.target.closest( '.fwpp-sort button' );
			var item = button && button.closest( '[data-id]' );
			if ( ! item || item.parentNode !== box || ( 'ArrowUp' !== e.key && 'ArrowDown' !== e.key ) ) {
				return;
			}
			e.preventDefault();
			if ( 'ArrowUp' === e.key && item.previousElementSibling && item.previousElementSibling.hasAttribute( 'data-id' ) ) {
				box.insertBefore( item, item.previousElementSibling );
			} else if ( 'ArrowDown' === e.key && item.nextElementSibling ) {
				box.insertBefore( item.nextElementSibling, item );
			} else {
				return;
			}
			button.focus();
			save();
		} );
	}

	function projectForm( p ) {
		p = p || {};
		var type = p.project_type || 'goal';
		return '<form class="fwpp-project-form"><div class="fwpp-form-grid">' +
			'<label class="fwpp-full">Title<input type="text" name="title" required value="' + esc( p.title || '' ) + '"></label>' +
			'<label>Project type<select name="project_type">' + selectOptions( state.meta.project_types, type ) + '</select></label>' +
			sourceCheckboxes( entitySources( p ), type === 'entities' ) +
			'<label class="fwpp-full">Notes<textarea name="notes" rows="4">' + esc( p.notes || '' ) + '</textarea></label>' +
			'</div><div class="fwpp-modal__actions">' +
			( p.id ? '<button type="button" class="button button-link-delete fwpp-delete">Delete</button>' : '' ) +
			'<button type="button" class="button fwpp-cancel">Cancel</button><button type="submit" class="button button-primary">Save</button></div></form>';
	}

	function productPeriod() {
		var today = new Date();
		var iso = function ( d ) { return d.toISOString().slice( 0, 10 ); };
		if ( state.productPeriod === '7d' ) {
			return [ iso( new Date( Date.now() - 6 * 864e5 ) ), iso( today ) ];
		}
		if ( state.productPeriod === 'prev' ) {
			var first = new Date( Date.UTC( today.getUTCFullYear(), today.getUTCMonth() - 1, 1 ) );
			var last = new Date( Date.UTC( today.getUTCFullYear(), today.getUTCMonth(), 0 ) );
			return [ iso( first ), iso( last ) ];
		}
		return [ iso( new Date( Date.now() - 29 * 864e5 ) ), iso( today ) ];
	}

	function entRange( view, anchor ) {
		var d = new Date( anchor + 'T00:00:00Z' );
		var iso = function ( x ) { return x.toISOString().slice( 0, 10 ); };
		if ( view === 'month' ) {
			return [ iso( new Date( Date.UTC( d.getUTCFullYear(), d.getUTCMonth(), 1 ) ) ), iso( new Date( Date.UTC( d.getUTCFullYear(), d.getUTCMonth() + 1, 0 ) ) ) ];
		}
		var dow = ( d.getUTCDay() + 6 ) % 7;
		var mon = new Date( d.getTime() - dow * 864e5 );
		return [ iso( mon ), iso( new Date( mon.getTime() + 6 * 864e5 ) ) ];
	}

	function entShift( view, anchor, dir ) {
		var d = new Date( anchor + 'T00:00:00Z' );
		if ( view === 'month' ) {
			d = new Date( Date.UTC( d.getUTCFullYear(), d.getUTCMonth() + dir, 1 ) );
		} else {
			d = new Date( d.getTime() + dir * 7 * 864e5 );
		}
		return d.toISOString().slice( 0, 10 );
	}

	function entEvents( list ) {
		var events = [];
		list.forEach( function ( r ) {
			( r.tasks || [] ).forEach( function ( t ) {
				if ( ! t.due_date ) {
					return;
				}
				events.push( { date: t.due_date, entity: r.name, title: t.title, kind: 'task', label: t.type_label, status: t.status, url: '' } );
			} );
			( r.materials || [] ).forEach( function ( m ) {
				var failed = ( m.social || [] ).some( function ( e ) { return e.status === 'failed'; } );
				events.push( { date: m.date, entity: r.name, title: m.title, kind: failed ? 'failed' : ( m.action || 'social' ), label: m.type, status: m.action || 'social', url: m.edit_url } );
			} );
		} );
		return events.sort( function ( a, b ) { return a.date < b.date ? -1 : ( a.date > b.date ? 1 : 0 ); } );
	}

	function projectAdminLinks( project ) {
		var links = [
			[ 'admin.php?page=fwpp-plans', 'Plans', 'calendar-alt' ],
			[ 'admin.php?page=fwpp-items', 'Kanban', 'columns' ],
		];
		if ( project.project_type !== 'entities' ) {
			links.push( [ 'edit-tags.php?taxonomy=fwpp_metric&post_type=fwpp_plan', 'Metrics', 'chart-bar' ] );
		} else {
			entitySources( project ).forEach( function ( src ) {
				if ( src === 'products' || src.indexOf( 'products:' ) === 0 ) {
					links.push( [ 'edit-tags.php?taxonomy=fwpp_product&post_type=fwpp_item', 'Products', 'products' ] );
				} else if ( src.indexOf( 'taxonomy:' ) === 0 ) {
					links.push( [ 'edit-tags.php?taxonomy=' + encodeURIComponent( src.slice( 9 ) ), ( state.meta.entity_sources || {} )[ src ] || 'Terms', 'tag' ] );
				} else if ( src.indexOf( 'post_type:' ) === 0 ) {
					links.push( [ 'edit.php?post_type=' + encodeURIComponent( src.slice( 10 ) ), ( state.meta.entity_sources || {} )[ src ] || 'Records', 'admin-post' ] );
				}
			} );
		}
		return '<div class="fwpp-proj-tools">' + links.map( function ( l ) {
			return '<a class="fwpp-proj-tool" href="' + esc( l[ 0 ] ) + '" title="' + esc( l[ 1 ] ) + '" aria-label="' + esc( l[ 1 ] ) + '"><span class="dashicons dashicons-' + l[ 2 ] + '" aria-hidden="true"></span></a>';
		} ).join( '' ) +
			'<button type="button" class="fwpp-proj-tool fwpp-refresh-stats" title="Refresh statistics" aria-label="Refresh statistics"><span class="dashicons dashicons-update" aria-hidden="true"></span></button></div>';
	}

	function openEntityDay( date, events ) {
		var list = events.filter( function ( e ) { return e.date === date; } );
		var rows = list.map( function ( e ) {
			var title = e.url ? '<a href="' + esc( e.url ) + '" target="_blank">' + esc( e.title ) + '</a>' : esc( e.title );
			var status = e.kind === 'task' ? e.status : e.kind;
			return '<tr><td><strong>' + esc( e.entity ) + '</strong></td><td>' + title + ' <span class="fwpp-type">' + esc( e.label || '' ) + '</span></td>' +
				'<td><span class="fwpp-badge fwpp-badge--' + esc( status ) + '">' + esc( status ) + '</span></td></tr>';
		} ).join( '' );
		openModal(
			date,
			'<form>' + ( rows ? '<table class="widefat striped"><thead><tr><th>Entity</th><th>What</th><th>Status</th></tr></thead><tbody>' + rows + '</tbody></table>' : '<p class="description">Nothing on this day.</p>' ) +
			'<div class="fwpp-modal__actions"><button type="button" class="button fwpp-cancel">Close</button></div></form>',
			function () {}
		);
	}

	function openSocialDay( date, social, events ) {
		var site = ( social.site || [] ).filter( function ( r ) { return r.date === date; } );
		var posts = ( social.events || [] ).filter( function ( r ) { return r.date === date; } );
		var tasks = events.filter( function ( e ) { return e.kind === 'task' && e.date === date; } );
		var row = function ( a, b, c ) { return '<tr><td>' + a + '</td><td>' + b + '</td><td>' + c + '</td></tr>'; };
		var link = function ( url, t ) { return url ? '<a href="' + esc( url ) + '" target="_blank">' + esc( t ) + '</a>' : esc( t ); };
		var html = '';
		if ( tasks.length ) {
			html += '<h3>Tasks</h3><table class="widefat striped"><tbody>' + tasks.map( function ( t ) { return row( esc( t.entity ), esc( t.title ) + ' <span class="fwpp-type">' + esc( t.label ) + '</span>', esc( t.status ) ); } ).join( '' ) + '</tbody></table>';
		}
		if ( site.length ) {
			html += '<h3>On the site</h3><table class="widefat striped"><tbody>' + site.map( function ( r ) { return row( esc( r.type_label ), link( r.edit_url, r.title ), esc( r.action ) ); } ).join( '' ) + '</tbody></table>';
		}
		if ( posts.length ) {
			html += '<h3>Shared</h3><table class="widefat striped"><tbody>' + posts.map( function ( r ) { return row( esc( r.platform ), link( r.url || r.edit_url, r.title ), esc( r.status ) ); } ).join( '' ) + '</tbody></table>';
		}
		openModal( date, '<form>' + ( html || '<p class="description">Nothing on this day.</p>' ) + '<div class="fwpp-modal__actions"><button type="button" class="button fwpp-cancel">Close</button></div></form>', function () {} );
	}

	/**
	 * Month cells: a counter by the date, the first few chips of each group (site, then shared),
	 * the rest behind "Show more". Keeps the rows of the month at a sane height.
	 */
	function collapseDays( el ) {
		var limit = 4;
		el.querySelectorAll( '.forwp-social-month__cell' ).forEach( function ( cell ) {
			var chips = Array.prototype.filter.call( cell.children, function ( c ) { return c.classList.contains( 'forwp-social-chip' ); } );
			if ( ! chips.length ) {
				return;
			}
			var top = cell.querySelector( '.forwp-social-month__top' );
			var day = top && top.querySelector( '.forwp-social-month__day' );
			var site = chips.filter( function ( c ) { return c.classList.contains( 'forwp-social-chip--site' ); } );
			var shared = chips.filter( function ( c ) { return ! c.classList.contains( 'forwp-social-chip--site' ); } );
			var series = cell.querySelectorAll( '.forwp-social-month__series li' ).length;
			if ( day ) {
				// Total, categories, materials, reposts.
				var counts = [
					[ 'is-total', '', chips.length, 'Total' ],
					[ '', 'dashicons-category', series, 'Categories' ],
					[ '', 'dashicons-media-document', site.length, 'Materials' ],
					[ '', 'dashicons-share', shared.length, 'Reposts' ],
				];
				var box = document.createElement( 'span' );
				box.className = 'fwpp-day-counts';
				box.innerHTML = counts.map( function ( c ) {
					return '<span class="fwpp-day-count ' + c[ 0 ] + '" title="' + c[ 3 ] + ': ' + c[ 2 ] + '">' +
						( c[ 1 ] ? '<span class="dashicons ' + c[ 1 ] + '" aria-hidden="true"></span>' : '' ) + c[ 2 ] +
						'<span class="screen-reader-text"> ' + c[ 3 ] + '</span></span>';
				} ).join( '' );
				day.insertAdjacentElement( 'afterend', box );
			}
			var hidden = site.slice( limit ).concat( shared.slice( limit ) );
			if ( ! hidden.length ) {
				return;
			}
			hidden.forEach( function ( c ) { c.classList.add( 'fwpp-chip-more' ); } );
			var more = document.createElement( 'button' );
			more.type = 'button';
			more.className = 'button-link fwpp-day-more';
			more.setAttribute( 'aria-expanded', 'false' );
			more.textContent = 'Show ' + hidden.length + ' more';
			more.addEventListener( 'click', function () {
				var open = cell.classList.toggle( 'is-expanded' );
				more.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				more.textContent = open ? 'Show less' : 'Show ' + hidden.length + ' more';
			} );
			cell.appendChild( more );
		} );
	}

	function renderEntitiesPanel( el, project ) {
		state.entityView = state.entityView || {};
		state.entityAnchor = state.entityAnchor || {};
		var key = project.id;
		var view = state.entityView[ key ] || 'month';
		var anchor = state.entityAnchor[ key ] || new Date().toISOString().slice( 0, 10 );
		var range = entRange( view, anchor );
		var srcLabel = entitySources( project ).map( function ( src ) {
			return ( state.meta.entity_sources || {} )[ src ] || src;
		} ).join( ' · ' );
		var manage = '';
		var head = '<h4>Entities — ' + esc( srcLabel ) + manage + '</h4>';
		// Controls sit in the project header row (right side); fall back to the panel if there is no slot.
		var goal = el.closest( '.fwpp-project-goal' );
		var tools = ( goal && goal.querySelector( '.fwpp-goal-head__tools' ) ) || null;
		var toolbar = '<div class="fwpp-toolbar fwpp-ent-toolbar">' +
			'<span class="fwpp-type">' + range[ 0 ] + ' → ' + range[ 1 ] + '</span>' +
			'<span class="fwpp-ent-toolbar__nav">' +
			'<button type="button" class="button fwpp-ent-nav" data-dir="-1" aria-label="Previous">‹</button>' +
			'<button type="button" class="button fwpp-ent-nav" data-dir="1" aria-label="Next">›</button>' +
			'</span>' +
			'<span class="fwpp-ent-toolbar__views">' +
			'<button type="button" class="button' + ( view === 'week' ? ' button-primary' : '' ) + ' fwpp-ent-view" data-v="week">Week</button>' +
			'<button type="button" class="button' + ( view === 'month' ? ' button-primary' : '' ) + ' fwpp-ent-view" data-v="month">Month</button>' +
			'</span></div>';
		if ( tools ) {
			tools.innerHTML = toolbar;
		} else {
			head += toolbar;
		}
		var scope = tools || el;
		var bind = function () {
			scope.querySelectorAll( '.fwpp-ent-view' ).forEach( function ( b ) {
				b.addEventListener( 'click', function () {
					state.entityView[ key ] = b.getAttribute( 'data-v' );
					renderEntitiesPanel( el, project );
				} );
			} );
			scope.querySelectorAll( '.fwpp-ent-nav' ).forEach( function ( b ) {
				b.style.display = '';
				b.addEventListener( 'click', function () {
					state.entityAnchor[ key ] = entShift( view, anchor, parseInt( b.getAttribute( 'data-dir' ), 10 ) );
					renderEntitiesPanel( el, project );
				} );
			} );
		};
		el.innerHTML = head + '<p class="description">Loading…</p>';
		bind();
		api( 'projects/' + project.id + '/entities?start=' + range[ 0 ] + '&end=' + range[ 1 ] ).then( function ( data ) {
			var events = entEvents( data.entities || [] ).filter( function ( e ) {
				return e.date >= range[ 0 ] && e.date <= range[ 1 ];
			} );
			if ( view === 'week' ) {
				var rows = events.map( function ( e ) {
					var title = e.url ? '<a href="' + esc( e.url ) + '" target="_blank">' + esc( e.title ) + '</a>' : esc( e.title );
					return '<tr><td>' + esc( e.date ) + '</td><td><strong>' + esc( e.entity ) + '</strong></td><td>' + title + ' <span class="fwpp-type">' + esc( e.label || '' ) + '</span></td>' +
						'<td><span class="fwpp-badge fwpp-badge--' + esc( e.kind === 'task' ? e.status : e.kind ) + '">' + esc( e.kind === 'task' ? e.status : e.kind ) + '</span></td></tr>';
				} ).join( '' );
				el.innerHTML = head + ( rows
					? '<table class="wp-list-table widefat striped"><thead><tr><th>Date</th><th>Entity</th><th>What</th><th>Status</th></tr></thead><tbody>' + rows + '</tbody></table>'
					: '<p class="description">Nothing this week.</p>' );
				bind();
				return;
			}
			var monthKey = range[ 0 ].slice( 0, 7 );
			api( 'projects/' + project.id + '/social-calendar?month=' + monthKey ).then( function ( social ) {
				el.innerHTML = head + '<div class="forwp-social-calendar-page fwpp-social-grid">' + social.html + '</div>';
				bind();
				el.querySelectorAll( '.forwp-social-month-nav' ).forEach( function ( n ) { n.style.display = 'none'; } );
				events.filter( function ( e ) { return e.kind === 'task'; } ).forEach( function ( t ) {
					var zoom = el.querySelector( '.forwp-social-month__zoom[data-date="' + t.date + '"]' );
					var cell = zoom && zoom.closest( '.forwp-social-month__cell' );
					if ( ! cell ) {
						return;
					}
					var chip = document.createElement( 'span' );
					chip.className = 'forwp-social-chip forwp-social-chip--site fwpp-task-chip';
					chip.title = t.label + ' · ' + t.entity + ' · ' + t.title;
					chip.innerHTML = '<span class="dashicons dashicons-flag" aria-hidden="true"></span><span class="forwp-social-chip__title">' + esc( t.entity + ' · ' + t.title ) + '</span>';
					var top = cell.querySelector( '.forwp-social-month__series' ) || cell.querySelector( '.forwp-social-month__top' );
					top.insertAdjacentElement( 'afterend', chip );
				} );
				collapseDays( el );
				el.querySelectorAll( 'a[href^="#fwpp-month="]' ).forEach( function ( a ) {
					a.addEventListener( 'click', function ( ev ) {
						ev.preventDefault();
						state.entityAnchor[ key ] = a.getAttribute( 'href' ).replace( '#fwpp-month=', '' ) + '-01';
						renderEntitiesPanel( el, project );
					} );
				} );
				el.querySelectorAll( '.forwp-social-month__zoom' ).forEach( function ( b ) {
					b.addEventListener( 'click', function () {
						openSocialDay( b.getAttribute( 'data-date' ), social, events );
					} );
				} );
			} ).catch( function () {
				renderPlannerMonth();
			} );
			return;

			function renderPlannerMonth() {
			el.innerHTML = head + '<div class="fwpp-ent-cal"></div>';
			bind();
			if ( typeof FullCalendar === 'undefined' ) {
				el.querySelector( '.fwpp-ent-cal' ).innerHTML = '<p class="description">Calendar library not loaded.</p>';
				return;
			}
			var cal = new FullCalendar.Calendar( el.querySelector( '.fwpp-ent-cal' ), {
				initialView: 'dayGridMonth',
				initialDate: range[ 0 ],
				firstDay: 1,
				headerToolbar: false,
				height: 'auto',
				dayMaxEvents: false,
				events: events.map( function ( e, i ) {
					return {
						id: 'ent-' + i,
						title: ( e.kind === 'task' ? '[' + e.label + '] ' : '' ) + e.entity + ' · ' + e.title,
						start: e.date,
						allDay: true,
						url: e.url || undefined,
						classNames: [ e.kind === 'task' ? 'fwpp-ent-task' : 'fwpp-mat-event', 'fwpp-mat-event--' + e.kind ],
					};
				} ),
				eventClick: function ( info ) {
					info.jsEvent.preventDefault();
					openEntityDay( info.event.startStr.slice( 0, 10 ), events );
				},
				dateClick: function ( info ) {
					openEntityDay( info.dateStr, events );
				},
			} );
			cal.render();
			}
		} ).catch( function () {
			el.innerHTML = head + '<p class="description">Could not load entities.</p>';
			bind();
		} );
	}

	function bindProjectForm() {
		var f = document.querySelector( '#fwpp-modal .fwpp-project-form' );
		if ( ! f ) {
			return;
		}
		f.project_type.addEventListener( 'change', function () {
			f.querySelector( '.fwpp-entity-src' ).hidden = f.project_type.value !== 'entities';
		} );
	}

	function renderProjects() {
		var el = document.getElementById( 'fwpp-projects' );
		if ( ! el ) {
			return;
		}
		el.innerHTML =
			'<p><button type="button" class="button button-primary" id="fwpp-new-project">' + esc( fwppPlanner.i18n.newProject ) + '</button></p>' +
			'<table class="wp-list-table widefat fixed striped fwpp-sortable"><thead><tr><th class="fwpp-sort"><span class="screen-reader-text">Order</span></th><th class="column-primary">Project</th><th>Plans</th><th>Items</th></tr></thead><tbody>' +
			state.projects.map( function ( p ) {
				return '<tr data-id="' + p.id + '">' + sortCell( p.title ) + '<td class="column-primary"><strong><button type="button" class="button-link row-title fwpp-edit-project" data-id="' + p.id + '">' + esc( p.title ) + '</button></strong><br><small>' + esc( ( p.notes || '' ).substring( 0, 80 ) ) + '</small>' +
					rowActions( 'fwpp-edit-project', p.id ) + '</td>' +
					'<td>' + p.plan_count + '</td><td>' + p.item_count + '</td></tr>';
			} ).join( '' ) +
			'</tbody></table>';
		makeSortable( el.querySelector( 'tbody' ), 'project', state.projects );

		document.getElementById( 'fwpp-new-project' ).addEventListener( 'click', function () {
			openModal( fwppPlanner.i18n.newProject,
				projectForm( null ),
				function ( f ) {
					api( 'projects', { method: 'POST', body: { title: f.title.value, notes: f.notes.value, project_type: f.project_type.value, entity_source: getSources( f ) } } ).then( refresh ).then( closeModal );
				}
			);
		} );

		el.querySelectorAll( '.fwpp-edit-project' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var p = state.projects.find( function ( x ) { return String( x.id ) === btn.getAttribute( 'data-id' ); } );
				openModal( p.title,
					projectForm( p ),
					function ( f ) {
						api( 'projects/' + p.id, { method: 'PUT', body: { title: f.title.value, notes: f.notes.value, project_type: f.project_type.value, entity_source: getSources( f ) } } ).then( refresh ).then( closeModal );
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
				'</select>' +
				'<select id="fwpp-product-filter"><option value="0">All products</option>' +
				state.products.map( function ( pr ) {
					return '<option value="' + pr.id + '"' + ( state.selectedProductId === pr.id ? ' selected' : '' ) + '>' + esc( pr.name ) + '</option>';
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
			document.getElementById( 'fwpp-product-filter' ).addEventListener( 'change', function ( e ) {
				state.selectedProductId = parseInt( e.target.value, 10 ) || 0;
				if ( state.selectedProductId && state.planView === 'list' ) {
					state.planView = 'month';
				}
				renderPlans();
			} );
		}

		if ( state.planView === 'list' ) {
			content.innerHTML =
				'<table class="wp-list-table widefat fixed striped fwpp-sortable"><thead><tr><th class="fwpp-sort"><span class="screen-reader-text">Order</span></th><th class="column-primary">Plan</th><th>Period</th><th>Dates</th><th>Status</th><th>Metric</th><th>T1</th><th>F1</th><th>F2</th><th>T2</th><th>Items</th></tr></thead>' +
				state.plans.map( function ( p ) {
					var r = p.report || {};
					return '<tbody data-id="' + p.id + '"><tr>' + sortCell( p.title ) + '<td class="column-primary"><strong><button type="button" class="button-link row-title fwpp-edit-plan" data-id="' + p.id + '">' + esc( p.title ) + '</button></strong><br><small>' + esc( p.project ) + '</small>' +
						rowActions( 'fwpp-edit-plan', p.id ) + '</td>' +
						'<td>' + esc( p.period_label ) + '</td>' +
						'<td>' + esc( p.start_date ) + ' → ' + esc( p.end_date ) + '</td><td><span class="fwpp-badge">' + esc( p.status_label ) + '</span></td>' +
						'<td>' + esc( r.metric_label || '—' ) + '</td>' +
						'<td>' + num( r.t1_target ) + '</td><td>' + num( r.f1_fact ) + '</td><td>' + pct( r.f2_fact_qa ) + '</td><td>' + num( r.t2_record ) + '</td>' +
						'<td>' + p.item_count + '</td></tr>' +
						( function () {
							var block = seriesBlock( p );
							return block ? '<tr class="fwpp-plan-series"><td colspan="11">' + block + '</td></tr>' : '';
						}() ) + '</tbody>';
				} ).join( '' ) +
				'</table>';
			makeSortable( content.querySelector( 'table' ), 'plan', state.plans );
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
			if ( state.selectedProductId && i.product_id !== state.selectedProductId ) {
				return false;
			}
			return true;
		} );

		if ( state.selectedProductId && ! state.productEvents[ state.selectedProductId ] ) {
			content.innerHTML = '<p>Loading product events…</p>';
			var from = new Date( Date.now() - 90 * 864e5 ).toISOString().slice( 0, 10 );
			var to = new Date( Date.now() + 90 * 864e5 ).toISOString().slice( 0, 10 );
			api( 'products/' + state.selectedProductId + '/report?start=' + from + '&end=' + to ).then( function ( r ) {
				state.productEvents[ state.selectedProductId ] = ( r.materials || [] ).map( function ( m ) {
					var failed = ( m.social || [] ).some( function ( e ) { return e.status === 'failed'; } );
					return {
						id: 'prod-' + m.id,
						title: r.product.name + ' · ' + m.title,
						start: m.date,
						allDay: true,
						order: 2,
						url: m.edit_url,
						classNames: [ 'fwpp-mat-event', 'fwpp-mat-event--' + ( failed ? 'failed' : ( m.action || 'social' ) ) ],
					};
				} );
				renderPlans();
			} );
			return;
		}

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
			initialView: state.planView === 'week' ? 'dayGridWeek' : 'dayGridMonth',
			firstDay: 1,
			headerToolbar: { left: 'prev,next today', center: 'title', right: '' },
			height: 'auto',
			eventOrder: 'order,start,title',
			events: ( state.selectedProductId ? state.productEvents[ state.selectedProductId ] || [] : planEvents().concat( materialEvents() ) ).concat( filteredItems.map( function ( i ) {
				return {
					id: String( i.id ),
					title: ( i.type_label ? '[' + i.type_label + '] ' : '' ) + itemLabel( i ),
					start: i.due_date,
					allDay: true,
					extendedProps: i,
					order: 1,
					backgroundColor: i.status === 'done' || i.status === 'published' ? '#646970' : '#2271b1',
				};
			} ) ),
			eventClick: function ( info ) {
				if ( info.event.url ) {
					info.jsEvent.preventDefault();
					window.open( info.event.url, '_blank' );
					return;
				}
				if ( info.event.extendedProps.fwppPlan ) {
					openPlanModal( info.event.extendedProps.fwppPlan );
					return;
				}
				openItemModal( info.event.extendedProps );
			},
			dateClick: function ( info ) {
				openItemModal( { due_date: info.dateStr, status: 'planned', plan_id: state.selectedPlanId || ( state.plans[ 0 ] ? state.plans[ 0 ].id : 0 ), project_id: state.projects[ 0 ] ? state.projects[ 0 ].id : 0 } );
			},
		} );
		state.calendarInstance.render();
	}

	function addDay( ymd ) {
		var d = new Date( ymd + 'T00:00:00Z' );
		d.setUTCDate( d.getUTCDate() + 1 );
		return d.toISOString().slice( 0, 10 );
	}

	function planEvents() {
		return state.plans.filter( function ( p ) {
			if ( ! p.start_date || ! p.end_date ) {
				return false;
			}
			return ! state.selectedPlanId || p.id === state.selectedPlanId;
		} ).map( function ( p ) {
			var r = p.report || {};
			var label = p.title;
			if ( r.metric_label ) {
				label += ' · T1 ' + num( r.t1_target ) + ' · F1 ' + num( r.f1_fact ) + ( r.f2_fact_qa !== null && r.f2_fact_qa !== undefined ? ' (' + r.f2_fact_qa + '%)' : '' ) + ' · T2 ' + num( r.t2_record );
			}
			return {
				id: 'plan-' + p.id,
				title: label,
				start: p.start_date,
				end: addDay( p.end_date ),
				allDay: true,
				order: 0,
				classNames: [ 'fwpp-plan-event', 'fwpp-plan-event--' + p.status ],
				extendedProps: { fwppPlan: p },
			};
		} );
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
				'<select id="fwpp-new-series"><option value="">+ Item from series…</option>' + state.sources.taxonomies.map( function ( t ) {
					return '<optgroup label="' + esc( t.label ) + '">' + t.terms.map( function ( term ) {
						var used = state.items.some( function ( i ) {
							return i.source_type === 'taxonomy' && i.source_taxonomy === t.name && String( i.source_term ) === String( term.id );
						} );
						return '<option value="' + esc( t.name ) + ':' + term.id + '">' + esc( term.name ) + ' (' + term.count + ')' + ( used ? ' ✓' : '' ) + '</option>';
					} ).join( '' ) + '</optgroup>';
				} ).join( '' ) + '</select>' +
				'<select id="fwpp-filter-project"><option value="0">All projects</option>' + state.projects.map( function ( p ) {
					return '<option value="' + p.id + '">' + esc( p.title ) + '</option>';
				} ).join( '' ) + '</select>' +
				'<select id="fwpp-filter-plan"><option value="0">All plans</option>' + state.plans.map( function ( p ) {
					return '<option value="' + p.id + '">' + esc( p.title ) + '</option>';
				} ).join( '' ) + '</select>';
			document.getElementById( 'fwpp-new-item' ).addEventListener( 'click', function () { openItemModal( null ); } );
			document.getElementById( 'fwpp-new-series' ).addEventListener( 'change', function ( e ) {
				var parts = e.target.value.split( ':' );
				e.target.value = '';
				if ( parts.length !== 2 ) {
					return;
				}
				var tax = state.sources.taxonomies.find( function ( t ) { return t.name === parts[ 0 ]; } );
				var term = tax && tax.terms.find( function ( x ) { return String( x.id ) === parts[ 1 ]; } );
				var projectSel = document.getElementById( 'fwpp-filter-project' );
				var planSel = document.getElementById( 'fwpp-filter-plan' );
				openItemModal( {
					title: 'Series: ' + ( term ? term.name : '' ),
					type: 'series',
					status: 'planned',
					project_id: projectSel && projectSel.value !== '0' ? parseInt( projectSel.value, 10 ) : ( state.projects[ 0 ] ? state.projects[ 0 ].id : 0 ),
					plan_id: planSel && planSel.value !== '0' ? parseInt( planSel.value, 10 ) : 0,
					source_type: 'taxonomy',
					source_taxonomy: parts[ 0 ],
					source_term: parseInt( parts[ 1 ], 10 ),
				} );
			} );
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
					return '<div class="fwpp-card" data-id="' + item.id + '"><strong>' + esc( itemLabel( item ) ) + '</strong><small class="fwpp-type">' + esc( item.type_label || '' ) + '</small><br><small>' + esc( item.project ) + ( item.plan ? ' · ' + esc( item.plan ) : '' ) + '</small>' +
						( item.due_date ? '<small><br>' + esc( item.due_date ) + '</small>' : '' ) + seriesLine( item.series ) + '</div>';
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
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		loadAll()
			.then( renderPage )
			.catch( function () {
				// Replace the loading placeholders so the page does not look stuck.
				document.querySelectorAll( '.fwpp-skeleton' ).forEach( function ( el ) {
					el.outerHTML = '<p class="fwpp-load-error">' + esc( fwppPlanner.i18n.error ) + '</p>';
				} );
			} );
	} );
} )();
