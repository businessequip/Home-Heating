<?php
/**
 * Hot water cylinder — three thermometers, saved readings and the
 * [hot_water_cylinder] shortcode.
 *
 * Settings are stored in one option, `hc_cylinder_settings`:
 *   [ 'top' => [ 'device' => 'a4800c…', 'label' => 'Top' ], 'middle' => …, 'bottom' => … ]
 *
 * Readings are stored in {prefix}hc_cylinder_history (one row per poll).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Colour scale: HC_CYL_MIN_TEMP is blue, HC_CYL_MAX_TEMP is red.
const HC_CYL_MIN_TEMP = 10;
const HC_CYL_MAX_TEMP = 60;

// ─── Settings ────────────────────────────────────────────────────────────────

/**
 * The three sensor positions, top to bottom, with their default labels.
 *
 * @return array<string,string>
 */
function hc_cylinder_positions(): array {
	return [
		'top'    => 'Top',
		'middle' => 'Middle',
		'bottom' => 'Bottom',
	];
}

/**
 * Saved cylinder settings, always with all three positions present.
 *
 * @return array<string,array{device:string,label:string}>
 */
function hc_get_cylinder_settings(): array {
	$saved = get_option( 'hc_cylinder_settings', [] );
	$saved = is_array( $saved ) ? $saved : [];
	$out   = [];

	foreach ( hc_cylinder_positions() as $key => $default_label ) {
		$label = sanitize_text_field( $saved[ $key ]['label'] ?? '' );

		$out[ $key ] = [
			'device' => sanitize_text_field( $saved[ $key ]['device'] ?? '' ),
			'label'  => $label !== '' ? $label : $default_label,
		];
	}

	return $out;
}

/**
 * eWeLink device IDs assigned to the cylinder.
 *
 * @return string[]
 */
function hc_cylinder_device_ids(): array {
	$ids = [];
	foreach ( hc_get_cylinder_settings() as $cfg ) {
		if ( $cfg['device'] !== '' ) {
			$ids[] = $cfg['device'];
		}
	}
	return array_values( array_unique( $ids ) );
}

// ─── Database ────────────────────────────────────────────────────────────────

/**
 * Create the cylinder history table (safe to run repeatedly).
 */
function hc_create_cylinder_table() {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();

	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_cylinder_history (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			recorded_at   DATETIME NOT NULL,
			temp_top      DECIMAL(5,2) DEFAULT NULL,
			temp_middle   DECIMAL(5,2) DEFAULT NULL,
			temp_bottom   DECIMAL(5,2) DEFAULT NULL,
			PRIMARY KEY (id),
			KEY idx_time (recorded_at)
		) $charset_collate"
	);
}

/**
 * Save one reading.
 *
 * @param array<string,float|null> $temps  Keys: top, middle, bottom.
 * @param string|null $recorded_at         Site-time timestamp; defaults to now.
 */
function hc_insert_cylinder_reading( array $temps, $recorded_at = null ) {
	global $wpdb;

	$value = function ( $key ) use ( $temps ) {
		return ( isset( $temps[ $key ] ) && $temps[ $key ] !== null ) ? floatval( $temps[ $key ] ) : null;
	};

	$wpdb->insert(
		"{$wpdb->prefix}hc_cylinder_history",
		[
			'recorded_at' => $recorded_at ?: current_time( 'mysql' ),
			'temp_top'    => $value( 'top' ),
			'temp_middle' => $value( 'middle' ),
			'temp_bottom' => $value( 'bottom' ),
		],
		[ '%s', '%f', '%f', '%f' ]
	);
}

/**
 * Newest saved reading, or null.
 *
 * @return object|null
 */
function hc_get_latest_cylinder_reading() {
	global $wpdb;

	return $wpdb->get_row(
		"SELECT recorded_at, temp_top, temp_middle, temp_bottom
		 FROM {$wpdb->prefix}hc_cylinder_history
		 ORDER BY recorded_at DESC, id DESC
		 LIMIT 1"
	);
}

