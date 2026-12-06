<?php
/**
 * Stocker - Brand image URLs.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * URLs of the shipped brand images in `assets/brand/` (synced from `docs/brand/` by `tools/brand/sync.sh`).
 *
 * @since 1.0.0
 */
final class Brand {

	/**
	 * Add-on slug => icon file name in `assets/brand/addon-icons/`.
	 */
	private const ADDON_ICONS = array(
		'stocker-costs'      => 'costs.svg',
		'stocker-purchasing' => 'purchasing.svg',
		'stocker-production' => 'production.svg',
	);

	/**
	 * The mascot logo URL.
	 *
	 * @since 1.0.0
	 */
	public static function logo(): string {
		return plugins_url( 'assets/brand/logo.svg', STOCKER_FILE );
	}

	/**
	 * Add-on icon URLs keyed by add-on slug.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function addon_icons(): array {
		$icons = array();

		foreach ( self::ADDON_ICONS as $slug => $file ) {
			$icons[ $slug ] = plugins_url( 'assets/brand/addon-icons/' . $file, STOCKER_FILE );
		}

		return $icons;
	}

	/**
	 * The `brand` part of the admin and setup boot payloads.
	 *
	 * @since 1.0.0
	 *
	 * @return array{logo: string, addons: array<string, string>}
	 */
	public static function payload(): array {
		return array(
			'logo'   => self::logo(),
			'addons' => self::addon_icons(),
		);
	}
}
