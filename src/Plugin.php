<?php
/**
 * Composition root: builds services for the site's role and hooks them into WordPress.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Admin\SiteHealth;
use Svmpforge\ProductSync\Apply\ApplyService;
use Svmpforge\ProductSync\Apply\Inbox;
use Svmpforge\ProductSync\Apply\MediaApplier;
use Svmpforge\ProductSync\Apply\ProductApplier;
use Svmpforge\ProductSync\Apply\StockApplier;
use Svmpforge\ProductSync\Cli\Command;
use Svmpforge\ProductSync\Cli\ConflictsCommand;
use Svmpforge\ProductSync\Cli\CopiesCommand;
use Svmpforge\ProductSync\Cli\InspectCommand;
use Svmpforge\ProductSync\Cli\JobsCommand;
use Svmpforge\ProductSync\Cli\PairCommand;
use Svmpforge\ProductSync\Cli\LanesCommand;
use Svmpforge\ProductSync\Cli\ProductRulesCommand;
use Svmpforge\ProductSync\Cli\QueueCommand;
use Svmpforge\ProductSync\Cli\RelationshipsCommand;
use Svmpforge\ProductSync\Cli\RulesCommand;
use Svmpforge\ProductSync\Cli\SitesCommand;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\NodeHeartbeat;
use Svmpforge\ProductSync\Core\Requirements;
use Svmpforge\ProductSync\Core\SystemClock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\ExportService;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Detection\DigestProvider;
use Svmpforge\ProductSync\Detection\SnapshotProvider;
use Svmpforge\ProductSync\Detection\StockListener;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Jobs\JobRepository;
use Svmpforge\ProductSync\Hub\Jobs\JobRunner;
use Svmpforge\ProductSync\Hub\Jobs\JobService;
use Svmpforge\ProductSync\Hub\Dispatcher\DeliveryOps;
use Svmpforge\ProductSync\Hub\Dispatcher\QueueView;
use Svmpforge\ProductSync\Hub\Registry\NetworkView;
use Svmpforge\ProductSync\Hub\Dispatcher\PayloadBuilder;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Lanes\LaneScheduler;
use Svmpforge\ProductSync\Hub\MetricsSampler;
use Svmpforge\ProductSync\Hub\Notifications\NotificationCenter;
use Svmpforge\ProductSync\Hub\Notifications\NotificationTriggers;
use Svmpforge\ProductSync\Hub\ProductCompare;
use Svmpforge\ProductSync\Hub\ProductView;
use Svmpforge\ProductSync\Hub\ReconcileView;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Hub\Rules\RuleRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Hub\Watchdog;
use Svmpforge\ProductSync\Logging\Metrics;
use Svmpforge\ProductSync\Core\Cleanup;
use Svmpforge\ProductSync\Hub\Intake\EventIntake;
use Svmpforge\ProductSync\Hub\Intake\IntakeLimiter;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\ProductState\SnapshotRequester;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Registry\TermMap;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Logging\AuditLogger;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Pairing\HubPairing;
use Svmpforge\ProductSync\Pairing\NodePairing;
use Svmpforge\ProductSync\Outbox\OutboxPusher;
use Svmpforge\ProductSync\Node\NetworkStatus;
use Svmpforge\ProductSync\Outbox\OutboxRepository;
use Svmpforge\ProductSync\Pairing\PairingStore;
use Svmpforge\ProductSync\Rest\Admin\ConnectionController;
use Svmpforge\ProductSync\Rest\Admin\SetupController;
use Svmpforge\ProductSync\Rest\Admin\ConnectController;
use Svmpforge\ProductSync\Rest\Admin\ResetController;
use Svmpforge\ProductSync\Rest\Admin\RunController;
use Svmpforge\ProductSync\Rest\Admin\SyncController;
use Svmpforge\ProductSync\Hub\Jobs\SyncPlanner;
use Svmpforge\ProductSync\Hub\Registry\SelfStore;
use Svmpforge\ProductSync\Admin\AdminBarStatus;
use Svmpforge\ProductSync\Admin\AdminUi;
use Svmpforge\ProductSync\Admin\ProductListScreen;
use Svmpforge\ProductSync\Admin\ProductScreen;
use Svmpforge\ProductSync\Rest\Admin\ConflictController;
use Svmpforge\ProductSync\Rest\Admin\DashboardController;
use Svmpforge\ProductSync\Rest\Admin\DeliveryController;
use Svmpforge\ProductSync\Rest\Admin\QueueController;
use Svmpforge\ProductSync\Rest\Admin\NetworkController;
use Svmpforge\ProductSync\Rest\Admin\ProductsController;
use Svmpforge\ProductSync\Rest\Admin\ReconcileController;
use Svmpforge\ProductSync\Rest\Admin\JobController;
use Svmpforge\ProductSync\Rest\Admin\NotificationController;
use Svmpforge\ProductSync\Rest\Admin\RulesController;
use Svmpforge\ProductSync\Rest\Admin\SitesController;
use Svmpforge\ProductSync\Rest\Admin\StoreProductsController;
use Svmpforge\ProductSync\Rest\RestApi;
use Svmpforge\ProductSync\Rest\SignedRoutes;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\DbNonceStore;
use Svmpforge\ProductSync\Security\HubSiteKeys;
use Svmpforge\ProductSync\Security\KeyRotation;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Security\Privacy\AuditExporterEraser;
use Svmpforge\ProductSync\Security\Privacy\PolicyText;
use Svmpforge\ProductSync\Security\Secrets;
use Svmpforge\ProductSync\Security\SignedRequestVerifier;
use Svmpforge\ProductSync\Security\Signer;
use Svmpforge\ProductSync\Transport\HttpClient;
use Svmpforge\ProductSync\Transport\SignedClient;
use Svmpforge\ProductSync\Transport\UrlPolicy;

/**
 * Holds the shared service instances. No service locator: classes receive what they need.
 */
