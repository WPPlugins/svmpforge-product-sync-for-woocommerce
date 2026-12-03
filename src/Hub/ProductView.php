<?php
/**
 * Products on the Hub: the list behind the Products screen, and one product's page (where it
 * is, how each copy is doing, and what happened to it).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleService;

/**
 * Read model only: every value comes from the Hub's own tables (canonical state, identity map,
 * deliveries, events, conflicts, rules). Nothing here calls a store.
 */
final class ProductView {

	/** Views of the product list. */
	public const VIEWS = array( 'all', 'attention', 'conflicts', 'modified' );

	/** Delivery states that are still on their way. */
	private const OPEN = array( 'pending', 'processing', 'paused', 'conflict', 'awaiting_approval' );

	/** Delivery states that need attention. */
	private const FAILING = array( 'retry_scheduled', 'needs_admin', 'held' );

	/** Most products a filtered view considers. */
	private const VIEW_MAX = 5000;

	/**
	 * Constructor.
	 *
	 * @param ProductStateRepository $states        Canonical state.
	 * @param IdentityMap            $map           Copies.
	 * @param SiteRegistry           $sites         Stores.
	 * @param RelationshipRepository $relationships Who sends to whom.
	 * @param RuleService            $rules         Effective rules.
	 * @param RuleRepository         $rule_repo     Rule documents.
	 */
	public function __construct(
		private readonly ProductStateRepository $states,
		private readonly IdentityMap $map,
		private readonly SiteRegistry $sites,
		private readonly RelationshipRepository $relationships,
		private readonly RuleService $rules,
		private readonly RuleRepository $rule_repo
	) {
	}

