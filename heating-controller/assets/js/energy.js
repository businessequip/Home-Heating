/**
 * Electricity usage graph — kWh bars from Bright, with the same history buttons as the other graphs.
 */

/* global hcEnergy, Chart */
( function () {
	'use strict';

	const root = document.getElementById( 'hc-energy' );
	if ( ! root ) return;

	const canvas  = document.getElementById( 'hc-en-chart' );
	const updated = document.getElementById( 'hc-en-updated' );
	const summary = document.getElementById( 'hc-en-summary' );
	const emptyEl = document.getElementById( 'hc-en-empty' );
	const dark    = !! ( window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches );

	let timeframe = '7d';
	let data      = { times: [], kwh: [], bucket: 'hour', total: 0, peak: 0 };
	let chart     = null;

	function toDate( str ) {
		return new Date( String( str ).replace( ' ', 'T' ) );
	}

	function timeOnly( str ) {
		const d = toDate( str );
		return isNaN( d ) ? '' : d.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } );
	}

	function dayOnly( str ) {
		const d = toDate( str );
		return isNaN( d ) ? '' : d.toLocaleDateString( [], { weekday: 'short', day: 'numeric', month: 'short' } );
	}

	function tickLabel( str ) {
		if ( data.bucket === 'day' ) return dayOnly( str );
		if ( timeframe === '6h' || timeframe === '24h' ) return timeOnly( str );
		return dayOnly( str ).replace( /^\w+ /, '' ) + ' ' + timeOnly( str );
	}

	function tooltipTitle( str ) {
		if ( data.bucket === 'day' ) return dayOnly( str );
		return dayOnly( str ) + ', ' + timeOnly( str );
	}

	function post( action, extra ) {
		const body = new URLSearchParams( Object.assign( { action: action, nonce: hcEnergy.nonce }, extra || {} ) );
		return fetch( hcEnergy.ajaxUrl, {
			method:  'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:    body.toString(),
		} ).then( function ( r ) { return r.json(); } );
	}

	function load() {
		return post( 'hc_get_energy_graph', { timeframe: timeframe } ).then( function ( res ) {
			if ( ! res.success ) return;
			data = res.data;
			draw();

			const has = data.times.length > 0;
			const hp  = ( data.heatPump || [] ).filter( function ( v ) { return v !== null; } );
			const hpText = hp.length ? ' · heat pump ' + hp.reduce( function ( a, b ) { return a + b; }, 0 ).toFixed( 1 ) + ' kWh' : '';
			if ( emptyEl ) emptyEl.hidden = has;
			summary.textContent = has
				? 'Total ' + Number( data.total ).toFixed( 1 ) + ' kWh · biggest ' + data.bucket + ' ' + Number( data.peak ).toFixed( 2 ) + ' kWh' + hpText
				: '';
			updated.textContent = has ? 'Latest ' + tooltipTitle( data.times[ data.times.length - 1 ] ) : '';
		} );
	}

	function draw() {
		if ( ! canvas || typeof Chart === 'undefined' ) return;

		// The heat pump bar is drawn over the whole-house bar, as a part of it.
		const sets = [ { label: 'Electricity', data: data.kwh, backgroundColor: '#a855f7', borderRadius: 2, grouped: false, order: 2 } ];
		if ( data.heatPump && data.heatPump.some( function ( v ) { return v !== null; } ) ) {
			sets.push( { label: 'of which heat pump', data: data.heatPump, backgroundColor: '#f59e0b', borderRadius: 2, grouped: false, order: 1, barPercentage: 0.5 } );
		}

		if ( chart ) {
			chart.data.labels   = data.times;
			chart.data.datasets = sets;
			chart.options.plugins.legend.display = sets.length > 1;
			chart.update( 'none' );
			return;
		}

		const grid = dark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
		Chart.defaults.color = dark ? '#9ca3af' : '#6b7280';

		chart = new Chart( canvas, {
			type: 'bar',
			data: {
				labels: data.times,
				datasets: sets,
			},
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				plugins: {
					legend: { display: sets.length > 1 },
					tooltip: {
						callbacks: {
							title: function ( items ) { return tooltipTitle( items[0].label ); },
							label: function ( item ) { return item.parsed.y === null ? '' : ' ' + item.dataset.label + ': ' + item.parsed.y.toFixed( 2 ) + ' kWh'; },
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
						grid: { display: false },
					},
					y: {
						beginAtZero: true,
						title: { display: true, text: 'kWh' },
						grid:  { color: grid },
					},
				},
			},
		} );
	}

	root.querySelectorAll( '.hc-gr-tf' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			timeframe = btn.getAttribute( 'data-tf' );
			root.querySelectorAll( '.hc-gr-tf' ).forEach( function ( b ) {
				b.classList.toggle( 'hc-gr-tf-active', b === btn );
			} );
			load();
		} );
	} );

	const refreshBtn = document.getElementById( 'hc-en-refresh' );
	if ( refreshBtn ) {
		refreshBtn.addEventListener( 'click', function () {
			refreshBtn.disabled = true;
			post( 'hc_energy_sync_now' ).then( load ).finally( function () { refreshBtn.disabled = false; } );
		} );
	}

	load();
	setInterval( load, 300000 );
} )();
