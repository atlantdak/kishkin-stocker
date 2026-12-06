<?php
/**
 * Stocker - Example data: a perfume workshop.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Setup;

use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemData;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\RequirementService;
use Stocker\Stock\StockService;
use Throwable;
use WC_Product_Simple;

defined( 'ABSPATH' ) || exit;

/**
 * "Load perfume example" and "Remove example" (R17). Loading creates 8 components and one draft product with a
 * recipe, all through the normal write paths (`StockService::create_item()`, `RequirementService::save()`), and
 * remembers what it created in the `stocker_example` option. Loading twice is refused while that option exists.
 * Removing deletes the product, then deletes each created component nobody else uses and archives the rest.
 *
 * A load is single-flight (an `add_option()` lock, which the options table's unique key settles between concurrent
 * requests) and records every ID in the option the moment it exists. When the load fails it removes what it had
 * created before it rethrows, and when even that cannot run (a fatal error, a timeout) the option still lists
 * everything that exists, so "Remove example" finishes the cleanup.
 *
 * @since 1.1.0
 */
final class ExampleData {

	public const OPTION = 'stocker_example';

	/**
	 * Option row held while a load runs, and how long a holder that never finished keeps it.
	 */
	public const LOCK_OPTION = 'stocker_example_lock';
	private const LOCK_TTL   = 300;

	/**
	 * Constructor.
	 *
	 * @param StockService       $stock        Stock writes.
	 * @param RequirementService $requirements Recipe saving.
	 */
	public function __construct(
		private readonly StockService $stock,
		private readonly RequirementService $requirements
	) {
	}

	/**
	 * What the example created, or null when it is not loaded.
	 *
	 * @since 1.1.0
	 *
	 * @return array{item_ids: list<int>, product_ids: list<int>, created_at: string}|null
	 */
	public function state(): ?array {
		$value = get_option( self::OPTION, false );

		if ( ! is_array( $value ) ) {
			return null;
		}

		return array(
			'item_ids'    => $this->ids( $value['item_ids'] ?? null ),
			'product_ids' => $this->ids( $value['product_ids'] ?? null ),
			'created_at'  => isset( $value['created_at'] ) && is_string( $value['created_at'] ) ? $value['created_at'] : '',
		);
	}