final class Plugin {

	/**
	 * Booted instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Time source.
	 *
	 * @var Clock
	 */
	public readonly Clock $clock;

	/**
	 * Role and identity.
	 *
	 * @var RoleManager
	 */
	public readonly RoleManager $roles;

	/**
	 * Encryption of stored keys.
	 *
	 * @var Secrets
	 */
	public readonly Secrets $secrets;

	/**
	 * Local log.
	 *
	 * @var Logger
	 */
	public readonly Logger $logger;

	/**
	 * Request and response signatures.
	 *
	 * @var Signer
	 */
	public readonly Signer $signer;

	/**
	 * Outbound HTTP with the SSRF guard.
	 *
	 * @var HttpClient
	 */
	public readonly HttpClient $http;

	/**
	 * Signed Hub ↔ Node transport.
	 *
	 * @var SignedClient
	 */
	public readonly SignedClient $signed_client;

	/**
	 * Schema migrations.
	 *
	 * @var Migrator
	 */
	public readonly Migrator $migrator;

	/**
	 * Key shared with the Hub (Node role).
	 *
	 * @var NodeCredentials
	 */
	public readonly NodeCredentials $node_credentials;

	/**
	 * Node half of pairing.
	 *
	 * @var NodePairing
	 */
	public readonly NodePairing $node_pairing;

	/**
	 * Hub half of pairing.
	 *
	 * @var HubPairing
	 */
	public readonly HubPairing $hub_pairing;

	/**
	 * Hub registry of stores.
	 *
	 * @var SiteRegistry
	 */
	public readonly SiteRegistry $sites;

	/**
	 * Key rotation, either side.
	 *
	 * @var KeyRotation
	 */
	public readonly KeyRotation $rotation;

	/**
	 * Full snapshots (store).
	 *
	 * @var SnapshotProvider
	 */
	public readonly SnapshotProvider $snapshots;

	/**
	 * Applier (store).
	 *
	 * @var ApplyService
	 */
	public readonly ApplyService $applier;

	/**
	 * Local change capture (store).
	 *
	 * @var DurableCapture
	 */
	public readonly DurableCapture $capture;

