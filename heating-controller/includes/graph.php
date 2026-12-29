<?php
/**
 * Room temperature graph — shortcode [heating_graph].
 *
 * A full-width history graph with one line per room. Rooms can be switched
 * on and off from the page (the choice is remembered in the browser).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Line colours, assigned to rooms in display order and then repeated.
 */
const HC_GRAPH_COLOURS = [
	'#e11d48', '#2563eb', '#16a34a', '#f59e0b', '#7c3aed',
	'#0891b2', '#db2777', '#65a30d', '#ea580c', '#475569',
];

/**
 * History for every room, lined up on one shared set of times.
 * Long ranges are averaged into time buckets (about 800 points at most).
 *
 * @param string $timeframe  '6h'|'24h'|'7d'|'30d'|'all'
 * @return array {
 *   rooms: [ { id, name, colour, temps: [ float|null, … ] }, … ],
 *   times: [ 'Y-m-d H:i:s', … ]
 * }
 */
function hc_get_rooms_graph_data( string $timeframe = '24h' ): array {
	global $wpdb;

	$table = "{$wpdb->prefix}hc_history";
	$rooms = hc_get_rooms();

	$meta = [];
	foreach ( array_values( $rooms ) as $i => $room ) {
		$meta[] = [
			'id'     => (int) $room->id,
			'name'   => $room->name,
			'colour' => HC_GRAPH_COLOURS[ $i % count( HC_GRAPH_COLOURS ) ],
			'temps'  => [],
		];
	}

	if ( empty( $meta ) ) {
		return [ 'rooms' => [], 'times' => [] ];
	}

	$spans = [
		'6h'  => 6 * HOUR_IN_SECONDS,
		'24h' => DAY_IN_SECONDS,
		'7d'  => 7 * DAY_IN_SECONDS,
		'30d' => 30 * DAY_IN_SECONDS,
	];

	$where = 'WHERE temperature IS NOT NULL';

	if ( isset( $spans[ $timeframe ] ) ) {
		$span  = $spans[ $timeframe ];
		$where = $wpdb->prepare( 'WHERE temperature IS NOT NULL AND recorded_at >= %s', wp_date( 'Y-m-d H:i:s', time() - $span ) );
	} else {
		$range = $wpdb->get_row( "SELECT MIN(recorded_at) AS first_at, MAX(recorded_at) AS last_at FROM {$table}" );
		$span  = ( $range && $range->first_at ) ? max( 0, strtotime( $range->last_at ) - strtotime( $range->first_at ) ) : 0;
	}

	$bucket = ( $span <= DAY_IN_SECONDS ) ? 0 : max( 300, (int) ceil( $span / 800 ) ); // Integer, safe to inline.

	if ( $bucket === 0 ) {
		$sql = "SELECT room_id, recorded_at AS t, temperature
				FROM {$table} {$where}
				ORDER BY recorded_at ASC";
	} else {
		$sql = "SELECT room_id,
					   FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / {$bucket}) * {$bucket}) AS t,
					   ROUND(AVG(temperature), 2) AS temperature
				FROM {$table} {$where}
				GROUP BY room_id, t
				ORDER BY t ASC";
	}

	$by_room = [];
	$times   = [];
	foreach ( ( $wpdb->get_results( $sql ) ?: [] ) as $row ) {
		$times[ $row->t ]                          = true;
		$by_room[ (int) $row->room_id ][ $row->t ] = (float) $row->temperature;
	}

	// Outdoor temperature: an extra line with id 0 (room ids start at 1).
	$weather_table = "{$wpdb->prefix}hc_weather_history";
	if ( $bucket === 0 ) {
		$sql = "SELECT recorded_at AS t, temperature
				FROM {$weather_table} {$where}
				ORDER BY recorded_at ASC";
	} else {
		$sql = "SELECT FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / {$bucket}) * {$bucket}) AS t,
					   ROUND(AVG(temperature), 2) AS temperature
				FROM {$weather_table} {$where}
				GROUP BY t
				ORDER BY t ASC";
	}

	$outdoor = $wpdb->get_results( $sql ) ?: [];
	foreach ( $outdoor as $row ) {
		$times[ $row->t ]      = true;
		$by_room[0][ $row->t ] = (float) $row->temperature;
	}
	if ( $outdoor ) {
		$meta[] = [
			'id'     => 0,
			'name'   => 'Outdoor',
			'colour' => '#0ea5e9',
			'dashed' => true,
			'temps'  => [],
		];
	}

	// Heat pump temperatures from the uploaded myVAILLANT files (ids -2 and below).
	$since     = isset( $spans[ $timeframe ] ) ? wp_date( 'Y-m-d H:i:s', time() - $spans[ $timeframe ] ) : '';
	$hp_series = hc_hp_get_temperature_series( $since, $bucket );
	$hp_lines  = [
		'room_temp'    => [ -2, 'VRC 720 room', '#be123c', false ],
		'room_target'  => [ -3, 'VRC 720 target', '#f43f5e', true ],
		'dhw_temp'     => [ -4, 'HP hot water', '#c2410c', false ],
		'outdoor_temp' => [ -5, 'HP outdoor', '#0369a1', true ],
	];

	foreach ( $hp_lines as $metric => [ $id, $name, $colour, $dashed ] ) {
		if ( empty( $hp_series[ $metric ] ) ) {
			continue;
		}
		foreach ( $hp_series[ $metric ] as $t => $value ) {
			$times[ $t ]          = true;
			$by_room[ $id ][ $t ] = $value;
		}
		$meta[] = [
			'id'     => $id,
			'name'   => $name,
			'colour' => $colour,
			'dashed' => $dashed,
			'temps'  => [],
		];
	}

	ksort( $times );
	$times = array_keys( $times );

	foreach ( $meta as &$m ) {
		foreach ( $times as $t ) {
			$m['temps'][] = $by_room[ $m['id'] ][ $t ] ?? null;
		}
	}
	unset( $m );

	// Electricity: average kW on the right-hand axis, as a stepped line (id -1).
	$kw = hc_get_energy_kw_series( $times, $bucket );
	if ( $kw ) {
		$meta[] = [
			'id'      => -1,
			'name'    => 'Electricity',
			'colour'  => '#a855f7',
			'axis'    => 'y2',
			'unit'    => 'kW',
			'stepped' => true,
			'temps'   => $kw,
		];
	}

	return [ 'rooms' => $meta, 'times' => $times ];
}

