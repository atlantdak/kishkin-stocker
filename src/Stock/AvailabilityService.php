<?php
/**
 * Stocker - Availability service.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Database\HoldRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Availability;
use Stocker\Domain\AvailabilityCalculator;
use Stocker\Domain\Quantity;
use Stocker\Domain\RequirementSet;
use Stocker\Domain\StockItemStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Available stock item quantities: stock minus active checkout holds.
 *
 * @since 1.0.0
 */
final class AvailabilityService {

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository    $items      Items.
	 * @param HoldRepository         $holds      Holds.
	 * @param AvailabilityCalculator $calculator Calculator.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly HoldRepository $holds,
		private readonly AvailabilityCalculator $calculator
	) {
	}

	/**
	 * Available quantity per requested item. Unknown and archived items are zero. The result
	 * can be negative when active holds exceed stock (e.g. a manual stock reduction after
	 * orders reserved it).
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids         Stock item IDs.
	 * @param int   $exclude_order_id Order whose holds are ignored (the order being checked out).
	 * @param bool  $subtract_holds   False returns plain stock (used for materialized product stock).
	 * @return array<int, Quantity> Keyed by every requested item ID, in request order.
	 *
	 * @phpstan-param list<int> $item_ids
	 */
	public function available( array $item_ids, int $exclude_order_id = 0, bool $subtract_holds = true ): array {
		$item_ids  = array_values( array_unique( array_map( 'intval', $item_ids ) ) );
		$items     = $this->items->find_many( $item_ids );
		$held      = $subtract_holds ? $this->holds->active_totals( $item_ids, $exclude_order_id ) : array();
		$available = array();

		foreach ( $item_ids as $item_id ) {
			$item = $items[ $item_id ] ?? null;

			if ( null === $item || StockItemStatus::Archived === $item->status ) {
				$available[ $item_id ] = Quantity::zero();
				continue;
			}

			$available[ $item_id ] = $item->stock->subtract( $held[ $item_id ] ?? Quantity::zero() );
		}

		return $available;
	}

	/**
	 * Buildable units for a requirement set.
	 *
	 * @since 1.0.0
	 *
	 * @param RequirementSet $set              Requirements per unit.
	 * @param int            $exclude_order_id Order whose holds are ignored.
	 * @param bool           $subtract_holds   False uses plain stock.
	 */
	public function for_requirements( RequirementSet $set, int $exclude_order_id = 0, bool $subtract_holds = true ): Availability {
		return $this->calculator->calculate( $set, $this->available( $set->item_ids(), $exclude_order_id, $subtract_holds ) );
	}
}
