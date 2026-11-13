<?php
/**
 * WooCommerce shopping events for the pixel: the steps between a page view and
 * an order.
 *
 * Sent from the browser through the pixel, the same way a hand-tagged site
 * would call `lk('track', ...)`:
 *
 *   view_content       a product page is viewed
 *   add_to_cart        an item is added (product page, shop page button, blocks)
 *   initiate_checkout  the checkout page opens
 *   search             a search is run
 *
 * Purchase is deliberately NOT sent from here. MarketingBase receives every
 * order from the store itself (the order webhook), with the real total, and
 * matches it to the visit. A second purchase from the browser would count the
 * sale twice, and would be lost whenever a shopper closes the thank-you page
 * early or blocks scripts.
 *
 * Nothing in this file decides consent. The pixel loader reads the visitor's
 * decision from the site's consent manager and stamps it on every event.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects shopping events and prints them for the pixel.
 */
class MarketingBase_Events {

	const HANDLE = 'marketingbase-events';

	/** WooCommerce session key holding add-to-cart events not yet sent. */
	const SESSION_KEY = 'marketingbase_pending_events';

	/**
	 * Key under which add-to-cart events ride back on WooCommerce's AJAX
	 * "added to cart" response. Fragments are a selector => HTML map; this is a
	 * selector that matches no element, so WooCommerce's own script ignores it.
	 */
	const FRAGMENT_KEY = 'marketingbase_events';

	/**
	 * @var MarketingBase_Events|null
	 */
	private static $instance = null;

	/**
	 * @return MarketingBase_Events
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
		if ( ! MarketingBase_WooCommerce::is_woocommerce_active() || ! MarketingBase_Options::is_connected() ) {
			return;
		}
		add_action( 'woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 4 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'add_fragment' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	// ---- add to cart -----------------------------------------------------

	/**
	 * An item went into the cart. This hook runs for every way of adding one:
	 * the product page form, the AJAX button on shop pages, and the cart
	 * blocks' Store API. PHP cannot reach the browser from here, so the event
	 * is queued in the shopper's WooCommerce session and delivered either on
	 * the AJAX response (see add_fragment) or on the next page they load.
	 *
	 * @param string $cart_item_key Cart item key (unused).
	 * @param int    $product_id    Product id.
	 * @param int    $quantity      Quantity added.
	 * @param int    $variation_id  Variation id, 0 for a simple product.
	 * @return void
	 */
	public function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		$session = $this->session();
		if ( null === $session || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		$quantity = max( 1, (int) $quantity );
		$params   = $this->product_params( $product );
		if ( isset( $params['price'] ) ) {
			$params['value'] = round( $params['price'] * $quantity, 2 );
		}
		$params['num_items'] = $quantity;

		$pending   = $this->pending();
		$pending[] = array(
			'name'   => 'add_to_cart',
			'params' => $params,
		);
		// A session that never loads another page should not grow without bound.
		$session->set( self::SESSION_KEY, array_slice( $pending, -20 ) );
	}

	/**
	 * Deliver queued add-to-cart events on WooCommerce's AJAX add-to-cart
	 * response, so the event is sent at once and not on the next page.
	 *
	 * The same filter also runs when a theme merely refreshes its cart
	 * fragments. Nothing listens for our key then, so the queue is left alone
	 * there: emptying it would lose the events.
	 *
	 * @param array $fragments Selector => HTML map.
	 * @return array
	 */
	public function add_fragment( $fragments ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check on WooCommerce's own endpoint name.
		$endpoint = isset( $_REQUEST['wc-ajax'] ) ? sanitize_key( wp_unslash( $_REQUEST['wc-ajax'] ) ) : '';
		if ( 'add_to_cart' !== $endpoint || ! is_array( $fragments ) ) {
			return $fragments;
		}
		$pending = $this->take_pending();
		if ( ! empty( $pending ) ) {
			$fragments[ self::FRAGMENT_KEY ] = wp_json_encode( $pending );
		}
		return $fragments;
	}

	// ---- page events -----------------------------------------------------

	/**
	 * Print this page's events, plus any add-to-cart events still queued.
	 *
	 * @return void
	 */
	public function enqueue() {
		$events = $this->take_pending();

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$params = $this->product_params( $product );
				if ( isset( $params['price'] ) ) {
					$params['value'] = $params['price'];
				}
				$events[] = array(
					'name'   => 'view_content',
					'params' => $params,
				);
			}
		}

		$on_checkout = function_exists( 'is_checkout' ) && is_checkout()
			&& ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() );
		if ( $on_checkout && function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
			$events[] = array(
				'name'   => 'initiate_checkout',
				'params' => array(
					'value'     => round( (float) WC()->cart->get_total( 'edit' ), 2 ),
					'currency'  => get_woocommerce_currency(),
					'num_items' => (int) WC()->cart->get_cart_contents_count(),
				),
				// Once per cart, so reloading the checkout page is not a second checkout.
				'once'   => 'ic_' . WC()->cart->get_cart_hash(),
			);
		}

		if ( is_search() ) {
			$term = trim( (string) get_search_query( false ) );
			if ( '' !== $term ) {
				$events[] = array(
					'name'   => 'search',
					'params' => array( 'search_string' => $term ),
				);
			}
		}

		// The customer's email is never printed into the page: a page cache
		// could serve one shopper's address to the next. The script reads it
		// from the checkout form in the browser, where the pixel hashes it.
		wp_enqueue_script(
			self::HANDLE,
			MARKETINGBASE_PLUGIN_URL . 'assets/js/marketingbase-events.js',
			array(),
			MARKETINGBASE_VERSION,
			true
		);
		$settings = array(
			'events'      => array_values( $events ),
			'fragmentKey' => self::FRAGMENT_KEY,
			'checkout'    => (bool) $on_checkout,
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.marketingbaseEvents = ' . wp_json_encode( $settings ) . ';',
			'before'
		);
	}

	// ---- helpers ---------------------------------------------------------

	/**
	 * What the pixel is told about a product.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array<string,mixed>
	 */
	private function product_params( $product ) {
		$params = array(
			'content_id'   => (string) $product->get_id(),
			'content_name' => wp_strip_all_tags( $product->get_name() ),
			'content_type' => 'product',
			'currency'     => get_woocommerce_currency(),
		);
		$price = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
		if ( '' !== $price && null !== $price && is_numeric( $price ) ) {
			$params['price'] = round( (float) $price, 2 );
		}
		// A variation has no categories of its own; its parent does.
		$category_owner = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms          = get_the_terms( $category_owner, 'product_cat' );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$params['content_category'] = $terms[0]->name;
		}
		return $params;
	}

	/**
	 * The shopper's WooCommerce session, when there is one.
	 *
	 * @return WC_Session|null
	 */
	private function session() {
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->session ) || ! WC()->session ) {
			return null;
		}
		return WC()->session;
	}

	/**
	 * @return array
	 */
	private function pending() {
		$session = $this->session();
		$pending = $session ? $session->get( self::SESSION_KEY ) : array();
		return is_array( $pending ) ? $pending : array();
	}

	/**
	 * Return the queued events and empty the queue.
	 *
	 * @return array
	 */
	private function take_pending() {
		$pending = $this->pending();
		if ( ! empty( $pending ) ) {
			$this->session()->set( self::SESSION_KEY, array() );
		}
		return $pending;
	}
}