	/**
	 * Outbox queue (store).
	 *
	 * @var OutboxRepository
	 */
	public readonly OutboxRepository $outbox;

	/**
	 * Outbox sender (store).
	 *
	 * @var OutboxPusher
	 */
	public readonly OutboxPusher $pusher;

	/**
	 * Event intake (Hub).
	 *
	 * @var EventIntake
	 */
	public readonly EventIntake $intake;

	/**
	 * Canonical product state (Hub).
	 *
	 * @var ProductStateRepository
	 */
	public readonly ProductStateRepository $states;

	/**
	 * Global identity map (Hub).
	 *
	 * @var IdentityMap
	 */
	public readonly IdentityMap $identity;

	/**
	 * Global term identity (Hub).
	 *
	 * @var TermMap
	 */
	public readonly TermMap $terms;

	/**
	 * Delivery dispatcher (Hub).
	 *
	 * @var Dispatcher
	 */
	public readonly Dispatcher $dispatcher;

	/**
	 * Delivery lanes (Hub).
	 *
	 * @var LaneRepository
	 */
	public readonly LaneRepository $lanes;

	/**
	 * Circuit breaker, holds and probes (Hub).
	 *
	 * @var LaneHealth
	 */
	public readonly LaneHealth $health;

	/**
	 * Watchdog (Hub).
	 *
	 * @var Watchdog
	 */
	public readonly Watchdog $watchdog;

	/**
	 * Hourly metrics.
	 *
	 * @var Metrics
	 */
	public readonly Metrics $metrics;

	/**
	 * Retry, cancel, replay (Hub).
	 *
	 * @var DeliveryOps
	 */
	public readonly DeliveryOps $delivery_ops;

	/**
	 * Reconciliation (Hub).
	 *
	 * @var Reconciler
	 */
	public readonly Reconciler $reconciler;

	/**
	 * Two-way conflicts (Hub).
	 *
	 * @var ConflictService
	 */
	public readonly ConflictService $conflicts;

	/**
	 * Jobs (Hub).
	 *
	 * @var JobRepository
	 */
	public readonly JobRepository $jobs;

	/**
	 * Job worker (Hub).
	 *
	 * @var JobRunner
	 */
	public readonly JobRunner $job_runner;

	/**
	 * Job creation and controls (Hub).
	 *
	 * @var JobService
	 */
	public readonly JobService $job_service;

	/**
	 * Rule documents (Hub).
	 *
	 * @var RuleRepository
	 */
	public readonly RuleRepository $rule_repo;

	/**
	 * Rules in use (Hub).
	 *
	 * @var RuleService
	 */
	public readonly RuleService $rules;

	/**
	 * Relationships (Hub).
	 *
	 * @var RelationshipRepository
	 */
	public readonly RelationshipRepository $relationships;

	/**
	 * Alerts (Hub).
	 *
	 * @var NotificationCenter
	 */
	public readonly NotificationCenter $notifications;

	/**
	 * Audit log writer.
	 *
	 * @var AuditLogger
	 */
	public readonly AuditLogger $audit_logger;

	/**
	 * Self-healing snapshots (Hub).
	 *
	 * @var SnapshotRequester
	 */
	public readonly SnapshotRequester $healer;

	/**
	 * Node → Hub heartbeat.
	 *
	 * @var NodeHeartbeat
	 */
	public readonly NodeHeartbeat $node_heartbeat;

