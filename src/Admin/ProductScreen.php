<?php
/**
 * Product Sync on WooCommerce's product edit screen (design mockup ProductEdit.dc.html): the notice
 * and locks on a received copy, the "Product Sync" product data tab, the sidebar box, and a sync
 * line on each variation.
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
use Svmpforge\ProductSync\Security\Capabilities;
use WC_Product;
use WP_Post;

/**
 * Classic hooks, no React. The screen renders what this store knows; the browser then asks the Hub
 * (through this store) how the product does on the network, so a slow Hub never slows the page.
 * On a copy, fields the source controls are made read-only in the editor — best effort (spec §14):
 * a write that slips through (REST, import, another plugin) is still caught by change capture and
 * handled by the relationship's edit policy.
 */
final class ProductScreen {

	/** "Sync this product" choices. */
	public const MODES = array( 'all', 'some', 'none' );

	/**
	 * Constructor.
	 *
	 * @param NetworkStatus $network The Hub's view of this store's products.
	 */
	public function __construct( private readonly NetworkStatus $network ) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes_product', array( $this, 'metaBox' ) );
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'panel' ) );
		add_action( 'woocommerce_variation_header', array( $this, 'variationLine' ) );
		add_filter( 'get_user_option_meta-box-order_product', array( $this, 'boxOrder' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * The product on the edit screen, or 0 elsewhere.
	 */
	private static function current(): int {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		return null !== $screen && 'product' === $screen->id && $post instanceof WP_Post && 'product' === $post->post_type ? $post->ID : 0;
	}

	/**
	 * Whether the screen shows Product Sync for a product: on a connected store, or on a product
	 * that took part in syncing.
	 *
	 * @param int $id Product.
	 */
	private function shows( int $id ): bool {
		return $id > 0 && ( $this->network->connected() || '' !== (string) get_post_meta( $id, DurableCapture::META_ROLE, true ) );
	}

	/**
	 * The name of the store a copy comes from, as the Hub last told it.
	 *
	 * @param int $id Copy.
	 */
	private static function sourceName( int $id ): string {
		$site = (string) get_post_meta( $id, '_svmp_source_site', true );
		$name = NetworkStatus::directory()['names'][ $site ] ?? '';
		return '' !== $name ? $name : __( 'the source store', 'svmpforge-product-sync-for-woocommerce' );
	}

	/**
	 * The sidebar box, right below Publish.
	 *
	 * @param WP_Post $post Product post.
	 */
	public function metaBox( WP_Post $post ): void {
		global $wp_meta_boxes;
		if ( ! $this->shows( $post->ID ) ) {
			return;
		}
		add_meta_box( 'svmp-product-sync', __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ), array( $this, 'renderMetaBox' ), 'product', 'side', 'core' );
		$core = $wp_meta_boxes['product']['side']['core'] ?? array();
		if ( isset( $core['submitdiv'], $core['svmp-product-sync'] ) ) {
			$box = array( 'svmp-product-sync' => $core['svmp-product-sync'] );
			unset( $core['svmp-product-sync'] );
			$at = (int) array_search( 'submitdiv', array_keys( $core ), true ) + 1;

			$wp_meta_boxes['product']['side']['core'] = array_slice( $core, 0, $at, true ) + $box + array_slice( $core, $at, null, true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Moving our own box below Publish.
		}
	}

	/**
	 * Keep the box below Publish for people whose box order was saved before it existed (WooCommerce
	 * saves one for new users). Once someone moves the box, their order stands.
	 *
	 * @param mixed $order Saved order: context => comma-separated box IDs.
	 * @return mixed
	 */
	public function boxOrder( $order ) {
		if ( ! is_array( $order ) || ! isset( $order['side'] ) || str_contains( implode( ',', array_map( 'strval', $order ) ), 'svmp-product-sync' ) ) {
			return $order;
		}
		$side = array_values( array_filter( explode( ',', (string) $order['side'] ) ) );
		$at   = array_search( 'submitdiv', $side, true );
		array_splice( $side, false === $at ? 0 : (int) $at + 1, 0, array( 'svmp-product-sync' ) );
		$order['side'] = implode( ',', $side );
		return $order;
	}

	/**
	 * Sidebar box body. The browser replaces the status with the Hub's.
	 *
	 * @param WP_Post $post Product post.
	 */
	public function renderMetaBox( WP_Post $post ): void {
		$id    = $post->ID;
		$state = ProductListScreen::state( $id );
		$role  = $state['role'];
		$gpid  = $state['gpid'];
		$chip  = array(
			'copy'     => array() === CopyEdits::modified( $id ) ? array( 'ok', __( 'In sync', 'svmpforge-product-sync-for-woocommerce' ) ) : array( 'mod', __( 'Modified here', 'svmpforge-product-sync-for-woocommerce' ) ),
			'detached' => array( 'excl', __( 'Unlinked', 'svmpforge-product-sync-for-woocommerce' ) ),
			'source'   => array( $state['cls'], 'pend' === $state['cls'] ? __( 'Sending', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Primary', 'svmpforge-product-sync-for-woocommerce' ) ),
		)[ $role ] ?? array( 'excl', __( 'Not synced yet', 'svmpforge-product-sync-for-woocommerce' ) );
		if ( $state['excluded'] ) {
			$chip = array( 'excl', __( 'Not synced', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		echo '<div class="svmp-box">';
		printf( '<span class="svmp-st %1$s" data-svmp-chip>%2$s</span>', esc_attr( $chip[0] ), esc_html( $chip[1] ) );
		if ( 'copy' === $role || 'detached' === $role ) {
			echo '<span>' . wp_kses(
				sprintf(
					/* translators: %s: store name. */
					__( 'Received from %s', 'svmpforge-product-sync-for-woocommerce' ),
					'<strong data-svmp-source-name>' . esc_html( self::sourceName( $id ) ) . '</strong>'
				),
				array( 'strong' => array( 'data-svmp-source-name' => true ) )
			) . '</span>';
			$line = 'detached' === $role
				? __( 'No longer receives updates', 'svmpforge-product-sync-for-woocommerce' )
				/* translators: %d: version. */
				: sprintf( __( 'Version %d on this store', 'svmpforge-product-sync-for-woocommerce' ), (int) get_post_meta( $id, DurableCapture::META_VERSION, true ) );
		} elseif ( 'source' === $role ) {
			echo '<span data-svmp-line>' . wp_kses(
				sprintf(
					/* translators: %s: "Primary" in bold. */
					__( '%s on this store', 'svmpforge-product-sync-for-woocommerce' ),
					'<strong>' . esc_html__( 'Primary', 'svmpforge-product-sync-for-woocommerce' ) . '</strong>'
				),
				array( 'strong' => array() )
			) . '</span>';
			$line = $state['excluded'] ? __( 'This product’s setting: Don’t sync this product', 'svmpforge-product-sync-for-woocommerce' ) : $state['detail'];
		} else {
			$line = __( 'Saving this product sends it to the network.', 'svmpforge-product-sync-for-woocommerce' );
		}
		printf( '<span class="description" data-svmp-detail>%s</span>', esc_html( $line ) );
		$hub = $this->network->hubUrl( $gpid );
		if ( '' !== $gpid && 'detached' !== $role && ( current_user_can( Capabilities::OPERATE ) || '' !== $hub ) ) {
			echo '<div class="svmp-box-actions">';
			if ( current_user_can( Capabilities::OPERATE ) ) {
				echo '<button type="button" class="button" data-svmp-resync>' . esc_html__( 'Resync now', 'svmpforge-product-sync-for-woocommerce' ) . '</button>';
			}
			if ( '' !== $hub ) {
				printf( '<a class="button" href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $hub ), esc_html__( 'View on hub ↗', 'svmpforge-product-sync-for-woocommerce' ) );
			}
			echo '</div><span class="svmp-box-msg" data-svmp-msg hidden></span>';
		}
		echo '<div class="svmp-log" data-svmp-log hidden></div>';
		$help = 'copy' === $role
			? ( array() === CopyEdits::incoming( $id )
				? __( 'Changes you save here stay on this store.', 'svmpforge-product-sync-for-woocommerce' )
				/* translators: %s: field names. */
				: sprintf( __( 'Saving sends %s to the other websites straight away.', 'svmpforge-product-sync-for-woocommerce' ), wp_sprintf_l( '%l', FieldLabels::labels( CopyEdits::incoming( $id ) ) ) ) )
			: __( 'Saving sends this product to the other websites straight away. The list shows which website pushed it and which received it.', 'svmpforge-product-sync-for-woocommerce' );
		if ( 'detached' !== $role ) {
			echo '<p class="description svmp-box-help">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The "Product Sync" product data tab.
	 *
	 * @param array<string, array<string, mixed>> $tabs Tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function tab( array $tabs ): array {
		$post = get_post();
		if ( ! $post instanceof WP_Post || ! $this->shows( $post->ID ) ) {
			return $tabs;
		}
		$tabs['svmp_sync'] = array(
			'label'    => __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ),
			'target'   => 'svmp_sync_data',
			'class'    => array(),
			'priority' => 100,
		);
		return $tabs;
	}

	/**
	 * The tab's panel: this store's facts now, the network's when the Hub answers.
	 */
	public function panel(): void {
		$post = get_post();
		if ( ! $post instanceof WP_Post || ! $this->shows( $post->ID ) ) {
			return;
		}
		$id   = $post->ID;
		$role = (string) get_post_meta( $id, DurableCapture::META_ROLE, true );
		$gpid = (string) get_post_meta( $id, DurableCapture::META_GPID, true );
		echo '<div id="svmp_sync_data" class="panel woocommerce_options_panel hidden"><div class="options_group svmp-sync-panel">';
		if ( 'copy' === $role || 'detached' === $role ) {
			$this->copyPanel( $id, $role, $gpid );
		} else {
			$this->primaryPanel( $id, $role, $gpid );
		}
		echo '</div></div>';
	}

	/**
	 * One row of the panel, laid out like WooCommerce's own fields.
	 *
	 * @param string $label Label.
	 * @param string $html  Value: escaped inline HTML.
	 */
	private static function row( string $label, string $html ): void {
		echo '<p class="form-field svmp-row"><label>' . esc_html( $label ) . '</label><span class="svmp-row-value">' . wp_kses(
			$html,
			array(
				'span' => array(
					'class'              => true,
					'data-svmp-source'   => true,
					'data-svmp-applied'  => true,
				),
				'code' => array(),
			)
		) . '</span></p>';
	}

	/**
	 * The panel of a received (or unlinked) copy.
	 *
	 * @param int    $id   Product.
	 * @param string $role `copy` or `detached`.
	 * @param string $gpid Global product ID.
	 */
	private function copyPanel( int $id, string $role, string $gpid ): void {
		$copy = 'copy' === $role;
		self::row( __( 'Sync role', 'svmpforge-product-sync-for-woocommerce' ), $copy ? '<span class="svmp-tag cpy">' . esc_html__( 'Received copy', 'svmpforge-product-sync-for-woocommerce' ) . '</span>' : '<span class="svmp-tag">' . esc_html__( 'Unlinked', 'svmpforge-product-sync-for-woocommerce' ) . '</span> ' . esc_html__( 'kept as a normal product; it no longer receives updates', 'svmpforge-product-sync-for-woocommerce' ) );
		self::row( __( 'Source', 'svmpforge-product-sync-for-woocommerce' ), '<span data-svmp-source>' . esc_html( self::sourceName( $id ) ) . '</span>' );
		self::row( __( 'Global product ID', 'svmpforge-product-sync-for-woocommerce' ), '<code>' . esc_html( $gpid ) . '</code>' );
		if ( ! $copy ) {
			return;
		}
		self::row( __( 'Applied version', 'svmpforge-product-sync-for-woocommerce' ), '<span>' . esc_html( (string) (int) get_post_meta( $id, DurableCapture::META_VERSION, true ) ) . '</span><span data-svmp-applied></span>' );
		$modified = array_keys( CopyEdits::modified( $id ) );
		self::row( __( 'Locally modified fields', 'svmpforge-product-sync-for-woocommerce' ), esc_html( array() === $modified ? __( 'None', 'svmpforge-product-sync-for-woocommerce' ) : ucfirst( implode( ', ', FieldLabels::labels( $modified ) ) ) ) );
		$can = current_user_can( Capabilities::OPERATE );
		echo '<fieldset class="form-field svmp-row"><legend>' . esc_html__( 'Updates', 'svmpforge-product-sync-for-woocommerce' ) . '</legend><ul class="wc-radios">';
		printf( '<li><label><input type="radio" name="svmp_updates" value="keep" checked%1$s> %2$s</label></li>', $can ? '' : ' disabled', esc_html__( 'Keep receiving updates from the source', 'svmpforge-product-sync-for-woocommerce' ) );
		printf( '<li><label><input type="radio" name="svmp_updates" value="unlink" data-svmp-unlink%1$s> %2$s</label></li>', $can ? '' : ' disabled', esc_html__( 'Stop updates and keep this product as a normal product (unlink)', 'svmpforge-product-sync-for-woocommerce' ) );
		echo '</ul><span class="description svmp-help">' . esc_html__( 'Unlinking needs the “Operate Product Sync” capability and is recorded in the audit log.', 'svmpforge-product-sync-for-woocommerce' ) . '</span></fieldset>';
	}

	/**
	 * The panel of a product created on this store.
	 *
	 * @param int    $id   Product.
	 * @param string $role `source`, or '' before it is first sent.
	 * @param string $gpid Global product ID.
	 */
	private function primaryPanel( int $id, string $role, string $gpid ): void {
		self::row(
			__( 'Sync role', 'svmpforge-product-sync-for-woocommerce' ),
			'source' === $role
				? '<span class="svmp-tag src">' . esc_html__( 'Primary product', 'svmpforge-product-sync-for-woocommerce' ) . '</span> ' . esc_html__( 'created on this store', 'svmpforge-product-sync-for-woocommerce' )
				: '<span class="svmp-tag">' . esc_html__( 'Not synced yet', 'svmpforge-product-sync-for-woocommerce' ) . '</span> ' . esc_html__( 'sent to the network when you save it', 'svmpforge-product-sync-for-woocommerce' )
		);
		self::row( __( 'Global product ID', 'svmpforge-product-sync-for-woocommerce' ), '' === $gpid ? esc_html__( 'Given when the product is first sent', 'svmpforge-product-sync-for-woocommerce' ) : '<code>' . esc_html( $gpid ) . '</code>' );
		$rules  = json_decode( (string) get_post_meta( $id, SnapshotBuilder::META_PRODUCT_RULES, true ), true );
		$rules  = is_array( $rules ) ? $rules : array();
		$mode   = self::syncMode( $rules );
		$can    = current_user_can( Capabilities::OPERATE );
		$off    = $can ? '' : ' disabled';
		$stores = NetworkStatus::directory()['stores'];
		echo '<fieldset class="form-field svmp-row"><legend>' . esc_html__( 'Sync this product', 'svmpforge-product-sync-for-woocommerce' ) . '</legend><ul class="wc-radios">';
		foreach ( array(
			'all'  => __( 'To all eligible stores (network rules apply)', 'svmpforge-product-sync-for-woocommerce' ),
			'some' => __( 'Only to selected stores', 'svmpforge-product-sync-for-woocommerce' ),
			'none' => __( 'Don’t sync this product', 'svmpforge-product-sync-for-woocommerce' ),
		) as $value => $label ) {
			printf( '<li><label><input type="radio" name="svmp_sync_mode" value="%1$s"%2$s%3$s> %4$s</label></li>', esc_attr( $value ), checked( $mode, $value, false ), esc_attr( $off ), esc_html( $label ) );
		}
		echo '</ul><div class="svmp-pick" data-svmp-pick' . ( 'some' === $mode ? '' : ' hidden' ) . '>';
		foreach ( $stores as $store ) {
			$site = (string) $store['site_id'];
			printf(
				'<label><input type="hidden" name="svmp_sync_known[]" value="%1$s"><input type="checkbox" name="svmp_sync_to[]" value="%1$s"%2$s%3$s> %4$s</label>',
				esc_attr( $site ),
				checked( empty( $rules['destinations'][ $site ]['excluded'] ), true, false ),
				esc_attr( $off ),
				esc_html( (string) $store['name'] )
			);
		}
		if ( array() === $stores ) {
			echo '<span class="description" data-svmp-pick-empty>' . esc_html__( 'The stores appear once the Hub has answered.', 'svmpforge-product-sync-for-woocommerce' ) . '</span>';
		}
		echo '</div>';
		wp_nonce_field( 'svmp_save_product', 'svmp_product_nonce' );
		if ( ! $can ) {
			echo '<span class="description svmp-help">' . esc_html__( 'Changing this needs the “Operate Product Sync” capability.', 'svmpforge-product-sync-for-woocommerce' ) . '</span>';
		}
		echo '</fieldset>';
		if ( 'source' === $role ) {
			self::row( __( 'Copies', 'svmpforge-product-sync-for-woocommerce' ), '<span class="svmp-copies" data-svmp-copies><span class="description">' . esc_html__( 'Asking the Hub…', 'svmpforge-product-sync-for-woocommerce' ) . '</span></span>' );
		}
	}

	/**
	 * "Sync this product" from a product's own rules.
	 *
	 * @param array<string, mixed> $rules Product rules.
	 */
	public static function syncMode( array $rules ): string {
		if ( ! empty( $rules['excluded'] ) ) {
			return 'none';
		}
		foreach ( (array) ( $rules['destinations'] ?? array() ) as $dest ) {
			if ( ! empty( $dest['excluded'] ) ) {
				return 'some';
			}
		}
		return 'all';
	}

	/**
	 * A product's own rules after choosing "Sync this product".
	 *
	 * @param array<string, mixed> $rules  Product rules.
	 * @param string               $mode   `all`, `some` or `none`.
	 * @param string[]             $known  Stores the choice was offered for.
	 * @param string[]             $picked Stores ticked under "Only to selected stores".
	 * @return array<string, mixed>
	 */
	public static function withMode( array $rules, string $mode, array $known, array $picked ): array {
		$dest = (array) ( $rules['destinations'] ?? array() );
		unset( $rules['excluded'] );
		if ( 'none' === $mode ) {
			$rules['excluded'] = true;
		} elseif ( 'some' === $mode ) {
			foreach ( $known as $site ) {
				$dest[ $site ] = (array) ( $dest[ $site ] ?? array() );
				if ( in_array( $site, $picked, true ) ) {
					unset( $dest[ $site ]['excluded'] );
				} else {
					$dest[ $site ]['excluded'] = true;
				}
			}
		} else {
			foreach ( array_keys( $dest ) as $site ) {
				$dest[ $site ] = (array) $dest[ $site ];
				unset( $dest[ $site ]['excluded'] );
			}
		}
		$dest = array_filter( $dest, static fn ( $d ): bool => array() !== (array) $d );
		if ( array() === $dest ) {
			unset( $rules['destinations'] );
		} else {
			$rules['destinations'] = $dest;
		}
		return $rules;
	}

	/**
	 * Save "Sync this product" with the product.
	 *
	 * @param WC_Product $product Product.
	 */
	public function save( $product ): void {
		if ( ! $product instanceof WC_Product || ! isset( $_POST['svmp_sync_mode'] ) ) {
			return;
		}
		$nonce = isset( $_POST['svmp_product_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['svmp_product_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'svmp_save_product' ) ) {
			return;
		}
		if ( ! current_user_can( Capabilities::OPERATE ) ) {
			return;
		}
		if ( in_array( (string) $product->get_meta( DurableCapture::META_ROLE ), array( 'copy', 'detached' ), true ) ) {
			return;
		}
		$mode = sanitize_key( wp_unslash( $_POST['svmp_sync_mode'] ) );
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return;
		}
		$sites  = static fn ( string $key ): array => array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $key ] ?? array() ) ), static fn ( string $s ): bool => 1 === preg_match( '/^site_[a-z2-7]{8}$/', $s ) ) );
		$before = json_decode( (string) $product->get_meta( SnapshotBuilder::META_PRODUCT_RULES ), true );
		$before = is_array( $before ) ? $before : array();
		$rules  = self::withMode( $before, $mode, $sites( 'svmp_sync_known' ), $sites( 'svmp_sync_to' ) );
		if ( $rules === $before ) {
			return;
		}
		if ( array() === $rules ) {
			$product->delete_meta_data( SnapshotBuilder::META_PRODUCT_RULES );
		} else {
			$product->update_meta_data( SnapshotBuilder::META_PRODUCT_RULES, (string) wp_json_encode( $rules ) );
		}
		$this->network->forget();
	}

	/**
	 * The sync status in each variation's header, and on a copy the fields it locks.
	 *
	 * @param WP_Post $variation Variation post.
	 */
	public function variationLine( $variation ): void {
		if ( ! $variation instanceof WP_Post || ! $this->shows( (int) $variation->post_parent ) ) {
			return;
		}
		$state = ProductListScreen::state( $variation->ID );
		if ( 'none' === $state['role'] ) {
			return;
		}
		$own = 'copy' === $state['role'] && 'mod' === $state['cls'];
		printf(
			'<span class="svmp-st svmp-var-st %1$s" data-svmp-var="%2$s" data-svmp-locked="%3$s" title="%4$s">%5$s</span>',
			esc_attr( $state['cls'] ),
			esc_attr( $own ? 'own' : 'product' ),
			esc_attr( implode( ',', 'copy' === $state['role'] ? self::lockedFields( $variation->ID ) : array() ) ),
			esc_attr( $state['detail'] ),
			esc_html( $state['label'] )
		);
	}

	/**
	 * On a copy: what the source controls and what this store can edit.
	 */
	public function notice(): void {
		$id = self::current();
		if ( 0 === $id || 'copy' !== (string) get_post_meta( $id, DurableCapture::META_ROLE, true ) ) {
			return;
		}
		$policy = CopyEdits::policy( $id );
		if ( 'protect_excluded_only' === $policy ) {
			$product  = wc_get_product( $id );
			$editable = FieldLabels::editable( self::lockedFields( $id ), $product ? $product->get_type() : 'simple' );
			$text     = __( 'Fields marked with a lock are controlled by the source store, and changes to them here would be overwritten.', 'svmpforge-product-sync-for-woocommerce' ) . ' ' . (
				array() === $editable
					? __( 'Every product field is controlled by the source store.', 'svmpforge-product-sync-for-woocommerce' )
					: ( count( $editable ) > 6
						? __( 'On this store you can edit every field without a lock.', 'svmpforge-product-sync-for-woocommerce' )
						/* translators: %s: field names. */
						: sprintf( __( 'On this store you can edit: %s.', 'svmpforge-product-sync-for-woocommerce' ), wp_sprintf_l( '%l', $editable ) ) )
			);
		} elseif ( 'allow_and_keep' === $policy ) {
			$text = __( 'You can change any field here. A field you change keeps this store’s value and no longer follows the source store.', 'svmpforge-product-sync-for-woocommerce' );
		} else {
			$text = __( 'You can change any field here, but the next change on the source store replaces it.', 'svmpforge-product-sync-for-woocommerce' );
		}
		printf(
			'<div class="notice notice-info svmp-copy-notice"><p><strong>%1$s</strong> %2$s <a data-svmp-source-link target="_blank" rel="noopener" hidden></a></p></div>',
			wp_kses(
				sprintf(
					/* translators: %s: store name. */
					__( 'This product is received from %s.', 'svmpforge-product-sync-for-woocommerce' ),
					'<span data-svmp-source-name>' . esc_html( self::sourceName( $id ) ) . '</span>'
				),
				array( 'span' => array( 'data-svmp-source-name' => true ) )
			),
			esc_html( $text )
		);
	}

	/**
	 * Styles, the field locks on a copy, and the script that adds the Hub's view.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( string $hook ): void {
		$id = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ? self::current() : 0;
		if ( ! $this->shows( $id ) ) {
			return;
		}
		$url  = plugins_url( 'assets/admin/', SVMP_PLUGIN_FILE );
		$role = (string) get_post_meta( $id, DurableCapture::META_ROLE, true );
		$copy = 'copy' === $role;
		wp_enqueue_style( 'svmp-product-edit', $url . 'product-edit.css', array(), SVMP_VERSION );
		wp_enqueue_script( 'svmp-product-edit', $url . 'product-edit.js', array( 'jquery', 'wp-api-fetch', 'wp-i18n' ), SVMP_VERSION, true );
		wp_set_script_translations( 'svmp-product-edit', 'svmpforge-product-sync-for-woocommerce', dirname( SVMP_PLUGIN_FILE ) . '/languages' );
		$product = wc_get_product( $id );
		$boot    = wp_json_encode(
			array(
				'id'         => $id,
				'role'       => '' === $role ? 'none' : $role,
				'gpid'       => (string) get_post_meta( $id, DurableCapture::META_GPID, true ),
				'type'       => $product ? $product->get_type() : '',
				'connected'  => $this->network->connected(),
				'canOperate' => current_user_can( Capabilities::OPERATE ),
				'locked'     => $copy ? self::lockedFields( $id ) : array(),
				'policy'     => $copy ? CopyEdits::policy( $id ) : '',
				'source'     => $copy ? self::sourceName( $id ) : '',
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
		);
		wp_add_inline_script(
			'svmp-product-edit',
			'window.svmpProductEdit = ' . ( is_string( $boot ) ? $boot : '{}' ) . ';',
			'before'
		);
	}

	/**
	 * Fields the editor locks on a copy: what the source has sent, minus excluded and incoming
	 * fields. Empty under the allow policies (the screen tells instead of locking).
	 *
	 * @param int $post_id Copy product ID.
	 * @return list<string>
	 */
	public static function lockedFields( int $post_id ): array {
		if ( 'protect_excluded_only' !== CopyEdits::policy( $post_id ) ) {
			return array();
		}
		$applied = json_decode( (string) get_post_meta( $post_id, DurableCapture::META_HASHES, true ), true );
		// Linked products travel as global IDs (`upsell_gpids`); the editor knows them as IDs.
		$sent = array_map( static fn ( $f ): string => (string) preg_replace( '/_gpids$/', '_ids', (string) $f ), array_keys( is_array( $applied ) ? $applied : array() ) );
		return array_values(
			array_diff(
				$sent,
				CopyEdits::incoming( $post_id ),
				array_map( 'strval', (array) json_decode( (string) get_post_meta( $post_id, CopyEdits::META_EXCLUDED, true ), true ) )
			)
		);
	}
}
