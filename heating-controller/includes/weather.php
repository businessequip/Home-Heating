<?php
/**
 * Outdoor temperature from the Met Office Weather DataHub (Site Specific, Global Spot).
 *
 * Table: {prefix}hc_weather_history — outdoor temperature log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HC_WEATHER_DEFAULT_LAT = 52.61;
const HC_WEATHER_DEFAULT_LON = 1.24;

function hc_create_weather_table() {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();

	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_weather_history (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			recorded_at   DATETIME NOT NULL,
			temperature   DECIMAL(5,2) NOT NULL,
			PRIMARY KEY (id),
			KEY idx_time (recorded_at)
		) $charset_collate"
	);
}

/**
 * Hourly forecast rows. Cached for 30 minutes (about 48 calls a day; the free plan allows 360).
 * Failures are cached for 10 minutes so a bad key can't use up the allowance.
 *
 * @return array|WP_Error
 */
function hc_get_weather_series() {
	$key = trim( (string) get_option( 'hc_metoffice_api_key', '' ) );
	$lat = (float) get_option( 'hc_weather_lat', HC_WEATHER_DEFAULT_LAT );
	$lon = (float) get_option( 'hc_weather_lon', HC_WEATHER_DEFAULT_LON );

	if ( $key === '' ) {
		return new WP_Error( 'hc_no_key', 'No Met Office API key has been set.' );
	}

	// Changing the key or location gives a new cache entry straight away.
	$cache_key = 'hc_weather_' . md5( $key . '|' . $lat . '|' . $lon );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	if ( is_string( $cached ) && $cached !== '' ) {
		return new WP_Error( 'hc_weather', $cached );
	}

	$url = add_query_arg(
		[ 'latitude' => $lat, 'longitude' => $lon ],
		'https://data.hub.api.metoffice.gov.uk/sitespecific/v0/point/hourly'
	);

	$response = wp_remote_get( $url, [
		'headers' => [ 'apikey' => $key, 'Accept' => 'application/json' ],
		'timeout' => 15,
	] );

	$error  = '';
	$series = [];

	if ( is_wp_error( $response ) ) {
		$error = $response->get_error_message();
	} else {
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			$error = 'Met Office returned HTTP ' . $code . '.';
		} else {
			$series = $data['features'][0]['properties']['timeSeries'] ?? [];
			if ( empty( $series ) ) {
				$error = 'Met Office reply contained no forecast data.';
			}
		}
	}

	if ( $error !== '' ) {
		set_transient( $cache_key, $error, 10 * MINUTE_IN_SECONDS );
		return new WP_Error( 'hc_weather', $error );
	}

	set_transient( $cache_key, $series, 30 * MINUTE_IN_SECONDS );
	return $series;
}

/**
 * Temperature for the forecast hour nearest to now.
 *
 * @return float|WP_Error
 */
function hc_get_outdoor_temperature() {
	$series = hc_get_weather_series();
	if ( is_wp_error( $series ) ) {
		return $series;
	}

	$best = null;
	$gap  = 2 * HOUR_IN_SECONDS; // Ignore anything further from now than this.

	foreach ( $series as $row ) {
		if ( ! isset( $row['time'], $row['screenTemperature'] ) ) {
			continue;
		}
		$diff = abs( time() - strtotime( $row['time'] ) );
		if ( $diff <= $gap ) {
			$gap  = $diff;
			$best = (float) $row['screenTemperature'];
		}
	}

	return $best ?? new WP_Error( 'hc_weather', 'No current temperature in the Met Office reply.' );
}

/**
 * Save the outdoor temperature for this poll. Does nothing without an API key.
 *
 * @param string $recorded_at Site-time timestamp shared with the room readings.
 * @return string Short status for the "Refresh Now" message.
 */
function hc_record_outdoor_temperature( string $recorded_at ): string {
	global $wpdb;

	if ( trim( (string) get_option( 'hc_metoffice_api_key', '' ) ) === '' ) {
		return '';
	}

	$temp = hc_get_outdoor_temperature();

	if ( is_wp_error( $temp ) ) {
		update_option( 'hc_last_weather_error', $temp->get_error_message() . ' (' . current_time( 'mysql' ) . ')' );
		return ' Outdoor temperature failed: ' . $temp->get_error_message();
	}

	update_option( 'hc_last_weather_error', '' );
	$wpdb->insert(
		"{$wpdb->prefix}hc_weather_history",
		[ 'recorded_at' => $recorded_at, 'temperature' => $temp ],
		[ '%s', '%f' ]
	);

	return sprintf( ' Outdoor %.1f C stored.', $temp );
}
