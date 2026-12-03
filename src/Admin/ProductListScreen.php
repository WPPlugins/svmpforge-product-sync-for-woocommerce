<?php
/**
 * The store's WooCommerce Products list: the Product Sync column, the sync status filter, row
 * and bulk actions, and the attention notice (design mockup Products.dc.html).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Node\NetworkStatus;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Query;

/**
 * Standard list-table hooks only. The column shows what this store knows at once; the browser
 * then asks the Hub (through this store) how each product is doing on the network.
 */
final class ProductListScreen {

	/** Sync status filter values. */
	public const FILTERS = array( 'src', 'cpy', 'mod', 'issue', 'excl' );

	/**
	 * Constructor.
	 *
	 * @param RoleManager   $roles   Role.
	 * @param NetworkStatus $network The Hub's view of this store's products.
	 */
	public function __construct( private readonly RoleManager $roles, private readonly NetworkStatus $network ) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_filter( 'manage_edit-product_columns', array( $this, 'column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( $this, 'renderColumn' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'filter' ), 20 );
		add_action( 'pre_get_posts', array( $this, 'applyFilter' ) );
		add_filter( 'post_row_actions', array( $this, 'rowActions' ), 20, 2 );
		add_filter( 'bulk_actions-edit-product', array( $this, 'bulkActions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handleBulk' ), 10, 3 );
		add_action( 'admin_post_svmp_resync', array( $this, 'resyncOne' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Whether the current screen is the Products list.
	 */
	private static function onList(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && 'edit-product' === $screen->id;
	}

	/**
	 * Add the "Product Sync" column before the date.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function column( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$out['svmp_sync'] = __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['svmp_sync'] ) ) {
			$out['svmp_sync'] = __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Render the column from this store's own data; the browser adds the Hub's view.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product ID.
	 */
	public function renderColumn( string $column, int $post_id ): void {
		if ( 'svmp_sync' !== $column ) {
			return;
		}
		$state = self::state( $post_id );
		printf(
			'<span class="svmp-st %1$s" data-svmp-sync="%2$d" data-svmp-role="%3$s">%4$s</span><div class="svmp-st-detail" data-svmp-detail="%2$d">%5$s</div>',
			esc_attr( $state['cls'] ),
			(int) $post_id,
			esc_attr( $state['role'] ),
			esc_html( $state['label'] ),
			esc_html( $state['detail'] )
		);
	}

	/**
	 * Sync state of a product on this store, from local data only (no HTTP).
	 *
	 * @param int $post_id Product ID.
	 * @return array{role: string, cls: string, label: string, detail: string, gpid: string, excluded: bool}
	 */
	public static function state( int $post_id ): array {
		$role     = (string) get_post_meta( $post_id, DurableCapture::META_ROLE, true );
		$gpid     = (string) get_post_meta( $post_id, DurableCapture::META_GPID, true );
		$rules    = json_decode( (string) get_post_meta( $post_id, SnapshotBuilder::META_PRODUCT_RULES, true ), true );
		$excluded = is_array( $rules ) && ! empty( $rules['excluded'] );
		$base     = array(
			'role'     => '' === $role ? 'none' : $role,
			'gpid'     => $gpid,
			'excluded' => $excluded,
		);
		if ( 'copy' === $role ) {
			$modified = array_keys( CopyEdits::modified( $post_id ) );
			return $base + ( array() === $modified ? array(
				'cls'    => 'ok',
				'label'  => __( 'Received · in sync', 'svmpforge-product-sync-for-woocommerce' ),
				'detail' => '',
			) : array(
				'cls'    => 'mod',
				'label'  => __( 'Received · modified here', 'svmpforge-product-sync-for-woocommerce' ),
				/* translators: %s: field names. */
				'detail' => sprintf( __( '%s edited locally', 'svmpforge-product-sync-for-woocommerce' ), self::fieldList( $modified ) ),
			) );
		}
		if ( 'detached' === $role ) {
			return $base + array(
				'cls'    => 'excl',
				'label'  => __( 'Unlinked', 'svmpforge-product-sync-for-woocommerce' ),
				'detail' => __( 'No longer receives updates', 'svmpforge-product-sync-for-woocommerce' ),
			);
		}
		if ( $excluded ) {
			return $base + array(
				'cls'    => 'excl',
				'label'  => __( 'Not synced', 'svmpforge-product-sync-for-woocommerce' ),
				'detail' => __( 'Product setting: Don’t sync this product', 'svmpforge-product-sync-for-woocommerce' ),
			);
		}
		if ( 'too_large' === (string) get_post_meta( $post_id, DurableCapture::META_EXCLUDE, true ) ) {
			return $base + array(
				'cls'    => 'excl',
				'label'  => __( 'Not synced', 'svmpforge-product-sync-for-woocommerce' ),
				'detail' => __( 'Too large to sync', 'svmpforge-product-sync-for-woocommerce' ),
			);
		}
		if ( 'source' === $role ) {
			$dirty = '' !== (string) get_post_meta( $post_id, DurableCapture::META_DIRTY, true );
			return $base + array(
				'cls'    => $dirty ? 'pend' : 'ok',
				'label'  => $dirty ? __( 'Primary · sending', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Primary', 'svmpforge-product-sync-for-woocommerce' ),
				'detail' => $dirty ? __( 'A change is on its way to the Hub', 'svmpforge-product-sync-for-woocommerce' ) : '',
			);
		}
		return $base + array(
			'cls'    => 'excl',
			'label'  => __( 'Not synced yet', 'svmpforge-product-sync-for-woocommerce' ),
			'detail' => '',
		);
	}

	/**
	 * Up to three field names for people, for example "Regular price, sale price".
	 *
	 * @param string[] $fields  Field keys.
	 * @param bool     $capital Start with a capital letter.
	 */
	public static function fieldList( array $fields, bool $capital = true ): string {
		$names = FieldLabels::labels( $fields );
		$list  = implode( ', ', array_slice( $names, 0, 3 ) ) . ( count( $names ) > 3 ? '…' : '' );
		return $capital ? ucfirst( $list ) : $list;
	}

	/**
	 * The sync status filter above the list.
	 *
	 * @param string $post_type Post type of the list.
	 */
	public function filter( string $post_type ): void {
		if ( 'product' !== $post_type ) {
			return;
		}
		$current = isset( $_GET['svmp_sync'] ) ? sanitize_key( wp_unslash( $_GET['svmp_sync'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter.
		$options = array(
			''      => __( 'All sync statuses', 'svmpforge-product-sync-for-woocommerce' ),
			'src'   => __( 'Primary on this store', 'svmpforge-product-sync-for-woocommerce' ),
			'cpy'   => __( 'Received from other stores', 'svmpforge-product-sync-for-woocommerce' ),
			'mod'   => __( 'Modified copies', 'svmpforge-product-sync-for-woocommerce' ),
			'issue' => __( 'Sync problems', 'svmpforge-product-sync-for-woocommerce' ),
			'excl'  => __( 'Not synced (excluded)', 'svmpforge-product-sync-for-woocommerce' ),
		);
		echo '<label class="screen-reader-text" for="svmp-sync-filter">' . esc_html__( 'Filter by sync status', 'svmpforge-product-sync-for-woocommerce' ) . '</label><select name="svmp_sync" id="svmp-sync-filter">';
		foreach ( $options as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Apply the sync status filter to the Products list query.
	 *
	 * @param WP_Query $query Query.
	 */
	public function applyFilter( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return;
		}
		$filter = isset( $_GET['svmp_sync'] ) ? sanitize_key( wp_unslash( $_GET['svmp_sync'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter.
		if ( ! in_array( $filter, self::FILTERS, true ) ) {
			return;
		}
		$meta = (array) $query->get( 'meta_query' );
		switch ( $filter ) {
			case 'src':
			case 'cpy':
				$meta[] = array(
					'key'   => DurableCapture::META_ROLE,
					'value' => 'src' === $filter ? 'source' : 'copy',
				);
				break;
			case 'mod':
				$meta[] = array(
					'key'     => CopyEdits::META_MODIFIED,
					'value'   => array( '', '[]', '{}' ),
					'compare' => 'NOT IN',
				);
				break;
			case 'excl':
				$meta[] = array(
					'relation' => 'OR',
					array(
						'key'     => SnapshotBuilder::META_PRODUCT_RULES,
						'value'   => '"excluded":true',
						'compare' => 'LIKE',
					),
					array(
						'key'   => DurableCapture::META_EXCLUDE,
						'value' => 'too_large',
					),
					array(
						'key'   => DurableCapture::META_ROLE,
						'value' => 'detached',
					),
				);
				break;
			default:
				$ids = self::localIds( (array) ( $this->network->attention()['gpids'] ?? array() ) );
				$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
		}
		$query->set( 'meta_query', $meta );
	}

	/**
	 * Local product IDs of GPIDs.
	 *
	 * @param string[] $gpids Products.
	 * @return list<int>
	 */
	public static function localIds( array $gpids ): array {
		global $wpdb;
		$gpids = array_values( array_filter( array_map( 'strval', $gpids ), static fn ( string $g ): bool => 1 === preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $g ) ) );
		if ( array() === $gpids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $gpids ), '%s' ) );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = %s AND meta_value IN (" . $marks . ")",array_merge( array( $wpdb->postmeta ), array_merge( array( DurableCapture::META_GPID ), $gpids ) )) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above.
	}

	/**
	 * "Resync" and "Sync details" under a product's name.
	 *
	 * @param array<string, string> $actions Actions.
	 * @param \WP_Post              $post    Post.
	 * @return array<string, string>
	 */
	public function rowActions( array $actions, $post ): array {
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type || ! $this->network->connected() ) {
			return $actions;
		}
		$gpid = (string) get_post_meta( $post->ID, DurableCapture::META_GPID, true );
		if ( '' === $gpid || 'detached' === (string) get_post_meta( $post->ID, DurableCapture::META_ROLE, true ) ) {
			return $actions;
		}
		if ( current_user_can( Capabilities::OPERATE ) ) {
			$url                    = wp_nonce_url( admin_url( 'admin-post.php?action=svmp_resync&post=' . $post->ID ), 'svmp_resync_' . $post->ID );
			$actions['svmp_resync'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Resync', 'svmpforge-product-sync-for-woocommerce' ) . '</a>';
		}
		$hub = $this->network->hubUrl( $gpid );
		if ( '' !== $hub ) {
			$actions['svmp_details'] = '<a href="' . esc_url( $hub ) . '" target="_blank" rel="noopener">' . esc_html__( 'Sync details', 'svmpforge-product-sync-for-woocommerce' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * The plugin's bulk actions.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public function bulkActions( array $actions ): array {
		if ( ! current_user_can( Capabilities::OPERATE ) || ! $this->roles->role()->isNode() ) {
			return $actions;
		}
		return $actions + array(
			'svmp_resync'  => __( 'Product Sync: Resync now', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_exclude' => __( 'Product Sync: Don’t sync', 'svmpforge-product-sync-for-woocommerce' ),
			'svmp_include' => __( 'Product Sync: Sync again', 'svmpforge-product-sync-for-woocommerce' ),
		);
	}

	/**
	 * Run a bulk action.
	 *
	 * @param string $redirect Where to go afterwards.
	 * @param string $action   Action.
	 * @param int[]  $ids      Selected products.
	 */
	public function handleBulk( string $redirect, string $action, array $ids ): string {
		if ( ! in_array( $action, array( 'svmp_resync', 'svmp_exclude', 'svmp_include' ), true ) || ! current_user_can( Capabilities::OPERATE ) ) {
			return $redirect;
		}
		$done    = 0;
		$skipped = 0;
		if ( 'svmp_resync' === $action ) {
			$gpids = array();
			foreach ( $ids as $id ) {
				$gpid = (string) get_post_meta( (int) $id, DurableCapture::META_GPID, true );
				if ( '' === $gpid ) {
					++$skipped;
				} else {
					$gpids[] = $gpid;
				}
			}
			$queued = array() === $gpids ? 0 : $this->network->resync( $gpids );
			if ( null === $queued ) {
				return add_query_arg( 'svmp_done', 'offline', $redirect );
			}
			$done = count( $gpids );
		} else {
			foreach ( $ids as $id ) {
				self::setExcluded( (int) $id, 'svmp_exclude' === $action ) ? ++$done : ++$skipped;
			}
			$this->network->forget();
		}
		return add_query_arg(
			array(
				'svmp_done'    => substr( $action, 5 ),
				'svmp_n'       => $done,
				'svmp_skipped' => $skipped,
			),
			$redirect
		);
	}

	/**
	 * Turn a product's own "Don't sync this product" setting on or off. Only for products this store
	 * owns; a received copy follows its source.
	 *
	 * @param int  $id       Product.
	 * @param bool $excluded Whether to stop syncing it.
	 */
	public static function setExcluded( int $id, bool $excluded ): bool {
		$product = wc_get_product( $id );
		if ( ! $product || in_array( (string) $product->get_meta( DurableCapture::META_ROLE ), array( 'copy', 'detached' ), true ) ) {
			return false;
		}
		$rules = json_decode( (string) $product->get_meta( SnapshotBuilder::META_PRODUCT_RULES ), true );
		$rules = is_array( $rules ) ? $rules : array();
		if ( $excluded ) {
			$rules['excluded'] = true;
		} else {
			unset( $rules['excluded'], $rules['destinations'] );
		}
		if ( array() === $rules ) {
			$product->delete_meta_data( SnapshotBuilder::META_PRODUCT_RULES );
		} else {
			$product->update_meta_data( SnapshotBuilder::META_PRODUCT_RULES, (string) wp_json_encode( $rules ) );
		}
		$product->save();
		return true;
	}

	/**
	 * `admin-post.php?action=svmp_resync&post=ID`: resync one product, then back to the list.
	 */
	public function resyncOne(): void {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		check_admin_referer( 'svmp_resync_' . $id );
		if ( ! current_user_can( Capabilities::OPERATE ) ) {
			wp_die( esc_html__( 'You are not allowed to resync products.', 'svmpforge-product-sync-for-woocommerce' ), 403 );
		}
		$gpid   = (string) get_post_meta( $id, DurableCapture::META_GPID, true );
		$queued = '' === $gpid ? 0 : $this->network->resync( array( $gpid ) );
		$back   = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=product' );
		wp_safe_redirect(
			add_query_arg(
				null === $queued ? array( 'svmp_done' => 'offline' ) : array(
					'svmp_done' => 'resync',
					'svmp_n'    => 1,
				),
				$back
			)
		);
		exit;
	}

	/**
	 * The result of a bulk action, and the place the attention notice is filled in.
	 */
	public function notices(): void {
		if ( ! self::onList() ) {
			return;
		}
		$done    = isset( $_GET['svmp_done'] ) ? sanitize_key( wp_unslash( $_GET['svmp_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$n       = isset( $_GET['svmp_n'] ) ? absint( $_GET['svmp_n'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$skipped = isset( $_GET['svmp_skipped'] ) ? absint( $_GET['svmp_skipped'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$text    = '';
		if ( 'offline' === $done ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Product Sync: the Hub did not answer, so nothing was resynced. Try again in a moment.', 'svmpforge-product-sync-for-woocommerce' ) . '</p></div>';
		} elseif ( 'resync' === $done ) {
			/* translators: %d: number of products. */
			$text = sprintf( _n( '%d product queued for resync. Copies will be updated in the background.', '%d products queued for resync. Copies will be updated in the background.', $n, 'svmpforge-product-sync-for-woocommerce' ), $n );
		} elseif ( 'exclude' === $done ) {
			/* translators: %d: number of products. */
			$text = sprintf( _n( '%d product will no longer sync. Existing copies on other stores are kept, but stop receiving updates.', '%d products will no longer sync. Existing copies on other stores are kept, but stop receiving updates.', $n, 'svmpforge-product-sync-for-woocommerce' ), $n );
		} elseif ( 'include' === $done ) {
			/* translators: %d: number of products. */
			$text = sprintf( _n( '%d product will sync again.', '%d products will sync again.', $n, 'svmpforge-product-sync-for-woocommerce' ), $n );
		}
		if ( '' !== $text ) {
			if ( $skipped > 0 ) {
				/* translators: %d: number of products. */
				$text .= ' ' . sprintf( _n( '%d product was skipped: products received from another store follow their source.', '%d products were skipped: products received from another store follow their source, and products never synced cannot be resynced.', $skipped, 'svmpforge-product-sync-for-woocommerce' ), $skipped );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
		if ( $this->network->connected() ) {
			echo '<div id="svmp-attention" class="notice notice-warning svmp-attention" hidden></div>';
		}
	}

	/**
	 * Styles and the script that adds the Hub's view to the list.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( string $hook ): void {
		if ( 'edit.php' !== $hook || ! self::onList() ) {
			return;
		}
		$url = plugins_url( 'assets/admin/', SVMP_PLUGIN_FILE );
		wp_enqueue_style( 'svmp-product-edit', $url . 'product-edit.css', array(), SVMP_VERSION );
		if ( ! $this->network->connected() ) {
			return;
		}
		wp_enqueue_script( 'svmp-product-list', $url . 'product-list.js', array( 'wp-api-fetch', 'wp-i18n' ), SVMP_VERSION, true );
		wp_set_script_translations( 'svmp-product-list', 'svmpforge-product-sync-for-woocommerce', dirname( SVMP_PLUGIN_FILE ) . '/languages' );
	}
}
