<?php
/**
 * What shared hosting does to sync traffic: page caches, short PHP time limits, slow image work.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Apply\ImageSizes;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Transport\HttpResponse;
use WC_Product_Simple;
use WP_UnitTestCase;

final class HostingTest extends WP_UnitTestCase {

	use PairedSites;

	private const GPID = 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8H1';

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * A photo-sized PNG (big enough for WordPress to make its image sizes from it).
	 *
	 * @param int $shade Colour, so each file has its own bytes.
	 */
	private static function photo( int $shade ): string {
		$img = imagecreatetruecolor( 900, 900 );
		imagefilledrectangle( $img, 0, 0, 900, 900, imagecolorallocate( $img, $shade, 120, 200 ) );
		ob_start();
		imagepng( $img );
		return (string) ob_get_clean();
	}

	/**
	 * Serve photos from source.example, each download taking `$ms`.
	 *
	 * @param array<string, string> $files File name → bytes.
	 * @param int                   $ms    Download time.
	 */
	private static function serve( array $files, int $ms ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $files, $ms ) {
				$file = wp_basename( (string) $url );
				if ( ! str_starts_with( (string) $url, 'https://source.example/' ) || ! isset( $files[ $file ] ) ) {
					return $pre;
				}
				usleep( $ms * 1000 );
				file_put_contents( $args['filename'], $files[ $file ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
			},
			5,
			3
		);
	}

	public function test_product_sync_answers_are_never_stored_by_a_page_cache(): void {
		$before = did_action( 'litespeed_control_set_nocache' );
		$this->call( 'GET', '/info' );
		$this->assertSame( $before + 1, did_action( 'litespeed_control_set_nocache' ), 'LiteSpeed Cache is told not to keep the answer.' );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );

		// Other routes are none of its business.
		rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/types' ) );
		$this->assertSame( $before + 1, did_action( 'litespeed_control_set_nocache' ) );
	}

	public function test_images_stop_in_time_and_their_sizes_are_made_afterwards(): void {
		$files = array(
			'one.png'   => self::photo( 10 ),
			'two.png'   => self::photo( 20 ),
			'three.png' => self::photo( 30 ),
		);
		self::serve( $files, 400 );
		$product = new WC_Product_Simple();
		$product->set_props( array( 'name' => 'Copy', 'sku' => 'HOST-1', 'status' => 'publish' ) );
		$id = $product->save();
		update_post_meta( $id, DurableCapture::META_GPID, self::GPID );

		$media = array();
		$i     = 0;
		foreach ( $files as $name => $bytes ) {
			$media[] = array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8H' . ( ++$i ), 'src' => 'https://source.example/' . $name, 'sha256' => hash( 'sha256', $bytes ), 'filename' => $name, 'mime' => 'image/png', 'role' => 1 === $i ? 'main' : 'gallery', 'position' => $i );
		}
		$item  = array( 'delivery_id' => 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8H1', 'event_id' => 'evt_01JAB3J9X1Y2Z3A4B5C6D7E8H1', 'gpid' => self::GPID, 'target_local_id' => $id, 'media' => $media, 'source_media_hosts' => array( 'source.example' ) );
		$batch = static fn ( string $batch_id ): array => array( 'batch_id' => $batch_id, 'phase' => 'media', 'budget' => array( 'time_ms' => 600 ), 'items' => array( $item ) );
		add_filter( 'svmp_apply_batch_budget', static fn ( $b ) => array( 'time_ms' => 600 ) + $b );

		// Two downloads fit into the store's budget; the third waits for the next request.
		$first = $this->plugin->applier->applyBatch( $batch( 'bat_h1' ) );
		$this->assertSame( 'incomplete', $first['results'][0]['status'] );
		$this->assertSame( array( 'applied', 'applied', 'not_processed' ), array_column( $first['results'][0]['media'], 'status' ) );
		$this->assertSame( 'SVMP-E1008', $first['results'][0]['media'][2]['svmp_code'] );

		// Stored with the full-size file only; the sizes are queued for the background.
		$main = wc_get_product( $id )->get_image_id();
		$this->assertGreaterThan( 0, $main );
		$this->assertSame( array(), (array) ( wp_get_attachment_metadata( $main )['sizes'] ?? array() ) );
		$queued = as_get_scheduled_actions( array( 'hook' => ImageSizes::HOOK, 'status' => 'pending' ) );
		$this->assertCount( 1, $queued );
		$ids = (array) array_values( $queued )[0]->get_args()[0];
		$this->assertCount( 2, $ids );

		// The next request reuses what is there and brings the rest.
		$second = $this->plugin->applier->applyBatch( $batch( 'bat_h2' ) );
		$this->assertSame( array( 'reused', 'reused', 'applied' ), array_column( $second['results'][0]['media'], 'status' ) );
		$this->assertSame( 'applied', $second['results'][0]['status'] );
		$this->assertCount( 2, wc_get_product( $id )->get_gallery_image_ids() );

		ImageSizes::run( $ids );
		$sizes = (array) ( wp_get_attachment_metadata( $main )['sizes'] ?? array() );
		$this->assertArrayHasKey( 'thumbnail', $sizes );
		$this->assertArrayHasKey( 'woocommerce_thumbnail', $sizes );
	}

	public function test_images_the_store_had_no_time_for_go_next_without_using_an_attempt(): void {
		global $wpdb;
		$store = $this->pairSites();
		Formats::insert(
			"{$wpdb->prefix}svmp_deliveries",
			array(
				'delivery_id'  => 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8H2',
				'event_id'     => 'evt_01JAB3J9X1Y2Z3A4B5C6D7E8H2',
				'site_id'      => $store,
				'type'         => 'product.created',
				'gpid'         => self::GPID,
				'phase'        => 'media',
				'status'       => 'processing',
				'attempts'     => 2,
				'max_attempts' => 8,
				'media_total'  => 3,
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$row    = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE delivery_id = 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8H2'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = array(
			'status' => 'incomplete',
			'media'  => array(
				array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8H1', 'status' => 'applied', 'local_id' => 71 ),
				array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8H2', 'status' => 'not_processed', 'svmp_code' => 'SVMP-E1008' ),
				array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8H3', 'status' => 'not_processed', 'svmp_code' => 'SVMP-E1008' ),
			),
		);
		$method = new \ReflectionMethod( Dispatcher::class, 'mediaResult' );
		$method->setAccessible( true );
		$method->invoke( $this->plugin->dispatcher, $row, $result, new HttpResponse( 200, array(), '' ), 'bat_h3' );

		$after = $wpdb->get_row( "SELECT status, attempts, media_done, next_attempt_at, last_error_code FROM {$wpdb->prefix}svmp_deliveries WHERE delivery_id = 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8H2'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( 'pending', '1', '1' ), array( $after['status'], $after['attempts'], $after['media_done'] ), 'Back in the lane at once, the attempt given back, one image counted.' );
		$this->assertNull( $after['next_attempt_at'] );
	}
}