	/**
	 * Build the services.
	 */
	private function __construct() {
		$this->clock        = new SystemClock();
		$this->roles        = new RoleManager();
		$this->secrets      = Secrets::fromEnvironment();
		$this->logger       = new Logger( $this->clock );
		$this->audit_logger = new AuditLogger( $this->clock, $this->roles );
		$this->logger->setAuditLogger( $this->audit_logger );
		$this->signer           = new Signer( $this->clock );
		$this->http             = new HttpClient( UrlPolicy::fromEnvironment() );
		$this->signed_client    = new SignedClient( $this->http, $this->signer );
		$this->migrator         = new Migrator();
		$this->node_credentials = new NodeCredentials( $this->secrets, $this->roles );
		$this->node_heartbeat   = new NodeHeartbeat( $this->node_credentials, $this->roles, $this->signed_client );

		$ulid = new Ulid( $this->clock );

		// Services are cheap to build; whether a role's routes exist is decided per request in RestApi.
		$this->node_pairing = new NodePairing( new PairingStore(), $this->secrets, $this->roles, $this->node_credentials, $this->clock, $ulid, $this->logger );
		$this->hub_pairing  = new HubPairing( $this->http, $this->secrets, $this->roles, $this->clock, $ulid, $this->logger );
		$this->sites        = new SiteRegistry( $this->secrets, $this->clock );
		$this->rotation     = new KeyRotation( $this->sites, $this->node_credentials, $this->roles, $this->signed_client, $ulid, $this->logger );

		$builder             = new SnapshotBuilder();
		$this->outbox        = new OutboxRepository( $this->clock, $ulid );
		$edits               = new CopyEdits( $builder );
		$this->capture       = new DurableCapture( $this->outbox, $builder, $this->roles, $this->clock, $edits );
		$this->pusher        = new OutboxPusher( $this->outbox, $this->node_credentials, $this->roles, $this->signed_client, $this->clock, $ulid, $this->logger );
		$this->states        = new ProductStateRepository( $this->clock );
		$this->identity      = new IdentityMap( $this->clock, $ulid );
		$this->metrics       = new Metrics( $this->clock );
		$this->healer        = new SnapshotRequester( $this->states, $this->identity, $this->sites, $this->signed_client, $this->logger );
		$this->terms         = new TermMap( $this->clock, $ulid );
		$this->lanes         = new LaneRepository( $this->clock );
		$this->health        = new LaneHealth( $this->lanes, $this->sites, $this->signed_client, $this->clock, $this->logger );
		$this->watchdog      = new Watchdog( $this->health, $this->clock, $this->logger );
		$this->delivery_ops  = new DeliveryOps( $this->lanes, $this->clock, $this->logger );
		$this->notifications = new NotificationCenter( $this->secrets, $this->clock, $ulid, $this->audit_logger );
		$this->reconciler    = new Reconciler( $this->sites, $this->signed_client, $this->identity, $this->states, $this->clock, $ulid, $this->logger, $this->metrics );
		$this->rule_repo     = new RuleRepository( $this->clock, $ulid );
		$this->rules         = new RuleService( $this->rule_repo, $this->terms, $this->clock );
		$this->conflicts     = new ConflictService( $this->states, $this->clock, $ulid );
		$this->intake        = new EventIntake( $this->identity, $this->states, new RelationshipRepository(), $this->clock, $ulid, $this->metrics, $this->conflicts, $this->rules );
		$this->relationships = new RelationshipRepository();
		$this->dispatcher    = new Dispatcher( new PayloadBuilder( $this->states, $this->identity, $this->terms, $this->rules, $this->relationships ), $this->identity, $this->terms, $this->sites, $this->healer, $this->signed_client, $this->clock, $this->logger, $this->lanes, new LaneScheduler(), $this->health, $this->metrics, $this->conflicts );
		$this->jobs          = new JobRepository( $this->clock, $ulid );
		$this->job_runner    = new JobRunner( $this->jobs, $this->identity, $this->states, $this->sites, $this->signed_client, $this->lanes, $this->clock, $ulid, $this->logger, $this->reconciler );
		$this->job_service   = new JobService( $this->jobs, $this->relationships, $this->logger );
		$this->snapshots     = new SnapshotProvider( $builder );
		$inbox               = new Inbox( $this->clock );
		$this->applier       = new ApplyService( $inbox, new ProductApplier( $edits ), new StockApplier( $inbox ), new MediaApplier( UrlPolicy::fromEnvironment(), $edits ), $this->roles, $this->capture );
	}

