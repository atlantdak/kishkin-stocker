<?php
/**
 * Stocker - Links from the plugin to the product site.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that knows the product site's paths. The Add-ons screen and the add-on hints take every outgoing
 * link from here, so a path that moves on the site changes here (or through the `stocker_addons_links` filter) only.
 *
 * Every site link carries `utm_source=plugin`, `utm_medium=<surface>` (`addons-page`, `hint`, or `demo` on a demo-mode Add-ons screen) and
 * `utm_campaign=<add-on slug>` (`stocker-add-ons-bundle` for the bundle, `kishkin-stocker` for general links).
 *
 * @since 1.0.0
 */
final class AddonLinks {

	/**
	 * The product site.
	 */
	public const SITE = 'https://stocker.kishkin.dev';

	/**
	 * Campaign for the bundle.
	 */
	public const BUNDLE = 'stocker-add-ons-bundle';

	/**
	 * Medium for every link of the demo-mode Add-ons screen.
	 */
	public const DEMO = 'demo';

	/**
	 * Campaign for links that name no add-on.
	 */
	public const GENERAL = 'kishkin-stocker';

	/**
	 * Site paths by key. `{addon}` is the add-on's short name (`costs`). Confirmed with the site 2026-12-07: demo and support are live; add-on pages, docs, refund and the account redirect are planned there.
	 */
	private const PATHS = array(
		'addon'        => '/add-ons/{addon}/',
		'buy'          => '/add-ons/{addon}/#buy',
		'bundle'       => '/add-ons/bundle/',
		'bundle_buy'   => '/add-ons/bundle/#buy',
		'addons'       => '/add-ons/',
		// The customer account (licence keys, downloads, renewals): the site redirects it to the sales platform's portal,
		// so the free core never names the platform.
		'account'      => '/account/',
		'demo'         => '/demo/',
		'request_demo' => '/demo/candles/#try',
		'docs'         => '/docs/add-ons/',
		'license_help' => '/docs/license/',
		'support'      => '/support/',
		'refund'       => '/refund-policy/',
	);

	/**
	 * Site paths after the `stocker_addons_links` filter; unknown keys and non-path values are ignored.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $paths = null;

	/**
	 * A site link with UTM arguments.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key      Path key, for example `addon`.
	 * @param string $campaign `utm_campaign`: the add-on slug, `stocker-add-ons-bundle` or `kishkin-stocker`.
	 * @param string $medium   `utm_medium`: `addons-page`, `hint` or `demo`.
	 */
	public function site( string $key, string $campaign, string $medium = 'addons-page' ): string {
		$paths = $this->paths();

		if ( ! isset( $paths[ $key ] ) ) {
			return '';
		}

		return self::build( self::SITE, $paths[ $key ], $campaign, $medium );
	}

	/**
	 * The customer account link: licence keys, add-on downloads and renewals.
	 *
	 * @since 1.0.0
	 */
	public function account(): string {
		return $this->site( 'account', self::GENERAL );
	}

	/**
	 * Builds a site URL: the path with `{addon}` filled from the campaign slug, UTM arguments before any fragment.
	 *
	 * @since 1.0.0
	 *
	 * @param string $site     Site root without a trailing slash.
	 * @param string $path     Path starting with `/`.
	 * @param string $campaign Campaign slug, for example `stocker-costs`.
	 * @param string $medium   Medium.
	 */
	public static function build( string $site, string $path, string $campaign, string $medium ): string {
		$addon    = str_starts_with( $campaign, 'stocker-' ) ? substr( $campaign, strlen( 'stocker-' ) ) : $campaign;
		$path     = str_replace( '{addon}', rawurlencode( $addon ), $path );
		$fragment = '';
		$hash     = strpos( $path, '#' );

		if ( false !== $hash ) {
			$fragment = substr( $path, $hash );
			$path     = substr( $path, 0, $hash );
		}

		$query = http_build_query(
			array(
				'utm_source'   => 'plugin',
				'utm_medium'   => $medium,
				'utm_campaign' => $campaign,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		return $site . $path . ( str_contains( $path, '?' ) ? '&' : '?' ) . $query . $fragment;
	}

	/**
	 * Keeps the filtered paths that are relative site paths (start with one `/`, no scheme, no spaces).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $filtered The filter's return value.
	 * @return array<string, string>
	 */
	public static function clean_paths( mixed $filtered ): array {
		$paths = self::PATHS;

		if ( ! is_array( $filtered ) ) {
			return $paths;
		}

		foreach ( $filtered as $key => $path ) {
			if ( isset( $paths[ $key ] ) && is_string( $path ) && 1 === preg_match( '#^/(?!/)[^\s"\'<>\\\\]*$#D', $path ) ) {
				$paths[ $key ] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Paths, filtered once.
	 *
	 * @return array<string, string>
	 */
	private function paths(): array {
		if ( null === $this->paths ) {
			/**
			 * Filters the product site paths the Add-ons screen links to.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, string> $paths Paths by key; each starts with `/`.
			 */
			$this->paths = self::clean_paths( apply_filters( 'stocker_addons_links', self::PATHS ) );
		}

		return $this->paths;
	}
}
