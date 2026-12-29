<?php
/**
 * Admin settings page — Heating Controller.
 *
 * Tabs:
 *   Connection  — eWeLink OAuth2 (App ID, Secret, Connect button)
 *   Rooms       — add/edit/delete rooms, assign devices
 *   Hot Water Cylinder — choose the top/middle/bottom thermometers
 *   Outdoor Weather — Met Office API key and location
 *   Electricity — Bright login, test connection, backfill
 *   Heat Pump   — upload myVAILLANT CSV exports
 *   Advanced    — poll interval, etc.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Handle settings form submissions
add_action( 'admin_init', 'hc_register_settings' );

/**
 * Register settings with WP Settings API.
 */
function hc_register_settings() {
	register_setting( 'hc_settings_connection', 'hc_ewelink_app_id',     [ 'sanitize_callback' => 'sanitize_text_field' ] );
	register_setting( 'hc_settings_connection', 'hc_ewelink_app_secret', [ 'sanitize_callback' => 'sanitize_text_field' ] );
	register_setting( 'hc_settings_connection', 'hc_ewelink_region',     [ 'sanitize_callback' => 'sanitize_text_field' ] );

	register_setting( 'hc_settings_weather', 'hc_metoffice_api_key', [ 'sanitize_callback' => 'sanitize_text_field' ] );
	register_setting( 'hc_settings_weather', 'hc_weather_lat', [
		'sanitize_callback' => function( $val ) {
			return is_numeric( $val ) ? max( -90, min( 90, (float) $val ) ) : HC_WEATHER_DEFAULT_LAT;
		},
	] );
	register_setting( 'hc_settings_weather', 'hc_weather_lon', [
		'sanitize_callback' => function( $val ) {
			return is_numeric( $val ) ? max( -180, min( 180, (float) $val ) ) : HC_WEATHER_DEFAULT_LON;
		},
	] );

	register_setting( 'hc_settings_advanced', 'hc_poll_interval', [
		'sanitize_callback' => function( $val ) {
			$val = intval( $val );
			$val = max( 1, min( 60, $val ) );
			// Reschedule cron when interval changes
			hc_reschedule_cron();
			return $val;
		},
	] );

	register_setting( 'hc_settings_advanced', 'hc_dashboard_page_id', [ 'sanitize_callback' => 'intval' ] );
}

/**
 * Handle room CRUD form submissions (not via Settings API — direct POST).
 */
add_action( 'admin_post_hc_save_room', 'hc_handle_save_room' );
add_action( 'admin_post_hc_delete_room', 'hc_handle_delete_room' );
add_action( 'admin_post_hc_energy_action', 'hc_handle_energy_action' );

function hc_handle_save_room() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied.' );
	}
	check_admin_referer( 'hc_save_room' );

	$room_id = intval( $_POST['room_id'] ?? 0 );
	$data    = [
		'name'             => sanitize_text_field( $_POST['room_name']         ?? '' ),
		'sort_order'       => intval( $_POST['sort_order']                     ?? 0 ),
		'thermo_device_id' => sanitize_text_field( $_POST['thermo_device_id'] ?? '' ),
		'valve_device_id'  => sanitize_text_field( $_POST['valve_device_id']  ?? '' ),
	];

	if ( empty( $data['name'] ) ) {
		wp_redirect( add_query_arg( [ 'page' => 'heating-controller', 'tab' => 'rooms', 'hc_error' => 'name_required' ], admin_url( 'options-general.php' ) ) );
		exit;
	}

	if ( $room_id ) {
		hc_update_room( $room_id, $data );
	} else {
		hc_insert_room( $data );
	}

	wp_redirect( add_query_arg( [ 'page' => 'heating-controller', 'tab' => 'rooms', 'hc_saved' => '1' ], admin_url( 'options-general.php' ) ) );
	exit;
}

function hc_handle_delete_room() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied.' );
	}
	check_admin_referer( 'hc_delete_room' );

	$room_id = intval( $_POST['room_id'] ?? 0 );
	if ( $room_id ) {
		hc_delete_room( $room_id );
	}

	wp_redirect( add_query_arg( [ 'page' => 'heating-controller', 'tab' => 'rooms', 'hc_deleted' => '1' ], admin_url( 'options-general.php' ) ) );
	exit;
}

