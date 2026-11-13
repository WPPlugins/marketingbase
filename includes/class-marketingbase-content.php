<?php
/**
 * Content writing: the REST routes MarketingBase calls to put a blog draft on
 * this site.
 *
 * Every other part of this plugin calls MarketingBase. This part is called BY
 * MarketingBase, so it is the only code here that has to authenticate an
 * inbound request, and it does so without either side holding a new secret.
 *
 * MarketingBase issued this site's connection token and keeps only its
 * SHA-256 hash — it cannot send the token, because it does not have it. So it
 * signs each request with that hash, and this class recomputes the hash from
 * the token it holds. Nobody gains anything they did not already have.
 *
 * Three further rules, each closing a real hole:
 *
 * - There is ONE route, and every request is a POST to it naming its operation
 *   in the body. So the operation is covered by the signature, and a captured
 *   "create a draft" cannot be replayed as "publish it". It also avoids signing
 *   a URL path, which cannot be done reliably: on a subdirectory install the
 *   sender's path and this site's disagree, and `get_route()` hands this class
 *   the registered route *pattern* rather than the path that was requested, so
 *   a signature over a path carrying a post id could never match.
 * - A timestamp outside MAX_CLOCK_SKEW is refused, and each nonce is accepted
 *   once, so a captured request cannot be sent twice.
 * - Publishing is limited to posts this plugin created. Otherwise anyone able
 *   to sign a request could publish a private draft the owner never meant
 *   anyone to read.
 *
 * @package MarketingBase
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for writing content.
 */
class MarketingBase_Content {

	const REST_NAMESPACE = 'marketingbase/v1';

	/**
	 * Signature scheme. Refused rather than guessed at if it does not match, so
	 * a future scheme can be added without this version accepting it blindly.
	 */
	const SIGNATURE_VERSION = 'mb1';

	/** Seconds a request stays valid either side of this site's clock. */
	const MAX_CLOCK_SKEW = 300;

	/** How long a used nonce is remembered. Longer than the skew window. */
	const NONCE_TTL = 900;

	/** Marks a post this plugin created, so publishing cannot reach any other. */
	const CREATED_META = '_marketingbase_created';

	/** Most drafts one listing returns. */
	const LIST_LIMIT = 50;

	/**
	 * Singleton instance.
	 *
	 * @var MarketingBase_Content|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return MarketingBase_Content
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook the routes in.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Declare the REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/content',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);
	}

	/**
	 * Dispatch on the `action` named in the signed body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( $request ) {
		$action = (string) $request->get_param( 'action' );

		switch ( $action ) {
			case 'create_draft':
				return $this->create_draft( $request );
			case 'publish':
				return $this->publish( $request );
			case 'get':
				return $this->get_one( $request );
			case 'list_drafts':
				return $this->list_drafts( $request );
		}

		return new WP_Error(
			'marketingbase_unknown_action',
			__( 'Unknown action.', 'marketingbase' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Verify the signature on an inbound request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function authorize( $request ) {
		$token = (string) MarketingBase_Options::get( 'connection_token' );
		if ( '' === $token ) {
			return $this->unauthorized( 'This site is not connected to MarketingBase.' );
		}

		if ( self::SIGNATURE_VERSION !== (string) $request->get_header( 'x_marketingbase_version' ) ) {
			return $this->unauthorized( 'Unsupported signature version.' );
		}

		$timestamp = (string) $request->get_header( 'x_marketingbase_timestamp' );
		$nonce     = (string) $request->get_header( 'x_marketingbase_nonce' );
		$provided  = (string) $request->get_header( 'x_marketingbase_signature' );

		if ( '' === $timestamp || '' === $nonce || '' === $provided ) {
			return $this->unauthorized( 'Request is not signed.' );
		}
		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::MAX_CLOCK_SKEW ) {
			return $this->unauthorized( 'Signature has expired.' );
		}
		if ( ! preg_match( '/^[a-f0-9]{16,64}$/', $nonce ) ) {
			return $this->unauthorized( 'Malformed nonce.' );
		}

		// The route is spelled as a constant rather than read from the request:
		// this class registers exactly one, and `get_route()` would return the
		// registered pattern, which is only the same string because that route
		// has no parameters. Not relying on that keeps it true either way.
		$message = implode(
			"\n",
			array(
				self::SIGNATURE_VERSION,
				$timestamp,
				$nonce,
				'POST',
				'/' . self::REST_NAMESPACE . '/content',
				(string) $request->get_body(),
			)
		);
		$expected = hash_hmac( 'sha256', $message, hash( 'sha256', $token ) );

		if ( ! hash_equals( $expected, $provided ) ) {
			return $this->unauthorized( 'Signature does not match.' );
		}

		// Replay check runs only after the signature is known good, so an
		// observer cannot burn nonces by sending unsigned requests.
		$seen = 'marketingbase_mb_nonce_' . md5( $nonce );
		if ( false !== get_transient( $seen ) ) {
			return $this->unauthorized( 'This request was already used.' );
		}
		set_transient( $seen, 1, self::NONCE_TTL );

		return true;
	}

	/**
	 * A 401 that says why without describing the signing scheme to a stranger.
	 *
	 * @param string $reason Reason, logged rather than returned in detail.
	 * @return WP_Error
	 */
	private function unauthorized( $reason ) {
		return new WP_Error(
			'marketingbase_unauthorized',
			__( 'This request was not accepted.', 'marketingbase' ),
			array(
				'status' => 401,
				'reason' => (string) $reason,
			)
		);
	}

