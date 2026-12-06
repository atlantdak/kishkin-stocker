<?php
/**
 * Stocker - Product breakdown.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\StockState;
use Stocker\Stock\AvailabilityService;
use Stocker\Stock\ReadyUnits;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * How many units a product can make and what each stock item allows.
 *
 * @since 1.0.0
 */
final class ProductBreakdown {

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver $resolver     Resolver.
	 * @param AvailabilityService $availability Availability.
	 * @param StockItemRepository $items        Items.
	 * @param ReadyUnits          $ready        Ready units lookups.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly AvailabilityService $availability,
		private readonly StockItemRepository $items,
		private readonly ReadyUnits $ready
	) {
	}

	/**
	 * Breakdown for one product or variation: rows whenever it has a composition (a product in `off` is previewed
	 * too), its stock mode, recorded ready units and the stock WooCommerce gets while it counts.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product   Product.
	 * @param bool       $with_held Add `held` (stock minus availability) to each row; costs one holds query.
	 * @return array{managed: bool, buildable: int|null, bottleneck: array{item_id: int, name: string|null, stock: string, unit: string|null, stock_state: string|null}|null, rows: list<array{item_id: int, name: string|null, unit: string|null, per_unit: string, stock: string, enough_for: int, limits: bool, held?: string}>, stock_mode: string, ready: int|null, shop_stock: int|null}
	 */
	public function for_product( WC_Product $product, bool $with_held = false ): array {
		$managed      = $this->resolver->is_managed( $product );
		$mode         = $this->resolver->stock_mode( $product );
		$set          = $this->resolver->for_product( $product );
		$requirements = $set->all();
		$ready_item   = RequirementResolver::STOCK_READY === $mode ? $this->ready->item( $product ) : null;
		$ready        = null === $ready_item ? null : $ready_item->stock->divide_floor( Quantity::from_int( 1 ) );

		if ( array() === $requirements ) {
			return array(
				'managed'    => $managed,
				'buildable'  => null,
				'bottleneck' => null,
				'rows'       => array(),
				'stock_mode' => $mode,
				'ready'      => $ready,
				'shop_stock' => null,
			);
		}

		$ids          = array_keys( $requirements );
		$stock        = $this->availability->available( $ids, 0, false );
		$held         = $with_held ? $this->availability->available( $ids ) : array();
		$availability = $this->availability->for_requirements( $set, 0, false );
		$items        = $this->items->find_many( $ids );
		$rows         = array();

		foreach ( $requirements as $item_id => $requirement ) {
			$item      = $items[ $item_id ] ?? null;
			$available = $stock[ $item_id ] ?? Quantity::zero();
			$row       = array(
				'item_id'    => $item_id,
				'name'       => $item?->name,
				'unit'       => $item?->unit,
				'per_unit'   => $requirement->quantity->to_string(),
				'stock'      => $available->to_string(),
				'enough_for' => $available->divide_floor( $requirement->quantity ),
				'limits'     => $availability->bottleneck_item_id === $item_id,
			);

			if ( $with_held ) {
				$row['held'] = $available->subtract( $held[ $item_id ] ?? Quantity::zero() )->to_string();
			}

			$rows[] = $row;
		}

		$bottleneck = null;

		if ( null !== $availability->bottleneck_item_id ) {
			$item       = $items[ $availability->bottleneck_item_id ] ?? null;
			$bottleneck = array(
				'item_id'     => $availability->bottleneck_item_id,
				'name'        => $item?->name,
				'stock'       => ( $stock[ $availability->bottleneck_item_id ] ?? Quantity::zero() )->to_string(),
				'unit'        => $item?->unit,
				'stock_state' => $this->bottleneck_stock_state( $item ),
			);
		}

		return array(
			'managed'    => $managed,
			'buildable'  => $availability->buildable,
			'bottleneck' => $bottleneck,
			'rows'       => $rows,
			'stock_mode' => $mode,
			'ready'      => $ready,
			'shop_stock' => $managed && null !== $availability->buildable ? $this->ready->units( $product ) + $availability->buildable : null,
		);
	}

	/**
	 * Stock state of a bottleneck item, agreeing with the zeroed `"0"` stock the breakdown reports
	 * for an archived item (`StockItem::stock_state()` ignores status and would otherwise report
	 * the item's own, non-zeroed stock level).
	 *
	 * @param StockItem|null $item Bottleneck item, when known.
	 */
	private function bottleneck_stock_state( ?StockItem $item ): ?string {
		if ( null === $item ) {
			return null;
		}

		return StockItemStatus::Archived === $item->status ? StockState::Out->value : $item->stock_state()->value;
	}
}
