<?php
/**
 * IP address range matching.
 *
 * @package MarketingBase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches IPv4 and IPv6 addresses against CIDR ranges, and finds the visitor's
 * address behind Cloudflare.
 */
class MarketingBase_Ip_Ranges {

	/**
	 * Cloudflare's published ranges (https://www.cloudflare.com/ips/, read
	 * 2026-12-16). Only a request that arrives from one of these may name the
	 * visitor's address in CF-Connecting-IP: from anywhere else that header is
	 * just text the sender chose.
	 */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Whether $ip falls inside any of $ranges.
	 *
	 * @param string             $ip     An IPv4 or IPv6 address.
	 * @param array<int,string>  $ranges CIDR ranges (a bare address counts as a /32 or /128).
	 * @return bool
	 */
	public static function contains_any( $ip, array $ranges ) {
		foreach ( $ranges as $range ) {
			if ( self::contains( $ip, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether $ip falls inside $cidr.
	 *
	 * @param string $ip   Address.
	 * @param string $cidr Range.
	 * @return bool
	 */
	public static function contains( $ip, $cidr ) {
		$parts  = explode( '/', trim( (string) $cidr ), 2 );
		$net    = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false on bad input.
		$packed = @inet_pton( trim( (string) $ip ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $net || false === $packed || strlen( $net ) !== strlen( $packed ) ) {
			return false;
		}
		$max  = strlen( $net ) * 8;
		$bits = isset( $parts[1] ) ? $parts[1] : (string) $max;
		if ( ! ctype_digit( $bits ) || (int) $bits > $max ) {
			return false;
		}
		$bits  = (int) $bits;
		$whole = intdiv( $bits, 8 );
		if ( substr( $net, 0, $whole ) !== substr( $packed, 0, $whole ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $net[ $whole ] ) & $mask ) === ( ord( $packed[ $whole ] ) & $mask );
	}

	/**
	 * The visitor's address: REMOTE_ADDR, or CF-Connecting-IP when the request
	 * really came through Cloudflare.
	 *
	 * @param array $server $_SERVER.
	 * @return string '' when unknown.
	 */
	public static function client_ip( array $server ) {
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
		if ( false === filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		if ( isset( $server['HTTP_CF_CONNECTING_IP'] ) && self::contains_any( $remote, self::CLOUDFLARE ) ) {
			$visitor = trim( (string) $server['HTTP_CF_CONNECTING_IP'] );
			if ( false !== filter_var( $visitor, FILTER_VALIDATE_IP ) ) {
				return $visitor;
			}
		}
		return $remote;
	}
}
