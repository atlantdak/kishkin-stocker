<?php
/**
 * Stocker - Contextual add-on hints on Stocker screens.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One quiet hint per add-on, shown only inside the Stocker app on the screen where the add-on helps most, only while
 * the add-on is not installed, and never again once the user dismisses it. These are not admin notices.
 *
 * @since 1.0.0
 */
final class AddonHints {

	/**
	 * User meta that lists the add-on slugs whose hint the user dismissed.
	 */
	public const META = 'stocker_dismissed_addon_hints';

	/**
	 * Add-on slug => the screen (`module`, `view`) that carries its hint.
	 */
	public const SCREENS = array(
		'stocker-costs'      => array( 'stock', 'items' ),
		'stocker-purchasing' => array( 'home', 'overview' ),
		'stocker-production' => array( 'stock', 'history' ),
	);

	/**
	 * Hints to show to the current user; none in the Add-ons screen's `demo` mode.
	 *
	 * @since 1.0.0
	 *
	 * @param Addons $addons Catalogue.
	 * @return list<array{slug: string, module: string, view: string, kicker: string, title: string, text: string, url: string}>
	 */
	public static function for_current_user( Addons $addons ): array {
		// A demo-mode site sells through the Add-ons screen only: no hints anywhere.
		if ( 'demo' === Addons::mode() ) {
			return array();
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$installed = array();

		foreach ( $addons->catalogue() as $entry ) {
			$installed[ $entry['slug'] ] = array_key_exists( $entry['plugin'], get_plugins() );
		}

		$hints = array();

		foreach ( self::pending( $installed, self::dismissed( get_current_user_id() ) ) as $slug ) {
			$copy = self::copy( $slug );

			$hints[] = array(
				'slug'   => $slug,
				'module' => self::SCREENS[ $slug ][0],
				'view'   => self::SCREENS[ $slug ][1],
				'kicker' => $copy['kicker'],
				'title'  => $copy['title'],
				'text'   => $copy['text'],
				'url'    => admin_url( 'admin.php?page=' . AdminMenu::SLUG . '&module=addons&details=' . $slug . '&from=hint' ),
			);
		}

		return $hints;
	}

	/**
	 * Slugs whose hint shows: known, not installed, not dismissed.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, bool> $installed Whether each catalogue add-on is installed.
	 * @param array<int, string>  $dismissed Dismissed slugs.
	 * @return list<string>
	 */
	public static function pending( array $installed, array $dismissed ): array {
		$slugs = array();

		foreach ( array_keys( self::SCREENS ) as $slug ) {
			if ( isset( $installed[ $slug ] ) && false === $installed[ $slug ] && ! in_array( $slug, $dismissed, true ) ) {
				$slugs[] = $slug;
			}
		}

		return $slugs;
	}

	/**
	 * Slugs a user dismissed.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	public static function dismissed( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();
	}

	/**
	 * Remembers that a user dismissed a hint. Unknown slugs are ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $slug    Add-on slug.
	 */
	public static function dismiss( int $user_id, string $slug ): bool {
		if ( ! isset( self::SCREENS[ $slug ] ) ) {
			return false;
		}

		$dismissed = self::dismissed( $user_id );

		if ( ! in_array( $slug, $dismissed, true ) ) {
			$dismissed[] = $slug;
			update_user_meta( $user_id, self::META, $dismissed );
		}

		return true;
	}

	/**
	 * Hint text by add-on.
	 *
	 * @param string $slug Add-on slug.
	 * @return array{kicker: string, title: string, text: string}
	 */
	private static function copy( string $slug ): array {
		switch ( $slug ) {
			case 'stocker-costs':
				return array(
					'kicker' => __( 'Stocker Costs · add-on', 'kishkin-stocker' ),
					'title'  => __( 'Give your materials prices and see what each product really costs.', 'kishkin-stocker' ),
					'text'   => __( 'Costs turns material prices into cost and margin per product, and shows which ones sit below your target.', 'kishkin-stocker' ),
				);
			case 'stocker-purchasing':
				return array(
					'kicker' => __( 'Stocker Purchasing · add-on', 'kishkin-stocker' ),
					'title'  => __( 'Know what to buy before a material runs out.', 'kishkin-stocker' ),
					'text'   => __( 'Purchasing works out daily use from your orders, shows how many days each material lasts and builds a buy list.', 'kishkin-stocker' ),
				);
			default:
				return array(
					'kicker' => __( 'Stocker Production · add-on', 'kishkin-stocker' ),
					'title'  => __( 'Made a batch? Record it in one step.', 'kishkin-stocker' ),
					'text'   => __( 'Production puts ready-made units up and every material down at once, and keeps a batch history.', 'kishkin-stocker' ),
				);
		}
	}
}
