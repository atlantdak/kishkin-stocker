<?php
/**
 * Stocker - Movements REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Database\MovementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementQuery;
use Stocker\Domain\MovementReason;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/movements` route and the shared movement list response.
 *
 * @since 1.0.0
 */
final class MovementsController extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'movements';

	/**
	 * Constructor.
	 *
	 * @param MovementRepository  $movements  Ledger.
	 * @param StockItemRepository $items      Items.
	 * @param Serializer          $serializer Serializer.
	 */
	public function __construct(
		private readonly MovementRepository $movements,
		private readonly StockItemRepository $items,
		private readonly Serializer $serializer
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
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);
	}

	/**
	 * Lists movements.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return $this->respond(
			fn (): WP_REST_Response => $this->list_response( MovementQuery::from_array( $request->get_params() ) )
		);
	}

	/**
	 * Paginated response for a movement query.
	 *
	 * @since 1.0.0
	 *
	 * @param MovementQuery $query Query.
	 */
	public function list_response( MovementQuery $query ): WP_REST_Response {
		$page = $this->movements->query( $query );

		return $this->paginated( $this->rows( $page->items ), $page );
	}

	/**
	 * Serializes movements with their item context, loading items in one query.
	 *
	 * Public: also used by the item movements route and by the tools controller (M3 Task 8).
	 *
	 * @since 1.0.0
	 *
	 * @param array $movements Movements.
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<Movement> $movements
	 * @phpstan-return list<array<string, mixed>>
	 */
	public function rows( array $movements ): array {
		$items = $this->items->find_many( array_values( array_unique( array_map( static fn ( Movement $m ): int => $m->item_id, $movements ) ) ) );
		$rows  = array();

		foreach ( $movements as $movement ) {
			$rows[] = $this->serializer->movement_row( $movement, $items );
		}

		return $rows;
	}

	/**
	 * Query arguments.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params(): array {
		return array_merge(
			$this->pagination_params(),
			array(
				'item_id'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'order_id'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'product_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'user_id'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'batch_id'   => array(
					'type'   => 'string',
					'format' => 'uuid',
				),
				'reason'     => array(
					'type' => 'string',
					'enum' => array_map( static fn ( MovementReason $reason ): string => $reason->value, MovementReason::cases() ),
				),
				'date_from'  => array( 'type' => 'string' ),
				'date_to'    => array( 'type' => 'string' ),
				'day_from'   => array(
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
				'day_to'     => array(
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
				'days'       => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => MovementQuery::MAX_DAYS,
				),
			)
		);
	}
}
