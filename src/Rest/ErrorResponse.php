<?php
/**
 * Converts exceptions to the REST error envelope (api-specification §1.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\RetryClass;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\Redactor;
use WP_Error;

/**
 * Builds WP_Error objects with `svmp_code`, `retryable` and redacted details.
 */
final class ErrorResponse {

	/**
	 * Error for a catalogued failure.
	 *
	 * @param SyncException $e Failure.
	 */
	public static function fromException( SyncException $e ): WP_Error {
		return self::make( $e->error, $e->getMessage(), $e->details );
	}

	/**
	 * Error for a code with a message.
	 *
	 * @param ErrorCode            $code    Code.
	 * @param string               $message Safe message.
	 * @param array<string, mixed> $details Details; secrets are removed.
	 */
	public static function make( ErrorCode $code, string $message, array $details = array() ): WP_Error {
		$status    = $code->httpStatus();
		$rest_code = $code->restCode();
		$reason    = (string) ( $details['reason'] ?? '' );
		if ( 'code_expired' === $reason ) {
			$status    = 410;
			$rest_code = 'svmp_code_expired';
		} elseif ( 'product_not_linked' === $reason ) {
			$status    = 404;
			$rest_code = 'svmp_product_not_linked';
		} elseif ( 'rotation_in_progress' === $reason ) {
			$status    = 409;
			$rest_code = 'svmp_rotation_in_progress';
		}
		$data = array(
			'status'    => $status,
			'svmp_code' => $code->value,
			'retryable' => RetryClass::Temporary === $code->retryClass(),
			'details'   => Redactor::redact( $details ),
		);
		return new WP_Error( $rest_code, $message, $data );
	}
}