	/**
	 * Creates the example.
	 *
	 * @since 1.1.0
	 *
	 * @return array{item_ids: list<int>, product_ids: list<int>, created_at: string}
	 *
	 * @throws ValidationException With `example` => `exists` when it is already loaded.
	 */
	public function load(): array {
		if ( ! $this->acquire_lock() ) {
			throw new ValidationException( array( 'example' => 'exists' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		try {
			// Checked under the lock: a load that finished while this request waited for it counts.
			if ( null !== $this->state() ) {
				throw new ValidationException( array( 'example' => 'exists' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
			}

			return $this->create();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Creates the components and the product, recording each ID as it exists; removes them again when a step fails.
	 *
	 * @return array{item_ids: list<int>, product_ids: list<int>, created_at: string}
	 *
	 * @throws Throwable Whatever made a step fail, after the cleanup.
	 */
	private function create(): array {
		$user_id = get_current_user_id();
		$context = new MovementContext( MovementReason::Manual, $user_id > 0 ? $user_id : null, null, null, '' );
		$state   = array(
			'item_ids'    => array(),
			'product_ids' => array(),
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		$lines   = array();
		$product = null;

		update_option( self::OPTION, $state, false );

		try {
			foreach ( $this->components() as $key => $component ) {
				$item = $this->stock->create_item(
					StockItemData::create( $component['name'], null, $component['unit'], Quantity::from_string( $component['low_stock'] ), StockItemStatus::Active, '' ),
					Quantity::from_string( $component['stock'] ),
					$context
				);

				$state['item_ids'][] = $item->id;
				$lines[ $key ]       = new Requirement( $item->id, Quantity::from_string( $component['per_unit'] ) );
				update_option( self::OPTION, $state, false );
			}

			$product = new WC_Product_Simple();
			$product->set_name( __( 'Perfume Rose (example)', 'kishkin-stocker' ) );
			$product->set_status( 'draft' );
			$product->set_regular_price( '25' );
			$product->save();

			$state['product_ids'][] = $product->get_id();
			update_option( self::OPTION, $state, false );

			$this->requirements->save( $product->get_id(), array_values( $lines ) );
		} catch ( Throwable $e ) {
			// A save that threw after the product row was inserted still left an ID on the object.
			if ( null !== $product && $product->get_id() > 0 && ! in_array( $product->get_id(), $state['product_ids'], true ) ) {
				$state['product_ids'][] = $product->get_id();
				update_option( self::OPTION, $state, false );
			}

			try {
				$this->remove();
			} catch ( Throwable $cleanup ) {
				// The option keeps what exists, so "Remove example" can finish what this could not.
				unset( $cleanup );
			}

			throw $e;
		}//end try

		return $state;
	}

	/**
	 * Takes the load lock: the first caller wins because `option_name` is a UNIQUE KEY; a holder that never finished
	 * loses it after the TTL.
	 */
	private function acquire_lock(): bool {
		$now = time();

		if ( add_option( self::LOCK_OPTION, (string) $now, '', false ) ) {
			return true;
		}

		$held_since = get_option( self::LOCK_OPTION );

		if ( false === $held_since || ( $now - (int) $held_since ) < self::LOCK_TTL ) {
			return false;
		}

		return update_option( self::LOCK_OPTION, (string) $now, false );
	}

	/**
	 * Removes the example: deletes its product, then each of its components that no recipe uses and that never moved,
	 * and archives the others.
	 *
	 * @since 1.1.0
	 *
	 * @return array{products_deleted: int, items_deleted: int, items_archived: list<array{id: int, name: string}>}
	 *
	 * @throws ValidationException With `example` => `missing` when it is not loaded.
	 */
	public function remove(): array {
		$state = $this->state();

		if ( null === $state ) {
			throw new ValidationException( array( 'example' => 'missing' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		$products = 0;

		foreach ( $state['product_ids'] as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( $product instanceof \WC_Product ) {
				$product->delete( true );
				++$products;
			}
		}

		$deleted  = 0;
		$archived = array();

		foreach ( $state['item_ids'] as $item_id ) {
			if ( $this->stock->discard_if_untouched( $item_id ) ) {
				++$deleted;
				continue;
			}

			$item = $this->archive( $item_id );

			if ( null !== $item ) {
				$archived[] = array(
					'id'   => $item->id,
					'name' => $item->name,
				);
			}
		}

		delete_option( self::OPTION );

		return array(
			'products_deleted' => $products,
			'items_deleted'    => $deleted,
			'items_archived'   => $archived,
		);
	}

	/**
	 * Archives one component, keeping its other fields as they are under the row lock.
	 *
	 * @param int $item_id Component ID.
	 * @return StockItem|null Null when the component no longer exists.
	 */
	private function archive( int $item_id ): ?StockItem {
		try {
			return $this->stock->update_item(
				$item_id,
				static fn ( StockItem $current ): StockItemData => StockItemData::create( $current->name, $current->sku, $current->unit, $current->low_stock, StockItemStatus::Archived, $current->notes )
			);
		} catch ( \Stocker\Domain\NotFoundException $e ) {
			return null;
		}
	}

	/**
	 * The example's components and the recipe's amounts per unit.
	 *
	 * @return array<string, array{name: string, unit: string, stock: string, low_stock: string, per_unit: string}>
	 */
	private function components(): array {
		return array(
			'oil'     => array(
				'name'      => __( 'Rose essential oil', 'kishkin-stocker' ),
				'unit'      => 'ml',
				'stock'     => '500',
				'low_stock' => '100',
				'per_unit'  => '6',
			),
			'alcohol' => array(
				'name'      => __( 'Perfumer’s alcohol', 'kishkin-stocker' ),
				'unit'      => 'ml',
				'stock'     => '5000',
				'low_stock' => '1000',
				'per_unit'  => '21',
			),
			'water'   => array(
				'name'      => __( 'Distilled water', 'kishkin-stocker' ),
				'unit'      => 'ml',
				'stock'     => '3000',
				'low_stock' => '500',
				'per_unit'  => '3',
			),
			'bottle'  => array(
				'name'      => __( 'Glass bottle 30 ml', 'kishkin-stocker' ),
				'unit'      => 'pcs',
				'stock'     => '120',
				'low_stock' => '20',
				'per_unit'  => '1',
			),
			'cap'     => array(
				'name'      => __( 'Spray cap', 'kishkin-stocker' ),
				'unit'      => 'pcs',
				'stock'     => '150',
				'low_stock' => '20',
				'per_unit'  => '1',
			),
			'label'   => array(
				'name'      => __( 'Label', 'kishkin-stocker' ),
				'unit'      => 'pcs',
				'stock'     => '200',
				'low_stock' => '30',
				'per_unit'  => '1',
			),
			'box'     => array(
				'name'      => __( 'Gift box', 'kishkin-stocker' ),
				'unit'      => 'pcs',
				'stock'     => '60',
				'low_stock' => '10',
				'per_unit'  => '1',
			),
			'ribbon'  => array(
				'name'      => __( 'Ribbon', 'kishkin-stocker' ),
				'unit'      => 'm',
				'stock'     => '25',
				'low_stock' => '5',
				'per_unit'  => '0.4',
			),
		);
	}

	/**
	 * Positive integer IDs from a stored value.
	 *
	 * @param mixed $value Stored value.
	 * @return list<int>
	 */
	private function ids( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array();

		foreach ( $value as $id ) {
			if ( is_int( $id ) && $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
