<?php
/**
 * Electricity usage from a Bright (Hildebrand Glowmarkt) account.
 *
 * - Logs in to the Glowmarkt API with the Bright username and password.
 * - Pulls half-hourly electricity kWh every hour and stores it.
 * - Adds an "Electricity" line (kW) to [heating_graph].
 * - Provides the shortcode [energy_graph]: kWh bars with 6h / 24h / 7d / 30d / All.
 *
 * Table: {prefix}hc_energy_history — one row per half hour.
 *   reading_ts is the START of the half hour as a Unix timestamp (UTC), so the
 *   autumn clock change cannot create duplicate keys.
 *
 * Options:
 *   hc_bright_username, hc_bright_password (encrypted), hc_bright_resource_id,
 *   hc_energy_last_sync, hc_energy_last_error
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HC_BRIGHT_API_BASE = 'https://api.glowmarkt.com/api/v0-1';
// The public application ID used by the Bright app and community libraries. Not a secret.
const HC_BRIGHT_APP_ID   = 'b0f1b774-a586-4f72-9edd-27ead8aa7a8d';

function hc_create_energy_table() {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();

	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_energy_history (
			reading_ts   INT UNSIGNED NOT NULL,
			kwh          DECIMAL(10,4) NOT NULL DEFAULT 0,
			PRIMARY KEY (reading_ts)
		) $charset_collate"
	);
}

// ─── Credentials ─────────────────────────────────────────────────────────────

/**
 * Encrypt the Bright password for storage, using a key derived from the site's salts.
 */
function hc_energy_encrypt( string $plain ): string {
	$key = hash( 'sha256', wp_salt( 'auth' ), true );
	$iv  = random_bytes( 16 );
	$enc = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
	return base64_encode( $iv . $enc );
}

function hc_energy_decrypt( string $stored ): string {
	$raw = base64_decode( $stored, true );
	if ( false === $raw || strlen( $raw ) < 17 ) {
		return '';
	}
	$key   = hash( 'sha256', wp_salt( 'auth' ), true );
	$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
	return false === $plain ? '' : $plain;
}

function hc_energy_is_configured(): bool {
	return '' !== (string) get_option( 'hc_bright_username', '' ) && '' !== (string) get_option( 'hc_bright_password', '' );
}

// ─── Bright / Glowmarkt API ──────────────────────────────────────────────────

/**
 * Log in and return a token (cached). Returns string|WP_Error.
 */
function hc_bright_get_token( bool $force = false ) {
	if ( ! $force ) {
		$cached = get_transient( 'hc_bright_token' );
		if ( $cached ) {
			return $cached;
		}
	}

	if ( ! hc_energy_is_configured() ) {
		return new WP_Error( 'hc_bright', 'Bright username and password have not been set.' );
	}

	$response = wp_remote_post( HC_BRIGHT_API_BASE . '/auth', [
		'timeout' => 20,
		'headers' => [
			'Content-Type'  => 'application/json',
			'applicationId' => HC_BRIGHT_APP_ID,
		],
		'body'    => wp_json_encode( [
			'username' => (string) get_option( 'hc_bright_username', '' ),
			'password' => hc_energy_decrypt( (string) get_option( 'hc_bright_password', '' ) ),
		] ),
	] );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $code !== 200 || empty( $body['token'] ) ) {
		return new WP_Error( 'hc_bright', 'Bright login failed (HTTP ' . $code . '). Check the username and password.' );
	}

	// The token lasts about 7 days; renew a day early.
	$ttl = 6 * DAY_IN_SECONDS;
	if ( ! empty( $body['exp'] ) && is_numeric( $body['exp'] ) ) {
		$ttl = max( HOUR_IN_SECONDS, (int) $body['exp'] - time() - DAY_IN_SECONDS );
	}
	set_transient( 'hc_bright_token', $body['token'], $ttl );

	return $body['token'];
}

/**
 * Authenticated GET. Logs in again once if the token has been refused.
 *
 * @return array|WP_Error Decoded JSON.
 */
