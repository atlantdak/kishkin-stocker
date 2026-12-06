<?php
/**
 * Stocker - Stock item entity.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A shared stock item (material, part, packaging) with its current stock.
 *
 * @api
 *
 * @since 1.0.0
 */
final class StockItem {

	/**
	 * Constructor.
	 *
	 * @param int             $id         ID.
	 * @param string          $name       Name.
	 * @param string|null     $sku        SKU.
	 * @param string          $unit       Unit label.
	 * @param Quantity        $stock      Current stock.
	 * @param Quantity|null   $low_stock  Low-stock threshold.
	 * @param StockItemStatus $status     Status.
	 * @param string          $notes      Notes.
	 * @param string          $created_at GMT datetime.
	 * @param string          $updated_at GMT datetime.
	 * @param int|null        $product_id Product or variation whose ready units this item holds; null for a material.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly ?string $sku,
		public readonly string $unit,
		public readonly Quantity $stock,
		public readonly ?Quantity $low_stock,
		public readonly StockItemStatus $status,
		public readonly string $notes,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?int $product_id = null
	) {
	}

	/**
	 * Out when stock ≤ 0, low when stock ≤ threshold, otherwise in stock.
	 *
	 * @since 1.0.0
	 */
	public function stock_state(): StockState {
		if ( ! $this->stock->is_positive() ) {
			return StockState::Out;
		}

		if ( null !== $this->low_stock && ! $this->stock->greater_than( $this->low_stock ) ) {
			return StockState::Low;
		}

		return StockState::In;
	}

	/**
	 * Copy with a different stock value.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $stock New stock.
	 */
	public function with_stock( Quantity $stock ): self {
		return new self( $this->id, $this->name, $this->sku, $this->unit, $stock, $this->low_stock, $this->status, $this->notes, $this->created_at, $this->updated_at, $this->product_id );
	}

	/**
	 * Whether this item holds the ready units of one product or variation.
	 *
	 * @since 1.0.0
	 */
	public function is_ready_units(): bool {
		return null !== $this->product_id;
	}
}
