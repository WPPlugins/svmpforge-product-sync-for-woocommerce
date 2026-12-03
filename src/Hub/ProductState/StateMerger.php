<?php
/**
 * Pure merge of a delta into canonical state (canonical spec §5.3 rule 1, sync-engine §8.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\ProductState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\FieldHasher;

/**
 * No I/O: given the stored state and an event, returns the new state and whether it agrees with the
 * source's hashes. Disagreement (or a missing field) means the Hub must fetch a full snapshot.
 */
final class StateMerger {

	/**
	 * Merge changed values.
	 *
	 * @param array<string, mixed>       $fields         Current values.
	 * @param array<string, int>         $field_versions Version in which each field last changed.
	 * @param array<string, string>      $field_changed  When each field last changed (ISO-8601).
	 * @param int                        $state_version  Current state version.
	 * @param array<string, mixed>       $changed        Changed values from the event.
	 * @param array<string, string>|null $hashes         Source hashes of every eligible field (null: not provided).
	 * @param int                        $version        Event version.
	 * @param string                     $occurred_at    Event time.
	 * @return array{fields: array<string, mixed>, field_versions: array<string, int>, field_changed: array<string, string>, field_hashes: array<string, string>, version: int, consistent: bool, merged: bool}
	 */
	public static function merge( array $fields, array $field_versions, array $field_changed, int $state_version, array $changed, ?array $hashes, int $version, string $occurred_at ): array {
		// Older or equal versions never overwrite newer state (order tolerance, spec §5.3 rule 2).
		$merged = $version > $state_version;
		if ( $merged ) {
			foreach ( $changed as $field => $value ) {
				$fields[ $field ]         = $value;
				$field_versions[ $field ] = $version;
				$field_changed[ $field ]  = $occurred_at;
			}
			if ( null !== $hashes ) {
				// A field the source no longer has (e.g. after a type change) leaves the state.
				$fields         = array_intersect_key( $fields, $hashes );
				$field_versions = array_intersect_key( $field_versions, $hashes );
				$field_changed  = array_intersect_key( $field_changed, $hashes );
			}
			$state_version = $version;
		}

		ksort( $fields );
		ksort( $field_versions );
		ksort( $field_changed );
		$actual     = FieldHasher::hashAll( $fields );
		$consistent = null === $hashes || ( $merged ? self::same( $actual, $hashes ) : true );

		return array(
			'fields'         => $fields,
			'field_versions' => $field_versions,
			'field_changed'  => $field_changed,
			'field_hashes'   => $actual,
			'version'        => $state_version,
			'consistent'     => $consistent,
			'merged'         => $merged,
		);
	}

	/**
	 * Replace the whole state with a full snapshot (self-healing). Fields whose value changed get the
	 * snapshot version, so every destination behind it receives them.
	 *
	 * @param array<string, mixed>  $fields         Current values.
	 * @param array<string, int>    $field_versions Current field versions.
	 * @param array<string, string> $field_changed Current change times.
	 * @param int                   $state_version  Current version.
	 * @param array<string, mixed>  $snapshot       Full snapshot fields.
	 * @param int                   $version        Snapshot version.
	 * @param string                $now            Time.
	 * @return array{fields: array<string, mixed>, field_versions: array<string, int>, field_changed: array<string, string>, field_hashes: array<string, string>, version: int}
	 */
	public static function replace( array $fields, array $field_versions, array $field_changed, int $state_version, array $snapshot, int $version, string $now ): array {
		$new_version = max( $version, $state_version );
		$versions    = array();
		$changed_at  = array();
		foreach ( $snapshot as $field => $value ) {
			$same                 = array_key_exists( $field, $fields ) && FieldHasher::hash( $field, $fields[ $field ] ) === FieldHasher::hash( $field, $value );
			$versions[ $field ]   = $same ? (int) ( $field_versions[ $field ] ?? $new_version ) : $new_version;
			$changed_at[ $field ] = $same ? (string) ( $field_changed[ $field ] ?? $now ) : $now;
		}
		ksort( $snapshot );
		ksort( $versions );
		ksort( $changed_at );
		return array(
			'fields'         => $snapshot,
			'field_versions' => $versions,
			'field_changed'  => $changed_at,
			'field_hashes'   => FieldHasher::hashAll( $snapshot ),
			'version'        => $new_version,
		);
	}

	/**
	 * Whether two hash maps are equal.
	 *
	 * @param array<string, string> $a Hashes.
	 * @param array<string, string> $b Hashes.
	 */
	private static function same( array $a, array $b ): bool {
		ksort( $a );
		ksort( $b );
		return $a === $b;
	}
}
