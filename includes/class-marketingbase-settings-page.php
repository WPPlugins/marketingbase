<?php
/**
 * Admin settings screen: Connect / Connected state UI.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Settings → MarketingBase page.
 */
class MarketingBase_Settings_Page {

	const PAGE_SLUG = 'marketingbase';

	/**
	 * @var MarketingBase_Settings_Page|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_Settings_Page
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
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'suggest_privacy_policy_text' ) );
		add_action( 'admin_notices', array( $this, 'render_flash' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MARKETINGBASE_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * @return void
	 */
	public function add_menu() {
		$hook = add_options_page(
			__( 'MarketingBase', 'marketingbase' ),
			__( 'MarketingBase', 'marketingbase' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'refresh_status' ) );
		}
	}

	/**
	 * Before the page draws, ask MarketingBase whether this site and its store
	 * are still connected there, so a disconnect made in the MarketingBase app
	 * shows here at once rather than at the next hourly heartbeat. At most once
	 * a minute, with a short timeout: an unreachable API leaves the page as it
	 * was, never blank.
	 *
	 * @return void
	 */
	public function refresh_status() {
		if ( ! current_user_can( 'manage_options' ) || ! MarketingBase_Options::is_connected() ) {
			return;
		}
		$last = (int) MarketingBase_Options::get( 'last_heartbeat_at', 0 );
		if ( time() - $last < MINUTE_IN_SECONDS ) {
			return;
		}
		MarketingBase_Heartbeat::instance()->send( 5 );
	}

	/**
	 * Say once, on the next admin page, what MarketingBase changed from its side.
	 *
	 * @return void
	 */
	public function render_flash() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code = MarketingBase_Options::take_flash();
		if ( 'remote_disconnected' === $code ) {
			$this->notice( 'warning', __( 'This site was disconnected in MarketingBase, so the pixel has stopped and WooCommerce order tracking is off. Connect again from Settings → MarketingBase to resume.', 'marketingbase' ) );
		} elseif ( 'wc_remote_off' === $code ) {
			$this->notice( 'warning', __( 'WooCommerce order tracking was turned off in MarketingBase, so orders no longer sync and the API key MarketingBase used has been removed. The pixel is still on. Click Enable order tracking to turn it back on.', 'marketingbase' ) );
		}
	}

	/**
	 * Offer wording for the site's privacy policy (Settings → Privacy → Policy
	 * guide). The site owner decides whether to use it.
	 *
	 * @return void
	 */
	public function suggest_privacy_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __(
			'This site uses MarketingBase to measure visits and the results of its advertising. The MarketingBase pixel records the pages visitors view, shopping actions such as viewing a product, adding it to the cart, starting checkout and searching, the advertising click identifiers and campaign parameters in the address of the page a visitor arrives on, and the visitor\'s IP address and browser details. For the length of a browser session those click identifiers and campaign parameters are kept in the browser and in a session cookie, and when an order is placed they are saved with the order. At checkout a one-way hash of the customer\'s email address is sent to MarketingBase, so that a purchase can be matched to the visit that led to it; the address itself is not sent by the pixel. Orders, including customer and billing details, are shared with MarketingBase so that sales can be reported and matched to advertising. This data is processed by MarketingBase, operated by Link Clicks Inc. See https://www.marketingbase.app/privacy.',
			'marketingbase'
		);
		wp_add_privacy_policy_content( 'MarketingBase', wp_kses_post( wpautop( esc_html( $text ), false ) ) );
	}

	/**
	 * Add a "Settings" link on the Plugins list row.
	 *
	 * @param array<int,string> $links Existing action links.
	 * @return array<int,string>
	 */
	public function action_links( $links ) {
		$url  = admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'marketingbase' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->render_notices();

		$connected   = MarketingBase_Options::is_connected();
		$settings    = MarketingBase_Options::all();
		$dashboard   = MarketingBase_Options::app_url() . '/connections';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'MarketingBase', 'marketingbase' ); ?></h1>

			<?php if ( ! $connected ) : ?>

				<p style="max-width:640px;">
					<?php esc_html_e( 'Connect this site to MarketingBase: the Universal Pixel goes on every page, and if WooCommerce is installed your orders are matched to the ads that brought them. Click Connect to sign in or create a free account — no code to copy.', 'marketingbase' ); ?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="marketingbase_connect" />
					<?php wp_nonce_field( 'marketingbase_connect' ); ?>
					<p>
						<button type="submit" class="button button-primary button-hero">
							<?php esc_html_e( 'Connect to MarketingBase', 'marketingbase' ); ?>
						</button>
					</p>
				</form>

			<?php else : ?>

				<div class="notice notice-success inline" style="max-width:640px;">
					<p style="font-size:14px;">
						<strong><?php esc_html_e( 'Connected', 'marketingbase' ); ?></strong>
						<?php if ( '' !== $settings['account_email'] ) : ?>
							&mdash; <?php echo esc_html( $settings['account_email'] ); ?>
						<?php endif; ?>
						<?php if ( '' !== $settings['workspace_name'] ) : ?>
							&middot; <?php echo esc_html( $settings['workspace_name'] ); ?>
						<?php endif; ?>
					</p>
				</div>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Pixel key', 'marketingbase' ); ?></th>
						<td><code><?php echo esc_html( $settings['pixel_key'] ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'marketingbase' ); ?></th>
						<td><?php esc_html_e( 'The pixel is active on every page of this site.', 'marketingbase' ); ?></td>
					</tr>
				</table>

				<p>
					<a href="<?php echo esc_url( $dashboard ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Open MarketingBase', 'marketingbase' ); ?> &rarr;
					</a>
				</p>

				<?php if ( MarketingBase_WooCommerce::is_woocommerce_active() ) : ?>
					<hr style="margin:24px 0;" />
					<h2 style="font-size:1.1rem;"><?php esc_html_e( 'WooCommerce order tracking', 'marketingbase' ); ?></h2>
					<?php if ( MarketingBase_WooCommerce::is_enabled() ) : ?>
						<p class="description" style="max-width:640px;">
							<?php esc_html_e( 'Order tracking is on. Purchases sync to MarketingBase with ad attribution, and checkout captures click IDs and UTMs.', 'marketingbase' ); ?>
						</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="marketingbase_wc_disable" />
							<?php wp_nonce_field( 'marketingbase_wc_disable' ); ?>
							<button type="submit" class="button button-secondary">
								<?php esc_html_e( 'Turn off order tracking', 'marketingbase' ); ?>
							</button>
						</form>
					<?php else : ?>
						<p class="description" style="max-width:640px;">
							<?php esc_html_e( 'WooCommerce is installed but order tracking is off. Turn it on to sync purchases (with revenue and ad attribution) to MarketingBase. This creates a WooCommerce API key for MarketingBase and adds attribution to your checkout.', 'marketingbase' ); ?>
						</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="marketingbase_wc_enable" />
							<?php wp_nonce_field( 'marketingbase_wc_enable' ); ?>
							<button type="submit" class="button button-primary">
								<?php esc_html_e( 'Enable order tracking', 'marketingbase' ); ?>
							</button>
						</form>
					<?php endif; ?>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:24px;">
					<input type="hidden" name="action" value="marketingbase_disconnect" />
					<?php wp_nonce_field( 'marketingbase_disconnect' ); ?>
					<button type="submit" class="button button-secondary"
						onclick="return confirm('<?php echo esc_js( __( 'Disconnect this site from MarketingBase? The pixel will stop tracking.', 'marketingbase' ) ); ?>');">
						<?php esc_html_e( 'Disconnect', 'marketingbase' ); ?>
					</button>
				</form>

			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render success/error admin notices driven by the redirect query flags.
	 *
	 * @return void
	 */
	private function render_notices() {
		// Read-only display flags set by our own redirects; no state change here.
		$notice = isset( $_GET['marketingbase_notice'] ) ? sanitize_key( wp_unslash( $_GET['marketingbase_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error  = isset( $_GET['marketingbase_error'] ) ? sanitize_key( wp_unslash( $_GET['marketingbase_error'] ) ) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'connected' === $notice ) {
			$this->notice( 'success', __( 'Your site is now connected to MarketingBase. The pixel is live.', 'marketingbase' ) );
		} elseif ( 'connected_with_orders' === $notice ) {
			$this->notice( 'success', __( 'Your site is now connected to MarketingBase. The pixel is live, and WooCommerce order tracking is on: recent orders are importing now.', 'marketingbase' ) );
		} elseif ( 'disconnected' === $notice ) {
			$this->notice( 'info', __( 'This site has been disconnected from MarketingBase.', 'marketingbase' ) );
		} elseif ( 'wc_enabled' === $notice ) {
			$this->notice( 'success', __( 'WooCommerce order tracking is on. Recent orders are importing now.', 'marketingbase' ) );
		} elseif ( 'wc_disabled' === $notice ) {
			$this->notice( 'info', __( 'WooCommerce order tracking has been turned off.', 'marketingbase' ) );
		}

		if ( '' !== $error ) {
			$messages = array(
				'state_mismatch'   => __( 'The connection request could not be verified. Please try connecting again.', 'marketingbase' ),
				'missing_code'     => __( 'MarketingBase did not return an authorization code. Please try again.', 'marketingbase' ),
				'exchange_failed'  => __( 'We could not complete the connection with MarketingBase. Please try again.', 'marketingbase' ),
				'invalid_key'      => __( 'MarketingBase returned an invalid pixel key. Please try again.', 'marketingbase' ),
				'wc_not_connected' => __( 'Connect your site to MarketingBase first, then enable order tracking.', 'marketingbase' ),
				'wc_inactive'      => __( 'WooCommerce is not active on this site.', 'marketingbase' ),
				'wc_keygen_failed' => __( 'Could not create a WooCommerce API key. Please try again.', 'marketingbase' ),
				'wc_connect_failed' => __( 'Could not enable order tracking with MarketingBase. Please try again.', 'marketingbase' ),
				'wc_plan_limit'     => __( 'Order tracking was not turned on: your MarketingBase plan has no room for another store. Open MarketingBase to upgrade, then click Enable order tracking.', 'marketingbase' ),
			);
			$msg = isset( $messages[ $error ] ) ? $messages[ $error ] : __( 'Something went wrong connecting to MarketingBase. Please try again.', 'marketingbase' );
			$this->notice( 'error', $msg );
		}
	}

	/**
	 * @param string $type    success|error|warning|info.
	 * @param string $message Already-translated message.
	 * @return void
	 */
	private function notice( $type, $message ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}
}
