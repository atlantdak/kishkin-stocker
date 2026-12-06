<?php
/**
 * Stocker - Stock item CSV import.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Import;

use InvalidArgumentException;
use Stocker\Csv\CsvReader;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemData;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Integration\Logger;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\StockService;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and updates stock items from the items CSV (`CsvExporter::ITEM_COLUMNS`).
 *
 * @since 1.0.0
 *
 * @phpstan-type Entry array{row: int, existing: StockItem|null, data: StockItemData, unit_given: bool, fields_changed: bool, stock: Quantity|null}
 */
final class ItemImporter {

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository    $items           Items.
	 * @param StockService           $stock           Stock writer.
	 * @param MaterializationService $materialization Batch of product stock updates.
	 * @param DeadlockRetry          $retry           One transaction per row, retried on deadlock.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly StockService $stock,
		private readonly MaterializationService $materialization,
		private readonly DeadlockRetry $retry
	) {
	}

	/**
	 * Validates every row, then (unless a dry run or any error) applies them.
	 *
	 * @since 1.0.0
	 *
	 * @param array $table   `CsvReader::parse()` result.
	 * @param bool  $dry_run Validate and count only.
	 *
	 * @phpstan-param array{columns: list<string>, rows: array<int, array<string, string>>} $table
	 *
	 * @throws \Stocker\Database\DatabaseException When a read or write fails.
	 */
	public function import( array $table, bool $dry_run ): ImportReport {
		$report = new ImportReport( 'items', $dry_run, count( $table['rows'] ) );

		if ( ! in_array( 'name', $table['columns'], true ) ) {
			$report->error( 1, 'name', 'missing_column' );

			return $report;
		}

		$plan = $this->plan( $table['rows'], $report );

		if ( ! $dry_run && ! $report->has_errors() ) {
			$this->apply( $plan, $report );
		}

		return $report;
	}

	/**
	 * Validates rows and counts changes.
	 *
	 * @param array<int, array<string, string>> $rows   Rows by row number.
	 * @param ImportReport                      $report Report.
	 * @return list<Entry>
	 */
	private function plan( array $rows, ImportReport $report ): array {
		$by_id         = $this->items->find_many( $this->ids( $rows ) );
		$by_sku        = $this->items->find_by_skus( $this->skus( $rows ) );
		$claimed_items = array();
		$claimed_skus  = array();
		$plan          = array();

		foreach ( $rows as $number => $row ) {
			$existing = $this->match( $row, $by_id, $by_sku, $number, $report, $claimed_items );

			if ( false === $existing ) {
				continue;
			}

			$errors = array();
			$data   = $this->data( $row, $existing, $errors );
			$stock  = $this->quantity( $row['stock'] ?? '', 'stock', $errors );

			if ( null !== $data && null !== $existing && $existing->is_ready_units() ) {
				$this->ready_units_errors( $existing, $data, $stock, $errors );
			}

			if ( null !== $data && null !== $existing && ! isset( $errors['unit'] ) && $existing->unit !== $data->unit && $this->stock->unit_locked( $existing ) ) {
				$errors['unit'] = 'locked';
			}

			if ( null !== $data && null !== $data->sku ) {
				$key   = mb_strtolower( $data->sku );
				$owner = $by_sku[ $key ] ?? null;
				$claim = $claimed_skus[ $key ] ?? null;

				if ( null !== $claim || ( null !== $owner && $owner->id !== $existing?->id ) ) {
					$errors['sku'] = 'duplicate';

					// The row that first claimed this SKU in the file had no conflict yet when it was
					// processed; flag it too now, so the report names both conflicting rows, not only the
					// later one that reused the SKU.
					if ( null !== $claim && ! $claim['reported'] ) {
						$report->error( $claim['row'], 'sku', 'duplicate' );
						$claimed_skus[ $key ]['reported'] = true;
					}
				}

				$claimed_skus[ $key ] ??= array(
					'row'      => $number,
					'reported' => false,
				);
			}//end if

			if ( null === $data || array() !== $errors ) {
				foreach ( $errors as $field => $code ) {
					$report->error( $number, $field, $code );
				}
				continue;
			}

			$fields_changed = null === $existing || $this->differs( $existing, $data );
			$stock_changed  = null !== $stock && ( null === $existing ? ! $stock->is_zero() : ! $stock->equals( $existing->stock ) );

			if ( null === $existing ) {
				++$report->created;
			} elseif ( $fields_changed || $stock_changed ) {
				++$report->updated;
			} else {
				++$report->unchanged;
			}

			if ( null !== $existing && ! $fields_changed && ! $stock_changed ) {
				continue;
			}

			$plan[] = array(
				'row'            => $number,
				'existing'       => $existing,
				'data'           => $data,
				'unit_given'     => '' !== ( $row['unit'] ?? '' ),
				'fields_changed' => $fields_changed,
				'stock'          => $stock_changed ? $stock : null,
			);
		}//end foreach

		return $plan;
	}

	/**
	 * The existing item a row updates: by `id`, else by `sku`; null for a new item; false after reporting an error.
	 *
	 * @param array<string, string>    $row     Row.
	 * @param array<int, StockItem>    $by_id   Items named by ID in the file.
	 * @param array<string, StockItem> $by_sku  Items named by SKU in the file.
	 * @param int                      $number  Row number.
	 * @param ImportReport             $report  Report.
	 * @param array<int, true>         $claimed Items already matched by an earlier row.
	 */
	private function match( array $row, array $by_id, array $by_sku, int $number, ImportReport $report, array &$claimed ): StockItem|false|null {
		$id = $row['id'] ?? '';

		if ( '' !== $id ) {
			$item  = 1 === preg_match( '/^\d+$/', $id ) ? ( $by_id[ (int) $id ] ?? null ) : null;
			$field = 'id';

			if ( null === $item ) {
				$report->error( $number, 'id', 'not_found' );

				return false;
			}
		} else {
			$sku   = $row['sku'] ?? '';
			$item  = '' === $sku ? null : ( $by_sku[ mb_strtolower( $sku ) ] ?? null );
			$field = 'sku';

			if ( null === $item ) {
				return null;
			}
		}

		if ( isset( $claimed[ $item->id ] ) ) {
			$report->error( $number, $field, 'duplicate' );

			return false;
		}

		$claimed[ $item->id ] = true;

		return $item;
	}

	/**
	 * Item fields from a row: absent columns keep current values (or defaults); empty cells per the task rules.
	 *
	 * @param array<string, string> $row      Row.
	 * @param StockItem|null        $existing Matched item.
	 * @param array<string, string> $errors   Field => code, added to on failure.
	 */
	private function data( array $row, ?StockItem $existing, array &$errors ): ?StockItemData {
		$status_cell = $row['status'] ?? '';
		$status      = '' === $status_cell ? ( null !== $existing ? $existing->status : StockItemStatus::Active ) : StockItemStatus::tryFrom( strtolower( $status_cell ) );

		if ( null === $status ) {
			$errors['status'] = 'invalid';
		}

		$name = $row['name'] ?? '';
		$unit = $row['unit'] ?? '';
		$low  = array_key_exists( 'low_stock', $row ) ? $this->quantity( $row['low_stock'], 'low_stock', $errors ) : $existing?->low_stock;

		try {
			return StockItemData::create(
				'' === $name && null !== $existing ? $existing->name : $name,
				array_key_exists( 'sku', $row ) ? $row['sku'] : $existing?->sku,
				'' === $unit ? ( null !== $existing ? $existing->unit : 'pcs' ) : $unit,
				$low,
				$status ?? StockItemStatus::Active,
				array_key_exists( 'notes', $row ) ? $row['notes'] : ( null !== $existing ? $existing->notes : '' )
			);
		} catch ( ValidationException $e ) {
			$errors = array_merge( $errors, $e->errors() );

			return null;
		}
	}

	/**
	 * Group 0 rules for a ready-units item (spec §2.1): name, unit and status follow its product; stock is a whole
	 * number and never below 0. Its low stock level and notes can change.
	 *
	 * @param StockItem             $item   Ready-units item.
	 * @param StockItemData         $data   Row fields.
	 * @param Quantity|null         $stock  Row stock; null = unchanged.
	 * @param array<string, string> $errors Field => code.
	 */
	private function ready_units_errors( StockItem $item, StockItemData $data, ?Quantity $stock, array &$errors ): void {
		$changed = array(
			'name'   => $item->name !== $data->name,
			'unit'   => $item->unit !== $data->unit,
			'status' => $item->status !== $data->status,
		);

		foreach ( array_keys( array_filter( $changed ) ) as $field ) {
			$errors[ $field ] = 'linked_item';
		}

		if ( null !== $stock && 0 !== $stock->scaled() % Quantity::SCALE ) {
			$errors['stock'] = 'whole_units';
		} elseif ( null !== $stock && $stock->is_negative() ) {
			$errors['stock'] = 'negative';
		}
	}

	/**
	 * Quantity cell; null when empty or invalid (then `$errors[ $field ] = 'invalid'`).
	 *
	 * @param string                $cell   Cell.
	 * @param string                $field  Column.
	 * @param array<string, string> $errors Field => code.
	 */
	private function quantity( string $cell, string $field, array &$errors ): ?Quantity {
		if ( '' === $cell ) {
			return null;
		}

		try {
			return Quantity::from_string( CsvReader::decimal( $cell ) );
		} catch ( InvalidArgumentException $e ) {
			$errors[ $field ] = 'invalid';

			return null;
		}
	}

	/**
	 * Whether the row changes any editable field.
	 *
	 * @param StockItem     $item Current item.
	 * @param StockItemData $data Row fields.
	 */
	private function differs( StockItem $item, StockItemData $data ): bool {
		$low_changed = null === $item->low_stock || null === $data->low_stock
			? $item->low_stock !== $data->low_stock
			: ! $item->low_stock->equals( $data->low_stock );

		return $low_changed || $item->name !== $data->name || $item->sku !== $data->sku || $item->unit !== $data->unit || $item->status !== $data->status || $item->notes !== $data->notes;
	}

	/**
	 * Writes the changed rows in one materialization batch, each row in its own transaction: the row's fields and
	 * stock land together or not at all. Not transactional across rows: a failure stops the apply, is logged, and is
	 * reported as `failed` with the rows already written in `applied`. A row that the plan accepted but that
	 * conflicts with a change made since (the unit lock, a SKU taken meanwhile) is reported as an error of its row
	 * and stops the apply the same way. Never throws.
	 *
	 * @param array        $plan   Changed rows.
	 * @param ImportReport $report Report.
	 *
	 * @phpstan-param list<Entry> $plan
	 */
	private function apply( array $plan, ImportReport $report ): void {
		$user_id = get_current_user_id();
		$context = new MovementContext( MovementReason::Import, $user_id > 0 ? $user_id : null, null, null, __( 'CSV import', 'kishkin-stocker' ) );

		$this->materialization->defer();

		$row = 0;

		try {
			foreach ( $plan as $entry ) {
				$row = $entry['row'];

				$this->retry->run( fn () => $this->apply_entry( $entry, $context ) );

				++$report->applied;
			}
		} catch ( Throwable $e ) {
			if ( $e instanceof ValidationException ) {
				foreach ( $e->errors() as $field => $code ) {
					$report->error( $row, $field, $code );
				}
			} else {
				Logger::error( sprintf( 'CSV import of stock items stopped after %d rows', $report->applied ), $e );
			}

			$report->failed = true;
		} finally {
			$this->materialization->flush();
		}//end try
	}

	/**
	 * Writes one row inside the caller's transaction. An existing item's fields are saved through
	 * `StockService::update_item()`, which locks and re-reads the item, so the unit lock is judged again under the
	 * lock, and a unit the file did not name stays what it is now.
	 *
	 * @param array           $entry   Changed row.
	 * @param MovementContext $context Movement context for the stock.
	 *
	 * @phpstan-param Entry $entry
	 *
	 * @throws ValidationException When the row no longer passes (`unit: locked`, `sku: duplicate`).
	 */
	private function apply_entry( array $entry, MovementContext $context ): void {
		$existing = $entry['existing'];

		if ( null === $existing ) {
			$this->stock->create_item( $entry['data'], $entry['stock'] ?? Quantity::zero(), $context );

			return;
		}

		if ( $entry['fields_changed'] ) {
			$data = $entry['data'];

			$this->stock->update_item(
				$existing->id,
				static fn ( StockItem $current ): StockItemData => StockItemData::create(
					$data->name,
					$data->sku,
					$entry['unit_given'] ? $data->unit : $current->unit,
					$data->low_stock,
					$data->status,
					$data->notes
				)
			);
		}

		if ( null !== $entry['stock'] ) {
			$this->stock->set( $existing->id, $entry['stock'], $context );
		}
	}

	/**
	 * Numeric `id` cells.
	 *
	 * @param array<int, array<string, string>> $rows Rows.
	 * @return list<int>
	 */
	private function ids( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( 1 === preg_match( '/^\d+$/', $row['id'] ?? '' ) ) {
				$ids[] = (int) $row['id'];
			}
		}

		return $ids;
	}

	/**
	 * Non-empty `sku` cells.
	 *
	 * @param array<int, array<string, string>> $rows Rows.
	 * @return list<string>
	 */
	private function skus( array $rows ): array {
		$skus = array();

		foreach ( $rows as $row ) {
			if ( '' !== ( $row['sku'] ?? '' ) ) {
				$skus[] = $row['sku'];
			}
		}

		return $skus;
	}
}
