/**
 * Room temperatures graph — one line per room, each switchable on/off.
 */

/* global hcGraph, Chart */
( function () {
	'use strict';

	const root = document.getElementById( 'hc-graph' );
	if ( ! root ) return;

	const canvas   = document.getElementById( 'hc-gr-chart' );
	const chipsEl  = document.getElementById( 'hc-gr-rooms' );
	const updated  = document.getElementById( 'hc-gr-updated' );
	const emptyEl  = document.getElementById( 'hc-gr-empty' );
	const STORE    = 'hcGraphHidden';
	const dark     = !! ( window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches );

	let timeframe = '24h';
	let data      = { rooms: [], times: [] };
	let hidden    = loadHidden();     // room ids switched off
	let chart     = null;

	// ── Remember which rooms are switched off (per browser) ──────────────────

	function loadHidden() {
		try {
			const v = JSON.parse( window.localStorage.getItem( STORE ) || '[]' );
			return Array.isArray( v ) ? v.map( Number ) : [];
		} catch ( e ) {
			return [];
		}
	}

	function saveHidden() {
		try { window.localStorage.setItem( STORE, JSON.stringify( hidden ) ); } catch ( e ) { /* ignore */ }
	}

	// ── Dates ────────────────────────────────────────────────────────────────

	function toDate( str ) {
		return new Date( String( str ).replace( ' ', 'T' ) );
	}

	function timeOnly( str ) {
		const d = toDate( str );
		return isNaN( d ) ? '' : d.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } );
	}

	function dateTime( str ) {
		const d = toDate( str );
		return isNaN( d ) ? '' : d.toLocaleDateString( [], { weekday: 'short', day: 'numeric', month: 'short' } ) + ', ' + timeOnly( str );
	}

	function tickLabel( str ) {
		if ( timeframe === '6h' || timeframe === '24h' ) return timeOnly( str );
		const d = toDate( str );
		return isNaN( d ) ? '' : d.toLocaleDateString( [], { day: 'numeric', month: 'short' } );
	}

	// ── Ajax ─────────────────────────────────────────────────────────────────

	function post( action, extra ) {
		const body = new URLSearchParams( Object.assign( { action: action, nonce: hcGraph.nonce }, extra || {} ) );
		return fetch( hcGraph.ajaxUrl, {
			method:  'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:    body.toString(),
		} ).then( function ( r ) { return r.json(); } );
	}

	function load() {
		return post( 'hc_get_rooms_graph', { timeframe: timeframe } ).then( function ( res ) {
			if ( ! res.success ) return;
			data = res.data;
			buildChips();
			draw();
			if ( emptyEl ) emptyEl.hidden = data.rooms.length > 0 && data.times.length > 0;
			if ( updated ) {
				updated.textContent = data.times.length ? 'Latest ' + timeOnly( data.times[ data.times.length - 1 ] ) : '';
			}
		} );
	}

	// ── Room switches ────────────────────────────────────────────────────────

	function latest( temps ) {
		for ( let i = temps.length - 1; i >= 0; i-- ) {
			if ( temps[ i ] !== null && temps[ i ] !== undefined ) return Number( temps[ i ] );
		}
		return null;
	}

	function buildChips() {
		while ( chipsEl.firstChild ) chipsEl.removeChild( chipsEl.firstChild );

		data.rooms.forEach( function ( room ) {
			const chip = document.createElement( 'button' );
			chip.type = 'button';
			chip.className = 'hc-gr-chip';
			chip.style.setProperty( '--c', room.colour );
			chip.setAttribute( 'data-room', room.id );

			const name = document.createElement( 'span' );
			name.textContent = room.name;
			chip.appendChild( name );

			const now = latest( room.temps );
			if ( now !== null ) {
				const val = document.createElement( 'span' );
				val.className = 'hc-gr-chip-temp';
				val.textContent = now.toFixed( 1 ) + ( room.unit ? ' ' + room.unit : '°' );
				chip.appendChild( val );
			}

			chip.addEventListener( 'click', function () { toggle( room.id ); } );
			chipsEl.appendChild( chip );
		} );

		syncChips();
	}

	function syncChips() {
		chipsEl.querySelectorAll( '.hc-gr-chip' ).forEach( function ( chip ) {
			const off = hidden.indexOf( Number( chip.getAttribute( 'data-room' ) ) ) !== -1;
			chip.classList.toggle( 'hc-gr-chip-off', off );
			chip.setAttribute( 'aria-pressed', off ? 'false' : 'true' );
		} );
	}

	function applyVisibility() {
		if ( ! chart ) return;
		chart.data.datasets.forEach( function ( ds ) {
			ds.hidden = hidden.indexOf( ds.roomId ) !== -1;
		} );
		chart.update( 'none' );
		syncChips();
	}

	function toggle( id ) {
		const i = hidden.indexOf( id );
		if ( i === -1 ) hidden.push( id ); else hidden.splice( i, 1 );
		saveHidden();
		applyVisibility();
	}

	document.getElementById( 'hc-gr-all' ).addEventListener( 'click', function () {
		hidden = [];
		saveHidden();
		applyVisibility();
	} );

	document.getElementById( 'hc-gr-none' ).addEventListener( 'click', function () {
		hidden = data.rooms.map( function ( r ) { return r.id; } );
		saveHidden();
		applyVisibility();
	} );

	// ── Graph ────────────────────────────────────────────────────────────────

	function datasets() {
		return data.rooms.map( function ( room ) {
			return {
				label:       room.name,
				roomId:      room.id,
				data:        room.temps.map( function ( t ) { return t === null ? null : Number( t ); } ),
				borderColor: room.colour,
				backgroundColor: room.colour,
				borderWidth: 2,
				borderDash:  room.dashed ? [ 6, 4 ] : [],
				pointRadius: data.times.length > 150 ? 0 : 2,
				pointHoverRadius: 4,
				tension:     room.stepped ? 0 : 0.25,
				stepped:     room.stepped ? 'before' : false,
				yAxisID:     room.axis || 'y',
				unit:        room.unit || '°C',
				spanGaps:    true,
				hidden:      hidden.indexOf( room.id ) !== -1,
			};
		} );
	}

	function draw() {
		if ( ! canvas || typeof Chart === 'undefined' ) return;

		if ( chart ) {
			chart.data.labels   = data.times;
			chart.data.datasets = datasets();
			chart.update( 'none' );
			return;
		}

		const grid = dark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
		Chart.defaults.color = dark ? '#9ca3af' : '#6b7280';

		chart = new Chart( canvas, {
			type: 'line',
			data: { labels: data.times, datasets: datasets() },
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					legend: { display: false },      // the room switches above are the legend
					tooltip: {
						itemSort: function ( a, b ) { return ( b.parsed.y || 0 ) - ( a.parsed.y || 0 ); },
						callbacks: {
							title: function ( items ) { return dateTime( items[0].label ); },
							label: function ( item ) {
								const dp = item.dataset.unit === 'kW' ? 2 : 1;
								return ' ' + item.dataset.label + ': ' + ( item.parsed.y !== null ? item.parsed.y.toFixed( dp ) + ' ' + item.dataset.unit : '—' );
							},
						},
					},
				},
				scales: {
					x: {
						ticks: {
							maxTicksLimit: 12,
							maxRotation:   0,
							callback: function ( val ) { return tickLabel( this.getLabelForValue( val ) ); },
						},
						grid: { color: grid },
					},
					y: {
						grace: '5%',
						title: { display: true, text: '°C' },
						grid:  { color: grid },
					},
					// Electricity (kW) on the right; hidden automatically when no visible line uses it.
					y2: {
						display:     'auto',
						position:    'right',
						beginAtZero: true,
						title: { display: true, text: 'kW' },
						grid:  { drawOnChartArea: false },
					},
				},
			},
		} );
	}

	// ── Controls ─────────────────────────────────────────────────────────────

	root.querySelectorAll( '.hc-gr-tf' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			timeframe = btn.getAttribute( 'data-tf' );
			root.querySelectorAll( '.hc-gr-tf' ).forEach( function ( b ) {
				b.classList.toggle( 'hc-gr-tf-active', b === btn );
			} );
			load();
		} );
	} );

	const refreshBtn = document.getElementById( 'hc-gr-refresh' );
	if ( refreshBtn ) {
		refreshBtn.addEventListener( 'click', function () {
			refreshBtn.disabled = true;
			post( 'hc_refresh_now' ).then( load ).finally( function () { refreshBtn.disabled = false; } );
		} );
	}

	load();
	setInterval( load, 60000 );
} )();
