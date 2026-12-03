<?php
/**
 * Relationship and rule admin routes (api-specification §7.7, §7.8).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Hub\Relationships\ImpactPreview;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\ExclusionCounter;
use Svmpforge\ProductSync\Hub\Rules\FieldCatalog;
use Svmpforge\ProductSync\Hub\Rules\RuleDocument;
use Svmpforge\ProductSync\Hub\Rules\RuleRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleResolver;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Changes that could overwrite destination data (mode change, enabling incoming fields,
 * activating a relationship, re-including a field) need a `confirm_token` from a preview
 * (spec §15 "Overwrite warnings").
 */
final class RulesController {

	private const NS = 'svmp/v1';

	private const REL = '/admin/relationships/(?P<relationship_id>rel_[0-9A-HJKMNP-TV-Z]{26})';

	private const SITE = '(?P<site_id>site_[a-z2-7]{8})';

	private const TOKEN_TTL = 900;

	/** Conflict rule new relationships start with (Settings → Stock & conflicts). */
	public const DEFAULT_CONFLICT_OPTION = 'svmp_default_conflict_policy';

	/**
	 * Constructor.
	 *
	 * @param RelationshipRepository $relationships Relationships.
	 * @param RuleRepository         $repo          Rule documents.
	 * @param RuleService            $rules         Resolution.
	 * @param ProductStateRepository $states        Canonical state (effective view per product).
	 * @param SiteRegistry           $sites         Sites.
	 * @param Ulid                   $ulid          IDs.
	 * @param Logger                 $logger        Audit.
	 */
	public function __construct(
		private readonly RelationshipRepository $relationships,
		private readonly RuleRepository $repo,
		private readonly RuleService $rules,
		private readonly ProductStateRepository $states,
		private readonly SiteRegistry $sites,
		private readonly Ulid $ulid,
		private readonly Logger $logger
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$rules   = static fn (): bool => current_user_can( Capabilities::MANAGE_RULES );

		$this->route( '/admin/relationships', WP_REST_Server::READABLE, 'listRelationships', $view );
		$this->route( '/admin/relationships', WP_REST_Server::CREATABLE, 'createRelationship', $rules );
		$this->route( self::REL, WP_REST_Server::READABLE, 'getRelationship', $view );
		$this->route( self::REL, 'PATCH', 'patchRelationship', $rules );
		$this->route( self::REL, WP_REST_Server::DELETABLE, 'deleteRelationship', $rules );
		$this->route( self::REL . '/preview', WP_REST_Server::CREATABLE, 'previewRelationship', $rules );
		$this->route( self::REL . '/activate', WP_REST_Server::CREATABLE, 'activate', $rules );
		$this->route( self::REL . '/pause', WP_REST_Server::CREATABLE, 'pause', $operate );
		$this->route( self::REL . '/resume', WP_REST_Server::CREATABLE, 'resume', $operate );
		$this->route( self::REL . '/eligible', WP_REST_Server::CREATABLE, 'eligible', $operate );

		$this->route( '/admin/rules/network', WP_REST_Server::READABLE, 'getRules', $view );
		$this->route( '/admin/rules/network', 'PUT', 'putRules', $rules );
		$this->route( '/admin/sites/' . self::SITE . '/rules', WP_REST_Server::READABLE, 'getRules', $view );
		$this->route( '/admin/sites/' . self::SITE . '/rules', 'PUT', 'putRules', $rules );
		$this->route( self::REL . '/rules', WP_REST_Server::READABLE, 'getRules', $view );
		$this->route( self::REL . '/rules', 'PUT', 'putRules', $rules );
		$this->route( '/admin/rules/effective', WP_REST_Server::READABLE, 'effective', $view );
		$this->route( '/admin/rules/validate', WP_REST_Server::CREATABLE, 'validate', $rules );
		$this->route( '/admin/rules/preview', WP_REST_Server::CREATABLE, 'previewRules', $rules );
		$this->route( '/admin/rules/versions', WP_REST_Server::READABLE, 'versions', $view );
		$this->route( '/admin/rules/versions/(?P<rule_id>rul_[0-9A-HJKMNP-TV-Z]{26})/(?P<version>\d+)', WP_REST_Server::READABLE, 'version', $view );
		$this->route( '/admin/rules/versions/(?P<rule_id>rul_[0-9A-HJKMNP-TV-Z]{26})/(?P<version>\d+)/restore', WP_REST_Server::CREATABLE, 'restore', $rules );
		$this->route( '/admin/fields', WP_REST_Server::READABLE, 'fields', $view );
		$this->route( '/admin/rules/exclusions/count', WP_REST_Server::CREATABLE, 'countMatches', $operate );
		$this->route( '/admin/terms', WP_REST_Server::READABLE, 'terms', $view );
		$this->route( '/admin/settings', WP_REST_Server::READABLE, 'settings', $view );
		$this->route( '/admin/settings', 'PATCH', 'updateSettings', $rules );
	}

