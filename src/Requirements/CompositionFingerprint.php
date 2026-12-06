<?php
/**
 * Stocker - Composition fingerprint.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Domain\Requirement;

defined( 'ABSPATH' ) || exit;

/**
 * The only fingerprint algorithm of a product's own composition (its stored lines and variation mode).
 *
 * @internal
 *
 * @since 1.0.0
 */
final class CompositionFingerprint {

	/**
	 * SHA-1 of the canonical JSON `{"lines":[[item_id,"quantity"],…],"mode":"inherit"|null}`.
	 *
	 * Lines keep their position order and quantities use their normalized decimal form, so `1.50` and `1.5`
	 * agree. The mode is the product's own stored variation mode, `null` for simple products, parents and a
	 * variation without one.
	 *
	 * @since 1.0.0
	 *
	 * @param array       $lines Own lines in position order.
	 * @param string|null $mode  Own stored variation mode.
	 * @return string 40 hexadecimal characters.
	 *
	 * @phpstan-param list<Requirement> $lines
	 */
	public static function of( array $lines, ?string $mode ): string {
		$rows = array();

		foreach ( $lines as $line ) {
			$rows[] = array( $line->item_id, $line->quantity->to_string() );
		}

		$canonical = array(
			'lines' => $rows,
			'mode'  => $mode,
		);

		// Pure on purpose (no WordPress function): ints, decimal strings and a known mode are plain ASCII, so the bytes are stable.
		return sha1( json_encode( $canonical, JSON_THROW_ON_ERROR ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
