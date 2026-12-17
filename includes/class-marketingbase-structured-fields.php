<?php
/**
 * The parts of HTTP Structured Field Values (RFC 8941) that signed requests use.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses and serializes Structured Field dictionaries, items, inner lists and
 * parameters.
 *
 * Signature-Input, Signature and Signature-Agent are all Structured Fields, and
 * the text a signature covers ends with the signature parameters serialized
 * exactly as RFC 8941 says. A value is kept as array( type, value ), where type
 * is one of string, token, integer, decimal, boolean or binary (binary holds the
 * decoded bytes). Parameters are an ordered list of array( key, value ) pairs.
 * An item is array( 'item' => value, 'params' => params ); an inner list is
 * array( 'list' => items, 'params' => params ). Anything malformed makes the
 * parser return null, so a header we cannot read is never half-trusted.
 */
class MarketingBase_Structured_Fields {

	/**
	 * Parse a dictionary (RFC 8941 section 4.2.2).
	 *
	 * @param string $input Header value.
	 * @return array<string,array>|null Members by key, in order; null if malformed.
	 */
	public static function parse_dictionary( $input ) {
		$parser = new self( $input );
		return $parser->run( 'dictionary' );
	}

	/**
	 * Parse a single item (RFC 8941 section 4.2.3).
	 *
	 * @param string $input Header value.
	 * @return array|null
	 */
	public static function parse_item( $input ) {
		$parser = new self( $input );
		return $parser->run( 'item' );
	}

	/**
	 * @var string
	 */
	private $s;

	/**
	 * @var int
	 */
	private $i = 0;

	/**
	 * @param string $input Header value.
	 */
	private function __construct( $input ) {
		$this->s = (string) $input;
	}

	/**
	 * @param string $what dictionary or item.
	 * @return array|null
	 */
	private function run( $what ) {
		try {
			$this->skip( ' ' );
			$out = 'dictionary' === $what ? $this->dictionary() : $this->item();
			$this->skip( ' ' );
			if ( $this->i !== strlen( $this->s ) ) {
				return null;
			}
			return $out;
		} catch ( UnexpectedValueException $e ) {
			return null;
		}
	}

	/**
	 * @return array<string,array>
	 */
	private function dictionary() {
		$members = array();
		$len     = strlen( $this->s );
		while ( $this->i < $len ) {
			$key = $this->key();
			if ( $this->peek() === '=' ) {
				++$this->i;
				$members[ $key ] = $this->item_or_inner_list();
			} else {
				$members[ $key ] = array(
					'item'   => array( 'boolean', true ),
					'params' => $this->params(),
				);
			}
			$this->skip( " \t" );
			if ( $this->i >= $len ) {
				return $members;
			}
			if ( $this->peek() !== ',' ) {
				$this->fail();
			}
			++$this->i;
			$this->skip( " \t" );
			if ( $this->i >= $len ) {
				$this->fail(); // A trailing comma.
			}
		}
		return $members;
	}

	/**
	 * @return array
	 */
	private function item_or_inner_list() {
		return $this->peek() === '(' ? $this->inner_list() : $this->item();
	}

	/**
	 * @return array
	 */
	private function inner_list() {
		++$this->i; // The "(".
		$items = array();
		$len   = strlen( $this->s );
		while ( $this->i < $len ) {
			$this->skip( ' ' );
			if ( $this->peek() === ')' ) {
				++$this->i;
				return array(
					'list'   => $items,
					'params' => $this->params(),
				);
			}
			$items[] = $this->item();
			$next    = $this->peek();
			if ( ' ' !== $next && ')' !== $next ) {
				$this->fail();
			}
		}
		$this->fail();
		return array();
	}

	/**
	 * @return array
	 */
	private function item() {
		return array(
			'item'   => $this->bare_item(),
			'params' => $this->params(),
		);
	}

