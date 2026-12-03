<?php
/**
 * Per-field hashes (canonical spec §5.3 rule 1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SHA-256 of a canonical JSON form. Both the store and the Hub use this class, so the Hub can check
 * its merged state against the hashes the store sends.
 *
 * Media fields are hashed by identity (source attachment and file hash) only: alt text and titles are
 * attachment-level data, so editing them must not make every product using the image look changed.
 */
final class FieldHasher {

	/** Fields holding one media object. */
	public const MEDIA_ONE = array( 'image' );

	/** Fields holding a list of media objects. */
	public const MEDIA_LIST = array( 'gallery' );

	/**
	 * Hash of one field value.
	 *
	 * @param string $field Field key.
	 * @param mixed  $value Value.
	 */
	public static function hash( string $field, mixed $value ): string {
		if ( in_array( $field, self::MEDIA_ONE, true ) ) {
			$value = self::mediaIdentity( $value );
		} elseif ( in_array( $field, self::MEDIA_LIST, true ) && is_array( $value ) ) {
			$value = array_map( array( self::class, 'mediaIdentity' ), $value );
		}
		return hash( 'sha256', self::canonicalJson( $value ) );
	}

	/**
	 * Hashes of every field.
	 *
	 * @param array<string, mixed> $fields Field values.
	 * @return array<string, string>
	 */
	public static function hashAll( array $fields ): array {
		$hashes = array();
		foreach ( $fields as $field => $value ) {
			$hashes[ $field ] = self::hash( (string) $field, $value );
		}
		ksort( $hashes );
		return $hashes;
	}

	/**
	 * Hash of a whole state (the `_svmp_hash` / `state_hash` value).
	 *
	 * @param array<string, string> $hashes Field hashes.
	 */
	public static function stateHash( array $hashes ): string {
		ksort( $hashes );
		return hash( 'sha256', self::canonicalJson( $hashes ) );
	}

	/**
	 * JSON with object keys sorted recursively; list order is kept.
	 *
	 * @param mixed $value Value.
	 */
	public static function canonicalJson( mixed $value ): string {
		return (string) wp_json_encode( self::normalize( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Recursively sort associative arrays by key.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function normalize( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( self::class, 'normalize' ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * The identity part of a media object.
	 *
	 * @param mixed $media Media object or null.
	 * @return mixed
	 */
	private static function mediaIdentity( mixed $media ): mixed {
		if ( ! is_array( $media ) ) {
			return $media;
		}
		return array(
			'source_id' => $media['source_id'] ?? null,
			'sha256'    => $media['sha256'] ?? '',
		);
	}
}
