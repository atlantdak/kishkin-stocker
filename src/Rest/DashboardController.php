<?php
/**
 * Stocker - Dashboard REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Database\MovementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\MovementQuery;
use Stocker\Domain\StockItemQuery;
use Stocker\Requirements\ProductSnapshot;
use Stocker\Setup\Checklist;
use Stocker\Setup\ExampleData;
use Stocker\Setup\SetupState;
use Stocker\Stock\CanMakeService;
use WC_Product;
use WC_Product_Variation;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/stats`, `/stats/items` and `/stats/products` routes. `/stats` carries everything the Overview tables need in one
 * request: components running low, the products that can be made the fewest times, and the latest movements.
 *
 * @since 1.0.0
 */
final class DashboardController extends RestController {

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository $items         Items.
	 * @param MovementsController $movement_list Movement list response.
	 * @param Serializer          $serializer    Serializer.
	 * @param ProductSnapshot     $snapshot      Materialized product snapshot.
	 * @param CanMakeService      $can_make      "Can make" read model.
	 * @param MovementRepository  $movements     Ledger, asked whether stock ever moved.
	 * @param SetupState          $setup         Setup wizard state.
	 * @param ExampleData         $example       Perfume example.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly MovementsController $movement_list,
		private readonly Serializer $serializer,
		private readonly ProductSnapshot $snapshot,
		private readonly CanMakeService $can_make,
		private readonly MovementRepository $movements,
		private readonly SetupState $setup,
		private readonly ExampleData $example
	) {
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/stats',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/stats/items',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item_stats' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/stats/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_product_stats' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Stock item counts by status and stock state, from one query.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item_stats() {
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response( array( 'items' => $this->items->counts() ), 200 )
		);
	}

	/**
	 * How many products Stocker counts and how many of those cannot be made now.
	 *
	 * Read from the stock last materialized into WooCommerce, so the figures lag the live composition only while a
	 * background sync is pending; the number of queries against the plugin tables does not grow with the products.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_product_stats() {
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response( $this->snapshot->counts(), 200 )
		);
	}

	/**
	 * Dashboard statistics.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->respond(
			function (): WP_REST_Response {
				$recent = $this->movement_list->list_response( MovementQuery::from_array( array( 'per_page' => 8 ) ) )->get_data();
				$rows   = $this->snapshot->rows();
				$items  = $this->items->counts();
				$counts = ProductSnapshot::counts_of( $rows );

				return new WP_REST_Response(
					array_merge(
						array( 'items' => $items ),
						$counts,
						array(
							'setup'            => array_merge(
								$this->setup->get(),
								array(
									'checklist'      => Checklist::build( $items['materials'], count( $rows ), $counts['products_managed'], $this->movements->has_activity() ),
									'example_loaded' => null !== $this->example->state(),
								)
							),
							'low_stock'        => $this->items_in_state( 'low' ),
							'out_of_stock'     => $this->items_in_state( 'out' ),
							'limited_products' => $this->limited_products( $rows ),
							'recent_movements' => $recent,
						)
					),
					200
				);
			}
		);
	}

	/**
	 * The counting products that can be made the fewest times (at most five), each with the component that limits it.
	 *
	 * The candidates come from the snapshot rows already read; the numbers and the limiting component from one
	 * {@see CanMakeService} read, so the cost does not grow with the number of products.
	 *
	 * @param array $rows Snapshot rows.
	 * @return list<array<string, mixed>>
	 *
	 * @phpstan-param list<array{product_id: int, stock_mode: string, counting: bool, shop_stock: int|null, ready: int, buildable: int|null}> $rows
	 */
	private function limited_products( array $rows ): array {
		$counting = array_values(
			array_filter(
				$rows,
				static fn ( array $row ): bool => $row['counting'] && null !== $row['buildable']
			)
		);

		usort(
			$counting,
			static fn ( array $a, array $b ): int => array( $a['buildable'], $a['product_id'] ) <=> array( $b['buildable'], $b['product_id'] )
		);

		$ids = array_map( static fn ( array $row ): int => $row['product_id'], array_slice( $counting, 0, 5 ) );

		if ( array() === $ids ) {
			return array();
		}

		$out = array();

		foreach ( $this->can_make->for_products( $ids ) as $product_id => $entry ) {
			$product = wc_get_product( $product_id );

			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$edit_id = $product instanceof WC_Product_Variation ? $product->get_parent_id() : $product_id;

			$out[] = array(
				'product_id' => $product_id,
				'name'       => $product->get_name(),
				'edit_url'   => (string) get_edit_post_link( $edit_id, 'raw' ),
				'can_make'   => $entry['can_make'],
				'limited_by' => $entry['limited_by'],
			);
		}

		usort(
			$out,
			static fn ( array $a, array $b ): int => array( $a['can_make'] ?? PHP_INT_MAX, $a['product_id'] ) <=> array( $b['can_make'] ?? PHP_INT_MAX, $b['product_id'] )
		);

		return $out;
	}

	/**
	 * Up to five active items in a stock state, lowest stock first.
	 *
	 * @param string $state `low` or `out`.
	 * @return list<array<string, mixed>>
	 */
	private function items_in_state( string $state ): array {
		$page = $this->items->query(
			StockItemQuery::from_array(
				array(
					'status'      => 'active',
					'stock_state' => $state,
					'orderby'     => 'stock',
					'order'       => 'asc',
					'per_page'    => 5,
				)
			)
		);

		return array_map( array( $this->serializer, 'item' ), $page->items );
	}
}
