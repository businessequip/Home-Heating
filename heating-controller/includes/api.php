<?php
/**
 * eWeLink Cloud API — OAuth2 + device polling.
 *
 * Handles:
 *  - OAuth2 authorisation flow (get auth URL, exchange code for tokens)
 *  - Token refresh
 *  - Device list fetch
 *  - Per-device state extraction (temperature, switch state, valve state)
 *
 * Credentials stored as WP options:
 *   hc_ewelink_app_id       — from dev.ewelink.cc
 *   hc_ewelink_app_secret   — from dev.ewelink.cc
 *   hc_ewelink_access_token
 *   hc_ewelink_refresh_token
 *   hc_ewelink_token_expiry  (Unix timestamp)
 *   hc_ewelink_region        (us|eu|as) — determined at auth
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HC_EWeLink_API {

	// eWeLink API base URLs per region
	const REGIONS = [
		'eu' => 'https://eu-apia.coolkit.cc',
		'us' => 'https://us-apia.coolkit.cc',
		'as' => 'https://as-apia.coolkit.cc',
	];

	const AUTH_BASE    = 'https://c2ccdn.coolkit.cc/oauth/index.html';
	const TOKEN_URL    = '/v2/user/oauth/token';
	const DEVICES_URL  = '/v2/device/thing';
	const REDIRECT_URI = 'https://www.jimdrew.co.uk/ewelink-callback';

	private string $app_id;
	private string $app_secret;
	private string $region;
	private string $api_base;

	/** Last error from get_device_states(), for diagnostics. */
	public string $last_error = '';

	/** Raw params per device from the last get_device_states() call. */
	public array $last_raw = [];

	public function __construct() {
		$this->app_id     = get_option( 'hc_ewelink_app_id', '' );
		$this->app_secret = get_option( 'hc_ewelink_app_secret', '' );
		$this->region     = get_option( 'hc_ewelink_region', 'eu' );
		$this->api_base   = self::REGIONS[ $this->region ] ?? self::REGIONS['eu'];
	}

	// ─── OAuth2 ──────────────────────────────────────────────────────────────

	/**
	 * Build the eWeLink OAuth2 authorisation URL.
	 *
	 * @return string|WP_Error
	 */
	public function get_auth_url() {
		if ( empty( $this->app_id ) || empty( $this->app_secret ) ) {
			return new WP_Error( 'hc_no_credentials', 'App ID or App Secret is not set.' );
		}

		$state        = wp_generate_password( 16, false );
		update_option( 'hc_ewelink_oauth_state', $state );

		$redirect_uri = self::REDIRECT_URI;

		// eWeLink expects milliseconds, and a signature of "appId_seq".
		$seq = (string) round( microtime( true ) * 1000 );

		$params = http_build_query( [
			'clientId'      => $this->app_id,
			'seq'           => $seq,
			'authorization' => $this->sign_request( $this->app_id . '_' . $seq ),
			'redirectUrl'   => $redirect_uri,
			'grantType'     => 'authorization_code',
			'state'         => $state,
			'nonce'         => wp_generate_password( 8, false ),
		] );

		return self::AUTH_BASE . '?' . $params;
	}

	/**
	 * Exchange authorisation code for tokens.
	 *
	 * @param string $code
	 * @param string $state
	 * @return true|WP_Error
	 */
	public function handle_oauth_callback( string $code, string $state ) {
		$saved_state = get_option( 'hc_ewelink_oauth_state', '' );
		if ( $state !== $saved_state ) {
			return new WP_Error( 'hc_state_mismatch', 'OAuth state mismatch. Please try connecting again.' );
		}

		$redirect_uri  = self::REDIRECT_URI;

		$body = [
			'code'         => $code,
			'redirectUrl'  => $redirect_uri,
			'grantType'    => 'authorization_code',
		];

		$response = $this->post( self::TOKEN_URL, $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->save_tokens( $response );
	}

	/**
	 * Refresh the access token using the stored refresh token.
	 *
	 * @return true|WP_Error
	 */
	public function refresh_token() {
		$refresh_token = get_option( 'hc_ewelink_refresh_token', '' );
		if ( empty( $refresh_token ) ) {
			return new WP_Error( 'hc_no_refresh_token', 'No refresh token stored. Please reconnect.' );
		}

		$body = [
			'grantType'    => 'refresh_token',
			'rt'           => $refresh_token,
		];

		$response = $this->post( self::TOKEN_URL, $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->save_tokens( $response );
	}

	// ─── Devices ─────────────────────────────────────────────────────────────

	/**
	 * Fetch all devices from eWeLink.
	 *
	 * @return array|WP_Error   Simplified device list.
	 */
	public function get_devices() {
		$token = $this->get_valid_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = $this->get( self::DEVICES_URL . '?num=0', $token );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$thing_list = $response['thingList'] ?? [];
		$devices    = [];

		foreach ( $thing_list as $thing ) {
			$item = $thing['itemData'] ?? [];
			if ( empty( $item['deviceid'] ) ) {
				continue;
			}
			$devices[] = [
				'deviceid' => $item['deviceid'],
				'name'     => $item['name'] ?? $item['deviceid'],
				'model'    => $item['productModel'] ?? '',
				'online'   => $item['online'] ?? false,
				'params'   => $item['params'] ?? [],
			];
		}

		return $devices;
	}

	/**
	 * Poll a list of device IDs and return their states.
	 *
	 * @param string[] $device_ids
	 * @return array   Keyed by device ID → ['temperature'=>float|null, 'switch'=>bool|null, 'valve_open'=>bool|null]
	 */
	public function get_device_states( array $device_ids ) {
		$this->last_error = '';
		$this->last_raw   = [];

		if ( empty( $device_ids ) ) {
			return [];
		}

		$token = $this->get_valid_token();
		if ( is_wp_error( $token ) ) {
			$this->last_error = $token->get_error_message();
			return [];
		}

		// Fetch the full device list once (the same call the room dropdowns use)
		// and filter locally. No per-device query parameter is needed.
		$response = $this->get( self::DEVICES_URL . '?num=0', $token );
		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			return [];
		}

		$states = [];

		foreach ( $response['thingList'] ?? [] as $thing ) {
			$item   = $thing['itemData'] ?? [];
			$id     = $item['deviceid'] ?? null;
			$params = $item['params']   ?? [];

			if ( ! $id || ! in_array( $id, $device_ids, true ) ) {
				continue;
			}

			$this->last_raw[ $id ] = [
				'name'   => $item['name'] ?? '',
				'model'  => $item['productModel'] ?? '',
				'online' => $item['online'] ?? null,
				'params' => $params,
			];
			$states[ $id ] = $this->extract_device_state( $params );
		}

		if ( empty( $states ) ) {
			$this->last_error = 'eWeLink returned ' . count( $response['thingList'] ?? [] )
				. ' devices, but none match the device IDs assigned to your rooms.';
		}

		return $states;
	}

	// ─── State extraction ────────────────────────────────────────────────────

	/**
	 * Extract normalised state values from device params.
	 *
	 * Handles:
	 *   THR316D  — currentTemperature, switch
	 *   TRVZB    — temperature (tenths), curTargetTemp (tenths), workState
	 *   SNZB-02D — temperature (hundredths), humidity
	 *
	 * @param array $params
	 * @return array ['temperature'=>float|null, 'valve_open'=>bool|null, 'target_temp'=>float|null]
	 */
	public function extract_device_state( array $params ): array {
		$temperature = null;
		$valve_open  = null;
		$target_temp = null;

		// Temperature — each device family reports it in different units:
		//   THR316D  currentTemperature  whole degrees C (e.g. 19.8)
		//   TRVZB    temperature         tenths of a degree (183 = 18.3 C)
		//   SNZB-02D temperature         hundredths, as a string ("1980" = 19.80 C)
		//   SNZB-02LD temperature        degrees, as a string ("54.6")
		if ( isset( $params['currentTemperature'] ) && $params['currentTemperature'] !== 'unavailable' ) {
			$temperature = floatval( $params['currentTemperature'] );
		} elseif ( isset( $params['curRoomTemp'] ) ) {
			$temperature = floatval( $params['curRoomTemp'] );
		} elseif ( isset( $params['temperature'] ) && is_numeric( $params['temperature'] ) ) {
			$raw    = floatval( $params['temperature'] );
			$is_trv = isset( $params['workState'] ) || isset( $params['curTargetTemp'] );

			// SNZB-02LD sends degrees as text with a decimal point ("54.6", plus temperatureF).
			// SNZB-02D sends hundredths without one ("1860").
			$is_degrees = isset( $params['temperatureF'] )
				|| ( is_string( $params['temperature'] ) && strpos( $params['temperature'], '.' ) !== false );

			if ( $is_degrees ) {
				$temperature = round( $raw, 1 );
			} else {
				$temperature = round( $raw / ( $is_trv ? 10 : 100 ), 1 );
			}
		}

		// Valve/radiator state — TRVZB.
		// workState "0" = not heating. Any other value is treated as heating.
		// (Unconfirmed for non-zero values: check against a room that is calling for heat.)
		if ( isset( $params['workState'] ) ) {
			$valve_open = ( (string) $params['workState'] !== '0' );
		} elseif ( isset( $params['motorCurrentMode'] ) ) {
			$valve_open = in_array( $params['motorCurrentMode'], [ 'auto', 'cool', 'heat' ], true );
		} elseif ( isset( $params['valve'] ) ) {
			$valve_open = ( intval( $params['valve'] ) > 0 );
		}

		// Target temperature — TRVZB curTargetTemp is the effective setpoint
		// whatever the mode (manual/auto/eco), in tenths of a degree (120 = 12.0 C).
		if ( isset( $params['curTargetTemp'] ) && is_numeric( $params['curTargetTemp'] ) ) {
			$target_temp = round( floatval( $params['curTargetTemp'] ) / 10, 1 );
		}

		return compact( 'temperature', 'valve_open', 'target_temp' );
	}

	// ─── HTTP helpers ────────────────────────────────────────────────────────

	/**
	 * GET request to eWeLink API.
	 *
	 * @param string $path
	 * @param string $token
	 * @return array|WP_Error
	 */
	private function get( string $path, string $token ) {
		$url      = $this->api_base . $path;
		$response = wp_remote_get( $url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'X-CK-Appid'   => $this->app_id,
			],
			'timeout' => 15,
		] );

		return $this->parse_response( $response );
	}

	/**
	 * POST request to eWeLink API (signed with app secret).
	 *
	 * @param string $path
	 * @param array  $body
	 * @return array|WP_Error
	 */
	private function post( string $path, array $body ) {
		$url      = $this->api_base . $path;
		$json     = wp_json_encode( $body );
		$response = wp_remote_post( $url, [
			'headers' => [
				'Authorization' => 'Sign ' . $this->sign_request( $json ),
				'Content-Type'  => 'application/json',
				'X-CK-Appid'   => $this->app_id,
			],
			'body'    => $json,
			'timeout' => 15,
		] );

		return $this->parse_response( $response );
	}

	/**
	 * Parse wp_remote_* response.
	 *
	 * @param array|WP_Error $response
	 * @return array|WP_Error  Decoded 'data' key on success.
	 */
	private function parse_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			$msg = $body['error'] ?? $body['message'] ?? "HTTP $code";
			return new WP_Error( 'hc_api_error', $msg );
		}

		if ( isset( $body['error'] ) && $body['error'] !== 0 ) {
			return new WP_Error( 'hc_api_error', $body['msg'] ?? 'Unknown API error', [ 'code' => $body['error'] ] );
		}

		return $body['data'] ?? $body;
	}

	// ─── Token management ────────────────────────────────────────────────────

	/**
	 * Return a valid access token, refreshing if expired.
	 *
	 * @return string|WP_Error
	 */
	private function get_valid_token() {
		$access_token = get_option( 'hc_ewelink_access_token', '' );
		$expiry       = (int) get_option( 'hc_ewelink_token_expiry', 0 );

		if ( empty( $access_token ) ) {
			return new WP_Error( 'hc_not_connected', 'Not connected to eWeLink. Please connect in settings.' );
		}

		// Refresh if expires within 5 minutes
		if ( time() >= ( $expiry - 300 ) ) {
			$result = $this->refresh_token();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$access_token = get_option( 'hc_ewelink_access_token', '' );
		}

		return $access_token;
	}

	/**
	 * Save tokens returned from eWeLink.
	 *
	 * @param array $data
	 * @return true|WP_Error
	 */
	private function save_tokens( array $data ) {
		if ( empty( $data['accessToken'] ) ) {
			return new WP_Error( 'hc_no_token', 'No access token in response.' );
		}

		update_option( 'hc_ewelink_access_token',  $data['accessToken'] );
		update_option( 'hc_ewelink_refresh_token', $data['refreshToken'] ?? '' );

		// eWeLink returns expiresIn in seconds
		$expires_in = intval( $data['expiresIn'] ?? 2592000 );
		update_option( 'hc_ewelink_token_expiry', time() + $expires_in );

		// Determine region from response if present
		if ( ! empty( $data['region'] ) ) {
			$region = sanitize_text_field( $data['region'] );
			if ( array_key_exists( $region, self::REGIONS ) ) {
				update_option( 'hc_ewelink_region', $region );
				$this->region   = $region;
				$this->api_base = self::REGIONS[ $region ];
			}
		}

		// Clean up the one-time state value
		delete_option( 'hc_ewelink_oauth_state' );

		return true;
	}

	// ─── Crypto helpers ──────────────────────────────────────────────────────

	/**
	 * Sign a string with HMAC-SHA256 + Base64.
	 *
	 * @param string $body  JSON request body, or "appId_seq" for the login link.
	 * @return string
	 */
	private function sign_request( string $body ): string {
		return base64_encode( hash_hmac( 'sha256', $body, $this->app_secret, true ) );
	}
}
