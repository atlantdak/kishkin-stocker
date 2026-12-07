<?php
/**
 * Stocker - Stocker context on the add-ons' licence screens.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * The add-ons' licence screens (`admin.php?page=<add-on slug>`, `…-account`) belong to the sales platform's SDK, which
 * ships inside each add-on. The core never calls the SDK; it only recognises those pages by the add-on slug and keeps
 * them inside Stocker: the Stocker menu stays open on Add-ons, a Stocker header with a way back sits above the SDK's
 * form, and the form's buttons take the brand style instead of WordPress grey and blue.
 *
 * @since 1.0.0
 */
final class AddonLicensePages implements Registrable {

	/**
	 * Inline-only style handle.
	 */
	public const STYLE = 'stocker-addon-license';

	/**
	 * Constructor.
	 *
	 * @param Addons $addons The add-on catalogue.
	 */
	public function __construct( private readonly Addons $addons ) {
	}

	/**
	 * Hooks the menu highlight, the header and the styles.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'parent_file', array( $this, 'filter_parent_file' ), 30 );
		add_filter( 'submenu_file', array( $this, 'filter_submenu_file' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		// The SDK strips every admin-notice hook on its licence screens, so the header rides on `in_admin_header`.
		add_action( 'in_admin_header', array( $this, 'render_header' ), PHP_INT_MAX );
	}

	/**
	 * The catalogue add-on whose licence screen a `page` argument names, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $page  The `page` query argument.
	 * @param array  $slugs Add-on slugs.
	 *
	 * @phpstan-param list<string> $slugs
	 */
	public static function addon_for_page( string $page, array $slugs ): ?string {
		foreach ( $slugs as $slug ) {
			if ( $page === $slug || str_starts_with( $page, $slug . '-' ) ) {
				return $slug;
			}
		}

		return null;
	}

	/**
	 * Keeps the Stocker menu open on a licence screen.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $parent_file Parent menu file.
	 * @return mixed
	 */
	public function filter_parent_file( mixed $parent_file ): mixed {
		if ( null === $this->current() ) {
			return $parent_file;
		}

		// The SDK registers its screens as hidden pages (parent ''); right after this filter WordPress looks the page up
		// in the menu again and resets the parent to ''. Mapping the hidden parent to Stocker for this request only
		// keeps the menu open.
		$GLOBALS['_wp_real_parent_file'][''] = AdminMenu::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped to the licence screen request.

		return AdminMenu::SLUG;
	}

	/**
	 * Highlights Stocker › Add-ons on a licence screen.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $submenu_file Submenu file.
	 * @return mixed
	 */
	public function filter_submenu_file( mixed $submenu_file ): mixed {
		return null === $this->current() ? $submenu_file : AdminMenu::SLUG . '&module=addons';
	}

	/**
	 * Adds the brand styles on a licence screen.
	 *
	 * @since 1.0.0
	 */
	public function enqueue(): void {
		if ( null === $this->current() ) {
			return;
		}

		wp_register_style( self::STYLE, false, array(), STOCKER_VERSION );
		wp_enqueue_style( self::STYLE );
		wp_add_inline_style( self::STYLE, AdminAssets::font_faces( plugins_url( 'assets/fonts/', STOCKER_FILE ) ) . self::css() );
	}

