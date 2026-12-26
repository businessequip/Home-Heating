<?php
/**
 * WP Cron — scheduled polling of eWeLink devices.
 *
 * Hooks:
 *   hc_poll_event  — runs every N minutes (configurable via hc_poll_interval option, default 5)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Register a custom cron schedule
add_filter( 'cron_schedules', 'hc_add_cron_schedules' );

/**
 * Add a dynamic "every N minutes" schedule based on plugin settings.
 *
 * @param array $schedules
 * @return array
 */
function hc_add_cron_schedules( array $schedules ): array {
	$interval = hc_get_poll_interval_seconds();

	$schedules['hc_poll_interval'] = [
		'interval' => $interval,
		'display'  => sprintf(
			/* translators: %d = number of minutes */
			_n( 'Every %d minute', 'Every %d minutes', $interval / 60, 'heating-controller' ),
			$interval / 60
		),
	];

	return $schedules;
}

/**
 * Return poll interval in seconds.
 *
 * @return int
 */
function hc_get_poll_interval_seconds(): int {
	$minutes = intval( get_option( 'hc_poll_interval', 5 ) );
	$minutes = max( 1, min( 60, $minutes ) ); // clamp 1–60
	return $minutes * 60;
}

/**
 * Schedule the cron event on plugin activation.
 */
function hc_schedule_cron() {
	if ( ! wp_next_scheduled( 'hc_poll_event' ) ) {
		wp_schedule_event( time(), 'hc_poll_interval', 'hc_poll_event' );
	}
}

/**
 * Clear the cron event on plugin deactivation.
 */
function hc_clear_cron() {
	$timestamp = wp_next_scheduled( 'hc_poll_event' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'hc_poll_event' );
	}
}

/**
 * Reschedule cron when poll interval changes in settings.
 */
function hc_reschedule_cron() {
	hc_clear_cron();
	hc_schedule_cron();
}

/**
 * Put back any scheduled job that has gone missing.
 *
 * Activation hooks only run once, so without this a dropped event stays dropped.
 */
function hc_ensure_cron() {
	hc_schedule_cron();
	hc_schedule_energy_cron();
}
add_action( 'init', 'hc_ensure_cron' );

/**
 * Cron wrapper: poll, and record when the job ran and what happened.
 *
 * The start time is saved first, so a run that dies part way through
 * (timeout or fatal error) shows as started but not finished.
 */
function hc_run_cron_poll() {
	$run = [
		'started'  => time(),
		'finished' => 0,
		'message'  => '',
	];
	update_option( 'hc_last_cron_run', $run, false );

	$result = hc_poll_devices();

	$run['finished'] = time();
	$run['message']  = $result['message'];
	update_option( 'hc_last_cron_run', $run, false );
}
add_action( 'hc_poll_event', 'hc_run_cron_poll' );

/**
 * Main polling function — fetches device states and stores history.
 *
 * Called by WP Cron and also directly via "Refresh Now" AJAX.
 */
function hc_poll_devices() {
	$result = [ 'ok' => false, 'message' => '', 'raw' => [] ];

	$now     = current_time( 'mysql' ); // One timestamp for the whole poll.
	$weather = hc_record_outdoor_temperature( $now );

	$rooms        = hc_get_rooms();
	$cylinder_ids = hc_cylinder_device_ids();
	if ( empty( $rooms ) && empty( $cylinder_ids ) ) {
		$result['message'] = 'No rooms or cylinder thermometers are set up yet.';
		return $result;
	}

	// Collect all unique device IDs across rooms
	$device_ids = [];
	foreach ( $rooms as $room ) {
		if ( ! empty( $room->thermo_device_id ) ) {
			$device_ids[] = $room->thermo_device_id;
		}
		if ( ! empty( $room->valve_device_id ) ) {
			$device_ids[] = $room->valve_device_id;
		}
	}

	$device_ids = array_unique( array_filter( array_merge( $device_ids, $cylinder_ids ) ) );
	if ( empty( $device_ids ) ) {
		$result['message'] = 'No devices are assigned to any room.';
		return $result;
	}

	$api    = new HC_EWeLink_API();
	$states = $api->get_device_states( $device_ids );

	$result['raw'] = $api->last_raw;

	if ( empty( $states ) ) {
		$msg = $api->last_error ?: 'No device states returned.';
		update_option( 'hc_last_poll_error', $msg . ' (' . current_time( 'mysql' ) . ')' );
		$result['message'] = $msg;
		return $result;
	}

	update_option( 'hc_last_poll_time',  current_time( 'mysql' ) );
	update_option( 'hc_last_poll_error', '' );

	$stored  = 0;
	$skipped = [];

	foreach ( $rooms as $room ) {
		$temperature = null;
		$valve_open  = null;
		$target_temp = null;

		// Temperature: prefer the temperature sensor, fall back to the radiator valve (TRVZB)
		$thermo_id = $room->thermo_device_id ?: $room->valve_device_id;
		if ( $thermo_id && isset( $states[ $thermo_id ] ) ) {
			$temperature = $states[ $thermo_id ]['temperature'];
		}

		// Valve state: valve_device_id (TRVZB)
		if ( ! empty( $room->valve_device_id ) && isset( $states[ $room->valve_device_id ] ) ) {
			$valve_open = $states[ $room->valve_device_id ]['valve_open'];
			$valve_open = ( $valve_open !== null ) ? (int) $valve_open : null;

			// Target temperature set on the valve
			$target_temp = $states[ $room->valve_device_id ]['target_temp'] ?? null;
		}

		// Only store if we got at least one value
		if ( $temperature !== null || $valve_open !== null || $target_temp !== null ) {
			hc_insert_history( $room->id, $temperature, null, $valve_open, $target_temp, $now );
			$stored++;
		} else {
			$skipped[] = $room->name;
		}
	}

	// Hot water cylinder: top / middle / bottom thermometers
	$cylinder_stored = false;
	if ( $cylinder_ids ) {
		$cyl_temps = [];
		foreach ( hc_get_cylinder_settings() as $key => $cfg ) {
			$id               = $cfg['device'];
			$cyl_temps[ $key ] = ( $id !== '' && isset( $states[ $id ] ) ) ? $states[ $id ]['temperature'] : null;
		}
		if ( count( array_filter( $cyl_temps, function ( $t ) { return $t !== null; } ) ) > 0 ) {
			hc_insert_cylinder_reading( $cyl_temps, $now );
			$cylinder_stored = true;
		}
	}

	$result['ok']      = $stored > 0 || $cylinder_stored;
	$result['message'] = sprintf( 'Stored readings for %d room(s).', $stored ) . $weather;
	if ( $cylinder_ids ) {
		$result['message'] .= $cylinder_stored ? ' Cylinder reading stored.' : ' No usable cylinder temperatures found.';
	}
	if ( $skipped ) {
		$result['message'] .= ' No usable values found for: ' . implode( ', ', $skipped ) . ' (see the device data below).';
	}

	return $result;
}
