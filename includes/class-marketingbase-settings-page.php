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
		add_action( 'admin_post_marketingbase_agents_save', array( $this, 'handle_agents_save' ) );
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

				<?php $this->render_agents( $settings ); ?>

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
	 * The "AI shopping agents" section: what verified agents did here lately,
	 * and the switch that lets them past the CAPTCHA.
	 *
	 * @param array<string,mixed> $settings Current settings.
	 * @return void
	 */
	private function render_agents( $settings ) {
		$totals   = MarketingBase_Agents::totals( 30 );
		$agents   = MarketingBase_Agents::agents();
		$captchas = MarketingBase_Agents::supported_captchas();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		?>
		<hr style="margin:24px 0;" />
		<h2 style="font-size:1.1rem;"><?php esc_html_e( 'AI shopping agents', 'marketingbase' ); ?></h2>
		<p class="description" style="max-width:640px;">
			<?php esc_html_e( 'ChatGPT\'s agent and Google\'s agent can browse your store and buy for their user. Anyone can claim to be one in a user agent, so MarketingBase only counts an agent that proves it: a signature made with the key the agent publishes, or for Google\'s agent, a visit from the addresses Google publishes for it. Their visits are kept out of the conversions sent to your ad platforms, and their orders are marked with the agent that placed them.', 'marketingbase' ); ?>
		</p>

		<table class="widefat striped" style="max-width:640px;margin-top:12px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Last 30 days', 'marketingbase' ); ?></th>
					<th><?php esc_html_e( 'Verified visits', 'marketingbase' ); ?></th>
					<th><?php esc_html_e( 'Orders', 'marketingbase' ); ?></th>
					<th><?php esc_html_e( 'Sales', 'marketingbase' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $agents as $slug => $agent ) : ?>
					<?php
					$row = isset( $totals['agents'][ $slug ] ) ? $totals['agents'][ $slug ] : array(
						'visits'  => 0,
						'orders'  => 0,
						'revenue' => 0.0,
					);
					?>
					<tr>
						<td><?php echo esc_html( $this->agent_label( $slug, $agent['name'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['visits'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
						<td><?php echo esc_html( trim( number_format_i18n( $row['revenue'], 2 ) . ' ' . $currency ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $totals['last'] ) && isset( $agents[ $totals['last']['agent'] ] ) ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: agent name, 2: how long ago, e.g. "3 hours". */
					esc_html__( 'Last verified: %1$s, %2$s ago.', 'marketingbase' ),
					esc_html( $this->agent_label( $totals['last']['agent'], $agents[ $totals['last']['agent'] ]['name'] ) ),
					esc_html( human_time_diff( (int) $totals['last']['at'] ) )
				);
				?>
			</p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;max-width:640px;">
			<input type="hidden" name="action" value="marketingbase_agents_save" />
			<?php wp_nonce_field( 'marketingbase_agents_save' ); ?>
			<label>
				<input type="checkbox" name="agents_skip_captcha" value="1" <?php checked( ! empty( $settings['agents_skip_captcha'] ) ); ?> />
				<?php esc_html_e( 'Let verified AI shopping agents skip the CAPTCHA', 'marketingbase' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'A CAPTCHA at checkout stops AI agents as well as bots, so those sales never happen. With this on, an agent that has proved who it is does not see the CAPTCHA; everyone else, including anything that only claims to be an agent, still does.', 'marketingbase' ); ?>
			</p>
			<p class="description">
				<?php if ( empty( $captchas ) ) : ?>
					<?php esc_html_e( 'This works with Simple Cloudflare Turnstile, reCAPTCHA for WooCommerce and hCaptcha. None of them is active on this site. Other plugins can ask marketingbase_verified_agent().', 'marketingbase' ); ?>
				<?php else : ?>
					<?php
					printf(
						/* translators: %s: names of CAPTCHA plugins, e.g. "Simple Cloudflare Turnstile". */
						esc_html__( 'Works with your CAPTCHA plugin: %s.', 'marketingbase' ),
						esc_html( implode( ', ', $captchas ) )
					);
					?>
				<?php endif; ?>
				<?php esc_html_e( 'A firewall in front of your site, such as Cloudflare\'s bot settings, can still block agents before they reach WordPress.', 'marketingbase' ); ?>
			</p>
			<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Save', 'marketingbase' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * @param string $slug Agent slug.
	 * @param string $name Its untranslated name.
	 * @return string
	 */
	private function agent_label( $slug, $name ) {
		if ( 'chatgpt' === $slug ) {
			return __( 'ChatGPT agent', 'marketingbase' );
		}
		if ( 'google' === $slug ) {
			return __( 'Google agent', 'marketingbase' );
		}
		return $name;
	}

	/**
	 * Save the AI shopping agent switch.
	 *
	 * @return void
	 */
	public function handle_agents_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'marketingbase' ) );
		}
		check_admin_referer( 'marketingbase_agents_save' );
		MarketingBase_Options::update( array( 'agents_skip_captcha' => ! empty( $_POST['agents_skip_captcha'] ) ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                 => self::PAGE_SLUG,
					'marketingbase_notice' => 'agents_saved',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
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
		} elseif ( 'agents_saved' === $notice ) {
			$this->notice( 'success', __( 'AI shopping agent settings saved.', 'marketingbase' ) );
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