	/**
	 * @return array{0:string,1:mixed}
	 */
	private function bare_item() {
		$c = $this->peek();
		if ( '-' === $c || ( '' !== $c && ctype_digit( $c ) ) ) {
			return $this->number();
		}
		if ( '"' === $c ) {
			return $this->sf_string();
		}
		if ( '*' === $c || ( '' !== $c && ctype_alpha( $c ) ) ) {
			return $this->token();
		}
		if ( ':' === $c ) {
			return $this->byte_sequence();
		}
		if ( '?' === $c ) {
			return $this->boolean();
		}
		$this->fail();
		return array();
	}

	/**
	 * @return array<int,array{0:string,1:array}>
	 */
	private function params() {
		$params = array();
		while ( $this->peek() === ';' ) {
			++$this->i;
			$this->skip( ' ' );
			$key   = $this->key();
			$value = array( 'boolean', true );
			if ( $this->peek() === '=' ) {
				++$this->i;
				$value = $this->bare_item();
			}
			// A repeated key overwrites the earlier one in place.
			$found = false;
			foreach ( $params as $n => $pair ) {
				if ( $pair[0] === $key ) {
					$params[ $n ][1] = $value;
					$found           = true;
				}
			}
			if ( ! $found ) {
				$params[] = array( $key, $value );
			}
		}
		return $params;
	}

	/**
	 * @return string
	 */
	private function key() {
		$c = $this->peek();
		if ( '*' !== $c && ! ( '' !== $c && ctype_lower( $c ) ) ) {
			$this->fail();
		}
		$start = $this->i;
		$len   = strlen( $this->s );
		while ( $this->i < $len && strpos( 'abcdefghijklmnopqrstuvwxyz0123456789_-.*', $this->s[ $this->i ] ) !== false ) {
			++$this->i;
		}
		return substr( $this->s, $start, $this->i - $start );
	}

