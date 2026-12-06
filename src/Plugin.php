<?php
/**
 * Stocker - Plugin lifecycle.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

use Stocker\Checkout\HoldService;
use Stocker\Database\Installer;
use Stocker\Notifications\LowStockNotifier;
use Stocker\Orders\OrderLineReconciler;
use Stocker\Setup\ActivationRedirect;
use Stocker\Stock\MaterializationService;

defined( 'ABSPATH' ) || exit;

/**
 * Boots services once requirements are met and handles activation.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * Shared instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	private function __construct( private readonly Container $container ) {
	}

	/**
	 * Returns the shared instance.
	 *
	 * @since 1.0.0
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self( ServiceProvider::container() );
		}

		return self::$instance;
	}

	/**
	 * Hooked to `plugins_loaded`: checks requirements, then boots or shows a notice.
	 *
	 * @since 1.0.0
	 */
	public static function load(): void {
		$errors = Requirements::check( PHP_VERSION, defined( 'WC_VERSION' ) ? (string) WC_VERSION : null );

		if ( array() !== $errors ) {
			add_action(
				'admin_notices',
				static function () use ( $errors ): void {
					self::render_requirement_notice( $errors );
				}
			);
			return;
		}

		self::instance()->boot();
	}

	/**
	 * Registers all hookable services once.
	 *
	 * @since 1.0.0
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		$this->container->get( Installer::class )->maybe_upgrade();

		foreach ( ServiceProvider::registrables() as $id ) {
			$this->container->get( $id )->register();
		}

		/**
		 * Fires after Stocker registered its services.
		 *
		 * @since 1.0.0
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'stocker_booted', $this );
	}

	/**
	 * Activation hook callback.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide Whether the plugin is activated for the whole network.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::instance()->container->get( Installer::class )->install();
		self::instance()->container->get( ActivationRedirect::class )->schedule( $network_wide );
	}

	/**
	 * Deactivation hook callback: cancels this plugin's scheduled Action Scheduler jobs so none
	 * fire while it is inactive. Action Scheduler (bundled with WooCommerce) may not be loaded by
	 * the time a deactivation hook runs (e.g. WooCommerce was deactivated first), hence the guard.
	 *
	 * @since 1.0.0
	 */
	public static function deactivate(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( HoldService::CLEANUP_HOOK );
		as_unschedule_all_actions( MaterializationService::ASYNC_HOOK );
		as_unschedule_all_actions( MaterializationService::ITEMS_HOOK );
		as_unschedule_all_actions( OrderLineReconciler::REPAIR_HOOK );
		as_unschedule_all_actions( LowStockNotifier::HOOK );
	}

	/**
	 * Returns the service container.
	 *
	 * @since 1.0.0
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Returns the versioned PHP API for add-ons. Call it inside `stocker_booted`.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 */
	public function api(): Api {
		return $this->container->get( Api::class );
	}

	/**
	 * Prints the requirements admin notice.
	 *
	 * @param array $errors Error codes from Requirements::check().
	 *
	 * @phpstan-param list<string> $errors
	 */
	private static function render_requirement_notice( array $errors ): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$messages = array(
			/* translators: %s: minimum PHP version. */
			'php_version'         => sprintf( __( 'Stocker requires PHP %s or newer.', 'kishkin-stocker' ), Requirements::MIN_PHP ),
			'woocommerce_missing' => __( 'Stocker requires WooCommerce to be installed and active.', 'kishkin-stocker' ),
			/* translators: %s: minimum WooCommerce version. */
			'woocommerce_version' => sprintf( __( 'Stocker requires WooCommerce %s or newer.', 'kishkin-stocker' ), Requirements::MIN_WOOCOMMERCE ),
		);

		foreach ( $errors as $code ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $messages[ $code ] ?? $code ) );
		}
	}
}