function hc_bright_get( string $path, array $query = [], bool $retry = true ) {
	$token = hc_bright_get_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}

	$url = HC_BRIGHT_API_BASE . $path;
	if ( $query ) {
		$url = add_query_arg( $query, $url );
	}

	$response = wp_remote_get( $url, [
		'timeout' => 30,
		'headers' => [
			'Content-Type'  => 'application/json',
			'applicationId' => HC_BRIGHT_APP_ID,
			'token'         => $token,
		],
	] );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code === 401 && $retry ) {
		delete_transient( 'hc_bright_token' );
		return hc_bright_get( $path, $query, false );
	}
	if ( $code !== 200 ) {
		$snippet = trim( wp_strip_all_tags( substr( (string) wp_remote_retrieve_body( $response ), 0, 200 ) ) );
		$params  = isset( $query['from'] ) ? ' (' . $query['from'] . ' to ' . $query['to'] . ', ' . $query['period'] . ')' : '';
		return new WP_Error( 'hc_bright', 'Bright returned HTTP ' . $code . ' for ' . $path . $params . ( $snippet !== '' ? '. Reply: ' . $snippet : '.' ) );
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $data ) ? $data : new WP_Error( 'hc_bright', 'Unexpected reply from Bright.' );
}

/**
 * Is this resource the electricity consumption (kWh) one?
 * The Bright API labels it by classifier, by name, or both, depending on the call.
 */
function hc_bright_is_electricity_consumption( array $resource ): bool {
	$classifier = strtolower( (string) ( $resource['classifier'] ?? '' ) );
	if ( $classifier === 'electricity.consumption' ) {
		return true;
	}

	$name = strtolower( (string) ( $resource['name'] ?? '' ) );
	return str_contains( $name, 'electricity' ) && str_contains( $name, 'consumption' ) && ! str_contains( $name, 'cost' );
}

/**
 * Find the electricity consumption resource on the account and remember its ID.
 * Looks in the entity list first, then asks each entity for its own resources.
 * If nothing matches, the error lists what the account does contain.
 *
 * @return string|WP_Error Resource ID.
 */
function hc_bright_discover_resource() {
	$entities = hc_bright_get( '/virtualentity' );
	if ( is_wp_error( $entities ) ) {
		return $entities;
	}

	$seen = [];

	foreach ( $entities as $entity ) {
		if ( ! is_array( $entity ) ) {
			continue;
		}

		$resources = (array) ( $entity['resources'] ?? [] );

		// The list view may leave out classifiers, so fetch the entity's resources too.
		$ve_id = (string) ( $entity['veId'] ?? '' );
		if ( $ve_id !== '' ) {
			$detail = hc_bright_get( '/virtualentity/' . rawurlencode( $ve_id ) . '/resources' );
			if ( ! is_wp_error( $detail ) ) {
				$resources = array_merge( $resources, (array) ( $detail['resources'] ?? $detail ) );
			}
		}

		foreach ( $resources as $resource ) {
			if ( ! is_array( $resource ) ) {
				continue;
			}

			$seen[] = trim( ( $entity['name'] ?? 'entity' ) . ': ' . ( $resource['name'] ?? '?' ) . ' [' . ( $resource['classifier'] ?? 'no classifier' ) . ']' );

			if ( ! empty( $resource['resourceId'] ) && hc_bright_is_electricity_consumption( $resource ) ) {
				update_option( 'hc_bright_resource_id', sanitize_text_field( $resource['resourceId'] ), false );
				return $resource['resourceId'];
			}
		}
	}

	$found = $seen ? 'Found: ' . implode( '; ', array_slice( array_unique( $seen ), 0, 8 ) ) . '.' : 'The account returned no devices or resources.';

	return new WP_Error(
		'hc_bright',
		'No electricity consumption resource was found on this Bright account. ' . $found .
		' If there is none, open the Bright app and check that your smart meter is linked and shows usage.'
	);
}

/**
 * One readings request for a window of time.
 *
 * @return array|WP_Error List of [ timestamp, kWh ] pairs.
 */
function hc_bright_fetch_readings( string $resource, int $start, int $end ) {
	$data = hc_bright_get( '/resource/' . rawurlencode( $resource ) . '/readings', [
		'from'     => wp_date( 'Y-m-d\TH:i:s', $start ),
		'to'       => wp_date( 'Y-m-d\TH:i:s', $end ),
		'period'   => 'PT30M',
		'function' => 'sum',
	] );

	return is_wp_error( $data ) ? $data : (array) ( $data['data'] ?? [] );
}

// ─── Sync ────────────────────────────────────────────────────────────────────

/**
 * Fetch half-hourly readings and store them.
 *
 * @param int|null $days Fetch this many days back. Null = carry on from the last stored reading.
 * @return int|WP_Error  Half-hours written.
 */
