<?php
/**
 * What the Hub knows about this store's products, for the store's own Products list and product
 * edit screen, and the requests the store sends about them.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Node;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Signed calls to the Hub with a short timeout. Answers are cached for a minute, so a busy
 * Products list asks the Hub at most once per page and minute; a Hub that does not answer only
 * leaves the extra details out.
 */
final class NetworkStatus {

	/** Seconds an answer is reused. */
	private const CACHE = 60;

	/** Seconds to wait for the Hub. */
	private const TIMEOUT = 8;

	/** Option: store names and the stores this store sends to, as the Hub last told them. */
	public const DIRECTORY = 'svmp_net_directory';

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       This site's ID.
	 * @param NodeCredentials $credentials Key and Hub address.
	 * @param SignedClient    $client      Transport.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly NodeCredentials $credentials,
		private readonly SignedClient $client
	) {
	}

	/**
	 * Whether this store is connected to a Hub.
	 */
	public function connected(): bool {
		return $this->credentials->isPaired();
	}

	/**
	 * Status of products by GPID, and the stores this store sends products to.
	 *
	 * @param string[] $gpids  Products (at most 100).
	 * @param bool     $detail Each store's status too (one product's edit screen).
	 * @param bool     $fresh  Ask the Hub even when a recent answer is cached.
	 * @return array{products: array<string, array<string, mixed>>, stores: list<array<string, string>>, error: string|null}
	 */
	public function products( array $gpids, bool $detail = false, bool $fresh = false ): array {
		$gpids = array_slice( array_values( array_unique( array_filter( array_map( 'strval', $gpids ), static fn ( string $g ): bool => 1 === preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $g ) ) ) ), 0, 100 );
		if ( ! $this->connected() ) {
			return array(
				'products' => array(),
				'stores'   => array(),
				'error'    => 'not_connected',
			);
		}
		$key = 'svmp_net_' . md5( (string) wp_json_encode( array( $gpids, $detail, self::generation() ) ) );
		$hit = $fresh ? false : get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$json = $this->call(
			'GET',
			'/svmp/v1/hub/products/status',
			array(
				'gpids'  => implode( ',', $gpids ),
				'detail' => $detail ? '1' : '0',
			),
			null
		);
		if ( null === $json ) {
			return array(
				'products' => array(),
				'stores'   => array(),
				'error'    => 'unreachable',
			);
		}
		$out = array(
			'products' => (array) ( $json['products'] ?? array() ),
			'stores'   => array_values( (array) ( $json['stores'] ?? array() ) ),
			'error'    => null,
		);
		set_transient( $key, $out, self::CACHE );
		$this->remember( $out );
		return $out;
	}

	/**
	 * Store names and the stores this store sends to, as the Hub last told them: what the edit
	 * screen shows before the Hub answers.
	 *
	 * @return array{names: array<string, string>, stores: list<array{site_id: string, name: string}>}
	 */
	public static function directory(): array {
		$dir = get_option( self::DIRECTORY, array() );
		return array(
			'names'  => is_array( $dir['names'] ?? null ) ? array_map( 'strval', $dir['names'] ) : array(),
			'stores' => is_array( $dir['stores'] ?? null ) ? array_values( $dir['stores'] ) : array(),
		);
	}

	/**
	 * Keep the names and stores of an answer for the next page load.
	 *
	 * @param array{products: array<string, array<string, mixed>>, stores: list<array<string, string>>, error: string|null} $answer Answer.
	 */
	private function remember( array $answer ): void {
		$dir   = self::directory();
		$names = $dir['names'];
		$store = array();
		foreach ( $answer['stores'] as $s ) {
			$site           = (string) ( $s['site_id'] ?? '' );
			$names[ $site ] = (string) ( $s['name'] ?? '' );
			$store[]        = array(
				'site_id' => $site,
				'name'    => $names[ $site ],
			);
		}
		foreach ( $answer['products'] as $p ) {
			if ( isset( $p['source']['site_id'], $p['source']['name'] ) ) {
				$names[ (string) $p['source']['site_id'] ] = (string) $p['source']['name'];
			}
		}
		$next = array(
			'names'  => array_slice( $names, -50, null, true ),
			'stores' => $store,
		);
		if ( $next !== $dir ) {
			update_option( self::DIRECTORY, $next, false );
		}
	}

	/**
	 * Products of this store that need attention on the network (by GPID), or null when the Hub
	 * does not answer.
	 *
	 * @return array{gpids: list<string>, hub_url: string}|null
	 */
	public function attention(): ?array {
		if ( ! $this->connected() ) {
			return null;
		}
		$key = 'svmp_net_attention_' . self::generation();
		$hit = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$json = $this->call( 'GET', '/svmp/v1/hub/products/attention', array(), null );
		if ( null === $json ) {
			return null;
		}
		$out = array(
			'gpids'   => array_values( array_map( 'strval', (array) ( $json['gpids'] ?? array() ) ) ),
			'hub_url' => (string) ( $json['hub_url'] ?? '' ),
		);
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	/**
	 * Ask the Hub to send these products again: a source product to every store, a copy to this
	 * store.
	 *
	 * @param string[] $gpids Products.
	 * @return int|null Deliveries queued, or null when the Hub does not answer.
	 */
	public function resync( array $gpids ): ?int {
		$json = $this->connected() ? $this->call( 'POST', '/svmp/v1/hub/products/resync', array(), array( 'gpids' => array_values( $gpids ) ) ) : null;
		$this->forget();
		return null === $json ? null : (int) ( $json['queued'] ?? 0 );
	}

	/**
	 * Tell the Hub to stop sending updates to this store's copy of a product.
	 *
	 * @param string $gpid Product.
	 */
	public function unlink( string $gpid ): bool {
		$json = $this->connected() ? $this->call( 'POST', '/svmp/v1/hub/products/unlink', array(), array( 'gpid' => $gpid ) ) : null;
		$this->forget();
		return ! empty( $json['unlinked'] );
	}

	/**
	 * The Hub's page of a product ('' when not connected).
	 *
	 * @param string $gpid Product.
	 */
	public function hubUrl( string $gpid ): string {
		$hub = $this->credentials->hub();
		return '' === $hub['hub_url'] || '' === $gpid ? '' : rtrim( $hub['hub_url'], '/' ) . '/wp-admin/admin.php?page=svmp-product-sync#/products/' . $gpid;
	}

	/**
	 * Drop cached answers after this store changed something (they expire on their own).
	 */
	public function forget(): void {
		update_option( 'svmp_net_generation', self::generation() + 1, false );
	}

	/**
	 * Generation of cached answers.
	 */
	private static function generation(): int {
		return (int) get_option( 'svmp_net_generation', 0 );
	}

	/**
	 * One signed call; the decoded answer, or null.
	 *
	 * @param string                    $method Method.
	 * @param string                    $route  Route.
	 * @param array<string, mixed>      $query  Query.
	 * @param array<string, mixed>|null $body   Body.
	 * @return array<string, mixed>|null
	 */
	private function call( string $method, string $route, array $query, ?array $body ): ?array {
		try {
			$response = $this->client->send( $this->credentials->currentKey(), $this->roles->siteId(), $method, $this->credentials->hubRestBase(), $route, $query, $body, self::TIMEOUT );
		} catch ( SyncException $e ) {
			return null;
		}
		return $response->ok() ? $response->json() : null;
	}
}
