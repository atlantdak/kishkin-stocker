<?php
/**
 * Stocker - The add-ons card: catalogue, announced add-ons, link target and visibility.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Owns what the Add-ons screen says about the optional add-ons: where to read more, which add-ons exist and which
 * of them are installed and active.
 *
 * The link defaults to the product site and can be changed through the `stocker_addons_url` filter. Add-ons announce
 * themselves through the `stocker_addons` filter. The two filters are the contract; this class and its methods
 * are internal.
 *
 * @since 1.0.0
 */
final class Addons {

	/**
	 * Page that describes the add-ons (the product site).
	 */
	public const URL = 'https://stocker.kishkin.dev/';

	/**
	 * Add-on link with plain UTM arguments, or an empty string when unset or unusable.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param string $surface Where the link is shown (`utm_campaign`), for example `modules`.
	 */
	public function url( string $surface ): string {
		$url = apply_filters( 'stocker_addons_url', self::URL );

		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		$url = esc_url_raw(
			add_query_arg(
				array(
					'utm_source'   => 'stocker',
					'utm_medium'   => 'plugin',
					'utm_campaign' => $surface,
				),
				$url
			),
			array( 'http', 'https' )
		);

		// esc_url_raw() keeps relative URLs and prepends a scheme to bare hosts; the link is an absolute http(s) URL
		// with a real host and no credentials only.
		if ( 1 !== preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || '' === $parts['host'] || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * The add-ons that announced themselves, keyed by slug. Malformed entries are dropped: the slug must be a string
	 * of lowercase letters, digits and hyphens; `name` and `version` must be non-empty strings.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @return array<string, array{name: string, version: string}>
	 */
	public function announced(): array {
		$announced = apply_filters( 'stocker_addons', array() );

		if ( ! is_array( $announced ) ) {
			return array();
		}

		$valid = array();

		foreach ( $announced as $slug => $entry ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9-]+$/D', $slug ) || ! is_array( $entry ) ) {
				continue;
			}

			$name    = $entry['name'] ?? null;
			$version = $entry['version'] ?? null;

			if ( ! is_string( $name ) || '' === $name || ! is_string( $version ) || '' === $version ) {
				continue;
			}

			$valid[ $slug ] = array(
				'name'    => $name,
				'version' => $version,
			);
		}

		return $valid;
	}

	/**
	 * The add-ons the card always lists, in display order. Names are product names and are not translated.
	 *
	 * `plugin` is the plugin basename the Add-ons screen activates; `module` is the admin module the add-on registers
	 * (its "Open" target); `settings_view` is that module's settings view, or empty; `requires_api` is the core
	 * extension API version the add-on needs and `requires_stocker` the core version that first shipped it.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @return list<array{slug: string, name: string, description: string, plugin: string, module: string, settings_view: string, requires_api: string, requires_stocker: string}>
	 */
	public function catalogue(): array {
		return array(
			array(
				'slug'             => 'stocker-costs',
				'name'             => 'Costs',
				'description'      => __( 'What each product costs to make and the margin it leaves.', 'kishkin-stocker' ),
				'plugin'           => 'stocker-costs/stocker-costs.php',
				'module'           => 'costs',
				'settings_view'    => 'settings',
				'requires_api'     => '1.0',
				'requires_stocker' => '1.0',
			),
			array(
				'slug'             => 'stocker-purchasing',
				'name'             => 'Purchasing',
				'description'      => __( 'What to buy, and how much, before materials run out.', 'kishkin-stocker' ),
				'plugin'           => 'stocker-purchasing/stocker-purchasing.php',
				'module'           => 'purchasing',
				'settings_view'    => '',
				'requires_api'     => '1.0',
				'requires_stocker' => '1.0',
			),
			array(
				'slug'             => 'stocker-production',
				'name'             => 'Production',
				'description'      => __( 'Record batches: materials go down, product stock goes up.', 'kishkin-stocker' ),
				'plugin'           => 'stocker-production/stocker-production.php',
				'module'           => 'production',
				'settings_view'    => '',
				'requires_api'     => '1.1',
				'requires_stocker' => '1.0',
			),
		);
	}