function hc_energy_sync( ?int $days = null ) {
	global $wpdb;

	if ( ! hc_energy_is_configured() ) {
		return 0; // Not set up: the hourly job stays quiet.
	}

	@set_time_limit( 120 );

	$resource = (string) get_option( 'hc_bright_resource_id', '' );
	if ( $resource === '' ) {
		$resource = hc_bright_discover_resource();
		if ( is_wp_error( $resource ) ) {
			update_option( 'hc_energy_last_error', $resource->get_error_message() . ' (' . current_time( 'mysql' ) . ')', false );
			return $resource;
		}
	}

	$now = time();
	if ( $days !== null ) {
		$from = $now - max( 1, $days ) * DAY_IN_SECONDS;
	} else {
		$latest = (int) $wpdb->get_var( "SELECT MAX(reading_ts) FROM {$wpdb->prefix}hc_energy_history" );
		// Go back 12 hours: the newest half-hours often arrive late or incomplete.
		$from = $latest ? $latest - 12 * HOUR_IN_SECONDS : $now - 7 * DAY_IN_SECONDS;
	}

	// Half-hour boundaries (UK offsets are whole multiples of 30 minutes).
	$from -= $from % 1800;
	$to    = $now - ( $now % 1800 );
	$chunk = 9 * DAY_IN_SECONDS; // Half-hourly requests are limited to about 10 days each.

	$written = 0;
	$failed  = [];
	$last_wp_error = null;

	for ( $start = $from; $start < $to; $start += $chunk ) {
		$end  = min( $start + $chunk, $to );
		$rows = hc_bright_fetch_readings( $resource, $start, $end );

		// A refused window is retried a day at a time, so one bad day cannot block the rest.
		if ( is_wp_error( $rows ) ) {
			$rows = [];
			for ( $day = $start; $day < $end; $day += DAY_IN_SECONDS ) {
				$part = hc_bright_fetch_readings( $resource, $day, min( $day + DAY_IN_SECONDS, $end ) );
				if ( is_wp_error( $part ) ) {
					$failed[]      = wp_date( 'j M', $day );
					$last_wp_error = $part;
					continue;
				}
				$rows = array_merge( $rows, $part );
			}
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row[0], $row[1] ) || ! is_numeric( $row[1] ) ) {
				continue;
			}

			$ts = (int) $row[0];
			if ( $ts > 100000000000 ) { // Milliseconds, just in case.
				$ts = (int) round( $ts / 1000 );
			}
			$kwh = (float) $row[1];

			// A zero in the last two hours almost always means "not arrived yet".
			if ( $kwh === 0.0 && $ts > $now - 2 * HOUR_IN_SECONDS ) {
				continue;
			}

			$wpdb->replace(
				"{$wpdb->prefix}hc_energy_history",
				[ 'reading_ts' => $ts, 'kwh' => $kwh ],
				[ '%d', '%f' ]
			);
			$written++;
		}
	}

	// Nothing stored and every day refused: report Bright's own message.
	if ( $failed && ! $written && $last_wp_error ) {
		update_option( 'hc_energy_last_error', $last_wp_error->get_error_message() . ' (' . current_time( 'mysql' ) . ')', false );
		return $last_wp_error;
	}

	update_option( 'hc_energy_last_sync', [ 'time' => $now, 'rows' => $written ], false );
	update_option( 'hc_energy_last_error', $failed ? 'Bright refused these days: ' . implode( ', ', array_unique( $failed ) ) . ' (' . current_time( 'mysql' ) . ')' : '', false );

	return $written;
}

// Hourly job
add_action( 'hc_energy_event', function () {
	hc_energy_sync();
} );

function hc_schedule_energy_cron() {
	if ( ! wp_next_scheduled( 'hc_energy_event' ) ) {
		wp_schedule_event( time() + 60, 'hourly', 'hc_energy_event' );
	}
}

function hc_clear_energy_cron() {
	$timestamp = wp_next_scheduled( 'hc_energy_event' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'hc_energy_event' );
	}
}

// ─── Data for the graphs ─────────────────────────────────────────────────────

/**
 * Site-time string ('Y-m-d H:i:s') to a Unix timestamp, honouring the site timezone.
 */
