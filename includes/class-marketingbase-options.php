<?php
/**
 * Option storage + host resolution for the MarketingBase Universal Pixel plugin.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around a single wp_options row (non-autoloaded).
 *
 * Holds the connection state: pixel_key, connection_token (sensitive),
 * workspace/account labels, status, and the resolved pixel host.
 */
class MarketingBase_Options {

	const OPTION_KEY = 'marketingbase_settings';

	/**
	 * Return all stored settings, merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$defaults = array(
			'pixel_key'        => '',
			'connection_token' => '',
			'workspace_name'   => '',
			'account_email'    => '',
			'workspace_uid'    => '',
			'status'           => 'disconnected',
			'pixel_host'       => '',
			'connected_at'     => 0,
			'plugin_version'   => MARKETINGBASE_VERSION,
			// Let verified AI shopping agents skip the CAPTCHA (MarketingBase_Agents). Off until the owner turns it on.
			'agents_skip_captcha' => false,
		);
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( $defaults, $stored );
	}

	/**
	 * Get a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = '' ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	/**
	 * Merge and persist settings. Stored non-autoloaded (it holds a secret token).
	 *
	 * @param array<string,mixed> $values Partial settings to merge.
	 * @return void
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		// Never autoload a row containing the connection token.
		update_option( self::OPTION_KEY, $all, false );
	}

	/**
	 * Wipe all connection state (used on disconnect).
	 *
	 * @return void
	 */
	public static function clear() {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * Option holding a notice to show once on the next admin page. Kept apart
	 * from the settings so it survives clear(): the notice that says the site
	 * was disconnected is written right after the settings are wiped.
	 */
	const FLASH_KEY = 'marketingbase_flash';

	/**
	 * Remember a notice code to show once.
	 *
	 * @param string $code Notice code (see MarketingBase_Settings_Page::render_flash()).
	 * @return void
	 */
	public static function set_flash( $code ) {
		update_option( self::FLASH_KEY, (string) $code, false );
	}

	/**
	 * Return the pending notice code, if any, and forget it.
	 *
	 * @return string
	 */
	public static function take_flash() {
		$code = (string) get_option( self::FLASH_KEY, '' );
		if ( '' !== $code ) {
			delete_option( self::FLASH_KEY );
		}
		return $code;
	}

	/**
	 * Switch to the pixel MarketingBase says this site should print.
	 *
	 * MarketingBase names the pixel in its answers to the heartbeat and to
	 * turning order tracking on. It is usually the one already stored. It
	 * differs when the site was moved to a pixel of its own on that side (a
	 * WooCommerce store connected on a plan with no room for another website
	 * pixel gets a store pixel, for one). Anything that is not a plain UUID is
	 * ignored, since the key ends up in a script address.
	 *
	 * @param mixed $body Decoded JSON response.
	 * @return void
	 */
	public static function adopt_pixel( $body ) {
		if ( ! is_array( $body ) || empty( $body['pixel_key'] ) ) {
			return;
		}
		$key = (string) $body['pixel_key'];
		if ( ! self::is_valid_pixel_key( $key ) || self::get( 'pixel_key' ) === $key ) {
			return;
		}
		$values = array( 'pixel_key' => $key );
		if ( ! empty( $body['pixel_host'] ) ) {
			$values['pixel_host'] = esc_url_raw( (string) $body['pixel_host'] );
		}
		self::update( $values );
	}

	/**
	 * True when the site holds a usable pixel key.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return 'connected' === self::get( 'status' ) && '' !== self::get( 'pixel_key' );
	}

	/**
	 * The MarketingBase web-app base URL (authorize/consent page + dashboard).
	 *
	 * @return string
	 */
	public static function app_url() {
		$url = defined( 'MARKETINGBASE_APP_URL' ) ? MARKETINGBASE_APP_URL : MARKETINGBASE_DEFAULT_APP_URL;
		/** This filter allows overriding the app host for staging environments. */
		return untrailingslashit( apply_filters( 'marketingbase_app_url', $url ) );
	}

	/**
	 * The MarketingBase API base URL (handshake token/heartbeat/disconnect endpoints).
	 *
	 * @return string
	 */
	public static function api_url() {
		$url = defined( 'MARKETINGBASE_API_URL' ) ? MARKETINGBASE_API_URL : MARKETINGBASE_DEFAULT_API_URL;
		/** This filter allows overriding the API host for staging environments. */
		return untrailingslashit( apply_filters( 'marketingbase_api_url', $url ) );
	}

	/**
	 * The pixel edge host used to build the loader <script src>. Prefers the value
	 * the backend returned at connect time, then the constant/filter default.
	 *
	 * @return string
	 */
	public static function pixel_host() {
		$stored = self::get( 'pixel_host' );
		if ( '' === $stored ) {
			$stored = defined( 'MARKETINGBASE_PIXEL_HOST' ) ? MARKETINGBASE_PIXEL_HOST : MARKETINGBASE_DEFAULT_PIXEL_HOST;
		}
		/** This filter allows overriding the pixel edge host for staging environments. */
		return untrailingslashit( apply_filters( 'marketingbase_pixel_host', $stored ) );
	}

	/**
	 * Validate a pixel key is a plain UUID (defends the emitted <script src>).
	 *
	 * @param string $key Candidate key.
	 * @return bool
	 */
	public static function is_valid_pixel_key( $key ) {
		return (bool) preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
			(string) $key
		);
	}
}
