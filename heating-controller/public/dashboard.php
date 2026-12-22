<?php
/**
 * Dashboard shortcode — [heating_dashboard]
 *
 * Renders the heating dashboard for logged-in WordPress admins.
 * Non-admins are redirected to the WP login page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode handler: [heating_dashboard]
 *
 * @return string  HTML output.
 */
function hc_dashboard_shortcode(): string {
	// Require admin login
	if ( ! is_user_logged_in() ) {
		wp_redirect( wp_login_url( get_permalink() ) );
		exit;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return '<div class="hc-access-denied"><p>Access denied. This dashboard is for administrators only.</p></div>';
	}

	$rooms = hc_get_rooms_with_latest();

	ob_start();
	?>
	<div id="hc-dashboard" class="hc-dashboard">

		<div class="hc-dashboard-header">
			<h2 class="hc-dashboard-title">🏠 Home Heating</h2>
			<div class="hc-dashboard-controls">
				<span id="hc-last-updated" class="hc-last-updated"></span>
				<button id="hc-refresh-btn" class="hc-btn hc-btn-secondary" title="Refresh now">
					<span class="hc-icon">&#8635;</span> Refresh
				</button>
			</div>
		</div>

		<?php if ( empty( $rooms ) ) : ?>
			<div class="hc-empty-state">
				<p>No rooms configured. <a href="<?php echo esc_url( admin_url( 'options-general.php?page=heating-controller&tab=rooms' ) ); ?>">Add rooms in the settings.</a></p>
			</div>
		<?php else : ?>

		<!-- Room grid -->
		<div class="hc-room-grid" id="hc-room-grid">
			<?php foreach ( $rooms as $room ) :
				$latest      = $room->latest;
				$temperature = $latest ? $latest->temperature : null;
				$valve_open  = $latest ? (int) $latest->valve_open : null;
				$target_temp = ( $latest && $latest->target_temp !== null ) ? (float) $latest->target_temp : null;
				$heating_on  = ( $valve_open === 1 );
				$card_class  = 'hc-room-card' . ( $heating_on ? ' hc-heating-on' : ' hc-heating-off' );
			?>
			<div class="<?php echo esc_attr( $card_class ); ?>" data-room-id="<?php echo esc_attr( $room->id ); ?>">
				<div class="hc-room-header">
					<h3 class="hc-room-name"><?php echo esc_html( $room->name ); ?></h3>
					<div class="hc-heating-status">
						<span class="hc-status-indicator <?php echo $heating_on ? 'hc-on' : 'hc-off'; ?>"></span>
						<span class="hc-status-label"><?php echo $heating_on ? 'Heating ON' : 'Heating OFF'; ?></span>
					</div>
				</div>

				<div class="hc-room-body">
					<div class="hc-temp-block">
						<div class="hc-temperature">
							<?php if ( $temperature !== null ) : ?>
								<span class="hc-temp-value"><?php echo esc_html( number_format( (float) $temperature, 1 ) ); ?></span>
								<span class="hc-temp-unit">°C</span>
							<?php else : ?>
								<span class="hc-temp-value hc-temp-unknown">—</span>
							<?php endif; ?>
						</div>
						<div class="hc-target"<?php echo $target_temp === null ? ' hidden' : ''; ?>>Target <span class="hc-target-value"><?php echo $target_temp !== null ? esc_html( number_format( $target_temp, 1 ) ) : ''; ?></span>°C</div>
					</div>

					<div class="hc-device-states">
						<?php if ( ! empty( $room->valve_device_id ) ) : ?>
						<div class="hc-device-state <?php echo $valve_open === 1 ? 'hc-active' : ( $valve_open === 0 ? 'hc-inactive' : 'hc-unknown' ); ?>">
							<span class="hc-device-icon">🌡️</span>
							<span class="hc-device-label">Valve</span>
							<span class="hc-device-value">
								<?php echo $valve_open === 1 ? 'OPEN' : ( $valve_open === 0 ? 'CLOSED' : '?' ); ?>
							</span>
						</div>
						<?php endif; ?>
					</div>
				</div>

				<!-- History graph section -->
				<div class="hc-room-graph">
					<div class="hc-graph-controls">
						<span class="hc-graph-label">History:</span>
						<?php foreach ( [ '6h' => '6h', '24h' => '24h', '7d' => '7d', '30d' => '30d', 'all' => 'All' ] as $tf => $label ) : ?>
						<button class="hc-tf-btn <?php echo $tf === '24h' ? 'hc-tf-active' : ''; ?>"
								data-room="<?php echo esc_attr( $room->id ); ?>"
								data-tf="<?php echo esc_attr( $tf ); ?>">
							<?php echo esc_html( $label ); ?>
						</button>
						<?php endforeach; ?>
					</div>
					<div class="hc-chart-wrap">
						<canvas id="hc-chart-<?php echo esc_attr( $room->id ); ?>"
								data-room="<?php echo esc_attr( $room->id ); ?>"
								aria-label="Temperature history for <?php echo esc_attr( $room->name ); ?>"></canvas>
					</div>
				</div>
			</div>
			<?php endforeach; ?>
		</div>

		<?php endif; ?>

	</div><!-- #hc-dashboard -->
	<?php
	return ob_get_clean();
}
