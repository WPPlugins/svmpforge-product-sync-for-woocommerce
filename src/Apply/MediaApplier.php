<?php
/**
 * Media phase of an apply (canonical spec §6 step 5, api-specification §5.2 "media").
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Outbox\LocalMap;
use Svmpforge\ProductSync\Transport\UrlPolicy;
use WC_Product;

/**
 * Downloads only from the source's approved hosts, with no redirects and the connection pinned to
 * the IP that passed the private-address check. Files are checked for type, size and checksum, and
 * an image already imported (same `gm_` ID or same sha256) is reused. A CDN or image optimizer in
 * front of the source can serve the same picture with other bytes (re-compressed or converted):
 * such a file is accepted when it is a complete image of an allowed type, never when it is not.
 */
final class MediaApplier {

	public const MAX_BYTES = 10485760;

	public const MIMES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' );

	/**
	 * Constructor.
	 *
	 * @param UrlPolicy      $policy SSRF guard.
	 * @param CopyEdits|null $edits  Local edit baseline (images set here are not local edits).
	 */
	public function __construct( private readonly UrlPolicy $policy, private readonly ?CopyEdits $edits = null ) {
	}

	/**
	 * An attachment already on this store for a media object, or 0.
	 *
	 * @param string $gmid   Global media ID.
	 * @param string $sha256 File checksum.
	 */
	public static function findExisting( string $gmid, string $sha256 ): int {
		global $wpdb;
		if ( '' !== $gmid ) {
			// The local map has a unique index on the global ID; postmeta values have none.
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.local_id FROM %i m JOIN %i p ON p.ID = m.local_id AND p.post_type = 'attachment' WHERE m.gid = %s",$wpdb->prefix . 'svmp_local_map',$wpdb->posts, $gmid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			if ( $id > 0 ) {
				return $id;
			}
		}
		foreach ( array(
			'_svmp_gpid'   => $gmid,
			'_svmp_sha256' => $sha256,
		) as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i p ON p.ID = pm.post_id AND p.post_type = 'attachment' WHERE pm.meta_key = %s AND pm.meta_value = %s LIMIT 1",$wpdb->postmeta,$wpdb->posts, $key, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Indexed meta lookup.
			if ( $id > 0 ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Import media and attach it to the product (or its variations).
	 *
	 * @param WC_Product                 $product Product copy.
	 * @param list<array<string, mixed>> $media   Media objects with `gmid`, `src`, `sha256`, `role`, `position`, `variation_gvid`.
	 * @param string[]                   $hosts   Allowed source hosts.
	 * @param float|null                 $until   Time (microtime) after which no further image is
	 *                                            downloaded: those are answered `not_processed` and
	 *                                            come with the Hub's next request. One download
	 *                                            always happens, so every request makes progress.
	 * @return array{status: string, media: list<array<string, mixed>>}
	 */
	public function apply( WC_Product $product, array $media, array $hosts, ?float $until = null ): array {
		$results = array();
		$gallery = array();
		$failed  = 0;
		$later   = 0;
		$new     = 0;
		foreach ( $media as $item ) {
			$item = (array) $item;
			$gmid = (string) ( $item['gmid'] ?? '' );
			if ( null !== $until && $new > 0 && microtime( true ) >= $until ) {
				++$later;
				$results[] = array(
					'gmid'      => $gmid,
					'status'    => 'not_processed',
					'svmp_code' => ErrorCode::BatchIncomplete->value,
				);
				continue;
			}
			try {
				$id      = self::findExisting( $gmid, (string) ( $item['sha256'] ?? '' ) );
				$status  = $id > 0 ? 'reused' : 'applied';
				$changed = false;
				if ( 0 === $id ) {
					++$new;
					$id = $this->import( $item, $hosts, $product->get_id(), $changed );
				}
				$this->describe( $id, $gmid, $item );
				LocalMap::put( $gmid, 'media', $id, $product->get_id(), 'copy' );

				$role = (string) ( $item['role'] ?? 'gallery' );
				if ( '' !== (string) ( $item['variation_gvid'] ?? '' ) ) {
					$variation = $this->variation( (string) $item['variation_gvid'] );
					if ( null !== $variation ) {
						$variation->set_image_id( $id );
						$variation->save();
						$this->edits?->baseline( $variation->get_id() );
					}
				} elseif ( 'main' === $role ) {
					$product->set_image_id( $id );
				} else {
					$gallery[ (int) ( $item['position'] ?? count( $gallery ) ) ] = $id;
				}
				$results[] = array(
					'gmid'     => $gmid,
					'status'   => $status,
					'local_id' => $id,
				) + ( $changed ? array( 'note' => 'served_differently' ) : array() );
			} catch ( SyncException $e ) {
				++$failed;
				$results[] = array(
					'gmid'      => $gmid,
					'status'    => 'failed',
					'svmp_code' => $e->error->value,
					'message'   => $e->getMessage(),
				);
			}
		}

		if ( array() !== $gallery ) {
			ksort( $gallery );
			$product->set_gallery_image_ids( array_values( array_unique( array_merge( $product->get_gallery_image_ids( 'edit' ), $gallery ) ) ) );
		}
		$product->save();
		$this->edits?->baseline( $product->get_id() );
		ImageSizes::schedule();

		$status = 'applied';
		if ( $failed > 0 ) {
			$status = count( $media ) === $failed ? 'failed' : 'partial';
		} elseif ( $later > 0 ) {
			$status = 'incomplete';
		}
		return array(
			'status' => $status,
			'media'  => $results,
		);
	}

	/**
	 * Download, validate and sideload one file.
	 *
	 * @param array<string, mixed> $item    Media object.
	 * @param string[]             $hosts   Allowed hosts.
	 * @param int                  $post_id Parent post.
	 * @param bool                 $changed Set when the image arrived with other bytes than the source's file.
	 * @return int Attachment ID.
	 * @throws SyncException With E4101–E4105.
	 */
	private function import( array $item, array $hosts, int $post_id, bool &$changed = false ): int {
		$src = (string) ( $item['src'] ?? '' );
		if ( array() === $hosts ) {
			throw new SyncException( ErrorCode::MediaHostNotAllowed, 'No approved media hosts for this source.' );
		}
		$checked = $this->policy->inspect( $src, $hosts );
		$host    = $checked['host'];

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( (string) ( $item['filename'] ?? 'svmp-media' ) );
		$pin = UrlPolicy::pinCurl( $host, $src, $checked['ips'] );
		add_action( 'http_api_curl', $pin );
		try {
			$response = wp_safe_remote_get(
				$src,
				array(
					'timeout'             => 30,
					'redirection'         => 0,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => self::MAX_BYTES + 1,
					'reject_unsafe_urls'  => true,
					// The original format, untouched: CDNs that convert images by content negotiation
					// (WebP, AVIF) or transform them on the way are asked not to.
					'headers'             => array(
						'Accept'        => self::accept( (string) ( $item['mime'] ?? '' ) ),
						'Cache-Control' => 'no-transform',
					),
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin );
		}

		try {
			if ( is_wp_error( $response ) ) {
				throw new SyncException( ErrorCode::MediaFetchFailed, 'Download failed: ' . $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 404 === $code || 410 === $code ) {
				throw new SyncException( ErrorCode::MediaNotFound, 'The image no longer exists at the source.' );
			}
			if ( 200 !== $code ) {
				throw new SyncException( ErrorCode::MediaFetchFailed, sprintf( 'Download returned HTTP %d.', $code ) );
			}
			$size = (int) filesize( $tmp );
			if ( $size > self::MAX_BYTES ) {
				throw new SyncException( ErrorCode::MediaTooLarge, 'The image is larger than 10 MB.' );
			}
			$length = self::header( $response, 'content-length' );
			$coding = strtolower( self::header( $response, 'content-encoding' ) );
			if ( ctype_digit( $length ) && in_array( $coding, array( '', 'identity' ), true ) && (int) $length !== $size ) {
				throw new SyncException( ErrorCode::MediaFetchFailed, 'The download stopped before the whole image arrived.' );
			}

			$name     = sanitize_file_name( (string) ( $item['filename'] ?? wp_basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) ) );
			$check    = wp_check_filetype_and_ext( $tmp, $name );
			$allowed  = ! empty( $check['type'] ) && in_array( $check['type'], (array) apply_filters( 'svmp_media_allowed_mimes', self::MIMES ), true );
			$expected = (string) ( $item['sha256'] ?? '' );
			if ( '' !== $expected && ! hash_equals( $expected, (string) hash_file( 'sha256', $tmp ) ) ) {
				// The same picture re-compressed or converted on the way is fine; a web page is not.
				if ( ! $allowed || ! self::isImage( $tmp ) ) {
					throw new SyncException( ErrorCode::MediaFetchFailed, self::refused( $tmp, $host ) );
				}
				$changed = true;
			}
			if ( ! $allowed ) {
				throw new SyncException( ErrorCode::MediaTypeNotAllowed, 'This file type is not allowed.' );
			}

			$sideload = static fn () => media_handle_sideload(
				array(
					'name'     => $name,
					'tmp_name' => $tmp,
				),
				$post_id,
				(string) ( $item['title'] ?? '' )
			);
			// The full-size file now, the other sizes in the background (most of the import time).
			$id = ImageSizes::deferred() ? ImageSizes::without( $sideload ) : $sideload();
			if ( is_wp_error( $id ) ) {
				throw new SyncException( ErrorCode::MediaFetchFailed, 'Could not store the image: ' . $id->get_error_message() );
			}
			$tmp = '';
			update_post_meta( $id, '_svmp_sha256', '' !== $expected ? $expected : (string) hash_file( 'sha256', (string) get_attached_file( $id ) ) );
			return (int) $id;
		} finally {
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * `Accept` header asking for the file's own format first.
	 *
	 * @param string $mime Type on the source ('' when unknown).
	 */
	private static function accept( string $mime ): string {
		return ( in_array( $mime, self::MIMES, true ) ? $mime . ', image/*;q=0.8' : 'image/*' ) . ', */*;q=0.5';
	}

	/**
	 * One response header ('' when absent; the last value when sent twice).
	 *
	 * @param array<string, mixed> $response Response.
	 * @param string               $name     Header.
	 */
	private static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return trim( (string) ( is_array( $value ) ? end( $value ) : $value ) );
	}

	/**
	 * Whether a file is a picture with a size (not a web page or a cut-off download).
	 *
	 * @param string $file Path.
	 */
	private static function isImage( string $file ): bool {
		$size = wp_getimagesize( $file );
		return is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0;
	}

	/**
	 * Why a file with other bytes than the source's was refused, in words an admin can act on.
	 *
	 * @param string $file Downloaded file.
	 * @param string $host Source host.
	 */
	private static function refused( string $file, string $host ): string {
		$start = (string) file_get_contents( $file, false, null, 0, 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file.
		if ( 1 === preg_match( '/<(!doctype|html|head|body|script|title)\b/i', $start ) ) {
			return sprintf( 'The source website sent a web page instead of the image: a firewall, CDN or bot protection on %s blocks image downloads from this store.', $host );
		}
		return 'The downloaded file is not a complete image and does not match the file on the source website.';
	}

	/**
	 * Identity meta and text fields of an attachment (mapping §3.13).
	 *
	 * @param int                  $id   Attachment ID.
	 * @param string               $gmid Global media ID.
	 * @param array<string, mixed> $item Media object.
	 */
	private function describe( int $id, string $gmid, array $item ): void {
		update_post_meta( $id, '_svmp_gpid', $gmid );
		if ( isset( $item['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wc_clean( (string) $item['alt'] ) );
		}
	}

	/**
	 * Local variation for a GVID.
	 *
	 * @param string $gvid GVID.
	 */
	private function variation( string $gvid ): ?WC_Product {
		global $wpdb;
		$id      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE gid = %s",$wpdb->prefix . 'svmp_local_map', $gvid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$product = $id > 0 ? wc_get_product( $id ) : null;
		return $product instanceof WC_Product && $product->get_meta( DurableCapture::META_GPID ) === $gvid ? $product : null;
	}
}
