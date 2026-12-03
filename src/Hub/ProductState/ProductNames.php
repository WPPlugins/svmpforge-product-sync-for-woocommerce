<?php
/**
 * Product names and SKUs for admin lists, read from the Hub's canonical state.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\ProductState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One query per call, however many rows a screen shows; variations borrow their parent's name.
 */
final class ProductNames {

	/** Most IDs resolved in one call (a page of a list). */
	private const MAX = 200;

	/**
	 * Names and SKUs by global ID.
	 *
	 * @param string[] $gids `gp_` and `gv_` IDs.
	 * @return array<string, array{name: string, sku: string, type: string}>
	 */
	public static function lookup( array $gids ): array {
		$gids = array_slice( self::valid( $gids ), 0, self::MAX );
		if ( array() === $gids ) {
			return array();
		}
		$rows    = self::rows( $gids );
		$parents = array();
		foreach ( $rows as $row ) {
			if ( '' === $row['name'] && '' !== $row['parent'] && ! isset( $rows[ $row['parent'] ] ) ) {
				$parents[] = $row['parent'];
			}
		}
		$rows += array() === $parents ? array() : self::rows( self::valid( $parents ) );

		$out = array();
		foreach ( $gids as $gid ) {
			if ( ! isset( $rows[ $gid ] ) ) {
				continue;
			}
			$row  = $rows[ $gid ];
			$name = $row['name'];
			if ( '' === $name && isset( $rows[ $row['parent'] ] ) ) {
				$name = trim( $rows[ $row['parent'] ]['name'] . ( '' !== $row['options'] ? ' – ' . $row['options'] : '' ) );
			}
			$out[ $gid ] = array(
				'name' => $name,
				'sku'  => $row['sku'],
				'type' => $row['type'],
			);
		}
		return $out;
	}

	/**
	 * Well-formed IDs only, each once.
	 *
	 * @param string[] $gids IDs.
	 * @return list<string>
	 */
	private static function valid( array $gids ): array {
		return array_values( array_unique( array_filter( array_map( 'strval', $gids ), static fn ( string $g ): bool => 1 === preg_match( '/^g[pv]_[0-9A-HJKMNP-TV-Z]{26}$/', $g ) ) ) );
	}

	/**
	 * Decode the rows for these IDs.
	 *
	 * @param string[] $gids IDs.
	 * @return array<string, array{name: string, sku: string, type: string, parent: string, options: string}>
	 */
	private static function rows( array $gids ): array {
		global $wpdb;
		if ( array() === $gids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $gids ), '%s' ) );
		$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, parent_gpid, product_type, fields_encoding, fields_blob FROM %i WHERE gpid IN (" . $marks . ")",array_merge( array( $wpdb->prefix . 'svmp_product_state' ), $gids )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, gpid index; placeholders built above.
		$out   = array();
		foreach ( $found as $row ) {
			$blob   = (string) $row['fields_blob'];
			$json   = 'gzip' === $row['fields_encoding'] && '' !== $blob ? (string) @gzinflate( $blob ) : $blob; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged blob reads as no name.
			$fields = json_decode( $json, true );
			$fields = is_array( $fields ) ? $fields : array();
			$attrs  = isset( $fields['attributes'] ) && is_array( $fields['attributes'] ) ? $fields['attributes'] : array();
			$values = array();
			foreach ( $attrs as $attr ) {
				if ( is_array( $attr ) && isset( $attr['option'] ) && is_scalar( $attr['option'] ) ) {
					$values[] = (string) $attr['option'];
				} elseif ( is_scalar( $attr ) ) {
					$values[] = (string) $attr;
				}
			}
			$out[ (string) $row['gpid'] ] = array(
				'name'    => isset( $fields['name'] ) && is_scalar( $fields['name'] ) ? wp_strip_all_tags( (string) $fields['name'] ) : '',
				'sku'     => isset( $fields['sku'] ) && is_scalar( $fields['sku'] ) ? (string) $fields['sku'] : '',
				'type'    => (string) $row['product_type'],
				'parent'  => (string) $row['parent_gpid'],
				'options' => implode( ', ', array_filter( $values, static fn ( string $v ): bool => '' !== $v ) ),
			);
		}
		return $out;
	}
}
