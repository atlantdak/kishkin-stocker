<?php
/**
 * Stocker - Redirect to the setup wizard after activation.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Setup;

use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the merchant to the setup wizard once, right after activating Stocker (R18). Activation only sets a short
 * transient; the next admin load of a user who may manage WooCommerce consumes it. Nothing is set for a network-wide,
 * bulk or WP-CLI activation, and nothing happens when setup was already skipped or finished.
 *
 * @since 1.1.0
 */
final class ActivationRedirect implements Registrable {

	public const TRANSIENT = 'stocker_activation_redirect';

	public const PAGE = 'stocker-setup';

	/**
	 * How long the flag waits for the next admin load.
	 */
	private const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param SetupState $state Wizard state.
	 */
	public function __construct( private readonly SetupState $state ) {
	}

	/**
	 * Hooks the redirect.
	 *
	 * @since 1.1.0
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * Called by the activation hook: sets the flag unless this is a network-wide, bulk or WP-CLI activation.
	 *
	 * @since 1.1.0
	 *
	 * @param bool      $network_wide Whether the plugin is activated for the whole network.
	 * @param bool|null $bulk         Whether it is one of several plugins activated at once; null reads the request.
	 * @param bool|null $cli          Whether WP-CLI activates it; null reads the environment.
	 */
	public function schedule( bool $network_wide, ?bool $bulk = null, ?bool $cli = null ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress sets `activate-multi` itself on a bulk activation; only its presence is read.
		$bulk ??= isset( $_GET['activate-multi'] );
		$cli  ??= defined( 'WP_CLI' ) && WP_CLI;

		if ( $network_wide || $bulk || $cli ) {
			return;
		}

		set_transient( self::TRANSIENT, '1', self::TTL );
	}

	/**
	 * The wizard URL when this request should go there, consuming the flag. The flag is kept for a user who may not
	 * manage WooCommerce, and dropped without a redirect on AJAX, cron and network-admin requests and when setup is
	 * not pending.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null The URL, or null.
	 */
	public function consume(): ?string {
		if ( false === get_transient( self::TRANSIENT ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return null;
		}

		if ( wp_doing_ajax() || wp_doing_cron() || is_network_admin() ) {
			return null;
		}

		delete_transient( self::TRANSIENT );

		if ( SetupState::PENDING !== $this->state->get()['status'] ) {
			return null;
		}

		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Hooked to `admin_init`.
	 *
	 * @since 1.1.0
	 */
	public function maybe_redirect(): void {
		$url = $this->consume();

		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
}