	/**
	 * @return array{0:string,1:int|float}
	 */
	private function number() {
		$start = $this->i;
		if ( $this->peek() === '-' ) {
			++$this->i;
		}
		$len    = strlen( $this->s );
		$digits = '';
		$dot    = false;
		while ( $this->i < $len ) {
			$c = $this->s[ $this->i ];
			if ( ctype_digit( $c ) ) {
				$digits .= $c;
			} elseif ( '.' === $c && ! $dot && strlen( $digits ) <= 12 ) {
				$dot     = true;
				$digits .= $c;
			} else {
				break;
			}
			++$this->i;
		}
		$text = substr( $this->s, $start, $this->i - $start );
		if ( '' === $digits || '.' === substr( $digits, -1 ) ) {
			$this->fail();
		}
		if ( ! $dot ) {
			if ( strlen( $digits ) > 15 ) {
				$this->fail();
			}
			return array( 'integer', (int) $text );
		}
		$fraction = substr( $digits, strpos( $digits, '.' ) + 1 );
		if ( strlen( $fraction ) > 3 ) {
			$this->fail();
		}
		return array( 'decimal', (float) $text );
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function sf_string() {
		++$this->i; // Opening quote.
		$out = '';
		$len = strlen( $this->s );
		while ( $this->i < $len ) {
			$c = $this->s[ $this->i ];
			++$this->i;
			if ( '\\' === $c ) {
				if ( $this->i >= $len ) {
					$this->fail();
				}
				$next = $this->s[ $this->i ];
				++$this->i;
				if ( '"' !== $next && '\\' !== $next ) {
					$this->fail();
				}
				$out .= $next;
			} elseif ( '"' === $c ) {
				return array( 'string', $out );
			} elseif ( ord( $c ) < 0x20 || ord( $c ) > 0x7e ) {
				$this->fail();
			} else {
				$out .= $c;
			}
		}
		$this->fail();
		return array();
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function token() {
		$start = $this->i;
		$len   = strlen( $this->s );
		++$this->i;
		while ( $this->i < $len && strpos( "!#$%&'*+-.^_`|~:/", $this->s[ $this->i ] ) !== false
			|| ( $this->i < $len && ctype_alnum( $this->s[ $this->i ] ) ) ) {
			++$this->i;
		}
		return array( 'token', substr( $this->s, $start, $this->i - $start ) );
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function byte_sequence() {
		++$this->i; // Opening colon.
		$end = strpos( $this->s, ':', $this->i );
		if ( false === $end ) {
			$this->fail();
		}
		$b64 = substr( $this->s, $this->i, $end - $this->i );
		if ( '' !== $b64 && ! preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $b64 ) ) {
			$this->fail();
		}
		$this->i = $end + 1;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- RFC 8941 byte sequences are base64.
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes ) {
			$this->fail();
		}
		return array( 'binary', $bytes );
	}

	/**
	 * @return array{0:string,1:bool}
	 */
	private function boolean() {
		$value = substr( $this->s, $this->i, 2 );
		if ( '?1' === $value || '?0' === $value ) {
			$this->i += 2;
			return array( 'boolean', '?1' === $value );
		}
		$this->fail();
		return array();
	}

	/**
	 * @return string The next character, or '' at the end.
	 */
	private function peek() {
		return $this->i < strlen( $this->s ) ? $this->s[ $this->i ] : '';
	}

	/**
	 * @param string $chars Characters to skip.
	 * @return void
	 */
	private function skip( $chars ) {
		$len = strlen( $this->s );
		while ( $this->i < $len && strpos( $chars, $this->s[ $this->i ] ) !== false ) {
			++$this->i;
		}
	}

	/**
	 * @throws UnexpectedValueException Always.
	 * @return void
	 */
	private function fail() {
		throw new UnexpectedValueException( 'malformed structured field' );
	}

	// ---- serializing ----------------------------------------------------

	/**
	 * Serialize an inner list with its parameters (RFC 8941 section 4.1.1.1).
	 *
	 * @param array $inner array( 'list' => items, 'params' => params ).
	 * @return string|null
	 */
	public static function serialize_inner_list( array $inner ) {
		$parts = array();
		foreach ( $inner['list'] as $item ) {
			$text = self::serialize_item( $item );
			if ( null === $text ) {
				return null;
			}
			$parts[] = $text;
		}
		$params = self::serialize_params( $inner['params'] );
		return null === $params ? null : '(' . implode( ' ', $parts ) . ')' . $params;
	}

	/**
	 * @param array $item array( 'item' => value, 'params' => params ).
	 * @return string|null
	 */
	public static function serialize_item( array $item ) {
		$bare   = self::serialize_bare( $item['item'] );
		$params = self::serialize_params( $item['params'] );
		return ( null === $bare || null === $params ) ? null : $bare . $params;
	}

	/**
	 * @param array $params Ordered array( key, value ) pairs.
	 * @return string|null
	 */
	public static function serialize_params( array $params ) {
		$out = '';
		foreach ( $params as $pair ) {
			$out .= ';' . $pair[0];
			if ( array( 'boolean', true ) !== $pair[1] ) {
				$value = self::serialize_bare( $pair[1] );
				if ( null === $value ) {
					return null;
				}
				$out .= '=' . $value;
			}
		}
		return $out;
	}

	/**
	 * @param array $value array( type, value ).
	 * @return string|null
	 */
	public static function serialize_bare( array $value ) {
		list( $type, $v ) = $value;
		switch ( $type ) {
			case 'string':
				return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $v ) . '"';
			case 'token':
				return $v;
			case 'integer':
				return (string) $v;
			case 'decimal':
				$text = rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' );
				return false === strpos( $text, '.' ) ? $text . '.0' : $text;
			case 'boolean':
				return $v ? '?1' : '?0';
			case 'binary':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 8941 byte sequences are base64.
				return ':' . base64_encode( $v ) . ':';
		}
		return null;
	}
}