	/**
	 * Prints the Stocker header above the SDK's licence form.
	 *
	 * @since 1.0.0
	 */
	public function render_header(): void {
		$slug = $this->current();

		if ( null === $slug ) {
			return;
		}

		$entry = $this->addons->find( $slug );
		$name  = null === $entry ? $slug : $entry['name'];
		$icons = Brand::addon_icons();

		printf(
			'<div class="ks-lic-head" id="stocker-license-head"><a class="ks-lic-head__back" href="%1$s">%2$s</a><div class="ks-lic-head__row">%3$s<div><p class="ks-lic-head__kicker">%4$s</p><h1 class="ks-lic-head__title">%5$s</h1></div></div></div>',
			esc_url( admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=addons' ) ),
			esc_html__( '← Stocker › Add-ons', 'kishkin-stocker' ),
			isset( $icons[ $slug ] ) ? '<img class="ks-lic-head__icon" src="' . esc_url( $icons[ $slug ] ) . '" alt="" width="48" height="48" />' : '',
			esc_html__( 'License', 'kishkin-stocker' ),
			esc_html( $name )
		);
	}

	/**
	 * The add-on whose licence screen is open, or null.
	 */
	private function current(): ?string {
		if ( ! is_admin() || ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the current screen only.
			return null;
		}

		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the current screen only.

		return self::addon_for_page( $page, array_column( $this->addons->catalogue(), 'slug' ) );
	}

	/**
	 * Brand styles for the header and the SDK's forms (`#fs_connect`, the account screen).
	 */
	private static function css(): string {
		return '.ks-lic-head{padding:16px 20px 0 0;color:#141b23}'
			. '.ks-lic-head__back{color:#b85318;font-weight:600;text-decoration:none}'
			. '.ks-lic-head__back:hover{color:#a84a12;text-decoration:underline;text-underline-offset:3px}'
			. '.ks-lic-head__row{display:flex;align-items:center;gap:14px;margin-top:12px}'
			. '.ks-lic-head__icon{width:48px;height:48px;object-fit:contain}'
			. '.ks-lic-head__kicker{margin:0;color:#b85318;font-weight:700;font-size:13px}'
			. '.ks-lic-head__title{margin:0;padding:0;font:400 28px/1.15 "Stocker Display","Arial Rounded MT Bold",system-ui,sans-serif;color:#141b23}'
			. '#fs_connect.fs-anonymous-disabled,#fs_connect{border-radius:16px;overflow:hidden;box-shadow:0 0 0 1px #e6e0d6}'
			// The SDK floats a round, clipped 80px badge half outside the card; here the add-on icon sits whole inside a
			// header band, at the size the Add-ons screen cards use. The SDK prints its form styles after ours, in the page
			// body, so these rules carry the `.wp-admin` body class to win on specificity rather than order.
			. '.wp-admin #fs_connect .fs-box-container{padding-top:0;background:#fff}'
			. '.wp-admin #fs_connect .fs-header{display:flex;justify-content:center;height:auto;padding:24px 20px;line-height:normal;background:#fbf6ee;border-bottom:1px solid #e6e0d6}'
			. '.wp-admin #fs_connect .fs-header .fs-plugin-icon{position:static;margin:0;padding:0;overflow:visible;border:0;border-radius:0;background:transparent;width:72px;height:72px}'
			. '.wp-admin #fs_connect .fs-header .fs-plugin-icon img{display:block;width:72px;height:72px;border-radius:0;object-fit:contain}'
			. '.wp-admin #fs_connect .fs-header .fs-site-icon,.wp-admin #fs_connect .fs-header .fs-connect-logo,.wp-admin #fs_connect .fs-header .dashicons-plus{display:none}'
			. '#fs_connect a,#fs_connect .fs-permissions .fs-trigger{color:#b85318}'
			. '#fs_connect input:focus{border-color:#141b23;box-shadow:0 0 0 1px #141b23}'
			. '#fs_connect .fs-actions .button,.fs-section .button{min-height:40px;border-radius:12px;font-weight:600}'
			. '#fs_connect .fs-actions .button-primary,.fs-section .button-primary{border:0;background:#b85318;color:#fff;box-shadow:0 3px 0 #141b23;text-shadow:none}'
			// WordPress styles disabled buttons with !important; the brand's disabled state is the muted line colour.
			. '#fs_connect .fs-actions .button-primary:disabled{background:#e6e0d6!important;color:#55606b!important;box-shadow:none!important;border:0!important}'
			. '#fs_connect .fs-actions .button-primary:not(:disabled):hover,.fs-section .button-primary:hover{background:#a84a12;color:#fff}'
			. '#fs_connect .fs-actions .button-secondary,.fs-section .button:not(.button-primary){border:0;background:transparent;color:#141b23;box-shadow:inset 0 0 0 2px #141b23}'
			. '#fs_connect .fs-actions .button:focus-visible,.fs-section .button:focus-visible{outline:2px solid #141b23;outline-offset:3px}';
	}
}
