<?php

namespace AutomateWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window request counter with a per-IP limit and a site-wide ceiling.
 *
 * Counts are approximate: they live in transients and the read-modify-write is
 * not atomic, so concurrent requests can overshoot a limit.
 *
 * @since 6.9.3
 * @internal
 */
class Rate_Limiter {

	/** Option holding the most recent throttle: bucket, scope and time. */
	public const LAST_THROTTLED_OPTION = 'automatewoo_rate_limiter_last_throttled';

	/**
	 * Count the current request against a bucket and report whether it is over a limit.
	 *
	 * The per-IP counter is checked first. A request refused there is not counted
	 * toward the site-wide ceiling. A limit of 0 or less disables that counter, and
	 * the per-IP counter is also skipped when the client address is unknown.
	 *
	 * @param string $bucket       Bucket name, used in the transient keys.
	 * @param int    $limit        Maximum requests per IP within the window.
	 * @param int    $window       Window length in seconds.
	 * @param int    $global_limit Maximum requests from all IPs within the window.
	 * @param string $log_context  Logger handle used for the once-per-window notice.
	 * @return bool True when the request is over a limit.
	 */
	public static function is_over_limit( string $bucket, int $limit, int $window, int $global_limit, string $log_context ): bool {
		$ip = self::get_client_ip();

		if ( $ip && $limit > 0 && self::count_and_check( 'automatewoo_' . $bucket . '_throttle_' . md5( $ip ), $limit, $window, $log_context, 'per-source', $bucket ) ) {
			return true;
		}

		return $global_limit > 0 && self::count_and_check( 'automatewoo_' . $bucket . '_throttle_global', $global_limit, $window, $log_context, 'site-wide', $bucket );
	}

	/**
	 * Transient prefix caching whether a host points to Cloudflare; the md5 of the host is appended.
	 *
	 * @since 6.9.8
	 */
	private const ON_CLOUDFLARE_TRANSIENT_PREFIX = 'automatewoo_rate_limiter_on_cloudflare_';

	/**
	 * Cloudflare's published ranges, from https://www.cloudflare.com/ips/ (checked 2026-11-24).
	 *
	 * @since 6.9.8
	 * @var string[]
	 */
	private const CLOUDFLARE_RANGES = [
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
	];

	/**
	 * Get the address of the visitor.
	 *
	 * Uses the connection address. When the store's domain points to Cloudflare
	 * and Cloudflare passes on a request for that domain, uses CF-Connecting-IP
	 * instead, which Cloudflare sets on every request it passes on. Other
	 * forwarding headers are never read, because visitors can send them.
	 *
	 * @return string Empty string when no valid address is available.
	 */
	public static function get_client_ip(): string {
		$ip = self::validate_ip( self::get_server_value( 'REMOTE_ADDR' ) );

		if ( '' !== $ip && self::is_cloudflare_ip( $ip ) && self::is_host_on_cloudflare( self::get_store_request_host() ) ) {
			$visitor = self::validate_ip( self::get_server_value( 'HTTP_CF_CONNECTING_IP' ) );

			// A Worker on another Cloudflare account sends its own Cloudflare address.
			if ( '' !== $visitor && ! self::is_cloudflare_ip( $visitor ) ) {
				$ip = $visitor;
			}
		}

		/**
		 * Filters the client IP address used for rate limiting.
		 *
		 * Cloudflare is handled already. Stores behind another CDN or proxy can
		 * return the visitor's address from the header their proxy sets.
		 *
		 * @since 6.9.3
		 * @since 6.9.8 Receives the visitor's address on stores behind Cloudflare.
		 *
		 * @param string $ip The visitor's address, or an empty string if unavailable.
		 */
		return (string) apply_filters( 'automatewoo/rate_limiter/client_ip', $ip );
	}

	/**
	 * Whether the store's home URL host resolves to Cloudflare.
	 *
	 * @since 6.9.8
	 *
	 * @return bool
	 */
	public static function is_site_on_cloudflare(): bool {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && self::is_host_on_cloudflare( strtolower( $host ) );
	}

