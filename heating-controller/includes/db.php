<?php
/**
 * Database setup and query helpers.
 *
 * Table: {prefix}hc_rooms        — room definitions + device assignments
 * Table: {prefix}hc_history      — temperature / heating-state log (kept forever)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Create plugin tables on activation.
 */
function hc_create_tables() {
	global $wpdb;
	$charset_collate = $wpdb->get_charset_collate();

	$sql_rooms = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_rooms (
		id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
		name            VARCHAR(100) NOT NULL,
		sort_order      TINYINT UNSIGNED NOT NULL DEFAULT 0,
		thermo_device_id VARCHAR(50)  DEFAULT NULL COMMENT 'eWeLink device ID for temp sensor (THR316D)',
		valve_device_id  VARCHAR(50)  DEFAULT NULL COMMENT 'eWeLink device ID for radiator valve (TRVZB)',
		boiler_device_id VARCHAR(50)  DEFAULT NULL COMMENT 'eWeLink device ID for boiler switch (THR316D)',
		created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (id)
	) $charset_collate;";

	$sql_history = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}hc_history (
		id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		room_id         INT UNSIGNED NOT NULL,
		recorded_at     DATETIME NOT NULL,
		temperature     DECIMAL(5,2) DEFAULT NULL,
		target_temp     DECIMAL(4,1) DEFAULT NULL COMMENT 'Valve target temperature (C)',
		boiler_on       TINYINT(1)   DEFAULT NULL COMMENT '1=boiler on, 0=off, NULL=unknown',
		valve_open      TINYINT(1)   DEFAULT NULL COMMENT '1=valve open, 0=closed, NULL=unknown',
		PRIMARY KEY (id),
		KEY idx_room_time (room_id, recorded_at)
	) $charset_collate;";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql_rooms );
	dbDelta( $sql_history );

	update_option( 'hc_db_version', HC_VERSION );
}

// ─── Room CRUD ────────────────────────────────────────────────────────────────

/**
 * Get all rooms ordered by sort_order.
 *
 * @return array
 */
function hc_get_rooms() {
	global $wpdb;
	return $wpdb->get_results(
		"SELECT * FROM {$wpdb->prefix}hc_rooms ORDER BY sort_order ASC, id ASC"
	);
}

/**
 * Get a single room by ID.
 *
 * @param int $room_id
 * @return object|null
 */
function hc_get_room( $room_id ) {
	global $wpdb;
	return $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}hc_rooms WHERE id = %d",
			$room_id
		)
	);
}

/**
 * Insert a new room.
 *
 * @param array $data  Keys: name, sort_order, thermo_device_id, valve_device_id
 * @return int|false   New room ID or false on failure.
 */
function hc_insert_room( array $data ) {
	global $wpdb;
	$wpdb->insert(
		"{$wpdb->prefix}hc_rooms",
		[
			'name'             => sanitize_text_field( $data['name'] ?? '' ),
			'sort_order'       => intval( $data['sort_order'] ?? 0 ),
			'thermo_device_id' => sanitize_text_field( $data['thermo_device_id'] ?? '' ) ?: null,
			'valve_device_id'  => sanitize_text_field( $data['valve_device_id']  ?? '' ) ?: null,
		],
		[ '%s', '%d', '%s', '%s' ]
	);
	return $wpdb->insert_id ?: false;
}

/**
 * Update an existing room.
 *
 * @param int   $room_id
 * @param array $data
 * @return bool
 */
function hc_update_room( $room_id, array $data ) {
	global $wpdb;
	return (bool) $wpdb->update(
		"{$wpdb->prefix}hc_rooms",
		[
			'name'             => sanitize_text_field( $data['name'] ?? '' ),
			'sort_order'       => intval( $data['sort_order'] ?? 0 ),
			'thermo_device_id' => sanitize_text_field( $data['thermo_device_id'] ?? '' ) ?: null,
			'valve_device_id'  => sanitize_text_field( $data['valve_device_id']  ?? '' ) ?: null,
		],
		[ 'id' => intval( $room_id ) ],
		[ '%s', '%d', '%s', '%s' ],
		[ '%d' ]
	);
}

/**
 * Delete a room and its history.
 *
 * @param int $room_id
 */
function hc_delete_room( $room_id ) {
	global $wpdb;
	$room_id = intval( $room_id );
	$wpdb->delete( "{$wpdb->prefix}hc_rooms",   [ 'id'      => $room_id ], [ '%d' ] );
	$wpdb->delete( "{$wpdb->prefix}hc_history",  [ 'room_id' => $room_id ], [ '%d' ] );
}

