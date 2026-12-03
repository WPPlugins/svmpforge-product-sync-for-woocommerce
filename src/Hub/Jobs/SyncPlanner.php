<?php
/**
 * The sync setup wizard on the Hub: live catalogue counts, per-destination field choices, a dry
 * run that writes nothing, and the launch that applies the choices and starts the job
 * (ui-specification S23, api-specification §7.9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Detection\CatalogSummary;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Lanes\Preset;
use Svmpforge\ProductSync\Hub\Registry\SelfStore;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\EffectiveRules;
use Svmpforge\ProductSync\Hub\Rules\RuleRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Until the admin starts the job nothing changes that a store would notice: new relationships are
 * created as drafts (no product changes flow along a draft), existing ones keep their settings,
 * and the dry run only reads. The launch applies the plan through the same repositories, audit
 * entries and hooks as the Relationships & rules screens.
 */
final class SyncPlanner {

	/** The wizard's field rows: rule fields, a group mode, or a setting. Locked rows always sync. */
	public const GROUPS = array(
		'name'         => array(
			'fields' => array( 'name' ),
			'locked' => true,
		),
		'short'        => array( 'fields' => array( 'short_description' ) ),
		'description'  => array( 'fields' => array( 'description' ) ),
		'price'        => array( 'fields' => array( 'regular_price' ) ),
		'sale'         => array( 'fields' => array( 'sale_price', 'date_on_sale_from_gmt', 'date_on_sale_to_gmt' ) ),
		'stock'        => array( 'setting' => 'inventory_model' ),
		'stock_status' => array( 'fields' => array( 'stock_status', 'backorders' ) ),
		'sku'          => array( 'fields' => array( 'sku', 'global_unique_id' ) ),
		'images'       => array( 'groups' => array( 'images' ) ),
		'terms'        => array( 'groups' => array( 'categories', 'tags', 'brands' ) ),
		'attributes'   => array(
			'fields' => array( 'attributes' ),
			'locked' => true,
		),
		'shipping'     => array( 'fields' => array( 'shipping_class', 'weight', 'dimensions' ) ),
		'tax'          => array( 'fields' => array( 'tax_status', 'tax_class' ) ),
		'external'     => array( 'fields' => array( 'external_url', 'button_text' ) ),
	);

	/** Quiet hours in the site's time zone (the wizard's "start in the next quiet hours"). */
	public const QUIET_FROM = 1;

	public const QUIET_TO = 6;

	/** Product types the wizard offers. */
	private const TYPES = array( 'simple', 'variable', 'grouped', 'external' );