	/**
	 * Whether a host resolves to Cloudflare.
	 *
	 * Without this, a Cloudflare Worker could send any visitor address through a
	 * host that isn't on Cloudflare. The answer is cached for a day, a failed
	 * lookup for five minutes.
	 *
	 * @since 6.9.8
	 *
	 * @param string $host Lowercase host, or an empty string.
	 * @return bool
	 */
	private static function is_host_on_cloudflare( string $host ): bool {
		if ( '' === $host ) {
			return false;
		}

		$key    = self::ON_CLOUDFLARE_TRANSIENT_PREFIX . md5( $host );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$ips = gethostbynamel( $host );
		$on  = is_array( $ips ) && [] !== array_filter( $ips, [ __CLASS__, 'is_cloudflare_ip' ] );

		set_transient( $key, $on ? 'yes' : 'no', is_array( $ips ) ? DAY_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

		return $on;
	}

	/**
	 * Get the request's host when it is the store's own: the home or site URL host, with or without www.
	 *
	 * Requests for any other host are not trusted, and the matched host must
	 * itself resolve to Cloudflare, so a store host that points straight at the
	 * server is not trusted either.
	 *
	 * @since 6.9.8
	 *
	 * @return string Lowercase host, or an empty string for any other host.
	 */
	private static function get_store_request_host(): string {
		$host = wp_parse_url( 'http://' . self::get_server_value( 'HTTP_HOST' ), PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return '';
		}

		$host    = strtolower( $host );
		$request = self::normalize_host( 'http://' . $host );

		return '' !== $request && in_array( $request, [ self::normalize_host( home_url() ), self::normalize_host( site_url() ) ], true ) ? $host : '';
	}

	/**
	 * @since 6.9.8
	 *
	 * @param string $url URL.
	 * @return string Lowercase host without a leading "www.", or an empty string.
	 */
	private static function normalize_host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return '';
		}

		$parts = explode( '.', strtolower( $host ), 2 );

		return 'www' === $parts[0] && isset( $parts[1] ) ? $parts[1] : implode( '.', $parts );
	}

	/**
	 * @since 6.9.8
	 *
	 * @param string $key Key in $_SERVER.
	 * @return string The sanitized value, or an empty string when it is missing.
	 */
	private static function get_server_value( string $key ): string {
		return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/**
	 * @since 6.9.8
	 *
	 * @param string $ip IP address.
	 * @return string The address, or an empty string when it isn't valid.
	 */
	private static function validate_ip( string $ip ): string {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * @since 6.9.8
	 *
	 * @param string $ip Valid IP address.
	 * @return bool
	 */
	private static function is_cloudflare_ip( string $ip ): bool {
		$address = (string) inet_pton( $ip );

		// A server listening on IPv6 and IPv4 together reports IPv4 addresses as ::ffff:a.b.c.d.
		if ( 16 === strlen( $address ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $address, 0, 12 ) ) {
			$address = substr( $address, 12 );
		}

		foreach ( self::CLOUDFLARE_RANGES as $range ) {
			list( $subnet, $bits ) = explode( '/', $range );
			$subnet                = (string) inet_pton( $subnet );

			if ( strlen( $subnet ) !== strlen( $address ) ) {
				continue;
			}

			$bytes = intdiv( (int) $bits, 8 );
			$mask  = ( 0xff << ( 8 - (int) $bits % 8 ) ) & 0xff;

			if ( substr( $address, 0, $bytes ) === substr( $subnet, 0, $bytes )
				&& ( 0 === $mask || ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $subnet[ $bytes ] ) & $mask ) )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $key         Transient key.
	 * @param int    $limit       Maximum count within the window.
	 * @param int    $window      Window length in seconds.
	 * @param string $log_context Logger handle.
	 * @param string $scope       Label for the log message.
	 * @param string $bucket      Bucket name, recorded as the last throttle.
	 * @return bool True when the counter is already at its limit.
	 */
	private static function count_and_check( string $key, int $limit, int $window, string $log_context, string $scope, string $bucket ): bool {
		$state = (array) get_transient( $key );

		// The elapsed check, not the transient TTL, defines the window, so the
		// window stays anchored to its first request.
		if ( empty( $state['start'] ) || ( time() - (int) $state['start'] ) >= $window ) {
			$state = [
				'start' => time(),
				'count' => 0,
			];
		}

		if ( $state['count'] >= $limit ) {
			// A sustained source would otherwise flood the log with an entry per request.
			if ( empty( $state['logged'] ) ) {
				Logger::notice( $log_context, sprintf( 'A request was throttled by the %s limit.', $scope ) );
				update_option(
					self::LAST_THROTTLED_OPTION,
					[
						'bucket' => $bucket,
						'scope'  => $scope,
						'time'   => time(),
					],
					false
				);
				$state['logged'] = true;
				set_transient( $key, $state, $window );
			}

			return true;
		}

		++$state['count'];
		// The TTL is only a garbage-collection backstop.
		set_transient( $key, $state, $window );

		return false;
	}
}