/**
 * Data the front end needs: labels plus the latest temperatures.
 *
 * @return array
 */
function hc_cylinder_payload(): array {
	$settings = hc_get_cylinder_settings();
	$latest   = hc_get_latest_cylinder_reading();

	$labels = [];
	$temps  = [];
	foreach ( $settings as $key => $cfg ) {
		$labels[ $key ] = $cfg['label'];
		$column         = 'temp_' . $key;
		$temps[ $key ]  = ( $latest && $latest->$column !== null ) ? (float) $latest->$column : null;
	}

	return [
		'labels'      => $labels,
		'temps'       => $temps,
		'recorded_at' => $latest ? $latest->recorded_at : null,
	];
}

/**
 * History for the graph, oldest first. Long ranges are averaged into time
 * buckets (about 800 points at most) so the response stays small.
 *
 * @param string $timeframe  '6h'|'24h'|'7d'|'30d'|'all'
 * @return array  Rows with recorded_at, temp_top, temp_middle, temp_bottom.
 */
function hc_get_cylinder_history( string $timeframe = '24h' ): array {
	global $wpdb;
	$table = "{$wpdb->prefix}hc_cylinder_history";

	$spans = [
		'6h'  => 6 * HOUR_IN_SECONDS,
		'24h' => DAY_IN_SECONDS,
		'7d'  => 7 * DAY_IN_SECONDS,
		'30d' => 30 * DAY_IN_SECONDS,
	];

	$where  = '';
	$params = [];

	if ( isset( $spans[ $timeframe ] ) ) {
		$span     = $spans[ $timeframe ];
		$where    = 'WHERE recorded_at >= %s';
		$params[] = wp_date( 'Y-m-d H:i:s', time() - $span ); // Site time, like recorded_at.
	} else {
		$range = $wpdb->get_row( "SELECT MIN(recorded_at) AS first_at, MAX(recorded_at) AS last_at FROM {$table}" );
		$span  = ( $range && $range->first_at ) ? max( 0, strtotime( $range->last_at ) - strtotime( $range->first_at ) ) : 0;
	}

	$bucket = ( $span <= DAY_IN_SECONDS ) ? 0 : max( 300, (int) ceil( $span / 800 ) );

	if ( $bucket === 0 ) {
		$sql = "SELECT recorded_at, temp_top, temp_middle, temp_bottom
				FROM {$table} {$where}
				ORDER BY recorded_at ASC";
	} else {
		$sql = "SELECT MIN(recorded_at) AS recorded_at,
					   ROUND(AVG(temp_top), 2)    AS temp_top,
					   ROUND(AVG(temp_middle), 2) AS temp_middle,
					   ROUND(AVG(temp_bottom), 2) AS temp_bottom
				FROM {$table} {$where}
				GROUP BY FLOOR(UNIX_TIMESTAMP(recorded_at) / %d)
				ORDER BY MIN(recorded_at) ASC";
		$params[] = $bucket;
	}

	if ( $params ) {
		$sql = $wpdb->prepare( $sql, $params );
	}

	return $wpdb->get_results( $sql ) ?: [];
}

// ─── Colour scale ────────────────────────────────────────────────────────────

/**
 * Colour for a temperature: blue at HC_CYL_MIN_TEMP through to red at HC_CYL_MAX_TEMP.
 * (Keep in step with colourFor() in assets/js/cylinder.js.)
 *
 * @param float $temp
 * @return string  CSS colour.
 */
function hc_cylinder_colour( float $temp ): string {
	$t   = ( $temp - HC_CYL_MIN_TEMP ) / ( HC_CYL_MAX_TEMP - HC_CYL_MIN_TEMP );
	$t   = max( 0, min( 1, $t ) );
	$hue = 220 * ( 1 - $t );

	return sprintf( 'hsl(%d, 85%%, 50%%)', round( $hue ) );
}