// ─── AJAX ────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_hc_get_rooms_graph', 'hc_ajax_get_rooms_graph' );

function hc_ajax_get_rooms_graph() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$timeframe = sanitize_text_field( wp_unslash( $_POST['timeframe'] ?? '24h' ) );
	if ( ! in_array( $timeframe, [ '6h', '24h', '7d', '30d', 'all' ], true ) ) {
		$timeframe = '24h';
	}

	wp_send_json_success( hc_get_rooms_graph_data( $timeframe ) );
}

// ─── Shortcode [heating_graph] ───────────────────────────────────────────────

add_shortcode( 'heating_graph', 'hc_graph_shortcode' );

function hc_graph_shortcode(): string {
	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( get_permalink() ) );
		exit;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return '<div class="hc-access-denied"><p>Access denied. This page is for administrators only.</p></div>';
	}

	ob_start();
	?>
	<div id="hc-graph" class="hc-gr">

		<div class="hc-gr-header">
			<h2 class="hc-gr-title">🌡️ Room Temperatures</h2>
			<div class="hc-gr-controls">
				<span id="hc-gr-updated" class="hc-gr-updated"></span>
				<button id="hc-gr-refresh" class="hc-gr-btn" type="button" title="Refresh now">&#8635; Refresh</button>
			</div>
		</div>

		<div class="hc-gr-toolbar">
			<div class="hc-gr-tfs">
				<span class="hc-gr-label">History:</span>
				<?php foreach ( [ '6h' => '6h', '24h' => '24h', '7d' => '7d', '30d' => '30d', 'all' => 'All' ] as $tf => $tf_label ) : ?>
				<button type="button" class="hc-gr-tf<?php echo $tf === '24h' ? ' hc-gr-tf-active' : ''; ?>"
						data-tf="<?php echo esc_attr( $tf ); ?>"><?php echo esc_html( $tf_label ); ?></button>
				<?php endforeach; ?>
			</div>

			<div class="hc-gr-rooms-wrap">
				<span class="hc-gr-label">Show:</span>
				<span id="hc-gr-rooms" class="hc-gr-rooms"></span>
				<button type="button" class="hc-gr-link" id="hc-gr-all">All</button>
				<button type="button" class="hc-gr-link" id="hc-gr-none">None</button>
			</div>
		</div>

		<div class="hc-gr-chart-wrap">
			<canvas id="hc-gr-chart" aria-label="Room temperature history"></canvas>
		</div>

		<p id="hc-gr-empty" class="hc-gr-note" hidden>No rooms or readings yet. Add rooms under Settings &rarr; Heating Controller.</p>
		<p class="hc-gr-note">Click a name above to show or hide its line.</p>
	</div>
	<?php
	return ob_get_clean();
}
