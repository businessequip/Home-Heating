/**
 * Heat pump graph: daily electricity used (heating + hot water) beside heat produced.
 */

/* global hcHeatPump, Chart */
( function () {
	'use strict';

	const root = document.getElementById( 'hc-heatpump' );
	if ( ! root ) return;

	const canvas  = document.getElementById( 'hc-hp-chart' );
	const summary = document.getElementById( 'hc-hp-summary' );
	const emptyEl = document.getElementById( 'hc-hp-empty' );

	let timeframe = '30d';
	let chart     = null;

	function dayLabel( str ) {
		const d = new Date( str + 'T00:00:00' );
		return isNaN( d ) ? '' : d.toLocaleDateString( [], { day: 'numeric', month: 'short' } );
	}

	function draw( data ) {
		if ( ! canvas || typeof Chart === 'undefined' ) return;

		const sets = [
			{ label: 'Electricity: heating', data: data.heating, backgroundColor: '#a855f7', stack: 'used' },
			{ label: 'Electricity: hot water', data: data.hotwater, backgroundColor: '#2563eb', stack: 'used' },
			{ label: 'Heat produced', data: data.heat, backgroundColor: '#f59e0b', stack: 'heat' },
		];

		if ( chart ) {
			chart.data.labels   = data.days;
			chart.data.datasets = sets;
			chart.update( 'none' );
			return;
		}

		chart = new Chart( canvas, {
			type: 'bar',
			data: { labels: data.days, datasets: sets },
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					tooltip: {
						callbacks: {
							title: function ( items ) { return dayLabel( items[0].label ); },
							label: function ( item ) { return ' ' + item.dataset.label + ': ' + item.parsed.y.toFixed( 2 ) + ' kWh'; },
						},
					},
				},
				scales: {
					x: { stacked: true, ticks: { callback: function ( v ) { return dayLabel( this.getLabelForValue( v ) ); } } },
					y: { stacked: true, beginAtZero: true, title: { display: true, text: 'kWh' } },
				},
			},
		} );
	}

	function load() {
		const body = new URLSearchParams( { action: 'hc_get_heat_pump', nonce: hcHeatPump.nonce, timeframe: timeframe } );
		return fetch( hcHeatPump.ajaxUrl, { method: 'POST', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( ! res.success ) return;
				const data = res.data;
				draw( data );
				emptyEl.hidden = data.days.length > 0;
				summary.textContent = data.days.length
					? 'Used ' + data.used.toFixed( 2 ) + ' kWh · produced ' + data.produced.toFixed( 2 ) + ' kWh · COP ' + ( data.cop === null ? 'needs more data' : data.cop.toFixed( 2 ) )
					: '';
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

	load();
} )();
