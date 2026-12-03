<?php
/**
 * Outbound HTTP response value object.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Status, headers and raw body of a peer response.
 */
final class HttpResponse {

	/**
	 * Constructor.
	 *
	 * @param int                   $status   HTTP status; 0 when no response arrived.
	 * @param array<string, string> $headers  Lower-cased header names.
	 * @param string                $body     Raw body.
	 * @param string|null           $wp_error Transport error code when no response arrived.
	 * @param int                   $duration_ms Round-trip time.
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $headers,
		public readonly string $body,
		public readonly ?string $wp_error = null,
		public readonly int $duration_ms = 0
	) {
	}

	/**
	 * Decoded JSON body, or an empty array.
	 *
	 * @return array<string, mixed>
	 */
	public function json(): array {
		$data = json_decode( self::stripNoise( $this->body ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * A body without the byte-order marks and blank lines that a theme or plugin file can print
	 * around a JSON answer (JSON itself never starts or ends with them).
	 *
	 * @param string $body Raw body.
	 */
	public static function stripNoise( string $body ): string {
		return trim( $body, " \t\n\r\0\x0B\xEF\xBB\xBF" );
	}

	/**
	 * Header value or empty string.
	 *
	 * @param string $name Header name.
	 */
	public function header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}

	/**
	 * `data.svmp_code` from an error envelope, if present.
	 */
	public function svmpCode(): ?string {
		$data = $this->json();
		$code = $data['data']['svmp_code'] ?? null;
		return is_string( $code ) ? $code : null;
	}

	/**
	 * Whether Product Sync itself answered (its error envelope or a response signature), as
	 * opposed to a firewall, CDN, cache or the host answering in front of it.
	 */
	public function fromPlugin(): bool {
		return null !== $this->svmpCode() || str_starts_with( (string) ( $this->json()['code'] ?? '' ), 'svmp_' ) || '' !== $this->header( 'x-svmp-response-signature' );
	}

	/**
	 * What answered, in words for an admin: the status, the page title, the server and where a
	 * redirect points to (`HTTP 403 "Forbidden", server: LiteSpeed`).
	 */
	public function describe(): string {
		if ( 0 === $this->status ) {
			return (string) $this->wp_error;
		}
		$parts = array( 'HTTP ' . $this->status );
		if ( 1 === preg_match( '#<title[^>]*>(.*?)</title>#is', substr( $this->body, 0, 8192 ), $m ) ) {
			$title = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) ) );
			if ( '' !== $title ) {
				$parts[] = '"' . substr( $title, 0, 80 ) . '"';
			}
		} elseif ( '' !== (string) ( $this->json()['message'] ?? '' ) ) {
			$parts[] = '"' . substr( (string) $this->json()['message'], 0, 120 ) . '"';
		}
		if ( '' !== $this->header( 'server' ) ) {
			$parts[] = 'server: ' . substr( $this->header( 'server' ), 0, 40 );
		}
		if ( $this->status >= 300 && $this->status < 400 && '' !== $this->header( 'location' ) ) {
			$parts[] = 'to ' . substr( $this->header( 'location' ), 0, 200 );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Whether the status is 2xx.
	 */
	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300;
	}
}