function hc_energy_site_time_to_ts( string $site_time ): int {
	try {
		return ( new DateTimeImmutable( $site_time, wp_timezone() ) )->getTimestamp();
	} catch ( Exception $e ) {
		return 0;
	}
}

/**
 * Average electricity power (kW) for each time on the heating graph's shared axis.
 * Returns null when there are no readings at all, so the graph skips the line.
 *
 * @param string[] $times  Site-time strings, as used by hc_get_rooms_graph_data().
 * @param int      $bucket Seconds per point on that graph, or 0 for raw poll times.
 * @return array<int,float|null>|null
 */
function hc_get_energy_kw_series( array $times, int $bucket ): ?array {
	global $wpdb;

	if ( empty( $times ) ) {
		return null;
	}

	$first = hc_energy_site_time_to_ts( $times[0] ) - 1800;
	$last  = hc_energy_site_time_to_ts( end( $times ) ) + max( $bucket, 1800 ) + 1800;

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT reading_ts, kwh FROM {$wpdb->prefix}hc_energy_history WHERE reading_ts >= %d AND reading_ts <= %d",
		$first,
		$last
	) );
	if ( empty( $rows ) ) {
		return null;
	}

	$by_ts = [];
	foreach ( $rows as $row ) {
		$by_ts[ (int) $row->reading_ts ] = (float) $row->kwh;
	}

	$out = [];
	foreach ( $times as $t ) {
		$ts = hc_energy_site_time_to_ts( $t );

		if ( $bucket >= 1800 ) {
			$start = (int) ceil( $ts / 1800 ) * 1800;
			$end   = $ts + $bucket;
		} else {
			$start = $ts - ( $ts % 1800 );
			$end   = $start + 1800;
		}

		$sum   = 0.0;
		$count = 0;
		for ( $j = $start; $j < $end; $j += 1800 ) {
			if ( isset( $by_ts[ $j ] ) ) {
				$sum += $by_ts[ $j ] * 2; // kWh in half an hour -> average kW.
				$count++;
			}
		}

		$out[] = $count ? round( $sum / $count, 3 ) : null;
	}

	return $out;
}

/**
 * kWh per bar for the [energy_graph] shortcode.
 *
 * @param string $timeframe '6h'|'24h'|'7d'|'30d'|'all'
 * @return array{heatPump:array,times:string[],kwh:float[],bucket:string,total:float,peak:float}
 */
function hc_get_energy_graph_data( string $timeframe = '7d' ): array {
	global $wpdb;

	$spans = [
		'6h'  => 6 * HOUR_IN_SECONDS,
		'24h' => DAY_IN_SECONDS,
		'7d'  => 7 * DAY_IN_SECONDS,
		'30d' => 30 * DAY_IN_SECONDS,
	];

	// Bar size: half hour, hour, or whole days (days follow the site timezone).
	$bar_size = [ '6h' => 1800, '24h' => 1800, '7d' => 3600, '30d' => 0, 'all' => 0 ];
	$size     = $bar_size[ $timeframe ] ?? 3600;

	if ( isset( $spans[ $timeframe ] ) ) {
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT reading_ts, kwh FROM {$wpdb->prefix}hc_energy_history WHERE reading_ts >= %d ORDER BY reading_ts ASC",
			time() - $spans[ $timeframe ]
		) );
	} else {
		$rows = $wpdb->get_results( "SELECT reading_ts, kwh FROM {$wpdb->prefix}hc_energy_history ORDER BY reading_ts ASC" );
	}

	$bars = [];
	foreach ( (array) $rows as $row ) {
		$ts = (int) $row->reading_ts;

		if ( $size ) {
			$key = wp_date( 'Y-m-d H:i:s', $ts - ( $ts % $size ) );
		} else {
			$key = wp_date( 'Y-m-d', $ts ) . ' 00:00:00';
		}
		$bars[ $key ] = ( $bars[ $key ] ?? 0 ) + (float) $row->kwh;
	}

	$kwh = array_map( function ( $v ) { return round( $v, 3 ); }, array_values( $bars ) );

	// Heat pump share, where the bars are whole days (Vaillant figures are daily).
	$heat_pump = [];
	if ( 0 === $size && $bars ) {
		$daily = hc_hp_get_daily( substr( (string) array_key_first( $bars ), 0, 10 ) );
		foreach ( array_keys( $bars ) as $key ) {
			$day         = $daily[ substr( $key, 0, 10 ) ] ?? null;
			$heat_pump[] = $day ? round( $day['heating'] + $day['hotwater'], 3 ) : null;
		}
	}

	return [
		'heatPump' => $heat_pump,
		'times'  => array_keys( $bars ),
		'kwh'    => $kwh,
		'bucket' => $size === 0 ? 'day' : ( $size === 1800 ? 'half-hour' : 'hour' ),
		'total'  => round( array_sum( $kwh ), 2 ),
		'peak'   => $kwh ? max( $kwh ) : 0,
	];
}

