<?php
/**
 * Stocker - Saves recipe changes in batches, one composition per row.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use Closure;
use Stocker\Api;
use Stocker\Domain\CompositionChangedException;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Integration\Logger;
use Throwable;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Turns each row's cell changes into the product's new lines and saves them through `Api::save_composition()` with
 * the fingerprint the client read.
 *
 * Every row is its own locked transaction in the core, so a row that fails never undoes the rows saved before it and never
 * stops the rows after it. The whole request runs inside one `Api::batch()`, so a product's stock is materialized once
 * after the last row, however many rows touch it. This class opens no transaction of its own.
 *
 * Nothing a row throws, `Error`s included, aborts the rows after it, and nothing that fails after rows were saved
 * (the stock materialization the core flushes at the end) loses their results: a row that could not be saved reports
 * `error`, and the rows saved before the failure keep their `saved` result.
 *
 * The lines a row is merged into are read once, before the batch and outside any lock. That is safe because
 * `Api::save_composition()` compares the client's fingerprint under the product's row lock and writes nothing on a
 * mismatch: the merge base can only be used when the stored composition still is the one the client saw. The one
 * window left is an A to B to A change between the client's read and the save, which restores the very lines the
 * client saw, so merging into them is what the client meant.
 *
 * @phpstan-type Row array{product_id: int, fingerprint: string, changes: array<int|string, mixed>, variation_mode: string|null}
 * @phpstan-type Result array{product_id: int, status: string, fingerprint?: string, errors?: array<string, string>, message?: string}
 *
 * @since 1.0.0
 */
final class BatchSaver {

	public const SAVED     = 'saved';
	public const CONFLICT  = 'conflict';
	public const INVALID   = 'invalid';
	public const NOT_FOUND = 'not_found';
	public const ERROR     = 'error';

	/**
	 * Product types a composition can be edited on.
	 */
	private const TYPES = array( 'simple', 'variable', 'variation' );

	/**
	 * Constructor.
	 *
	 * @param Closure   $core  Returns the core's API; called only when rows are saved.
	 * @param LineMerge $merge Applies the cell changes to the stored lines.
	 * @phpstan-param Closure(): Api $core
	 */
	public function __construct(
		private readonly Closure $core,
		private readonly LineMerge $merge
	) {
	}

	/**
	 * Saves the rows in the order given.
	 *
	 * @since 1.0.0
	 *
	 * @param array $rows Rows.
	 * @return array One result per row, in the same order.
	 *
	 * @phpstan-param list<Row> $rows
	 * @phpstan-return list<Result>
	 */
	public function save( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}

		$results = array();

		try {
			$api    = $this->api();
			$stored = $api->stored_lines( array_values( array_unique( array_map( static fn ( array $row ): int => $row['product_id'], $rows ) ) ) );

			// The core deduplicates and flushes the materialization once, also if the callback threw.
			$api->batch(
				function () use ( $rows, $stored, $api, &$results ): void {
					foreach ( $rows as $row ) {
						$results[] = $this->save_row( $api, $row, $stored[ $row['product_id'] ] ?? array() );
					}
				}
			);
		} catch ( Throwable $e ) {
			// The flush at the end of the batch, or the read before it. Rows already in `$results` were committed.
			$this->log( sprintf( 'A batch save failed after %1$d of %2$d rows: %3$s: %4$s', count( $results ), count( $rows ), get_class( $e ), $e->getMessage() ) );
		}

		// Rows the loop never reached still get an answer.
		foreach ( array_slice( $rows, count( $results ) ) as $row ) {
			$results[] = $this->failure( $row['product_id'], self::ERROR, array( 'product_id' => 'save_failed' ) );
		}

