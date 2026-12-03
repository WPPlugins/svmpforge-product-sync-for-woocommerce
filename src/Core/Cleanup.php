<?php
/**
 * Retention cleanup (canonical spec §10, data-model §11).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Schema;
use Svmpforge\ProductSync\Roles\RoleManager;

/**
 * Daily `svmp_cleanup`: deletes by primary key in batches of 500 through each rule's index,
 * stops after a 20-second budget and queues itself again when work is left. Rules apply only to
 * the tables the site's role has.
 */
final class Cleanup {

	public const HOOK = 'svmp_cleanup';

	/** Continuation when a run hit its budget (a separate hook: the daily one stays scheduled). */
	public const CONTINUE_HOOK = 'svmp_cleanup_continue';

	public const BATCH = 500;

	public const BUDGET_SECONDS = 20;

	/** Inbox retention can never be lower than this (spec §10; it must exceed the retry horizon). */
	public const INBOX_MIN_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param RoleManager $roles Role.
	 * @param Clock       $clock Time.
	 */
	public function __construct( private readonly RoleManager $roles, private readonly Clock $clock ) {
	}

	/**
	 * Delete rules: table => list of [WHERE clause with one `%s` cutoff, age in days].
	 *
	 * @return array<string, list<array{0: string, 1: int}>>
	 */
	public static function rules(): array {
		$inbox = max( self::INBOX_MIN_DAYS, (int) get_option( 'svmp_inbox_retention_days', self::INBOX_MIN_DAYS ) );
		return array(
			// Hub.
			'svmp_events'         => array(
				array( "state = 'final' AND final_at < %s", 30 ),
				array( "state = 'rejected' AND received_at < %s", 30 ),
			),
			'svmp_deliveries'     => array( array( "status IN ('succeeded','partial','excluded','cancelled','skipped_stale') AND updated_at < %s", 30 ) ),
			'svmp_attempts'       => array( array( 'started_at < %s', 30 ) ),
			'svmp_conflicts'      => array( array( 'resolved_at IS NOT NULL AND resolved_at < %s', 180 ) ),
			'svmp_audit_log'      => array( array( 'occurred_at < %s', 365 ) ),
			'svmp_metrics_hourly' => array( array( 'bucket_start < %s', 400 ) ),
			'svmp_jobs'           => array( array( 'finished_at IS NOT NULL AND finished_at < %s', 90 ) ),
			// Node.
			'svmp_outbox'         => array(
				array( "status = 'sent' AND sent_at < %s", 7 ),
				array( "status = 'rejected' AND updated_at < %s", 30 ),
			),
			'svmp_inbox'          => array( array( "state = 'done' AND received_at < %s", $inbox ) ),
			// Every role.
			'svmp_node_log'       => array(
				array( "category <> 'audit' AND logged_at < %s", 14 ),
				array( "category = 'audit' AND logged_at < %s", 365 ),
			),
		);
	}

	/**
	 * One run.
	 *
	 * @return array<string, int> Rows deleted per table.
	 */
	public function run(): array {
		Runtime::forWork();
		try {
			return $this->runNow();
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Delete expired rows after the request's time limit is set.
	 *
	 * @return array<string, int> Rows deleted per table.
	 */
	private function runNow(): array {
		global $wpdb;
		$until  = microtime( true ) + self::BUDGET_SECONDS;
		$tables = Schema::tablesFor( $this->roles->role() );
		$done   = array();
		$left   = false;

		foreach ( self::rules() as $table => $rules ) {
			if ( ! in_array( $table, $tables, true ) ) {
				continue;
			}
			$name = $wpdb->prefix . $table;
			foreach ( $rules as $rule ) {
				$cutoff = $this->clock->now()->modify( '-' . $rule[1] . ' days' )->format( 'Y-m-d H:i:s' );
				do {
					$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE ' . $rule[0] . ' ORDER BY id LIMIT %d', $name, $cutoff, self::BATCH ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; $rule[0] is a constant clause from rules().
					$got = count( $ids );
					if ( $got > 0 ) {
						$in = implode( ',', array_fill( 0, $got, '%d' ) );
						$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN (" . $in . ")",array_merge( array( $name ), $ids )) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
						$done[ $table ] = ( $done[ $table ] ?? 0 ) + $got;
					}
					if ( microtime( true ) >= $until ) {
						$left = true;
						break 3;
					}
				} while ( self::BATCH === $got );
			}
		}

		// Event payloads are only needed while deliveries are open (data-model §11 additions).
		if ( in_array( 'svmp_events', $tables, true ) && ! $left ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET payload = NULL WHERE state = 'final' AND final_at < %s AND payload IS NOT NULL LIMIT %d",$wpdb->prefix . 'svmp_events', $this->clock->now()->modify( '-7 days' )->format( 'Y-m-d H:i:s' ), self::BATCH * 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		}

		if ( $left && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60, self::CONTINUE_HOOK, array(), Deactivator::GROUP, true );
		}
		return $done;
	}
}
