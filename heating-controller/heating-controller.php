<?php
/**
 * Plugin Name: Home Heating Controller
 * Plugin URI:  https://businessequip.co.uk
 * Description: Monitor and control your home heating via eWeLink Cloud. Supports Sonoff TRVZB, ZBBridge-P and THR316D devices.
 * Version:     1.6.0
 * Author:      Jim Drew
 * Author URI:  https://businessequip.co.uk
 * License:     GPL-2.0+
 * Text Domain: heating-controller
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants
define( 'HC_VERSION',     '1.6.0' );
define( 'HC_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'HC_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'HC_PLUGIN_FILE', __FILE__ );

// Load includes
require_once HC_PLUGIN_DIR . 'includes/db.php';
require_once HC_PLUGIN_DIR . 'includes/api.php';
require_once HC_PLUGIN_DIR . 'includes/cylinder.php';
require_once HC_PLUGIN_DIR . 'includes/graph.php';
require_once HC_PLUGIN_DIR . 'includes/weather.php';
require_once HC_PLUGIN_DIR . 'includes/energy.php';
require_once HC_PLUGIN_DIR . 'includes/heatpump.php';
require_once HC_PLUGIN_DIR . 'includes/cron.php';
require_once HC_PLUGIN_DIR . 'admin/settings.php';
require_once HC_PLUGIN_DIR . 'public/dashboard.php';

// Activation / deactivation
register_activation_hook( __FILE__, 'hc_activate' );
register_deactivation_hook( __FILE__, 'hc_deactivate' );

/**
 * Plugin activation: create DB tables, schedule cron.
 */
function hc_activate() {
	hc_create_tables();
	hc_create_cylinder_table();
	hc_create_weather_table();
	hc_create_energy_table();
	hc_schedule_cron();
	hc_schedule_energy_cron();
}

/**
 * Plugin deactivation: clear cron.
 */
function hc_deactivate() {
	hc_clear_cron();
	hc_clear_energy_cron();
}

// Admin menu
add_action( 'admin_menu', 'hc_admin_menu' );

/**
 * Register admin settings page.
 */
function hc_admin_menu() {
	add_options_page(
		__( 'Heating Controller', 'heating-controller' ),
		__( 'Heating Controller', 'heating-controller' ),
		'manage_options',
		'heating-controller',
		'hc_settings_page'
	);
}

// Register shortcode [heating_dashboard]
add_shortcode( 'heating_dashboard', 'hc_dashboard_shortcode' );

// Enqueue front-end assets only on pages containing our shortcode
add_action( 'wp_enqueue_scripts', 'hc_enqueue_assets' );

/**
 * Enqueue dashboard assets.
 */
function hc_enqueue_assets() {
	global $post;
	if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'heating_dashboard' ) ) {
		wp_enqueue_style(
			'hc-dashboard',
			HC_PLUGIN_URL . 'assets/css/dashboard.css',
			[],
			HC_VERSION
		);
		wp_enqueue_script(
			'chart-js',
			'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js',
			[],
			'4.4.4',
			true
		);
		wp_enqueue_script(
			'hc-dashboard',
			HC_PLUGIN_URL . 'assets/js/dashboard.js',
			[ 'chart-js' ],
			HC_VERSION,
			true
		);
		wp_localize_script( 'hc-dashboard', 'hcData', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'hc_ajax' ),
		] );
	}
}

/**
 * Enqueue the hot water cylinder assets (shortcode [hot_water_cylinder]).
 */
add_action( 'wp_enqueue_scripts', 'hc_enqueue_cylinder_assets' );

function hc_enqueue_cylinder_assets() {
	global $post;
	if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'hot_water_cylinder' ) ) {
		// File time as the version, so a new upload is never served from a cached copy.
		$css_ver = (string) @filemtime( HC_PLUGIN_DIR . 'assets/css/cylinder.css' ) ?: HC_VERSION;
		$js_ver  = (string) @filemtime( HC_PLUGIN_DIR . 'assets/js/cylinder.js' ) ?: HC_VERSION;
		wp_enqueue_style( 'hc-cylinder', HC_PLUGIN_URL . 'assets/css/cylinder.css', [], $css_ver );
		wp_enqueue_script( 'chart-js', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js', [], '4.4.4', true );
		wp_enqueue_script( 'hc-cylinder', HC_PLUGIN_URL . 'assets/js/cylinder.js', [ 'chart-js' ], $js_ver, true );
		wp_localize_script( 'hc-cylinder', 'hcCylinder', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'hc_ajax' ),
		] );
	}
}

/**
 * Enqueue the room temperatures graph assets (shortcode [heating_graph]).
 */
add_action( 'wp_enqueue_scripts', 'hc_enqueue_graph_assets' );

