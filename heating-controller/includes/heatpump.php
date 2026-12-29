<?php
/**
 * Vaillant heat pump data, imported from the CSV files the myVAILLANT app exports.
 *
 * There is no automatic connection: the files are uploaded on the settings page.
 * Uploading the same period again replaces those rows, so overlapping exports are safe.
 *
 * Tables:
 *   {prefix}hc_hp_energy  - one row per day, device and use (heating / hot water), in Wh.
 *   {prefix}hc_hp_history - hourly temperatures, in site time.
 *
 * Serial numbers in the files are not stored.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HC_HP_DB_VERSION   = '1';
const HC_HP_MAX_FILESIZE = 5242880; // 5 MB.

// CSV column => stored metric.
const HC_HP_COLUMNS = [
	'CurrentRoomTemperature'  => 'room_temp',
	'RoomTemperatureSetpoint' => 'room_target',
	'DhwTankTemperature'      => 'dhw_temp',
	'OutdoorTemperature'      => 'outdoor_temp',
];

/**
 * Create the tables. Runs on load because activation hooks do not rerun on an update.
 */
function hc_hp_maybe_create_tables() {
	global $wpdb;

	if ( get_option( 'hc_hp_db_version' ) === HC_HP_DB_VERSION ) {
		return;
	}

	$charset_collate = $wpdb->get_charset_collate();

	$energy = $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_hp_energy (
			day          DATE NOT NULL,
			device       VARCHAR(64) NOT NULL,
			purpose      VARCHAR(20) NOT NULL,
			consumed_wh  DECIMAL(12,2) NOT NULL DEFAULT 0,
			generated_wh DECIMAL(12,2) NOT NULL DEFAULT 0,
			PRIMARY KEY (day, device, purpose)
		) $charset_collate"
	);

	$history = $wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_hp_history (
			metric      VARCHAR(20) NOT NULL,
			recorded_at DATETIME NOT NULL,
			value       DECIMAL(6,2) NOT NULL,
			PRIMARY KEY (metric, recorded_at)
		) $charset_collate"
	);

	if ( false !== $energy && false !== $history ) {
		update_option( 'hc_hp_db_version', HC_HP_DB_VERSION );
	}
}
add_action( 'init', 'hc_hp_maybe_create_tables' );

// ─── Parsing ─────────────────────────────────────────────────────────────────

/**
 * Read one exported file. The type is recognised from the column names, not the file name.
 *
 * @param string $content File contents.
 * @return array{energy:array,history:array}|WP_Error
 */
function hc_hp_parse_csv( string $content ) {
	$content = preg_replace( '/^\xEF\xBB\xBF/', '', $content );
	$header  = null;
	$device  = '';
	$zone    = null;
	$out     = [ 'energy' => [], 'history' => [] ];

	foreach ( preg_split( '/\r\n|\r|\n/', $content ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}

		if ( '#' === $line[0] ) {
			if ( preg_match( '/your device "([^"]+)"/', $line, $m ) ) {
				$device = substr( trim( $m[1] ), 0, 64 );
			}
			if ( preg_match( '/data of zone (\d+)/', $line, $m ) ) {
				$zone = (int) $m[1];
			}
			continue;
		}

		$cells = str_getcsv( $line, ';', '"', '' );

		if ( null === $header ) {
			$header = array_map( 'trim', $cells );
			if ( 'DateTime' !== $header[0] ) {
				return new WP_Error( 'hc_hp', 'This is not a myVAILLANT export (no DateTime column).' );
			}
			if ( null !== $zone && 0 !== $zone ) {
				return new WP_Error( 'hc_hp', 'Only zone 0 is supported at present.' );
			}
			continue;
		}

		$time = trim( (string) $cells[0] );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time ) ) {
			continue;
		}

		foreach ( $header as $i => $column ) {
			$value = trim( (string) ( $cells[ $i ] ?? '' ) );
			if ( 0 === $i || ! is_numeric( $value ) ) {
				continue;
			}

			if ( isset( HC_HP_COLUMNS[ $column ] ) ) {
				$out['history'][] = [ HC_HP_COLUMNS[ $column ], $time, (float) $value ];
			} elseif ( preg_match( '/^(ConsumedElectricalEnergy|HeatGenerated):(\w+)$/', $column, $m ) ) {
				$day     = substr( $time, 0, 10 );
				$name    = '' !== $device ? $device : 'Heat pump';
				$purpose = substr( $m[2], 0, 20 );
				$key     = "$day|$name|$purpose";

				$out['energy'][ $key ] ??= [ 'day' => $day, 'device' => $name, 'purpose' => $purpose, 'consumed' => 0.0, 'generated' => 0.0 ];
				$out['energy'][ $key ][ 'HeatGenerated' === $m[1] ? 'generated' : 'consumed' ] += (float) $value;
			}
		}
	}

	$out['energy'] = array_values( $out['energy'] );

	if ( ! $out['energy'] && ! $out['history'] ) {
		return new WP_Error( 'hc_hp', 'No readings that the plugin recognises were found.' );
	}

	return $out;
}

