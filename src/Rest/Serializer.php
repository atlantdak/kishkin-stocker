<?php
/**
 * Stocker - REST serializer.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Automattic\WooCommerce\Utilities\OrderUtil;
use DateTimeImmutable;
use DateTimeZone;
use Stocker\Domain\Movement;
use Stocker\Domain\StockItem;
use WC_Product;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Converts domain objects into REST response arrays.
 *
 * @since 1.0.0
 */
final class Serializer {

	/**
	 * Stock item.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItem $item Item.
	 * @return array<string, mixed>
	 */
	public function item( StockItem $item ): array {
		return array(
			'id'          => $item->id,
			'name'        => $item->name,
			'sku'         => $item->sku,
			'unit'        => $item->unit,
			'stock'       => $item->stock->to_string(),
			'low_stock'   => $item->low_stock?->to_string(),
			'status'      => $item->status->value,
			'stock_state' => $item->stock_state()->value,
			'notes'       => $item->notes,
			'created_at'  => $this->datetime( $item->created_at ),
			'updated_at'  => $this->datetime( $item->updated_at ),
			'product_id'  => $item->product_id,
		);
	}

	/**
	 * Stock movement.
	 *
	 * @since 1.0.0
	 *
	 * @param Movement $movement Movement.
	 * @return array<string, mixed>
	 */
	public function movement( Movement $movement ): array {
		return array(
			'id'            => $movement->id,
			'item_id'       => $movement->item_id,
			'delta'         => $movement->delta->to_string(),
			'stock_after'   => $movement->stock_after->to_string(),
			'reason'        => $movement->reason->value,
			'order_id'      => $movement->order_id,
			'order_item_id' => $movement->order_item_id,
			'user_id'       => $movement->user_id,
			'note'          => $movement->note,
			'created_at'    => $this->datetime( $movement->created_at ),
			'batch_id'      => $movement->batch_id,
		);
	}

	/**
	 * Movement with display context for lists.
	 *
	 * @since 1.0.0
	 *
	 * @param Movement              $movement Movement.
	 * @param array<int, StockItem> $items    Items keyed by ID (for names and units).
	 * @return array<string, mixed>
	 */
	public function movement_row( Movement $movement, array $items ): array {
		$item = $items[ $movement->item_id ] ?? null;
		$user = null === $movement->user_id ? false : get_userdata( $movement->user_id );

		return array_merge(
			$this->movement( $movement ),
			array(
				'item_name'     => $item?->name,
				'item_unit'     => $item?->unit,
				'order_url'     => null === $movement->order_id ? null : OrderUtil::get_order_admin_edit_url( $movement->order_id ),
				'user_name'     => false === $user ? null : $user->display_name,
				'user_edit_url' => false === $user ? null : $this->user_edit_url( $user->ID ),
			)
		);
	}

	/**
	 * Admin link for a user, or null when the viewer cannot edit that user: own profile for the current user,
	 * `user-edit.php` for users the viewer may edit.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 */
	public function user_edit_url( int $user_id ): ?string {
		if ( get_current_user_id() === $user_id ) {
			return admin_url( 'profile.php' );
		}

		if ( ! current_user_can( 'edit_users' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return null;
		}

		return add_query_arg( 'user_id', $user_id, admin_url( 'user-edit.php' ) );
	}

	/**
	 * Product or variation summary.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	public function product_summary( WC_Product $product ): array {
		$parent_id = $product instanceof WC_Product_Variation ? $product->get_parent_id() : 0;

		return array(
			'id'             => $product->get_id(),
			'name'           => $product->get_name(),
			'type'           => $product->get_type(),
			'parent_id'      => $parent_id,
			'sku'            => $product->get_sku(),
			'stock_quantity' => $product->get_stock_quantity(),
			'stock_status'   => $product->get_stock_status(),
			'edit_url'       => get_edit_post_link( $parent_id > 0 ? $parent_id : $product->get_id(), 'raw' ),
		);
	}

	/**
	 * GMT MySQL datetime → ISO-8601 UTC.
	 *
	 * @since 1.0.0
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 */
	public function datetime( string $gmt ): string {
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $gmt, new DateTimeZone( 'UTC' ) );

		return false === $parsed ? $gmt : $parsed->format( 'Y-m-d\TH:i:s\Z' );
	}
}