function hc_enqueue_graph_assets() {
	global $post;
	if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'heating_graph' ) ) {
		// File time as the version, so a new upload is never served from a cached copy.
		$css_ver = (string) @filemtime( HC_PLUGIN_DIR . 'assets/css/graph.css' ) ?: HC_VERSION;
		$js_ver  = (string) @filemtime( HC_PLUGIN_DIR . 'assets/js/graph.js' ) ?: HC_VERSION;

		wp_enqueue_style( 'hc-graph', HC_PLUGIN_URL . 'assets/css/graph.css', [], $css_ver );
		wp_enqueue_script( 'chart-js', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js', [], '4.4.4', true );
		wp_enqueue_script( 'hc-graph', HC_PLUGIN_URL . 'assets/js/graph.js', [ 'chart-js' ], $js_ver, true );
		wp_localize_script( 'hc-graph', 'hcGraph', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'hc_ajax' ),
		] );
	}
}

// AJAX handlers (logged-in only, admin only)
add_action( 'wp_ajax_hc_get_dashboard_data',   'hc_ajax_get_dashboard_data' );
add_action( 'wp_ajax_hc_get_history',           'hc_ajax_get_history' );
add_action( 'wp_ajax_hc_refresh_now',           'hc_ajax_refresh_now' );
add_action( 'wp_ajax_hc_get_ewelink_devices',   'hc_ajax_get_ewelink_devices' );

/**
 * AJAX: return current dashboard data for all rooms.
 */
function hc_ajax_get_dashboard_data() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$rooms = hc_get_rooms_with_latest();
	wp_send_json_success( $rooms );
}

/**
 * AJAX: return temperature/heating history for a room.
 */
function hc_ajax_get_history() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$room_id  = intval( $_POST['room_id'] ?? 0 );
	$timeframe = sanitize_text_field( $_POST['timeframe'] ?? '24h' );

	if ( ! $room_id ) {
		wp_send_json_error( 'Invalid room.' );
	}

	$data = hc_get_room_history( $room_id, $timeframe );
	wp_send_json_success( $data );
}

/**
 * AJAX: trigger an immediate poll.
 */
function hc_ajax_refresh_now() {
	hc_verify_ajax_nonce();
	hc_require_admin();
	$result = hc_poll_devices();
	wp_send_json_success( $result );
}

/**
 * AJAX: list devices from eWeLink for device-assignment dropdowns.
 */
function hc_ajax_get_ewelink_devices() {
	hc_verify_ajax_nonce();
	hc_require_admin();

	$api     = new HC_EWeLink_API();
	$devices = $api->get_devices();

	if ( is_wp_error( $devices ) ) {
		wp_send_json_error( $devices->get_error_message() );
	}

	wp_send_json_success( $devices );
}


// ─── eWeLink OAuth callback endpoint ─────────────────────────────────────────

/**
 * Register /ewelink-callback rewrite rule on activation and init.
 */
function hc_register_rewrite_rule() {
	add_rewrite_rule( '^ewelink-callback/?$', 'index.php?hc_ewelink_callback=1', 'top' );
}
add_action( 'init', 'hc_register_rewrite_rule' );

/**
 * Register the query var so WordPress passes it through.
 */
add_filter( 'query_vars', function( $vars ) {
	$vars[] = 'hc_ewelink_callback';
	return $vars;
} );

/**
 * Handle the OAuth callback at /ewelink-callback.
 * Processes the code/state from eWeLink, saves tokens, redirects to settings.
 */
add_action( 'template_redirect', 'hc_handle_ewelink_callback' );

function hc_handle_ewelink_callback() {
	if ( ! get_query_var( 'hc_ewelink_callback' ) ) {
		return;
	}

	// Must be a logged-in admin
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied. You must be logged in as an administrator.' );
	}

	$code  = sanitize_text_field( $_GET['code']  ?? '' );
	$state = sanitize_text_field( $_GET['state'] ?? '' );

	if ( empty( $code ) ) {
		$msg = 'eWeLink returned no authorisation code.';
		set_transient( 'hc_oauth_error', $msg, 60 );
		wp_redirect( admin_url( 'options-general.php?page=heating-controller&tab=connection' ) );
		exit;
	}

	$api    = new HC_EWeLink_API();
	$result = $api->handle_oauth_callback( $code, $state );

	if ( is_wp_error( $result ) ) {
		set_transient( 'hc_oauth_error', $result->get_error_message(), 60 );
		wp_redirect( admin_url( 'options-general.php?page=heating-controller&tab=connection&hc_oauth=error' ) );
	} else {
		wp_redirect( admin_url( 'options-general.php?page=heating-controller&tab=connection&hc_oauth=success' ) );
	}
	exit;
}

// ─── Helpers ─────────────────────────────────────────────────────────────────

/**
 * Verify AJAX nonce or die.
 */
function hc_verify_ajax_nonce() {
	if ( ! check_ajax_referer( 'hc_ajax', 'nonce', false ) ) {
		wp_send_json_error( 'Security check failed.', 403 );
	}
}

/**
 * Require current user to be WP admin or send 403.
 */
function hc_require_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Access denied.', 403 );
	}
}