	/**
	 * One page of products, newest change first.
	 *
	 * @param string $q        Name, SKU or GPID.
	 * @param string $view     One of VIEWS.
	 * @param string $site     Only products from this source store ('' for all).
	 * @param int    $page     Page (1-based).
	 * @param int    $per_page Rows per page.
	 * @return array<string, mixed>
	 */
	public function page( string $q, string $view, string $site, int $page, int $per_page ): array {
		global $wpdb;
		$p      = $wpdb->prefix;
		$sets   = array(
			'conflicts' => $this->withConflicts(),
			'modified'  => $this->withModifiedCopies(),
		);
		$sets  += array( 'attention' => array_values( array_unique( array_merge( $sets['conflicts'], $this->withProblems() ) ) ) );
		$counts = array( 'all' => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE parent_gpid = ''" ,$p . 'svmp_product_state')) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		foreach ( $sets as $key => $gpids ) {
			$counts[ $key ] = count( $gpids );
		}

		$where = array( "parent_gpid = ''" );
		$args  = array();
		$q     = trim( $q );
		if ( '' !== $q ) {
			if ( 1 === preg_match( '/^gp_[0-9a-z]{26}$/i', $q ) ) {
				$where[] = 'gpid = %s';
				$args[]  = 'gp_' . strtoupper( substr( $q, 3 ) );
			} else {
				$where[] = '(title LIKE %s OR sku LIKE %s)';
				$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
				$args[]  = $wpdb->esc_like( $q ) . '%';
			}
		}
		if ( '' !== $site ) {
			$where[] = 'source_site = %s';
			$args[]  = $site;
		}
		if ( isset( $sets[ $view ] ) ) {
			if ( array() === $sets[ $view ] ) {
				$where[] = '1 = 0';
			} else {
				$where[] = 'gpid IN (' . implode( ',', array_fill( 0, count( $sets[ $view ] ), '%s' ) ) . ')';
				$args    = array_merge( $args, $sets[ $view ] );
			}
		}
		$sql   = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $sql, array_merge( array( $p . 'svmp_product_state' ), $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; WHERE placeholders built above.
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page  = min( max( 1, $page ), $pages );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, source_site, product_type, title, sku, version, updated_at FROM %i WHERE " . $sql . " ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",array_merge( array( $p . 'svmp_product_state' ), array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) )), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Plugin table; clauses built above.

		$summaries = $this->summaries( array_column( $rows, 'gpid' ) );
		$names     = $this->names();
		$items     = array();
		foreach ( $rows as $r ) {
			$gpid    = (string) $r['gpid'];
			$items[] = array(
				'gid'         => $gpid,
				'name'        => '' === (string) $r['title'] ? $gpid : (string) $r['title'],
				'sku'         => (string) $r['sku'],
				'type'        => (string) $r['product_type'],
				'source_site' => (string) $r['source_site'],
				'source_name' => $names[ (string) $r['source_site'] ] ?? (string) $r['source_site'],
				'version'     => (int) $r['version'],
				'updated_at'  => self::iso( (string) $r['updated_at'] ),
			) + ( $summaries[ $gpid ] ?? self::emptySummary() );
		}
		return array(
			'items'    => $items,
			'counts'   => $counts,
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
			'per_page' => $per_page,
		);
	}

	/**
	 * How the copies of these products are doing, per product.
	 *
	 * @param string[] $gpids Products.
	 * @return array<string, array<string, mixed>>
	 */
	public function summaries( array $gpids ): array {
		global $wpdb;
		$gpids = array_values( array_unique( array_filter( array_map( 'strval', $gpids ) ) ) );
		if ( array() === $gpids ) {
			return array();
		}
		$p     = $wpdb->prefix;
		$marks = implode( ',', array_fill( 0, count( $gpids ), '%s' ) );
		$out   = array();
		foreach ( $gpids as $g ) {
			$out[ $g ] = self::emptySummary();
		}
		$versions = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, version FROM %i WHERE gpid IN (" . $marks . ")",array_merge( array( $p . 'svmp_product_state' ), $gpids )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
			$versions[ (string) $r['gpid'] ] = (int) $r['version'];
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, site_id, copy_state, drift, applied_version FROM %i WHERE role = 'copy' AND kind = 'product' AND gpid IN (" . $marks . ")",array_merge( array( $p . 'svmp_map' ), $gpids )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, gpid_site index; placeholders built above.
			$g     = (string) $r['gpid'];
			$state = (string) $r['copy_state'];
			if ( 'detached' === $state ) {
				continue;
			}
			++$out[ $g ]['copies'];
			if ( (int) $r['drift'] || in_array( $state, array( 'modified', 'drift' ), true ) ) {
				++$out[ $g ]['modified'];
			} elseif ( 'missing' === $state ) {
				++$out[ $g ]['missing'];
			} elseif ( (int) $r['applied_version'] < ( $versions[ $g ] ?? 0 ) ) {
				++$out[ $g ]['behind'];
			} else {
				++$out[ $g ]['in_sync'];
			}
		}
		$states = array_merge( self::OPEN, self::FAILING );
		$smarks = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$seen   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ordering_gpid, site_id, status FROM %i WHERE ordering_gpid IN (" . $marks . ") AND status IN (" . $smarks . ") ORDER BY id DESC",array_merge( array( $p . 'svmp_deliveries' ), array_merge( $gpids, $states ) )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
			$g   = (string) $r['ordering_gpid'];
			$key = $g . '|' . $r['site_id'];
			if ( isset( $seen[ $key ] ) || ! isset( $out[ $g ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( 'retry_scheduled' === $r['status'] ) {
				$out[ $g ]['retrying'][] = (string) $r['site_id'];
			} elseif ( in_array( $r['status'], self::FAILING, true ) ) {
				$out[ $g ]['failing'][] = (string) $r['site_id'];
			} else {
				$out[ $g ]['pending'][] = (string) $r['site_id'];
			}
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT COALESCE(NULLIF(v.parent_gpid, ''), c.gpid) g, COUNT(*) n FROM %i c LEFT JOIN %i v ON v.gpid = c.gpid WHERE c.status = 'open' AND (c.gpid IN (" . $marks . ") OR v.parent_gpid IN (" . $marks . ")) GROUP BY g",array_merge( array( $p . 'svmp_conflicts', $p . 'svmp_product_state' ), array_merge( $gpids, $gpids ) )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; placeholders built above.
			if ( isset( $out[ (string) $r['g'] ] ) ) {
				$out[ (string) $r['g'] ]['conflicts'] = (int) $r['n'];
			}
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT parent_gpid, COUNT(*) n FROM %i WHERE parent_gpid IN (" . $marks . ") GROUP BY parent_gpid",array_merge( array( $p . 'svmp_product_state' ), $gpids )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, parent index; placeholders built above.
			$out[ (string) $r['parent_gpid'] ]['variations'] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * One product's page, or null when the Hub does not know it.
	 *
	 * @param string $gpid Product.
	 * @return array<string, mixed>|null
	 */
	public function product( string $gpid ): ?array {
		global $wpdb;
		$state = $this->states->get( $gpid );
		if ( null === $state || '' !== $state['parent_gpid'] ) {
			return null;
		}
		$p      = $wpdb->prefix;
		$meta   = (array) $wpdb->get_row( $wpdb->prepare( "SELECT title, sku, updated_at FROM %i WHERE gpid = %s",$p . 'svmp_product_state', $gpid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, unique gpid.
		$fields = $state['fields'];
		$source = $this->map->source( $gpid );
		$sid    = $state['source_site'];
		$site   = $this->sites->get( $sid );
		$names  = $this->names();

		$variations = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT gpid FROM %i WHERE parent_gpid = %s ORDER BY id LIMIT 200",$p . 'svmp_product_state', $gpid ) ) as $gvid ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, parent index.
			$v = $this->states->get( (string) $gvid );
			if ( null !== $v ) {
				$variations[] = $v;
			}
		}
		$prices = array();
		foreach ( array_merge( array( $fields ), array_column( $variations, 'fields' ) ) as $f ) {
			if ( isset( $f['regular_price'] ) && '' !== (string) $f['regular_price'] ) {
				$prices[] = (float) $f['regular_price'];
			}
		}
		$image   = is_array( $fields['image'] ?? null ) ? $fields['image'] : null;
		$gallery = count( (array) ( $fields['gallery'] ?? array() ) );
		$local   = (int) ( $source['local_id'] ?? 0 );

		$destinations = $this->destinations( $gpid, $state, $local, $names );
		$summary      = array(
			'destinations' => count( $destinations ),
			'excluded'     => 0,
		);
		foreach ( $destinations as $d ) {
			$summary[ $d['key'] ] = ( $summary[ $d['key'] ] ?? 0 ) + 1;
			if ( in_array( $d['key'], array( 'excluded', 'unlinked', 'inactive' ), true ) ) {
				++$summary['excluded'];
			}
		}

		return array(
			'gid'            => $gpid,
			'name'           => '' === (string) ( $meta['title'] ?? '' ) ? (string) ( $fields['name'] ?? $gpid ) : (string) $meta['title'],
			'sku'            => (string) ( $meta['sku'] ?? '' ),
			'type'           => $state['product_type'],
			'status'         => (string) ( $fields['status'] ?? '' ),
			'version'        => $state['version'],
			'updated_at'     => self::iso( (string) ( $meta['updated_at'] ?? '' ) ),
			'variations'     => count( $variations ),
			'image'          => null === $image ? '' : (string) ( $image['src'] ?? '' ),
			'images'         => ( null === $image ? 0 : 1 ) + $gallery,
			'gallery'        => $gallery,
			'price'          => array() === $prices ? null : array( min( $prices ), max( $prices ) ),
			'excluded_here'  => ! empty( $fields['svmp_rules']['excluded'] ),
			'source'         => array(
				'site_id'  => $sid,
				'name'     => $names[ $sid ] ?? $sid,
				'host'     => (string) ( $site['host'] ?? '' ),
				'local_id' => $local,
				'edit_url' => $this->editUrl( $sid, $local ),
				'is_self'  => ! empty( $site['is_self'] ),
			),
			'destinations'   => $destinations,
			'summary'        => $summary,
			'variation_rows' => $this->variationRows( $variations, $destinations ),
			'timeline'       => $this->timeline( $gpid, $names ),
			'conflicts'      => $this->conflicts( $gpid, array_column( $variations, 'gpid' ) ),
		);
	}

	/**
	 * Every store the product's source sends to, with how its copy is doing.
	 *
	 * @param string                $gpid  Product.
	 * @param array<string, mixed>  $state Canonical state.
	 * @param int                   $local Product ID on the source.
	 * @param array<string, string> $names Store names.
	 * @return list<array<string, mixed>>
	 */
	public function destinations( string $gpid, array $state, int $local, array $names ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$facts = $this->rules->facts( $state['fields'], $state['product_type'], $state['source_site'], $local );
		$prod  = is_array( $state['fields']['svmp_rules'] ?? null ) ? $state['fields']['svmp_rules'] : null;
		$out   = array();
		foreach ( $this->relationships->all() as $rel ) {
			if ( (string) $rel['source_site'] !== $state['source_site'] ) {
				continue;
			}
			$site     = (string) $rel['destination_site'];
			$row      = $this->map->row( $gpid, $site );
			$failing  = (array) $wpdb->get_row( $wpdb->prepare( "SELECT delivery_id, status, attempts, max_attempts, next_attempt_at, last_error_code, last_error_message, last_http_status, updated_at FROM %i WHERE ordering_gpid = %s AND site_id = %s AND status IN ('retry_scheduled','needs_admin','held') ORDER BY id DESC LIMIT 1",$p . 'svmp_deliveries', $gpid, $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
			$open     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ordering_gpid = %s AND site_id = %s AND status IN ('pending','processing','paused','conflict','awaiting_approval')",$p . 'svmp_deliveries', $gpid, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
			$rules    = $this->rules->effective( $rel, $site, $prod );
			$elig     = $rules->eligibility( $facts );
			$doc      = $this->rule_repo->active( 'relationship', (string) $rel['relationship_id'] );
			$modified = self::list( $row['modified_fields'] ?? '' );
			$drift    = self::list( $row['drift_fields'] ?? '' );
			$entry    = array(
				'site_id'         => $site,
				'name'            => $names[ $site ] ?? $site,
				'relationship_id' => (string) $rel['relationship_id'],
				'rel_status'      => (string) $rel['status'],
				'rel_mode'        => (string) $rel['mode'],
				'local_id'        => null === $row ? 0 : (int) $row['local_id'],
				'copy_state'      => null === $row ? '' : (string) $row['copy_state'],
				'applied_version' => null === $row ? 0 : (int) $row['applied_version'],
				'last_synced_at'  => null === $row ? null : self::iso( (string) ( $row['last_synced_at'] ?? '' ) ),
				'modified_fields' => $modified,
				'drift_fields'    => $drift,
				'rule_set'        => null === $doc ? null : (int) $doc['version'],
				'excluded_by'     => $elig['eligible'] ? null : (string) $elig['excluded_by'],
				'failure'         => array() === $failing ? null : array(
					'delivery_id'  => (string) $failing['delivery_id'],
					'status'       => (string) $failing['status'],
					'code'         => (string) $failing['last_error_code'],
					'message'      => (string) $failing['last_error_message'],
					'http_status'  => (int) $failing['last_http_status'],
					'attempts'     => (int) $failing['attempts'],
					'max_attempts' => (int) $failing['max_attempts'],
					'next_at'      => self::iso( (string) ( $failing['next_attempt_at'] ?? '' ) ),
				),
				'open'            => $open,
			);
			$out[]    = $entry + self::classify( $entry, $state['version'] );
		}
		usort( $out, static fn ( array $a, array $b ): int => strcmp( (string) $a['name'], (string) $b['name'] ) );
		return $out;
	}

	/**
	 * Status of one copy, in the order an admin needs to act: a key and its chip class.
	 *
	 * @param array<string, mixed> $d       Destination.
	 * @param int                  $version Source version.
	 * @return array{key: string, cls: string}
	 */
	private static function classify( array $d, int $version ): array {
		$f   = $d['failure'];
		$key = match ( true ) {
			null !== $d['excluded_by']                                 => 'excluded',
			'detached' === $d['copy_state']                           => 'unlinked',
			null !== $f && 'held' === $f['status']                    => 'held',
			null !== $f && 'needs_admin' === $f['status']             => 'needs_admin',
			null !== $f                                               => 'retrying',
			'paused' === $d['rel_status']                             => 'paused',
			'active' !== $d['rel_status']                             => 'inactive',
			$d['open'] > 0 && 0 === $d['local_id']                    => 'creating',
			$d['open'] > 0                                            => 'queued',
			0 === $d['local_id']                                      => 'not_sent',
			'missing' === $d['copy_state']                            => 'missing',
			array() !== $d['drift_fields'] || 'drift' === $d['copy_state'] => 'drift',
			'modified' === $d['copy_state']                           => 'modified',
			$d['applied_version'] < $version                          => 'behind',
			default                                                   => 'in_sync',
		};
		$cls = array(
			'excluded'    => 'excl',
			'unlinked'    => 'excl',
			'held'        => 'dead',
			'needs_admin' => 'dead',
			'retrying'    => 'pend',
			'paused'      => 'pend',
			'inactive'    => 'excl',
			'creating'    => 'pend',
			'queued'      => 'pend',
			'not_sent'    => 'pend',
			'missing'     => 'fail',
			'drift'       => 'mod',
			'modified'    => 'mod',
			'behind'      => 'pend',
			'in_sync'     => 'ok',
		);
		return array(
			'key' => $key,
			'cls' => $cls[ $key ],
		);
	}

	/**
	 * Variations with their copy on each store.
	 *
	 * @param list<array<string, mixed>> $variations   Variation states.
	 * @param list<array<string, mixed>> $destinations Destinations.
	 * @return list<array<string, mixed>>
	 */
	private function variationRows( array $variations, array $destinations ): array {
		global $wpdb;
		$rows = array();
		foreach ( $variations as $v ) {
			$gvid  = (string) $v['gpid'];
			$f     = $v['fields'];
			$attrs = array();
			foreach ( (array) ( $f['attributes'] ?? array() ) as $value ) {
				$attrs[] = is_array( $value ) ? (string) ( $value['name'] ?? $value['slug'] ?? '' ) : ucfirst( str_replace( '-', ' ', (string) $value ) );
			}
			$cells = array();
			foreach ( $destinations as $d ) {
				if ( in_array( $d['key'], array( 'excluded', 'unlinked', 'inactive' ), true ) ) {
					$cells[ $d['site_id'] ] = array(
						'cls' => 'excl',
						'key' => 'excluded',
					);
					continue;
				}
				$row = $this->map->row( $gvid, (string) $d['site_id'] );
				if ( null !== $row && (int) $row['local_id'] > 0 ) {
					$cells[ $d['site_id'] ] = array(
						'cls'      => 'missing' === $row['copy_state'] ? 'fail' : ( (int) $row['drift'] ? 'mod' : 'ok' ),
						'key'      => 'copy',
						'local_id' => (int) $row['local_id'],
					);
					continue;
				}
				$status                 = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM %i WHERE gpid = %s AND site_id = %s ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $gvid, (string) $d['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
				$cells[ $d['site_id'] ] = in_array( $status, self::FAILING, true ) ? array(
					'cls' => 'retry_scheduled' === $status ? 'pend' : 'dead',
					'key' => 'retry_scheduled' === $status ? 'retrying' : 'failed',
				) : array(
					'cls' => 'pend',
					'key' => '' === $status ? 'not_sent' : 'queued',
				);
			}
			$rows[] = array(
				'gid'           => $gvid,
				'name'          => array() === $attrs ? $gvid : implode( ', ', $attrs ),
				'sku'           => (string) ( $f['sku'] ?? '' ),
				'regular_price' => (string) ( $f['regular_price'] ?? '' ),
				'cells'         => $cells,
			);
		}
		return $rows;
	}

	/**
	 * What happened to the product, oldest first: changes on the source, and each delivery's
	 * outcome on each store. Entries are facts; the screen words them.
	 *
	 * @param string                $gpid  Product.
	 * @param array<string, string> $names Store names.
	 * @return list<array<string, mixed>>
	 */
	private function timeline( string $gpid, array $names ): array {
		global $wpdb;
		$p   = $wpdb->prefix;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT type, origin, emitting_site, version, received_at, changed_fields, stock_delta, stock_set, deliveries_total FROM %i WHERE gpid = %s ORDER BY id DESC LIMIT 25",$p . 'svmp_events', $gpid ), ARRAY_A ) as $e ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid index.
			$out[] = array(
				'at'          => self::iso( (string) $e['received_at'] ),
				'kind'        => 'reconcile' === $e['origin'] ? 'repair' : str_replace( 'product.', '', (string) $e['type'] ),
				'store'       => $names[ (string) $e['emitting_site'] ] ?? (string) $e['emitting_site'],
				'version'     => (int) $e['version'],
				'fields'      => self::list( $e['changed_fields'] ?? '' ),
				'stock_set'   => null === $e['stock_set'] ? null : (int) $e['stock_set'],
				'stock_delta' => (int) $e['stock_delta'],
				'deliveries'  => (int) $e['deliveries_total'],
				'tone'        => 'info',
			);
		}
		$tones = array(
			'succeeded'       => 'ok',
			'partial'         => 'warn',
			'excluded'        => 'muted',
			'retry_scheduled' => 'warn',
			'needs_admin'     => 'bad',
			'held'            => 'bad',
		);
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, type, status, version, result_local_id, last_error_code, last_http_status, attempts, completed_at, updated_at FROM %i WHERE gpid = %s AND stock_seq = 0 AND status IN ('succeeded','partial','excluded','retry_scheduled','needs_admin','held') ORDER BY id DESC LIMIT 40",$p . 'svmp_deliveries', $gpid ), ARRAY_A ) as $d ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
			$out[] = array(
				'at'       => self::iso( (string) ( $d['completed_at'] ?? '' ) ) ?? self::iso( (string) $d['updated_at'] ),
				'kind'     => 'delivery',
				'status'   => (string) $d['status'],
				'created'  => 'product.created' === $d['type'] && (int) $d['result_local_id'] > 0,
				'store'    => $names[ (string) $d['site_id'] ] ?? (string) $d['site_id'],
				'version'  => (int) $d['version'],
				'local_id' => (int) $d['result_local_id'],
				'why'      => trim( ( (int) $d['last_http_status'] > 0 ? (int) $d['last_http_status'] . ' ' : '' ) . (string) $d['last_error_code'] ),
				'attempts' => (int) $d['attempts'],
				'tone'     => $tones[ (string) $d['status'] ] ?? 'info',
			);
		}
		usort( $out, static fn ( array $a, array $b ): int => strcmp( (string) $a['at'], (string) $b['at'] ) );
		return array_slice( $out, -30 );
	}

	/**
	 * Open conflicts of the product and its variations.
	 *
	 * @param string   $gpid  Product.
	 * @param string[] $gvids Variations.
	 * @return list<array<string, mixed>>
	 */
	private function conflicts( string $gpid, array $gvids ): array {
		global $wpdb;
		$ids   = array_merge( array( $gpid ), $gvids );
		$marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'open' AND gpid IN (" . $marks . ") ORDER BY id LIMIT 50",array_merge( array( $wpdb->prefix . 'svmp_conflicts' ), $ids )), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
			$out[] = array(
				'conflict_id' => (string) $c['conflict_id'],
				'gid'         => (string) $c['gpid'],
				'field'       => (string) $c['field'],
				'policy'      => (string) $c['policy'],
				'source'      => array(
					'site_id' => (string) $c['site_a'],
					'value'   => json_decode( (string) $c['value_a'], true ),
					'version' => (int) $c['version_a'],
				),
				'copy'        => array(
					'site_id' => (string) $c['site_b'],
					'value'   => json_decode( (string) $c['value_b'], true ),
				),
				'detected_at' => self::iso( (string) $c['created_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Products with an open conflict (on the product or a variation).
	 *
	 * @return list<string>
	 */
	private function withConflicts(): array {
		global $wpdb;
		$p = $wpdb->prefix;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT COALESCE(NULLIF(v.parent_gpid, ''), c.gpid) FROM %i c LEFT JOIN %i v ON v.gpid = c.gpid WHERE c.status = 'open' LIMIT %d",$p . 'svmp_conflicts',$p . 'svmp_product_state', self::VIEW_MAX ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables.
	}

	/**
	 * Products with a copy edited on its store.
	 *
	 * @return list<string>
	 */
	private function withModifiedCopies(): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT gpid FROM %i WHERE role = 'copy' AND kind = 'product' AND (copy_state IN ('modified','drift') OR drift = 1) LIMIT %d",$wpdb->prefix . 'svmp_map', self::VIEW_MAX ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_state index.
	}

	/**
	 * Products with a failing delivery, a drifted copy or a missing copy.
	 *
	 * @return list<string>
	 */
	private function withProblems(): array {
		global $wpdb;
		$p      = $wpdb->prefix;
		$failed = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ordering_gpid FROM %i WHERE status IN ('retry_scheduled','needs_admin','held') AND ordering_gpid LIKE %s LIMIT %d",$p . 'svmp_deliveries', 'gp\\_%', self::VIEW_MAX ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, status index.
		$copies = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT gpid FROM %i WHERE role = 'copy' AND kind = 'product' AND (drift = 1 OR copy_state = 'missing') LIMIT %d",$p . 'svmp_map', self::VIEW_MAX ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, site_state index.
		return array_values( array_unique( array_map( 'strval', array_merge( $failed, $copies ) ) ) );
	}

	/**
	 * A product's edit screen on a store ('' when unknown).
	 *
	 * @param string $site_id  Store.
	 * @param int    $local_id Product ID on the store.
	 */
	public function editUrl( string $site_id, int $local_id ): string {
		$url = rtrim( (string) ( $this->sites->get( $site_id )['url'] ?? '' ), '/' );
		return '' === $url || 0 === $local_id ? '' : $url . '/wp-admin/post.php?post=' . $local_id . '&action=edit';
	}

	/**
	 * Store names by site ID (the Hub's own shop under its own name).
	 *
	 * @return array<string, string>
	 */
	public function names(): array {
		$out = array();
		foreach ( $this->sites->all() as $s ) {
			$out[ (string) $s['site_id'] ] = '' !== (string) $s['name'] ? (string) $s['name'] : (string) $s['host'];
		}
		return $out;
	}

	/**
	 * A summary with nothing in it.
	 *
	 * @return array<string, mixed>
	 */
	private static function emptySummary(): array {
		return array(
			'copies'     => 0,
			'in_sync'    => 0,
			'modified'   => 0,
			'missing'    => 0,
			'behind'     => 0,
			'retrying'   => array(),
			'failing'    => array(),
			'pending'    => array(),
			'conflicts'  => 0,
			'variations' => 0,
		);
	}

	/**
	 * A JSON list column as a list of strings.
	 *
	 * @param mixed $json Column value.
	 * @return list<string>
	 */
	private static function list( mixed $json ): array {
		$v = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $v ) ? array_values( array_map( 'strval', $v ) ) : array();
	}

	/**
	 * A UTC datetime column as ISO 8601, or null.
	 *
	 * @param string $value Column value.
	 */
	private static function iso( string $value ): ?string {
		return '' === $value || str_starts_with( $value, '0000' ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $value . ' UTC' ) );
	}
}