// ─── AJAX ────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_hc_get_cylinder', 'hc_ajax_get_cylinder' );

function hc_ajax_get_cylinder() {
	hc_verify_ajax_nonce();
	hc_require_admin();
	wp_send_json_success( hc_cylinder_payload() );
}

add_action( 'wp_ajax_hc_get_cylinder_history', 'hc_ajax_get_cylinder_history' );

function hc_ajax_get_cylinder_history() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$timeframe = sanitize_text_field( wp_unslash( $_POST['timeframe'] ?? '24h' ) );
	if ( ! in_array( $timeframe, [ '6h', '24h', '7d', '30d', 'all' ], true ) ) {
		$timeframe = '24h';
	}

	wp_send_json_success( hc_get_cylinder_history( $timeframe ) );
}

// ─── Shortcode [hot_water_cylinder] ──────────────────────────────────────────

add_shortcode( 'hot_water_cylinder', 'hc_cylinder_shortcode' );

/**
 * Sensor heights inside the SVG (user units). Keep in step with POINTS in cylinder.js.
 */
function hc_cylinder_sensor_y(): array {
	return [ 'top' => 130, 'middle' => 230, 'bottom' => 330 ];
}

function hc_cylinder_shortcode(): string {
	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( get_permalink() ) );
		exit;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return '<div class="hc-access-denied"><p>Access denied. This page is for administrators only.</p></div>';
	}

	$payload  = hc_cylinder_payload();
	$sensor_y = hc_cylinder_sensor_y();

	// Legend bar: the same blue → red scale, in 10 steps.
	$legend_stops = [];
	for ( $i = 0; $i <= 10; $i++ ) {
		$temp           = HC_CYL_MIN_TEMP + ( HC_CYL_MAX_TEMP - HC_CYL_MIN_TEMP ) * $i / 10;
		$legend_stops[] = hc_cylinder_colour( $temp ) . ' ' . ( $i * 10 ) . '%';
	}
	$legend_css = 'linear-gradient(to right, ' . implode( ', ', $legend_stops ) . ')';

	ob_start();
	?>
	<div id="hc-cylinder" class="hc-cyl" data-reading="<?php echo esc_attr( wp_json_encode( $payload ) ); ?>">

		<div class="hc-cyl-header">
			<h2 class="hc-cyl-title">🚿 Hot Water Cylinder</h2>
			<div class="hc-cyl-controls">
				<span id="hc-cyl-updated" class="hc-cyl-updated"></span>
				<button id="hc-cyl-refresh" class="hc-cyl-btn" type="button" title="Refresh now">&#8635; Refresh</button>
			</div>
		</div>

		<div id="hc-cyl-historic" class="hc-cyl-historic" hidden>
			<span>Showing the cylinder as it was on <strong id="hc-cyl-historic-time"></strong></span>
			<button id="hc-cyl-live" class="hc-cyl-btn" type="button">Back to live</button>
		</div>

		<div class="hc-cyl-layout">
		<div class="hc-cyl-left">
		<svg id="hc-cyl-svg" class="hc-cyl-svg" viewBox="0 0 440 460" role="img"
			 aria-label="Hot water cylinder temperatures">
			<defs>
				<!-- Filled by cylinder.js from the three readings -->
				<linearGradient id="hc-cyl-fill" gradientUnits="userSpaceOnUse" x1="0" y1="40" x2="0" y2="420"></linearGradient>

				<!-- Soft highlight/shadow across the cylinder for a rounded look -->
				<linearGradient id="hc-cyl-shade" gradientUnits="userSpaceOnUse" x1="40" y1="0" x2="220" y2="0">
					<stop offset="0"    stop-color="#000" stop-opacity="0.14"/>
					<stop offset="0.22" stop-color="#fff" stop-opacity="0.30"/>
					<stop offset="0.45" stop-color="#fff" stop-opacity="0"/>
					<stop offset="1"    stop-color="#000" stop-opacity="0.20"/>
				</linearGradient>
			</defs>

			<!-- Body -->
			<path id="hc-cyl-body" d="M40,60 L40,400 A90,24 0 0 0 220,400 L220,60 A90,24 0 0 0 40,60 Z"
				  fill="url(#hc-cyl-fill)"></path>
			<path d="M40,60 L40,400 A90,24 0 0 0 220,400 L220,60 A90,24 0 0 0 40,60 Z"
				  fill="url(#hc-cyl-shade)"></path>

			<!-- Top face -->
			<ellipse id="hc-cyl-cap" cx="130" cy="60" rx="90" ry="24" fill="#d1d5db"></ellipse>
			<ellipse cx="130" cy="60" rx="90" ry="24" fill="#fff" fill-opacity="0.25"></ellipse>

			<!-- Outline -->
			<path class="hc-cyl-outline" d="M40,60 L40,400 A90,24 0 0 0 220,400 L220,60" fill="none"></path>
			<ellipse class="hc-cyl-outline" cx="130" cy="60" rx="90" ry="24" fill="none"></ellipse>

			<?php foreach ( $sensor_y as $key => $y ) : ?>
			<g class="hc-cyl-sensor" data-key="<?php echo esc_attr( $key ); ?>">
				<line class="hc-cyl-leader" x1="206" y1="<?php echo (int) $y; ?>" x2="262" y2="<?php echo (int) $y; ?>"></line>
				<circle class="hc-cyl-dot" cx="206" cy="<?php echo (int) $y; ?>" r="6"></circle>
				<text class="hc-cyl-name" x="272" y="<?php echo (int) $y - 8; ?>"><?php echo esc_html( $payload['labels'][ $key ] ); ?></text>
				<text class="hc-cyl-temp" x="272" y="<?php echo (int) $y + 20; ?>"><?php
					echo $payload['temps'][ $key ] !== null ? esc_html( number_format( $payload['temps'][ $key ], 1 ) ) . '°C' : '—';
				?></text>
			</g>
			<?php endforeach; ?>
		</svg>

		<div class="hc-cyl-legend" aria-hidden="true">
			<span><?php echo (int) HC_CYL_MIN_TEMP; ?>°C</span>
			<span class="hc-cyl-legend-bar" style="background:<?php echo esc_attr( $legend_css ); ?>"></span>
			<span><?php echo (int) HC_CYL_MAX_TEMP; ?>°C</span>
		</div>
		</div><!-- .hc-cyl-left -->

		<div class="hc-cyl-right">
			<div class="hc-cyl-tfs">
				<span class="hc-cyl-tf-label">History:</span>
				<?php foreach ( [ '6h' => '6h', '24h' => '24h', '7d' => '7d', '30d' => '30d', 'all' => 'All' ] as $tf => $tf_label ) : ?>
				<button type="button" class="hc-cyl-tf<?php echo $tf === '24h' ? ' hc-cyl-tf-active' : ''; ?>"
						data-tf="<?php echo esc_attr( $tf ); ?>"><?php echo esc_html( $tf_label ); ?></button>
				<?php endforeach; ?>
			</div>
			<div class="hc-cyl-chart-wrap">
				<canvas id="hc-cyl-chart" aria-label="Cylinder temperature history"></canvas>
			</div>
			<p class="hc-cyl-hint">Click or drag on the graph to see the cylinder as it was at that moment.</p>
		</div>
		</div><!-- .hc-cyl-layout -->

		<?php if ( empty( hc_cylinder_device_ids() ) ) : ?>
			<p class="hc-cyl-note">
				No thermometers are selected yet. Choose them under
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=heating-controller&tab=cylinder' ) ); ?>">Settings &rarr; Heating Controller &rarr; Hot Water Cylinder</a>.
			</p>
		<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}

