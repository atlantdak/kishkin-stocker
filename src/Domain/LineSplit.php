<?php
/**
 * Stocker - Ready and made split of one order line.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Units of an order line currently taken from ready units (`r`) and made from stock items (`m`), plus the
 * `_restock_refunded_items` value last reconciled (`f`). Invariant: `r + m` = the `_reduced_stock` last reconciled.
 * Every decrease removes the most recent units first (made, then ready); a refund with restock puts them into ready
 * units on a ready line, any other decrease puts them back where they came from (spec 2026-09-15 §4.3).
 *
 * @since 1.0.0
 */
final class LineSplit {

	/**
	 * Constructor.
	 *
	 * @param Quantity $ready     Units taken from ready units.
	 * @param Quantity $made      Units made from stock items.
	 * @param Quantity $restocked `_restock_refunded_items` last reconciled.
	 */
	public function __construct(
		public readonly Quantity $ready,
		public readonly Quantity $made,
		public readonly Quantity $restocked
	) {
	}

	/**
	 * A line that has consumed nothing yet.
	 *
	 * @since 1.0.0
	 */
	public static function empty(): self {
		return new self( Quantity::zero(), Quantity::zero(), Quantity::zero() );
	}

	/**
	 * What to move for WooCommerce's current metas.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $reduced     `_reduced_stock`; a negative value (WooCommerce line removal after a restocked refund) counts as 0.
	 * @param Quantity $restocked   `_restock_refunded_items`; negative counts as 0.
	 * @param bool     $ready_line  Whether the line has a ready row.
	 * @param bool     $take_ready  Whether an increase may take ready units now.
	 * @param Quantity $ready_stock Locked stock of the ready units item; only read for an increase that may take ready units.
	 */
	public function next( Quantity $reduced, Quantity $restocked, bool $ready_line, bool $take_ready, Quantity $ready_stock ): LineSplitChange {
		$zero      = Quantity::zero();
		$reduced   = self::at_least_zero( $reduced );
		$restocked = self::at_least_zero( $restocked );
		$current   = $this->ready->add( $this->made );

		if ( $reduced->greater_than( $current ) ) {
			$increase = $reduced->subtract( $current );
			$taken    = $ready_line && $take_ready ? self::min( self::whole( $increase ), self::whole( $ready_stock ) ) : $zero;
			$made     = $increase->subtract( $taken );

			return new LineSplitChange( new self( $this->ready->add( $taken ), $this->made->add( $made ), $restocked ), $taken, $made, $zero, $zero, $zero, $zero );
		}

		if ( ! $reduced->less_than( $current ) ) {
			return new LineSplitChange( new self( $this->ready, $this->made, $restocked ), $zero, $zero, $zero, $zero, $zero, $zero );
		}

		$decrease = $current->subtract( $reduced );
		$refund   = self::min( $decrease, self::at_least_zero( $restocked->subtract( $this->restocked ) ) );

		list( $made, $ready )             = self::take_lifo( $this->made, $this->ready, $refund );
		list( $made_after, $ready_after ) = self::take_lifo( $made, $ready, $decrease->subtract( $refund ) );
		$return_materials                 = $made->subtract( $made_after );
		$return_ready                     = $ready->subtract( $ready_after );

		return new LineSplitChange(
			new self( $ready_after, $made_after, $restocked ),
			$zero,
			$zero,
			$ready_line ? $refund : $zero,
			$ready_line ? $zero : $refund,
			$return_materials,
			$return_ready
		);
	}

	/**
	 * Removes units from made first, then from ready.
	 *
	 * @param Quantity $made  Made units.
	 * @param Quantity $ready Ready units.
	 * @param Quantity $units Units to remove, at most made + ready.
	 * @return array{0: Quantity, 1: Quantity} Remaining made and ready units.
	 */
	private static function take_lifo( Quantity $made, Quantity $ready, Quantity $units ): array {
		$from_made  = self::min( $units, $made );
		$from_ready = self::min( $units->subtract( $from_made ), $ready );

		return array( $made->subtract( $from_made ), $ready->subtract( $from_ready ) );
	}

	/**
	 * Smaller of two quantities.
	 *
	 * @param Quantity $a First.
	 * @param Quantity $b Second.
	 */
	private static function min( Quantity $a, Quantity $b ): Quantity {
		return $a->less_than( $b ) ? $a : $b;
	}

	/**
	 * Zero for a negative quantity.
	 *
	 * @param Quantity $value Quantity.
	 */
	private static function at_least_zero( Quantity $value ): Quantity {
		return $value->is_negative() ? Quantity::zero() : $value;
	}

	/**
	 * Whole units of a quantity, rounded down; 0 when not positive.
	 *
	 * @param Quantity $value Quantity.
	 */
	private static function whole( Quantity $value ): Quantity {
		return Quantity::from_int( $value->divide_floor( Quantity::from_int( 1 ) ) );
	}
}
