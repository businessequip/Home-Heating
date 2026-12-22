/**
 * Hot water cylinder — colours the cylinder from three temperatures and
 * draws their history. Click/drag on the graph to see the cylinder as it was.
 *
 * Colour scale: MIN_TEMP is blue, MAX_TEMP is red, shaded in between.
 * Keep in step with hc_cylinder_colour() and hc_cylinder_sensor_y() in includes/cylinder.php.
 */

/* global hcCylinder, Chart */
( function () {
	'use strict';

	const root = document.getElementById( 'hc-cylinder' );
	if ( ! root ) return;

	const MIN_TEMP = 10;
	const MAX_TEMP = 60;
	const POINTS   = { top: 130, middle: 230, bottom: 330 };   // sensor heights in the SVG
	const KEYS     = [ 'top', 'middle', 'bottom' ];
	const LINE_COLOURS = { top: '#dc2626', middle: '#f59e0b', bottom: '#2563eb' };
	const FILL_TOP = 40;
	const FILL_BOT = 420;
	const NO_DATA  = '#d1d5db';
	const NS       = 'http://www.w3.org/2000/svg';

	const gradient   = document.getElementById( 'hc-cyl-fill' );
	const cap        = document.getElementById( 'hc-cyl-cap' );
	const updated    = document.getElementById( 'hc-cyl-updated' );
	const banner     = document.getElementById( 'hc-cyl-historic' );
	const bannerTime = document.getElementById( 'hc-cyl-historic-time' );
	const canvas     = document.getElementById( 'hc-cyl-chart' );

	const dark = !! ( window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches );

	// ── State ────────────────────────────────────────────────────────────────

	let live          = { labels: {}, temps: {}, recorded_at: null };   // newest saved reading
	let rows          = [];                                              // graph data for the chosen range
	let timeframe     = '24h';
	let selectedIndex = null;                                            // null = showing live
	let chart         = null;

	// ── Colours ──────────────────────────────────────────────────────────────

	function colourFor( temp ) {
		const t   = Math.max( 0, Math.min( 1, ( temp - MIN_TEMP ) / ( MAX_TEMP - MIN_TEMP ) ) );
		const hue = Math.round( 220 * ( 1 - t ) );
		return 'hsl(' + hue + ', 85%, 50%)';
	}

	/** Temperature at height y, blended between the sensors above and below. */
	function tempAt( y, pts ) {
		if ( y <= pts[0].y ) return pts[0].t;
		const last = pts[ pts.length - 1 ];
		if ( y >= last.y ) return last.t;

		for ( let i = 0; i < pts.length - 1; i++ ) {
			const a = pts[ i ], b = pts[ i + 1 ];
			if ( y >= a.y && y <= b.y ) {
				return a.t + ( b.t - a.t ) * ( ( y - a.y ) / ( b.y - a.y ) );
			}
		}
		return last.t;
	}

	function isNum( v ) {
		return v !== null && v !== undefined && ! isNaN( v );
	}

	// ── Cylinder drawing ─────────────────────────────────────────────────────

	function render( data, historic ) {
		const temps  = data.temps  || {};
		const labels = data.labels || {};

		KEYS.forEach( function ( key ) {
			const g = root.querySelector( '.hc-cyl-sensor[data-key="' + key + '"]' );
			if ( ! g ) return;

			const t   = temps[ key ];
			const has = isNum( t );

			if ( labels[ key ] ) g.querySelector( '.hc-cyl-name' ).textContent = labels[ key ];
			g.querySelector( '.hc-cyl-temp' ).textContent = has ? Number( t ).toFixed( 1 ) + '°C' : '—';
			g.querySelector( '.hc-cyl-dot' ).style.fill   = has ? colourFor( t ) : NO_DATA;
		} );

		// Fill: sample the blended temperature every few pixels so the shading
		// follows the blue → red scale rather than a straight RGB blend.
		const pts = KEYS
			.filter( function ( k ) { return isNum( temps[ k ] ); } )
			.map( function ( k ) { return { y: POINTS[ k ], t: Number( temps[ k ] ) }; } )
			.sort( function ( a, b ) { return a.y - b.y; } );

		while ( gradient.firstChild ) gradient.removeChild( gradient.firstChild );

		if ( pts.length === 0 ) {
			addStop( 0, NO_DATA );
			addStop( 1, NO_DATA );
			cap.setAttribute( 'fill', NO_DATA );
		} else {
			const steps = 24;
			for ( let i = 0; i <= steps; i++ ) {
				const y = FILL_TOP + ( FILL_BOT - FILL_TOP ) * i / steps;
				addStop( i / steps, colourFor( tempAt( y, pts ) ) );
			}
			cap.setAttribute( 'fill', colourFor( tempAt( 60, pts ) ) );
		}

		if ( updated && ! historic ) {
			updated.textContent = data.recorded_at ? 'Updated ' + timeOnly( data.recorded_at ) : 'No readings yet';
		}
	}

	function addStop( offset, colour ) {
		const stop = document.createElementNS( NS, 'stop' );
		stop.setAttribute( 'offset', offset );
		stop.setAttribute( 'stop-color', colour );
		gradient.appendChild( stop );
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
		const body = new URLSearchParams( Object.assign( { action: action, nonce: hcCylinder.nonce }, extra || {} ) );
		return fetch( hcCylinder.ajaxUrl, {
			method:  'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:    body.toString(),
		} ).then( function ( r ) { return r.json(); } );
	}

	function refresh() {
		return post( 'hc_get_cylinder' ).then( function ( res ) {
			if ( ! res.success ) return;
			live = res.data;
			if ( selectedIndex === null ) {
				render( live, false );
				return loadHistory();      // keep the graph current while watching live
			}
		} );
	}

	function loadHistory() {
		return post( 'hc_get_cylinder_history', { timeframe: timeframe } ).then( function ( res ) {
			if ( ! res.success ) return;
			rows = res.data;
			drawChart();
		} );
	}

	// ── Graph ────────────────────────────────────────────────────────────────

	/** Vertical marker showing which moment the cylinder is displaying. */
	const markerPlugin = {
		id: 'hcCylMarker',
		afterDatasetsDraw: function ( c ) {
			if ( selectedIndex === null || selectedIndex >= rows.length ) return;
			const x = c.scales.x.getPixelForValue( selectedIndex );
			const a = c.chartArea;
			const ctx = c.ctx;
			ctx.save();
			ctx.beginPath();
			ctx.moveTo( x, a.top );
			ctx.lineTo( x, a.bottom );
			ctx.lineWidth   = 2;
			ctx.strokeStyle = dark ? '#e5e7eb' : '#374151';
			ctx.setLineDash( [ 4, 3 ] );
			ctx.stroke();
			ctx.restore();
		},
	};

	function datasets() {
		const labels = live.labels || {};
		return KEYS.map( function ( key ) {
			return {
				label:       labels[ key ] || key,
				data:        rows.map( function ( r ) { return isNum( r[ 'temp_' + key ] ) ? parseFloat( r[ 'temp_' + key ] ) : null; } ),
				borderColor: LINE_COLOURS[ key ],
				backgroundColor: LINE_COLOURS[ key ],
				borderWidth: 2,
				pointRadius: rows.length > 150 ? 0 : 2,
				pointHoverRadius: 4,
				tension:     0.25,
				spanGaps:    true,
			};
		} );
	}

	function drawChart() {
		if ( ! canvas || typeof Chart === 'undefined' ) return;

		const labels = rows.map( function ( r ) { return r.recorded_at; } );

		if ( chart ) {
			chart.data.labels   = labels;
			chart.data.datasets = datasets();
			chart.update( 'none' );
			return;
		}

		const grid = dark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
		Chart.defaults.color = dark ? '#9ca3af' : '#6b7280';

		chart = new Chart( canvas, {
			type: 'line',
			data: { labels: labels, datasets: datasets() },
			plugins: [ markerPlugin ],
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					legend: { position: 'top', labels: { boxWidth: 12, padding: 16 } },
					tooltip: {
						callbacks: {
							title: function ( items ) { return dateTime( items[0].label ); },
							label: function ( item ) {
								return ' ' + item.dataset.label + ': ' + ( item.parsed.y !== null ? item.parsed.y.toFixed( 1 ) + ' °C' : '—' );
							},
						},
					},
				},
				scales: {
					x: {
						ticks: {
							maxTicksLimit: 8,
							maxRotation:   0,
							callback: function ( val ) { return tickLabel( this.getLabelForValue( val ) ); },
						},
						grid: { color: grid },
					},
					y: {
						title: { display: true, text: '°C' },
						grid:  { color: grid },
					},
				},
			},
		} );

		// Click or drag to choose a moment
		let dragging = false;

		function pick( e ) {
			const hit = chart.getElementsAtEventForMode( e, 'index', { intersect: false }, true );
			if ( hit.length ) selectIndex( hit[0].index );
		}

		canvas.style.touchAction = 'pan-y';   // horizontal drag scrubs; vertical swipe still scrolls
		canvas.addEventListener( 'pointerdown', function ( e ) {
			dragging = true;
			canvas.setPointerCapture( e.pointerId );
			pick( e );
		} );
		canvas.addEventListener( 'pointermove', function ( e ) { if ( dragging ) pick( e ); } );
		[ 'pointerup', 'pointercancel' ].forEach( function ( ev ) {
			canvas.addEventListener( ev, function () { dragging = false; } );
		} );
	}

	// ── Looking back in time ─────────────────────────────────────────────────

	function selectIndex( i ) {
		const row = rows[ i ];
		if ( ! row ) return;

		selectedIndex = i;

		render( {
			labels: live.labels,
			temps: {
				top:    isNum( row.temp_top )    ? parseFloat( row.temp_top )    : null,
				middle: isNum( row.temp_middle ) ? parseFloat( row.temp_middle ) : null,
				bottom: isNum( row.temp_bottom ) ? parseFloat( row.temp_bottom ) : null,
			},
		}, true );

		if ( banner ) {
			bannerTime.textContent = dateTime( row.recorded_at );
			banner.hidden = false;
		}
		if ( updated ) updated.textContent = '';
		if ( chart ) chart.update( 'none' );
	}

	function backToLive() {
		selectedIndex = null;
		if ( banner ) banner.hidden = true;
		render( live, false );
		if ( chart ) chart.update( 'none' );
	}

	// ── Controls ─────────────────────────────────────────────────────────────

	const liveBtn = document.getElementById( 'hc-cyl-live' );
	if ( liveBtn ) liveBtn.addEventListener( 'click', backToLive );

	root.querySelectorAll( '.hc-cyl-tf' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			timeframe = btn.getAttribute( 'data-tf' );
			root.querySelectorAll( '.hc-cyl-tf' ).forEach( function ( b ) {
				b.classList.toggle( 'hc-cyl-tf-active', b === btn );
			} );
			backToLive();        // the old marker would point at the wrong moment
			loadHistory();
		} );
	} );

	const refreshBtn = document.getElementById( 'hc-cyl-refresh' );
	if ( refreshBtn ) {
		refreshBtn.addEventListener( 'click', function () {
			refreshBtn.disabled = true;
			backToLive();
			post( 'hc_refresh_now' ).then( refresh ).finally( function () { refreshBtn.disabled = false; } );
		} );
	}

	// ── Start ────────────────────────────────────────────────────────────────

	try {
		live = JSON.parse( root.getAttribute( 'data-reading' ) );
	} catch ( e ) {
		live = { labels: {}, temps: {}, recorded_at: null };
	}
	render( live, false );
	loadHistory();

	// Redraw from the database every minute
	setInterval( refresh, 60000 );
} )();
