<?php
/**
 * Checks a request's Web Bot Auth signature (HTTP Message Signatures, RFC 9421).
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies that a request was signed by an AI agent's published key.
 *
 * An agent that takes part in Web Bot Auth sends three headers:
 *   Signature-Agent  where its keys are published, e.g. "https://chatgpt.com";
 *   Signature-Input  what the signature covers and its parameters;
 *   Signature        the Ed25519 signature itself.
 * The keys live at <Signature-Agent>/.well-known/http-message-signatures-directory
 * as a JSON Web Key Set.
 *
 * A request passes only when every one of these holds:
 *   - the signature's tag is "web-bot-auth" and its algorithm, if named, ed25519;
 *   - it has a creation time no later than a minute from now and an expiry
 *     still in the future;
 *   - it covers "@authority", so a signature made for another site cannot be
 *     replayed here, and the Signature-Agent header, so the claim of who signed
 *     it is itself signed;
 *   - Signature-Agent names one of the agents we trust, and the key it names is
 *     in that agent's directory, inside the key's own nbf/exp window;
 *   - the Ed25519 signature over the RFC 9421 signature base checks out.
 * Anything unexpected (a component or parameter we do not support, a header the
 * signature covers but the request lacks, a header we cannot parse) fails.
 *
 * The class knows nothing of WordPress: the request, the clock and the key
 * lookup are passed in, which is what lets tests/run.php test it on its own.
 */
class MarketingBase_Web_Bot_Auth {

	const TAG = 'web-bot-auth';

	const DIRECTORY_PATH = '/.well-known/http-message-signatures-directory';

	/** Seconds a signature's creation time may be ahead of our clock. */
	const CLOCK_SKEW = 60;

	/** A signature older than this is refused whatever its expiry says. */
	const MAX_AGE = 86400;

	/**
	 * Verify a request.
	 *
	 * @param array    $request    method, scheme, authority, path, query (without "?"), and
	 *                             headers: lower-case name => value.
	 * @param int      $now        Unix time.
	 * @param array    $trusted    Agent slug => Signature-Agent URL, e.g. 'chatgpt' => 'https://chatgpt.com'.
	 * @param callable $key_lookup function( string $agent_url ): array|null, the JWKS "keys" array.
	 * @return array{agent:string,keyid:string}|null The agent slug and key, or null.
	 */
	public static function verify( array $request, $now, array $trusted, callable $key_lookup ) {
		$headers = isset( $request['headers'] ) ? $request['headers'] : array();
		foreach ( array( 'signature-agent', 'signature-input', 'signature' ) as $name ) {
			if ( ! isset( $headers[ $name ] ) || '' === trim( $headers[ $name ] ) ) {
				return null;
			}
		}
		$inputs     = MarketingBase_Structured_Fields::parse_dictionary( $headers['signature-input'] );
		$signatures = MarketingBase_Structured_Fields::parse_dictionary( $headers['signature'] );
		if ( null === $inputs || null === $signatures ) {
			return null;
		}

		foreach ( $inputs as $label => $input ) {
			if ( ! isset( $input['list'], $signatures[ $label ]['item'] ) ) {
				continue;
			}
			$signature = $signatures[ $label ]['item'];
			if ( 'binary' !== $signature[0] || 64 !== strlen( $signature[1] ) ) {
				continue;
			}
			$params = self::params( $input['params'] );
			if ( ! self::params_ok( $params, $now ) ) {
				continue;
			}

			$agent_url = self::signed_agent_url( $input['list'], $headers['signature-agent'] );
			$agent     = null === $agent_url ? false : array_search( $agent_url, $trusted, true );
			if ( false === $agent || ! self::covers_authority( $input['list'] ) ) {
				continue;
			}

			$public_key = self::find_key( call_user_func( $key_lookup, $agent_url ), $params['keyid'], $now );
			if ( null === $public_key ) {
				continue;
			}

			$resolver = function ( $name, $component_params ) use ( $request ) {
				return self::request_component( $request, $name, $component_params );
			};
			if ( self::check( $input, $signature[1], $public_key, $resolver, $headers['signature-input'], $label ) ) {
				return array(
					'agent' => (string) $agent,
					'keyid' => $params['keyid'],
				);
			}
		}
		return null;
	}

