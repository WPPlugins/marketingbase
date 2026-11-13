<?php
/**
 * Periodic heartbeat so the MarketingBase platform can show the site as
 * connected / healthy / stale.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schedules and sends the WP-Cron heartbeat.
 */
class MarketingBase_Heartbeat {

	const CRON_HOOK = 'marketingbase_heartbeat_event';

	/**
	 * @var MarketingBase_Heartbeat|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_Heartbeat
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'send' ) );
	}

	/**
	 * Ensure the recurring heartbeat is scheduled.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the scheduled heartbeat.
	 *
	 * @return void
	 */
	public static function unschedule() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Report status to the backend. A 401 means the platform revoked the
	 * connection — we stop injecting locally so the two sides stay consistent.
	 *
	 * @return void
	 */
	public function send() {
		if ( ! MarketingBase_Options::is_connected() ) {
			return;
		}
		$token = MarketingBase_Options::get( 'connection_token' );
		if ( '' === $token ) {
			return;
		}

		$response = wp_remote_post(
			MarketingBase_Options::api_url() . '/api/wordpress/heartbeat/',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $token,
				),
				'body'    => wp_json_encode(
					array(
						'site_url'       => home_url(),
						'plugin_version' => MARKETINGBASE_VERSION,
						'wp_version'     => get_bloginfo( 'version' ),
						'pixel_present'  => true,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			// Platform revoked/removed this connection — tear down locally.
			self::unschedule();
			MarketingBase_Options::clear();
			return;
		}

		MarketingBase_Options::update( array( 'last_heartbeat_at' => time() ) );
		if ( 200 === $code ) {
			MarketingBase_Options::adopt_pixel( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}
	}
}
