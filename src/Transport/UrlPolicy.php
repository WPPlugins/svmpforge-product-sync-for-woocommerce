<?php
/**
 * Outbound URL policy and SSRF guard (canonical spec §6.5, §9.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Decides whether the plugin may contact a URL.
 */
final class UrlPolicy {

	/**
	 * Constructor.
	 *
	 * @param bool $allow_http          Plain HTTP allowed (only with SVMP_DEV_ALLOW_HTTP in a `local` environment).
	 * @param bool $allow_private_hosts Private, loopback and link-local addresses allowed (SVMP_ALLOW_PRIVATE_HOSTS).
	 */
	public function __construct(
		private readonly bool $allow_http = false,
		private readonly bool $allow_private_hosts = false
	) {
	}

	/**
	 * Build from wp-config constants.
	 */
	public static function fromEnvironment(): self {
		$local      = function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
		$allow_http = $local && defined( 'SVMP_DEV_ALLOW_HTTP' ) && SVMP_DEV_ALLOW_HTTP;
		$private    = defined( 'SVMP_ALLOW_PRIVATE_HOSTS' ) && SVMP_ALLOW_PRIVATE_HOSTS;
		return new self( (bool) $allow_http, (bool) $private );
	}

	/**
	 * Check a peer or media URL. Returns the lower-cased host.
	 *
	 * @param string        $url           Absolute URL.
	 * @param string[]      $allowed_hosts When non-empty, the host must be one of these (media downloads).
	 * @param callable|null $resolver      host => list of IPs; defaults to gethostbynamel().
	 * @throws SyncException With E4105 (host not allowed) or E1003 (unusable URL).
	 */
	public function assertAllowed( string $url, array $allowed_hosts = array(), ?callable $resolver = null ): string {
		return $this->inspect( $url, $allowed_hosts, $resolver )['host'];
	}

	/**
	 * Check a URL and return the host plus the IPs that passed the private-address check.
	 *
	 * Callers that then connect must pin those IPs (pinCurl()); they must not resolve the host
	 * again, or a later DNS answer could point at a private address the check never saw.
	 *
	 * @param string        $url           Absolute URL.
	 * @param string[]      $allowed_hosts When non-empty, the host must be one of these (media downloads).
	 * @param callable|null $resolver      host => list of IPs; defaults to gethostbynamel().
	 * @return array{host: string, ips: list<string>}
	 * @throws SyncException With E4105 (host not allowed) or E1003 (unusable URL).
	 */
	public function inspect( string $url, array $allowed_hosts = array(), ?callable $resolver = null ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			throw new SyncException( ErrorCode::ConnectionError, 'Invalid URL.' );
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $this->allow_http ) ) {
			throw new SyncException( ErrorCode::ConnectionError, 'HTTPS is required.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw new SyncException( ErrorCode::ConnectionError, 'Credentials in URLs are not allowed.' );
		}

		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$host = trim( $host, '[]' );

		if ( array() !== $allowed_hosts ) {
			$allowed = array_map( static fn ( string $h ): string => strtolower( rtrim( $h, '.' ) ), $allowed_hosts );
			if ( ! in_array( $host, $allowed, true ) ) {
				throw new SyncException( ErrorCode::MediaHostNotAllowed, 'Host is not on the allow-list.', array( 'host' => $host ) );
			}
		}

		$ips = filter_var( $host, FILTER_VALIDATE_IP )
			? array( $host )
			: array_values(
				array_filter(
					array_map( 'strval', (array) ( $resolver ? $resolver( $host ) : self::resolve( $host ) ) )
				)
			);
		if ( array() === $ips ) {
			throw new SyncException( ErrorCode::ConnectionError, 'Host could not be resolved.', array( 'host' => $host ) );
		}

		// This website itself (the Hub's own shop) may resolve to a local address on hosts that map
		// their own domains internally; WordPress allows that for the site's own host too.
		if ( ! $this->allow_private_hosts && ! self::ownHost( $host ) ) {
			foreach ( $ips as $ip ) {
				if ( self::isPrivate( (string) $ip ) ) {
					throw new SyncException( ErrorCode::MediaHostNotAllowed, 'Private or reserved addresses are not allowed.', array( 'host' => $host ) );
				}
			}
		}

		return array(
			'host' => $host,
			'ips'  => $ips,
		);
	}

	/**
	 * Pin a cURL handle to IPs that already passed inspect(). Never resolves the host again.
	 *
	 * @param string       $host Host returned by inspect().
	 * @param string       $url  Absolute URL (for the port).
	 * @param list<string> $ips  IPs returned by inspect().
	 */
	public static function pinCurl( string $host, string $url, array $ips ): \Closure {
		$ip       = '';
		$fallback = '';
		foreach ( $ips as $candidate ) {
			$candidate = (string) $candidate;
			if ( false === filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				continue;
			}
			if ( ! self::isPrivate( $candidate ) ) {
				$ip = $candidate;
				break;
			}
			if ( '' === $fallback ) {
				$fallback = $candidate;
			}
		}
		if ( '' === $ip ) {
			$ip = $fallback;
		}
		$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: ( str_starts_with( $url, 'https:' ) ? 443 : 80 ) );
		return static function ( $handle ) use ( $host, $ip, $port ): void {
			if ( '' !== $ip && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $ip ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress http_api_curl handle, used only to pin DNS. The request itself is wp_safe_remote_get() / wp_safe_remote_request().
			}
		};
	}

	/**
	 * Whether a host is this website's own.
	 *
	 * @param string $host Lower-cased host.
	 */
	private static function ownHost( string $host ): bool {
		if ( ! function_exists( 'home_url' ) ) {
			return false;
		}
		$own = strtolower( rtrim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.' ) );
		return '' !== $own && $own === $host;
	}

	/**
	 * Whether an IP is private, loopback, link-local or otherwise reserved.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 */
	public static function isPrivate( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		$public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		if ( false === $public ) {
			return true;
		}
		// FILTER_FLAG_NO_RES_RANGE does not cover every special range on all PHP builds.
		$lower = strtolower( $ip );
		foreach ( array( '100.64.', '169.254.', '0.', '127.', 'fe80:', 'fc', 'fd', '::1', '::ffff:127.', '::ffff:10.', '::ffff:192.168.' ) as $prefix ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return true;
			}
		}
		if ( preg_match( '/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip ) ) {
			return true; // 100.64.0.0/10 carrier-grade NAT.
		}
		return false;
	}

	/**
	 * Resolve a host to IPv4 addresses.
	 *
	 * @param string $host Host name.
	 * @return list<string>
	 */
	public static function resolve( string $host ): array {
		$ips = gethostbynamel( $host );
		return is_array( $ips ) ? array_values( $ips ) : array();
	}
}
