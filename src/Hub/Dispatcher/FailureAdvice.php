<?php
/**
 * What a failed change means and what to do about it (admin Failures screen, ui-spec §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\ErrorCode;

/**
 * Turns a delivery's error code into a category, a kind (temporary, needs admin, partial), a
 * recommended action with an optional fix, and redacted diagnostics. Pure functions: the caller
 * passes the names and counts the texts need.
 */
final class FailureAdvice {

	/** Statuses the Failures screen lists (`partial` only while nothing newer replaced it). */
	public const OPEN = array( 'retry_scheduled', 'needs_admin', 'held', 'partial' );

	/** How long a partially applied change stays listed when nothing newer replaces it. */
	public const PARTIAL_DAYS = 7;

	/**
	 * Category labels, in the order the filter lists them.
	 *
	 * @return array<string, string>
	 */
	public static function categories(): array {
		return array(
			'unavail' => __( 'Destination unavailable', 'svmpforge-product-sync-for-woocommerce' ),
			'auth'    => __( 'Authentication failure', 'svmpforge-product-sync-for-woocommerce' ),
			'image'   => __( 'Image transfer', 'svmpforge-product-sync-for-woocommerce' ),
			'sku'     => __( 'SKU conflict', 'svmpforge-product-sync-for-woocommerce' ),
			'timeout' => __( 'Network timeout', 'svmpforge-product-sync-for-woocommerce' ),
			'invalid' => __( 'Tax/shipping class missing', 'svmpforge-product-sync-for-woocommerce' ),
			'var'     => __( 'Attribute term missing', 'svmpforge-product-sync-for-woocommerce' ),
			'rate'    => __( 'Rate limited', 'svmpforge-product-sync-for-woocommerce' ),
			'data'    => __( 'Invalid data', 'svmpforge-product-sync-for-woocommerce' ),
			'parent'  => __( 'Parent product missing', 'svmpforge-product-sync-for-woocommerce' ),
			'stock'   => __( 'Stale stock change', 'svmpforge-product-sync-for-woocommerce' ),
			'source'  => __( 'Source website unavailable', 'svmpforge-product-sync-for-woocommerce' ),
			'server'  => __( 'Server error', 'svmpforge-product-sync-for-woocommerce' ),
		);
	}

	/**
	 * Category of an error code (`SVMP-E1001`).
	 *
	 * @param string $code Code.
	 */
	public static function category( string $code ): string {
		$num = (int) substr( $code, -4 );
		return match ( true ) {
			'' === $code                                      => 'server',
			1002 === $num                                     => 'timeout',
			in_array( $num, array( 1004, 1007 ), true )       => 'rate',
			$num >= 1000 && $num < 2000                       => 'unavail',
			$num >= 2000 && $num < 3000                       => 'auth',
			$num >= 3000 && $num < 3100                       => 'sku',
			in_array( $num, array( 3104, 3105 ), true )       => 'invalid',
			$num >= 3100 && $num < 3200                       => 'data',
			$num >= 3200 && $num < 3300                       => 'var',
			3301 === $num                                     => 'parent',
			$num >= 3400 && $num < 3500                       => 'stock',
			$num >= 4000 && $num < 5000                       => 'image',
			5005 === $num                                     => 'source',
			default                                           => 'server',
		};
	}

	/**
	 * Kind of an open failure: `temp` (retried on its own), `admin` (waits for someone) or `part`
	 * (fields saved, images missing or still retrying).
	 *
	 * @param array<string, mixed> $d Delivery row.
	 */
	public static function kind( array $d ): ?string {
		return match ( (string) $d['status'] ) {
			'retry_scheduled'      => 'media' === (string) $d['phase'] ? 'part' : 'temp',
			'needs_admin', 'held'  => 'admin',
			'partial'              => 'part',
			default                => null,
		};
	}

