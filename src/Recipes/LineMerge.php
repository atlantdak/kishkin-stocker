<?php
/**
 * Stocker - Merges cell changes into a product's stored lines.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use InvalidArgumentException;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Applies `{ <item_id>: "qty" | null }` to a product's current own lines.
 *
 * A quantity sets the line of that item in place or appends a new line after the existing ones, `null` removes the
 * line (and is a no-op for an item the product does not have). Lines the changes do not mention, including those of
 * items the screen does not show, keep their quantity and their position.
 *
 * @since 1.0.0
 */
final class LineMerge {

	/**
	 * The new ordered lines.
	 *
	 * @since 1.0.0
	 *
	 * @param array $current Current own lines, in position order.
	 * @param array $changes Quantity (string) or null per item ID. Keys must be canonical positive integers
	 *                       (`"5"`, never `"05"` or `"5.0"`), so two keys can never name one item.
	 * @return array
	 *
	 * @phpstan-param list<Requirement> $current
	 * @phpstan-param array<int|string, mixed> $changes
	 * @phpstan-return list<Requirement>
	 *
	 * @throws ValidationException With `changes` => `invalid_item` for a key that is not an item ID, and
	 *                             `changes.<item_id>` => `invalid_quantity` for a quantity that is not a positive
	 *                             decimal with at most four fractional digits. Every bad entry is reported.
	 */
	public function merge( array $current, array $changes ): array {
		$set    = array();
		$remove = array();
		$errors = array();

		foreach ( $changes as $key => $value ) {
			$item_id = self::item_id( $key );

			if ( null === $item_id ) {
				$errors['changes'] = 'invalid_item';
				continue;
			}

			if ( null === $value ) {
				$remove[ $item_id ] = true;
				continue;
			}

			$quantity = is_string( $value ) ? self::quantity( $value ) : null;

			if ( null === $quantity ) {
				$errors[ 'changes.' . $item_id ] = 'invalid_quantity';
				continue;
			}

			$set[ $item_id ] = $quantity;
		}//end foreach

		if ( array() !== $errors ) {
			throw new ValidationException( $errors ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		$lines = array();

		foreach ( $current as $line ) {
			if ( isset( $remove[ $line->item_id ] ) ) {
				continue;
			}

			if ( isset( $set[ $line->item_id ] ) ) {
				$lines[] = new Requirement( $line->item_id, $set[ $line->item_id ] );
				unset( $set[ $line->item_id ] );
				continue;
			}

			$lines[] = $line;
		}

		// What is left of `$set` names items the product has no line for: appended in the order given.
		foreach ( $set as $item_id => $quantity ) {
			$lines[] = new Requirement( $item_id, $quantity );
		}

		return $lines;
	}

	/**
	 * The item ID a change key stands for; null unless it is a canonical positive integer.
	 *
	 * @param int|string $key Change key.
	 */
	private static function item_id( int|string $key ): ?int {
		if ( is_int( $key ) ) {
			return $key > 0 ? $key : null;
		}

		return 1 === preg_match( '/^[1-9][0-9]{0,17}$/', $key ) ? (int) $key : null;
	}

	/**
	 * A positive quantity from its string; null when it is not one.
	 *
	 * @param string $value Quantity as typed.
	 */
	private static function quantity( string $value ): ?Quantity {
		try {
			$quantity = Quantity::from_string( $value );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $quantity->is_positive() ? $quantity : null;
	}
}