	/** Product statuses a selection can keep or leave out. */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Constructor.
	 *
	 * @param RoleManager            $roles         Identity.
	 * @param SiteRegistry           $sites         Websites.
	 * @param RelationshipRepository $relationships Relationships.
	 * @param RuleRepository         $rule_repo     Rule documents.
	 * @param RuleService            $rules         Rules in use.
	 * @param JobService             $jobs          Jobs.
	 * @param JobRepository          $job_repo      Job rows.
	 * @param SelfStore              $self_store    The Hub's own shop.
	 * @param SignedClient           $client        Transport.
	 * @param Logger                 $logger        Audit.
	 * @param Ulid                   $ulid          IDs.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly SiteRegistry $sites,
		private readonly RelationshipRepository $relationships,
		private readonly RuleRepository $rule_repo,
		private readonly RuleService $rules,
		private readonly JobService $jobs,
		private readonly JobRepository $job_repo,
		private readonly SelfStore $self_store,
		private readonly SignedClient $client,
		private readonly Logger $logger,
		private readonly Ulid $ulid
	) {
	}

	/**
	 * A website's catalogue, optionally split by a job filter (cached for a minute).
	 *
	 * @param string               $site   Site ID (this Hub's own ID reads locally).
	 * @param array<string, mixed> $filter Job filter.
	 * @param bool                 $terms  Whether to list categories, tags and brands.
	 * @return array<string, mixed>
	 * @throws SyncException When the store cannot be read.
	 */
	public function catalog( string $site, array $filter, bool $terms ): array {
		if ( $site === $this->roles->siteId() ) {
			return CatalogSummary::build( $filter, $terms );
		}
		$key    = 'svmp_cat_' . md5( $site . '|' . wp_json_encode( $filter ) . '|' . (int) $terms );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$row = $this->sites->get( $site );
		if ( null === $row || ! empty( $row['is_self'] ) ) {
			throw new SyncException( ErrorCode::UnknownSite, 'This website is not connected.' );
		}
		$query = array( 'terms' => $terms ? '1' : '0' );
		if ( array() !== $filter ) {
			$query['filter'] = rtrim( strtr( base64_encode( (string) wp_json_encode( $filter ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url transport encoding.
		}
		$base     = $this->sites->restBase( $site );
		$response = $this->client->send( $this->sites->currentKey( $site ), $site, 'GET', $base, '/svmp/v1/node/catalog', $query, null, 20 );
		if ( 404 === $response->status ) {
			throw new SyncException( ErrorCode::SchemaMismatch, 'Update Product Sync on this website to count its products here.' );
		}
		if ( ! $response->ok() ) {
			throw new SyncException( ErrorCode::fromAny( (string) ( $response->svmpCode() ?? '' ) ) ?? ErrorCode::DestinationUnavailable, sprintf( 'The website answered HTTP %d.', $response->status ) );
		}
		$body = (array) $response->json();
		set_transient( $key, $body, MINUTE_IN_SECONDS );
		return $body;
	}

	/**
	 * What the wizard shows per destination: the relationship (if any), each field row's inherited
	 * value (network and store rules) and current value, and the destination's speed profile.
	 *
	 * @param string   $source       Source site.
	 * @param string[] $destinations Destination sites.
	 * @return list<array<string, mixed>>
	 */
	public function destinations( string $source, array $destinations ): array {
		global $wpdb;
		$out = array();
		foreach ( array_values( array_unique( array_map( 'strval', $destinations ) ) ) as $dest ) {
			$rel       = '' === $source ? null : $this->relationships->between( $source, $dest );
			$inherited = $this->rules->effective( null, $dest );
			$current   = null === $rel ? $inherited : $this->rules->effective( $rel, $dest );
			$rows      = array();
			foreach ( self::GROUPS as $key => $def ) {
				$was    = self::value( $inherited, $def );
				$now    = self::value( $current, $def );
				$rows[] = array(
					'key'        => $key,
					'inherited'  => $was,
					'value'      => ! empty( $def['locked'] ) ? true : $now,
					'overridden' => empty( $def['locked'] ) && $was !== $now,
					'locked'     => ! empty( $def['locked'] ),
				);
			}
			$lane   = (array) $wpdb->get_row( $wpdb->prepare( "SELECT preset, batch_size, concurrency FROM %i WHERE site_id = %s",$wpdb->prefix . 'svmp_lanes', $dest ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_id key.
			$preset = (string) ( $lane['preset'] ?? get_option( 'svmp_default_preset', 'managed' ) );
			$values = Preset::values( $preset );
			$out[]  = array(
				'site_id'      => $dest,
				'relationship' => null === $rel ? null : array(
					'relationship_id'   => (string) $rel['relationship_id'],
					'status'            => (string) $rel['status'],
					'mode'              => (string) $rel['mode'],
					'local_edit_policy' => (string) $rel['local_edit_policy'],
					'incoming_fields'   => self::incoming( $rel ),
				),
				'fields'       => $rows,
				'speed'        => array(
					'preset'      => $preset,
					'batch_size'  => (int) ( $lane['batch_size'] ?? $values['batch_size'] ),
					'concurrency' => (int) ( $lane['concurrency'] ?? $values['concurrency'] ),
					'rpm_limit'   => $values['rpm_limit'],
				),
			);
		}
		return $out;
	}

	/**
	 * Set up drafts and start the dry run. Nothing reaches a store.
	 *
	 * @param array<string, mixed> $input   `{source_site, destinations: [{site_id, mode, local_edit_policy, incoming_fields, fields: {row: bool}}], products: {…}}`.
	 * @param int                  $user_id Admin.
	 * @return string Dry-run job ID.
	 * @throws \InvalidArgumentException For invalid choices.
	 */
	public function prepare( array $input, int $user_id ): string {
		$source = (string) ( $input['source_site'] ?? '' );
		$dests  = array();
		foreach ( (array) ( $input['destinations'] ?? array() ) as $d ) {
			$d    = (array) $d;
			$site = (string) ( $d['site_id'] ?? '' );
			if ( '' === $site || $site === $source ) {
				throw new \InvalidArgumentException( 'Choose destinations other than the source.' );
			}
			$dests[ $site ] = self::choices( $d );
		}
		if ( '' === $source || array() === $dests ) {
			throw new \InvalidArgumentException( 'Choose a source and at least one destination.' );
		}
		foreach ( array_merge( array( $source ), array_keys( $dests ) ) as $site ) {
			$this->connected( $site );
		}

		$products = self::selection( (array) ( $input['products'] ?? array() ) );
		foreach ( $dests as $site => $choice ) {
			$rel = $this->relationships->between( $source, $site );
			if ( null === $rel ) {
				$id = $this->ulid->prefixed( 'rel' );
				$this->relationships->create( $id, $source, $site, 'one_way', $user_id );
				$rel = $this->relationships->update( $id, $choice['settings'], 1, $user_id );
				$this->logger->audit(
					'relationship.create',
					array(
						'source_site'      => $source,
						'destination_site' => $site,
						'mode'             => $rel['mode'],
						'via'              => 'sync_wizard',
					),
					'relationship',
					$id
				);
				/** This action is documented in src/Rest/Admin/RulesController.php */
				do_action( 'svmp_relationship_saved', $id, array(), $rel, $user_id );
			} elseif ( 'draft' === $rel['status'] ) {
				$this->relationships->update( (string) $rel['relationship_id'], $choice['settings'], (int) $rel['revision'], $user_id );
			}
		}

		$plan = array(
			'destinations' => $dests,
			'products'     => $products['plan'],
		);
		return $this->jobs->create(
			'initial_sync',
			$source,
			array_keys( $dests ),
			$products['filter'],
			array(
				'dry_run'       => true,
				'link_existing' => true,
				'verify'        => false,
				'plan'          => $plan,
			),
			$user_id
		);
	}

	/**
	 * Apply the plan of a finished dry run and start the real job.
	 *
	 * @param string $dry_job_id Dry run.
	 * @param string $start      `now` or `quiet` (next quiet hours, site time).
	 * @param int    $user_id    Admin.
	 * @return array{job_id: string, number: int, start_after: string|null, already: bool}
	 * @throws \RuntimeException With code 409 when the dry run is not finished.
	 * @throws \InvalidArgumentException When the plan cannot be applied.
	 */
	public function launch( string $dry_job_id, string $start, int $user_id ): array {
		$dry = $this->job_repo->find( $dry_job_id );
		if ( null === $dry || empty( $dry['options']['dry_run'] ) || 'completed' !== $dry['state'] ) {
			throw new \RuntimeException( 'The dry run has not finished yet.', 409 );
		}
		$plan   = (array) ( $dry['options']['plan'] ?? array() );
		$source = (string) $dry['source_site'];
		foreach ( array_keys( $this->job_repo->targets( $dry_job_id ) ) as $site ) {
			$rel = $this->relationships->between( $source, (string) $site );
			if ( null === $rel ) {
				throw new \InvalidArgumentException( 'A relationship was deleted after the dry run. Run the setup again.' );
			}
			$choice = (array) ( $plan['destinations'][ $site ] ?? array() );
			$this->applySettings( $rel, (array) ( $choice['settings'] ?? array() ), $user_id );
			$this->applyRules( $rel, (string) $site, (array) ( $choice['fields'] ?? array() ), (array) ( $plan['products'] ?? array() ), $user_id );
			$rel = (array) $this->relationships->find( (string) $rel['relationship_id'] );
			if ( 'active' !== $rel['status'] ) {
				$this->relationships->setStatus( (string) $rel['relationship_id'], 'active' );
				$this->logger->audit( 'relationship.activate', array( 'via' => 'sync_wizard' ), 'relationship', (string) $rel['relationship_id'] );
				/** This action is documented in src/Rest/Admin/RulesController.php */
				do_action( 'svmp_relationship_saved', (string) $rel['relationship_id'], $rel, (array) $this->relationships->find( (string) $rel['relationship_id'] ), $user_id );
			}
		}
		$after = 'quiet' === $start ? self::nextQuietStart() : null;
		try {
			$id = $this->jobs->run( $dry_job_id, $user_id, array( 'verify' => true ) + ( null === $after ? array() : array( 'start_after' => $after ) ) );
		} catch ( \RuntimeException $e ) {
			if ( 1 === preg_match( '/job_[0-9A-HJKMNP-TV-Z]{26}/', $e->getMessage(), $m ) ) {
				// The same sync already exists. One that only waits for the quiet hours starts now
				// when that is what was asked: otherwise "Start now" would silently do nothing.
				$existing  = (array) $this->job_repo->find( $m[0] );
				$scheduled = (string) ( $existing['options']['start_after'] ?? '' );
				$promoted  = '' !== $scheduled && null === $after && $this->jobs->startNow( $m[0] );
				return array(
					'job_id'      => $m[0],
					'number'      => (int) ( $existing['id'] ?? 0 ),
					'start_after' => $promoted || '' === $scheduled ? null : $scheduled,
					'already'     => true,
					'started_now' => $promoted,
				);
			}
			throw $e;
		}
		return array(
			'job_id'      => $id,
			'number'      => (int) ( $this->job_repo->find( $id )['id'] ?? 0 ),
			'start_after' => $after,
			'already'     => false,
		);
	}

	/**
	 * Start of the next quiet hours (site time zone) as ISO 8601 UTC, or null when they are now.
	 */
	public static function nextQuietStart(): ?string {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		$h   = (int) $now->format( 'G' );
		if ( $h >= self::QUIET_FROM && $h < self::QUIET_TO ) {
			return null;
		}
		$at = $now->setTime( self::QUIET_FROM, 0 );
		if ( $at <= $now ) {
			$at = $at->modify( '+1 day' );
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', $at->getTimestamp() );
	}

	/**
	 * Relationship settings and field choices from the wizard, validated.
	 *
	 * @param array<string, mixed> $d Destination input.
	 * @return array{settings: array<string, mixed>, fields: array<string, bool>}
	 * @throws \InvalidArgumentException For unknown values.
	 */
	private static function choices( array $d ): array {
		$mode = (string) ( $d['mode'] ?? 'one_way' );
		if ( ! in_array( $mode, RelationshipRepository::MODES, true ) ) {
			throw new \InvalidArgumentException( 'mode must be one_way or two_way.' );
		}
		$settings = array( 'mode' => $mode );
		$policy   = (string) ( $d['local_edit_policy'] ?? '' );
		if ( '' !== $policy ) {
			if ( ! in_array( $policy, RelationshipRepository::LOCAL_EDIT_POLICIES, true ) ) {
				throw new \InvalidArgumentException( 'Unknown local edit policy.' );
			}
			$settings['local_edit_policy'] = $policy;
		}
		$settings['incoming_fields'] = 'two_way' === $mode ? array_values( array_unique( array_map( 'strval', (array) ( $d['incoming_fields'] ?? array() ) ) ) ) : array();
		$fields                      = array();
		foreach ( (array) ( $d['fields'] ?? array() ) as $key => $on ) {
			if ( isset( self::GROUPS[ (string) $key ] ) && empty( self::GROUPS[ (string) $key ]['locked'] ) ) {
				$fields[ (string) $key ] = (bool) $on;
			}
		}
		return array(
			'settings' => $settings,
			'fields'   => $fields,
		);
	}

	/**
	 * The product choice as a job filter (for the store's export) and as rule conditions (so day-to-day
	 * changes follow the same selection).
	 *
	 * @param array<string, mixed> $p `{types, published_only, exclude_statuses, exclude_categories: [{id, slug}], exclude_tags, exclude_brands, exclude_ids, exclude_sku}`.
	 * @return array{filter: array<string, mixed>, plan: array<string, mixed>}
	 * @throws \InvalidArgumentException For invalid values.
	 */
	public static function selection( array $p ): array {
		$types  = array_values( array_intersect( array_map( 'strval', (array) ( $p['types'] ?? self::TYPES ) ), self::TYPES ) );
		$filter = array();
		$plan   = array();
		if ( array() === $types ) {
			throw new \InvalidArgumentException( 'Choose at least one product type.' );
		}
		if ( count( $types ) < count( self::TYPES ) ) {
			$filter['types'] = $types;
			$plan['types']   = $types;
		}
		$skip    = array_values( array_intersect( array_map( 'strval', (array) ( $p['exclude_statuses'] ?? array() ) ), self::STATUSES ) );
		$allowed = ! empty( $p['published_only'] ) ? array( 'publish' ) : array_values( array_diff( self::STATUSES, $skip ) );
		if ( array() === $allowed ) {
			throw new \InvalidArgumentException( 'Every product status is excluded.' );
		}
		if ( count( $allowed ) < count( self::STATUSES ) ) {
			$filter['status'] = $allowed;
			$plan['statuses'] = $allowed;
		}
		foreach ( array(
			'exclude_categories' => 'categories',
			'exclude_tags'       => 'tags',
			'exclude_brands'     => 'brands',
		) as $key => $name ) {
			$ids   = array();
			$slugs = array();
			foreach ( (array) ( $p[ $key ] ?? array() ) as $term ) {
				$term = (array) $term;
				if ( (int) ( $term['id'] ?? 0 ) > 0 ) {
					$ids[]   = (int) $term['id'];
					$slugs[] = sanitize_title( (string) ( $term['slug'] ?? '' ) );
				}
			}
			if ( array() !== $ids ) {
				$filter[ $key ] = $ids;
				$plan[ $name ]  = array_values( array_filter( $slugs ) );
			}
		}
		$ids = CatalogSummary::idList( $p['exclude_ids'] ?? array() );
		if ( array() !== $ids ) {
			$filter['exclude_ids'] = $ids;
			$plan['ids']           = $ids;
		}
		$sku = trim( (string) ( $p['exclude_sku'] ?? '' ) );
		if ( '' !== $sku ) {
			if ( strlen( $sku ) > 64 ) {
				throw new \InvalidArgumentException( 'The SKU pattern can be at most 64 characters.' );
			}
			$filter['exclude_sku'] = $sku;
			$plan['sku']           = $sku;
		}
		return array(
			'filter' => $filter,
			'plan'   => $plan,
		);
	}

	/**
	 * A connected website, or this Hub (its own shop joins the network when needed).
	 *
	 * @param string $site Site.
	 * @throws \InvalidArgumentException When the website is not connected.
	 */
	private function connected( string $site ): void {
		if ( $site === $this->roles->siteId() ) {
			if ( ! $this->self_store->joined() ) {
				if ( ! current_user_can( Capabilities::MANAGE_CONNECTIONS ) ) {
					throw new \InvalidArgumentException( 'Ask an administrator to include this website\'s own products.' );
				}
				$this->self_store->ensure();
			}
			return;
		}
		$row = $this->sites->get( $site );
		// An offline store is still connected: what is sent to it waits until it answers.
		if ( null === $row || ! in_array( (string) $row['status'], array( 'active', 'offline' ), true ) ) {
			throw new \InvalidArgumentException( 'One of the websites is not connected any more. Reconnect it under Websites.' );
		}
	}

	/**
	 * Mode, local edit policy and fields that may come back, if they changed.
	 *
	 * @param array<string, mixed> $rel      Relationship.
	 * @param array<string, mixed> $settings Wanted settings.
	 * @param int                  $user_id  Admin.
	 */
	private function applySettings( array $rel, array $settings, int $user_id ): void {
		$changes = array();
		foreach ( $settings as $key => $value ) {
			$have = 'incoming_fields' === $key ? self::incoming( $rel ) : (string) ( $rel[ $key ] ?? '' );
			if ( $have !== $value ) {
				$changes[ $key ] = $value;
			}
		}
		if ( array() === $changes ) {
			return;
		}
		$after = $this->relationships->update( (string) $rel['relationship_id'], $changes, (int) $rel['revision'], $user_id );
		$this->logger->audit( isset( $changes['mode'] ) ? 'relationship.mode_change' : 'relationship.update', $changes + array( 'via' => 'sync_wizard' ), 'relationship', (string) $rel['relationship_id'] );
		/** This action is documented in src/Rest/Admin/RulesController.php */
		do_action( 'svmp_relationship_saved', (string) $rel['relationship_id'], $rel, $after, $user_id );
	}

	/**
	 * Save the relationship's rules: field rows that differ from the inherited rules, and the product
	 * selection. Other settings of the document are kept.
	 *
	 * @param array<string, mixed> $rel      Relationship.
	 * @param string               $dest     Destination.
	 * @param array<string, bool>  $fields   Wanted field rows.
	 * @param array<string, mixed> $products Product selection.
	 * @param int                  $user_id  Admin.
	 */
	private function applyRules( array $rel, string $dest, array $fields, array $products, int $user_id ): void {
		$id        = (string) $rel['relationship_id'];
		$current   = $this->rule_repo->active( 'relationship', $id );
		$doc       = (array) ( $current['definition'] ?? array( 'schema' => 1 ) );
		$inherited = $this->rules->effective( null, $dest );
		$next      = $doc;
		foreach ( self::GROUPS as $key => $def ) {
			if ( ! empty( $def['locked'] ) || ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$want = (bool) $fields[ $key ];
			$same = self::value( $inherited, $def ) === $want;
			if ( isset( $def['setting'] ) ) {
				unset( $next['inventory_model'] );
				if ( ! $same ) {
					$next['inventory_model'] = $want ? 'shared' : 'independent';
				}
				continue;
			}
			foreach ( (array) ( $def['fields'] ?? array() ) as $field ) {
				unset( $next['fields'][ $field ] );
				$next['exclude'] = array_values( array_diff( (array) ( $next['exclude'] ?? array() ), array( $field ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
				if ( ! $same ) {
					$next['fields'][ $field ] = array( 'sync' => $want );
				}
			}
			foreach ( (array) ( $def['groups'] ?? array() ) as $group ) {
				unset( $next['fields'][ $group ] );
				if ( ! $same ) {
					$next['fields'][ $group ] = array( 'mode' => 'images' === $group ? ( $want ? 'gallery' : 'none' ) : ( $want ? 'sync' : 'none' ) );
				}
			}
		}
		if ( empty( $next['exclude'] ) ) {
			unset( $next['exclude'] );
		}
		if ( empty( $next['fields'] ) ) {
			unset( $next['fields'] );
		}

		unset( $next['product_types'], $next['product_filter'] );
		if ( ! empty( $products['types'] ) ) {
			$next['product_types'] = array( 'include' => array_values( (array) $products['types'] ) );
		}
		$all = array();
		if ( ! empty( $products['statuses'] ) ) {
			$all[] = array(
				'attr'  => 'status',
				'op'    => 'in',
				'value' => array_values( (array) $products['statuses'] ),
			);
		}
		foreach ( array(
			'categories' => 'category',
			'tags'       => 'tag',
			'brands'     => 'brand',
		) as $key => $attr ) {
			if ( ! empty( $products[ $key ] ) ) {
				$all[] = array(
					'attr'  => $attr,
					'op'    => 'not_in',
					'value' => array_values( (array) $products[ $key ] ),
				);
			}
		}
		if ( ! empty( $products['ids'] ) ) {
			$all[] = array(
				'attr'  => 'product_id',
				'op'    => 'not_in',
				'value' => array_map( 'strval', (array) $products['ids'] ),
			);
		}
		if ( ! empty( $products['sku'] ) ) {
			$all[] = array(
				'attr'  => 'sku',
				'op'    => 'not_matches',
				'value' => (string) $products['sku'],
			);
		}
		if ( array() !== $all ) {
			$next['product_filter'] = array( 'all' => $all );
		}
		if ( $next == $doc ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same document regardless of key order.
			return;
		}
		$saved = $this->rules->save( 'relationship', $id, $next, (int) ( $current['version'] ?? 0 ), 'Sync setup wizard', $user_id );
		$this->logger->audit(
			'rules.save',
			array(
				'scope'    => 'relationship',
				'scope_id' => $id,
				'version'  => $saved['version'],
				'via'      => 'sync_wizard',
			),
			'rules',
			$saved['rule_id']
		);
		/** This action is documented in src/Rest/Admin/RulesController.php */
		do_action( 'svmp_rules_saved', $saved['rule_id'], $saved['version'], 'relationship', $id, $user_id );
	}

	/**
	 * Whether a wizard row is synced under some rules.
	 *
	 * @param EffectiveRules       $rules Rules.
	 * @param array<string, mixed> $def   Row definition.
	 */
	private static function value( EffectiveRules $rules, array $def ): bool {
		if ( isset( $def['setting'] ) ) {
			return 'independent' !== $rules->setting( 'inventory_model', 'shared' );
		}
		if ( isset( $def['groups'] ) ) {
			return 'none' !== $rules->group( (string) $def['groups'][0] )['mode'];
		}
		return false !== $rules->field( (string) $def['fields'][0] )['sync'];
	}

	/**
	 * Fields that may come back on a two-way relationship.
	 *
	 * @param array<string, mixed> $rel Relationship.
	 * @return list<string>
	 */
	private static function incoming( array $rel ): array {
		$list = json_decode( (string) ( $rel['incoming_fields'] ?? '' ), true );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}
}
