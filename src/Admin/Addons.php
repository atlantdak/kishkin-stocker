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
