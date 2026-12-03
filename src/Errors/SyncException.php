<?php
/**
 * Exception carrying an SVMP error code.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Errors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RuntimeException;

/**
 * Thrown inside the plugin; converted to a REST error envelope at the edge.
 */
final class SyncException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param ErrorCode            $error   Catalogued code.
	 * @param string               $message Safe, non-secret message.
	 * @param array<string, mixed> $details Structured details. Never secrets.
	 */
	public function __construct(
		public readonly ErrorCode $error,
		string $message = '',
		public readonly array $details = array()
	) {
		parent::__construct( '' !== $message ? $message : $error->value );
	}
}
