<?php
/**
 * Classifies failed peer responses (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\RetryClass;

/**
 * Uses the `svmp_code` in the error body first, then the HTTP status.
 */
final class ErrorClassifier {

	/**
	 * Map a response to an error code.
	 *
	 * An answer that carries no `svmp_code` did not come from Product Sync: a firewall, CDN, bot
	 * protection, cache or the host answered in its place. That says nothing about the product
	 * in the request, so it is never a permanent verdict on it: a page with "Forbidden" or
	 * "Not Acceptable" is retried like an unavailable store, and a missing route (Product Sync
	 * not active there, or no longer a store) holds the store's changes until it answers again.
	 *
	 * @param int         $status     HTTP status, 0 when no response was received.
	 * @param string|null $svmp_code  `data.svmp_code` from the body, if any.
	 * @param string|null $wp_error   WP_Error code from the HTTP API when no response arrived.
	 */
	public static function code( int $status, ?string $svmp_code, ?string $wp_error = null ): ErrorCode {
		if ( null !== $svmp_code && '' !== $svmp_code ) {
			$known = ErrorCode::fromAny( $svmp_code );
			if ( null !== $known ) {
				return $known;
			}
		}

		if ( 0 === $status ) {
			return self::isTimeout( $wp_error ) ? ErrorCode::Timeout : ErrorCode::ConnectionError;
		}

		return match ( true ) {
			in_array( $status, array( 408, 504, 522, 524 ), true ) => ErrorCode::Timeout,
			429 === $status => ErrorCode::RateLimited,
			$status >= 300 && $status < 400 => ErrorCode::ConnectionError, // Redirects are never followed.
			401 === $status => ErrorCode::BadSignature,
			404 === $status || 410 === $status => ErrorCode::SiteDisabled, // Route missing: plugin inactive or the site is no store.
			409 === $status => ErrorCode::IdentityConflict,
			413 === $status => ErrorCode::EventTooLarge,
			default => ErrorCode::DestinationUnavailable, // 400, 403, 405, 406, 451, 5xx, …: blocked or broken in front of the plugin.
		};
	}

	/**
	 * Whether a transport error is a timeout (connecting or waiting for the answer).
	 *
	 * @param string|null $wp_error Transport error text.
	 */
	public static function isTimeout( ?string $wp_error ): bool {
		if ( null === $wp_error || '' === $wp_error ) {
			return false;
		}
		return false !== stripos( $wp_error, 'timed out' ) || 1 === preg_match( '/\bcURL error 28\b|\btimeout after\b/i', $wp_error );
	}

	/**
	 * Retry class for a response.
	 *
	 * @param int         $status    HTTP status.
	 * @param string|null $svmp_code `data.svmp_code`, if any.
	 * @param string|null $wp_error  Transport error code.
	 */
	public static function classify( int $status, ?string $svmp_code, ?string $wp_error = null ): RetryClass {
		return self::code( $status, $svmp_code, $wp_error )->retryClass();
	}
}