/**
 * Store parsed rows. Existing rows for the same key are replaced.
 *
 * @return int Rows written.
 */
function hc_hp_store( array $parsed ): int {
	global $wpdb;
	$written = 0;

	foreach ( $parsed['energy'] as $row ) {
		$ok = $wpdb->replace(
			"{$wpdb->prefix}hc_hp_energy",
			[
				'day'          => $row['day'],
				'device'       => $row['device'],
				'purpose'      => $row['purpose'],
				'consumed_wh'  => $row['consumed'],
				'generated_wh' => $row['generated'],
			],
			[ '%s', '%s', '%s', '%f', '%f' ]
		);
		$written += false === $ok ? 0 : 1;
	}

	foreach ( $parsed['history'] as [ $metric, $time, $value ] ) {
		$ok = $wpdb->replace(
			"{$wpdb->prefix}hc_hp_history",
			[ 'metric' => $metric, 'recorded_at' => $time, 'value' => $value ],
			[ '%s', '%s', '%f' ]
		);
		$written += false === $ok ? 0 : 1;
	}

	return $written;
}

// ─── Upload ──────────────────────────────────────────────────────────────────

add_action( 'admin_post_hc_hp_upload', 'hc_hp_handle_upload' );

function hc_hp_handle_upload() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied.' );
	}
	check_admin_referer( 'hc_hp_upload' );

	$files    = $_FILES['hc_hp_files'] ?? [];
	$messages = [];
	$ok       = true;

	foreach ( (array) ( $files['name'] ?? [] ) as $i => $name ) {
		if ( UPLOAD_ERR_NO_FILE === (int) $files['error'][ $i ] ) {
			continue;
		}

		$label = sanitize_file_name( $name );
		$tmp   = (string) $files['tmp_name'][ $i ];

		if ( UPLOAD_ERR_OK !== (int) $files['error'][ $i ] || ! is_uploaded_file( $tmp ) ) {
			$result = new WP_Error( 'hc_hp', 'Upload failed.' );
		} elseif ( 'csv' !== strtolower( pathinfo( $label, PATHINFO_EXTENSION ) ) || (int) $files['size'][ $i ] > HC_HP_MAX_FILESIZE ) {
			$result = new WP_Error( 'hc_hp', 'Only CSV files up to 5 MB are accepted.' );
		} else {
			@set_time_limit( 120 );
			$result = hc_hp_parse_csv( (string) file_get_contents( $tmp ) );
		}

		if ( is_wp_error( $result ) ) {
			$ok         = false;
			$messages[] = $label . ': ' . $result->get_error_message();
		} else {
			$messages[] = sprintf( '%s: %d readings saved.', $label, hc_hp_store( $result ) );
		}
	}

	if ( ! $messages ) {
		$ok       = false;
		$messages = [ 'No files were chosen.' ];
	}

	set_transient( 'hc_hp_notice', [ 'ok' => $ok, 'msg' => $messages ], 60 );
	wp_safe_redirect( admin_url( 'options-general.php?page=heating-controller&tab=heatpump' ) );
	exit;
}

