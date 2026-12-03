<?php
/**
 * Self-healing: fetch a full snapshot when canonical state disagrees with the source (sync-engine §8.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\ProductState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Action Scheduler handler for `svmp_heal_snapshot` (one GPID or GVID).
 */
final class SnapshotRequester {

	/**
	 * Constructor.
	 *
	 * @param ProductStateRepository $states State.
	 * @param IdentityMap            $map    Identity.
	 * @param SiteRegistry           $sites  Keys.
	 * @param SignedClient           $client Transport.
	 * @param Logger                 $logger Log.
	 */
	public function __construct(
		private readonly ProductStateRepository $states,
		private readonly IdentityMap $map,
		private readonly SiteRegistry $sites,
		private readonly SignedClient $client,
		private readonly Logger $logger
	) {
	}

	/**
	 * Replace the state of one object with the source's full snapshot.
	 *
	 * @param string $gid `gp_` or `gv_`.
	 * @return bool Whether the state was healed.
	 */
	public function heal( string $gid ): bool {
		$state = $this->states->get( $gid );
		if ( null === $state || ! $state['needs_snapshot'] ) {
			return false;
		}
		$snap = $this->fetch( $gid );
		if ( null === $snap ) {
			return false;
		}
		$new = StateMerger::replace( $state['fields'], $state['field_versions'], $state['field_changed'], $state['version'], (array) $snap['fields'], (int) ( $snap['version'] ?? 0 ), gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$this->states->save( $gid, $state['parent_gpid'], $state['source_site'], (string) ( $snap['type'] ?? $state['product_type'] ), $new['version'], $new['fields'], $new['field_versions'], $new['field_changed'], $new['field_hashes'], false );
		$this->logger->info( 'Canonical state healed from a full snapshot.', array( 'gpid' => $gid ), 'sync' );
		return true;
	}

	/**
	 * The source's current snapshot of a product or variation (fields, hashes, version, stock), or null.
	 *
	 * @param string $gid `gp_` or `gv_`.
	 * @return array<string, mixed>|null
	 */
	public function fetch( string $gid ): ?array {
		$source = $this->map->source( $gid );
		if ( null === $source ) {
			return null;
		}
		// Variations are fetched through their parent product (api-specification §5.5).
		$parent  = (string) $source['parent_gpid'];
		$product = '' !== $parent ? $this->map->source( $parent ) : $source;
		if ( null === $product ) {
			return null;
		}

		try {
			$site     = (string) $source['site_id'];
			$key      = $this->sites->currentKey( $site );
			$base     = $this->sites->restBase( $site );
			$response = $this->client->send( $key, $site, 'GET', $base, '/svmp/v1/node/product/' . (int) $product['local_id'] . '/snapshot', array( 'gpid' => (string) $product['gpid'] ), null, 20 );
		} catch ( SyncException $e ) {
			$this->logger->warning( 'Could not fetch a snapshot.', array( 'gpid' => $gid ), 'sync', $e->error->value );
			return null;
		}
		if ( ! $response->ok() ) {
			$this->logger->warning(
				'The store did not return a snapshot.',
				array(
					'gpid'        => $gid,
					'http_status' => $response->status,
				),
				'sync',
				(string) $response->svmpCode()
			);
			return null;
		}

		$snap = $response->json();
		if ( '' !== $parent ) {
			$snap = $this->variation( (array) ( $snap['variations'] ?? array() ), $gid, (int) $source['local_id'] );
			if ( null === $snap ) {
				$this->logger->warning( 'The variation is missing from its parent snapshot.', array( 'gpid' => $gid ), 'sync' );
				return null;
			}
			$snap['type'] = 'variation';
		}

		$fields = is_array( $snap['fields'] ?? null ) ? $snap['fields'] : array();
		// The snapshot must agree with its own hashes, or it is not trusted.
		if ( FieldHasher::hashAll( $fields ) !== (array) ( $snap['field_hashes'] ?? array() ) ) {
			$this->logger->warning( 'A snapshot did not match its own hashes.', array( 'gpid' => $gid ), 'sync' );
			return null;
		}
		$snap['fields'] = $fields;
		return $snap;
	}

	/**
	 * One variation from a parent snapshot, by GVID or local ID.
	 *
	 * @param list<array<string, mixed>> $variations Variations.
	 * @param string                     $gvid       GVID.
	 * @param int                        $local_id   Local ID on the source.
	 * @return array<string, mixed>|null
	 */
	private function variation( array $variations, string $gvid, int $local_id ): ?array {
		foreach ( $variations as $variation ) {
			if ( ( $variation['gvid'] ?? '' ) === $gvid || (int) ( $variation['local_id'] ?? 0 ) === $local_id ) {
				return (array) $variation;
			}
		}
		return null;
	}
}
