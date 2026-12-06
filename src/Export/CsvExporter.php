<?php
/**
 * Stocker - CSV exports.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Export;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Stocker\Csv\CsvWriter;
use Stocker\Database\MovementRepository;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementQuery;
use Stocker\Domain\StockItemQuery;
use Stocker\Requirements\RequirementResolver;
use WC_Product;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Writes stock items, compositions and movement history as CSV, page by page. The columns are the import format.
 *
 * @since 1.0.0
 */
final class CsvExporter {

	public const TYPES = array( 'items', 'compositions', 'history' );

	public const BATCH = 100;

	public const ITEM_COLUMNS = array( 'id', 'name', 'sku', 'unit', 'stock', 'low_stock', 'status', 'notes', 'linked_product_id' );

	public const COMPOSITION_COLUMNS = array( 'product_id', 'product_sku', 'product_name', 'variation_mode', 'item_id', 'item_sku', 'item_name', 'quantity' );

	public const HISTORY_COLUMNS = array( 'id', 'date', 'item_id', 'item_sku', 'item_name', 'delta', 'stock_after', 'reason', 'order_id', 'order_item_id', 'user', 'note' );

	public const HISTORY_FILTERS = array( 'item_id', 'product_id', 'user_id', 'batch_id', 'reason', 'order_id', 'date_from', 'date_to', 'day_from', 'day_to', 'days' );

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository   $items        Items.
	 * @param MovementRepository    $movements    Ledger.
	 * @param RequirementRepository $requirements Requirement lines.
	 * @param ProductRepository     $products     Product existence.
	 * @param RequirementResolver   $resolver     Variation modes.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly MovementRepository $movements,
		private readonly RequirementRepository $requirements,
		private readonly ProductRepository $products,
		private readonly RequirementResolver $resolver
	) {
	}

	/**
	 * Writes the BOM, the header and every row of one export.
	 *
	 * @since 1.0.0
	 *
	 * @param string                $type    One of TYPES.
	 * @param array<string, string> $filters History filters (`item_id`, `reason`, `order_id`, `date_from`, `date_to`).
	 * @param CsvWriter             $csv     Output.
	 * @return int Data rows written.
	 *
	 * @throws InvalidArgumentException When the type is unknown. A `Stocker\Database\DatabaseException` from a
	 *                                   failed read propagates too, but is thrown by the repositories called below,
	 *                                   not directly here, so the doc-comment sniff does not count it.
	 */
	public function export( string $type, array $filters, CsvWriter $csv ): int {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Unknown export type.' );
		}

		$csv->bom();

		return match ( $type ) {
			'items'        => $this->items( $csv ),
			'compositions' => $this->compositions( $csv ),
			default        => $this->history( $filters, $csv ),
		};
	}

	/**
	 * Every stock item, archived included, by ID.
	 *
	 * @param CsvWriter $csv Output.
	 */
	private function items( CsvWriter $csv ): int {
		$csv->row( self::ITEM_COLUMNS );
		$count = 0;
		$page  = 0;

		do {
			++$page;
			$result = $this->items->query(
				StockItemQuery::from_array(
					array(
						'orderby'  => 'id',
						'page'     => $page,
						'per_page' => self::BATCH,
					)
				)
			);

			foreach ( $result->items as $item ) {
				$csv->row( array( $item->id, $item->name, $item->sku, $item->unit, $item->stock->to_string(), $item->low_stock?->to_string(), $item->status->value, $item->notes, $item->product_id ) );
				++$count;
			}
		} while ( $page < $result->total_pages() );

		return $count;
	}

	/**
	 * Requirement lines of every existing product and variation, by product ID, lines in position order.
	 *
	 * @param CsvWriter $csv Output.
	 */
	private function compositions( CsvWriter $csv ): int {
		$csv->row( self::COMPOSITION_COLUMNS );
		$count = 0;

		foreach ( array_chunk( $this->requirements->product_ids(), self::BATCH ) as $chunk ) {
			$existing = $this->products->existing_ids( $chunk );
			$lines    = $this->requirements->lines_for_products( $existing );
			$item_ids = array();

			foreach ( $lines as $product_lines ) {
				foreach ( $product_lines as $line ) {
					$item_ids[ $line->item_id ] = true;
				}
			}

			$items = $this->items->find_many( array_keys( $item_ids ) );
			_prime_post_caches( $existing );

			foreach ( $lines as $product_id => $product_lines ) {
				$product = wc_get_product( $product_id );

				if ( ! $product instanceof WC_Product ) {
					continue;
				}

				$mode = $product instanceof WC_Product_Variation ? $this->resolver->variation_mode( $product ) : '';

				foreach ( $product_lines as $line ) {
					$item = $items[ $line->item_id ] ?? null;
					$csv->row( array( $product_id, $product->get_sku(), $product->get_name(), $mode, $line->item_id, $item?->sku, $item?->name, $line->quantity->to_string() ) );
					++$count;
				}
			}
		}//end foreach

		return $count;
	}

	/**
	 * Movements matching the History filters, newest first, paged by ID (`before_id` = the last ID written): movements
	 * recorded while this runs are never duplicated and no older row is skipped.
	 *
	 * @param array<string, string> $filters Filters.
	 * @param CsvWriter             $csv     Output.
	 */
	private function history( array $filters, CsvWriter $csv ): int {
		$csv->row( self::HISTORY_COLUMNS );
		$args = array_intersect_key( $filters, array_flip( self::HISTORY_FILTERS ) );
		// Calendar days resolve to GMT bounds once: a run that crosses the site's midnight keeps one window.
		$range     = MovementQuery::from_array( $args );
		$args      = array_merge(
			array_diff_key( $args, array_flip( array( 'days', 'day_from', 'day_to', 'date_from', 'date_to' ) ) ),
			array_filter(
				array(
					'date_from' => $range->date_from,
					'date_to'   => $range->date_to,
				)
			)
		);
		$count     = 0;
		$before_id = 0;

		do {
			$result = $this->movements->query(
				MovementQuery::from_array(
					array_merge(
						$args,
						array(
							'before_id' => $before_id,
							'order_by'  => 'id',
							'per_page'  => self::BATCH,
						)
					)
				)
			);
			$items  = $this->items->find_many( array_values( array_unique( array_map( static fn ( Movement $movement ): int => $movement->item_id, $result->items ) ) ) );

			foreach ( $result->items as $movement ) {
				$item = $items[ $movement->item_id ] ?? null;
				$user = null === $movement->user_id ? false : get_userdata( $movement->user_id );
				$csv->row(
					array(
						$movement->id,
						$this->local_date( $movement->created_at ),
						$movement->item_id,
						$item?->sku,
						$item?->name,
						$movement->delta->to_string(),
						$movement->stock_after->to_string(),
						$movement->reason->value,
						$movement->order_id,
						$movement->order_item_id,
						false === $user ? '' : $user->display_name,
						$movement->note,
					)
				);
				++$count;
			}//end foreach

			$page_count = count( $result->items );
			$last       = $result->items[ $page_count - 1 ] ?? null;
			$before_id  = null === $last ? 0 : $last->id;
			// $result->total counts rows matching id < this page's own before_id, i.e. this page plus whatever is
			// still left; stopping once it equals $page_count (rather than checking for a short page) skips the
			// otherwise-inevitable trailing empty query when the row count is an exact multiple of self::BATCH.
		} while ( null !== $last && $result->total > $page_count );

		return $count;
	}

	/**
	 * GMT MySQL datetime → ISO 8601 in the site timezone.
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 */
	private function local_date( string $gmt ): string {
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $gmt, new DateTimeZone( 'UTC' ) );

		return false === $date ? $gmt : $date->setTimezone( wp_timezone() )->format( DATE_ATOM );
	}
}
