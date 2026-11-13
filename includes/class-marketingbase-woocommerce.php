<?php
/**
 * WooCommerce convergence: one plugin install also provisions order tracking.
 *
 * When WooCommerce is active and the site is connected, the user can enable
 * "order tracking". We generate WooCommerce REST API keys locally, hand them to
 * the MarketingBase backend (which creates the order connection bound to this
 * site's pixel and registers the webhooks itself), and install the checkout
 * attribution bridge (click IDs / UTMs → order meta) that used to be a manual
 * functions.php paste.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects WooCommerce, brokers the order-tracking connection, and captures
 * attribution into order meta.
 */
class MarketingBase_WooCommerce {

	const BRIDGE_HANDLE = 'marketingbase-wc-bridge';

	/**
	 * Order meta is written as `_marketingbase_<name>`, which is what the
	 * backend's WooCommerce normalizer reads (its bridge map; the pasted snippet
	 * MarketingBase offers writes the same names). Must stay the same list as
	 * BRIDGE_KEYS in the backend's api/woocommerce/views.py.
	 */
	const META_PREFIX = '_marketingbase_';

	/** Session cookie the browser mirrors the values into, for the block checkout. */
	const COOKIE = 'mb_attr';

	/**
	 * The names the bridge carries onto the order. Click IDs and UTM parameters
	 * are taken from the landing URL; landing_url and referrer are recorded on
	 * the first page of the visit. The checkout hidden fields are `_mb_<name>`
	 * and the browser keeps the values under `mb_<name>` in sessionStorage.
	 *
	 * @var string[]
	 */
	private static $keys = array(
		'fbclid',
		'gclid',
		'msclkid',
		'ttclid',
		'li_fat_id',
		'epik',
		'sccid',
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_content',
		'utm_term',
		'landing_url',
		'referrer',
		'session_id',
	);

	/**
	 * @var MarketingBase_WooCommerce|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_WooCommerce
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @return bool
	 */
	public static function is_woocommerce_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * @return bool
	 */
	public static function is_enabled() {
		return (bool) MarketingBase_Options::get( 'woocommerce_enabled', false );
	}

