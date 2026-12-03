<?php
/**
 * Error code catalogue (canonical spec §11 and §21).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Errors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every SVMP-E#### code, with its HTTP status and retry class.
 */
enum ErrorCode: string {

	// E1xxx: transport and availability (temporary).
	case DestinationUnavailable = 'SVMP-E1001';
	case Timeout                = 'SVMP-E1002';
	case ConnectionError        = 'SVMP-E1003';
	case RateLimited            = 'SVMP-E1004';
	case CircuitOpen            = 'SVMP-E1005';
	case InProgress             = 'SVMP-E1006';
	case SlowDown               = 'SVMP-E1007';
	case BatchIncomplete        = 'SVMP-E1008';

	// E2xxx: authentication, authorization and identity.
	case BadSignature     = 'SVMP-E2001';
	case ClockSkew        = 'SVMP-E2002';
	case KeyRevoked       = 'SVMP-E2003';
	case UnknownSite      = 'SVMP-E2004';
	case ReplayedNonce    = 'SVMP-E2005';
	case PermissionDenied = 'SVMP-E2006';
	case SiteDisabled     = 'SVMP-E2007';
	case IdentityMismatch = 'SVMP-E2008';
	case KeyCheckFailed   = 'SVMP-E2009';
	case ModeNotAllowed   = 'SVMP-E2010';

	// E3xxx: data and validation.
	case SkuExists            = 'SVMP-E3001';
	case IdentityConflict     = 'SVMP-E3002';
	case GtinInUse            = 'SVMP-E3003';
	case InvalidField         = 'SVMP-E3101';
	case MissingField         = 'SVMP-E3102';
	case UnsupportedType      = 'SVMP-E3103';
	case TaxClassMissing      = 'SVMP-E3104';
	case ShippingClassMissing = 'SVMP-E3105';
	case EventTooLarge        = 'SVMP-E3106';
	case AttributeMissing     = 'SVMP-E3201';
	case TermMissing          = 'SVMP-E3204';
	case ParentMissing        = 'SVMP-E3301';
	case StaleStockDelta      = 'SVMP-E3401';

	// E4xxx: media.
	case MediaFetchFailed    = 'SVMP-E4101';
	case MediaNotFound       = 'SVMP-E4102';
	case MediaTypeNotAllowed = 'SVMP-E4103';
	case MediaTooLarge       = 'SVMP-E4104';
	case MediaHostNotAllowed = 'SVMP-E4105';

	// E5xxx: internal.
	case DatabaseError     = 'SVMP-E5001';
	case ApplyException    = 'SVMP-E5002';
	case SchemaMismatch    = 'SVMP-E5003';
	case LeaseLost         = 'SVMP-E5004';
	case SourceUnreachable = 'SVMP-E5005';
	case Unknown           = 'SVMP-E5999';

	/**
	 * How a failure with this code is handled by the delivery engine (spec §7).
	 */
	public function retryClass(): RetryClass {
		return match ( $this ) {
			self::DestinationUnavailable,
			self::Timeout,
			self::ConnectionError,
			self::RateLimited,
			self::CircuitOpen,
			self::InProgress,
			self::SlowDown,
			self::BatchIncomplete,
			// A copy of a request (a proxy or CDN repeating it) was refused; the next one is new.
			self::ReplayedNonce,
			self::MediaFetchFailed,
			self::DatabaseError,
			self::LeaseLost,
			self::SourceUnreachable => RetryClass::Temporary,

			self::BadSignature,
			self::ClockSkew,
			self::KeyRevoked,
			self::UnknownSite,
			self::SiteDisabled,
			self::IdentityMismatch,
			self::KeyCheckFailed => RetryClass::HoldLane,

			self::ModeNotAllowed => RetryClass::Drop,

			self::ParentMissing => RetryClass::TemporaryWhileParentPending,

			self::MediaNotFound => RetryClass::Partial,

			default => RetryClass::Permanent,
		};
	}

	/**
	 * HTTP status a receiver answers with when it raises this code.
	 */
	public function httpStatus(): int {
		return match ( $this ) {
			self::DestinationUnavailable, self::InProgress, self::CircuitOpen, self::SlowDown => 503,
			self::Timeout => 504,
			self::ConnectionError => 502,
			self::RateLimited => 429,
			self::BatchIncomplete => 206,
			self::BadSignature, self::ClockSkew, self::KeyRevoked, self::UnknownSite,
			self::ReplayedNonce, self::KeyCheckFailed => 401,
			self::PermissionDenied, self::SiteDisabled, self::IdentityMismatch, self::ModeNotAllowed => 403,
			self::SkuExists, self::IdentityConflict, self::GtinInUse => 409,
			self::InvalidField, self::MissingField => 400,
			self::EventTooLarge, self::MediaTooLarge => 413,
			self::UnsupportedType, self::TaxClassMissing, self::ShippingClassMissing,
			self::AttributeMissing, self::TermMissing, self::ParentMissing,
			self::StaleStockDelta, self::MediaTypeNotAllowed, self::MediaHostNotAllowed,
			self::SchemaMismatch => 422,
			self::MediaNotFound => 404,
			self::MediaFetchFailed => 502,
			default => 500,
		};
	}

	/**
	 * The REST error code string, for example `svmp_e2001`.
	 */
	public function restCode(): string {
		return 'svmp_e' . substr( $this->value, 6 );
	}

	/**
	 * Find a code from its `SVMP-E####` string or `svmp_e####` REST form.
	 *
	 * @param string $value Code in either form.
	 */
	public static function fromAny( string $value ): ?self {
		$value = trim( $value );
		if ( 1 === preg_match( '/^svmp_e(\d{4})$/i', $value, $m ) ) {
			$value = 'SVMP-E' . $m[1];
		}
		return self::tryFrom( strtoupper( $value ) );
	}
}