function hc_render_heatpump_tab() {
	global $wpdb;

	$notice = get_transient( 'hc_hp_notice' );
	if ( $notice ) {
		delete_transient( 'hc_hp_notice' );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			$notice['ok'] ? 'success' : 'error',
			implode( '<br>', array_map( 'esc_html', $notice['msg'] ) )
		);
	}

	$last_day  = $wpdb->get_var( "SELECT MAX(day) FROM {$wpdb->prefix}hc_hp_energy" );
	$last_temp = $wpdb->get_var( "SELECT MAX(recorded_at) FROM {$wpdb->prefix}hc_hp_history" );
	?>
	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="hc_hp_upload" />
		<?php wp_nonce_field( 'hc_hp_upload' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="hc_hp_files">myVAILLANT CSV files</label></th>
				<td>
					<input type="file" id="hc_hp_files" name="hc_hp_files[]" accept=".csv" multiple />
					<p class="description">Export from the myVAILLANT app and choose all the files together. Uploading the same dates again replaces them, so nothing is counted twice.</p>
				</td>
			</tr>
			<tr>
				<th>Energy data up to</th>
				<td><?php echo $last_day ? esc_html( $last_day ) : 'None yet'; ?></td>
			</tr>
			<tr>
				<th>Temperatures up to</th>
				<td><?php echo $last_temp ? esc_html( $last_temp ) : 'None yet'; ?></td>
			</tr>
		</table>

		<?php submit_button( 'Upload' ); ?>
	</form>
	<p>Show the figures with <code>[heat_pump]</code>.</p>
	<?php
}

// ─── Data for the graphs ─────────────────────────────────────────────────────

/**
 * Temperature lines for [heating_graph].
 *
 * @param string $since  Site-time lower limit, or '' for everything.
 * @param int    $bucket Seconds per point, matching the room lines (0 = raw).
 * @return array<string,array<string,float>> metric => time => value
 */
function hc_hp_get_temperature_series( string $since, int $bucket ): array {
	global $wpdb;

	$table = "{$wpdb->prefix}hc_hp_history";
	$where = '' !== $since ? $wpdb->prepare( 'WHERE recorded_at >= %s', $since ) : '';

	if ( 0 === $bucket ) {
		$sql = "SELECT metric, recorded_at AS t, value FROM {$table} {$where} ORDER BY recorded_at ASC";
	} else {
		$sql = "SELECT metric,
					   FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(recorded_at) / {$bucket}) * {$bucket}) AS t,
					   ROUND(AVG(value), 2) AS value
				FROM {$table} {$where}
				GROUP BY metric, t
				ORDER BY t ASC";
	}

	$series = [];
	foreach ( ( $wpdb->get_results( $sql ) ?: [] ) as $row ) {
		$series[ $row->metric ][ $row->t ] = (float) $row->value;
	}

	return $series;
}

/**
 * Daily totals across all devices.
 *
 * @param string $from First day (Y-m-d), or '' for everything.
 * @return array<string,array{heating:float,hotwater:float,heat:float}> day => kWh
 */
function hc_hp_get_daily( string $from = '' ): array {
	global $wpdb;

	$where = '' !== $from ? $wpdb->prepare( 'WHERE day >= %s', $from ) : '';
	$rows  = $wpdb->get_results(
		"SELECT day, purpose, SUM(consumed_wh) AS consumed, SUM(generated_wh) AS generated
		FROM {$wpdb->prefix}hc_hp_energy {$where}
		GROUP BY day, purpose
		ORDER BY day ASC"
	);

	$days = [];
	foreach ( (array) $rows as $row ) {
		$days[ $row->day ] ??= [ 'heating' => 0.0, 'hotwater' => 0.0, 'heat' => 0.0 ];
		$use = 'DomesticHotWater' === $row->purpose ? 'hotwater' : 'heating';

		$days[ $row->day ][ $use ]   += (float) $row->consumed / 1000;
		$days[ $row->day ]['heat'] += (float) $row->generated / 1000;
	}

	return $days;
}

/**
 * Chart data and totals for [heat_pump].
 *
 * @param string $timeframe '7d'|'30d'|'all'
 */
