<?php
/**
 * Stocker - WP-CLI commands.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Cli;

use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\ValidationException;
use Stocker\Stock\InsufficientStockException;
use Stocker\Stock\ProductStockService;
use Stocker\Tools\RepairService;
use WC_Product;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Repairs Stocker data.
 *
 * @since 1.0.0
 */
final class CliCommand {

	/**
	 * Constructor.
	 *
	 * @param RepairService       $repair      Repair actions.
	 * @param ProductStockService $stock_modes Stock modes and Make units.
	 */
	public function __construct(
		private readonly RepairService $repair,
		private readonly ProductStockService $stock_modes
	) {
	}

	/**
	 * Recalculates WooCommerce stock of products that use stock items.
	 *
	 * ## OPTIONS
	 *
	 * [<product_id>...]
	 * : Product, variation or variable parent IDs.
	 *
	 * [--all]
	 * : Recalculate every product that has stock item requirements.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stocker recalc --all
	 *     wp stocker recalc 318 322
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>    $args       Product IDs.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function recalc( array $args, array $assoc_args ): void {
		$all = isset( $assoc_args['all'] );
		$ids = array_values( array_filter( array_map( 'absint', $args ) ) );

		if ( $all && array() !== $ids ) {
			WP_CLI::error( 'Pass product IDs or --all, not both.' );
			return;
		}

		if ( ! $all && array() === $ids ) {
			WP_CLI::error( 'Pass product IDs or --all.' );
			return;
		}

		$result = $this->repair->recalculate( $all ? array() : $ids );

		if ( $result['orphans_removed'] > 0 ) {
			WP_CLI::log( sprintf( 'Removed %d orphaned requirement line(s).', $result['orphans_removed'] ) );
		}

		WP_CLI::log( sprintf( '%1$d product(s) considered, %2$d recalculated inline.', $result['products'], $result['products'] - count( $result['failed'] ) ) );

		if ( array() !== $result['failed'] ) {
			WP_CLI::log( sprintf( 'Failed to recalculate inline: %s.', implode( ', ', $result['failed'] ) ) );
			WP_CLI::error( sprintf( '%d product(s) were queued for retry; see WooCommerce → Status → Logs for details.', count( $result['failed'] ) ) );
			return;
		}

		if ( $result['queued'] ) {
			WP_CLI::success( sprintf( 'Queued %d products for recalculation in Action Scheduler.', $result['products'] ) );
			return;
		}

		WP_CLI::success( sprintf( 'Recalculated %d products.', $result['products'] ) );
	}

	/**
	 * Reconciles stock item consumption of one order with WooCommerce's reduced stock.
	 *
	 * ## OPTIONS
	 *
	 * <order_id>
	 * : Order ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stocker reconcile 1042
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $args Order ID.
	 */
	public function reconcile( array $args ): void {
		$order_id = absint( $args[0] ?? 0 );

		try {
			$result = $this->repair->reconcile_order( $order_id );
		} catch ( NotFoundException $e ) {
			WP_CLI::error( sprintf( 'Order %d does not exist.', $order_id ) );
			return;
		}

		foreach ( $result['movements'] as $movement ) {
			WP_CLI::log( sprintf( 'Component %1$d: %2$s (stock after %3$s)', $movement->item_id, $movement->delta->to_string(), $movement->stock_after->to_string() ) );
		}

		WP_CLI::success( sprintf( 'Order %1$d: %2$d lines checked, %3$d movements recorded.', $order_id, $result['lines'], count( $result['movements'] ) ) );
	}

	/**
	 * Records finished units made from stock items: subtracts the stock items and adds ready units.
	 *
	 * ## OPTIONS
	 *
	 * <product_id>
	 * : Product or variation that counts ready units plus what can be made.
	 *
	 * <units>
	 * : Whole number of units made.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stocker make 318 10
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $args Product ID and units.
	 */
	public function make( array $args ): void {
		$product_id = absint( $args[0] ?? 0 );
		$product    = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			WP_CLI::error( sprintf( 'Product %d does not exist.', $product_id ) );
			return;
		}

		$units_arg = $args[1] ?? '';

		// A plain (int) cast would silently truncate a fractional count (e.g. "2.5" -> 2) instead of
		// rejecting it; only a whole, optionally signed number is accepted here. Negative numbers are
		// let through so ProductStockService::make() rejects them with the same "units: invalid" message.
		if ( 1 !== preg_match( '/^-?\d+$/', $units_arg ) ) {
			WP_CLI::error( 'Nothing was recorded (units: invalid).' );
			return;
		}

		$user_id = get_current_user_id();

		try {
			$result = $this->stock_modes->make( $product, (int) $units_arg, null, new MovementContext( MovementReason::Production, $user_id > 0 ? $user_id : null ) );
		} catch ( ValidationException $e ) {
			$codes = array();

			foreach ( $e->errors() as $field => $code ) {
				$codes[] = $field . ': ' . $code;
			}

			WP_CLI::error( sprintf( 'Nothing was recorded (%s).', implode( ', ', $codes ) ) );
			return;
		} catch ( InsufficientStockException $e ) {
			foreach ( $e->shortages() as $shortage ) {
				WP_CLI::log( sprintf( 'Not enough %1$s: %2$s %3$s needed, %4$s in stock.', $shortage['name'] ?? '#' . $shortage['item_id'], $shortage['needed'], $shortage['unit'] ?? '', $shortage['stock'] ) );
			}

			WP_CLI::error( 'Nothing was recorded.' );
			return;
		}

		foreach ( $result['held'] as $row ) {
			WP_CLI::warning( sprintf( '%1$s %2$s of %3$s is held by unpaid orders.', $row['held'], $row['unit'], $row['name'] ) );
		}

		foreach ( $result['movements'] as $movement ) {
			WP_CLI::log( sprintf( 'Component %1$d: %2$s (stock after %3$s)', $movement->item_id, $movement->delta->to_string(), $movement->stock_after->to_string() ) );
		}

		WP_CLI::success( sprintf( 'Ready units: %s.', $result['ready']->stock->to_string() ) );
	}
}
