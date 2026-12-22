<?php
/**
 * Service container and bootstrap.
 *
 * @package Repeatwright
 */

namespace Repeatwright;

defined( 'ABSPATH' ) || exit;

use Repeatwright\Admin\Assets;
use Repeatwright\Admin\Exports;
use Repeatwright\Admin\Menu;
use Repeatwright\Admin\Notices;
use Repeatwright\Admin\PrivacyPolicy;
use Repeatwright\Aggregation\CustomerIdentity;
use Repeatwright\Aggregation\IncrementalUpdater;
use Repeatwright\Aggregation\OrderReader;
use Repeatwright\Aggregation\StatsBuilder;
use Repeatwright\Cli\Commands;
use Repeatwright\Db\CohortRepository;
use Repeatwright\Db\CustomerRepository;
use Repeatwright\Db\EmailRepository;
use Repeatwright\Db\Schema;
use Repeatwright\Db\SegmentRepository;
use Repeatwright\Email\DigestMailer;
use Repeatwright\Email\Sender;
use Repeatwright\Email\Unsubscribe;
use Repeatwright\Integrations\OrderEditBox;
use Repeatwright\Integrations\PrivacyErasure;
use Repeatwright\Integrations\SegmentCoupon;
use Repeatwright\Integrations\UsersListColumn;
use Repeatwright\Jobs\EmailBatchJob;
use Repeatwright\Jobs\Lock;
use Repeatwright\Jobs\NightlyJob;
use Repeatwright\Jobs\Queue;
use Repeatwright\Jobs\RecalcManager;
use Repeatwright\Jobs\WeeklyDigestJob;
use Repeatwright\Reports\Cohorts;
use Repeatwright\Reports\Overview;
use Repeatwright\Reports\WeeklyDigest;
use Repeatwright\Rest\CustomersController;
use Repeatwright\Rest\EmailsController;
use Repeatwright\Rest\OverviewController;
use Repeatwright\Rest\SegmentsController;
use Repeatwright\Rest\SettingsController;
use Repeatwright\Rfm\Scorer;
use Repeatwright\Segments\Compiler;
use Repeatwright\Segments\Membership;
use Repeatwright\Services\CsvExporter;
use Repeatwright\Services\Settings;


/**
 * Tiny container: lazily builds services and wires hooks.
 */
final class Plugin {

	const HOOK_UPDATE_CUSTOMER = 'repeatwright_update_customer';

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Services.
	 *
	 * @var array<string,object>
	 */
	private $services = array();

	/**
	 * Identities of orders being trashed or deleted, keyed by order id: captured while the order
	 * still exists, used once it is gone.
	 *
	 * @var array<int, array{user_id:int,key:string}>
	 */
	private $removing = array();

	/**
	 * Singleton.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Get a service.
	 *
	 * @param string $class_name Class.
	 * @return mixed
	 */
	public function get( string $class_name ) {
		if ( ! isset( $this->services[ $class_name ] ) ) {
			$this->services[ $class_name ] = $this->make( $class_name );
		}
		return $this->services[ $class_name ];
	}

	/**
	 * Replace a service (tests).
	 *
	 * @param string $class_name Class.
	 * @param object $service Service.
	 */
	public function set( string $class_name, $service ): void {
		$this->services[ $class_name ] = $service;
	}

