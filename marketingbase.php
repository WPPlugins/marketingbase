<?php
/**
 * Plugin Name:       MarketingBase
 * Description:       Connect this site to MarketingBase in one click: the Universal Pixel on every page, WooCommerce orders matched to your ads, no code to copy.
 * Version:           1.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            MarketingBase
 * Author URI:        https://www.marketingbase.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       marketingbase
 *
 * @package MarketingBase
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MARKETINGBASE_VERSION', '1.1.0' );
define( 'MARKETINGBASE_PLUGIN_FILE', __FILE__ );
define( 'MARKETINGBASE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MARKETINGBASE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// The MarketingBase web app (authorize/consent page), the API, and the pixel
// host. Each is overridable for a staging or local backend via a wp-config
// constant (MARKETINGBASE_APP_URL / MARKETINGBASE_API_URL /
// MARKETINGBASE_PIXEL_HOST) or the matching filter (`marketingbase_app_url`,
// `marketingbase_api_url`, `marketingbase_pixel_host`).
if ( ! defined( 'MARKETINGBASE_DEFAULT_APP_URL' ) ) {
	define( 'MARKETINGBASE_DEFAULT_APP_URL', 'https://www.marketingbase.app' );
}
if ( ! defined( 'MARKETINGBASE_DEFAULT_API_URL' ) ) {
	define( 'MARKETINGBASE_DEFAULT_API_URL', 'https://api.marketingbase.app' );
}
if ( ! defined( 'MARKETINGBASE_DEFAULT_PIXEL_HOST' ) ) {
	define( 'MARKETINGBASE_DEFAULT_PIXEL_HOST', 'https://pixel.marketingbase.app' );
}

require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-options.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-connect.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-pixel.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-heartbeat.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-woocommerce.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-events.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-content.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-settings-page.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-structured-fields.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-web-bot-auth.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-ip-ranges.php';
require_once MARKETINGBASE_PLUGIN_DIR . 'includes/class-marketingbase-agents.php';

// Before plugins_loaded: hCaptcha decides whether to load during it.
MarketingBase_Agents::register_early();

/**
 * The AI agent shopping on this request, if it proved who it is (a Web Bot
 * Auth signature, or Google's published addresses), else null. For CAPTCHA,
 * fraud and firewall plugins that want to let verified agents through.
 *
 * @return string|null Agent slug: chatgpt or google.
 */
function marketingbase_verified_agent() {
	$current = MarketingBase_Agents::current();
	return null === $current ? null : $current['agent'];
}

/**
 * Boot the plugin once WordPress has loaded.
 *
 * @return void
 */
function marketingbase_init() {
	MarketingBase_Connect::instance()->register();
	MarketingBase_Pixel::instance()->register();
	MarketingBase_Heartbeat::instance()->register();
	MarketingBase_WooCommerce::instance()->register();
	MarketingBase_WooCommerce::register_activation_watch();
	MarketingBase_Events::instance()->register();
	MarketingBase_Content::instance()->register();
	MarketingBase_Agents::instance()->register();

	if ( is_admin() ) {
		MarketingBase_Settings_Page::instance()->register();
	}
}
add_action( 'plugins_loaded', 'marketingbase_init' );

/**
 * Take over from the plugin's earlier name, "LinkClicks Universal Pixel".
 *
 * A site that had it installed keeps its connection: the settings row moves to
 * this plugin's option, the old plugin is deactivated so the pixel is not
 * printed twice, and its cron hook is cleared. A site that never had it is
 * untouched.
 *
 * @return void
 */
function marketingbase_adopt_legacy_install() {
	$legacy = get_option( 'lcup_settings' );
	if ( is_array( $legacy ) && false === get_option( MarketingBase_Options::OPTION_KEY ) ) {
		update_option( MarketingBase_Options::OPTION_KEY, $legacy, false );
	}
	if ( false !== $legacy ) {
		delete_option( 'lcup_settings' );
	}
	delete_transient( 'lcup_connect_state' );
	wp_clear_scheduled_hook( 'lcup_heartbeat_event' );

	if ( ! function_exists( 'deactivate_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	deactivate_plugins( 'linkclicks-universal-pixel/linkclicks-universal-pixel.php', true );
}

/**
 * Activation: adopt an older install, then schedule the heartbeat cron.
 *
 * @return void
 */
function marketingbase_activate() {
	marketingbase_adopt_legacy_install();
	MarketingBase_Heartbeat::schedule();
}
register_activation_hook( __FILE__, 'marketingbase_activate' );

/**
 * Deactivation: clear the scheduled heartbeat (credentials are left intact so a
 * reactivation resumes without re-connecting; full removal happens in uninstall.php).
 *
 * @return void
 */
function marketingbase_deactivate() {
	MarketingBase_Heartbeat::unschedule();
}
register_deactivation_hook( __FILE__, 'marketingbase_deactivate' );