// ─── Settings tab ────────────────────────────────────────────────────────────

add_action( 'admin_post_hc_save_cylinder', 'hc_handle_save_cylinder' );

function hc_handle_save_cylinder() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied.' );
	}
	check_admin_referer( 'hc_save_cylinder' );

	$settings = [];
	foreach ( hc_cylinder_positions() as $key => $default_label ) {
		$device = sanitize_text_field( wp_unslash( $_POST[ "cyl_{$key}_device" ] ?? '' ) );
		if ( $device === '' ) {
			// Shown when eWeLink isn't connected yet.
			$device = sanitize_text_field( wp_unslash( $_POST[ "cyl_{$key}_device_manual" ] ?? '' ) );
		}

		$label = sanitize_text_field( wp_unslash( $_POST[ "cyl_{$key}_label" ] ?? '' ) );

		$settings[ $key ] = [
			'device' => $device,
			'label'  => $label !== '' ? $label : $default_label,
		];
	}

	update_option( 'hc_cylinder_settings', $settings );

	wp_redirect( add_query_arg( [ 'page' => 'heating-controller', 'tab' => 'cylinder', 'hc_cyl_saved' => '1' ], admin_url( 'options-general.php' ) ) );
	exit;
}

function hc_render_cylinder_tab() {
	$settings  = hc_get_cylinder_settings();
	$connected = ! empty( get_option( 'hc_ewelink_access_token', '' ) );
	$devices   = [];

	if ( $connected ) {
		$api     = new HC_EWeLink_API();
		$fetched = $api->get_devices();
		if ( ! is_wp_error( $fetched ) ) {
			$devices = $fetched;
		}
	}

	$latest = hc_get_latest_cylinder_reading();

	if ( isset( $_GET['hc_cyl_saved'] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>Cylinder settings saved.</p></div>';
	}
	?>
	<h2>Hot Water Cylinder</h2>
	<p>
		Choose the three thermometers on the cylinder, from top to bottom. Their readings are saved on every poll
		and shown on any page containing the shortcode <code>[hot_water_cylinder]</code>.
	</p>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="hc_save_cylinder">
		<?php wp_nonce_field( 'hc_save_cylinder' ); ?>

		<table class="form-table">
			<?php foreach ( hc_cylinder_positions() as $key => $default_label ) : ?>
			<tr>
				<th><label for="cyl_<?php echo esc_attr( $key ); ?>_device"><?php echo esc_html( $default_label ); ?> thermometer</label></th>
				<td>
					<?php hc_device_dropdown( "cyl_{$key}_device", $settings[ $key ]['device'], $devices, 'Select thermometer' ); ?>
					<p style="margin-top:8px;">
						<label for="cyl_<?php echo esc_attr( $key ); ?>_label">Label on the page:</label>
						<input type="text" id="cyl_<?php echo esc_attr( $key ); ?>_label"
							   name="cyl_<?php echo esc_attr( $key ); ?>_label"
							   value="<?php echo esc_attr( $settings[ $key ]['label'] ); ?>" class="regular-text" maxlength="30" />
					</p>
				</td>
			</tr>
			<?php endforeach; ?>
		</table>

		<?php submit_button( 'Save Cylinder Settings' ); ?>
	</form>

	<h3>Latest saved reading</h3>
	<?php if ( $latest ) : ?>
		<p>
			<?php echo esc_html( $latest->recorded_at ); ?> —
			<?php
			$parts = [];
			foreach ( $settings as $key => $cfg ) {
				$column  = 'temp_' . $key;
				$parts[] = esc_html( $cfg['label'] ) . ': ' . ( $latest->$column !== null ? esc_html( number_format( (float) $latest->$column, 1 ) ) . '°C' : '—' );
			}
			echo implode( ' &nbsp;|&nbsp; ', $parts ); // Escaped above.
			?>
		</p>
	<?php else : ?>
		<p class="description">Nothing saved yet. After saving, click <strong>Refresh Now</strong> on the Advanced tab.</p>
	<?php endif; ?>
	<?php
}