/**
 * Save the Bright login, then optionally test the connection or backfill history.
 */
function hc_handle_energy_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Access denied.' );
	}
	check_admin_referer( 'hc_energy_action' );

	$old_user = (string) get_option( 'hc_bright_username', '' );
	$new_user = sanitize_text_field( wp_unslash( $_POST['hc_bright_username'] ?? '' ) );
	update_option( 'hc_bright_username', $new_user, false );

	// A blank password field keeps the saved one.
	$password = (string) wp_unslash( $_POST['hc_bright_password'] ?? '' );
	if ( $password !== '' ) {
		update_option( 'hc_bright_password', hc_energy_encrypt( $password ), false );
	}

	// New credentials: forget the old token, and the meter if the account changed.
	delete_transient( 'hc_bright_token' );
	if ( $password !== '' || $new_user !== $old_user ) {
		delete_option( 'hc_bright_resource_id' );
	}

	$do  = sanitize_key( $_POST['hc_do'] ?? 'save' );
	$msg = 'Saved.';
	$ok  = true;

	if ( $do === 'test' ) {
		$res = hc_bright_discover_resource();
		$ok  = ! is_wp_error( $res );
		$msg = $ok ? 'Connected to Bright. Electricity meter found.' : 'Test failed: ' . $res->get_error_message();
	} elseif ( $do === 'backfill' ) {
		$days = in_array( intval( $_POST['hc_backfill_days'] ?? 30 ), [ 7, 30, 90 ], true ) ? intval( $_POST['hc_backfill_days'] ) : 30;
		$res  = hc_energy_sync( $days );
		$ok   = ! is_wp_error( $res );
		$msg  = $ok ? sprintf( 'Fetched %d half-hours from the last %d days.', $res, $days ) : 'Fetch failed: ' . $res->get_error_message();
	}

	set_transient( 'hc_energy_notice', [ 'ok' => $ok, 'msg' => $msg ], 60 );
	wp_safe_redirect( admin_url( 'options-general.php?page=heating-controller&tab=energy' ) );
	exit;
}

/**
 * Render the settings page.
 */
