<?php
/**
 * The store applier through WooCommerce CRUD (roadmap Phase 6, mapping §9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Detection\StockListener;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use WC_Product;
use WP_UnitTestCase;

final class ApplyTest extends WP_UnitTestCase {

	private Plugin $plugin;

	private int $seq = 0;

	public function set_up(): void {
		parent::set_up();
		$this->plugin = Plugin::instance();
		// Listeners active, so the test proves that applies emit nothing.
		( new ProductListener( $this->plugin->capture ) )->register();
		( new StockListener( $this->plugin->capture, $this->plugin->outbox ) )->register();
	}

	public function tear_down(): void {
		// Attribute taxonomies registered at runtime outlive the rolled-back test data.
		foreach ( array( 'pa_material', 'pa_size' ) as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		parent::tear_down();
	}

	private function eventId(): string {
		++$this->seq;
		return 'evt_01JAB3K2N4P6R8T0V2X4Z6' . str_pad( strtoupper( base_convert( (string) $this->seq, 10, 32 ) ), 4, '0', STR_PAD_LEFT );
	}

	/**
	 * A fields-phase request.
	 *
	 * @param array<string, mixed> $event      Event overrides.
	 * @param array<string, mixed> $extra      Request overrides.
	 * @return array<string, mixed>
	 */
	private function request( array $event, array $extra = array() ): array {
		return $extra + array(
			'delivery_id' => 'dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH',
			'phase'       => 'fields',
			'mode'        => 'normal',
			'event'       => $event + array(
				'event_id'      => $this->eventId(),
				'schema'        => 1,
				'emitting_site' => 'site_sourceaa',
				'source_site'   => 'site_sourceaa',
				'source_id'     => 501,
				'gvid'          => null,
				'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			'target_local_id' => 0,
			'refs'            => array(),
			'directives'      => array( 'create_status' => 'draft' ),
		);
	}

	private const GPID = 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8F9';

	/**
	 * Full eligible field set of a simple product, in the Hub → store shape.
	 *
	 * @return array<string, mixed>
	 */
	private static function fields(): array {
		return array(
			'type'              => 'simple',
			'name'              => 'Linen shirt',
			'slug'              => 'linen-shirt',
			'status'            => 'publish',
			'description'       => '<p>Soft</p><script>alert(1)</script>',
			'short_description' => 'Short',
			'sku'               => 'LS-01',
			'regular_price'     => '40.00',
			'sale_price'        => '',
			'tax_status'        => 'taxable',
			'tax_class'         => '',
			'manage_stock'      => true,
			'backorders'        => 'no',
			'weight'            => '0.3',
			'dimensions'        => array( 'length' => '30', 'width' => '20', 'height' => '2' ),
			'shipping_class'    => '',
			'categories'        => array(
				array( 'gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8AA', 'slug' => 'clothing', 'name' => 'Clothing', 'parent_gtid' => '' ),
				array( 'gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8AB', 'slug' => 'shirts', 'name' => 'Shirts', 'parent_gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8AA' ),
			),
			'tags'              => array( array( 'gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8AC', 'slug' => 'summer', 'name' => 'Summer' ) ),
			'attributes'        => array(
				array( 'is_taxonomy' => true, 'taxonomy' => 'pa_material', 'label' => 'Material', 'options' => array( array( 'gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8AD', 'slug' => 'linen', 'name' => 'Linen' ) ), 'position' => 0, 'visible' => true, 'variation' => false ),
				array( 'is_taxonomy' => false, 'name' => 'Fit', 'options' => array( 'Regular' ), 'position' => 1, 'visible' => true, 'variation' => false ),
			),
			'image'             => array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8AE', 'sha256' => 'none', 'src' => 'https://source.example/a.png', 'filename' => 'a.png' ),
		);
	}

	private function create(): array {
		return $this->plugin->applier->apply(
			$this->request(
				array(
					'type'    => 'product.created',
					'gpid'    => self::GPID,
					'version' => 1,
					'full'    => true,
					'fields'  => self::fields(),
				),
				array( 'directives' => array( 'create_status' => 'draft', 'stock_quantity' => 10, 'stock_baseline_seq' => 5 ) )
			)
		);
	}

	private function outboxRows(): int {
		global $wpdb;
		$this->plugin->capture->flush();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_create_copy_with_terms_attributes_and_stock_baseline(): void {
		$r = $this->create();
		$this->assertSame( 'applied', $r['status'] );
		$this->assertTrue( $r['created'] );

		$p = wc_get_product( $r['local_id'] );
		$this->assertSame( 'draft', $p->get_status(), 'New copies start as drafts.' );
		$this->assertSame( 'Linen shirt', $p->get_name() );
		$this->assertSame( '<p>Soft</p>alert(1)', $p->get_description(), 'Rich text is filtered with wp_kses_post.' );
		$this->assertSame( '40.00', $p->get_regular_price() );
		$this->assertSame( 10, $p->get_stock_quantity() );
		$this->assertSame( '30', $p->get_length() );
		$this->assertSame( 'copy', $p->get_meta( DurableCapture::META_ROLE ) );
		$this->assertSame( self::GPID, $p->get_meta( DurableCapture::META_GPID ) );
		$this->assertSame( '5', $p->get_meta( DurableCapture::META_SEQ ) );

		$cats = wp_get_object_terms( $p->get_id(), 'product_cat', array( 'fields' => 'all' ) );
		$this->assertEqualsCanonicalizing( array( 'clothing', 'shirts' ), wp_list_pluck( $cats, 'slug' ) );
		$shirts = get_term_by( 'slug', 'shirts', 'product_cat' );
		$this->assertSame( get_term_by( 'slug', 'clothing', 'product_cat' )->term_id, $shirts->parent, 'Hierarchy kept.' );

		$attributes = $p->get_attributes();
		$this->assertArrayHasKey( 'pa_material', $attributes, 'Missing attribute taxonomy was created.' );
		$this->assertSame( array( 'Regular' ), $attributes['fit']->get_options() );

		$this->assertCount( 4, $r['terms_linked'], 'Links are reported to the Hub (2 categories, 1 tag, 1 attribute term).' );
		$this->assertSame( 1, $r['media_pending'], 'The image waits for the media phase.' );
		$this->assertSame( 0, $this->outboxRows(), 'Applies never emit events (loop prevention).' );
	}

	public function test_update_writes_only_present_keys_and_keeps_status(): void {
		$r = $this->create();
		$p = wc_get_product( $r['local_id'] );
		$p->set_short_description( 'Local text' );
		$p->save();
		$this->plugin->capture->flush();

		$u = $this->plugin->applier->apply(
			$this->request(
				array(
					'type'    => 'product.updated',
					'gpid'    => self::GPID,
					'version' => 2,
					'fields'  => array( 'regular_price' => '49.00', 'status' => 'publish' ),
				),
				array( 'target_local_id' => $r['local_id'] )
			)
		);
		$p = wc_get_product( $r['local_id'] );
		$this->assertSame( array( 'regular_price', 'status' ), $u['fields_written'] );
		$this->assertSame( '49.00', $p->get_regular_price() );
		$this->assertSame( 'Local text', $p->get_short_description(), 'Absent never means empty.' );
		$this->assertSame( 'publish', $p->get_status(), 'Status follows the source after create when it is sent.' );
	}

	public function test_replay_stale_and_no_op(): void {
		$request = $this->request( array( 'type' => 'product.created', 'gpid' => self::GPID, 'version' => 1, 'fields' => self::fields() ) );
		$first   = $this->plugin->applier->apply( $request );
		$again   = $this->plugin->applier->apply( $request );
		$this->assertTrue( $again['replayed'] );
		$this->assertSame( $first['local_id'], $again['local_id'] );

		$stale = $this->plugin->applier->apply( $this->request( array( 'type' => 'product.updated', 'gpid' => self::GPID, 'version' => 1, 'fields' => array( 'name' => 'Old' ) ) ) );
		$this->assertSame( 'skipped_stale', $stale['status'] );

		$same = $this->plugin->applier->apply( $this->request( array( 'type' => 'product.updated', 'gpid' => self::GPID, 'version' => 2, 'fields' => array( 'name' => 'Linen shirt' ) ) ) );
		$this->assertSame( array(), $same['fields_written'] );
		$this->assertSame( array( 'name' ), $same['fields_skipped_unchanged'] );
		$this->assertSame( '2', get_post_meta( $first['local_id'], DurableCapture::META_VERSION, true ) );
	}

	public function test_conflicts_and_missing_classes_are_rejected(): void {
		$local = new \WC_Product_Simple();
		$local->set_props( array( 'name' => 'Local', 'sku' => 'LS-01' ) );
		$local->save();
		try {
			$this->create();
			$this->fail( 'Expected E3001.' );
		} catch ( SyncException $e ) {
			$this->assertSame( 'SVMP-E3001', $e->error->value );
		}

		$fields              = self::fields();
		$fields['sku']       = 'OTHER';
		$fields['tax_class'] = 'does-not-exist';
		try {
			$this->plugin->applier->apply( $this->request( array( 'type' => 'product.created', 'gpid' => self::GPID, 'version' => 1, 'fields' => $fields ) ) );
			$this->fail( 'Expected E3104.' );
		} catch ( SyncException $e ) {
			$this->assertSame( 'SVMP-E3104', $e->error->value );
		}
	}

	public function test_variable_product_and_variation(): void {
		$parent = $this->plugin->applier->apply(
			$this->request(
				array(
					'type'    => 'product.created',
					'gpid'    => self::GPID,
					'version' => 1,
					'fields'  => array(
						'type'       => 'variable',
						'name'       => 'Tee',
						'attributes' => array( array( 'is_taxonomy' => true, 'taxonomy' => 'pa_size', 'label' => 'Size', 'options' => array( array( 'gtid' => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8BA', 'slug' => 'm', 'name' => 'M' ) ), 'position' => 0, 'visible' => true, 'variation' => true ) ),
					),
				)
			)
		);
		$variation = $this->plugin->applier->apply(
			$this->request(
				array(
					'type'    => 'variation.created',
					'gpid'    => self::GPID,
					'gvid'    => 'gv_01JAB3J9X1Y2Z3A4B5C6D7E8BB',
					'version' => 1,
					'fields'  => array( 'attributes' => array( 'pa_size' => 'm' ), 'regular_price' => '15.00', 'status' => 'publish' ),
				),
				array( 'refs' => array( 'parent_local_id' => $parent['local_id'] ) )
			)
		);
		$v = wc_get_product( $variation['local_id'] );
		$this->assertSame( $parent['local_id'], $v->get_parent_id() );
		$this->assertSame( array( 'pa_size' => 'm' ), $v->get_attributes() );
		$this->assertEquals( 15, (float) wc_get_product( $parent['local_id'] )->get_variation_price(), 'Parent price synced from the variation.' );
		$this->assertSame( 0, $this->outboxRows() );
	}

	public function test_variation_without_its_parent_waits(): void {
		$this->expectExceptionObject( new SyncException( \Svmpforge\ProductSync\Errors\ErrorCode::ParentMissing ) );
		try {
			$this->plugin->applier->apply( $this->request( array( 'type' => 'variation.created', 'gpid' => self::GPID, 'gvid' => 'gv_01JAB3J9X1Y2Z3A4B5C6D7E8BB', 'version' => 1, 'fields' => array( 'regular_price' => '1' ) ) ) );
		} catch ( SyncException $e ) {
			$this->assertSame( 'SVMP-E3301', $e->error->value );
			throw new SyncException( $e->error );
		}
	}

	public function test_stock_deltas_sets_and_order(): void {
		$r      = $this->create();
		$stock  = fn ( string $type, array $s ) => $this->plugin->applier->apply(
			$this->request(
				array( 'type' => $type, 'gpid' => self::GPID, 'stock' => $s + array( 'target' => self::GPID ) ),
				array( 'target_local_id' => $r['local_id'] )
			)
		);
		$minus2 = $stock( 'stock.adjusted', array( 'delta' => -2, 'stock_seq' => 6 ) );
		$this->assertSame( 8, $minus2['stock'] );
		$this->assertSame( 'skipped_stale', $stock( 'stock.adjusted', array( 'delta' => -1, 'stock_seq' => 4 ) )['status'], 'Covered by the create baseline (seq 5).' );
		$stock( 'stock.adjusted', array( 'delta' => 1, 'stock_seq' => 7 ) );
		$set = $stock( 'stock.set', array( 'set' => 20, 'base_stock_seq' => 6, 'stock_seq' => 8 ) );
		$this->assertSame( 21, $set['stock'], 'set 20 + the +1 delta applied after its base.' );
		$this->assertSame( 0, $this->outboxRows(), 'Applied stock changes are not re-emitted.' );
		$this->assertSame( '21', get_post_meta( $r['local_id'], DurableCapture::META_BASELINE, true ) );
	}

	public function test_media_phase_downloads_once_and_reuses(): void {
		$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );
		$hash = hash( 'sha256', $png );
		$hits = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $png, &$hits ) {
				if ( ! str_starts_with( $url, 'https://source.example/' ) ) {
					return $pre;
				}
				++$hits;
				file_put_contents( $args['filename'], $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
			},
			10,
			3
		);
		$r     = $this->create();
		$media = array( array( 'gmid' => 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8AE', 'src' => 'https://source.example/a.png', 'sha256' => $hash, 'filename' => 'a.png', 'alt' => 'Front', 'role' => 'main', 'position' => 0 ) );
		$req   = array( 'delivery_id' => 'dlv_x', 'phase' => 'media', 'event_id' => $this->eventId(), 'gpid' => self::GPID, 'target_local_id' => $r['local_id'], 'media' => $media, 'source_media_hosts' => array( 'source.example' ) );

		$result = $this->plugin->applier->apply( $req );
		$this->assertSame( 'applied', $result['status'] );
		$image = wc_get_product( $r['local_id'] )->get_image_id();
		$this->assertGreaterThan( 0, $image );
		$this->assertSame( 'Front', get_post_meta( $image, '_wp_attachment_image_alt', true ) );

		// Same file for another delivery: reused, not downloaded again.
		$req['event_id'] = $this->eventId();
		$this->assertSame( 'reused', $this->plugin->applier->apply( $req )['media'][0]['status'] );
		$this->assertSame( 1, $hits );

		// A host that is not approved is refused.
		$req['event_id']             = $this->eventId();
		$req['media'][0]['gmid']     = 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8AF';
		$req['media'][0]['sha256']   = 'other';
		$req['media'][0]['src']      = 'https://evil.example/a.png';
		$this->assertSame( 'SVMP-E4105', $this->plugin->applier->apply( $req )['media'][0]['svmp_code'] );
	}

	public function test_media_served_with_other_bytes_is_kept_when_it_is_an_image(): void {
		$png    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );
		$served = array(
			// A CDN in front of the source re-compressed the picture: other bytes, still an image.
			'a.png' => array( base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAD0lEQVQImWNgYGBgYGAAAAAHAAHV3tbYAAAAAElFTkSuQmCC' ), array() ),
			// Bot protection answered with a page instead.
			'b.png' => array( '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body>Checking your browser</body></html>', array() ),
			// The connection dropped after part of the file.
			'c.png' => array( substr( $png, 0, 20 ), array( 'content-length' => (string) strlen( $png ) ) ),
		);
		$accept = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $served, &$accept ) {
				$file = wp_basename( (string) $url );
				if ( ! str_starts_with( $url, 'https://source.example/' ) || ! isset( $served[ $file ] ) ) {
					return $pre;
				}
				$accept[ $file ] = (string) ( $args['headers']['Accept'] ?? '' );
				file_put_contents( $args['filename'], $served[ $file ][0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return array( 'headers' => $served[ $file ][1], 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
			},
			10,
			3
		);
		$r    = $this->create();
		$item = static fn ( string $file, string $gmid ): array => array( 'gmid' => $gmid, 'src' => 'https://source.example/' . $file, 'sha256' => hash( 'sha256', $png . $file ), 'filename' => $file, 'mime' => 'image/png', 'role' => 'gallery', 'position' => 0 );
		$req  = array( 'delivery_id' => 'dlv_y', 'phase' => 'media', 'event_id' => $this->eventId(), 'gpid' => self::GPID, 'target_local_id' => $r['local_id'], 'source_media_hosts' => array( 'source.example' ) );

		$req['media'] = array( $item( 'a.png', 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8B1' ) );
		$result       = $this->plugin->applier->apply( $req );
		$this->assertSame( array( 'applied', 'served_differently' ), array( $result['media'][0]['status'], $result['media'][0]['note'] ?? '' ) );
		$this->assertStringStartsWith( 'image/png,', $accept['a.png'], 'The original format is asked for first.' );
		$this->assertContains( $result['media'][0]['local_id'], wc_get_product( $r['local_id'] )->get_gallery_image_ids() );

		foreach ( array(
			'b.png' => 'sent a web page instead of the image',
			'c.png' => 'stopped before the whole image arrived',
		) as $file => $why ) {
			$req['event_id'] = $this->eventId();
			$req['media']    = array( $item( $file, 'gm_01JAB3J9X1Y2Z3A4B5C6D7E8B' . ( 'b.png' === $file ? '2' : '3' ) ) );
			$failed          = $this->plugin->applier->apply( $req )['media'][0];
			$this->assertSame( array( 'failed', 'SVMP-E4101' ), array( $failed['status'], $failed['svmp_code'] ), $file );
			$this->assertStringContainsString( $why, $failed['message'], $file );
		}
	}

	private function lifecycle( string $type, int $local_id, int $version, array $directives = array() ): array {
		return $this->plugin->applier->apply( $this->request( array( 'type' => $type, 'gpid' => self::GPID, 'version' => $version ), array( 'target_local_id' => $local_id, 'directives' => $directives ) ) );
	}

	public function test_mirror_trash_is_the_default_deletion_policy(): void {
		// D-23: trashed and restored with the source; a permanent delete is reversible for 30 days.
		$r = $this->create();
		wp_update_post( array( 'ID' => $r['local_id'], 'post_status' => 'publish' ) );
		$this->lifecycle( 'product.trashed', $r['local_id'], 2 );
		$this->assertSame( 'trash', get_post_status( $r['local_id'] ) );
		$this->lifecycle( 'product.restored', $r['local_id'], 3, array( 'restore_status' => 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $r['local_id'] ), 'Back to the source status, not WordPress\'s draft.' );

		$out = $this->lifecycle( 'product.deleted', $r['local_id'], 4 );
		$this->assertSame( 'trash', get_post_status( $r['local_id'] ) );
		$this->assertArrayHasKey( 'delete_after', $out );
		$removal = new \Svmpforge\ProductSync\Apply\CopyRemoval();
		$removal->purge( $r['local_id'] );
		$this->assertSame( 'trash', get_post_status( $r['local_id'] ), 'Not due yet.' );
		update_post_meta( $r['local_id'], \Svmpforge\ProductSync\Apply\CopyRemoval::META_DELETE_AFTER, time() - 1 );
		$removal->purge( $r['local_id'] );
		$this->assertFalse( get_post_status( $r['local_id'] ), 'Deleted 30 days after the source.' );
	}

	public function test_draft_keep_and_delete_policies(): void {
		$r = $this->create();
		wp_update_post( array( 'ID' => $r['local_id'], 'post_status' => 'private' ) );
		$this->lifecycle( 'product.trashed', $r['local_id'], 2, array( 'deletion_policy' => 'draft' ) );
		$this->assertSame( 'draft', get_post_status( $r['local_id'] ) );
		$this->lifecycle( 'product.restored', $r['local_id'], 3, array( 'deletion_policy' => 'draft' ) );
		$this->assertSame( 'private', get_post_status( $r['local_id'] ), 'The status before the policy draft.' );

		$out = $this->lifecycle( 'product.deleted', $r['local_id'], 4, array( 'deletion_policy' => 'keep' ) );
		$this->assertSame( array( 'kept', 'private' ), array( $out['action'], get_post_status( $r['local_id'] ) ) );

		$out = $this->lifecycle( 'product.deleted', $r['local_id'], 5, array( 'deletion_policy' => 'delete' ) );
		$this->assertTrue( $out['deleted'] );
		$this->assertFalse( get_post_status( $r['local_id'] ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_local_map WHERE local_id = %d", $r['local_id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_own_changes_are_never_applied_back(): void {
		$this->expectException( SyncException::class );
		$this->plugin->applier->apply( $this->request( array( 'type' => 'product.updated', 'gpid' => self::GPID, 'version' => 2, 'emitting_site' => $this->plugin->roles->siteId(), 'fields' => array() ) ) );
	}

	public function test_apply_batch_stops_at_the_time_budget(): void {
		// A slowed adapter: every save takes 30 ms.
		add_action( 'woocommerce_before_product_object_save', static fn () => usleep( 30000 ) );
		add_filter( 'svmp_apply_batch_budget', static fn ( $b ) => array( 'time_ms' => 100 ) + $b );

		$items = array();
		for ( $i = 1; $i <= 10; $i++ ) {
			$fields        = self::fields();
			$fields['sku'] = 'BATCH-' . $i;
			unset( $fields['attributes'], $fields['image'] );
			$items[] = array(
				'delivery_id' => 'dlv_' . $i,
				'mode'        => 'initial_sync',
				'event'       => array(
					'event_id'      => $this->eventId(),
					'type'          => 'product.created',
					'schema'        => 1,
					'emitting_site' => 'site_sourceaa',
					'source_site'   => 'site_sourceaa',
					'source_id'     => 600 + $i,
					'gpid'          => 'gp_01JAB3J9X1Y2Z3A4B5C6D7E9' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ),
					'version'       => 1,
					'full'          => true,
					'fields'        => $fields,
				),
			);
		}
		$started = microtime( true );
		$result  = $this->plugin->applier->applyBatch( array( 'batch_id' => 'bat_x', 'phase' => 'fields', 'items' => $items ) );

		$this->assertTrue( $result['incomplete'] );
		$this->assertGreaterThan( 0, $result['processed'] );
		$this->assertLessThan( 10, $result['processed'] );
		$this->assertLessThan( 1.0, microtime( true ) - $started, 'Stopped early instead of running to a timeout.' );
		$rest = array_slice( $result['results'], $result['processed'] );
		$this->assertSame( array( 'SVMP-E1008' ), array_values( array_unique( array_column( $rest, 'svmp_code' ) ) ) );
		$this->assertSame( 'applied', $result['results'][0]['status'] );

		// The Hub resends the rest; already applied items answer from the inbox.
		$again = $this->plugin->applier->applyBatch( array( 'batch_id' => 'bat_y', 'phase' => 'fields', 'items' => array_slice( $items, 0, 2 ) ) );
		$this->assertTrue( $again['results'][0]['replayed'] );
	}

	public function test_batch_items_fail_independently(): void {
		$bad              = self::fields();
		$bad['tax_class'] = 'missing';
		$good             = self::fields();
		unset( $good['attributes'] );
		$result = $this->plugin->applier->applyBatch(
			array(
				'items' => array(
					array( 'delivery_id' => 'dlv_bad', 'event' => array( 'event_id' => $this->eventId(), 'type' => 'product.created', 'schema' => 1, 'emitting_site' => 'site_sourceaa', 'gpid' => 'gp_01JAB3J9X1Y2Z3A4B5C6D7EA01', 'version' => 1, 'fields' => $bad ) ),
					array( 'delivery_id' => 'dlv_good', 'event' => array( 'event_id' => $this->eventId(), 'type' => 'product.created', 'schema' => 1, 'emitting_site' => 'site_sourceaa', 'gpid' => 'gp_01JAB3J9X1Y2Z3A4B5C6D7EA02', 'version' => 1, 'fields' => $good ) ),
				),
			)
		);
		$this->assertSame( 'SVMP-E3104', $result['results'][0]['svmp_code'] );
		$this->assertSame( 'applied', $result['results'][1]['status'] );
		$this->assertFalse( $result['incomplete'] );
	}
}