	// Relationships.

	/**
	 * `GET admin/relationships`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function listRelationships( WP_REST_Request $request ): WP_REST_Response {
		$out = array();
		foreach ( $this->allRows() as $rel ) {
			foreach ( array( 'source_site', 'destination_site', 'status', 'mode' ) as $filter ) {
				$want = (string) $request->get_param( $filter );
				if ( '' !== $want && $want !== (string) $rel[ $filter ] ) {
					continue 2;
				}
			}
			$out[] = $this->shape( $rel );
		}
		return new WP_REST_Response( array( 'relationships' => $out ), 200 );
	}

	/**
	 * `POST admin/relationships` (created as `draft`).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function createRelationship( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body   = (array) $request->get_json_params();
		$source = (string) ( $body['source_site'] ?? '' );
		$dest   = (string) ( $body['destination_site'] ?? '' );
		if ( null === $this->sites->get( $source ) || null === $this->sites->get( $dest ) ) {
			return new WP_Error( 'svmp_invalid_param', 'source_site and destination_site must be connected stores.', array( 'status' => 400 ) );
		}
		if ( null !== $this->relationships->between( $source, $dest ) ) {
			return new WP_Error( 'svmp_relationship_exists', 'A relationship between these stores exists already.', array( 'status' => 409 ) );
		}
		$id = $this->ulid->prefixed( 'rel' );
		try {
			$this->relationships->create( $id, $source, $dest, 'one_way', get_current_user_id() );
			// New relationships start with the network's default conflict rule (Settings).
			$body += array( 'conflict_policy' => (string) get_option( self::DEFAULT_CONFLICT_OPTION, 'source_wins' ) );
			$rel   = $this->relationships->update( $id, array_intersect_key( $body, array_flip( array( 'mode', 'incoming_fields', 'local_edit_policy', 'conflict_policy' ) ) ), 1, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			$this->relationships->delete( $id );
			return new WP_Error( 'svmp_invalid_param', $e->getMessage(), array( 'status' => 422 ) );
		}
		$this->logger->audit(
			'relationship.create',
			array(
				'source_site'      => $source,
				'destination_site' => $dest,
				'mode'             => $rel['mode'],
			),
			'relationship',
			$id
		);
		$this->changed( $id, array(), $rel );
		return new WP_REST_Response( $this->shape( $rel ), 201 );
	}

	/**
	 * `GET admin/relationships/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function getRelationship( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request['relationship_id'] );
		return null === $rel ? self::notFound() : new WP_REST_Response( $this->shape( $rel ), 200 );
	}

	/**
	 * `POST admin/relationships/{id}/preview`: effects of a proposed PATCH, and a confirm token.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function previewRelationship( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request['relationship_id'] );
		if ( null === $rel ) {
			return self::notFound();
		}
		$patch = (array) $request->get_json_params();
		return new WP_REST_Response(
			array(
				'confirm_token' => $this->issue( 'rel:' . $rel['relationship_id'], $patch ),
				'expires_at'    => gmdate( 'Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL ),
				'effects'       => ( new ImpactPreview() )->relationship( $rel, $patch ),
			),
			200
		);
	}

	/**
	 * `PATCH admin/relationships/{id}` (revision required; risky changes need a confirm token).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function patchRelationship( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (string) $request['relationship_id'];
		$rel = $this->relationships->find( $id );
		if ( null === $rel ) {
			return self::notFound();
		}
		$body    = (array) $request->get_json_params();
		$changes = array_intersect_key( $body, array_flip( array( 'mode', 'incoming_fields', 'local_edit_policy', 'conflict_policy' ) ) );
		$risky   = ( new ImpactPreview() )->risky( $rel, $changes );
		if ( $risky && ! $this->check( (string) ( $body['confirm_token'] ?? '' ), 'rel:' . $id, $changes ) ) {
			return new WP_Error( 'svmp_confirm_required', 'This change can overwrite store data: preview it first and send its confirm_token.', array( 'status' => 428 ) );
		}
		try {
			$after = $this->relationships->update( $id, $changes, (int) ( $body['revision'] ?? 0 ), get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_param', $e->getMessage(), array( 'status' => 422 ) );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 409 === $e->getCode() ? 'svmp_revision_conflict' : 'svmp_not_found', $e->getMessage(), array( 'status' => $e->getCode() ?: 400 ) );
		}
		$this->logger->audit( isset( $changes['mode'] ) && $changes['mode'] !== $rel['mode'] ? 'relationship.mode_change' : 'relationship.update', $changes, 'relationship', $id );
		$this->changed( $id, $rel, $after );
		return new WP_REST_Response( $this->shape( $after ), 200 );
	}

	/**
	 * `DELETE admin/relationships/{id}`: open deliveries are cancelled; copies become `detached`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function deleteRelationship( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (string) $request['relationship_id'];
		$rel = $this->relationships->find( $id );
		if ( null === $rel ) {
			return self::notFound();
		}
		$dest    = $this->sites->get( (string) $rel['destination_site'] );
		$confirm = (string) ( ( (array) $request->get_json_params() )['confirm_name'] ?? '' );
		if ( '' === $confirm || ! in_array( $confirm, array( (string) ( $dest['name'] ?? '' ), (string) $rel['destination_site'] ), true ) ) {
			return new WP_Error( 'svmp_confirm_required', 'Type the destination store name (or its site ID) as confirm_name.', array( 'status' => 428 ) );
		}
		global $wpdb;
		$now       = gmdate( 'Y-m-d H:i:s' );
		$cancelled = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', is_final = 1, completed_at = %s, updated_at = %s, last_error_message = 'Relationship deleted.' WHERE relationship_id = %s AND status IN ('pending','retry_scheduled','held','paused','needs_admin')",$wpdb->prefix . 'svmp_deliveries', $now, $now, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$detached  = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i c JOIN %i s ON s.gpid = c.gpid AND s.role = 'source' AND s.site_id = %s SET c.copy_state = 'detached', c.updated_at = %s WHERE c.site_id = %s AND c.role = 'copy'",$wpdb->prefix . 'svmp_map',$wpdb->prefix . 'svmp_map', $rel['source_site'], $now, $rel['destination_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$this->relationships->delete( $id );
		$this->logger->audit(
			'relationship.delete',
			array(
				'cancelled_deliveries' => $cancelled,
				'detached_copies'      => $detached,
			),
			'relationship',
			$id
		);
		$this->changed( $id, $rel, array() );
		return new WP_REST_Response(
			array(
				'deleted'              => true,
				'cancelled_deliveries' => $cancelled,
				'detached_copies'      => $detached,
			),
			200
		);
	}

	/**
	 * `POST admin/relationships/{id}/activate` (needs a confirm token when the destination already has copies).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function activate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (string) $request['relationship_id'];
		$rel = $this->relationships->find( $id );
		if ( null === $rel ) {
			return self::notFound();
		}
		$body = (array) $request->get_json_params();
		if ( $this->linked( $rel ) > 0 && ! $this->check( (string) ( $body['confirm_token'] ?? '' ), 'rel:' . $id, array() ) ) {
			return new WP_Error( 'svmp_confirm_required', 'The destination already has copies from this source: preview first.', array( 'status' => 428 ) );
		}
		return $this->status( $rel, 'active', 'relationship.activate' );
	}

	/**
	 * `POST …/pause`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function pause( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request['relationship_id'] );
		return null === $rel ? self::notFound() : $this->status( $rel, 'paused', 'relationship.pause' );
	}

	/**
	 * `POST …/resume`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resume( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request['relationship_id'] );
		if ( null === $rel ) {
			return self::notFound();
		}
		if ( 'paused' !== $rel['status'] ) {
			return new WP_Error( 'svmp_invalid_transition', 'Only a paused relationship can be resumed.', array( 'status' => 409 ) );
		}
		return $this->status( $rel, 'active', 'relationship.resume' );
	}

	// Rules.

	/**
	 * `GET admin/rules/network` · `admin/sites/{id}/rules` · `admin/relationships/{id}/rules`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function getRules( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$scope = $this->scope( $request );
		if ( $scope instanceof WP_Error ) {
			return $scope;
		}
		$doc = $this->repo->active( $scope[0], $scope[1] );
		return new WP_REST_Response(
			array(
				'scope'      => $scope[0],
				'scope_id'   => $scope[1],
				'rule_id'    => $doc['rule_id'] ?? null,
				'version'    => (int) ( $doc['version'] ?? 0 ),
				'definition' => $doc['definition'] ?? array( 'schema' => 1 ),
			),
			200
		);
	}

	/**
	 * `PUT …/rules`: body `{definition, base_version, comment, confirm_token}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function putRules( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$scope = $this->scope( $request );
		if ( $scope instanceof WP_Error ) {
			return $scope;
		}
		$body       = (array) $request->get_json_params();
		$definition = (array) ( $body['definition'] ?? array() );
		try {
			$normalized = RuleDocument::normalize( $definition );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_rules', $e->getMessage(), array( 'status' => 422 ) );
		}
		$preview = $this->ruleEffects( $scope[0], $scope[1], $normalized );
		if ( $preview['risky'] && ! $this->check( (string) ( $body['confirm_token'] ?? '' ), 'rules:' . $scope[0] . ':' . $scope[1], $normalized ) ) {
			return new WP_Error( 'svmp_confirm_required', 'This change syncs fields again on stores with copies: preview it first (POST admin/rules/preview) and send its confirm_token.', array( 'status' => 428 ) );
		}
		try {
			$saved = $this->rules->save( $scope[0], $scope[1], $definition, (int) ( $body['base_version'] ?? 0 ), sanitize_text_field( (string) ( $body['comment'] ?? '' ) ), get_current_user_id() );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'svmp_rules_stale_base', $e->getMessage(), array( 'status' => 409 ) );
		}
		$this->logger->audit(
			'rules.save',
			array(
				'scope'    => $scope[0],
				'scope_id' => $scope[1],
				'version'  => $saved['version'],
			),
			'rules',
			$saved['rule_id']
		);
		/**
		 * Fires when a rule document is saved (hooks-and-filters §2.5).
		 *
		 * @param string $rule_id  Rule.
		 * @param int    $version  Version.
		 * @param string $scope    Scope.
		 * @param string $scope_id Scope ID.
		 * @param int    $user_id  Author.
		 */
		do_action( 'svmp_rules_saved', $saved['rule_id'], $saved['version'], $scope[0], $scope[1], get_current_user_id() );
		return new WP_REST_Response( $saved, 201 );
	}

	/**
	 * `POST admin/rules/validate`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function validate( WP_REST_Request $request ): WP_REST_Response {
		try {
			$doc = RuleDocument::normalize( (array) ( ( (array) $request->get_json_params() )['definition'] ?? array() ) );
			return new WP_REST_Response(
				array(
					'valid'      => true,
					'definition' => $doc,
				),
				200
			);
		} catch ( \InvalidArgumentException $e ) {
			return new WP_REST_Response(
				array(
					'valid' => false,
					'error' => $e->getMessage(),
				),
				200
			);
		}
	}

	/**
	 * `POST admin/rules/preview`: body `{scope, scope_id, definition}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function previewRules( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body  = (array) $request->get_json_params();
		$scope = (string) ( $body['scope'] ?? '' );
		if ( ! in_array( $scope, RuleRepository::SCOPES, true ) ) {
			return new WP_Error( 'svmp_invalid_param', 'scope must be network, site or relationship.', array( 'status' => 400 ) );
		}
		$scope_id = 'network' === $scope ? '' : (string) ( $body['scope_id'] ?? '' );
		try {
			$doc = RuleDocument::normalize( (array) ( $body['definition'] ?? array() ) );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_rules', $e->getMessage(), array( 'status' => 422 ) );
		}
		$effects = $this->ruleEffects( $scope, $scope_id, $doc );
		return new WP_REST_Response(
			array(
				'confirm_token' => $this->issue( 'rules:' . $scope . ':' . $scope_id, $doc ),
				'expires_at'    => gmdate( 'Y-m-d\TH:i:s\Z', time() + self::TOKEN_TTL ),
				'would_change'  => $effects['by_site'],
			),
			200
		);
	}

	/**
	 * `GET admin/rules/effective?relationship_id=&gpid=` (or `&product_type=`).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function effective( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request->get_param( 'relationship_id' ) );
		if ( null === $rel ) {
			return self::notFound();
		}
		$gpid  = (string) $request->get_param( 'gpid' );
		$state = '' === $gpid ? null : $this->states->get( $gpid );
		$type  = null === $state ? (string) $request->get_param( 'product_type' ) : (string) $state['product_type'];
		$prod  = is_array( $state['fields']['svmp_rules'] ?? null ) ? $state['fields']['svmp_rules'] : null;
		$rules = $this->rules->effective( $rel, (string) $rel['destination_site'], $prod );
		$elig  = null === $state ? array(
			'eligible'    => true,
			'excluded_by' => null,
		) : $rules->eligibility( $this->rules->facts( $state['fields'], $type, (string) $state['source_site'], 0 ) );
		return new WP_REST_Response(
			array(
				'relationship_id' => (string) $rel['relationship_id'],
				'gpid'            => '' === $gpid ? null : $gpid,
				'product_type'    => $type,
				'fields'          => $rules->describe( $type ),
				'modes'           => array(
					'images'     => $rules->group( 'images' )['mode'],
					'categories' => $rules->group( 'categories' )['mode'],
					'tags'       => $rules->group( 'tags' )['mode'],
					'attributes' => $rules->group( 'attributes' )['mode'],
				),
				'inventory_model' => $rules->setting( 'inventory_model', 'shared' ),
				'deletion_policy' => $rules->setting( 'deletion_policy', 'draft' ),
				'eligible'        => $elig['eligible'],
				'excluded_by'     => $elig['excluded_by'],
			),
			200
		);
	}

	/**
	 * `GET admin/rules/versions?scope=&scope_id=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function versions( WP_REST_Request $request ): WP_REST_Response {
		$scope    = (string) $request->get_param( 'scope' );
		$versions = $this->repo->versions( '' === $scope ? null : $scope, (string) $request->get_param( 'scope_id' ) );
		$names    = array();
		foreach ( $versions as $i => $v ) {
			$user                     = (int) $v['created_by'];
			$names[ $user ]         ??= ( $user > 0 && get_userdata( $user ) ? (string) get_userdata( $user )->display_name : '' );
			$versions[ $i ]['author'] = $names[ $user ];
		}
		return new WP_REST_Response(
			array(
				'versions' => $versions,
				'latest'   => $this->repo->maxVersion(),
			),
			200
		);
	}

	/**
	 * `GET admin/rules/versions/{rule_id}/{version}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function version( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$v = $this->repo->version( (string) $request['rule_id'], (int) $request['version'] );
		return null === $v ? self::notFound() : new WP_REST_Response( $v, 200 );
	}

	/**
	 * `POST admin/rules/versions/{rule_id}/{version}/restore`: saves that version as a new one.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$v = $this->repo->version( (string) $request['rule_id'], (int) $request['version'] );
		if ( null === $v ) {
			return self::notFound();
		}
		$current = $this->repo->active( (string) $v['scope'], (string) $v['scope_id'] );
		$saved   = $this->rules->save( (string) $v['scope'], (string) $v['scope_id'], (array) $v['definition'], (int) ( $current['version'] ?? 0 ), 'Restored version ' . (int) $v['version'], get_current_user_id() );
		$this->logger->audit(
			'rules.restore',
			array(
				'from_version' => (int) $v['version'],
				'version'      => $saved['version'],
			),
			'rules',
			$saved['rule_id']
		);
		return new WP_REST_Response( $saved, 201 );
	}

	/**
	 * `GET admin/fields?product_types=simple,variable`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function fields( WP_REST_Request $request ): WP_REST_Response {
		$types = array_values( array_filter( explode( ',', (string) $request->get_param( 'product_types' ) ) ) );
		/**
		 * Fields shown for rules (api-specification §7.8).
		 *
		 * @param array    $fields Field descriptions.
		 * @param string[] $types  Selected product types.
		 */
		return new WP_REST_Response( array( 'fields' => (array) apply_filters( 'svmp_field_applicability', FieldCatalog::describe( $types ), $types ) ), 200 );
	}

	/**
	 * `POST admin/rules/exclusions/count` with `{conditions: {id: condition}, scope, scope_id}` (or
	 * `sites: [...]`): products each condition matches, their copies on the stores in scope, and the
	 * first matches by name.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function countMatches( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body       = (array) $request->get_json_params();
		$conditions = array();
		foreach ( array_slice( (array) ( $body['conditions'] ?? array() ), 0, RuleDocument::MAX_EXCLUSIONS, true ) as $id => $c ) {
			try {
				$conditions[ sanitize_key( (string) $id ) ] = RuleDocument::filter( (array) $c );
			} catch ( \InvalidArgumentException $e ) {
				return new WP_Error( 'svmp_invalid_rules', $e->getMessage(), array( 'status' => 422 ) );
			}
		}
		$scope = (string) ( $body['scope'] ?? 'network' );
		$id    = (string) ( $body['scope_id'] ?? '' );
		$sites = array();
		if ( is_array( $body['sites'] ?? null ) ) {
			$sites = array_values( array_filter( array_map( 'strval', $body['sites'] ), static fn ( string $s ): bool => 1 === preg_match( '/^site_[a-z2-7]{8}$/', $s ) ) );
		} elseif ( 'site' === $scope ) {
			$sites = array( $id );
		} elseif ( 'relationship' === $scope ) {
			$rel   = $this->relationships->find( $id );
			$sites = null === $rel ? array() : array( (string) $rel['destination_site'] );
		}
		return new WP_REST_Response( ( new ExclusionCounter() )->count( $conditions, $sites ), 200 );
	}

	/**
	 * `POST admin/relationships/{id}/eligible` with an optional draft `definition` of the
	 * relationship's rules: how many of the source's products those rules let through.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function eligible( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rel = $this->relationships->find( (string) $request['relationship_id'] );
		if ( null === $rel ) {
			return self::notFound();
		}
		$body = (array) $request->get_json_params();
		$site = (string) $rel['destination_site'];
		try {
			$doc = isset( $body['definition'] ) ? RuleDocument::normalize( (array) $body['definition'] ) : ( $this->repo->active( 'relationship', (string) $rel['relationship_id'] )['definition'] ?? null );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_rules', $e->getMessage(), array( 'status' => 422 ) );
		}
		$rules = RuleResolver::resolve(
			null,
			$doc,
			$this->repo->active( 'site', $site )['definition'] ?? null,
			$this->repo->active( 'network', '' )['definition'] ?? null,
			$site
		);
		return new WP_REST_Response( ( new ExclusionCounter() )->eligible( $rules, (string) $rel['source_site'] ), 200 );
	}

	/**
	 * `GET admin/terms?taxonomy=product_cat&q=` (or `&include=gt_…,gt_…`): terms the network knows,
	 * one per global term ID, named as on their source store.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function terms( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$taxonomy = (string) ( $request->get_param( 'taxonomy' ) ?? 'product_cat' );
		$taxonomy = in_array( $taxonomy, array( 'product_cat', 'product_tag', 'product_brand' ), true ) ? $taxonomy : 'product_cat';
		$include  = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $request->get_param( 'include' ) ?? '' ) ) ), static fn ( string $g ): bool => 1 === preg_match( '/^gt_[0-9A-HJKMNP-TV-Z]{26}$/', $g ) ) );
		$select   = 'SELECT gtid, COALESCE(MAX(CASE WHEN role = %s THEN slug END), MAX(slug)) slug, COALESCE(MAX(CASE WHEN role = %s THEN name END), MAX(name)) name, COUNT(DISTINCT site_id) sites FROM %i';
		$table    = $wpdb->prefix . 'svmp_term_map';
		if ( array() !== $include ) {
			$marks = implode( ',', array_fill( 0, count( $include ), '%s' ) );
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( $select . ' WHERE taxonomy = %s AND gtid IN (' . $marks . ') GROUP BY gtid', array_merge( array( 'source', 'source', $table, $taxonomy ), array_slice( $include, 0, 100 ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders built above.
		} else {
			$like = '%' . $wpdb->esc_like( sanitize_text_field( (string) ( $request->get_param( 'q' ) ?? '' ) ) ) . '%';
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $select . ' WHERE taxonomy = %s AND slug <> %s AND (slug LIKE %s OR name LIKE %s) GROUP BY gtid ORDER BY name LIMIT 50', 'source', 'source', $table, $taxonomy, '', $like, $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, tax_slug index.
		}
		return new WP_REST_Response(
			array(
				'taxonomy' => $taxonomy,
				'terms'    => array_map(
					static fn ( array $r ): array => array(
						'gtid'  => (string) $r['gtid'],
						'slug'  => (string) $r['slug'],
						'name'  => '' === (string) $r['name'] ? (string) $r['slug'] : (string) $r['name'],
						'sites' => (int) $r['sites'],
					),
					$rows
				),
			),
			200
		);
	}

	/**
	 * `GET admin/settings`: network settings outside the rule documents.
	 */
	public function settings(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'conflict_window'         => ConflictService::window(),
				'master_site'             => (string) get_option( ConflictService::MASTER_OPTION, '' ),
				'default_conflict_policy' => (string) get_option( self::DEFAULT_CONFLICT_OPTION, 'source_wins' ),
			),
			200
		);
	}

	/**
	 * `PATCH admin/settings` with `conflict_window` (seconds), `master_site`, `default_conflict_policy`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function updateSettings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		if ( isset( $body['conflict_window'] ) ) {
			update_option( ConflictService::WINDOW_OPTION, max( 1, min( 3600, (int) $body['conflict_window'] ) ), false );
		}
		if ( isset( $body['master_site'] ) ) {
			$master = (string) $body['master_site'];
			if ( '' !== $master && null === $this->sites->get( $master ) ) {
				return new WP_Error( 'svmp_invalid_param', 'Unknown store.', array( 'status' => 400 ) );
			}
			update_option( ConflictService::MASTER_OPTION, $master, false );
		}
		if ( isset( $body['default_conflict_policy'] ) ) {
			if ( ! in_array( (string) $body['default_conflict_policy'], array( 'source_wins', 'master_wins', 'latest_wins', 'manual' ), true ) ) {
				return new WP_Error( 'svmp_invalid_param', 'Unknown conflict rule.', array( 'status' => 400 ) );
			}
			update_option( self::DEFAULT_CONFLICT_OPTION, (string) $body['default_conflict_policy'], false );
		}
		$this->logger->audit( 'settings.update', array_intersect_key( $body, array_flip( array( 'conflict_window', 'master_site', 'default_conflict_policy' ) ) ), 'settings', 'network' );
		return $this->settings();
	}

	// Helpers.

	/**
	 * A user's display name ('' when unknown).
	 *
	 * @param int $user_id User.
	 */
	private static function userName( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		return $user ? (string) $user->display_name : '';
	}

	/**
	 * Scope of a rules route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: string}|WP_Error
	 */
	private function scope( WP_REST_Request $request ): array|WP_Error {
		if ( null !== $request['relationship_id'] ) {
			return null === $this->relationships->find( (string) $request['relationship_id'] ) ? self::notFound() : array( 'relationship', (string) $request['relationship_id'] );
		}
		if ( null !== $request['site_id'] ) {
			return null === $this->sites->get( (string) $request['site_id'] ) ? self::notFound() : array( 'site', (string) $request['site_id'] );
		}
		return array( 'network', '' );
	}

	/**
	 * Fields newly synced or excluded per destination if a document were saved, and whether the
	 * change is risky (a field synced again where copies exist).
	 *
	 * @param string               $scope    Scope.
	 * @param string               $scope_id Scope ID.
	 * @param array<string, mixed> $doc      Proposed document.
	 * @return array{risky: bool, by_site: array<string, array<string, mixed>>}
	 */
	private function ruleEffects( string $scope, string $scope_id, array $doc ): array {
		$out   = array();
		$risky = false;
		foreach ( $this->rules->affected( $scope, $scope_id ) as $rel ) {
			$site   = (string) $rel['destination_site'];
			$before = $this->rules->effective( $rel, $site );
			$after  = RuleResolver::resolve(
				null,
				'relationship' === $scope ? $doc : ( $this->repo->active( 'relationship', (string) $rel['relationship_id'] )['definition'] ?? null ),
				'site' === $scope ? $doc : ( $this->repo->active( 'site', $site )['definition'] ?? null ),
				'network' === $scope ? $doc : ( $this->repo->active( 'network', '' )['definition'] ?? null ),
				$site
			);
			$linked = $this->linked( $rel );
			$on     = array();
			$off    = array();
			foreach ( FieldCatalog::all() as $field ) {
				$was = $before->sends( $field, false );
				$now = $after->sends( $field, false );
				if ( ! $was && $now ) {
					$on[ $field ] = $linked;
				} elseif ( $was && ! $now ) {
					$off[ $field ] = $linked;
				}
			}
			$risky        = $risky || ( array() !== $on && $linked > 0 );
			$out[ $site ] = array(
				'relationship_id'       => (string) $rel['relationship_id'],
				'linked_copies'         => $linked,
				'fields_newly_synced'   => $on,
				'fields_newly_excluded' => $off,
				'backfill'              => 'never (re-included fields apply from the next change)',
			);
		}
		return array(
			'risky'   => $risky,
			'by_site' => $out,
		);
	}

	/**
	 * Copies on the destination of products from the source.
	 *
	 * @param array<string, mixed> $rel Relationship.
	 */
	private function linked( array $rel ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i c JOIN %i s ON s.gpid = c.gpid AND s.role = 'source' AND s.site_id = %s WHERE c.site_id = %s AND c.role = 'copy' AND c.kind = 'product'",$wpdb->prefix . 'svmp_map',$wpdb->prefix . 'svmp_map', $rel['source_site'], $rel['destination_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_state index.
	}

	/**
	 * Relationship object with stats.
	 *
	 * @param array<string, mixed> $rel Row.
	 * @return array<string, mixed>
	 */
	private function shape( array $rel ): array {
		global $wpdb;
		$drift   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE site_id = %s AND role = 'copy' AND copy_state = 'drift'",$wpdb->prefix . 'svmp_map', $rel['destination_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_state index.
		$pending = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE relationship_id = %s AND status IN ('pending','retry_scheduled','processing','held')",$wpdb->prefix . 'svmp_deliveries', $rel['relationship_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$rule    = $this->repo->active( 'relationship', (string) $rel['relationship_id'] );
		return array(
			'relationship_id'   => (string) $rel['relationship_id'],
			'source_site'       => (string) $rel['source_site'],
			'destination_site'  => (string) $rel['destination_site'],
			'mode'              => (string) $rel['mode'],
			'status'            => (string) $rel['status'],
			'incoming_fields'   => RelationshipRepository::incoming( $rel ),
			'local_edit_policy' => (string) $rel['local_edit_policy'],
			'conflict_policy'   => (string) $rel['conflict_policy'],
			'rule_set_id'       => $rule['rule_id'] ?? null,
			'price_rule'        => $this->rules->effective( $rel, (string) $rel['destination_site'] )->priceRule(),
			'revision'          => (int) $rel['revision'],
			'stats'             => array(
				'linked'  => $this->linked( $rel ),
				'drift'   => $drift,
				'pending' => $pending,
			),
			'created_by'        => (int) $rel['created_by'],
			'updated_by'        => (int) ( $rel['updated_by'] ?? 0 ),
			'updated_by_name'   => self::userName( (int) ( $rel['updated_by'] ?? 0 ) ?: (int) $rel['created_by'] ),
			'updated_at'        => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $rel['updated_at'] . ' UTC' ) ),
		);
	}

	/**
	 * Change a relationship's status.
	 *
	 * @param array<string, mixed> $rel    Row.
	 * @param string               $status New status.
	 * @param string               $action Audit action.
	 */
	private function status( array $rel, string $status, string $action ): WP_REST_Response {
		$this->relationships->setStatus( (string) $rel['relationship_id'], $status );
		$this->logger->audit( $action, array(), 'relationship', (string) $rel['relationship_id'] );
		$after = (array) $this->relationships->find( (string) $rel['relationship_id'] );
		$this->changed( (string) $rel['relationship_id'], $rel, $after );
		return new WP_REST_Response( $this->shape( $after ) + ( 'active' === $status ? array( 'backfill_suggested' => true ) : array() ), 200 );
	}

	/**
	 * `svmp_relationship_saved` (hooks-and-filters §2.5).
	 *
	 * @param string               $id     Relationship.
	 * @param array<string, mixed> $before Before.
	 * @param array<string, mixed> $after  After (empty when deleted).
	 */
	private function changed( string $id, array $before, array $after ): void {
		/**
		 * Fires when a relationship is created, changed or deleted.
		 *
		 * @param string $relationship_id Relationship.
		 * @param array  $before          Row before.
		 * @param array  $after           Row after (empty when deleted).
		 * @param int    $user_id         Editor.
		 */
		do_action( 'svmp_relationship_saved', $id, $before, $after, get_current_user_id() );
	}

	/**
	 * All rows.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function allRows(): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( "SELECT * FROM %i ORDER BY id",$wpdb->prefix . 'svmp_relationships'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Issue a confirm token bound to a subject and a payload.
	 *
	 * @param string $subject Subject.
	 * @param mixed  $payload Payload.
	 */
	private function issue( string $subject, mixed $payload ): string {
		$token = 'cft_' . bin2hex( random_bytes( 16 ) );
		set_transient( 'svmp_cft_' . $token, hash( 'sha256', $subject . '|' . wp_json_encode( $payload ) . '|' . get_current_user_id() ), self::TOKEN_TTL );
		return $token;
	}

	/**
	 * Check (and use up) a confirm token.
	 *
	 * @param string $token   Token.
	 * @param string $subject Subject.
	 * @param mixed  $payload Payload the token was issued for.
	 */
	private function check( string $token, string $subject, mixed $payload ): bool {
		if ( 1 !== preg_match( '/^cft_[0-9a-f]{32}$/', $token ) ) {
			return false;
		}
		$stored = get_transient( 'svmp_cft_' . $token );
		delete_transient( 'svmp_cft_' . $token );
		return is_string( $stored ) && hash_equals( $stored, hash( 'sha256', $subject . '|' . wp_json_encode( $payload ) . '|' . get_current_user_id() ) );
	}

	/**
	 * 404.
	 */
	private static function notFound(): WP_Error {
		return new WP_Error( 'svmp_not_found', 'Not found.', array( 'status' => 404 ) );
	}

	/**
	 * Register one route.
	 *
	 * @param string   $path       Path.
	 * @param string   $methods    Methods.
	 * @param string   $callback   Method name.
	 * @param callable $permission Permission check.
	 */
	private function route( string $path, string $methods, string $callback, callable $permission ): void {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => $permission,
			)
		);
	}
}