	/**
	 * Build.
	 *
	 * @param string $class_name Class.
	 * @return mixed
	 */
	private function make( string $class_name ) {
		switch ( $class_name ) {
			case CustomerIdentity::class:
				return new CustomerIdentity( $this->get( Settings::class ) );
			case OrderReader::class:
				return new OrderReader( $this->get( Settings::class ) );
			case StatsBuilder::class:
				return new StatsBuilder( $this->get( CustomerIdentity::class ), $this->get( CustomerRepository::class ), $this->get( Settings::class ) );
			case Scorer::class:
				return new Scorer( $this->get( CustomerRepository::class ), $this->get( Settings::class ) );
			case IncrementalUpdater::class:
				return new IncrementalUpdater( $this->get( OrderReader::class ), $this->get( StatsBuilder::class ), $this->get( CustomerIdentity::class ), $this->get( CustomerRepository::class ), $this->get( Scorer::class ) );
			case Membership::class:
				return new Membership( $this->get( SegmentRepository::class ), $this->get( Compiler::class ) );
			case Overview::class:
				return new Overview( $this->get( Settings::class ) );
			case WeeklyDigest::class:
				return new WeeklyDigest( $this->get( Settings::class ), $this->get( OrderReader::class ), $this->get( StatsBuilder::class ) );
			case DigestMailer::class:
				return new DigestMailer( $this->get( Settings::class ) );
			case WeeklyDigestJob::class:
				return new WeeklyDigestJob( $this->get( WeeklyDigest::class ), $this->get( DigestMailer::class ), $this->get( Settings::class ) );
			case Cohorts::class:
				return new Cohorts( $this->get( CohortRepository::class ) );
			case Unsubscribe::class:
				return new Unsubscribe( $this->get( CustomerRepository::class ) );
			case Sender::class:
				return new Sender( $this->get( EmailRepository::class ), $this->get( CustomerRepository::class ), $this->get( SegmentRepository::class ), $this->get( Membership::class ), $this->get( Settings::class ) );
			case RecalcManager::class:
				return new RecalcManager( $this->get( OrderReader::class ), $this->get( StatsBuilder::class ), $this->get( CustomerRepository::class ), $this->get( Scorer::class ), $this->get( Membership::class ), $this->get( CohortRepository::class ), $this->get( Settings::class ) );
			case NightlyJob::class:
				return new NightlyJob( $this->get( RecalcManager::class ), $this->get( EmailRepository::class ), $this->get( Settings::class ) );
			case EmailBatchJob::class:
				return new EmailBatchJob( $this->get( Sender::class ), $this->get( EmailRepository::class ), $this->get( Settings::class ) );
			case CsvExporter::class:
				return new CsvExporter( $this->get( CustomerRepository::class ) );
			case SegmentCoupon::class:
				return new SegmentCoupon( $this->get( CustomerRepository::class ) );
			case UsersListColumn::class:
				return new UsersListColumn( $this->get( CustomerRepository::class ) );
			case OrderEditBox::class:
				return new OrderEditBox( $this->get( CustomerRepository::class ) );
			case PrivacyErasure::class:
				return new PrivacyErasure( $this->get( CustomerRepository::class ), $this->get( EmailRepository::class ), $this->get( SegmentRepository::class ) );
			case OverviewController::class:
				return new OverviewController( $this->get( Overview::class ), $this->get( Cohorts::class ), $this->get( RecalcManager::class ), $this->get( OrderReader::class ) );
			case CustomersController::class:
				return new CustomersController( $this->get( CustomerRepository::class ), $this->get( SegmentRepository::class ), $this->get( SegmentCoupon::class ), $this->get( OrderReader::class ) );
			case SegmentsController::class:
				return new SegmentsController( $this->get( SegmentRepository::class ), $this->get( Membership::class ), $this->get( Compiler::class ), $this->get( CustomerRepository::class ), $this->get( SegmentCoupon::class ) );
			case EmailsController::class:
				return new EmailsController( $this->get( EmailRepository::class ), $this->get( Sender::class ), $this->get( EmailBatchJob::class ), $this->get( SegmentRepository::class ) );
			case SettingsController::class:
				return new SettingsController( $this->get( Settings::class ), $this->get( Scorer::class ), $this );
			case Assets::class:
				return new Assets( $this->get( Settings::class ), $this->get( RecalcManager::class ) );
			case Notices::class:
				return new Notices( $this->get( CustomerRepository::class ) );
			case Exports::class:
				return new Exports( $this->get( CsvExporter::class ), $this->get( Compiler::class ), $this->get( SegmentRepository::class ) );
			case Commands::class:
				return new Commands( $this );
			default:
				return new $class_name();
		}
	}