	/**
	 * Catalogue entry by slug, or null.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param string $slug Add-on slug.
	 * @return array{slug: string, name: string, description: string, plugin: string, module: string, settings_view: string, requires_api: string, requires_stocker: string}|null
	 */
	public function find( string $slug ): ?array {
		foreach ( $this->catalogue() as $entry ) {
			if ( $slug === $entry['slug'] ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Add-ons screen cards: every catalogue add-on with its install state, then any other announced add-on.
	 *
	 * `status` is `active`, `inactive` or `not_installed`. `compatible` is false when the add-on needs a newer core
	 * extension API than this core reports; `requires` is then the core version to name. URLs are empty when the
	 * target does not exist.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @return list<array{slug: string, name: string, description: string, version: string, status: string, compatible: bool, requires: string, open_url: string, settings_url: string, get_url: string}>
	 */
	public function states(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$installed = get_plugins();
		$announced = $this->announced();
		$get_url   = $this->url( 'addons' );
		$cards     = array();

		foreach ( $this->catalogue() as $entry ) {
			$plugin = $entry['plugin'];
			$status = 'not_installed';

			if ( isset( $installed[ $plugin ] ) ) {
				$status = is_plugin_active( $plugin ) ? 'active' : 'inactive';
			}

			$version = $announced[ $entry['slug'] ]['version'] ?? ( $installed[ $plugin ]['Version'] ?? '' );
			$base    = admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=' . $entry['module'] );

			$cards[] = array(
				'slug'         => $entry['slug'],
				'name'         => $entry['name'],
				'description'  => $entry['description'],
				'version'      => is_string( $version ) ? $version : '',
				'status'       => $status,
				'compatible'   => self::api_satisfies( STOCKER_API_VERSION, $entry['requires_api'] ),
				'requires'     => $entry['requires_stocker'],
				'open_url'     => $base,
				'settings_url' => '' === $entry['settings_view'] ? '' : $base . '&view=' . $entry['settings_view'],
				'get_url'      => $get_url,
			);
			unset( $announced[ $entry['slug'] ] );
		}//end foreach

		foreach ( $announced as $slug => $entry ) {
			$cards[] = array(
				'slug'         => $slug,
				'name'         => $entry['name'],
				'description'  => '',
				'version'      => $entry['version'],
				'status'       => 'active',
				'compatible'   => true,
				'requires'     => '',
				'open_url'     => '',
				'settings_url' => '',
				'get_url'      => '',
			);
		}

		return $cards;
	}

	/**
	 * Prices in US dollars: the yearly price and the founding first-year price (coupon on the sales platform).
	 */
	public const PRICES = array(
		'addon'  => array(
			'price'    => 29,
			'founding' => 19,
		),
		'bundle' => array(
			'price'    => 69,
			'founding' => 49,
		),
	);

	/**
	 * Add-ons screen modes: `normal` (licences, hints, checkout) and `demo` (sandbox sites: prices and Buy links to the
	 * site, no licence state, no hints).
	 */
	public const MODES = array( 'normal', 'demo' );

	/**
	 * The Add-ons screen mode from the `stocker_addons_screen_mode` filter: `normal` (default) or `demo`.
	 *
	 * @internal
	 * @since 1.0.0
	 */
	public static function mode(): string {
		/**
		 * Filters the Add-ons screen mode.
		 *
		 * `demo` is meant for sandbox (demo) sites: every add-on card keeps its Activate/Deactivate control and also shows
		 * its price and a Buy link to the add-on's page on the product site (`utm_medium=demo`); the bundle always offers
		 * itself; no licence header, key prompts, licence state (the `stocker_addon_license` filter is not read) or
		 * add-on hints. Any value other than `demo` means `normal`.
		 *
		 * @since 1.0.0
		 *
		 * @param string $mode `normal` or `demo`. Default `normal`.
		 */
		return self::clean_mode( apply_filters( 'stocker_addons_screen_mode', 'normal' ) );
	}

	/**
	 * `demo` for the string `demo` (case and surrounding spaces ignored), else `normal`.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param mixed $mode The filter's return value.
	 */
	public static function clean_mode( mixed $mode ): string {
		return is_string( $mode ) && 'demo' === strtolower( trim( $mode ) ) ? 'demo' : 'normal';
	}

	/**
	 * Everything the Add-ons screen shows: cards with their install and licence state and their copy, the licence
	 * header, the bundle and the help links. Read once per request by the REST controller.
	 *
	 * In `demo` mode (see `mode()`) the licence bridge is not read: every card's `license` is null, the `license`
	 * header is null, `bundle.owned` is false, and every site link carries `utm_medium=demo`.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function screen(): array {
		if ( 'demo' === self::mode() ) {
			return $this->demo_screen();
		}

		$links    = new AddonLinks();
		$licenses = ( new AddonLicenses() )->all();
		$portal   = $links->account();
		$header   = AddonLicenses::header( $licenses, $portal );
		$icons    = Brand::addon_icons();
		$cards    = array();

		foreach ( $this->states() as $card ) {
			$slug    = $card['slug'];
			$license = $licenses[ $slug ] ?? null;
			$copy    = self::copy( $slug );

			$cards[] = $card + array(
				'icon'       => $icons[ $slug ] ?? '',
				'tagline'    => $copy['tagline'],
				'bullets'    => $copy['bullets'],
				'proof'      => $copy['proof'],
				'adds'       => $copy['adds'],
				'free'       => $copy['free'],
				'license'    => null === $license ? null : array(
					'state'          => $license['state'],
					'expires'        => '' === $license['expires'] ? '' : (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $license['expires'] . ' 12:00:00 UTC' ) ),
					'activation_url' => $license['activation_url'],
					'account_url'    => $license['account_url'],
				),
				'links'      => '' === $copy['tagline'] ? array() : array(
					'buy'   => $links->site( 'buy', $slug ),
					'learn' => $links->site( 'addon', $slug ),
					'demo'  => $links->site( 'demo', $slug ),
					'renew' => '' === ( $license['account_url'] ?? '' ) ? $portal : $license['account_url'],
				),
				// The same site links for a details panel opened from a contextual hint (`&from=hint`).
				'hint_links' => '' === $copy['tagline'] ? array() : array(
					'buy'   => $links->site( 'buy', $slug, 'hint' ),
					'learn' => $links->site( 'addon', $slug, 'hint' ),
					'demo'  => $links->site( 'demo', $slug, 'hint' ),
				),
			);
		}//end foreach

		$bundle_renews = '';
		foreach ( $licenses as $license ) {
			if ( 'bundle' === $license['state'] && '' !== $license['expires'] ) {
				$bundle_renews = (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $license['expires'] . ' 12:00:00 UTC' ) );
				break;
			}
		}

		return array(
			'mode'    => 'normal',
			'addons'  => $cards,
			'license' => $header + array(
				'portal'     => $portal,
				'upload_url' => current_user_can( 'install_plugins' ) ? admin_url( 'plugin-install.php?tab=upload' ) : '',
			),
			'prices'  => self::PRICES,
			'bundle'  => array(
				'owned'  => $header['bundle'],
				'renews' => $bundle_renews,
				'buy'    => $links->site( 'bundle', AddonLinks::BUNDLE ),
			),
			'links'   => array(
				'docs'         => $links->site( 'docs', AddonLinks::GENERAL ),
				'license_help' => $links->site( 'license_help', AddonLinks::GENERAL ),
				'support'      => $links->site( 'support', AddonLinks::GENERAL ),
				'request_demo' => $links->site( 'request_demo', AddonLinks::GENERAL ),
				'refund'       => $links->site( 'refund', AddonLinks::GENERAL ),
			),
		);
	}

	/**
	 * The demo-mode screen: same cards and copy, no licence state, every site link tagged `utm_medium=demo`; Buy opens
	 * the add-on's (or the bundle's) page on the site, never a checkout.
	 *
	 * @return array<string, mixed>
	 */
	private function demo_screen(): array {
		$links = new AddonLinks();
		$icons = Brand::addon_icons();
		$cards = array();

		foreach ( $this->states() as $card ) {
			$slug    = $card['slug'];
			$copy    = self::copy( $slug );
			$site    = '' === $copy['tagline'] ? array() : array(
				'buy'   => $links->site( 'buy', $slug, AddonLinks::DEMO ),
				'learn' => $links->site( 'addon', $slug, AddonLinks::DEMO ),
				'demo'  => $links->site( 'demo', $slug, AddonLinks::DEMO ),
				'renew' => '',
			);
			$cards[] = $card + array(
				'icon'       => $icons[ $slug ] ?? '',
				'tagline'    => $copy['tagline'],
				'bullets'    => $copy['bullets'],
				'proof'      => $copy['proof'],
				'adds'       => $copy['adds'],
				'free'       => $copy['free'],
				'license'    => null,
				'links'      => $site,
				'hint_links' => $site,
			);
		}//end foreach

		return array(
			'mode'    => 'demo',
			'addons'  => $cards,
			'license' => null,
			'prices'  => self::PRICES,
			'bundle'  => array(
				'owned'  => false,
				'renews' => '',
				'buy'    => $links->site( 'bundle_buy', AddonLinks::BUNDLE, AddonLinks::DEMO ),
			),
			'links'   => array(
				'docs'         => $links->site( 'docs', AddonLinks::GENERAL, AddonLinks::DEMO ),
				'license_help' => '',
				'support'      => $links->site( 'support', AddonLinks::GENERAL, AddonLinks::DEMO ),
				'request_demo' => $links->site( 'request_demo', AddonLinks::GENERAL, AddonLinks::DEMO ),
				'refund'       => $links->site( 'refund', AddonLinks::GENERAL, AddonLinks::DEMO ),
			),
		);
	}

	/**
	 * Selling copy for a catalogue add-on; empty for others.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param string $slug Add-on slug.
	 * @return array{tagline: string, bullets: list<string>, proof: array{num: string, text: string}, adds: list<string>, free: list<string>}
	 */
	public static function copy( string $slug ): array {
		switch ( $slug ) {
			case 'stocker-costs':
				return array(
					'tagline' => __( 'See every product’s true cost', 'kishkin-stocker' ),
					'bullets' => array(
						__( 'Cost and margin for every product, from its recipe', 'kishkin-stocker' ),
						__( 'A list of products below your target margin', 'kishkin-stocker' ),
						__( 'What-if prices: “all materials +10%” before you change anything', 'kishkin-stocker' ),
					),
					'proof'   => array(
						/* translators: Margin before and after; keep it short. */
						'num'  => __( '41% → 33%', 'kishkin-stocker' ),
						'text' => __( 'Example: margin on a $12 candle when materials rise 10%. One price fix can cover Costs for years.', 'kishkin-stocker' ),
					),
					'adds'    => array(
						__( 'Cost per unit from each recipe and your latest material prices', 'kishkin-stocker' ),
						__( 'Margin column in the Products list, with a target you set', 'kishkin-stocker' ),
						__( 'Price simulation: try +10% on wax before suppliers raise it', 'kishkin-stocker' ),
						__( 'A short list of products to reprice first', 'kishkin-stocker' ),
					),
					'free'    => array(
						__( 'Materials, stock levels and recipes', 'kishkin-stocker' ),
						__( 'Low-stock and out-of-stock alerts', 'kishkin-stocker' ),
						__( 'Stock that goes down with every order', 'kishkin-stocker' ),
					),
				);
			case 'stocker-purchasing':
				return array(
					'tagline' => __( 'Buy before you run out, not after', 'kishkin-stocker' ),
					'bullets' => array(
						__( 'Use per day from real orders and batches', 'kishkin-stocker' ),
						__( 'Days of cover: “Runs out in 6 days”', 'kishkin-stocker' ),
						__( 'A buy list you can copy or email to yourself', 'kishkin-stocker' ),
					),
					'proof'   => array(
						/* translators: A short duration. */
						'num'  => __( '30 sec', 'kishkin-stocker' ),
						'text' => __( 'Example: a weekly look at the buy list. One missed jar delivery can stop orders for days.', 'kishkin-stocker' ),
					),
					'adds'    => array(
						__( 'Daily use for every material, from the last 30 or 90 days', 'kishkin-stocker' ),
						__( '“Runs out in N days” next to each material', 'kishkin-stocker' ),
						__( 'A buy list sized to the cover you want, ready to copy or email', 'kishkin-stocker' ),
						__( 'Receive a delivery and update all its materials at once', 'kishkin-stocker' ),
					),
					'free'    => array(
						__( 'Materials and current stock', 'kishkin-stocker' ),
						__( 'Low-stock thresholds you set by hand', 'kishkin-stocker' ),
						__( 'Manual stock changes with a note', 'kishkin-stocker' ),
					),
				);
			case 'stocker-production':
				return array(
					'tagline' => __( 'Made a batch? One click, not six edits', 'kishkin-stocker' ),
					'bullets' => array(
						__( 'Enter “made 12 candles”: ready units up, materials down', 'kishkin-stocker' ),
						__( 'See “Enough” or “Short” for each material first', 'kishkin-stocker' ),
						__( 'Batch history with date, note and who made it', 'kishkin-stocker' ),
					),
					'proof'   => array(
						/* translators: A short duration range. */
						'num'  => __( '5–10 min', 'kishkin-stocker' ),
						'text' => __( 'Example: saved on every batch, and stock stays right after a busy making day.', 'kishkin-stocker' ),
					),
					'adds'    => array(
						__( 'Record a batch: ready-made stock up, every material down', 'kishkin-stocker' ),
						__( 'Enough / Short check for each material before you start', 'kishkin-stocker' ),
						__( '“Can make” count for each product from what you have', 'kishkin-stocker' ),
						__( 'Batch history with date, note and who made it', 'kishkin-stocker' ),
					),
					'free'    => array(
						__( 'Recipes (what goes into each product)', 'kishkin-stocker' ),
						__( 'Stock that goes down with every order', 'kishkin-stocker' ),
						__( 'Manual stock changes with a note', 'kishkin-stocker' ),
					),
				);
			default:
				return array(
					'tagline' => '',
					'bullets' => array(),
					'proof'   => array(
						'num'  => '',
						'text' => '',
					),
					'adds'    => array(),
					'free'    => array(),
				);
		}//end switch
	}

	/**
	 * Whether a `major.minor` API version satisfies a needed one: same major, minor at least the needed minor.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param string $have Version the core reports.
	 * @param string $need Version the add-on needs.
	 */
	public static function api_satisfies( string $have, string $need ): bool {
		if ( 1 !== preg_match( '/^(\d+)\.(\d+)\z/', $have, $h ) || 1 !== preg_match( '/^(\d+)\.(\d+)\z/', $need, $n ) ) {
			return false;
		}

		return (int) $h[1] === (int) $n[1] && (int) $h[2] >= (int) $n[2];
	}

	/**
	 * Card rows: the catalogue in its order, then any announced add-on the catalogue does not know, with its own name
	 * and no description. `active` is true for an announced add-on.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @return list<array{slug: string, name: string, description: string, active: bool}>
	 */
	public function rows(): array {
		return $this->build_rows( $this->announced() );
	}

	/**
	 * Whether the card shows at all: a usable link is set or at least one add-on announced itself.
	 *
	 * @internal
	 * @since 1.0.0
	 */
	public function visible(): bool {
		return '' !== $this->url( 'modules' ) || array() !== $this->announced();
	}

	/**
	 * Everything the card needs, with each filter run once: whether it shows, the link and the rows.
	 *
	 * @internal
	 * @since 1.0.0
	 *
	 * @param string $surface Where the link is shown (`utm_campaign`), for example `modules`.
	 * @return array{visible: bool, url: string, rows: list<array{slug: string, name: string, description: string, active: bool}>}
	 */
	public function payload( string $surface ): array {
		$url       = $this->url( $surface );
		$announced = $this->announced();

		return array(
			'visible' => '' !== $url || array() !== $announced,
			'url'     => $url,
			'rows'    => $this->build_rows( $announced ),
		);
	}

	/**
	 * Merges the catalogue with the announced add-ons.
	 *
	 * @param array<string, array{name: string, version: string}> $announced Well-formed announced add-ons by slug.
	 * @return list<array{slug: string, name: string, description: string, active: bool}>
	 */
	private function build_rows( array $announced ): array {
		$rows = array();

		foreach ( $this->catalogue() as $entry ) {
			$rows[] = array(
				'slug'        => $entry['slug'],
				'name'        => $entry['name'],
				'description' => $entry['description'],
				'active'      => isset( $announced[ $entry['slug'] ] ),
			);
			unset( $announced[ $entry['slug'] ] );
		}

		foreach ( $announced as $slug => $entry ) {
			$rows[] = array(
				'slug'        => $slug,
				'name'        => $entry['name'],
				'description' => '',
				'active'      => true,
			);
		}

		return $rows;
	}
}