// ─── History ──────────────────────────────────────────────────────────────────

/**
 * Insert a history record.
 *
 * @param int        $room_id
 * @param float|null $temperature
 * @param int|null   $boiler_on    1/0/null
 * @param int|null   $valve_open   1/0/null
 * @param float|null $target_temp  Valve target temperature in C
 * @param string|null $recorded_at Site-time timestamp; defaults to now. Pass one value per poll so rooms line up.
 */
function hc_insert_history( $room_id, $temperature, $boiler_on, $valve_open, $target_temp = null, $recorded_at = null ) {
	global $wpdb;
	$wpdb->insert(
		"{$wpdb->prefix}hc_history",
		[
			'room_id'     => intval( $room_id ),
			'recorded_at' => $recorded_at ?: current_time( 'mysql' ),
			'temperature' => ( $temperature !== null ) ? floatval( $temperature ) : null,
			'boiler_on'   => ( $boiler_on   !== null ) ? intval( $boiler_on )     : null,
			'valve_open'  => ( $valve_open  !== null ) ? intval( $valve_open )    : null,
			'target_temp' => ( $target_temp !== null ) ? floatval( $target_temp ) : null,
		],
		[ '%d', '%s', '%f', '%d', '%d', '%f' ]
	);
}

/**
 * Get history rows for a room within a timeframe.
 *
 * @param int    $room_id
 * @param string $timeframe  '6h'|'24h'|'7d'|'30d'|'all'
 * @return array
 */
function hc_get_room_history( $room_id, $timeframe = '24h' ) {
	global $wpdb;

	$room_id = intval( $room_id );
	$where   = '';

	switch ( $timeframe ) {
		case '6h':
			$where = "AND recorded_at >= DATE_SUB(NOW(), INTERVAL 6 HOUR)";
			break;
		case '24h':
			$where = "AND recorded_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)";
			break;
		case '7d':
			$where = "AND recorded_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
			break;
		case '30d':
			$where = "AND recorded_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
			break;
		case 'all':
		default:
			$where = '';
			break;
	}

	// For large timeframes, downsample to keep response lean
	$limit = '';
	if ( $timeframe === 'all' || $timeframe === '30d' ) {
		$limit = 'LIMIT 2000';
	}

	return $wpdb->get_results(
		$wpdb->prepare(
			"SELECT recorded_at, temperature, target_temp, boiler_on, valve_open
			 FROM {$wpdb->prefix}hc_history
			 WHERE room_id = %d $where
			 ORDER BY recorded_at ASC $limit",
			$room_id
		)
	);
}

/**
 * Get all rooms with their latest history entry merged in.
 *
 * @return array
 */
function hc_get_rooms_with_latest() {
	global $wpdb;

	$rooms = hc_get_rooms();
	if ( empty( $rooms ) ) {
		return [];
	}

	foreach ( $rooms as &$room ) {
		$latest = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT temperature, target_temp, boiler_on, valve_open, recorded_at
				 FROM {$wpdb->prefix}hc_history
				 WHERE room_id = %d
				 ORDER BY recorded_at DESC
				 LIMIT 1",
				$room->id
			)
		);
		$room->latest = $latest ?: null;
	}
	unset( $room );

	return $rooms;
}

// ─── Schema upgrades ──────────────────────────────────────────────────────────

add_action( 'plugins_loaded', 'hc_maybe_upgrade_db' );

/**
 * Bring an existing install's tables up to date after a plugin file upload
 * (activation hooks do not run when files are simply replaced).
 */
function hc_maybe_upgrade_db() {
	if ( get_option( 'hc_db_version' ) === HC_VERSION ) {
		return;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'hc_history';

	// Fresh install: the activation hook creates the tables.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		return;
	}

	// 1.1.0: target temperature per reading.
	$has_column = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'target_temp' ) );
	if ( ! $has_column ) {
		$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN target_temp DECIMAL(4,1) DEFAULT NULL AFTER temperature" );
		if ( $wpdb->last_error ) {
			return; // Try again on the next request rather than record a half-upgrade.
		}
	}

	// 1.2.0: hot water cylinder readings.
	hc_create_cylinder_table();

	// 1.4.0: outdoor temperature readings.
	hc_create_weather_table();

	// 1.5.0: electricity readings from Bright, fetched hourly.
	hc_create_energy_table();
	hc_schedule_energy_cron();

	update_option( 'hc_db_version', HC_VERSION );
}
