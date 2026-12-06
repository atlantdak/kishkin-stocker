<?php
/**
 * Stocker - Stock movement.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One recorded change of a stock item's stock.
 *
 * @since 1.0.0
 */
final class Movement {

	/**
	 * Constructor.
	 *
	 * @param int            $id            ID.
	 * @param int            $item_id       Stock item ID.
	 * @param Quantity       $delta         Signed change.
	 * @param Quantity       $stock_after   Stock after the change.
	 * @param MovementReason $reason        Reason.
	 * @param int|null       $order_id      Related order.
	 * @param int|null       $order_item_id Related order line.
	 * @param int|null       $user_id       Acting user.
	 * @param string         $note          Note.
	 * @param string         $created_at    GMT datetime.
	 * @param string|null    $batch_id      Operation ID shared by the movements of one batch, or null.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $item_id,
		public readonly Quantity $delta,
		public readonly Quantity $stock_after,
		public readonly MovementReason $reason,
		public readonly ?int $order_id,
		public readonly ?int $order_item_id,
		public readonly ?int $user_id,
		public readonly string $note,
		public readonly string $created_at,
		public readonly ?string $batch_id = null
	) {
	}
}
