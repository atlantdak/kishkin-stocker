<?php
/**
 * Stocker - Stock item consumption of product lines.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Domain\Quantity;
use Stocker\Domain\RequirementSet;
use Stocker\Stock\ReadyUnits;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Which product lines consume stock items, and what they need together once ready units cover what they can.
 *
 * Shared by cart validation (`CartValidator`) and checkout holds (`HoldService`), so both apply
 * the same managed and backorders rules.
 *
 * @since 1.0.0
 */
final class ConsumptionCalculator {

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver $resolver Requirement resolver.
	 * @param ReadyUnits          $ready    Ready units lookups.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly ReadyUnits $ready
	) {
	}

	/**
	 * Whether lines of this product consume stock items: Stocker manages it, and WooCommerce's
	 * backorders rule does not exempt it. Mirrors WooCommerce's reservation and cart stock checks
	 * (`ReserveStock.php:122`, `class-wc-cart.php:897`), which skip a line entirely once its product
	 * allows backorders.
	 *
	 * Under the strict backorder policy `BackorderPolicy` makes `backorders_allowed()` false for managed
	 * products, so their lines consume stock items too.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @throws \Stocker\Database\DatabaseException When the requirements cannot be read.
	 */
	public function consumes_stock_items( WC_Product $product ): bool {
		return $this->resolver->is_managed( $product ) && ! $product->backorders_allowed();
	}

	/**
	 * Units per product or variation of the lines that consume stock items, grouped by the product's own ID
	 * (`WC_Product::get_id()`, never `get_stock_managed_by_id()`, which collapses distinct variations sharing
	 * their parent's stock management), so repeated cart lines of the same product or variation still add up
	 * while each variation keeps its own composition and counted ready units item.
	 *
	 * @since 1.0.0
	 *
	 * @param array $lines Product and units per line.
	 * @return array<int, array{units: Quantity, set: RequirementSet, ready_item_id: int|null}> Ascending by product.
	 *
	 * @phpstan-param list<array{0: WC_Product, 1: int|float}> $lines
	 *
	 * @throws \Stocker\Database\DatabaseException When requirements or ready units cannot be read.
	 */
	public function demand( array $lines ): array {
		$demand = array();

		foreach ( $lines as $line ) {
			if ( ! $this->consumes_stock_items( $line[0] ) ) {
				continue;
			}

			$key = $line[0]->get_id();

			if ( ! isset( $demand[ $key ] ) ) {
				$demand[ $key ] = array(
					'units'         => Quantity::zero(),
					'set'           => $this->resolver->for_product( $line[0] ),
					'ready_item_id' => $this->ready->counted_item( $line[0] )?->id,
				);
			}

			$demand[ $key ]['units'] = $demand[ $key ]['units']->add( Quantity::from_number( $line[1] ) );
		}

		ksort( $demand );

		return $demand;
	}

	/**
	 * Stock item IDs a demand touches: compositions and ready units items, ascending (the lock order).
	 *
	 * @since 1.0.0
	 *
	 * @param array $demand Result of demand().
	 * @return array
	 *
	 * @phpstan-param array<int, array{units: Quantity, set: RequirementSet, ready_item_id: int|null}> $demand
	 * @phpstan-return list<int>
	 */
	public function item_ids( array $demand ): array {
		$ids = array();

		foreach ( $demand as $row ) {
			$ids = array_merge( $ids, $row['set']->item_ids(), null === $row['ready_item_id'] ? array() : array( $row['ready_item_id'] ) );
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * What a demand needs from each stock item: whole units covered by available ready units are needed from the
	 * ready units item, the rest from the composition (spec 2026-09-15 §5). A ready units item is never short.
	 *
	 * @since 1.0.0
	 *
	 * @param array                $demand    Result of demand().
	 * @param array<int, Quantity> $available Stock minus other orders' active holds, per item.
	 * @return array<int, Quantity>
	 *
	 * @phpstan-param array<int, array{units: Quantity, set: RequirementSet, ready_item_id: int|null}> $demand
	 */
	public function split( array $demand, array $available ): array {
		$required = array();
		$one      = Quantity::from_int( 1 );

		foreach ( $demand as $row ) {
			$covered = Quantity::zero();

			if ( null !== $row['ready_item_id'] ) {
				$id      = $row['ready_item_id'];
				$free    = ( $available[ $id ] ?? Quantity::zero() )->subtract( $required[ $id ] ?? Quantity::zero() );
				$covered = Quantity::from_int( min( $row['units']->divide_floor( $one ), $free->divide_floor( $one ) ) );

				if ( $covered->is_positive() ) {
					$required[ $id ] = ( $required[ $id ] ?? Quantity::zero() )->add( $covered );
				}
			}

			foreach ( $row['set']->consumption( $row['units']->subtract( $covered ) ) as $item_id => $needed ) {
				$required[ $item_id ] = ( $required[ $item_id ] ?? Quantity::zero() )->add( $needed );
			}
		}

		return $required;
	}
}