function hc_hp_get_graph_data( string $timeframe ): array {
	$spans = [ '7d' => 7, '30d' => 30 ];
	$from  = isset( $spans[ $timeframe ] ) ? wp_date( 'Y-m-d', time() - ( $spans[ $timeframe ] - 1 ) * DAY_IN_SECONDS ) : '';
	$days  = hc_hp_get_daily( $from );

	$heating  = array_column( $days, 'heating' );
	$hotwater = array_column( $days, 'hotwater' );
	$heat     = array_column( $days, 'heat' );
	$used     = array_sum( $heating ) + array_sum( $hotwater );

	$round = fn( float $v ): float => round( $v, 3 );

	return [
		'days'     => array_keys( $days ),
		'heating'  => array_map( $round, $heating ),
		'hotwater' => array_map( $round, $hotwater ),
		'heat'     => array_map( $round, $heat ),
		'used'     => round( $used, 2 ),
		'produced' => round( array_sum( $heat ), 2 ),
		// Under 1 kWh the ratio is standby noise, not performance.
		'cop'      => $used >= 1 ? round( array_sum( $heat ) / $used, 2 ) : null,
	];
}

// ─── Shortcode [heat_pump] ───────────────────────────────────────────────────

add_action( 'wp_ajax_hc_get_heat_pump', 'hc_ajax_get_heat_pump' );

function hc_ajax_get_heat_pump() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$timeframe = sanitize_text_field( wp_unslash( $_POST['timeframe'] ?? '30d' ) );
	if ( ! in_array( $timeframe, [ '7d', '30d', 'all' ], true ) ) {
		$timeframe = '30d';
	}

	wp_send_json_success( hc_hp_get_graph_data( $timeframe ) );
}

add_shortcode( 'heat_pump', 'hc_heat_pump_shortcode' );
add_action( 'wp_enqueue_scripts', 'hc_enqueue_heat_pump_assets' );

function hc_enqueue_heat_pump_assets() {
	global $post;
	if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'heat_pump' ) ) {
		$css_ver = (string) @filemtime( HC_PLUGIN_DIR . 'assets/css/graph.css' ) ?: HC_VERSION;
		$js_ver  = (string) @filemtime( HC_PLUGIN_DIR . 'assets/js/heatpump.js' ) ?: HC_VERSION;

		wp_enqueue_style( 'hc-graph', HC_PLUGIN_URL . 'assets/css/graph.css', [], $css_ver );
		wp_enqueue_script( 'chart-js', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js', [], '4.4.4', true );
		wp_enqueue_script( 'hc-heatpump', HC_PLUGIN_URL . 'assets/js/heatpump.js', [ 'chart-js' ], $js_ver, true );
		wp_localize_script( 'hc-heatpump', 'hcHeatPump', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'hc_ajax' ),
		] );
	}
}

function hc_heat_pump_shortcode(): string {
	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( get_permalink() ) );
		exit;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return '<div class="hc-access-denied"><p>Access denied. This page is for administrators only.</p></div>';
	}

	ob_start();
	?>
	<div id="hc-heatpump" class="hc-gr">
		<div class="hc-gr-header">
			<h2 class="hc-gr-title">&#128293; Heat Pump</h2>
		</div>

		<div class="hc-gr-toolbar">
			<div class="hc-gr-tfs">
				<span class="hc-gr-label">History:</span>
				<?php foreach ( [ '7d' => '7d', '30d' => '30d', 'all' => 'All' ] as $tf => $tf_label ) : ?>
				<button type="button" class="hc-gr-tf<?php echo '30d' === $tf ? ' hc-gr-tf-active' : ''; ?>"
						data-tf="<?php echo esc_attr( $tf ); ?>"><?php echo esc_html( $tf_label ); ?></button>
				<?php endforeach; ?>
			</div>
			<div id="hc-hp-summary" class="hc-gr-label"></div>
		</div>

		<div class="hc-gr-chart-wrap">
			<canvas id="hc-hp-chart" aria-label="Heat pump energy by day"></canvas>
		</div>

		<p id="hc-hp-empty" class="hc-gr-note" hidden>No heat pump data in this period. Upload your export under Settings &rarr; Heating Controller &rarr; Heat Pump.</p>
		<p class="hc-gr-note">Vaillant's own estimates, by day, as of the last upload.</p>
	</div>
	<?php
	return ob_get_clean();
}