	/**
	 * Check one signature: build the signature base and verify it.
	 *
	 * The last line of the base is the signature parameters serialized as RFC
	 * 8941 says. If our serialization does not verify, the member's text exactly
	 * as the sender wrote it is tried too: both still need a valid signature by
	 * the agent's key, so this only forgives a sender's harmless formatting.
	 *
	 * @param array    $input      The Signature-Input member (an inner list).
	 * @param string   $signature  64 signature bytes.
	 * @param string   $public_key 32 key bytes.
	 * @param callable $resolver   function( name, params ): string|null.
	 * @param string   $raw_input  The whole Signature-Input header.
	 * @param string   $label      This signature's label.
	 * @return bool
	 */
	public static function check( array $input, $signature, $public_key, callable $resolver, $raw_input, $label ) {
		$lines = self::component_lines( $input['list'], $resolver );
		if ( null === $lines ) {
			return false;
		}
		$candidates = array();
		$serialized = MarketingBase_Structured_Fields::serialize_inner_list( $input );
		if ( null !== $serialized ) {
			$candidates[] = $serialized;
		}
		$raw = self::raw_member( $raw_input, $label );
		if ( null !== $raw && $raw !== $serialized ) {
			$candidates[] = $raw;
		}
		foreach ( $candidates as $signature_params ) {
			$base = implode( "\n", array_merge( $lines, array( '"@signature-params": ' . $signature_params ) ) );
			try {
				if ( sodium_crypto_sign_verify_detached( $signature, $base, $public_key ) ) {
					return true;
				}
			} catch ( Exception $e ) {
				return false;
			} catch ( Error $e ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * The "name": value lines of the signature base, one per covered component.
	 *
	 * @param array    $components Items of the inner list.
	 * @param callable $resolver   function( name, params ): string|null.
	 * @return array<int,string>|null Null when a component is missing or unsupported.
	 */
	public static function component_lines( array $components, callable $resolver ) {
		$lines = array();
		$seen  = array();
		foreach ( $components as $component ) {
			if ( 'string' !== $component['item'][0] ) {
				return null;
			}
			$identifier = MarketingBase_Structured_Fields::serialize_item( $component );
			if ( null === $identifier || isset( $seen[ $identifier ] ) ) {
				return null; // RFC 9421 forbids covering a component twice.
			}
			$seen[ $identifier ] = true;
			$value               = call_user_func( $resolver, $component['item'][1], $component['params'] );
			if ( null === $value ) {
				return null;
			}
			$lines[] = $identifier . ': ' . $value;
		}
		return $lines;
	}

	/**
	 * A covered component's value, taken from the request.
	 *
	 * Derived components: @method, @authority, @scheme, @target-uri,
	 * @request-target, @path, @query. Header fields by lower-case name, with the
	 * "key" parameter for one member of a dictionary header. Any other component
	 * or parameter returns null, which fails the signature.
	 *
	 * @param array  $request The request.
	 * @param string $name    Component name.
	 * @param array  $params  Component parameters.
	 * @return string|null
	 */
	public static function request_component( array $request, $name, array $params ) {
		$scheme    = strtolower( isset( $request['scheme'] ) ? $request['scheme'] : 'https' );
		$authority = self::normalize_authority( isset( $request['authority'] ) ? $request['authority'] : '', $scheme );
		$path      = isset( $request['path'] ) && '' !== $request['path'] ? $request['path'] : '/';
		$query     = isset( $request['query'] ) ? (string) $request['query'] : '';

		if ( '@' === substr( $name, 0, 1 ) ) {
			if ( array() !== $params ) {
				return null;
			}
			switch ( $name ) {
				case '@method':
					return strtoupper( isset( $request['method'] ) ? $request['method'] : 'GET' );
				case '@authority':
					return '' === $authority ? null : $authority;
				case '@scheme':
					return $scheme;
				case '@path':
					return $path;
				case '@query':
					return '?' . $query;
				case '@request-target':
					return $path . ( '' === $query ? '' : '?' . $query );
				case '@target-uri':
					return $scheme . '://' . $authority . $path . ( '' === $query ? '' : '?' . $query );
			}
			return null;
		}

		$headers = isset( $request['headers'] ) ? $request['headers'] : array();
		if ( ! isset( $headers[ $name ] ) || strtolower( $name ) !== $name ) {
			return null;
		}
		$value = trim( preg_replace( '/[ \t]*\r?\n[ \t]*/', ' ', $headers[ $name ] ) );
		if ( array() === $params ) {
			return $value;
		}
		if ( 1 !== count( $params ) || 'key' !== $params[0][0] || 'string' !== $params[0][1][0] ) {
			return null;
		}
		$dictionary = MarketingBase_Structured_Fields::parse_dictionary( $value );
		$key        = $params[0][1][1];
		if ( null === $dictionary || ! isset( $dictionary[ $key ] ) || isset( $dictionary[ $key ]['list'] ) ) {
			return null;
		}
		return MarketingBase_Structured_Fields::serialize_item( $dictionary[ $key ] );
	}

	/**
	 * Lower-case host, without the scheme's default port.
	 *
	 * @param string $authority Host header.
	 * @param string $scheme    http or https.
	 * @return string
	 */
	public static function normalize_authority( $authority, $scheme ) {
		$authority = strtolower( trim( $authority ) );
		$default   = 'https' === $scheme ? ':443' : ':80';
		if ( substr( $authority, -strlen( $default ) ) === $default ) {
			$authority = substr( $authority, 0, -strlen( $default ) );
		}
		return $authority;
	}

	/**
	 * Signature parameters by name, values unwrapped.
	 *
	 * @param array $params Ordered array( key, value ) pairs.
	 * @return array<string,mixed>
	 */
	private static function params( array $params ) {
		$out = array();
		foreach ( $params as $pair ) {
			$out[ $pair[0] ] = $pair[1];
		}
		return $out;
	}

	/**
	 * Tag, algorithm, key id and time window.
	 *
	 * @param array $params From params().
	 * @param int   $now    Unix time.
	 * @return bool
	 */
	private static function params_ok( array &$params, $now ) {
		if ( ! isset( $params['tag'], $params['keyid'], $params['created'], $params['expires'] ) ) {
			return false;
		}
		if ( array( 'string', self::TAG ) !== $params['tag'] || 'string' !== $params['keyid'][0] ) {
			return false;
		}
		if ( isset( $params['alg'] ) && array( 'string', 'ed25519' ) !== $params['alg'] ) {
			return false;
		}
		if ( 'integer' !== $params['created'][0] || 'integer' !== $params['expires'][0] ) {
			return false;
		}
		$created = $params['created'][1];
		$expires = $params['expires'][1];
		if ( $created > $now + self::CLOCK_SKEW || $expires <= $now || $created < $now - self::MAX_AGE || $expires < $created ) {
			return false;
		}
		$params['keyid'] = $params['keyid'][1];
		return true;
	}

	/**
	 * The Signature-Agent URL, but only if the signature covers that header.
	 *
	 * Signature-Agent is either one string ("https://chatgpt.com") or a
	 * dictionary of them (g="https://agent.bot.goog"); with a dictionary the
	 * component names its member with a "key" parameter.
	 *
	 * @param array  $components Covered components.
	 * @param string $header     The Signature-Agent header.
	 * @return string|null
	 */
	private static function signed_agent_url( array $components, $header ) {
		foreach ( $components as $component ) {
			if ( array( 'string', 'signature-agent' ) !== $component['item'] ) {
				continue;
			}
			if ( array() === $component['params'] ) {
				$item = MarketingBase_Structured_Fields::parse_item( $header );
				if ( null === $item ) {
					// A dictionary covered whole: accept it only with a single member.
					$dictionary = MarketingBase_Structured_Fields::parse_dictionary( $header );
					$item       = ( is_array( $dictionary ) && 1 === count( $dictionary ) ) ? reset( $dictionary ) : null;
				}
			} elseif ( 1 === count( $component['params'] ) && 'key' === $component['params'][0][0] && 'string' === $component['params'][0][1][0] ) {
				$dictionary = MarketingBase_Structured_Fields::parse_dictionary( $header );
				$key        = $component['params'][0][1][1];
				$item       = isset( $dictionary[ $key ] ) ? $dictionary[ $key ] : null;
			} else {
				return null;
			}
			if ( ! is_array( $item ) || ! isset( $item['item'] ) || 'string' !== $item['item'][0] ) {
				return null;
			}
			return rtrim( $item['item'][1], '/' );
		}
		return null;
	}

	/**
	 * @param array $components Covered components.
	 * @return bool
	 */
	private static function covers_authority( array $components ) {
		foreach ( $components as $component ) {
			if ( array( 'string', '@authority' ) === $component['item'] && array() === $component['params'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Find an Ed25519 key in a JWKS by its id.
	 *
	 * The key id is matched against the key's own "kid" (Google's directory uses
	 * short ids) and against its RFC 7638 thumbprint (what the Web Bot Auth draft
	 * specifies, and what OpenAI's kids are).
	 *
	 * @param mixed  $keys  The JWKS "keys" array.
	 * @param string $keyid The signature's keyid.
	 * @param int    $now   Unix time.
	 * @return string|null 32 key bytes.
	 */
	public static function find_key( $keys, $keyid, $now ) {
		if ( ! is_array( $keys ) ) {
			return null;
		}
		foreach ( $keys as $jwk ) {
			if ( ! is_array( $jwk ) || ! isset( $jwk['kty'], $jwk['crv'], $jwk['x'] ) ) {
				continue;
			}
			if ( 'OKP' !== $jwk['kty'] || 'Ed25519' !== $jwk['crv'] || ! is_string( $jwk['x'] ) ) {
				continue;
			}
			$kid = isset( $jwk['kid'] ) && is_string( $jwk['kid'] ) ? $jwk['kid'] : null;
			if ( $kid !== $keyid && self::thumbprint( $jwk['x'] ) !== $keyid ) {
				continue;
			}
			if ( isset( $jwk['nbf'] ) && is_numeric( $jwk['nbf'] ) && $now < (int) $jwk['nbf'] ) {
				continue;
			}
			if ( isset( $jwk['exp'] ) && is_numeric( $jwk['exp'] ) && $now >= (int) $jwk['exp'] ) {
				continue;
			}
			$bytes = self::base64url_decode( $jwk['x'] );
			if ( null !== $bytes && 32 === strlen( $bytes ) ) {
				return $bytes;
			}
		}
		return null;
	}

	/**
	 * RFC 7638 thumbprint of an Ed25519 key (RFC 8037 appendix A.3).
	 *
	 * @param string $x The key's "x" member.
	 * @return string base64url SHA-256.
	 */
	public static function thumbprint( $x ) {
		$json = '{"crv":"Ed25519","kty":"OKP","x":"' . $x . '"}';
		return rtrim( strtr( base64_encode( hash( 'sha256', $json, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * @param string $text base64url text.
	 * @return string|null
	 */
	public static function base64url_decode( $text ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]*$/', $text ) ) {
			return null;
		}
		$padded = strtr( $text, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 );
		$bytes  = base64_decode( $padded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $bytes ? null : $bytes;
	}

	/**
	 * The text of one Signature-Input member's value, as the sender wrote it.
	 *
	 * @param string $header The Signature-Input header.
	 * @param string $label  The member's key.
	 * @return string|null
	 */
	private static function raw_member( $header, $label ) {
		$at = 0;
		while ( false !== ( $at = strpos( $header, $label . '=(', $at ) ) ) {
			$before = $at > 0 ? substr( rtrim( substr( $header, 0, $at ) ), -1 ) : ',';
			if ( ',' === $before || 0 === $at ) {
				$start = $at + strlen( $label ) + 1;
				$depth = 0;
				$in    = false;
				$len   = strlen( $header );
				for ( $i = $start; $i < $len; $i++ ) {
					$c = $header[ $i ];
					if ( '"' === $c && ( $i === 0 || '\\' !== $header[ $i - 1 ] ) ) {
						$in = ! $in;
					} elseif ( ! $in && ',' === $c && 0 === $depth ) {
						return rtrim( substr( $header, $start, $i - $start ) );
					} elseif ( ! $in && '(' === $c ) {
						++$depth;
					} elseif ( ! $in && ')' === $c ) {
						--$depth;
					}
				}
				return rtrim( substr( $header, $start ) );
			}
			$at += strlen( $label );
		}
		return null;
	}
}