	/**
	 * Who the post is credited to: whoever connected the site, else an
	 * administrator. WordPress requires an author, and inventing a user on
	 * someone's site to be one would be worse than reusing a real one.
	 *
	 * @return int
	 */
	private function author_id() {
		$stored = (int) MarketingBase_Options::get( 'connected_user_id', 0 );
		if ( $stored > 0 && get_userdata( $stored ) ) {
			return $stored;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		return empty( $admins ) ? 0 : (int) $admins[0];
	}

	/**
	 * The fields MarketingBase reads back. An allow-list, so a post's whole
	 * body never travels in a response that only had to say which post it was.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function shape( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}
		return array(
			'id'     => (string) $post->ID,
			'title'  => (string) $post->post_title,
			'status' => (string) $post->post_status,
			'link'   => (string) get_permalink( $post ),
		);
	}

	/**
	 * Create an unpublished draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_draft( $request ) {
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$html  = (string) $request->get_param( 'html' );

		if ( '' === $title || '' === trim( $html ) ) {
			return new WP_Error(
				'marketingbase_incomplete',
				__( 'A post needs a title and a body.', 'marketingbase' ),
				array( 'status' => 400 )
			);
		}

		$author = $this->author_id();
		if ( $author <= 0 ) {
			return new WP_Error(
				'marketingbase_no_author',
				__( 'This site has no administrator to credit the post to.', 'marketingbase' ),
				array( 'status' => 409 )
			);
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				// Always a draft. Publishing is a separate, signed request so
				// that nothing a single call does can be read by the public.
				'post_status'  => 'draft',
				'post_title'   => $title,
				// The sender escapes and rebuilds the HTML already; this is the
				// second pass, and the one that runs on the site's own terms.
				'post_content' => wp_kses_post( $html ),
				'post_excerpt' => sanitize_text_field( (string) $request->get_param( 'excerpt' ) ),
				'post_author'  => $author,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return new WP_Error(
				'marketingbase_not_created',
				$post_id->get_error_message(),
				array( 'status' => 400 )
			);
		}

		update_post_meta( $post_id, self::CREATED_META, '1' );

		return rest_ensure_response( array( 'item' => $this->shape( $post_id ) ) );
	}

	/**
	 * One post, if this plugin created it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_one( $request ) {
		$post_id = $this->ours( $request );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		return rest_ensure_response( array( 'item' => $this->shape( $post_id ) ) );
	}

	/**
	 * Publish a draft this plugin created.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function publish( $request ) {
		$post_id = $this->ours( $request );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$updated = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return new WP_Error(
				'marketingbase_not_published',
				$updated->get_error_message(),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response( array( 'item' => $this->shape( $post_id ) ) );
	}

	/**
	 * Drafts this plugin created.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_drafts( $request ) {
		unset( $request );

		$posts = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'draft',
				'numberposts'      => self::LIST_LIMIT,
				'meta_key'         => self::CREATED_META,     // phpcs:ignore WordPress.DB.SlowDBQuery
				'suppress_filters' => false,
			)
		);

		$items = array();
		foreach ( $posts as $post ) {
			$items[] = $this->shape( $post->ID );
		}
		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Resolve the `id` route parameter to a post this plugin created.
	 *
	 * A post we did not create answers 404 rather than 403: whether some other
	 * post exists is not something this endpoint should confirm.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int|WP_Error
	 */
	private function ours( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post || 'post' !== $post->post_type || '1' !== (string) get_post_meta( $post_id, self::CREATED_META, true ) ) {
			// 400, not 404: a 404 from this endpoint means "no such route", and
			// the sender reads that as a plugin too old to have one.
			return new WP_Error(
				'marketingbase_not_found',
				__( 'MarketingBase can only read or publish a post it created.', 'marketingbase' ),
				array( 'status' => 400 )
			);
		}
		return $post_id;
	}
}