	/**
	 * Recommended action.
	 *
	 * @param array<string, mixed> $d   Delivery row.
	 * @param array<string, mixed> $ctx `source` and `destination` names, `sku`, `held` (changes held for
	 *                                  that website), `source_edit` (URL of the product on its source).
	 * @return array{text: string, tone: string, fix: array<string, string>|null, retry: bool}
	 */
	public static function advise( array $d, array $ctx ): array {
		$code   = ErrorCode::fromAny( (string) $d['last_error_code'] );
		$dst    = (string) ( $ctx['destination'] ?? '' );
		$src    = (string) ( $ctx['source'] ?? '' );
		$edit   = (string) ( $ctx['source_edit'] ?? '' );
		$status = (string) $d['status'];
		$wait   = 'retry_scheduled' === $status;
		$out    = array(
			'text'  => '',
			'tone'  => $wait ? 'info' : 'warning',
			'fix'   => null,
			'retry' => true,
		);
		$on_src = '' === $edit ? null : array(
			/* translators: %s: source website name. */
			'label' => sprintf( __( 'Edit product on %s', 'svmpforge-product-sync-for-woocommerce' ), $src ),
			'url'   => $edit,
		);
		$rules  = array(
			'label' => __( 'Open field rules', 'svmpforge-product-sync-for-woocommerce' ),
			'route' => 'relationships',
		);

		switch ( $code ) {
			case ErrorCode::DestinationUnavailable:
			case ErrorCode::ConnectionError:
			case ErrorCode::CircuitOpen:
			case ErrorCode::InProgress:
			case ErrorCode::BatchIncomplete:
			case ErrorCode::LeaseLost:
			case ErrorCode::DatabaseError:
				$out['text'] = $wait
					/* translators: %s: destination website name. */
					? sprintf( __( 'No action needed yet. The change is held and retried automatically. If %s stays down for more than an hour, check its hosting or maintenance mode.', 'svmpforge-product-sync-for-woocommerce' ), $dst )
					/* translators: %s: destination website name. */
					: sprintf( __( 'Automatic retries are used up. Check that %s is online (hosting, maintenance mode, firewall), then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				break;
			case ErrorCode::Timeout:
				$out['text'] = ( $wait ? __( 'No action needed yet.', 'svmpforge-product-sync-for-woocommerce' ) . ' ' : '' ) . __( 'Repeated timeouts usually mean the website is overloaded. Consider fewer parallel requests or a higher PHP max_execution_time there.', 'svmpforge-product-sync-for-woocommerce' );
				break;
			case ErrorCode::RateLimited:
			case ErrorCode::SlowDown:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'No action needed. If this happens often, lower the parallel requests for %s in its website settings.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				break;
			case ErrorCode::KeyRevoked:
				$out['text'] = sprintf(
					/* translators: 1: destination website name, 2: number of held changes. */
					_n( 'Reconnect %1$s. Open Websites, choose Reconnect for %1$s and sign in to that website again. Its %2$s held change is then delivered automatically.', 'Reconnect %1$s. Open Websites, choose Reconnect for %1$s and sign in to that website again. Its %2$s held changes are then delivered automatically.', max( 1, (int) ( $ctx['held'] ?? 1 ) ), 'svmpforge-product-sync-for-woocommerce' ),
					$dst,
					number_format_i18n( max( 1, (int) ( $ctx['held'] ?? 1 ) ) )
				);
				$out['fix'] = self::reconnect();
				break;
			case ErrorCode::BadSignature:
			case ErrorCode::UnknownSite:
			case ErrorCode::ReplayedNonce:
			case ErrorCode::PermissionDenied:
			case ErrorCode::SiteDisabled:
			case ErrorCode::IdentityMismatch:
			case ErrorCode::KeyCheckFailed:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( '%s refuses the Hub\'s requests. Reconnect it from Websites; its held changes are delivered automatically afterwards.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = self::reconnect();
				break;
			case ErrorCode::ClockSkew:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'The clocks of the Hub and %s differ by more than 5 minutes. Correct the server time on the website that is wrong, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = array(
					'label' => __( 'Open website health', 'svmpforge-product-sync-for-woocommerce' ),
					'route' => 'health',
				);
				break;
			case ErrorCode::ModeNotAllowed:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'The relationship with %s does not allow this change (for example, a one-way copy cannot send edits back). Check the relationship\'s direction.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = array(
					'label' => __( 'Open relationships', 'svmpforge-product-sync-for-woocommerce' ),
					'route' => 'relationships',
				);
				break;
			case ErrorCode::SkuExists:
				$out['text'] = sprintf(
					/* translators: 1: SKU, 2: destination website name. */
					__( 'SKU %1$s is already used on %2$s by a product that is not linked to the network. Link that existing product as the copy of this product (it keeps its ID, URL and reviews), or exclude this product from %2$s.', 'svmpforge-product-sync-for-woocommerce' ),
					'' === (string) ( $ctx['sku'] ?? '' ) ? __( '(none)', 'svmpforge-product-sync-for-woocommerce' ) : (string) $ctx['sku'],
					$dst
				);
				$out['fix'] = array(
					'label'  => __( 'Link existing product', 'svmpforge-product-sync-for-woocommerce' ),
					'action' => 'link',
				);
				break;
			case ErrorCode::IdentityConflict:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'Another product on %s is already linked to this product. Open the product\'s sync view to check which copy is the right one.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				break;
			case ErrorCode::GtinInUse:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'The GTIN of this product is already used by another product on %s. Change the GTIN on one of them, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $on_src;
				break;
			case ErrorCode::InvalidField:
			case ErrorCode::MissingField:
			case ErrorCode::EventTooLarge:
				/* translators: 1: destination website name, 2: source website name. */
				$out['text'] = sprintf( __( '%1$s did not accept a value of this product. Correct the product on %2$s, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst, $src );
				$out['fix']  = $on_src;
				break;
			case ErrorCode::UnsupportedType:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( '%s does not support this product type. Leave the type out of the relationship, or install the extension that adds it on that website.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $rules;
				break;
			case ErrorCode::TaxClassMissing:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'Create the tax class under WooCommerce → Settings → Tax on %s, or stop syncing the tax class to that website in Relationships & rules.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $rules;
				break;
			case ErrorCode::ShippingClassMissing:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'Create the shipping class under WooCommerce → Settings → Shipping → Classes on %s, or stop syncing the shipping class to that website in Relationships & rules.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $rules;
				break;
			case ErrorCode::AttributeMissing:
			case ErrorCode::TermMissing:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'An attribute or term of this product does not exist on %s, and creating them is turned off for that website. Create it there, or allow term creation in Relationships & rules.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $rules;
				break;
			case ErrorCode::ParentMissing:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'The parent product is not on %s yet. This variation is sent automatically right after its parent.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['tone'] = 'info';
				break;
			case ErrorCode::StaleStockDelta:
				$out['text']  = __( 'This stock change arrived after a newer stock value and was skipped, so stock is never counted twice. Run a stock reconciliation to correct the quantity.', 'svmpforge-product-sync-for-woocommerce' );
				$out['fix']   = array(
					'label' => __( 'Open reconciliation', 'svmpforge-product-sync-for-woocommerce' ),
					'route' => 'reconciliation',
				);
				$out['retry'] = false;
				break;
			case ErrorCode::MediaFetchFailed:
				/* translators: %s: source website name. */
				$out['text'] = sprintf( __( 'An image could not be downloaded from %s. It is retried automatically; if it keeps failing, check that the image opens in a browser.', 'svmpforge-product-sync-for-woocommerce' ), $src );
				break;
			case ErrorCode::MediaNotFound:
				/* translators: %s: source website name. */
				$out['text'] = sprintf( __( 'An image of this product no longer exists on %s. Upload it again there, or remove it from the product gallery, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $src );
				$out['fix']  = $on_src;
				break;
			case ErrorCode::MediaTypeNotAllowed:
			case ErrorCode::MediaTooLarge:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'An image has a file type or size that %s does not accept. Replace it on the source product, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = $on_src;
				break;
			case ErrorCode::MediaHostNotAllowed:
				/* translators: %s: source website name. */
				$out['text'] = sprintf( __( 'An image is stored outside %s, so the destination does not download it. Keep product images in the source website\'s media library.', 'svmpforge-product-sync-for-woocommerce' ), $src );
				$out['fix']  = $on_src;
				break;
			case ErrorCode::SchemaMismatch:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( 'Product Sync on %s is a different version from the Hub. Update the plugin on both websites, then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
				$out['fix']  = array(
					'label' => __( 'Open websites', 'svmpforge-product-sync-for-woocommerce' ),
					'route' => 'websites',
				);
				break;
			case ErrorCode::SourceUnreachable:
				/* translators: %s: source website name. */
				$out['text'] = sprintf( __( 'The source website %s did not answer when the Hub read the product. It is retried automatically.', 'svmpforge-product-sync-for-woocommerce' ), $src );
				break;
			default:
				/* translators: %s: destination website name. */
				$out['text'] = sprintf( __( '%s could not save the product. Check that website\'s PHP error log (WooCommerce → Status → Logs), then retry.', 'svmpforge-product-sync-for-woocommerce' ), $dst );
		}
		if ( 'partial' === $status && null === $out['fix'] ) {
			$out['fix'] = $on_src;
		}
		return $out;
	}

	/**
	 * Diagnostics for the admin: the request line, the answer and its body, with every key,
	 * signature, token and connection code removed.
	 *
	 * @param array<string, mixed>      $d       Delivery row.
	 * @param array<string, mixed>|null $attempt Latest request row of this delivery (or its batch).
	 * @param array<string, mixed>|null $item    Latest item record of this delivery.
	 * @param string                    $base    Destination REST base URL.
	 * @param string                    $key_id  Destination key ID (shortened).
	 */
	public static function diagnostics( array $d, ?array $attempt, ?array $item, string $base, string $key_id ): string {
		$batch   = null !== $attempt && '' !== (string) $attempt['batch_ref'];
		$lines   = array( 'POST ' . untrailingslashit( '' === $base ? '…/wp-json' : $base ) . ( $batch ? Dispatcher::BATCH_ROUTE : Dispatcher::ROUTE ) );
		$lines[] = 'X-Svmp-Site: ' . (string) $d['site_id'] . ( '' === $key_id ? '' : '   X-Svmp-Key-Id: ' . substr( $key_id, 0, 7 ) . '…' );
		$lines[] = 'X-Svmp-Signature: [redacted]';
		if ( $batch ) {
			$lines[] = 'batch ' . (string) $attempt['batch_ref'] . ' · ' . (int) $attempt['item_count'] . ' items';
		}
		$lines[] = '';
		$row     = $attempt ?? $item;
		if ( null === $row ) {
			if ( '' !== (string) $d['last_error_message'] ) {
				$lines[] = '× ' . (string) $d['last_error_message'];
			}
			return self::redact( implode( "\n", $lines ) );
		}
		$status = (int) $row['http_status'];
		$secs   = number_format_i18n( ( (int) $row['duration_ms'] ) / 1000, 2 );
		if ( 'not_sent' === ( $item['outcome'] ?? '' ) && ( null === $attempt ) ) {
			$lines[] = '× ' . __( 'not sent:', 'svmpforge-product-sync-for-woocommerce' ) . ' ' . (string) $item['error_message'];
		} elseif ( 0 === $status ) {
			/* translators: %s: seconds. */
			$lines[] = '× ' . sprintf( __( 'no response after %s s', 'svmpforge-product-sync-for-woocommerce' ), $secs );
			if ( '' !== (string) ( $row['error_message'] ?? '' ) ) {
				$lines[] = (string) $row['error_message'];
			}
		} else {
			$lines[] = '← ' . $status . ' ' . get_status_header_desc( $status ) . ' (' . $secs . ' s)';
			$body    = (string) ( $row['response_excerpt'] ?? '' );
			if ( '' !== $body ) {
				$lines[] = self::pretty( $body );
			}
		}
		if ( null !== $item && null !== $attempt && $status >= 200 && $status < 300 ) {
			$lines[] = '';
			$lines[] = __( 'Item result:', 'svmpforge-product-sync-for-woocommerce' ) . ' ' . (string) $item['error_code'] . ' · ' . (string) $item['error_message'];
		}
		return self::redact( implode( "\n", $lines ) );
	}

	/**
	 * Remove secrets: values of key, secret, signature, token, password and nonce fields, bearer
	 * credentials and connection codes. Error codes (`SVMP-E1001`) stay.
	 *
	 * @param string $text Text.
	 */
	public static function redact( string $text ): string {
		$text = (string) preg_replace_callback(
			'/("?[A-Za-z0-9_-]*(?:secret|signature|token|password|passwd|nonce|private|api[_-]?key|app[_-]?password)[A-Za-z0-9_-]*"?\s*[:=]\s*)("[^"]*"|[^\s,}&]+)/i',
			static fn ( array $m ): string => $m[1] . ( str_starts_with( $m[2], '"' ) ? '"[redacted]"' : '[redacted]' ),
			$text
		);
		$text = (string) preg_replace( '/(authorization\s*:\s*)(\S+\s+)?\S+/i', '$1[redacted]', $text );
		$text = (string) preg_replace( '/\bSVMP-(?!E\d{4}\b)[A-Z0-9]+(?:-[A-Z0-9]+)*/', 'SVMP-[redacted]', $text );
		return $text;
	}

	/**
	 * A JSON body indented for reading (other bodies unchanged).
	 *
	 * @param string $body Response excerpt.
	 */
	private static function pretty( string $body ): string {
		$json = json_decode( $body, true );
		if ( ! is_array( $json ) ) {
			return trim( $body );
		}
		return (string) wp_json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The fix for a refused connection.
	 *
	 * @return array<string, string>
	 */
	private static function reconnect(): array {
		return array(
			'label' => __( 'Reconnect website', 'svmpforge-product-sync-for-woocommerce' ),
			'route' => 'websites',
		);
	}
}
