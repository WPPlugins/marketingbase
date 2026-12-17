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
 * the `script_loader_tag` filter.
 *
 * Before the loader, a small inline script queues lk('visitor', {signed_in})
 * on the stub: whether the person browsing is logged in to WordPress, so
 * MarketingBase Insights can show signed-in visitors apart from everyone
 * else. Queued, it reaches the loader before its first page_view. Only a yes
 * or no is printed, never who the person is. Page caches do not store or serve
 * pages for logged-in users, so a cached page is a logged-out page and says
 * so. Sites can turn it off with the `marketingbase_send_signed_in` filter.
 *
 * When an AI agent has proved who it is (MarketingBase_Agents), the same call
 * carries ai_agent, e.g. lk('visitor', {signed_in:false, ai_agent:"chatgpt"}),
 * so MarketingBase counts the visit as the agent's and never sends it to an ad
 * platform as a person's. Such a page is kept out of page caches
 * (MarketingBase_Agents::keep_out_of_page_cache), so the flag is never served
 * to anyone else.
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

		/**
		 * Whether to tell the pixel if the visitor is logged in to WordPress.
		 *
		 * @param bool $send Default true.
		 */
		$signed_in = apply_filters( 'marketingbase_send_signed_in', true ) ? is_user_logged_in() : null;
		$agent     = MarketingBase_Agents::current();
		$script    = self::visitor_script( $signed_in, null === $agent ? '' : $agent['agent'] );
		if ( '' !== $script ) {
			wp_add_inline_script( self::HANDLE, $script, 'before' );
		}
	}

	/**
	 * The inline script that queues lk('visitor', {...}) before the loader.
	 *
	 * @param bool|null $signed_in Whether the visitor is logged in; null leaves it out.
	 * @param string    $ai_agent  The verified agent's slug, or ''.
	 * @return string '' when there is nothing to say.
	 */
	public static function visitor_script( $signed_in, $ai_agent = '' ) {
		$fields = array();
		if ( null !== $signed_in ) {
			$fields[] = 'signed_in:' . ( $signed_in ? 'true' : 'false' );
		}
		if ( '' !== $ai_agent && preg_match( '/^[a-z0-9_-]{1,32}$/', $ai_agent ) ) {
			$fields[] = 'ai_agent:"' . $ai_agent . '"';
		}
		if ( empty( $fields ) ) {
			return '';
		}
		return 'window.lk=window.lk||function(){(window.lk.q=window.lk.q||[]).push(arguments)};'
			. 'window.lk("visitor",{' . implode( ',', $fields ) . '});';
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
		// $tag also holds the inline "before" script (the visitor stub). It gets
		// the same attributes: browsers ignore async on an inline script, and
		// data-cfasync keeps Rocket Loader from running it after the loader.
		return str_replace( '<script ', '<script data-cfasync="false" async ', $tag );
	}
}
