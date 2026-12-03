<?php
/**
 * Thumbnails of synced images, made after the sync (canonical spec §6 step 5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Runtime;

/**
 * Making every registered image size (WordPress, WooCommerce and the theme together often ask for
 * eight or more) takes most of the time of an image import, often seconds per picture on shared
 * hosting. A synced image is stored with its full-size file at once, so the product is complete
 * right away, and its other sizes are made in the background on this store a moment later.
 * Until then WordPress shows the full-size file wherever a size is missing.
 */
final class ImageSizes {

	public const HOOK = 'svmp_image_sizes';

	/** Seconds one background run spends at most. */
	private const BUDGET_SECONDS = 20;

	/**
	 * Images imported in this request whose sizes are still to make.
	 *
	 * @var list<int>
	 */
	private static array $pending = array();

	/**
	 * Whether sizes are made later (filter `svmp_defer_image_sizes`, default true).
	 */
	public static function deferred(): bool {
		/**
		 * Whether a synced image's sizes are made in the background after the import.
		 *
		 * @param bool $defer Default true; false makes every size during the sync, as before.
		 */
		return (bool) apply_filters( 'svmp_defer_image_sizes', true );
	}

	/**
	 * Run an import without making sizes; remember the image for later.
	 *
	 * @param callable $import Returns the attachment ID, or a WP_Error.
	 * @return int|\WP_Error
	 */
	public static function without( callable $import ) {
		$none = static fn (): array => array();
		add_filter( 'intermediate_image_sizes_advanced', $none, PHP_INT_MAX );
		try {
			$id = $import();
		} finally {
			remove_filter( 'intermediate_image_sizes_advanced', $none, PHP_INT_MAX );
		}
		if ( is_int( $id ) && $id > 0 ) {
			if ( array() === self::$pending ) {
				// Also at the end of the request, should it stop before the media apply finishes.
				add_action( 'shutdown', array( self::class, 'schedule' ) );
			}
			self::$pending[] = $id;
		}
		return $id;
	}

	/**
	 * Queue one background run for the images imported in this request.
	 */
	public static function schedule(): void {
		$ids           = array_values( array_unique( self::$pending ) );
		self::$pending = array();
		if ( array() === $ids ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $ids ), Deactivator::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK, array( $ids ) );
	}

	/**
	 * Background run: make the missing sizes, then queue what is left.
	 *
	 * @param array<int, int|string> $ids Attachment IDs.
	 */
	public static function run( $ids ): void {
		Runtime::forWork();
		try {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$ids   = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
			$until = microtime( true ) + self::BUDGET_SECONDS;
			foreach ( $ids as $i => $id ) {
				if ( $i > 0 && microtime( true ) >= $until ) {
					self::$pending = array_slice( $ids, $i );
					self::schedule();
					return;
				}
				if ( wp_attachment_is_image( $id ) ) {
					wp_update_image_subsizes( $id );
				}
			}
		} finally {
			Runtime::endWork();
		}
	}
}
