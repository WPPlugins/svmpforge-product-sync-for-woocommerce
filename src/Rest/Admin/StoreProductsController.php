<?php
/**
 * Store admin routes behind the Product Sync parts of WooCommerce's Products list and product
 * edit screen. They answer from this store's data and ask the Hub for the rest.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Admin\ProductListScreen;
use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Node\NetworkStatus;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/store/products…` and `admin/store/attention…`.
 */
final class StoreProductsController {

	/** User meta: when the attention notice was dismissed. */
	public const DISMISSED = 'svmp_attention_dismissed';

	/**
	 * Constructor.
	 *
	 * @param NetworkStatus $network The Hub's view of this store's products.
	 * @param Logger        $logger  Audit.
	 */
	public function __construct( private readonly NetworkStatus $network, private readonly Logger $logger ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW ) || current_user_can( 'edit_products' );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		foreach ( array(
			array( '/admin/store/products', WP_REST_Server::READABLE, 'products', $view ),
			array( '/admin/store/products/resync', WP_REST_Server::CREATABLE, 'resync', $operate ),
			array( '/admin/store/products/unlink', WP_REST_Server::CREATABLE, 'unlink', $operate ),
			array( '/admin/store/attention', WP_REST_Server::READABLE, 'attention', $view ),
			array( '/admin/store/attention/dismiss', WP_REST_Server::CREATABLE, 'dismiss', $operate ),
		) as $r ) {
			register_rest_route(
				'svmp/v1',
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( $this, $r[2] ),
					'permission_callback' => $r[3],
				)
			);
		}
	}

	/**
	 * `GET admin/store/products?ids=1,2&detail=0|1&fresh=0|1`: each product's state on this store
	 * and, when the Hub answers, on the network.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function products( WP_REST_Request $request ): WP_REST_Response {
		$ids   = array_slice( array_values( array_filter( array_map( 'absint', explode( ',', (string) $request->get_param( 'ids' ) ) ) ) ), 0, 100 );
		$all   = current_user_can( Capabilities::VIEW );
		$local = array();
		foreach ( $ids as $id ) {
			// Product Sync viewers see every product's status, as on the Hub; product editors without
			// Product Sync access see the products they may edit.
			if ( 'product' !== get_post_type( $id ) || ! ( $all || current_user_can( 'edit_post', $id ) ) ) {
				continue;
			}
			$modified     = array_keys( CopyEdits::modified( $id ) );
			$local[ $id ] = ProductListScreen::state( $id ) + array(
				'modified'      => $modified,
				'modified_text' => ProductListScreen::fieldList( $modified, false ),
				'version'       => (int) get_post_meta( $id, DurableCapture::META_VERSION, true ),
			);
		}
		$gpids   = array_values( array_filter( array_column( $local, 'gpid' ) ) );
		$network = array() === $gpids ? array(
			'products' => array(),
			'stores'   => array(),
			'error'    => null,
		) : $this->network->products( $gpids, '1' === (string) $request->get_param( 'detail' ), '1' === (string) $request->get_param( 'fresh' ) );
		$out     = array();
		foreach ( $local as $id => $state ) {
			$out[ $id ] = $state + array(
				'network' => '' === $state['gpid'] ? null : ( $network['products'][ $state['gpid'] ] ?? null ),
				'hub_url' => $this->network->hubUrl( $state['gpid'] ),
			);
		}
		return new WP_REST_Response(
			array(
				'products' => (object) $out,
				'stores'   => $network['stores'],
				'error'    => $network['error'],
			),
			200
		);
	}

	/**
	 * `POST admin/store/products/resync` with `{ids}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resync( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gpids = array();
		foreach ( array_slice( (array) ( ( (array) $request->get_json_params() )['ids'] ?? array() ), 0, 100 ) as $id ) {
			$gpid = (string) get_post_meta( absint( $id ), DurableCapture::META_GPID, true );
			if ( '' !== $gpid ) {
				$gpids[] = $gpid;
			}
		}
		if ( array() === $gpids ) {
			return new WP_Error( 'svmp_not_synced', __( 'These products are not synced yet, so there is nothing to resync.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 400 ) );
		}
		$queued = $this->network->resync( $gpids );
		if ( null === $queued ) {
			return new WP_Error( 'svmp_hub_unreachable', __( 'The Hub did not answer. Try again in a moment.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response(
			array(
				'products' => count( $gpids ),
				'queued'   => $queued,
			),
			202
		);
	}

	/**
	 * `POST admin/store/products/unlink` with `{id}`: keep a received copy as a normal product.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function unlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = absint( ( (array) $request->get_json_params() )['id'] ?? 0 );
		$gpid = (string) get_post_meta( $id, DurableCapture::META_GPID, true );
		if ( '' === $gpid || 'copy' !== (string) get_post_meta( $id, DurableCapture::META_ROLE, true ) ) {
			return new WP_Error( 'svmp_not_a_copy', __( 'Only a product received from another store can be unlinked.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( ! $this->network->unlink( $gpid ) ) {
			return new WP_Error( 'svmp_hub_unreachable', __( 'The Hub did not confirm. The product stays linked; try again in a moment.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 502 ) );
		}
		update_post_meta( $id, DurableCapture::META_ROLE, 'detached' );
		$this->logger->audit( 'copy.unlink', array( 'product_id' => $id ), 'product', $gpid );
		return new WP_REST_Response( array( 'unlinked' => true ), 200 );
	}

	/**
	 * `GET admin/store/attention`: products on this store that need attention on the network.
	 */
	public function attention(): WP_REST_Response {
		$dismissed = (int) get_user_meta( get_current_user_id(), self::DISMISSED, true );
		$found     = $this->network->attention();
		$ids       = null === $found ? array() : ProductListScreen::localIds( $found['gpids'] );
		return new WP_REST_Response(
			array(
				'count'     => count( $ids ),
				'ids'       => array_slice( $ids, 0, 100 ),
				'hub_url'   => null === $found ? '' : $found['hub_url'],
				'reachable' => null !== $found,
				'dismissed' => $dismissed > time() - DAY_IN_SECONDS,
			),
			200
		);
	}

	/**
	 * `POST admin/store/attention/dismiss`: hide the notice for a day.
	 */
	public function dismiss(): WP_REST_Response {
		update_user_meta( get_current_user_id(), self::DISMISSED, time() );
		return new WP_REST_Response( array( 'dismissed' => true ), 200 );
	}
}
