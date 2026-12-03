<?php
/**
 * Keeps background work moving while an admin has the console open (api-specification §7.10).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Jobs\JobRunner;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST admin/run`: a short, bounded slice of the background work this site would otherwise wait
 * for cron to run — jobs and deliveries on the Hub, the outbox push on a store. Requires the
 * operate capability (it starts work, it does not only read). Hosts that only run WP-Cron on
 * visits (most shared hosting) still see changes move within seconds while the console is open.
 * The existing leases keep it safe next to a real worker; a lock keeps two browser tabs from
 * running it at once.
 */
final class RunController {

	private const LOCK = 'svmp_console_run_lock';

	/** When an open console last moved work along (the Jobs page shows it as a runner). */
	public const SEEN = 'svmp_console_run_at';

	/** Seconds after which a lock left by a crashed request is taken over (a slice can wait 60 s for a store). */
	private const LOCK_TTL = 180;

	/**
	 * This request's lock value, so it never removes another request's lock.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Constructor.
	 *
	 * @param RoleManager $roles      Role.
	 * @param JobRunner   $jobs       Hub jobs.
	 * @param Dispatcher  $dispatcher Hub deliveries.
	 * @param LaneHealth  $health     Probes of stores that are paused or quiet.
	 * @param Logger      $logger     Log.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly JobRunner $jobs,
		private readonly Dispatcher $dispatcher,
		private readonly ?LaneHealth $health = null,
		private readonly ?Logger $logger = null
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		register_rest_route(
			'svmp/v1',
			'/admin/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::OPERATE ),
			)
		);
	}

	/**
	 * Run one slice.
	 */
	public function run(): WP_REST_Response {
		if ( ! $this->lock() ) {
			return new WP_REST_Response( array( 'ran' => false ), 200 );
		}
		$out = array(
			'ran'   => true,
			'steps' => 0,
			'sent'  => 0,
		);
		update_option( self::SEEN, time(), false );
		try {
			$role = $this->roles->role();
			if ( $role->isNode() ) {
				$this->step(
					$out,
					'push',
					static function (): void {
						do_action( DurableCapture::PUSH_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own svmp_push_outbox action.
					}
				);
			}
			if ( $role->isHub() ) {
				// Without WP-Cron a paused store would only be checked again on a visit.
				$this->step(
					$out,
					'probe',
					function (): void {
						$this->health?->probeDue();
					}
				);
				$this->step(
					$out,
					'jobs',
					function () use ( &$out ): void {
						$out['steps'] = $this->jobs->run( 3 );
					}
				);
				$this->step(
					$out,
					'deliveries',
					function () use ( &$out ): void {
						$out['sent'] = $this->dispatcher->run( 200, 3 );
						if ( $out['steps'] > 0 ) {
							// A step may have queued deliveries; send the first ones in this same slice.
							$out['sent'] += $this->dispatcher->run( 200, 2 );
						}
					}
				);
				if ( $out['sent'] > 0 ) {
					// Job pages show what was just sent, not what the next slice will count.
					$this->jobs->refresh();
				} elseif ( 0 === $out['steps'] ) {
					$out['next_in'] = self::nextIn();
				}
			}
		} finally {
			$this->unlock();
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * One part of a slice. An error in one part (a damaged row, a plugin's fatal error while a
	 * product is read) is reported in the answer and logged; the other parts still run, and the
	 * page keeps working instead of showing a server error.
	 *
	 * @param array<string, mixed> $out  Answer (updated: `problems`).
	 * @param string               $what Part name.
	 * @param callable             $work The part.
	 */
	private function step( array &$out, string $what, callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			$out['problems'][] = array(
				'step'    => $what,
				'message' => $e->getMessage(),
			);
			$this->logger?->error(
				'Background work could not run.',
				array(
					'step'  => $what,
					'error' => get_class( $e ) . ': ' . $e->getMessage(),
				),
				'sync',
				'SVMP-E5999'
			);
		}
	}

	/**
	 * Seconds until something is due again when a slice found nothing to do (the open page then
	 * waits instead of asking every second): 0 while changes wait to be sent, else the next
	 * retry, at most 15.
	 */
	private static function nextIn(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_deliveries';
		if ( null !== $wpdb->get_var($wpdb->prepare( "SELECT 1 FROM %i WHERE status = 'pending' LIMIT 1" ,$table)) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, status index.
			return 0;
		}
		$next = (string) $wpdb->get_var($wpdb->prepare( "SELECT MIN(next_attempt_at) FROM %i WHERE status = 'retry_scheduled'" ,$table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, status index.
		return '' === $next ? 15 : max( 0, min( 15, (int) strtotime( $next . ' UTC' ) - time() ) );
	}

	/**
	 * Atomic lock in the options table (add_option fails when the row exists): `time:token`.
	 */
	private function lock(): bool {
		$now         = time();
		$this->token = $now . ':' . bin2hex( random_bytes( 6 ) );
		if ( add_option( self::LOCK, $this->token, '', false ) ) {
			return true;
		}
		$held = (int) strtok( (string) get_option( self::LOCK, '0' ), ':' );
		if ( $held > 0 && $now - $held > self::LOCK_TTL ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, $this->token, '', false );
		}
		return false;
	}

	/**
	 * Release the lock if it is still this request's.
	 */
	private function unlock(): void {
		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare-and-delete of the lock row.
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => $this->token,
			)
		);
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
