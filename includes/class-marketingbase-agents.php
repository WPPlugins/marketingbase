<?php
/**
 * AI shopping agents: recognise the ones that prove who they are.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recognises AI agents that prove who they are, and lets them shop.
 *
 * ChatGPT's agent and Google's agent browse a store in a real browser and can
 * reach checkout. A user agent proves nothing (anyone can send "ChatGPT"), so
 * an agent counts as verified only by:
 *   - signature: a Web Bot Auth signature by a key the agent publishes
 *     (MarketingBase_Web_Bot_Auth). ChatGPT and, for some requests, Google;
 *   - ip: Google-Agent in the user agent AND an address in the ranges Google
 *     publishes for it. A scraper can copy the user agent but not the address.
 *
 * A verified request gets a cookie, signed with this site's secret salt, that
 * marks the browser as that agent for 30 minutes: agents do not sign every
 * request (the checkout's own background calls may go unsigned), and the
 * cookie is what lets the rest of the visit count. Nobody can make one without
 * the salt, so a scraper gets nothing from it.
 *
 * What being verified does:
 *   - the order the agent places is tagged with which agent placed it
 *     (_marketingbase_ai_agent) and counted on the settings page;
 *   - the pixel is told (lk('visitor', {ai_agent})) so MarketingBase shows
 *     the visit as an AI agent's and never sends it to an ad platform as a
 *     person's conversion; the page is marked uncacheable so that flag is
 *     never served to anyone else from a page cache;
 *   - only if the site owner turns it on: the checkout CAPTCHA of Simple
 *     Cloudflare Turnstile, reCAPTCHA for WooCommerce or hCaptcha is skipped.
 *     Any other plugin can ask marketingbase_verified_agent().
 *
 * Everything here runs only while the site is connected to MarketingBase.
 */
class MarketingBase_Agents {

	const COOKIE = 'marketingbase_agent';

	const COOKIE_TTL = 1800;

	const STATS_OPTION = 'marketingbase_agent_stats';

	const STATS_DAYS = 35;

	const META_AGENT = '_marketingbase_ai_agent';

	const META_PROOF = '_marketingbase_ai_agent_proof';

	const KEYS_TRANSIENT = 'marketingbase_agent_keys_';

	const RANGES_TRANSIENT = 'marketingbase_agent_ranges_';

	const GOOGLE_RANGES_URL = 'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json';

	/**
	 * Google's user-triggered agent ranges as published 2026-12-16, used only
	 * when the live list cannot be fetched.
	 */
	const GOOGLE_RANGES_SNAPSHOT = array(
		'2001:4860:c::/124',
		'2001:4860:c::10/124',
		'2001:4860:c::20/124',
		'2001:4860:c::30/124',
		'2001:4860:c::40/124',
		'2001:4860:c::50/124',
		'2001:4860:c::60/124',
		'2001:4860:c::70/124',
		'136.121.16.0/24',
		'136.121.24.0/21',
		'136.121.40.0/21',
		'136.122.0.0/16',
		'74.125.232.0/28',
		'74.125.232.16/28',
		'74.125.232.32/28',
		'74.125.232.48/28',
		'74.125.232.64/28',
		'74.125.232.80/28',
		'74.125.232.96/28',
		'74.125.232.112/28',
	);

	/**
	 * @var array|null|false The verified agent; false until worked out.
	 */
	private static $current = false;

	/**
	 * @var MarketingBase_Agents|null
	 */
	private static $instance = null;

	/**
	 * $_SERVER as it was when the plugin loaded. WordPress later adds slashes
	 * to every value (wp_magic_quotes, after plugins_loaded), and a signature
	 * covers the headers' exact bytes: "\"https://chatgpt.com\"" would never
	 * verify, and wp_unslash() on a value that was never slashed would strip
	 * backslashes the sender really sent.
	 *
	 * @var array|null
	 */
	private static $server = null;

