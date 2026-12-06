<?php
/**
 * Stocker - Movement context.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Who and what caused a stock movement.
 *
 * @since 1.0.0
 */
final class MovementContext {

	/**
	 * Constructor.
	 *
	 * @param MovementReason $reason        Reason.
	 * @param int|null       $user_id       Acting user.
	 * @param int|null       $order_id      Related order.
	 * @param int|null       $order_item_id Related order line.
	 * @param string         $note          Free text, truncated to 255 characters when stored.
	 * @param string|null    $batch_id      Operation ID shared by every movement of one batch (a UUID), or null.
	 */
	public function __construct(
		public readonly MovementReason $reason,
		public readonly ?int $user_id = null,
		public readonly ?int $order_id = null,
		public readonly ?int $order_item_id = null,
		public readonly string $note = '',
		public readonly ?string $batch_id = null
	) {
	}
}
