<?php
/**
 * Stocker - Composition CSV import.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Import;

use InvalidArgumentException;
use Stocker\Csv\CsvReader;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemStatus;
use Stocker\Requirements\RequirementResolver;
use Stocker\Requirements\RequirementService;
use Stocker\Integration\Logger;
use Stocker\Stock\MaterializationService;
use Throwable;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the requirement lines of the products listed in the compositions CSV (`CsvExporter::COMPOSITION_COLUMNS`).
 *
 * @since 1.0.0
 *
 * @phpstan-type Entry array{product: WC_Product, lines: array<int, Requirement>, mode: string|null, changed: bool}
 */
final class CompositionImporter {

	private const MODES = array( RequirementResolver::MODE_INHERIT, RequirementResolver::MODE_EXTEND, RequirementResolver::MODE_OVERRIDE );

	private const REQUIRED_COLUMNS = array(
		'product'  => array( 'product_id', 'product_sku' ),
		'item'     => array( 'item_id', 'item_sku' ),
		'quantity' => array( 'quantity' ),
	);

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository    $items           Items.
	 * @param RequirementRepository  $requirements    Current lines.
	 * @param RequirementService     $service         Requirement writer.
	 * @param RequirementResolver    $resolver        Supported types, variation modes.
	 * @param MaterializationService $materialization Batch of product stock updates.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly RequirementRepository $requirements,
		private readonly RequirementService $service,
		private readonly RequirementResolver $resolver,
		private readonly MaterializationService $materialization
	) {
	}

	/**
	 * Validates every row, then (unless a dry run or any error) replaces each listed product's lines.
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
		$report          = new ImportReport( 'compositions', $dry_run, count( $table['rows'] ) );
		$missing_columns = false;

		foreach ( self::REQUIRED_COLUMNS as $field => $columns ) {
			if ( array() === array_intersect( $columns, $table['columns'] ) ) {
				$report->error( 1, $field, 'missing_column' );
				$missing_columns = true;
			}
		}

		if ( $missing_columns ) {
			return $report;
		}

		$products = $this->plan( $table['rows'], $report );

		if ( ! $dry_run && ! $report->has_errors() ) {
			$this->apply( $products, $report );
		}

		return $report;
	}

	/**
	 * Validates rows, groups lines by product and counts products.
	 *
	 * @param array<int, array<string, string>> $rows   Rows by row number.
	 * @param ImportReport                      $report Report.
	 * @return array<int, Entry> Keyed by product ID.
	 */
	private function plan( array $rows, ImportReport $report ): array {
		$by_id    = $this->items->find_many( $this->numeric_cells( $rows, 'item_id' ) );
		$by_sku   = $this->items->find_by_skus( array_values( array_filter( array_map( static fn ( array $row ): string => $row['item_sku'] ?? '', $rows ) ) ) );
		$cache    = array();
		$products = array();

		foreach ( $rows as $number => $row ) {
			$product = $this->product( $row, $cache );

			if ( is_string( $product ) ) {
				$report->error( $number, 'product', $product );
				continue;
			}

			$item = $this->item( $row, $by_id, $by_sku );

			if ( null === $item ) {
				$report->error( $number, 'item', 'not_found' );
				continue;
			}

			if ( $item->is_ready_units() ) {
				$report->error( $number, 'item', 'ready_units_item' );
				continue;
			}

			if ( StockItemStatus::Archived === $item->status ) {
				$report->error( $number, 'item', 'archived_item' );
				continue;
			}

			$quantity = $this->quantity( $row['quantity'] ?? '' );

			if ( null === $quantity ) {
				$report->error( $number, 'quantity', 'invalid' );
				continue;
			}

			$product_id = $product->get_id();
			$mode       = $row['variation_mode'] ?? '';
			$mode_error = $this->mode_error( $mode, $product, $products[ $product_id ]['mode'] ?? null );

			if ( null !== $mode_error ) {
				$report->error( $number, 'variation_mode', $mode_error );
				continue;
			}

			if ( isset( $products[ $product_id ]['lines'][ $item->id ] ) ) {
				$report->error( $number, 'item', 'duplicate' );
				continue;
			}

			$products[ $product_id ]                     ??= array(
				'product' => $product,
				'lines'   => array(),
				'mode'    => null,
				'changed' => false,
			);
			$products[ $product_id ]['lines'][ $item->id ] = new Requirement( $item->id, $quantity );

			if ( '' !== $mode ) {
				$products[ $product_id ]['mode'] = $mode;
			}
		}//end foreach

		return $this->count( $products, $report );
	}

	/**
	 * Marks and counts created, updated and unchanged products.
	 *
	 * @param array<int, Entry> $products Planned products.
	 * @param ImportReport      $report   Report.
	 * @return array<int, Entry>
	 */
	private function count( array $products, ImportReport $report ): array {
		$current = $this->requirements->lines_for_products( array_keys( $products ) );

		foreach ( $products as $product_id => $entry ) {
			$product = $entry['product'];

			if ( ! isset( $current[ $product_id ] ) ) {
				++$report->created;
				$products[ $product_id ]['changed'] = true;
				continue;
			}

			$mode_changed = null !== $entry['mode'] && $product instanceof WC_Product_Variation && $entry['mode'] !== $this->resolver->variation_mode( $product );
			$changed      = $mode_changed || ! $this->same_lines( $current[ $product_id ], array_values( $entry['lines'] ) );

			if ( $changed ) {
				++$report->updated;
			} else {
				++$report->unchanged;
			}

			$products[ $product_id ]['changed'] = $changed;
		}

		return $products;
	}

	/**
	 * Product of a row (cached per cell), or an error code.
	 *
	 * @param array<string, string>            $row   Row.
	 * @param array<string, WC_Product|string> $cache Resolved cells.
	 */
	private function product( array $row, array &$cache ): WC_Product|string {
		$id  = $row['product_id'] ?? '';
		$sku = $row['product_sku'] ?? '';

		if ( '' === $id && '' === $sku ) {
			return 'required';
		}

		$key = '' !== $id ? 'id:' . $id : 'sku:' . mb_strtolower( $sku );

		if ( ! array_key_exists( $key, $cache ) ) {
			$product_id = '' !== $id ? ( 1 === preg_match( '/^\d+$/', $id ) ? (int) $id : 0 ) : (int) wc_get_product_id_by_sku( $sku );
			$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;

			if ( ! $product instanceof WC_Product ) {
				$cache[ $key ] = 'not_found';
			} elseif ( ! $this->resolver->is_supported( $product ) && ! $product instanceof WC_Product_Variable ) {
				$cache[ $key ] = 'unsupported';
			} else {
				$cache[ $key ] = $product;
			}
		}

		return $cache[ $key ];
	}

	/**
	 * Stock item of a row: by `item_id`, else by `item_sku`.
	 *
	 * @param array<string, string>    $row    Row.
	 * @param array<int, StockItem>    $by_id  Items by ID.
	 * @param array<string, StockItem> $by_sku Items by lower-cased SKU.
	 */
	private function item( array $row, array $by_id, array $by_sku ): ?StockItem {
		$id = $row['item_id'] ?? '';

		if ( '' !== $id ) {
			return 1 === preg_match( '/^\d+$/', $id ) ? ( $by_id[ (int) $id ] ?? null ) : null;
		}

		$sku = $row['item_sku'] ?? '';

		return '' === $sku ? null : ( $by_sku[ mb_strtolower( $sku ) ] ?? null );
	}

	/**
	 * Positive quantity, or null.
	 *
	 * @param string $cell Cell.
	 */
	private function quantity( string $cell ): ?Quantity {
		try {
			$quantity = Quantity::from_string( CsvReader::decimal( $cell ) );
		} catch ( InvalidArgumentException $e ) {
			return null;
		}

		return $quantity->is_positive() ? $quantity : null;
	}

	/**
	 * Error code for a `variation_mode` cell, or null when it is empty or valid.
	 *
	 * @param string      $mode     Cell.
	 * @param WC_Product  $product  Row product.
	 * @param string|null $previous Mode an earlier row set for the same product.
	 */
	private function mode_error( string $mode, WC_Product $product, ?string $previous ): ?string {
		if ( '' === $mode ) {
			return null;
		}

		if ( ! in_array( $mode, self::MODES, true ) ) {
			return 'invalid';
		}

		if ( ! $product instanceof WC_Product_Variation ) {
			return 'not_variation';
		}

		return null !== $previous && $previous !== $mode ? 'conflict' : null;
	}

	/**
	 * Whether two ordered line lists are equal.
	 *
	 * @param array $current Stored lines.
	 * @param array $next    File lines.
	 *
	 * @phpstan-param list<Requirement> $current
	 * @phpstan-param list<Requirement> $next
	 */
	private function same_lines( array $current, array $next ): bool {
		if ( count( $current ) !== count( $next ) ) {
			return false;
		}

		foreach ( $current as $index => $line ) {
			if ( $line->item_id !== $next[ $index ]->item_id || ! $line->quantity->equals( $next[ $index ]->quantity ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Saves changed products in one materialization batch: lines and variation mode together, through `save_composition()`. Not transactional
	 * across products: a failure stops the apply, is logged, and is reported as `failed` with `applied`. Never throws.
	 *
	 * @param array<int, Entry> $products Planned products.
	 * @param ImportReport      $report   Report.
	 */
	private function apply( array $products, ImportReport $report ): void {
		$this->materialization->defer();

		try {
			foreach ( $products as $product_id => $entry ) {
				if ( ! $entry['changed'] ) {
					continue;
				}

				$product = $entry['product'];
				$mode    = $product instanceof WC_Product_Variation && null !== $entry['mode'] && $this->resolver->variation_mode( $product ) !== $entry['mode'] ? $entry['mode'] : null;

				$this->service->save_composition( $product_id, array_values( $entry['lines'] ), $mode, null );
				++$report->applied;
			}
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'CSV import of compositions stopped after %d products', $report->applied ), $e );
			$report->failed = true;
		} finally {
			$this->materialization->flush();
		}//end try
	}

	/**
	 * Numeric cells of a column.
	 *
	 * @param array<int, array<string, string>> $rows   Rows.
	 * @param string                            $column Column.
	 * @return list<int>
	 */
	private function numeric_cells( array $rows, string $column ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( 1 === preg_match( '/^\d+$/', $row[ $column ] ?? '' ) ) {
				$ids[] = (int) $row[ $column ];
			}
		}

		return $ids;
	}
}
