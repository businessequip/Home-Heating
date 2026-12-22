/**
 * Heating Controller — Dashboard JS
 *
 * Handles:
 *   - Initial chart load per room (24h default)
 *   - Timeframe switching (6h / 24h / 7d / 30d / all)
 *   - Live card data refresh via AJAX
 *   - Heating on/off overlay bands on charts
 */

/* global hcData, Chart */
( function () {
	'use strict';

	// ── State ────────────────────────────────────────────────────────────────

	const charts    = {};   // room_id → Chart instance
	const timeframes = {};  // room_id → active timeframe string

	// ── Init ─────────────────────────────────────────────────────────────────

	document.addEventListener( 'DOMContentLoaded', function () {
		initCharts();
		initControls();
		refreshCards();          // live data on load
		setInterval( refreshCards, 60 * 1000 );  // refresh cards every minute
	} );

	// ── Chart initialisation ─────────────────────────────────────────────────

	function initCharts() {
		document.querySelectorAll( 'canvas[data-room]' ).forEach( function ( canvas ) {
			const roomId = canvas.dataset.room;
			timeframes[ roomId ] = '24h';
			loadHistory( roomId, '24h' );
		} );
	}

	// ── Controls ─────────────────────────────────────────────────────────────

	function initControls() {
		// Timeframe buttons
		document.querySelectorAll( '.hc-tf-btn' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				const roomId = this.dataset.room;
				const tf     = this.dataset.tf;

				// Update active class within this room's controls
				const roomCard = this.closest( '.hc-room-card' );
				roomCard.querySelectorAll( '.hc-tf-btn' ).forEach( b => b.classList.remove( 'hc-tf-active' ) );
				this.classList.add( 'hc-tf-active' );

				timeframes[ roomId ] = tf;
				loadHistory( roomId, tf );
			} );
		} );

		// Refresh button
		const refreshBtn = document.getElementById( 'hc-refresh-btn' );
		if ( refreshBtn ) {
			refreshBtn.addEventListener( 'click', function () {
				this.disabled = true;
				this.textContent = '⟳ Refreshing…';

				ajaxPost( 'hc_refresh_now', {} ).then( () => {
					refreshCards();
					reloadAllCharts();
				} ).finally( () => {
					this.disabled = false;
					this.innerHTML = '<span class="hc-icon">↻</span> Refresh';
				} );
			} );
		}
	}

	// ── AJAX helpers ─────────────────────────────────────────────────────────

	function ajaxPost( action, extra ) {
		const body = new URLSearchParams( Object.assign( {
			action: action,
			nonce:  hcData.nonce,
		}, extra ) );

		return fetch( hcData.ajaxUrl, {
			method:  'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:    body.toString(),
		} ).then( r => r.json() );
	}

	// ── Live card refresh ────────────────────────────────────────────────────

	function refreshCards() {
		ajaxPost( 'hc_get_dashboard_data', {} ).then( function ( res ) {
			if ( ! res.success ) return;

			res.data.forEach( function ( room ) {
				updateRoomCard( room );
			} );

			const el = document.getElementById( 'hc-last-updated' );
			if ( el ) {
				el.textContent = 'Updated ' + formatTime( new Date() );
			}
		} );
	}

	function updateRoomCard( room ) {
		const card = document.querySelector( '.hc-room-card[data-room-id="' + room.id + '"]' );
		if ( ! card ) return;

		const latest    = room.latest;
		const valveOpen = latest ? parseInt( latest.valve_open, 10 ) : null;
		const heatingOn = ( valveOpen === 1 );
		const temp      = latest ? parseFloat( latest.temperature ) : null;
		const target    = ( latest && latest.target_temp !== null && latest.target_temp !== undefined ) ? parseFloat( latest.target_temp ) : null;

		// Temperature
		const tempEl = card.querySelector( '.hc-temp-value' );
		if ( tempEl ) {
			if ( temp !== null && ! isNaN( temp ) ) {
				tempEl.textContent = temp.toFixed( 1 );
				tempEl.classList.remove( 'hc-temp-unknown' );
			} else {
				tempEl.textContent = '—';
				tempEl.classList.add( 'hc-temp-unknown' );
			}
		}

		// Target temperature
		const targetEl = card.querySelector( '.hc-target' );
		if ( targetEl ) {
			const hasTarget = target !== null && ! isNaN( target );
			targetEl.hidden = ! hasTarget;
			const valueEl = targetEl.querySelector( '.hc-target-value' );
			if ( valueEl && hasTarget ) {
				valueEl.textContent = target.toFixed( 1 );
			}
		}

		// Heating status label + indicator
		const statusIndicator = card.querySelector( '.hc-status-indicator' );
		const statusLabel     = card.querySelector( '.hc-status-label' );
		if ( statusIndicator ) {
			statusIndicator.className = 'hc-status-indicator ' + ( heatingOn ? 'hc-on' : 'hc-off' );
		}
		if ( statusLabel ) {
			statusLabel.textContent = heatingOn ? 'Heating ON' : 'Heating OFF';
		}

		// Card border/class
		card.classList.toggle( 'hc-heating-on',  heatingOn );
		card.classList.toggle( 'hc-heating-off', ! heatingOn );

		// Device state chips
		updateDeviceChip( card, '🌡️', 'Valve',  valveOpen, [ 'OPEN', 'CLOSED' ] );
	}

	function updateDeviceChip( card, icon, label, state, labels ) {
		const chip = Array.from( card.querySelectorAll( '.hc-device-state' ) )
			.find( el => el.querySelector( '.hc-device-label' )?.textContent === label );
		if ( ! chip ) return;

		chip.querySelector( '.hc-device-value' ).textContent =
			state === 1 ? labels[0] : ( state === 0 ? labels[1] : '?' );

		chip.className = 'hc-device-state ' + (
			state === 1 ? 'hc-active' : state === 0 ? 'hc-inactive' : 'hc-unknown'
		);
	}

	// ── History chart ────────────────────────────────────────────────────────

	function loadHistory( roomId, timeframe ) {
		ajaxPost( 'hc_get_history', { room_id: roomId, timeframe: timeframe } )
			.then( function ( res ) {
				if ( ! res.success ) return;
				renderChart( roomId, res.data );
			} );
	}

	function reloadAllCharts() {
		Object.keys( timeframes ).forEach( function ( roomId ) {
			loadHistory( roomId, timeframes[ roomId ] );
		} );
	}

	function renderChart( roomId, rows ) {
		const canvas = document.getElementById( 'hc-chart-' + roomId );
		if ( ! canvas ) return;

		// Destroy existing chart
		if ( charts[ roomId ] ) {
			charts[ roomId ].destroy();
		}

		if ( ! rows || rows.length === 0 ) {
			// Show empty state
			const ctx = canvas.getContext( '2d' );
			ctx.clearRect( 0, 0, canvas.width, canvas.height );
			return;
		}

		const labels      = rows.map( r => r.recorded_at );
		const temps       = rows.map( r => r.temperature !== null ? parseFloat( r.temperature ) : null );
		const targetData  = rows.map( r => ( r.target_temp !== null && r.target_temp !== undefined ) ? parseFloat( r.target_temp ) : null );
		const valveData   = rows.map( r => r.valve_open !== null ? parseInt( r.valve_open, 10 ) : null );

		// Build heating-on background annotations (vertical bands)
		const heatingBands = buildHeatingBands( rows );

		charts[ roomId ] = new Chart( canvas, {
			type: 'line',
			data: {
				labels: labels,
				datasets: [
					{
						label:           'Temperature (°C)',
						data:            temps,
						borderColor:     '#e85d04',
						backgroundColor: 'rgba(232,93,4,0.08)',
						borderWidth:     2,
						pointRadius:     rows.length > 200 ? 0 : 3,
						pointHoverRadius: 5,
						tension:         0.3,
						fill:            true,
						spanGaps:        true,
						yAxisID:         'yTemp',
					},
					{
						label:       'Target (°C)',
						data:        targetData,
						borderColor: '#16a34a',
						borderWidth: 2,
						borderDash:  [ 6, 4 ],
						pointRadius: 0,
						pointHoverRadius: 4,
						stepped:     true,
						fill:        false,
						spanGaps:    false,
						yAxisID:     'yTemp',
					},
					{
						label:       'Valve',
						data:        valveData,
						borderColor: 'rgba(37,99,235,0.6)',
						borderWidth: 1.5,
						pointRadius: 0,
						stepped:     true,
						fill:        false,
						spanGaps:    true,
						yAxisID:     'yState',
					},
				],
			},
			options: {
				responsive:          true,
				maintainAspectRatio: false,
				interaction: {
					mode:      'index',
					intersect: false,
				},
				plugins: {
					legend: {
						position: 'top',
						labels:   { boxWidth: 12, padding: 16, font: { size: 12 } },
					},
					tooltip: {
						callbacks: {
							title: function ( items ) {
								return formatTime( new Date( items[0].label ) );
							},
							label: function ( item ) {
								if ( item.dataset.yAxisID === 'yTemp' ) {
									const name = item.dataset.label.indexOf( 'Target' ) === 0 ? ' Target: ' : ' Temp: ';
									return name + ( item.parsed.y !== null ? item.parsed.y.toFixed(1) + ' °C' : '—' );
								}
								return ' Valve: ' + ( item.parsed.y === 1 ? 'OPEN' : 'CLOSED' );
							},
						},
					},
				},
				scales: {
					x: {
						type: 'category',
						ticks: {
							maxTicksLimit: 10,
							maxRotation:   0,
							callback: function ( val, index ) {
								return formatTime( new Date( this.getLabelForValue( val ) ) );
							},
						},
						grid: { color: 'rgba(0,0,0,0.05)' },
					},
					yTemp: {
						position: 'left',
						title:    { display: true, text: '°C' },
						grid:     { color: 'rgba(0,0,0,0.06)' },
					},
					yState: {
						position: 'right',
						min:      -0.1,
						max:      1.5,
						ticks: {
							stepSize: 1,
							callback: v => v === 1 ? 'ON' : v === 0 ? 'OFF' : '',
						},
						grid: { drawOnChartArea: false },
					},
				},
			},
			plugins: [ heatingBandsPlugin( heatingBands ) ],
		} );
	}

	/**
	 * Build an array of {start, end} index pairs where heating is on.
	 *
	 * "Heating on" = valve_open === 1.
	 *
	 * @param  {Array} rows
	 * @return {Array} [{startLabel, endLabel}]
	 */
	function buildHeatingBands( rows ) {
		const bands = [];
		let bandStart = null;

		rows.forEach( function ( row, i ) {
			const on = parseInt( row.valve_open, 10 ) === 1;
			if ( on && bandStart === null ) {
				bandStart = row.recorded_at;
			} else if ( ! on && bandStart !== null ) {
				bands.push( { start: bandStart, end: row.recorded_at } );
				bandStart = null;
			}
		} );

		if ( bandStart !== null ) {
			bands.push( { start: bandStart, end: rows[ rows.length - 1 ].recorded_at } );
		}

		return bands;
	}

	/**
	 * Chart.js plugin: draw heating-on background bands.
	 *
	 * @param  {Array} bands
	 * @return {object} Chart.js plugin object
	 */
	function heatingBandsPlugin( bands ) {
		return {
			id:          'heatingBands',
			beforeDraw: function ( chart ) {
				if ( ! bands.length ) return;

				const ctx    = chart.ctx;
				const xAxis  = chart.scales.x;
				const yAxis  = chart.scales.yTemp;
				const labels = chart.data.labels;

				ctx.save();
				ctx.fillStyle = 'rgba(255, 80, 0, 0.07)';

				bands.forEach( function ( band ) {
					const startIdx = labels.indexOf( band.start );
					const endIdx   = labels.indexOf( band.end );
					if ( startIdx < 0 || endIdx < 0 ) return;

					const x1 = xAxis.getPixelForValue( startIdx );
					const x2 = xAxis.getPixelForValue( endIdx );
					const y1 = yAxis.top;
					const y2 = yAxis.bottom;

					ctx.fillRect( x1, y1, x2 - x1, y2 - y1 );
				} );

				ctx.restore();
			},
		};
	}

	// ── Utilities ────────────────────────────────────────────────────────────

	function formatTime( date ) {
		if ( ! ( date instanceof Date ) || isNaN( date ) ) return '';
		return date.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } )
			+ ' ' + date.toLocaleDateString( [], { day: 'numeric', month: 'short' } );
	}

} )();
