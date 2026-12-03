<?php
/**
 * Routes outbound HTTP calls back into this install's REST server.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

/**
 * One WordPress install plays both sides of a Hub ↔ Node exchange. Requests go through the full
 * `serve_request()` path, so permission callbacks and response signing run exactly as in production.
 */
final class Loopback {

	/**
	 * Requests seen, newest last.
	 *
	 * @var list<array{method: string, route: string, status: int}>
	 */
	public array $log = array();

	/**
	 * Hub site ID while acting as the Hub; null until two identities exist.
	 *
	 * @var string|null
	 */
	public ?string $hub_site = null;

	/**
	 * Store site ID while acting as the store.
	 *
	 * @var string|null
	 */
	public ?string $node_site = null;

	/**
	 * Which side is executing: `hub`, `node` or null (no override).
	 *
	 * @var list<string|null>
	 */
	private array $sides = array( null );

	/**
	 * Run the following code as one side. One install shares the `svmp_site_id` option, so the
	 * loopback answers it per side, as two separate sites would.
	 *
	 * @param string|null $side `hub`, `node` or null.
	 */
	public function actAs( ?string $side ): void {
		$this->sides[0] = $side;
	}

	/**
	 * `pre_option_svmp_site_id` handler.
	 *
	 * @param mixed $pre Default.
	 * @return mixed
	 */
	public function siteId( $pre ) {
		$side = end( $this->sides );
		if ( 'hub' === $side && null !== $this->hub_site ) {
			return $this->hub_site;
		}
		if ( 'node' === $side && null !== $this->node_site ) {
			return $this->node_site;
		}
		return $pre;
	}

	/**
	 * Start intercepting.
	 */
	public function start(): void {
		add_filter( 'pre_http_request', array( $this, 'handle' ), 10, 3 );
		add_filter( 'pre_option_svmp_site_id', array( $this, 'siteId' ) );
	}

	/**
	 * Stop intercepting.
	 */
	public function stop(): void {
		remove_filter( 'pre_http_request', array( $this, 'handle' ), 10 );
		remove_filter( 'pre_option_svmp_site_id', array( $this, 'siteId' ) );
	}

	/**
	 * `pre_http_request` handler.
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request arguments.
	 * @param string      $url  URL.
	 * @return array|\WP_Error HTTP API response array.
	 */
	public function handle( $pre, array $args, string $url ) {
		if ( false !== $pre ) {
			return $pre; // Another filter (a test simulating an outage) already answered.
		}
		global $HTTP_RAW_POST_DATA; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- WP core global.

		$parts = wp_parse_url( $url );

		// Not a REST URL: answer like a WordPress front page, which advertises the REST root.
		if ( ! str_contains( $url, 'rest_route=' ) && ! str_contains( (string) ( $parts['path'] ?? '' ), '/wp-json' ) ) {
			return array(
				'headers'  => array( 'link' => '<' . rest_url() . '>; rel="https://api.w.org/"' ),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		$query = array();
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$route = isset( $query['rest_route'] ) ? (string) $query['rest_route'] : preg_replace( '#^.*?/wp-json#', '', (string) $parts['path'] );
		unset( $query['rest_route'] );

		$saved = array( $_SERVER, $_GET, $HTTP_RAW_POST_DATA ); // phpcs:ignore WordPress.Security.NonceVerification
		$_SERVER['REQUEST_METHOD'] = $args['method'];
		foreach ( (array) $args['headers'] as $name => $value ) {
			$key             = strtoupper( str_replace( '-', '_', $name ) );
			$key             = in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ? $key : 'HTTP_' . $key;
			$_SERVER[ $key ] = $value;
		}
		$_GET               = $query; // phpcs:ignore WordPress.Security.NonceVerification
		$HTTP_RAW_POST_DATA = (string) ( $args['body'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName

		$this->sides[] = str_starts_with( $route, '/svmp/v1/hub/' ) ? 'hub' : 'node';
		$server        = new \Spy_REST_Server();
		$saved_server            = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server'] = $server;
		do_action( 'rest_api_init', $server );
		$server->serve_request( $route );
		$GLOBALS['wp_rest_server'] = $saved_server;

		array_pop( $this->sides );
		list( $_SERVER, $_GET, $HTTP_RAW_POST_DATA ) = $saved;

		$status      = (int) ( $server->status ?? 200 );
		$this->log[] = array(
			'method' => $args['method'],
			'route'  => $route,
			'status' => $status,
		);

		return array(
			'headers'  => array_change_key_case( $server->sent_headers, CASE_LOWER ),
			'body'     => $server->sent_body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
