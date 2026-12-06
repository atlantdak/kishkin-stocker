<?php
/**
 * Stocker - "Can make" read model.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Availability;
use Stocker\Domain\AvailabilityCalculator;
use Stocker\Domain\Quantity;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\RequirementResolver;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * How many units each product can make from its components right now, and which component limits it.
 *
 * Reads plain stock (checkout holds are not subtracted), like the figure materialized into WooCommerce stock; the
 * number of queries against the `stocker_*` tables does not depend on how many products are asked for: the stored
 * recipes are primed once, the components are read once, and the limiting components' names once.
 *
 * Variable products (R16): a variation has its own number; the variable product shows the range over its counting
 * variations, with the limiting component of the smallest. A sum would overstate what can be made, because the
 * variations share components. Variations that do not count are ignored; with none counting there is no number.
 *
 * @since 1.1.0
 *
 * @phpstan-type Limit array{item_id: int, name: string|null, stock: string, unit: string|null}
 * @phpstan-type Row array{can_make: int|null, limited_by: Limit|null, mode: string, range?: array{min: int, max: int}}
 */
final class CanMakeService {

	/**
	 * Most product IDs one read takes.
	 */
	public const MAX_IDS = 100;

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver    $resolver     Recipes and stock modes.
	 * @param RequirementRepository  $requirements Recipe storage, primed once per read.
	 * @param AvailabilityService    $availability Plain stock per component.
	 * @param StockItemRepository    $items        Components, for the limiting one's name.
	 * @param ProductRepository      $products     Variations of variable products in one query.
	 * @param AvailabilityCalculator $calculator   Buildable units and the bottleneck.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly RequirementRepository $requirements,
		private readonly AvailabilityService $availability,
		private readonly StockItemRepository $items,
		private readonly ProductRepository $products,
		private readonly AvailabilityCalculator $calculator
	) {
	}

	/**
	 * Reads "Can make" for products, variations and variable products.
	 *
	 * @since 1.1.0
	 *
	 * @param array $product_ids Product or variation IDs: positive integers, duplicates ignored, at most 100.
	 * @return array<int, array<string, mixed>> Keyed by product ID in the given order; IDs without a product are
	 *                                          omitted. `can_make` is null while the product does not count.
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return array<int, Row>
	 *
	 * @throws ValidationException With `product_ids` => `invalid` or `too_many`.
	 * @throws \Stocker\Database\DatabaseException When a read fails.
	 */
	public function for_products( array $product_ids ): array {
		$ids = $this->batch_ids( $product_ids );

		if ( array() === $ids ) {
			return array();
		}

		$variation_ids = $this->products->variation_ids_for_parents( $ids );
		$all           = array_values( array_unique( array_merge( $ids, $variation_ids ) ) );

		_prime_post_caches( $all, true, true );
		update_meta_cache( 'post', $all );

		// The memo serves this read only: dropped on the way out, so a long-lived process never reads stale recipes.
		try {
			$this->requirements->prime( $all );

			return $this->rows( $ids, $variation_ids );
		} finally {
			$this->requirements->forget_primed();
		}
	}

	/**
	 * Builds the rows once the recipes are primed.
	 *
	 * @param array $ids           Requested IDs.
	 * @param array $variation_ids Variations of the requested variable products.
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<int> $variation_ids
	 * @phpstan-return array<int, Row>
	 */
	private function rows( array $ids, array $variation_ids ): array {
		$loaded = array();

		foreach ( array_values( array_unique( array_merge( $ids, $variation_ids ) ) ) as $id ) {
			$product = wc_get_product( $id );

			if ( $product instanceof WC_Product ) {
				$loaded[ $id ] = $product;
			}
		}

		$sets = array();

		foreach ( $loaded as $id => $product ) {
			if ( $product instanceof WC_Product_Variable ) {
				continue;
			}

			$sets[ $id ] = $this->resolver->is_managed( $product ) ? $this->resolver->for_product( $product ) : null;
		}

		$item_ids = array();

		foreach ( $sets as $set ) {
			if ( null !== $set ) {
				$item_ids = array_merge( $item_ids, $set->item_ids() );
			}
		}

		$available = $this->availability->available( array_values( array_unique( $item_ids ) ), 0, false );
		$counts    = array();

		foreach ( $sets as $id => $set ) {
			$counts[ $id ] = null === $set ? null : $this->calculator->calculate( $set, $available );
		}

		$limits = $this->limits( $counts, $available );
		$rows   = array();

		foreach ( $ids as $id ) {
			$product = $loaded[ $id ] ?? null;

			if ( null === $product ) {
				continue;
			}

			$rows[ $id ] = $product instanceof WC_Product_Variable
				? $this->variable_row( $product, $loaded, $counts, $limits )
				: $this->row( $product, $counts[ $id ] ?? null, $limits );
		}

		return $rows;
	}

	/**
	 * Row of a simple product or a variation.
	 *
	 * @param WC_Product                       $product Product.
	 * @param Availability|null                $count   Buildable units; null while it does not count.
	 * @param array<int, array<string, mixed>> $limits  Limiting component per item ID.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array<int, Limit> $limits
	 * @phpstan-return Row
	 */
	private function row( WC_Product $product, ?Availability $count, array $limits ): array {
		return array(
			'can_make'   => $count?->buildable,
			'limited_by' => null === $count || null === $count->bottleneck_item_id ? null : ( $limits[ $count->bottleneck_item_id ] ?? null ),
			'mode'       => $this->resolver->stock_mode( $product ),
		);
	}

	/**
	 * Row of a variable product: the range over its counting variations.
	 *
	 * @param WC_Product_Variable              $variable Variable product.
	 * @param array<int, WC_Product>           $loaded Every loaded product.
	 * @param array<int, Availability|null>    $counts Buildable units per product ID.
	 * @param array<int, array<string, mixed>> $limits Limiting component per item ID.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array<int, Limit> $limits
	 * @phpstan-return Row
	 */
	private function variable_row( WC_Product_Variable $variable, array $loaded, array $counts, array $limits ): array {
		$modes = array();
		$least = null;
		$most  = null;

		foreach ( $loaded as $id => $variation ) {
			if ( ! $variation instanceof WC_Product_Variation || $variation->get_parent_id() !== $variable->get_id() ) {
				continue;
			}

			$modes[] = $this->resolver->stock_mode( $variation );
			$count   = $counts[ $id ] ?? null;

			if ( null === $count || null === $count->buildable ) {
				continue;
			}

			if ( null === $least || $count->buildable < $least->buildable ) {
				$least = $count;
			}

			if ( null === $most || $count->buildable > $most ) {
				$most = $count->buildable;
			}
		}

		$row = array(
			'can_make'   => $least?->buildable,
			'limited_by' => null === $least || null === $least->bottleneck_item_id ? null : ( $limits[ $least->bottleneck_item_id ] ?? null ),
			'mode'       => RequirementResolver::shared_mode( $modes ),
		);

		if ( null !== $least && null !== $least->buildable && null !== $most ) {
			$row['range'] = array(
				'min' => $least->buildable,
				'max' => $most,
			);
		}

		return $row;
	}

	/**
	 * Name, unit and stock of every limiting component, in one query.
	 *
	 * @param array<int, Availability|null> $counts    Buildable units per product ID.
	 * @param array<int, Quantity>          $available Plain stock per component.
	 * @return array<int, array<string, mixed>> Keyed by item ID.
	 *
	 * @phpstan-return array<int, Limit>
	 */
	private function limits( array $counts, array $available ): array {
		$bottlenecks = array();

		foreach ( $counts as $count ) {
			if ( null !== $count && null !== $count->bottleneck_item_id ) {
				$bottlenecks[ $count->bottleneck_item_id ] = $count->bottleneck_item_id;
			}
		}

		$items  = $this->items->find_many( array_values( $bottlenecks ) );
		$limits = array();

		foreach ( $bottlenecks as $item_id ) {
			$item               = $items[ $item_id ] ?? null;
			$limits[ $item_id ] = array(
				'item_id' => $item_id,
				'name'    => $item?->name,
				'stock'   => ( $available[ $item_id ] ?? Quantity::zero() )->to_string(),
				'unit'    => $item?->unit,
			);
		}

		return $limits;
	}

	/**
	 * Validates the requested IDs.
	 *
	 * @param array $product_ids Requested IDs.
	 * @return array Unique IDs in request order.
	 *
	 * @phpstan-param array<mixed> $product_ids
	 * @phpstan-return list<int>
	 *
	 * @throws ValidationException With `product_ids` => `invalid` or `too_many`.
	 */
	private function batch_ids( array $product_ids ): array {
		$ids = array();

		foreach ( $product_ids as $product_id ) {
			if ( ! is_int( $product_id ) || $product_id < 1 ) {
				throw new ValidationException( array( 'product_ids' => 'invalid' ) );
			}

			$ids[ $product_id ] = $product_id;
		}

		if ( count( $ids ) > self::MAX_IDS ) {
			throw new ValidationException( array( 'product_ids' => 'too_many' ) );
		}

		return array_values( $ids );
	}
}
