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
	 * Report status to the backend, and take back what MarketingBase decided.
	 *
	 * Disconnecting in the MarketingBase app reaches this site through the
	 * answer, not through a call into the site (that would mean an endpoint on
	 * every site that takes remote commands):
	 * - 401/403: the site was removed in the app. Stop the pixel, remove the
	 *   WooCommerce API key, wipe the connection.
	 * - 200 with order_tracking false: the store was disconnected in the app.
	 *   Turn order tracking off here too. A null or missing value means
	 *   MarketingBase does not know (an older API), and nothing changes.
	 *
	 * Runs hourly from WP-Cron (which fires only when the site gets visits) and
	 * when the settings page opens, so the page is right whenever it is looked at.
	 *
	 * @param int $timeout Request timeout in seconds; shorter while a page waits.
	 * @return void
	 */
	public function send( $timeout = 15 ) {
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
				'timeout' => (int) $timeout,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $token,
				),
				'body'    => wp_json_encode(
					array(
						'site_url'           => home_url(),
						'plugin_version'     => MARKETINGBASE_VERSION,
						'wp_version'         => get_bloginfo( 'version' ),
						'pixel_present'      => true,
						// Lets the app say "No WooCommerce" rather than "Off".
						'woocommerce_active' => MarketingBase_WooCommerce::is_woocommerce_active(),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			// Removed in the MarketingBase app. The token is dead, so nothing is
			// sent back; the WooCommerce key is removed here before clear()
			// forgets which one it was.
			MarketingBase_WooCommerce::instance()->teardown( false );
			self::unschedule();
			MarketingBase_Options::clear();
			MarketingBase_Options::set_flash( 'remote_disconnected' );
			return;
		}

		MarketingBase_Options::update( array( 'last_heartbeat_at' => time() ) );
		if ( 200 !== $code ) {
			return;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) && array_key_exists( 'order_tracking', $body ) && false === $body['order_tracking']
			&& MarketingBase_WooCommerce::is_enabled() ) {
			// teardown() also tells MarketingBase, which answers with the pixel
			// this site should print now, so no adopt_pixel() from this answer.
			MarketingBase_WooCommerce::instance()->turn_off_from_platform();
			return;
		}
		MarketingBase_Options::adopt_pixel( $body );
	}
}
