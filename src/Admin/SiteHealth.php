<?php
/**
 * Site Health tests (operations runbook, "Site Health").
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\RunnerHeartbeat;
use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Security\Secrets;

/**
 * Adds direct tests to Tools → Site Health and a section to its Info tab.
 */
final class SiteHealth {

	private const BADGE = array(
		'label' => 'Product Sync',
		'color' => 'blue',
	);

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       Role and identity.
	 * @param Secrets         $secrets     Encryption key source.
	 * @param Migrator        $migrator    Table checks.
	 * @param NodeCredentials $credentials Key check of the stored pairing.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly Secrets $secrets,
		private readonly Migrator $migrator,
		private readonly NodeCredentials $credentials
	) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
		add_filter( 'debug_information', array( $this, 'info' ) );
	}

	/**
	 * Register tests.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public function tests( array $tests ): array {
		$names = array(
			'svmp_tables'         => __( 'Product Sync database tables', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_encryption_key' => __( 'Product Sync encryption key', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_https'          => __( 'Product Sync HTTPS', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_runner'         => __( 'Product Sync background runner', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_identity'       => __( 'Product Sync site identity', 'svmpforge-product-sync-for-woocommerce' ),
		);
		foreach ( $names as $id => $label ) {
			$method                 = 'test' . str_replace( ' ', '', ucwords( str_replace( '_', ' ', substr( $id, 5 ) ) ) );
			$tests['direct'][ $id ] = array(
				'label' => $label,
				'test'  => array( $this, $method ),
			);
		}
		return $tests;
	}

	/**
	 * All tables for the role exist.
	 *
	 * @return array<string, mixed>
	 */
	public function testTables(): array {
		$missing = $this->migrator->missingTables( $this->roles->role() );
		if ( array() === $missing ) {
			return $this->result( 'svmp_tables', 'good', __( 'Product Sync tables are installed', 'svmpforge-product-sync-for-woocommerce' ), '' );
		}
		return $this->result(
			'svmp_tables',
			'critical',
			__( 'Product Sync tables are missing', 'svmpforge-product-sync-for-woocommerce' ),
			/* translators: %s: comma-separated table names. */
			sprintf( __( 'Missing tables: %s. Deactivate and reactivate the plugin, or run "wp svmp doctor".', 'svmpforge-product-sync-for-woocommerce' ), implode( ', ', $missing ) )
		);
	}

	/**
	 * A Hub must use SVMP_ENCRYPTION_KEY; a Node must still match its stored key check.
	 *
	 * @return array<string, mixed>
	 */
	public function testEncryptionKey(): array {
		if ( $this->roles->role()->isNode() && $this->credentials->isPaired() ) {
			try {
				$this->credentials->currentKey();
			} catch ( \Throwable $e ) {
				return $this->result( 'svmp_encryption_key', 'critical', __( 'Stored connection keys cannot be decrypted', 'svmpforge-product-sync-for-woocommerce' ), __( 'The encryption key or salts changed since this store was paired. Restore the previous key or pair the store again.', 'svmpforge-product-sync-for-woocommerce' ) );
			}
		}
		if ( $this->secrets->usesDedicatedKey() ) {
			return $this->result( 'svmp_encryption_key', 'good', __( 'A dedicated encryption key is configured', 'svmpforge-product-sync-for-woocommerce' ), '' );
		}
		$status = $this->roles->role()->isHub() ? 'critical' : 'recommended';
		return $this->result(
			'svmp_encryption_key',
			$status,
			__( 'Product Sync has not saved an encryption key yet', 'svmpforge-product-sync-for-woocommerce' ),
			__( 'The key is created automatically when this website becomes the Hub. No file has to be edited.', 'svmpforge-product-sync-for-woocommerce' )
		);
	}

	/**
	 * Site URL uses HTTPS.
	 *
	 * @return array<string, mixed>
	 */
	public function testHttps(): array {
		if ( str_starts_with( home_url(), 'https://' ) ) {
			return $this->result( 'svmp_https', 'good', __( 'The site address uses HTTPS', 'svmpforge-product-sync-for-woocommerce' ), '' );
		}
		return $this->result( 'svmp_https', 'critical', __( 'Product Sync requires HTTPS', 'svmpforge-product-sync-for-woocommerce' ), __( 'Stores and the Hub only talk over HTTPS. Change the site address to https://.', 'svmpforge-product-sync-for-woocommerce' ) );
	}

	/**
	 * A real runner (not page-load WP-Cron) has run recently. Required on a Hub.
	 *
	 * @return array<string, mixed>
	 */
	public function testRunner(): array {
		$state = RunnerHeartbeat::state();
		if ( $state['healthy'] ) {
			return $this->result( 'svmp_runner', 'good', __( 'The background runner is active', 'svmpforge-product-sync-for-woocommerce' ), '' );
		}
		$status = $this->roles->role()->isHub() ? 'critical' : 'recommended';
		return $this->result(
			'svmp_runner',
			$status,
			__( 'No background runner has been seen recently', 'svmpforge-product-sync-for-woocommerce' ),
			__( 'Run "wp svmp worker --max-runtime=55" every minute from the system cron (with flock), or "wp svmp worker --max-runtime=300 --memory-limit=256M" as a systemd service. Page-load WP-Cron is too slow for large syncs.', 'svmpforge-product-sync-for-woocommerce' )
		);
	}

	/**
	 * The site was not cloned from another paired site.
	 *
	 * @return array<string, mixed>
	 */
	public function testIdentity(): array {
		if ( 'suspect' !== $this->roles->identityState() ) {
			return $this->result( 'svmp_identity', 'good', __( 'The site identity is consistent', 'svmpforge-product-sync-for-woocommerce' ), '' );
		}
		return $this->result( 'svmp_identity', 'critical', __( 'This site may be a copy of a paired store', 'svmpforge-product-sync-for-woocommerce' ), __( 'The site address changed since pairing (SVMP-E2008). Sync is paused. If this is a staging copy, disconnect it; if the store moved, confirm the move in Product Sync → Website Connections.', 'svmpforge-product-sync-for-woocommerce' ) );
	}

	/**
	 * Info tab section. No secrets.
	 *
	 * @param array<string, mixed> $info Debug information.
	 * @return array<string, mixed>
	 */
	public function info( array $info ): array {
		$runner                         = RunnerHeartbeat::state();
		$info['svmpforge-product-sync-for-woocommerce'] = array(
			'label'  => __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ),
			'fields' => array(
				'role'           => array(
					'label' => __( 'Role', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => $this->roles->role()->label(),
				),
				'site_id'        => array(
					'label' => __( 'Site ID', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => $this->roles->siteId(),
				),
				'identity_state' => array(
					'label' => __( 'Identity', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => $this->roles->identityState(),
				),
				'key_source'     => array(
					'label' => __( 'Encryption key', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => $this->secrets->usesDedicatedKey() ? 'SVMP_ENCRYPTION_KEY' : 'salts',
				),
				'runner'         => array(
					'label' => __( 'Runner', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => $runner['mode'] . ' (' . ( $runner['last_seen'] ?? 'never' ) . ')',
				),
				'db_version'     => array(
					'label' => __( 'Schema version', 'svmpforge-product-sync-for-woocommerce' ),
					'value' => (string) get_option( Migrator::OPTION_VERSION, '' ),
				),
			),
		);
		return $info;
	}

	/**
	 * Site Health result array.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description Plain-text description.
	 * @return array<string, mixed>
	 */
	private function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => self::BADGE,
			'description' => '' === $description ? '' : '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}
}
