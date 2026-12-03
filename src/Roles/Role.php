<?php
/**
 * Site role (canonical spec §2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Roles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Role of this WordPress site in the network.
 */
enum Role: string {

	case Unconfigured = 'unconfigured';
	case Node         = 'node';
	case Hub          = 'hub';
	case HubNode      = 'hub_node';

	/**
	 * Whether Node modules (detection, outbox, apply endpoints) run.
	 */
	public function isNode(): bool {
		return self::Node === $this || self::HubNode === $this;
	}

	/**
	 * Whether Hub modules (intake, lanes, jobs) run.
	 */
	public function isHub(): bool {
		return self::Hub === $this || self::HubNode === $this;
	}

	/**
	 * Human-readable label.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Unconfigured => __( 'Not configured', 'svmpforge-product-sync-for-woocommerce' ),
			self::Node         => __( 'Store (Node)', 'svmpforge-product-sync-for-woocommerce' ),
			self::Hub          => __( 'Hub', 'svmpforge-product-sync-for-woocommerce' ),
			self::HubNode      => __( 'Hub and store', 'svmpforge-product-sync-for-woocommerce' ),
		};
	}
}
