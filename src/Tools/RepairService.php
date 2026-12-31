<?php
/**
 * Stocker - Repair tools.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Tools;

use Stocker\Database\MovementRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\NotFoundException;
use Stocker\Orders\OrderLineReconciler;
use Stocker\Requirements\RequirementService;
use Stocker\Stock\MaterializationService;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Repair actions shared by WP-CLI and the admin Tools screen.
 *
 * @since 1.0.0
 */
final class RepairService {

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements        Requirement storage.
	 * @param RequirementService     $requirement_service Requirement writes, including orphan cleanup.
	 * @param MaterializationService $materialization     Materialization.
	 * @param OrderLineReconciler    $reconciler          Order line reconciliation.
	 * @param MovementRepository     $movements           Ledger.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly RequirementService $requirement_service,
		private readonly MaterializationService $materialization,
		private readonly OrderLineReconciler $reconciler,
		private readonly MovementRepository $movements
	) {
	}

	/**
	 * Recalculates WooCommerce stock of products that use stock items. When no IDs are given
	 * (recalculating every product), orphaned requirement lines are removed first.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variable parent IDs; empty = every product with requirement lines.
	 * @return array{products: int, queued: bool, failed: list<int>, orphans_removed: int}
	 *
	 * @phpstan-param list<int> $product_ids
	 */
	public function recalculate( array $product_ids = array() ): array {
		$recalculate_all = array() === $product_ids;
		$orphans_removed = $recalculate_all ? $this->requirement_service->delete_orphans() : 0;
		$ids             = $this->materialization->affected_product_ids(
			$recalculate_all ? $this->requirements->product_ids() : $product_ids
		);
		$failed          = $this->materialization->sync( $ids );

		return array(
			'products'        => count( $ids ),
			'queued'          => count( $ids ) > MaterializationService::INLINE_LIMIT || array() !== $failed,
			'failed'          => $failed,
			'orphans_removed' => $orphans_removed,
		);
	}

	/**
	 * Products still waiting for background recalculation.
	 *
	 * @since 1.0.0
	 */
	public function pending_products(): int {
		return count( $this->materialization->pending_product_ids() );
	}

	/**
	 * Re-runs order line reconciliation, puts back what version 1.0.4 and older took for the order's refunds on
	 * WooCommerce 11.4+, and reports the movements it recorded.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id Order ID.
	 * @return array{order_id: int, lines: int, movements: list<Movement>}
	 *
	 * @throws NotFoundException When the order does not exist.
	 */
	public function reconcile_order( int $order_id ): array {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			throw new NotFoundException( 'Order not found.' );
		}

		$known = array();

		foreach ( $this->movements->for_order( $order_id ) as $movement ) {
			$known[ $movement->id ] = true;
		}

		$this->reconciler->reconcile_order( $order );
		$this->reconciler->release_refund_lines( $order );

		$recorded = array_values(
			array_filter(
				$this->movements->for_order( $order_id ),
				static fn ( Movement $movement ): bool => ! isset( $known[ $movement->id ] )
			)
		);

		$lines = 0;

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				++$lines;
			}
		}

		return array(
			'order_id'  => $order_id,
			'lines'     => $lines,
			'movements' => $recorded,
		);
	}
}