	/**
	 * `plugins_loaded` callback.
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}

		$requirements = Requirements::fromEnvironment();
		if ( ! $requirements->met() ) {
			add_action(
				'admin_notices',
				static function () use ( $requirements ): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					printf(
						'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
						esc_html__( 'Svmpforge Product Sync is inactive.', 'svmpforge-product-sync-for-woocommerce' ),
						esc_html( implode( ' ', $requirements->problems() ) )
					);
				}
			);
			return;
		}

		self::$instance = new self();
		self::$instance->register();
	}

	/**
	 * Booted instance, or null before `plugins_loaded` or when requirements are not met.
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * What the Hub knows about this store's products.
	 */
	public function networkStatus(): NetworkStatus {
		return new NetworkStatus( $this->roles, $this->node_credentials, $this->signed_client );
	}

	/**
	 * Products read model on the Hub.
	 */
	public function productView(): ProductView {
		return new ProductView( $this->states, $this->identity, $this->sites, $this->relationships, $this->rules, $this->rule_repo );
	}

	/**
	 * Hook services into WordPress.
	 */
	private function register(): void {
		if ( $this->migrator->needsMigration( $this->roles->role() ) ) {
			$this->migrator->migrate( $this->roles->role() );
		}

		$nonces = new DbNonceStore( $this->clock );
		$signed = new SignedRoutes(
			$this->signer,
			new SignedRequestVerifier( $this->signer, $this->node_credentials, $nonces ),
			new SignedRequestVerifier( $this->signer, new HubSiteKeys( $this->secrets ), $nonces )
		);
		( new RestApi(
			$this->roles,
			$signed,
			$this->clock,
			$this->node_pairing,
			$this->hub_pairing,
			$this->rotation,
			$this->sites,
			new SitesController( $this->sites, $this->hub_pairing, $this->rotation, $this->signed_client, $this->logger, $this->delivery_ops ),
			new ConnectionController( $this->node_pairing, $this->node_credentials, $this->roles, $this->rotation, $this->node_heartbeat, $this->logger, $this->signed_client ),
			new SetupController( $this->roles, $this->secrets, $this->migrator, $this->node_credentials, $this->logger ),
			new ConnectController( $this->roles, $this->http, $this->node_credentials, $this->sites ),
			$this->intake,
			$this->snapshots,
			$this->applier,
			new DigestProvider( new SnapshotBuilder() ),
			new ExportService( new SnapshotBuilder(), $this->clock, new Ulid( $this->clock ) ),
			new IntakeLimiter(),
			$this->reset()
		) )->register();

		if ( is_admin() ) {
			( new AdminUi( $this->roles ) )->register();
			if ( $this->roles->role()->isNode() ) {
				( new ProductListScreen( $this->roles, $this->networkStatus() ) )->register();
				( new ProductScreen( $this->networkStatus() ) )->register();
				( new AdminBarStatus( $this->node_credentials ) )->register();
			}
		}
		add_action(
			'rest_api_init',
			function () use ( $signed ): void {
				if ( $this->roles->role()->isHub() ) {
					( new ProductsController( $this->productView(), new ProductCompare( $this->states, $this->identity, $this->sites, $this->relationships, $this->rules, $this->signed_client ), $this->reconciler, $this->delivery_ops, $this->identity, $this->states, $this->relationships, $this->rule_repo, $this->rules, $signed, $this->logger ) )->routes();
					( new DeliveryController( $this->delivery_ops, $this->lanes, $this->health, $this->sites, $this->logger, $this->reconciler ) )->routes();
					( new QueueController( new QueueView( $this->lanes ), $this->delivery_ops, $this->reconciler, $this->job_runner, $this->states, $this->logger ) )->routes();
					( new NetworkController( new NetworkView( $this->sites, $this->lanes ) ) )->routes();
					( new ReconcileController( new ReconcileView(), $this->reconciler, $this->job_service, $this->relationships, $this->logger ) )->routes();
					( new ConflictController( $this->conflicts, $this->logger ) )->routes();
					( new JobController( $this->jobs, $this->job_service ) )->routes();
					( new DashboardController( $this->jobs ) )->routes();
					( new NotificationController( $this->notifications ) )->routes();
					( new RulesController( $this->relationships, $this->rule_repo, $this->rules, $this->states, $this->sites, new Ulid( $this->clock ), $this->logger ) )->routes();
					( new SyncController( $this->roles, $this->sites, $this->relationships, $this->job_service, $this->selfStore(), new SyncPlanner( $this->roles, $this->sites, $this->relationships, $this->rule_repo, $this->rules, $this->job_service, $this->jobs, $this->selfStore(), $this->signed_client, $this->logger, new Ulid( $this->clock ) ), $this->lanes ) )->routes();
				}
				if ( $this->roles->role()->isNode() ) {
					( new StoreProductsController( $this->networkStatus(), $this->logger ) )->routes();
				}
				( new RunController( $this->roles, $this->job_runner, $this->dispatcher, $this->health, $this->logger ) )->routes();
				( new ResetController( $this->reset() ) )->routes();
			}
		);

		// Change capture runs on stores only (canonical spec §5.4).
		if ( $this->roles->role()->isNode() ) {
			( new ProductListener( $this->capture ) )->register();
			( new StockListener( $this->capture, $this->outbox ) )->register();
		}
		add_action( DurableCapture::PUSH_HOOK, array( $this->pusher, 'push' ) );
		add_action( DurableCapture::PUSH_NOW_HOOK, array( $this->pusher, 'push' ) );
		add_action( DurableCapture::SWEEP_HOOK, array( $this->capture, 'sweep' ) );
		add_action( Apply\CopyRemoval::PURGE_HOOK, array( new Apply\CopyRemoval(), 'purge' ) );
		add_action( Apply\CopyUnpublisher::HOOK, fn () => ( new Apply\CopyUnpublisher() )->run() );
		add_action( Apply\ImageSizes::HOOK, array( Apply\ImageSizes::class, 'run' ) );
		add_filter( 'wc_product_pre_lock_on_sku', array( ApplyService::class, 'skuLock' ) );
		add_action( EventIntake::HEAL_HOOK, array( $this->healer, 'heal' ) );
		add_action( Dispatcher::HOOK, array( $this->dispatcher, 'run' ) );
		add_action( Dispatcher::HOOK . '_now', array( $this->dispatcher, 'run' ) );
		add_action(
			'svmp_dispatch_live',
			function (): void {
				if ( ! $this->roles->role()->isHub() ) {
					return;
				}
				static $running = false;
				if ( $running ) {
					return;
				}
				$running = true;
				try {
					$this->dispatcher->run( 20, 12 );
				} finally {
					$running = false;
				}
			}
		);
		// Job pages count what was just sent; the job worker recounts after its own steps.
		add_action( Dispatcher::HOOK, array( $this->job_runner, 'refresh' ), 20 );
		add_action( Dispatcher::HOOK . '_now', array( $this->job_runner, 'refresh' ), 20 );
		add_action( JobRunner::HOOK, array( $this->job_runner, 'run' ) );
		add_action( JobRunner::HOOK . '_tick', array( $this->job_runner, 'run' ) );
		add_action( 'svmp_watchdog_ran', array( $this->job_runner, 'detectStalled' ) );
		add_action(
			'svmp_watchdog_ran',
			function (): void {
				if ( $this->roles->role()->isHub() ) {
					$this->states->backfillTitles( 2000 );
				}
			}
		);
		add_action( Watchdog::HOOK, fn () => $this->watchdog->run( true ) );
		add_action( MetricsSampler::HOOK, fn () => ( new MetricsSampler( $this->metrics ) )->sample() );
		add_action( 'svmp_heartbeat_received', fn ( $site ) => $this->metrics->count( 'heartbeats', (string) $site ) );
		add_action( NotificationCenter::SEND_HOOK, array( $this->notifications, 'send' ), 10, 3 );
		// The triggers listen to Hub actions only, so they are inert on a store.
		$triggers = new NotificationTriggers( $this->notifications, $this->sites, $this->clock );
		$triggers->register();
		add_action( 'svmp_watchdog_ran', array( $triggers, 'checkOffline' ) );
		add_action( Reconciler::HOOK, fn () => $this->reconciler->nightly() );
		add_action( Reconciler::CONTINUE_HOOK, fn () => $this->reconciler->nightly() );
		add_action( Cleanup::HOOK, fn () => ( new Cleanup( $this->roles, $this->clock ) )->run() );
		add_action( Cleanup::CONTINUE_HOOK, fn () => ( new Cleanup( $this->roles, $this->clock ) )->run() );
		// The watchdog also runs on Hub admin calls and heartbeat intake, without probes (spec §18.2).
		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, $request ) {
				$route = $request instanceof \WP_REST_Request ? $request->get_route() : '';
				if ( ( str_starts_with( $route, '/svmp/v1/admin/' ) || '/svmp/v1/hub/heartbeat' === $route ) && $this->roles->role()->isHub() ) {
					$this->watchdog->runIfDue( false );
				}
				return $result;
			},
			10,
			3
		);
		( new PolicyText() )->register();
		( new AuditExporterEraser() )->register();

		( new SiteHealth( $this->roles, $this->secrets, $this->migrator, $this->node_credentials ) )->register();

		add_action( 'svmp_pairing_confirm', array( $this, 'confirmPairing' ) );
		add_action( NodeHeartbeat::HOOK, array( $this->node_heartbeat, 'send' ) );
		add_action( 'svmp_purge_nonces', array( $nonces, 'purgeExpired' ) );
		add_action( 'action_scheduler_init', array( $this, 'scheduleRecurring' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'svmp', new Command( $this ) );
			\WP_CLI::add_command( 'svmp pair', new PairCommand( $this ) );
			\WP_CLI::add_command( 'svmp sites', new SitesCommand( $this ) );
			\WP_CLI::add_command( 'svmp relationships', new RelationshipsCommand( $this ) );
			\WP_CLI::add_command( 'svmp lanes', new LanesCommand( $this ) );
			\WP_CLI::add_command( 'svmp product-rules', new ProductRulesCommand( $this ) );
			\WP_CLI::add_command( 'svmp rules', new RulesCommand( $this ) );
			\WP_CLI::add_command( 'svmp copies', new CopiesCommand( $this ) );
			\WP_CLI::add_command( 'svmp jobs', new JobsCommand( $this ) );
			$queue = new QueueCommand( $this );
			\WP_CLI::add_command( 'svmp queue', $queue );
			\WP_CLI::add_command( 'svmp retry', array( $queue, 'retry' ) );
			\WP_CLI::add_command( 'svmp replay', array( $queue, 'replay' ) );
			\WP_CLI::add_command( 'svmp approve', array( $queue, 'approve' ) );
			\WP_CLI::add_command( 'svmp conflicts', new ConflictsCommand( $this ) );
			\WP_CLI::add_command( 'svmp reconcile', array( $queue, 'reconcile' ) );
			$inspect = new InspectCommand( $this );
			\WP_CLI::add_command( 'svmp events', array( $inspect, 'events' ) );
			\WP_CLI::add_command( 'svmp state', array( $inspect, 'state' ) );
		}
	}

	/** When the recurring actions were last checked, and for which role (`time|role`). */
	public const SCHEDULES_CHECKED = 'svmp_schedules_checked';

	/**
	 * Recurring maintenance actions. Checked every 10 minutes and whenever the role changes, not
	 * on every request (each check is a query per action), and duplicates are removed: Action
	 * Scheduler adds a recurring action's next run only after the current one completes, so a
	 * check in that gap could start a second series.
	 */
	public function scheduleRecurring(): void {
		$role         = $this->roles->role()->value;
		[ $at, $was ] = array_pad( explode( '|', (string) get_option( self::SCHEDULES_CHECKED, '' ), 2 ), 2, '' );
		if ( $was === $role && time() - (int) $at < 10 * MINUTE_IN_SECONDS ) {
			return;
		}
		update_option( self::SCHEDULES_CHECKED, time() . '|' . $role, true );
		$this->node_heartbeat->schedule();
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( Dispatcher::HOOK, array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, Dispatcher::HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( JobRunner::HOOK . '_tick', array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, JobRunner::HOOK . '_tick', array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( Watchdog::HOOK, array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, Watchdog::HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isNode() ) {
			// Safety nets: the push is normally queued as soon as a change is ready.
			if ( ! as_has_scheduled_action( DurableCapture::PUSH_HOOK, array(), Core\Deactivator::GROUP ) ) {
				as_schedule_recurring_action( time() + 60, 60, DurableCapture::PUSH_HOOK, array(), Core\Deactivator::GROUP, true );
			}
			if ( ! as_has_scheduled_action( DurableCapture::SWEEP_HOOK, array(), Core\Deactivator::GROUP ) ) {
				as_schedule_recurring_action( time() + 300, 300, DurableCapture::SWEEP_HOOK, array(), Core\Deactivator::GROUP, true );
			}
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( MetricsSampler::HOOK, array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 3600, 3600, MetricsSampler::HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( Reconciler::HOOK, array(), Core\Deactivator::GROUP ) ) {
			// Nightly at 02:00 UTC, so it runs outside most stores' busy hours (spec §7).
			as_schedule_cron_action( time(), '0 2 * * *', Reconciler::HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && $this->roles->role()->isHub() && ! as_has_scheduled_action( NotificationCenter::DIGEST_HOOK, array(), Core\Deactivator::GROUP ) ) {
			as_schedule_cron_action( time(), '0 7 * * *', NotificationCenter::DIGEST_HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( Cleanup::HOOK, array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 3600, DAY_IN_SECONDS, Cleanup::HOOK, array(), Core\Deactivator::GROUP, true );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'svmp_purge_nonces', array(), Core\Deactivator::GROUP ) ) {
			as_schedule_recurring_action( time() + 300, 900, 'svmp_purge_nonces', array(), Core\Deactivator::GROUP, true );
		}
		if ( class_exists( '\ActionScheduler' ) && function_exists( 'as_get_scheduled_actions' ) ) {
			foreach ( array( Dispatcher::HOOK, JobRunner::HOOK . '_tick', Watchdog::HOOK, DurableCapture::PUSH_HOOK, DurableCapture::SWEEP_HOOK, MetricsSampler::HOOK, Cleanup::HOOK, 'svmp_purge_nonces', NodeHeartbeat::HOOK ) as $hook ) {
				$ids = as_get_scheduled_actions(
					array(
						'hook'     => $hook,
						'group'    => Core\Deactivator::GROUP,
						'status'   => \ActionScheduler_Store::STATUS_PENDING,
						'per_page' => 10,
						'orderby'  => 'date',
						'order'    => 'ASC',
					),
					'ids'
				);
				foreach ( array_slice( array_map( 'intval', (array) $ids ), 1 ) as $extra ) {
					\ActionScheduler::store()->cancel_action( $extra );
				}
			}
		}
	}

	/**
	 * Start over on this website.
	 */
	public function reset(): Core\Reset {
		return new Core\Reset( $this->roles, $this->sites, $this->node_credentials, $this->signed_client );
	}

	/**
	 * The Hub's own shop as a store of its network.
	 */
	public function selfStore(): SelfStore {
		return new SelfStore( $this->roles, $this->migrator, $this->node_pairing, $this->hub_pairing, $this->node_credentials, $this->sites, $this->signed_client, $this->logger );
	}

	/**
	 * Async step of pairing: the Node proves the new key to the Hub.
	 *
	 * @param string $pair_id Pairing ID.
	 */
	public function confirmPairing( string $pair_id ): void {
		try {
			$this->node_pairing->confirm( $pair_id, $this->signed_client );
			$this->node_heartbeat->schedule();
		} catch ( SyncException $e ) {
			$this->logger->error( 'Pairing confirmation failed.', array( 'pair_id' => $pair_id ), 'pairing', $e->error->value );
		}
	}
}