function hc_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$active_tab = sanitize_text_field( $_GET['tab'] ?? 'connection' );
	$edit_room  = isset( $_GET['edit_room'] ) ? hc_get_room( intval( $_GET['edit_room'] ) ) : null;

	// Show OAuth result notices from the /ewelink-callback redirect
	if ( isset( $_GET['hc_oauth'] ) ) {
		if ( $_GET['hc_oauth'] === 'success' ) {
			echo '<div class="notice notice-success is-dismissible"><p>Connected to eWeLink successfully!</p></div>';
		} elseif ( $_GET['hc_oauth'] === 'error' ) {
			$err = get_transient( 'hc_oauth_error' );
			$msg = $err ?: 'OAuth authorisation failed. Please try again.';
			delete_transient( 'hc_oauth_error' );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	if ( isset( $_GET['hc_saved'] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>Room saved.</p></div>';
	}
	if ( isset( $_GET['hc_deleted'] ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>Room deleted.</p></div>';
	}
	if ( isset( $_GET['hc_error'] ) && $_GET['hc_error'] === 'name_required' ) {
		echo '<div class="notice notice-error is-dismissible"><p>Room name is required.</p></div>';
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Heating Controller', 'heating-controller' ); ?></h1>

		<nav class="nav-tab-wrapper">
			<?php
			$tabs = [
				'connection' => 'eWeLink Connection',
				'rooms'      => 'Rooms & Devices',
				'cylinder'   => 'Hot Water Cylinder',
				'weather'    => 'Outdoor Weather',
				'energy'     => 'Electricity',
				'heatpump'   => 'Heat Pump',
				'advanced'   => 'Advanced',
			];
			foreach ( $tabs as $slug => $label ) {
				$class = ( $active_tab === $slug ) ? 'nav-tab nav-tab-active' : 'nav-tab';
				$url   = admin_url( 'options-general.php?page=heating-controller&tab=' . $slug );
				echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
			}
			?>
		</nav>

		<div class="tab-content" style="padding-top:20px;">
			<?php
			switch ( $active_tab ) {
				case 'connection':
					hc_render_connection_tab();
					break;
				case 'rooms':
					hc_render_rooms_tab( $edit_room );
					break;
				case 'cylinder':
					hc_render_cylinder_tab();
					break;
				case 'weather':
					hc_render_weather_tab();
					break;
				case 'energy':
					hc_render_energy_tab();
					break;
				case 'heatpump':
					hc_render_heatpump_tab();
					break;
				case 'advanced':
					hc_render_advanced_tab();
					break;
			}
			?>
		</div>
	</div>
	<?php
}

// ─── Tab renderers ────────────────────────────────────────────────────────────

function hc_render_connection_tab() {
	$connected     = ! empty( get_option( 'hc_ewelink_access_token', '' ) );
	$expiry        = (int) get_option( 'hc_ewelink_token_expiry', 0 );
	$last_poll     = get_option( 'hc_last_poll_time', '' );
	$last_error    = get_option( 'hc_last_poll_error', '' );
	$region        = get_option( 'hc_ewelink_region', 'eu' );

	settings_errors( 'hc_messages' );
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'hc_settings_connection' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="hc_ewelink_app_id"><?php esc_html_e( 'App ID', 'heating-controller' ); ?></label></th>
				<td>
					<input type="text" id="hc_ewelink_app_id" name="hc_ewelink_app_id"
						value="<?php echo esc_attr( get_option( 'hc_ewelink_app_id', '' ) ); ?>"
						class="regular-text" placeholder="From dev.ewelink.cc" />
					<p class="description">Create a developer account at <a href="https://dev.ewelink.cc" target="_blank">dev.ewelink.cc</a> to get your App ID and Secret.</p>
				</td>
			</tr>
			<tr>
				<th><label for="hc_ewelink_app_secret"><?php esc_html_e( 'App Secret', 'heating-controller' ); ?></label></th>
				<td>
					<input type="password" id="hc_ewelink_app_secret" name="hc_ewelink_app_secret"
						value="<?php echo esc_attr( get_option( 'hc_ewelink_app_secret', '' ) ); ?>"
						class="regular-text" />
				</td>
			</tr>
			<tr>
				<th><label for="hc_ewelink_region"><?php esc_html_e( 'Region', 'heating-controller' ); ?></label></th>
				<td>
					<select id="hc_ewelink_region" name="hc_ewelink_region">
						<option value="eu" <?php selected( $region, 'eu' ); ?>>Europe (EU)</option>
						<option value="us" <?php selected( $region, 'us' ); ?>>Americas (US)</option>
						<option value="as" <?php selected( $region, 'as' ); ?>>Asia (AS)</option>
					</select>
					<p class="description">Select the region where your eWeLink account is registered. UK users: <strong>Europe</strong>.</p>
				</td>
			</tr>
		</table>

		<?php submit_button( 'Save Credentials' ); ?>
	</form>

	<hr />

	<h2>eWeLink Connection Status</h2>
	<table class="form-table">
		<tr>
			<th>Status</th>
			<td>
				<?php if ( $connected ) : ?>
					<span style="color:#0a7a0a;font-weight:600;">&#10003; Connected</span>
					<?php if ( $expiry ) : ?>
						&mdash; token expires <?php echo esc_html( date( 'j M Y H:i', $expiry ) ); ?>
					<?php endif; ?>
				<?php else : ?>
					<span style="color:#a00;font-weight:600;">&#10007; Not connected</span>
				<?php endif; ?>
			</td>
		</tr>
		<?php if ( $last_poll ) : ?>
		<tr>
			<th>Last successful poll</th>
			<td><?php echo esc_html( $last_poll ); ?></td>
		</tr>
		<?php endif; ?>
		<?php if ( $last_error ) : ?>
		<tr>
			<th>Last poll error</th>
			<td style="color:#a00;"><?php echo esc_html( $last_error ); ?></td>
		</tr>
		<?php endif; ?>
	</table>

	<?php
	// Connect button — only show if credentials are entered
	$app_id     = get_option( 'hc_ewelink_app_id', '' );
	$app_secret = get_option( 'hc_ewelink_app_secret', '' );

	if ( $app_id && $app_secret ) :
		$api      = new HC_EWeLink_API();
		$auth_url = $api->get_auth_url();

		if ( ! is_wp_error( $auth_url ) ) :
			?>
			<p>
				<a href="<?php echo esc_url( $auth_url ); ?>" class="button button-primary button-large">
					<?php echo $connected ? '&#8635; Reconnect to eWeLink' : '&#128279; Connect to eWeLink'; ?>
				</a>
				<?php if ( $connected ) : ?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=heating-controller&hc_disconnect=1&_wpnonce=' . wp_create_nonce( 'hc_disconnect' ) ) ); ?>"
				   class="button" style="margin-left:8px;"
				   onclick="return confirm('Disconnect from eWeLink?');">
					Disconnect
				</a>
				<?php endif; ?>
			</p>
		<?php
		endif;
	else :
		echo '<p class="description">Save your App ID and App Secret above, then the Connect button will appear.</p>';
	endif;

	// Handle disconnect
	if ( isset( $_GET['hc_disconnect'] ) && check_admin_referer( 'hc_disconnect' ) ) {
		delete_option( 'hc_ewelink_access_token' );
		delete_option( 'hc_ewelink_refresh_token' );
		delete_option( 'hc_ewelink_token_expiry' );
		echo '<div class="notice notice-success is-dismissible"><p>Disconnected from eWeLink.</p></div>';
	}
}

function hc_render_rooms_tab( $edit_room = null ) {
	$rooms = hc_get_rooms();

	// Fetch eWeLink devices for dropdowns (if connected)
	$ew_devices   = [];
	$connected    = ! empty( get_option( 'hc_ewelink_access_token', '' ) );
	if ( $connected ) {
		$api     = new HC_EWeLink_API();
		$fetched = $api->get_devices();
		if ( ! is_wp_error( $fetched ) ) {
			$ew_devices = $fetched;
		}
	}

	// Room list
	echo '<h2>Your Rooms</h2>';
	if ( empty( $rooms ) ) {
		echo '<p>No rooms yet. Add one below.</p>';
	} else {
		echo '<table class="widefat striped">';
		echo '<thead><tr><th>#</th><th>Room</th><th>Temp sensor</th><th>Valve device</th><th>Actions</th></tr></thead>';
		echo '<tbody>';
		foreach ( $rooms as $room ) {
			$edit_url   = admin_url( 'options-general.php?page=heating-controller&tab=rooms&edit_room=' . $room->id );
			echo '<tr>';
			echo '<td>' . esc_html( $room->sort_order ) . '</td>';
			echo '<td>' . esc_html( $room->name ) . '</td>';
			echo '<td>' . esc_html( $room->thermo_device_id ?: '—' ) . '</td>';
			echo '<td>' . esc_html( $room->valve_device_id  ?: '—' ) . '</td>';
			echo '<td>';
			echo '<a href="' . esc_url( $edit_url ) . '" class="button button-small">Edit</a> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;" onsubmit="return confirm(\'Delete this room and all its history?\');">';
			echo '<input type="hidden" name="action"  value="hc_delete_room">';
			echo '<input type="hidden" name="room_id" value="' . esc_attr( $room->id ) . '">';
			wp_nonce_field( 'hc_delete_room' );
			echo '<button type="submit" class="button button-small button-link-delete">Delete</button>';
			echo '</form>';
			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	// Add / Edit form
	$form_title = $edit_room ? 'Edit Room: ' . esc_html( $edit_room->name ) : 'Add New Room';
	echo '<h2 style="margin-top:30px;">' . $form_title . '</h2>';
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action"  value="hc_save_room">
		<input type="hidden" name="room_id" value="<?php echo esc_attr( $edit_room->id ?? 0 ); ?>">
		<?php wp_nonce_field( 'hc_save_room' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="room_name">Room Name</label></th>
				<td>
					<input type="text" id="room_name" name="room_name" class="regular-text"
						value="<?php echo esc_attr( $edit_room->name ?? '' ); ?>" required />
				</td>
			</tr>
			<tr>
				<th><label for="sort_order">Display Order</label></th>
				<td>
					<input type="number" id="sort_order" name="sort_order" class="small-text"
						value="<?php echo esc_attr( $edit_room->sort_order ?? 0 ); ?>" min="0" max="99" />
					<p class="description">Lower numbers appear first on the dashboard.</p>
				</td>
			</tr>
			<tr>
				<th><label for="thermo_device_id">Temperature Sensor Device</label></th>
				<td>
					<?php hc_device_dropdown( 'thermo_device_id', $edit_room->thermo_device_id ?? '', $ew_devices, 'Temperature sensor (e.g. SNZB-02D)' ); ?>
					<p class="description">Room thermometer (e.g. SNZB-02D). Leave blank to use the radiator valve's own temperature reading.</p>
				</td>
			</tr>
			<tr>
				<th><label for="valve_device_id">Radiator Valve Device</label></th>
				<td>
					<?php hc_device_dropdown( 'valve_device_id', $edit_room->valve_device_id ?? '', $ew_devices, 'TRVZB / radiator valve' ); ?>
					<p class="description">TRVZB Zigbee radiator valve for this room.</p>
				</td>
			</tr>
		</table>

		<?php submit_button( $edit_room ? 'Update Room' : 'Add Room' ); ?>
		<?php if ( $edit_room ) : ?>
			<a href="<?php echo esc_url( admin_url( 'options-general.php?page=heating-controller&tab=rooms' ) ); ?>" class="button">Cancel</a>
		<?php endif; ?>
	</form>
	<?php
}

/**
 * Render a device selection dropdown.
 *
 * @param string $name         Field name.
 * @param string $selected_id  Currently saved device ID.
 * @param array  $devices      eWeLink device list.
 * @param string $placeholder
 */
function hc_device_dropdown( string $name, string $selected_id, array $devices, string $placeholder = '' ) {
	echo '<select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
	echo '<option value="">' . esc_html( $placeholder ? "— $placeholder —" : '— None —' ) . '</option>';

	foreach ( $devices as $device ) {
		$id    = esc_attr( $device['deviceid'] );
		$label = esc_html( $device['name'] . ' (' . $device['deviceid'] . ')' . ( $device['online'] ? '' : ' [offline]' ) );
		echo '<option value="' . $id . '"' . selected( $selected_id, $device['deviceid'], false ) . '>' . $label . '</option>';
	}

	// If not connected, show a text fallback
	if ( empty( $devices ) ) {
		echo '</select>';
		echo '<input type="text" name="' . esc_attr( $name ) . '_manual" placeholder="Enter device ID manually"'
			. ' value="' . esc_attr( $selected_id ) . '" class="regular-text" style="margin-top:4px;display:block;" />';
		echo '<p class="description" style="color:#a00;">Connect to eWeLink first to populate this list automatically.</p>';
		return;
	}

	echo '</select>';
}

function hc_render_weather_tab() {
	$last_error = get_option( 'hc_last_weather_error', '' );
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'hc_settings_weather' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="hc_metoffice_api_key">Met Office API key</label></th>
				<td>
					<input type="password" id="hc_metoffice_api_key" name="hc_metoffice_api_key" class="large-text" autocomplete="off"
						value="<?php echo esc_attr( get_option( 'hc_metoffice_api_key', '' ) ); ?>" />
					<p class="description">From <a href="https://datahub.metoffice.gov.uk/" target="_blank">Weather DataHub</a>: subscribe to Site Specific (Global Spot). Leave blank to switch outdoor temperature off.</p>
				</td>
			</tr>
			<tr>
				<th><label for="hc_weather_lat">Latitude</label></th>
				<td><input type="number" step="any" id="hc_weather_lat" name="hc_weather_lat"
					value="<?php echo esc_attr( get_option( 'hc_weather_lat', HC_WEATHER_DEFAULT_LAT ) ); ?>" /></td>
			</tr>
			<tr>
				<th><label for="hc_weather_lon">Longitude</label></th>
				<td><input type="number" step="any" id="hc_weather_lon" name="hc_weather_lon"
					value="<?php echo esc_attr( get_option( 'hc_weather_lon', HC_WEATHER_DEFAULT_LON ) ); ?>" /></td>
			</tr>
			<?php if ( $last_error ) : ?>
			<tr>
				<th>Last error</th>
				<td style="color:#a00;"><?php echo esc_html( $last_error ); ?></td>
			</tr>
			<?php endif; ?>
		</table>

		<?php submit_button( 'Save Weather Settings' ); ?>
	</form>
	<?php
}

function hc_render_energy_tab() {
	$notice     = get_transient( 'hc_energy_notice' );
	$last_sync  = get_option( 'hc_energy_last_sync' );
	$last_error = get_option( 'hc_energy_last_error', '' );
	$resource   = get_option( 'hc_bright_resource_id', '' );

	if ( $notice ) {
		delete_transient( 'hc_energy_notice' );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			$notice['ok'] ? 'success' : 'error',
			esc_html( $notice['msg'] )
		);
	}
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="hc_energy_action" />
		<?php wp_nonce_field( 'hc_energy_action' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="hc_bright_username">Bright username</label></th>
				<td>
					<input type="text" id="hc_bright_username" name="hc_bright_username" class="regular-text" autocomplete="off"
						value="<?php echo esc_attr( get_option( 'hc_bright_username', '' ) ); ?>" />
					<p class="description">The email address you use in the Bright app. Your meter must be linked there. Leave blank to switch electricity off.</p>
				</td>
			</tr>
			<tr>
				<th><label for="hc_bright_password">Bright password</label></th>
				<td>
					<input type="password" id="hc_bright_password" name="hc_bright_password" class="regular-text" autocomplete="new-password"
						placeholder="<?php echo get_option( 'hc_bright_password' ) ? '(saved - leave blank to keep)' : ''; ?>" />
					<p class="description">Stored encrypted. Used only to log in to Bright.</p>
				</td>
			</tr>
			<tr>
				<th>Electricity meter</th>
				<td><?php echo $resource ? '<code>' . esc_html( $resource ) . '</code>' : 'Not found yet. Use "Save &amp; test connection".'; ?></td>
			</tr>
			<tr>
				<th>Last fetch</th>
				<td><?php echo $last_sync ? esc_html( wp_date( 'j M Y H:i', $last_sync['time'] ) . ' - ' . $last_sync['rows'] . ' half-hours' ) : 'Never'; ?></td>
			</tr>
			<?php if ( $last_error ) : ?>
			<tr>
				<th>Last error</th>
				<td style="color:#a00;"><?php echo esc_html( $last_error ); ?></td>
			</tr>
			<?php endif; ?>
		</table>

		<p>
			<button type="submit" class="button button-primary" name="hc_do" value="save">Save</button>
			<button type="submit" class="button" name="hc_do" value="test">Save &amp; test connection</button>
		</p>

		<h3>Fetch earlier history</h3>
		<p>
			Fetch the last
			<select name="hc_backfill_days">
				<option value="7">7 days</option>
				<option value="30" selected>30 days</option>
				<option value="90">90 days</option>
			</select>
			<button type="submit" class="button" name="hc_do" value="backfill">Save &amp; fetch</button>
		</p>
		<p class="description">After that, new readings are fetched every hour. Show them with <code>[energy_graph]</code>, or as a line on <code>[heating_graph]</code>.</p>
	</form>
	<?php
}

function hc_render_advanced_tab() {
	$pages = get_pages();
	?>
	<form method="post" action="options.php">
		<?php settings_fields( 'hc_settings_advanced' ); ?>

		<table class="form-table">
			<tr>
				<th><label for="hc_poll_interval">Poll Interval (minutes)</label></th>
				<td>
					<input type="number" id="hc_poll_interval" name="hc_poll_interval" class="small-text"
						value="<?php echo esc_attr( get_option( 'hc_poll_interval', 5 ) ); ?>"
						min="1" max="60" />
					<p class="description">How often to fetch device data from eWeLink. Min: 1, Max: 60. eWeLink free tier allows 1,000 API calls/day — at 5 min intervals that uses ~288 calls/day.</p>
				</td>
			</tr>
			<tr>
				<th><label for="hc_dashboard_page_id">Dashboard Page</label></th>
				<td>
					<select id="hc_dashboard_page_id" name="hc_dashboard_page_id">
						<option value="">— Select a page —</option>
						<?php foreach ( $pages as $page ) : ?>
							<option value="<?php echo esc_attr( $page->ID ); ?>"
								<?php selected( get_option( 'hc_dashboard_page_id', 0 ), $page->ID ); ?>>
								<?php echo esc_html( $page->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description">
						The WordPress page containing the <code>[heating_dashboard]</code> shortcode.
						Only logged-in WordPress admins can view it.
						<?php
						$page_id = get_option( 'hc_dashboard_page_id', 0 );
						if ( $page_id ) {
							echo '<a href="' . esc_url( get_permalink( $page_id ) ) . '" target="_blank">View dashboard &rarr;</a>';
						}
						?>
					</p>
				</td>
			</tr>
		</table>

		<?php submit_button( 'Save Settings' ); ?>
	</form>

	<hr />
	<?php hc_render_cron_status(); ?>

	<hr />
	<h2>Manual Poll</h2>
	<p>Force an immediate data fetch from eWeLink:</p>
	<button id="hc-refresh-now" class="button button-secondary">&#8635; Refresh Now</button>
	<span id="hc-refresh-status" style="margin-left:12px;"></span>
	<pre id="hc-refresh-raw" style="display:none;max-height:360px;overflow:auto;background:#fff;border:1px solid #ccd0d4;padding:10px;margin-top:12px;"></pre>

	<script>
	document.getElementById('hc-refresh-now').addEventListener('click', function() {
		var btn = this;
		btn.disabled = true;
		document.getElementById('hc-refresh-status').textContent = 'Fetching…';
		fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({
				action: 'hc_refresh_now',
				nonce:  '<?php echo esc_js( wp_create_nonce( 'hc_ajax' ) ); ?>'
			})
		}).then(r => r.json()).then(data => {
			var out = document.getElementById('hc-refresh-status');
			var raw = document.getElementById('hc-refresh-raw');
			if (data.success) {
				out.textContent = data.data.message || 'Done.';
				raw.style.display = 'block';
				raw.textContent = JSON.stringify(data.data.raw || {}, null, 2);
			} else {
				out.textContent = 'Error: ' + data.data;
			}
			btn.disabled = false;
		}).catch(function(e) {
			document.getElementById('hc-refresh-status').textContent = 'Request failed: ' + e;
			btn.disabled = false;
		});
	});
	</script>
	<?php
}

/**
 * Show whether the scheduled poll is queued and what its last run did.
 */
function hc_render_cron_status() {
	$next     = wp_next_scheduled( 'hc_poll_event' );
	$run      = get_option( 'hc_last_cron_run', [] );
	$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	$format   = 'j M Y H:i:s';

	if ( ! $next ) {
		$next_text = 'Not scheduled';
	} elseif ( $next < time() ) {
		$next_text = wp_date( $format, $next ) . ' (overdue by ' . human_time_diff( $next ) . ')';
	} else {
		$next_text = wp_date( $format, $next );
	}

	if ( empty( $run['started'] ) ) {
		$run_text = 'No run recorded yet';
	} elseif ( empty( $run['finished'] ) ) {
		$run_text = wp_date( $format, $run['started'] ) . ' - started but has not finished';
	} else {
		$run_text = wp_date( $format, $run['started'] ) . ' - ' . $run['message'];
	}
	?>
	<h2>Scheduled Poll</h2>
	<table class="form-table">
		<tr>
			<th>Next run</th>
			<td><?php echo esc_html( $next_text ); ?></td>
		</tr>
		<tr>
			<th>Last cron run</th>
			<td><?php echo esc_html( $run_text ); ?></td>
		</tr>
		<tr>
			<th>WP-Cron trigger</th>
			<td><?php echo $disabled ? 'DISABLE_WP_CRON is set, so a server cron job must call wp-cron.php.' : 'Runs when the site receives visits.'; ?></td>
		</tr>
	</table>
	<?php
}