	/**
	 * Wire up hooks (only meaningful when WooCommerce is installed).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! self::is_woocommerce_active() ) {
			return;
		}

		add_action( 'admin_post_marketingbase_wc_enable', array( $this, 'handle_enable' ) );
		add_action( 'admin_post_marketingbase_wc_disable', array( $this, 'handle_disable' ) );

		if ( MarketingBase_Options::is_connected() && self::is_enabled() ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_bridge' ) );
			add_action( 'woocommerce_after_order_notes', array( $this, 'render_hidden_fields' ) );
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'save_order_meta' ), 10, 3 );
			// The block checkout never fires the hook above.
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'save_order_meta_blocks' ) );
		}
	}

	// ---- enable / disable ------------------------------------------------

	/**
	 * Generate WooCommerce REST keys and register the order connection.
	 *
	 * @return void
	 */
	public function handle_enable() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketingbase' ) );
		}
		check_admin_referer( 'marketingbase_wc_enable' );

		if ( ! MarketingBase_Options::is_connected() ) {
			$this->redirect_to_settings( 'wc_not_connected' );
		}
		if ( ! self::is_woocommerce_active() ) {
			$this->redirect_to_settings( 'wc_inactive' );
		}

		$error = $this->enable();
		if ( '' !== $error ) {
			$this->redirect_to_settings( $error );
		}
		$this->redirect_to_settings( '', 'wc_enabled' );
	}

	/**
	 * Turn order tracking on: mint a WooCommerce REST key and register the
	 * order connection with MarketingBase. Runs from the settings button and,
	 * right after a connect when WooCommerce is present, so one
	 * click sets up the pixel and the orders together.
	 *
	 * @return string '' on success, otherwise an error code the settings page
	 *                knows how to word (wc_keygen_failed, wc_plan_limit,
	 *                wc_connect_failed).
	 */
	public function enable() {
		$keys = $this->generate_keys();
		if ( null === $keys ) {
			return 'wc_keygen_failed';
		}

		$response = wp_remote_post(
			MarketingBase_Options::api_url() . '/api/wordpress/woocommerce/connect/',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . MarketingBase_Options::get( 'connection_token' ),
				),
				'body'    => wp_json_encode(
					array(
						'consumer_key'    => $keys['consumer_key'],
						'consumer_secret' => $keys['consumer_secret'],
						'store_url'       => home_url(),
					)
				),
			)
		);

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			// Roll back the key we just minted so we don't leave an orphan.
			$this->revoke_keys( $keys['key_id'] );
			// 402: the MarketingBase plan has no room for another store. Said
			// plainly, because "try again" would not help.
			return 402 === $status ? 'wc_plan_limit' : 'wc_connect_failed';
		}

		MarketingBase_Options::update(
			array(
				'woocommerce_enabled' => true,
				'wc_api_key_id'       => $keys['key_id'],
			)
		);
		// The store may have a pixel of its own; print that one from now on.
		MarketingBase_Options::adopt_pixel( json_decode( wp_remote_retrieve_body( $response ), true ) );
		return '';
	}

	/**
	 * Tear down order tracking: notify the backend, revoke the local REST key.
	 *
	 * @return void
	 */
	public function handle_disable() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketingbase' ) );
		}
		check_admin_referer( 'marketingbase_wc_disable' );

		$this->teardown();
		$this->redirect_to_settings( '', 'wc_disabled' );
	}

	/**
	 * Tear down order tracking without redirecting: notify the backend, revoke
	 * the local REST key, clear the flags. Safe to call when already off (no-op)
	 * — also invoked when the whole plugin is disconnected.
	 *
	 * @return void
	 */
	public function teardown() {
		if ( ! self::is_enabled() ) {
			return;
		}

		$token    = MarketingBase_Options::get( 'connection_token' );
		$response = null;
		if ( '' !== $token ) {
			$response = wp_remote_post(
				MarketingBase_Options::api_url() . '/api/wordpress/woocommerce/disconnect/',
				array(
					'timeout' => 15,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $token,
					),
					'body'    => wp_json_encode( array( 'site_url' => home_url() ) ),
				)
			);
		}

		$this->revoke_keys( (int) MarketingBase_Options::get( 'wc_api_key_id', 0 ) );
		MarketingBase_Options::update(
			array(
				'woocommerce_enabled' => false,
				'wc_api_key_id'       => 0,
			)
		);
		// With the store gone the site may be given a different pixel (a store's
		// own pixel is retired with it); print the one MarketingBase names.
		if ( null !== $response && ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			MarketingBase_Options::adopt_pixel( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}
	}

	/**
	 * Insert a WooCommerce REST API key row and return the plaintext credentials.
	 * WooCommerce exposes no API to mint keys, so a direct insert into its own
	 * table is the supported approach (this is what WC's admin does internally).
	 *
	 * @return array{key_id:int,consumer_key:string,consumer_secret:string}|null
	 */
	private function generate_keys() {
		global $wpdb;
		if ( ! function_exists( 'wc_api_hash' ) || ! function_exists( 'wc_rand_hash' ) ) {
			return null;
		}

		$consumer_key    = 'ck_' . wc_rand_hash();
		$consumer_secret = 'cs_' . wc_rand_hash();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce provides no API to create keys; writing to its own table is the supported path.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'user_id'         => get_current_user_id(),
				'description'     => 'MarketingBase',
				'permissions'     => 'read_write',
				'consumer_key'    => wc_api_hash( $consumer_key ),
				'consumer_secret' => $consumer_secret,
				'truncated_key'   => substr( $consumer_key, -7 ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return null;
		}

		return array(
			'key_id'          => (int) $wpdb->insert_id,
			'consumer_key'    => $consumer_key,
			'consumer_secret' => $consumer_secret,
		);
	}

	/**
	 * Delete a previously-minted WooCommerce REST key.
	 *
	 * @param int $key_id The woocommerce_api_keys row id.
	 * @return void
	 */
	private function revoke_keys( $key_id ) {
		if ( $key_id <= 0 ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see generate_keys().
		$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => $key_id ), array( '%d' ) );
	}

	// ---- attribution bridge ---------------------------------------------

	/**
	 * Enqueue the bridge script (assets/js/marketingbase-bridge.js) and hand it
	 * the names to keep and the cookie to mirror them into.
	 *
	 * The script keeps the click IDs and UTM parameters from the landing URL,
	 * and the landing page and referrer, in sessionStorage and in a session
	 * cookie. The cookie is what makes the block checkout work: that checkout
	 * posts to WooCommerce's Store API and has no form for hidden fields to
	 * sit in, so the values reach the server with the request's cookies.
	 *
	 * @return void
	 */
	public function enqueue_bridge() {
		wp_enqueue_script(
			self::BRIDGE_HANDLE,
			MARKETINGBASE_PLUGIN_URL . 'assets/js/marketingbase-bridge.js',
			array(),
			MARKETINGBASE_VERSION,
			true
		);
		$settings = array(
			'keys'   => array_values( self::$keys ),
			'cookie' => self::COOKIE,
		);
		wp_add_inline_script(
			self::BRIDGE_HANDLE,
			'window.marketingbaseBridge = ' . wp_json_encode( $settings ) . ';',
			'before'
		);
	}

	/**
	 * Print hidden attribution fields inside the classic checkout form.
	 *
	 * @return void
	 */
	public function render_hidden_fields() {
		if ( ! function_exists( 'woocommerce_form_field' ) ) {
			return;
		}
		foreach ( self::$keys as $key ) {
			woocommerce_form_field(
				'_mb_' . $key,
				array(
					'type'  => 'hidden',
					'class' => array( 'mb-hidden' ),
				),
				''
			);
		}
	}

	/**
	 * Classic checkout: save the attribution values onto the new order.
	 *
	 * @param int   $order_id    Order id.
	 * @param array $posted_data Checkout POST (unused).
	 * @param mixed $order       The WC_Order.
	 * @return void
	 */
	public function save_order_meta( $order_id, $posted_data, $order ) {
		$this->write_meta( $order );
	}

	/**
	 * Block checkout (WooCommerce's Store API): same, from the cookie.
	 *
	 * @param mixed $order The WC_Order.
	 * @return void
	 */
	public function save_order_meta_blocks( $order ) {
		$this->write_meta( $order );
	}

	/**
	 * Write `_marketingbase_<name>` meta from the checkout's hidden fields
	 * where the form sent them, otherwise from the bridge cookie.
	 *
	 * @param mixed $order The WC_Order.
	 * @return void
	 */
	private function write_meta( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		$from_cookie = array();
		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded as JSON, each value sanitized below.
			$decoded = json_decode( wp_unslash( $_COOKIE[ self::COOKIE ] ), true );
			if ( is_array( $decoded ) ) {
				$from_cookie = $decoded;
			}
		}
		$changed = false;
		foreach ( self::$keys as $key ) {
			$field = '_mb_' . $key;
			// WooCommerce validates the checkout nonce before either hook fires.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checkout nonce already validated by WooCommerce.
			$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
			if ( '' === $value && isset( $from_cookie[ $key ] ) && is_scalar( $from_cookie[ $key ] ) ) {
				$value = sanitize_text_field( (string) $from_cookie[ $key ] );
			}
			$value = substr( $value, 0, 500 );
			if ( '' !== $value ) {
				$order->update_meta_data( self::META_PREFIX . $key, $value );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	// ---- helpers ---------------------------------------------------------

	/**
	 * @param string $error  Optional error code.
	 * @param string $notice Optional success code.
	 * @return void
	 */
	private function redirect_to_settings( $error = '', $notice = '' ) {
		$args = array( 'page' => 'marketingbase' );
		if ( '' !== $error ) {
			$args['marketingbase_error'] = $error;
		}
		if ( '' !== $notice ) {
			$args['marketingbase_notice'] = $notice;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}
}