	/**
	 * Wire hooks.
	 */
	private function boot(): void {
		Schema::maybe_upgrade();

		$this->get( RecalcManager::class )->register_hooks();
		$this->get( NightlyJob::class )->register_hooks();
		$this->get( EmailBatchJob::class )->register_hooks();
		$this->get( WeeklyDigestJob::class )->register_hooks();
		$this->get( Unsubscribe::class )->register_hooks();
		$this->get( PrivacyErasure::class )->register_hooks();

		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_saved' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_changed' ), 20 );
		add_action( 'woocommerce_new_order', array( $this, 'on_order_changed' ), 20 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_changed' ), 20 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'on_refund_deleted' ), 20, 2 );
		// Trash and delete: the customer is captured while the order still exists and rebuilt once
		// it is gone. WooCommerce's CRUD fires the first four (HPOS and legacy storage); legacy
		// storage's "Move to Trash" link and wp_delete_post() only fire the post hooks.
		add_action( 'woocommerce_before_trash_order', array( $this, 'before_order_removed' ), 5, 2 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'before_order_removed' ), 5, 2 );
		add_action( 'woocommerce_trash_order', array( $this, 'after_order_removed' ), 20 );
		add_action( 'woocommerce_delete_order', array( $this, 'after_order_removed' ), 20 );
		add_action( 'wp_trash_post', array( $this, 'before_post_removed' ), 5 );
		add_action( 'before_delete_post', array( $this, 'before_post_removed' ), 5 );
		add_action( 'trashed_post', array( $this, 'after_order_removed' ), 20 );
		add_action( 'deleted_post', array( $this, 'after_order_removed' ), 20 );
		add_action( 'untrashed_post', array( $this, 'on_post_untrashed' ), 20 );
		add_action(
			self::HOOK_UPDATE_CUSTOMER,
			function ( $order_id ) {
				$this->get( IncrementalUpdater::class )->update_from_order( (int) $order_id );
			}
		);
		add_action(
			IncrementalUpdater::HOOK,
			function () {
				$this->get( IncrementalUpdater::class )->run_pending();
			}
		);

		if ( is_admin() ) {
			$this->get( Menu::class )->register_hooks();
			$this->get( Assets::class )->register_hooks();
			$this->get( Notices::class )->register_hooks();
			$this->get( UsersListColumn::class )->register_hooks();
			$this->get( OrderEditBox::class )->register_hooks();
			$this->get( PrivacyPolicy::class )->register_hooks();
			$this->get( Exports::class )->register_hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->get( Commands::class )->register();
		}
	}

	/**
	 * REST.
	 */
	public function register_rest(): void {
		foreach ( array( OverviewController::class, CustomersController::class, SegmentsController::class, EmailsController::class, SettingsController::class ) as $controller ) {
			$this->get( $controller )->register_routes();
		}
	}

	/**
	 * Settings changed: drop cached settings-dependent services.
	 */
	public function on_settings_saved(): void {
		Settings::flush();
		unset( $this->services[ CustomerIdentity::class ], $this->services[ OrderReader::class ], $this->services[ StatsBuilder::class ], $this->services[ Scorer::class ], $this->services[ IncrementalUpdater::class ], $this->services[ RecalcManager::class ], $this->services[ Sender::class ], $this->services[ Overview::class ], $this->services[ WeeklyDigest::class ], $this->services[ DigestMailer::class ], $this->services[ WeeklyDigestJob::class ] );
	}

	/**
	 * Order changed: update that customer (sync in tests, queued otherwise).
	 *
	 * @param int $order_id Order.
	 */
	public function on_order_changed( $order_id ): void {
		$order_id = (int) $order_id;
		if ( ! $order_id || ! self::tracks_orders() ) {
			return;
		}
		if ( $this->sync_updates( $order_id ) ) {
			$this->get( IncrementalUpdater::class )->update_from_order( $order_id );
			return;
		}
		Queue::cancel_args( self::HOOK_UPDATE_CUSTOMER, array( $order_id ) );
		Queue::enqueue( self::HOOK_UPDATE_CUSTOMER, array( $order_id ), 30 );
	}

	/**
	 * A refund was deleted: its order's net spend changed.
	 *
	 * @param int $refund_id Refund.
	 * @param int $order_id Parent order.
	 */
	public function on_refund_deleted( $refund_id, $order_id ): void {
		$this->on_order_changed( $order_id );
	}

	/**
	 * An order is about to be trashed or deleted: remember whose summary it counts in.
	 *
	 * @param int   $order_id Order.
	 * @param mixed $order Order object when the hook passes one.
	 */
	public function before_order_removed( $order_id, $order = null ): void {
		if ( ! self::tracks_orders() ) {
			return;
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_id() ) {
			return; // Refunds and other order types are not customer orders.
		}
		$identity = $this->get( IncrementalUpdater::class )->identity_of( $order );
		if ( $identity ) {
			$this->removing[ (int) $order->get_id() ] = $identity;
		}
	}

	/**
	 * Legacy (posts) storage: a shop order post is about to be trashed or deleted.
	 *
	 * @param int $post_id Post.
	 */
	public function before_post_removed( $post_id ): void {
		if ( 'shop_order' === get_post_type( (int) $post_id ) ) {
			$this->before_order_removed( (int) $post_id );
		}
	}

	/**
	 * The order is in the trash or gone: rebuild the customer captured before, without it.
	 *
	 * @param int $order_id Order (or post) id.
	 */
	public function after_order_removed( $order_id ): void {
		$order_id = (int) $order_id;
		if ( ! isset( $this->removing[ $order_id ] ) ) {
			return;
		}
		$identity = $this->removing[ $order_id ];
		unset( $this->removing[ $order_id ] );
		if ( $this->sync_updates( $order_id ) ) {
			$this->get( IncrementalUpdater::class )->update_identity( $identity['user_id'], $identity['key'] );
			return;
		}
		IncrementalUpdater::queue( $identity['user_id'], $identity['key'] );
		Queue::enqueue( IncrementalUpdater::HOOK, array(), 30 );
	}

	/**
	 * Legacy storage: restoring an order post from the trash does not fire a status change.
	 *
	 * @param int $post_id Post.
	 */
	public function on_post_untrashed( $post_id ): void {
		if ( 'shop_order' === get_post_type( (int) $post_id ) ) {
			$this->on_order_changed( (int) $post_id );
		}
	}

	/**
	 * Whether order changes update customers. Once the data has been built they do, and during any
	 * full recalculation, the first one included, they are held back until it completes (an order
	 * already read may have changed). Before the first run starts they are ignored: that run reads
	 * every order.
	 */
	private static function tracks_orders(): bool {
		return RecalcManager::is_built() || RecalcManager::running();
	}

	/**
	 * Apply customer updates immediately (tests) instead of through the queue.
	 *
	 * @param int $order_id Order.
	 */
	private function sync_updates( int $order_id ): bool {
		return (bool) apply_filters( 'repeatwright_update_sync', defined( 'REPEATWRIGHT_TESTS' ) && REPEATWRIGHT_TESTS, $order_id );
	}

	/**
	 * Activation.
	 */
	public static function activate(): void {
		Schema::install();
		Settings::ensure_defaults();
		( new SegmentRepository() )->seed_rfm();
		NightlyJob::schedule( (string) Settings::get_all()['nightly_time'] );
		update_option( 'repeatwright_activated_at', time(), false );
	}

	/**
	 * Deactivation: every cron event (including those with arguments), every queued action,
	 * the recalculation state and the batch/email locks go, so reactivation starts clean.
	 */
	public static function deactivate(): void {
		NightlyJob::unschedule();
		WeeklyDigestJob::unschedule();
		foreach ( array( RecalcManager::HOOK, EmailBatchJob::HOOK, self::HOOK_UPDATE_CUSTOMER, IncrementalUpdater::HOOK ) as $hook ) {
			wp_unschedule_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook );
			}
		}
		delete_option( RecalcManager::STATE );
		delete_option( RecalcManager::LOCK );
		Lock::release_all( EmailBatchJob::LOCK_PREFIX );
	}
}
