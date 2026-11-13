<?php
/**
 * The one-click connect handshake (client side of an OAuth-style flow where
 * MarketingBase is the authorization provider).
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns: the "Connect" redirect out to the MarketingBase authorize page, the
 * admin-post callback the browser returns to, the server-to-server code→token
 * exchange, and the "Disconnect" action.
 *
 * The callback is an admin-post.php action, NOT a REST route: the browser
 * returns via a top-level redirect from another site, which cannot carry an
 * X-WP-Nonce header — and REST cookie auth requires that nonce, so a REST
 * callback 401s as "rest_forbidden". A normal admin request authenticates via
 * the WP auth cookie without a nonce; CSRF is covered by the `state` match.
 */
class MarketingBase_Connect {

	const CALLBACK_ACTION = 'marketingbase_connect_callback';
	const STATE_TRANSIENT = 'marketingbase_connect_state';

	/**
	 * Singleton instance.
	 *
	 * @var MarketingBase_Connect|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_Connect
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire up hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_marketingbase_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_marketingbase_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_' . self::CALLBACK_ACTION, array( $this, 'handle_callback' ) );
	}

	/**
	 * Step 1 — admin clicks "Connect". Mint a state nonce and top-level redirect
	 * the browser to the MarketingBase authorize/consent page.
	 *
	 * @return void
	 */
	public function handle_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketingbase' ) );
		}
		check_admin_referer( 'marketingbase_connect' );

		$state = wp_generate_password( 40, false );
		set_transient( self::STATE_TRANSIENT, $state, 15 * MINUTE_IN_SECONDS );

		// The address of the administrator who clicked Connect, so the sign-in
		// box on MarketingBase starts with it filled in. It is only a
		// convenience: MarketingBase still proves the address by emailing a
		// sign-in link to it, and never signs anyone in because a site named
		// their email.
		$user  = wp_get_current_user();
		$email = ( $user && is_email( $user->user_email ) ) ? $user->user_email : '';

		$args = array(
			'site'           => rawurlencode( home_url() ),
			'callback'       => rawurlencode( admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION ) ),
			'state'          => rawurlencode( $state ),
			'plugin_version' => rawurlencode( MARKETINGBASE_VERSION ),
		);
		if ( '' !== $email ) {
			$args['email'] = rawurlencode( $email );
		}
		$authorize_url = add_query_arg( $args, MarketingBase_Options::app_url() . '/connect/wordpress' );

		wp_redirect( $authorize_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external, user-initiated OAuth redirect to the configured MarketingBase host.
		exit;
	}

	/**
	 * Step 5 — the browser returns here (admin-post.php) with ?code&state. Verify
	 * state, exchange the one-time code for {pixel_key, connection_token}, persist,
	 * and redirect to the settings screen. Runs as a normal authenticated admin
	 * request, so the WP auth cookie applies without a REST nonce.
	 *
	 * @return void Always redirects.
	 */
	public function handle_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketingbase' ) );
		}

		// CSRF is enforced by matching `state` against the transient set at
		// initiate — there is no form nonce on this cross-site return redirect.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$expected = get_transient( self::STATE_TRANSIENT );
		delete_transient( self::STATE_TRANSIENT );

		if ( empty( $expected ) || empty( $state ) || ! hash_equals( (string) $expected, $state ) ) {
			$this->redirect_to_settings( 'state_mismatch' );
		}
		if ( '' === $code ) {
			$this->redirect_to_settings( 'missing_code' );
		}

		$response = wp_remote_post(
			MarketingBase_Options::api_url() . '/api/wordpress/connect/token/',
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'     => $code,
						'site_url' => home_url(),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->redirect_to_settings( 'exchange_failed' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $body ) || empty( $body['pixel_key'] ) ) {
			$this->redirect_to_settings( 'exchange_failed' );
		}

		$pixel_key = (string) $body['pixel_key'];
		if ( ! MarketingBase_Options::is_valid_pixel_key( $pixel_key ) ) {
			$this->redirect_to_settings( 'invalid_key' );
		}

		MarketingBase_Options::update(
			array(
				'pixel_key'        => $pixel_key,
				'connection_token' => isset( $body['connection_token'] ) ? (string) $body['connection_token'] : '',
				'workspace_name'   => isset( $body['workspace_name'] ) ? sanitize_text_field( (string) $body['workspace_name'] ) : '',
				'account_email'    => isset( $body['account_email'] ) ? sanitize_email( (string) $body['account_email'] ) : '',
				'workspace_uid'    => isset( $body['workspace_uid'] ) ? sanitize_text_field( (string) $body['workspace_uid'] ) : '',
				'pixel_host'       => isset( $body['pixel_host'] ) ? esc_url_raw( (string) $body['pixel_host'] ) : '',
				'status'           => 'connected',
				'connected_at'     => time(),
				'plugin_version'   => MARKETINGBASE_VERSION,
				// Who to credit as the author of a post MarketingBase writes.
				'connected_user_id' => get_current_user_id(),
			)
		);

		MarketingBase_Heartbeat::schedule();
		MarketingBase_Heartbeat::instance()->send(); // Immediate first heartbeat so the platform flips to healthy at once.

		// A store owner installed this to see orders beside the pixel, so when
		// WooCommerce is here, order tracking goes on with the same click. A
		// refusal (the plan's store limit, a store the API could not reach) is
		// shown beside the "connected" notice; the pixel is live either way.
		$notice = 'connected';
		$error  = '';
		if ( MarketingBase_WooCommerce::is_woocommerce_active() && ! MarketingBase_WooCommerce::is_enabled() ) {
			$error = MarketingBase_WooCommerce::instance()->enable();
			if ( '' === $error ) {
				$notice = 'connected_with_orders';
			}
		}

		$this->redirect_to_settings( $error, $notice );
	}

	/**
	 * Disconnect: best-effort notify the backend, then wipe local state.
	 *
	 * @return void
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'marketingbase' ) );
		}
		check_admin_referer( 'marketingbase_disconnect' );

		$token = MarketingBase_Options::get( 'connection_token' );
		if ( '' !== $token ) {
			wp_remote_post(
				MarketingBase_Options::api_url() . '/api/wordpress/disconnect/',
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

		// Tear down WooCommerce order tracking too (revokes the REST key, notifies
		// the backend) before wiping local state.
		MarketingBase_WooCommerce::instance()->teardown();

		MarketingBase_Heartbeat::unschedule();
		MarketingBase_Options::clear();

		$this->redirect_to_settings( '', 'disconnected' );
	}

	/**
	 * Redirect back to the plugin settings page with a status query flag.
	 *
	 * @param string $error   Optional error code.
	 * @param string $notice  Optional success code.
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
