<?php
/**
 * Stocker - Setup wizard page.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;
use Stocker\Domain\Unit;
use Stocker\Integration\Logger;
use Stocker\Notifications\LowStockNotifier;
use Stocker\Setup\ActivationRedirect;
use Stocker\Setup\ExampleData;
use Stocker\Setup\SetupState;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The setup wizard at `admin.php?page=stocker-setup` (R18, UX §6): a hidden page that prints its own minimal,
 * full-screen document (no admin menu or toolbar), like WooCommerce's own setup. Its script is `client/setup/`.
 *
 * @since 1.1.0
 */
final class SetupPage implements Registrable {

	public const SLUG = ActivationRedirect::PAGE;

	public const SCRIPT_HANDLE = 'stocker-setup';

	/**
	 * Constructor.
	 *
	 * @param BuildAssets      $build    Build assets.
	 * @param SetupState       $state    Wizard state.
	 * @param ExampleData      $example  Perfume example.
	 * @param LowStockNotifier $notifier Low stock email status.
	 */
	public function __construct(
		private readonly BuildAssets $build,
		private readonly SetupState $state,
		private readonly ExampleData $example,
		private readonly LowStockNotifier $notifier
	) {
	}

	/**
	 * Hooks the hidden page and the full-screen render.
	 *
	 * @since 1.1.0
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_render' ) );
	}

	/**
	 * Registers the page without a menu entry, so core accepts the URL for users with the capability.
	 *
	 * @since 1.1.0
	 */
	public function register_menu(): void {
		add_submenu_page( 'options.php', __( 'Stocker setup', 'kishkin-stocker' ), __( 'Stocker setup', 'kishkin-stocker' ), 'manage_woocommerce', self::SLUG, '__return_null' );
	}

	/**
	 * Prints the wizard document and stops, when this request is for it and the user may manage WooCommerce; any other
	 * user falls through to core's own "not allowed" screen.
	 *
	 * @since 1.1.0
	 */
	public function maybe_render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the page slug only, like core's own admin routing.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( self::SLUG !== $page || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$this->render();
		exit;
	}

	/**
	 * Prints the document.
	 *
	 * @since 1.1.0
	 */
	public function render(): void {
		$this->enqueue();

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		}

		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta http-equiv="Content-Type" content="text/html; charset=<?php echo esc_attr( (string) get_option( 'blog_charset' ) ); ?>">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html__( 'Stocker setup', 'kishkin-stocker' ); ?></title>
		<?php
		// The page skips `admin_enqueue_scripts`, which is what unhooks core's deprecated emoji style printer.
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		wp_print_styles();
		wp_print_head_scripts();
		?>
</head>
<body class="wp-core-ui stocker-setup<?php echo is_rtl() ? ' rtl' : ''; ?>">
	<div id="stocker-setup-root" class="stocker-setup-app">
		<p class="stocker-setup__fallback"><?php echo esc_html__( 'Loading the setup…', 'kishkin-stocker' ); ?></p>
	</div>
		<?php wp_print_footer_scripts(); ?>
</body>
</html>
		<?php
	}

	/**
	 * Enqueues the wizard bundle and the admin styles it builds on.
	 */
	private function enqueue(): void {
		$asset = $this->build->asset( 'setup' );

		wp_enqueue_style( 'common' );
		wp_enqueue_style( 'forms' );
		wp_enqueue_style( 'buttons' );
		wp_enqueue_style( 'colors' );
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->build->url( 'setup.js' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.stockerSetup = ' . $this->build->inline_json( $this->boot() ) . ';', 'before' );
		wp_enqueue_style( self::SCRIPT_HANDLE, $this->build->url( 'setup.css' ), array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'kishkin-stocker' );
	}

	/**
	 * What the wizard needs before its first render.
	 *
	 * @return array<string, mixed>
	 */
	private function boot(): array {
		$low_stock = array(
			'enabled'      => false,
			'recipient'    => '',
			'settings_url' => admin_url( 'admin.php?page=wc-settings&tab=email' ),
		);

		try {
			$low_stock = $this->notifier->email_status();
		} catch ( Throwable $e ) {
			Logger::error( 'Could not read the low stock email status for the setup wizard', $e );
		}

		return array(
			'restNamespace' => 'stocker/v1',
			'brand'         => Brand::payload(),
			'locale'        => BootPayload::to_bcp47( get_user_locale() ),
			'units'         => Unit::payload(),
			'state'         => $this->state->get(),
			'example'       => $this->example->state(),
			'lowStock'      => $low_stock,
			'urls'          => array(
				'overview'    => admin_url( 'admin.php?page=' . AdminMenu::SLUG ),
				'components'  => admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=stock&view=items' ),
				'movements'   => admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=stock&view=history' ),
				'item'        => admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=stock&view=item&id=' ),
				'products'    => admin_url( 'edit.php?post_type=product' ),
				'newProduct'  => admin_url( 'post-new.php?post_type=product' ),
				'editProduct' => admin_url( 'post.php?action=edit&post=' ),
			),
		);
	}
}