		return $results;
	}

	/**
	 * One row.
	 *
	 * @param Api   $api     the core's API.
	 * @param array $row     Row.
	 * @param array $current The product's current own lines.
	 * @return array
	 *
	 * @phpstan-param Row $row
	 * @phpstan-param list<Requirement> $current
	 * @phpstan-return Result
	 */
	private function save_row( Api $api, array $row, array $current ): array {
		$id     = $row['product_id'];
		$merged = array();

		try {
			if ( ! self::supported( wc_get_product( $id ) ) ) {
				return $this->failure( $id, self::NOT_FOUND, array( 'product_id' => 'not_found' ) );
			}

			$merged      = $this->merge->merge( $current, $row['changes'] );
			$fingerprint = $api->save_composition( $id, $merged, $row['variation_mode'], $row['fingerprint'] );

			return array(
				'product_id'  => $id,
				'status'      => self::SAVED,
				'fingerprint' => $fingerprint,
			);
		} catch ( ValidationException $e ) {
			return $this->failure( $id, self::INVALID, $this->with_archived_items( $api, $e->errors(), $merged ) );
		} catch ( Throwable $e ) {
			return $this->throwable_failure( $id, $e );
		}
	}

	/**
	 * Names the archived items behind an `archived_item` error: the core reports the line set as a whole, but the grid
	 * has to show which item blocks the row, also when its column is not on screen.
	 *
	 * @param Api   $api    the core's API.
	 * @param array $errors The validation errors.
	 * @param array $lines  The lines that were being saved.
	 * @return array The errors plus a `changes.<item_id>` => `archived_item` entry per archived item.
	 *
	 * @phpstan-param array<string, string> $errors
	 * @phpstan-param list<Requirement> $lines
	 * @phpstan-return array<string, string>
	 */
	private function with_archived_items( Api $api, array $errors, array $lines ): array {
		if ( 'archived_item' !== ( $errors['requirements'] ?? null ) || array() === $lines ) {
			return $errors;
		}

		try {
			$items = $api->items( array_map( static fn ( Requirement $line ): int => $line->item_id, $lines ) );
		} catch ( Throwable $e ) {
			$this->log( sprintf( 'Could not look up the archived items of a batch row: %1$s: %2$s', get_class( $e ), $e->getMessage() ) );

			return $errors;
		}

		foreach ( $lines as $line ) {
			if ( isset( $items[ $line->item_id ] ) && StockItemStatus::Archived === $items[ $line->item_id ]->status ) {
				$errors[ 'changes.' . $line->item_id ] = 'archived_item';
			}
		}

		return $errors;
	}

	/**
	 * The result of a row whose save threw: a conflict and a vanished product are expected outcomes, anything else
	 * (a failed query, a lock wait timeout, a bug) is logged.
	 *
	 * @param int       $id Product ID.
	 * @param Throwable $e  The exception.
	 *
	 * @phpstan-return Result
	 */
	private function throwable_failure( int $id, Throwable $e ): array {
		if ( $e instanceof NotFoundException ) {
			return $this->failure( $id, self::NOT_FOUND, array( 'product_id' => 'not_found' ) );
		}

		if ( $e instanceof CompositionChangedException ) {
			return $this->failure( $id, self::CONFLICT, array( 'fingerprint' => 'composition_changed' ) );
		}

		$this->log( sprintf( 'Could not save the composition of product %1$d in a batch save: %2$s: %3$s', $id, get_class( $e ), $e->getMessage() ) );

		return $this->failure( $id, self::ERROR, array( 'product_id' => 'save_failed' ) );
	}

	/**
	 * Logs a failure to WooCommerce's log.
	 *
	 * @param string $message Message.
	 */
	private function log( string $message ): void {
		wc_get_logger()->error( $message, array( 'source' => Logger::SOURCE ) );
	}

	/**
	 * A failed row's result.
	 *
	 * @param int    $id     Product ID.
	 * @param string $status One of the failure statuses.
	 * @param array  $errors Error code by field.
	 *
	 * @phpstan-param array<string, string> $errors
	 * @phpstan-return Result
	 */
	private function failure( int $id, string $status, array $errors ): array {
		return array(
			'product_id' => $id,
			'status'     => $status,
			'errors'     => $errors,
			'message'    => self::message( $status ),
		);
	}

	/**
	 * The result of a row that was not saved because its composition is not the one the caller saw.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Product ID.
	 *
	 * @phpstan-return Result
	 */
	public static function conflict( int $id ): array {
		return array(
			'product_id' => $id,
			'status'     => self::CONFLICT,
			'errors'     => array( 'fingerprint' => 'composition_changed' ),
			'message'    => self::message( self::CONFLICT ),
		);
	}

	/**
	 * The text shown for a failed row.
	 *
	 * @param string $status Failure status.
	 */
	private static function message( string $status ): string {
		return match ( $status ) {
			self::CONFLICT  => __( 'This product changed since you loaded it. Nothing was saved for it.', 'kishkin-stocker' ),
			self::INVALID   => __( 'Some values are invalid. Nothing was saved for this product.', 'kishkin-stocker' ),
			self::NOT_FOUND => __( 'This product does not exist or cannot hold a recipe.', 'kishkin-stocker' ),
			default         => __( 'This product could not be saved. Nothing was saved for it.', 'kishkin-stocker' ),
		};
	}

	/**
	 * Whether the product is one a recipe can be saved on, by its type: a simple product, a variable parent or a
	 * variation. A subclass registered under another type (a bundle built on the simple class) is not.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $product What `wc_get_product()` returned.
	 *
	 * @phpstan-assert-if-true WC_Product $product
	 */
	public static function supported( mixed $product ): bool {
		return $product instanceof WC_Product && in_array( $product->get_type(), self::TYPES, true );
	}

	/**
	 * The core's API.
	 */
	private function api(): Api {
		return ( $this->core )();
	}
}
