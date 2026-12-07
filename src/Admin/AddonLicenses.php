<?php
/**
 * Stocker - Licence states the add-ons publish to the core.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The licence bridge. The core carries no sales-platform SDK and never calls the platform; each active add-on's
 * licensing adapter publishes its own state through the `stocker_addon_license` filter, keyed by add-on slug:
 *
 * Example:
 *
 *     add_filter( 'stocker_addon_license', function ( array $licenses ): array {
 *         $licenses['stocker-costs'] = array(
 *             'state'          => 'active',  // none | active | expired | bundle
 *             'activation_url' => admin_url( '…' ), // the add-on's licence activation screen
 *             'account_url'    => admin_url( '…' ), // the add-on's account screen, or '' before a licence is entered
 *             'expires'        => '2027-03-12',      // Y-m-d, or '' for no expiry / unknown
 *         );
 *         return $licenses;
 *     } );
 *
 * Only admin URLs of this site are kept. An add-on that is not installed or not active publishes nothing.
 *
 * @since 1.0.0
 */
final class AddonLicenses {

	/**
	 * The filter add-ons publish to.
	 */
	public const FILTER = 'stocker_addon_license';

	/**
	 * Known states.
	 */
	public const STATES = array( 'none', 'active', 'expired', 'bundle' );

	/**
	 * Published licences after validation, keyed by slug.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{state: string, activation_url: string, account_url: string, expires: string}>
	 */
	public function all(): array {
		return self::clean( apply_filters( 'stocker_addon_license', array() ), admin_url() );
	}

	/**
	 * Validates what the filter returned.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $raw       The filter's return value.
	 * @param string $admin_url This site's admin root, for example `https://shop.test/wp-admin/`.
	 * @return array<string, array{state: string, activation_url: string, account_url: string, expires: string}>
	 */
	public static function clean( mixed $raw, string $admin_url ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$valid = array();

		foreach ( $raw as $slug => $entry ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9-]+$/D', $slug ) || ! is_array( $entry ) ) {
				continue;
			}

			$state = $entry['state'] ?? null;

			if ( ! is_string( $state ) || ! in_array( $state, self::STATES, true ) ) {
				continue;
			}

			$expires = $entry['expires'] ?? '';

			$valid[ $slug ] = array(
				'state'          => $state,
				'activation_url' => self::admin_only( $entry['activation_url'] ?? '', $admin_url ),
				'account_url'    => self::admin_only( $entry['account_url'] ?? '', $admin_url ),
				'expires'        => is_string( $expires ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $expires ) ? $expires : '',
			);
		}

		return $valid;
	}

	/**
	 * What the licence controls in the Add-ons screen header lead to.
	 *
	 * `key_url` is the licence activation screen of an active add-on that has no licence yet, or empty: the screen then
	 * explains how to download an add-on from the customer portal and install it. `account_url` is the account screen of
	 * an add-on with a licence, or the customer portal. `licensed` counts add-ons with a licence, `expired` those whose
	 * licence expired, `bundle` is true when a bundle licence is active.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array{state: string, activation_url: string, account_url: string, expires: string}> $licenses Clean licences.
	 * @param string                                                                                            $portal   Customer portal URL.
	 * @return array{key_url: string, account_url: string, licensed: int, expired: int, bundle: bool}
	 */
	public static function header( array $licenses, string $portal ): array {
		$key_url     = '';
		$account_url = '';
		$licensed    = 0;
		$expired     = 0;
		$bundle      = false;

		foreach ( $licenses as $license ) {
			if ( 'none' === $license['state'] ) {
				if ( '' === $key_url ) {
					$key_url = $license['activation_url'];
				}
				continue;
			}

			++$licensed;
			$expired += 'expired' === $license['state'] ? 1 : 0;
			$bundle   = $bundle || 'bundle' === $license['state'];

			if ( '' === $account_url ) {
				$account_url = $license['account_url'];
			}
		}

		return array(
			'key_url'     => $key_url,
			'account_url' => '' === $account_url ? $portal : $account_url,
			'licensed'    => $licensed,
			'expired'     => $expired,
			'bundle'      => $bundle,
		);
	}

	/**
	 * The URL when it is an admin URL of this site, otherwise empty.
	 *
	 * @param mixed  $url       Candidate.
	 * @param string $admin_url Admin root.
	 */
	private static function admin_only( mixed $url, string $admin_url ): string {
		if ( ! is_string( $url ) || '' === $admin_url || ! str_starts_with( $url, $admin_url ) || 1 === preg_match( '/[\s"\'<>\\\\]/', $url ) ) {
			return '';
		}

		return $url;
	}
}