	/**
	 * @return MarketingBase_Agents
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks that must exist before plugins_loaded: hCaptcha decides whether to
	 * load at all during plugins_loaded, earlier than marketingbase_init runs.
	 * Called when the plugin file loads. The callbacks do nothing until the
	 * site owner has turned the CAPTCHA skip on.
	 *
	 * @return void
	 */
	public static function register_early() {
		self::$server = $_SERVER;
		// Simple Cloudflare Turnstile: hides the widget and passes its check.
		add_filter( 'cfturnstile_whitelisted', array( __CLASS__, 'filter_captcha_allowlisted' ) );
		// reCAPTCHA for WooCommerce: the same.
		add_filter( 'rcfwc_whitelisted', array( __CLASS__, 'filter_captcha_allowlisted' ) );
		// hCaptcha for WordPress: not loaded at all for this request.
		add_filter( 'hcap_activate', array( __CLASS__, 'filter_hcaptcha_activate' ) );
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'persist' ), 1 );
		add_action( 'template_redirect', array( $this, 'keep_out_of_page_cache' ), 0 );
		add_action( 'template_redirect', array( $this, 'hide_captcha_widgets' ), 0 );
		add_action( 'wp_enqueue_scripts', array( $this, 'dequeue_captcha_scripts' ), 100 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'tag_classic_order' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'tag_order' ), 20 );
	}

	// ---- who is this? ------------------------------------------------------

	/**
	 * The agents we trust and how each proves itself.
	 *
	 * Each entry: name (shown to the site owner; not translated here, as this
	 * can run before translations may load), signature_agent (the https
	 * origin that publishes its keys), and optionally user_agent plus
	 * ip_ranges_url for an agent whose addresses are published.
	 *
	 * @return array<string,array>
	 */
	public static function agents() {
		$agents = array(
			'chatgpt' => array(
				'name'            => 'ChatGPT agent',
				'signature_agent' => 'https://chatgpt.com',
			),
			'google'  => array(
				'name'            => 'Google agent',
				'signature_agent' => 'https://agent.bot.goog',
				'user_agent'      => 'Google-Agent',
				'ip_ranges_url'   => self::GOOGLE_RANGES_URL,
			),
		);
		/**
		 * The AI agents this site recognises.
		 *
		 * @param array<string,array> $agents Slug => name, signature_agent and optionally
		 *                                    user_agent + ip_ranges_url.
		 */
		$agents = apply_filters( 'marketingbase_trusted_agents', $agents );
		$valid  = array();
		foreach ( (array) $agents as $slug => $agent ) {
			if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9_-]{1,32}$/', $slug ) || ! is_array( $agent ) ) {
				continue;
			}
			if ( empty( $agent['signature_agent'] ) || 0 !== strpos( $agent['signature_agent'], 'https://' ) ) {
				continue;
			}
			$agent['signature_agent'] = rtrim( $agent['signature_agent'], '/' );
			$agent['name']            = isset( $agent['name'] ) ? (string) $agent['name'] : $slug;
			$valid[ $slug ]           = $agent;
		}
		return $valid;
	}

	/**
	 * The agent shopping right now, if it proved who it is.
	 *
	 * @return array{agent:string,proof:string,fresh:bool}|null fresh is true when this
	 *         request carried the proof, false when it came from the cookie.
	 */
	public static function current() {
		if ( false !== self::$current ) {
			return self::$current;
		}
		self::$current = null;
		if ( ! MarketingBase_Options::is_connected() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return null;
		}
		$found = self::verify_request( null === self::$server ? wp_unslash( $_SERVER ) : self::$server );
		if ( null !== $found ) {
			self::$current = $found + array( 'fresh' => true );
			return self::$current;
		}
		$cookie = self::read_cookie();
		if ( null !== $cookie ) {
			self::$current = $cookie + array( 'fresh' => false );
		}
		return self::$current;
	}

	/**
	 * Check this request's own proof.
	 *
	 * @param array $server $_SERVER.
	 * @return array{agent:string,proof:string}|null
	 */
	public static function verify_request( array $server ) {
		$agents = self::agents();

		if ( ! empty( $server['HTTP_SIGNATURE_AGENT'] ) ) {
			$trusted = array();
			foreach ( $agents as $slug => $agent ) {
				$trusted[ $slug ] = $agent['signature_agent'];
			}
			$result = MarketingBase_Web_Bot_Auth::verify(
				self::request_from_server( $server ),
				time(),
				$trusted,
				array( __CLASS__, 'directory_keys' )
			);
			if ( null !== $result ) {
				return array(
					'agent' => $result['agent'],
					'proof' => 'signature',
				);
			}
		}

		$user_agent = isset( $server['HTTP_USER_AGENT'] ) ? (string) $server['HTTP_USER_AGENT'] : '';
		foreach ( $agents as $slug => $agent ) {
			if ( empty( $agent['user_agent'] ) || empty( $agent['ip_ranges_url'] ) ) {
				continue;
			}
			if ( '' === $user_agent || false === strpos( $user_agent, $agent['user_agent'] ) ) {
				continue;
			}
			$ip = MarketingBase_Ip_Ranges::client_ip( $server );
			if ( '' !== $ip && MarketingBase_Ip_Ranges::contains_any( $ip, self::ip_ranges( $agent['ip_ranges_url'] ) ) ) {
				return array(
					'agent' => $slug,
					'proof' => 'ip',
				);
			}
		}
		return null;
	}

	/**
	 * The request, shaped for MarketingBase_Web_Bot_Auth::verify().
	 *
	 * @param array $server $_SERVER.
	 * @return array
	 */
	public static function request_from_server( array $server ) {
		$uri     = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '/';
		$parts   = explode( '?', $uri, 2 );
		$headers = array();
		foreach ( $server as $name => $value ) {
			if ( 0 === strpos( $name, 'HTTP_' ) && is_string( $value ) ) {
				$headers[ strtolower( str_replace( '_', '-', substr( $name, 5 ) ) ) ] = $value;
			}
		}
		foreach ( array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ) as $name ) {
			if ( isset( $server[ $name ] ) && '' !== $server[ $name ] ) {
				$headers[ strtolower( str_replace( '_', '-', $name ) ) ] = (string) $server[ $name ];
			}
		}
		return array(
			'method'    => isset( $server['REQUEST_METHOD'] ) ? (string) $server['REQUEST_METHOD'] : 'GET',
			'scheme'    => is_ssl() ? 'https' : 'http',
			'authority' => isset( $server['HTTP_HOST'] ) ? (string) $server['HTTP_HOST'] : '',
			'path'      => $parts[0],
			'query'     => isset( $parts[1] ) ? $parts[1] : '',
			'headers'   => $headers,
		);
	}

	/**
	 * An agent's published keys, cached for an hour (five minutes after a
	 * failure, so a flood of bad signatures never turns into a flood of fetches).
	 * Only ever called with a trusted agent's origin.
	 *
	 * @param string $agent_url The agent's https origin.
	 * @return array|null The JWKS keys.
	 */
	public static function directory_keys( $agent_url ) {
		$cache_key = self::KEYS_TRANSIENT . md5( $agent_url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return isset( $cached['keys'] ) ? $cached['keys'] : null;
		}
		$response = wp_safe_remote_get(
			$agent_url . MarketingBase_Web_Bot_Auth::DIRECTORY_PATH,
			array(
				'timeout'             => 3,
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'headers'             => array( 'Accept' => 'application/http-message-signatures-directory+json, application/json' ),
			)
		);
		$keys = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && isset( $body['keys'] ) && is_array( $body['keys'] ) ) {
				$keys = $body['keys'];
			}
		}
		set_transient( $cache_key, array( 'keys' => $keys ), null === $keys ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		return $keys;
	}

	/**
	 * An agent's published address ranges, refreshed daily; the snapshot when
	 * Google's list cannot be fetched.
	 *
	 * @param string $url Ranges file (Google's JSON format).
	 * @return array<int,string>
	 */
	public static function ip_ranges( $url ) {
		$cache_key = self::RANGES_TRANSIENT . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return $cached;
		}
		$ranges   = array();
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 3,
				'redirection'         => 1,
				'limit_response_size' => 262144,
			)
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && isset( $body['prefixes'] ) && is_array( $body['prefixes'] ) ) {
				foreach ( $body['prefixes'] as $prefix ) {
					foreach ( array( 'ipv4Prefix', 'ipv6Prefix' ) as $field ) {
						if ( isset( $prefix[ $field ] ) && is_string( $prefix[ $field ] ) ) {
							$ranges[] = $prefix[ $field ];
						}
					}
				}
			}
		}
		if ( empty( $ranges ) ) {
			$ranges = self::GOOGLE_RANGES_URL === $url ? self::GOOGLE_RANGES_SNAPSHOT : array();
			set_transient( $cache_key, $ranges, HOUR_IN_SECONDS );
			return $ranges;
		}
		set_transient( $cache_key, $ranges, DAY_IN_SECONDS );
		return $ranges;
	}

	// ---- the cookie ------------------------------------------------------

	/**
	 * On a request that carried proof: renew the cookie, and count the visit
	 * if the browser did not already have one.
	 *
	 * @return void
	 */
	public function persist() {
		$current = self::current();
		if ( null === $current || ! $current['fresh'] ) {
			return;
		}
		$known = self::read_cookie();
		if ( null === $known || $known['agent'] !== $current['agent'] ) {
			self::count( $current['agent'], 'visits', 0, $current['proof'] );
			/**
			 * An AI agent proved who it is at the start of a visit.
			 *
			 * @param string $agent Agent slug, e.g. chatgpt.
			 * @param string $proof signature or ip.
			 */
			do_action( 'marketingbase_verified_agent', $current['agent'], $current['proof'] );
		}
		if ( headers_sent() ) {
			return;
		}
		$expires = time() + self::COOKIE_TTL;
		$payload = $current['agent'] . '|' . $current['proof'] . '|' . $expires;
		setcookie(
			self::COOKIE,
			$payload . '|' . self::mac( $payload ),
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * @return array{agent:string,proof:string}|null
	 */
	private static function read_cookie() {
		if ( empty( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return null;
		}
		$parts = explode( '|', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		if ( 4 !== count( $parts ) ) {
			return null;
		}
		list( $agent, $proof, $expires, $mac ) = $parts;
		if ( ! hash_equals( self::mac( $agent . '|' . $proof . '|' . $expires ), $mac ) ) {
			return null;
		}
		if ( ! ctype_digit( $expires ) || (int) $expires < time() || ! isset( self::agents()[ $agent ] ) ) {
			return null;
		}
		if ( 'signature' !== $proof && 'ip' !== $proof ) {
			return null;
		}
		return array(
			'agent' => $agent,
			'proof' => $proof,
		);
	}

	/**
	 * @param string $payload agent|proof|expires.
	 * @return string
	 */
	private static function mac( $payload ) {
		return hash_hmac( 'sha256', 'marketingbase-agent|' . $payload, wp_salt( 'auth' ) );
	}

	// ---- page cache, CAPTCHA, orders ---------------------------------------

	/**
	 * A page printed for an agent tells the pixel so; it must never be cached
	 * and served to a person.
	 *
	 * @return void
	 */
	public function keep_out_of_page_cache() {
		if ( null === self::current() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared "do not cache this page" signal page-cache plugins read.
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether this request may skip the CAPTCHA.
	 *
	 * @return bool
	 */
	public static function skip_captcha() {
		return (bool) MarketingBase_Options::get( 'agents_skip_captcha', false ) && null !== self::current();
	}

	/**
	 * @param bool $allowlisted The CAPTCHA plugin's own answer.
	 * @return bool
	 */
	public static function filter_captcha_allowlisted( $allowlisted ) {
		return $allowlisted || self::skip_captcha();
	}

	/**
	 * @param bool $activate hCaptcha's own answer.
	 * @return bool
	 */
	public static function filter_hcaptcha_activate( $activate ) {
		return $activate && ! self::skip_captcha();
	}

	/**
	 * reCAPTCHA for WooCommerce skips its check for an allow-listed visitor but
	 * still draws the "I'm not a robot" box, and an agent that meets one may
	 * stop and hand back to its user. Take its checkout boxes off the page.
	 * (Turnstile and hCaptcha draw nothing for a visitor they skip.)
	 *
	 * @return void
	 */
	public function hide_captcha_widgets() {
		if ( ! self::skip_captcha() || ! function_exists( 'rcfwc_whitelisted' ) ) {
			return;
		}
		global $wp_filter;
		$callbacks = array( 'rcfwc_field_checkout', 'rcfwc_render_pre_block', 'rcfwc_render_post_block' );
		foreach ( (array) $wp_filter as $hook => $handlers ) {
			if ( ! is_object( $handlers ) || empty( $handlers->callbacks ) ) {
				continue;
			}
			foreach ( $handlers->callbacks as $priority => $entries ) {
				foreach ( $entries as $entry ) {
					if ( is_string( $entry['function'] ) && in_array( $entry['function'], $callbacks, true ) ) {
						remove_filter( $hook, $entry['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * And its scripts, which would draw any box left over.
	 *
	 * @return void
	 */
	public function dequeue_captcha_scripts() {
		if ( ! self::skip_captcha() || ! function_exists( 'rcfwc_whitelisted' ) ) {
			return;
		}
		wp_dequeue_script( 'recaptcha' );
		wp_dequeue_script( 'rcfwc-js' );
	}

	/**
	 * The CAPTCHA plugins on this site that the skip works with.
	 *
	 * @return array<int,string> Their names.
	 */
	public static function supported_captchas() {
		$found = array();
		if ( function_exists( 'cfturnstile_whitelisted' ) ) {
			$found[] = 'Simple Cloudflare Turnstile';
		}
		if ( function_exists( 'rcfwc_whitelisted' ) ) {
			$found[] = 'reCAPTCHA for WooCommerce';
		}
		if ( function_exists( 'hcaptcha' ) || class_exists( 'HCaptcha\Main' ) ) {
			$found[] = 'hCaptcha';
		}
		return $found;
	}

	/**
	 * Classic checkout.
	 *
	 * @param int   $order_id    Order id.
	 * @param array $posted_data Checkout POST (unused).
	 * @param mixed $order       The WC_Order.
	 * @return void
	 */
	public function tag_classic_order( $order_id, $posted_data, $order ) {
		$this->tag_order( $order );
	}

	/**
	 * Mark the order with the agent that placed it, and count it.
	 *
	 * @param mixed $order The WC_Order.
	 * @return void
	 */
	public function tag_order( $order ) {
		$current = self::current();
		if ( null === $current || ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::META_AGENT ) ) {
			return; // Already tagged (both hooks can fire for one order).
		}
		$order->update_meta_data( self::META_AGENT, $current['agent'] );
		$order->update_meta_data( self::META_PROOF, $current['proof'] );
		$order->save();
		self::count( $current['agent'], 'orders', (float) $order->get_total(), $current['proof'] );
	}

	// ---- counts ------------------------------------------------------------

	/**
	 * Count a verified visit or an order on today's row.
	 *
	 * @param string $agent   Agent slug.
	 * @param string $what    visits or orders.
	 * @param float  $revenue Order total, for orders.
	 * @param string $proof   signature or ip.
	 * @return void
	 */
	private static function count( $agent, $what, $revenue, $proof ) {
		$stats = get_option( self::STATS_OPTION, array() );
		if ( ! is_array( $stats ) || ! isset( $stats['days'] ) || ! is_array( $stats['days'] ) ) {
			$stats = array( 'days' => array() );
		}
		$day = gmdate( 'Y-m-d' );
		if ( ! isset( $stats['days'][ $day ][ $agent ] ) ) {
			$stats['days'][ $day ][ $agent ] = array(
				'visits'  => 0,
				'orders'  => 0,
				'revenue' => 0.0,
			);
		}
		++$stats['days'][ $day ][ $agent ][ $what ];
		if ( 'orders' === $what ) {
			$stats['days'][ $day ][ $agent ]['revenue'] += $revenue;
		}
		$stats['last'] = array(
			'agent' => $agent,
			'proof' => $proof,
			'at'    => time(),
		);
		$cutoff = gmdate( 'Y-m-d', time() - self::STATS_DAYS * DAY_IN_SECONDS );
		foreach ( array_keys( $stats['days'] ) as $old ) {
			if ( $old < $cutoff ) {
				unset( $stats['days'][ $old ] );
			}
		}
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Totals per agent over the last $days days.
	 *
	 * @param int $days Window.
	 * @return array{agents:array<string,array>,last:array|null}
	 */
	public static function totals( $days = 30 ) {
		$stats  = get_option( self::STATS_OPTION, array() );
		$out    = array();
		$cutoff = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		if ( is_array( $stats ) && isset( $stats['days'] ) && is_array( $stats['days'] ) ) {
			foreach ( $stats['days'] as $day => $agents ) {
				if ( $day < $cutoff || ! is_array( $agents ) ) {
					continue;
				}
				foreach ( $agents as $agent => $row ) {
					if ( ! isset( $out[ $agent ] ) ) {
						$out[ $agent ] = array(
							'visits'  => 0,
							'orders'  => 0,
							'revenue' => 0.0,
						);
					}
					$out[ $agent ]['visits']  += (int) $row['visits'];
					$out[ $agent ]['orders']  += (int) $row['orders'];
					$out[ $agent ]['revenue'] += (float) $row['revenue'];
				}
			}
		}
		return array(
			'agents' => $out,
			'last'   => ( is_array( $stats ) && isset( $stats['last'] ) ) ? $stats['last'] : null,
		);
	}
}
