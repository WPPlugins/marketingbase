<?php
/**
 * Enqueues the Universal Pixel loader into the site <head>.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the MarketingBase Universal Pixel via wp_enqueue_script().
 *
 * The loader must (per the platform's buildPixelSnippet / api pixel_code
 * contract):
 *   - keep its URL in a real `src` attribute (front-end optimizers restore an
 *     external src but can block inline blobs), and
 *   - carry `data-cfasync="false"` (kept out of Cloudflare Rocket Loader).
 *
 * We enqueue it as an external script (so it is registered the WordPress way,
 * not printed by hand) and add the `async` + `data-cfasync` attributes through
 * the `script_loader_tag` filter. The optional early-queue inline stub is
 * omitted — the loader self-initializes (drains window.lk.q, fires page_view).
 */
class MarketingBase_Pixel {

	const HANDLE = 'marketingbase-pixel';

	/**
	 * @var MarketingBase_Pixel|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_Pixel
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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( $this, 'filter_loader_tag' ), 10, 2 );
	}

	/**
	 * Enqueue the external loader in the <head> when connected.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! MarketingBase_Options::is_connected() ) {
			return;
		}
		$pixel_key = MarketingBase_Options::get( 'pixel_key' );
		if ( ! MarketingBase_Options::is_valid_pixel_key( $pixel_key ) ) {
			return;
		}

		$src = MarketingBase_Options::pixel_host() . '/pixel/' . $pixel_key . '.js';
		// In the <head> (in_footer = false). The version is the plugin's: the
		// loader itself is versioned by MarketingBase and ignores the parameter.
		wp_enqueue_script( self::HANDLE, $src, array(), MARKETINGBASE_VERSION, false );
	}

	/**
	 * Add `data-cfasync="false"` and `async` to our loader tag only.
	 *
	 * @param string $tag    The full <script> tag markup.
	 * @param string $handle The registered handle for this script.
	 * @return string
	 */
	public function filter_loader_tag( $tag, $handle ) {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		return str_replace( '<script ', '<script data-cfasync="false" async ', $tag );
	}
}