// ─── AJAX ────────────────────────────────────────────────────────────────────

add_action( 'wp_ajax_hc_get_energy_graph', 'hc_ajax_get_energy_graph' );
add_action( 'wp_ajax_hc_energy_sync_now',  'hc_ajax_energy_sync_now' );

function hc_ajax_get_energy_graph() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$timeframe = sanitize_text_field( wp_unslash( $_POST['timeframe'] ?? '7d' ) );
	if ( ! in_array( $timeframe, [ '6h', '24h', '7d', '30d', 'all' ], true ) ) {
		$timeframe = '7d';
	}

	wp_send_json_success( hc_get_energy_graph_data( $timeframe ) );
}

function hc_ajax_energy_sync_now() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$result = hc_energy_sync();
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message() );
	}
	wp_send_json_success( sprintf( '%d half-hours stored.', $result ) );
}

// ─── Shortcode [energy_graph] ────────────────────────────────────────────────

add_shortcode( 'energy_graph', 'hc_energy_graph_shortcode' );
add_action( 'wp_enqueue_scripts', 'hc_enqueue_energy_assets' );

function hc_enqueue_energy_assets() {
	global $post;
	if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'energy_graph' ) ) {
		// File time as the version, so a new upload is never served from a cached copy.
		$css_ver = (string) @filemtime( HC_PLUGIN_DIR . 'assets/css/graph.css' ) ?: HC_VERSION;
		$js_ver  = (string) @filemtime( HC_PLUGIN_DIR . 'assets/js/energy.js' ) ?: HC_VERSION;

		wp_enqueue_style( 'hc-graph', HC_PLUGIN_URL . 'assets/css/graph.css', [], $css_ver );
		wp_enqueue_script( 'chart-js', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js', [], '4.4.4', true );
		wp_enqueue_script( 'hc-energy', HC_PLUGIN_URL . 'assets/js/energy.js', [ 'chart-js' ], $js_ver, true );
		wp_localize_script( 'hc-energy', 'hcEnergy', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'hc_ajax' ),
		] );
	}
}

function hc_energy_graph_shortcode(): string {
	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( get_permalink() ) );
		exit;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return '<div class="hc-access-denied"><p>Access denied. This page is for administrators only.</p></div>';
	}

	ob_start();
	?>
	<div id="hc-energy" class="hc-gr">

		<div class="hc-gr-header">
			<h2 class="hc-gr-title">&#9889; Electricity Usage</h2>
			<div class="hc-gr-controls">
				<span id="hc-en-updated" class="hc-gr-updated"></span>
				<button id="hc-en-refresh" class="hc-gr-btn" type="button" title="Fetch the latest from Bright">&#8635; Refresh</button>
			</div>
		</div>

		<div class="hc-gr-toolbar">
			<div class="hc-gr-tfs">
				<span class="hc-gr-label">History:</span>
				<?php foreach ( [ '6h' => '6h', '24h' => '24h', '7d' => '7d', '30d' => '30d', 'all' => 'All' ] as $tf => $tf_label ) : ?>
				<button type="button" class="hc-gr-tf<?php echo $tf === '7d' ? ' hc-gr-tf-active' : ''; ?>"
						data-tf="<?php echo esc_attr( $tf ); ?>"><?php echo esc_html( $tf_label ); ?></button>
				<?php endforeach; ?>
			</div>
			<div id="hc-en-summary" class="hc-gr-label"></div>
		</div>

		<div class="hc-gr-chart-wrap">
			<canvas id="hc-en-chart" aria-label="Electricity usage"></canvas>
		</div>

		<p id="hc-en-empty" class="hc-gr-note" hidden>No electricity readings yet. Add your Bright login under Settings &rarr; Heating Controller &rarr; Electricity.</p>
		<p class="hc-gr-note">Bright data arrives with a delay of a few hours, and sometimes a day.</p>
	</div>
	<?php
	return ob_get_clean();
}
