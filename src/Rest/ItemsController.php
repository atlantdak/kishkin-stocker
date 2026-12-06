<?php
/**
 * Stocker - Stock items REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Database\DatabaseException;
use Stocker\Database\DeadlockDetector;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\MovementRepository;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Database\Transaction;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementQuery;
use Stocker\Domain\MovementReason;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Page;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemData;
use Stocker\Domain\StockItemQuery;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\ProductBreakdown;
use Stocker\Requirements\RequirementResolver;
use Stocker\Stock\AvailabilityService;
use Stocker\Stock\StockChangedException as StockRowChangedException;
use Stocker\Stock\StockService;
use InvalidArgumentException;
use WC_Product;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/items` routes.
 *
 * @since 1.0.0
 */
final class ItemsController extends RestController {

	/**
	 * REST object type of an item (the schema title add-ons register their fields for).
	 */
	private const OBJECT_TYPE = 'stocker-item';

	/**
	 * Response keys that are not schema properties; add-on fields must not reuse them.
	 */
	private const EXTRA_KEYS = array( 'product_id', 'products_count', 'product', 'held', 'available', 'consumed_30d', 'unit_locked' );

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'items';

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository   $items         Items.
	 * @param StockService          $stock         Stock.
	 * @param Serializer            $serializer    Serializer.
	 * @param MovementsController   $movement_list Shared movement list response.
	 * @param RequirementRepository $requirements  Requirement storage.
	 * @param AvailabilityService   $availability  Availability.
	 * @param MovementRepository    $movements     Movements.
	 * @param ProductBreakdown      $breakdown     Product breakdown.
	 * @param ProductRepository     $products      Batched product lookups.
	 * @param RequirementResolver   $resolver      Stock mode lookups.
	 * @param AdditionalFields      $fields        Add-on REST fields.
	 * @param DeadlockRetry         $retry         Outermost write transaction, retried on deadlock.
	 * @param Transaction           $transaction   After-commit callbacks.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly StockService $stock,
		private readonly Serializer $serializer,
		private readonly MovementsController $movement_list,
		private readonly RequirementRepository $requirements,
		private readonly AvailabilityService $availability,
		private readonly MovementRepository $movements,
		private readonly ProductBreakdown $breakdown,
		private readonly ProductRepository $products,
		private readonly RequirementResolver $resolver,
		private readonly AdditionalFields $fields,
		private readonly DeadlockRetry $retry,
		private readonly Transaction $transaction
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
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array_merge( $this->create_args(), $this->fields->args( self::OBJECT_TYPE, WP_REST_Server::CREATABLE, $this->reserved_keys() ) ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array_merge( $this->update_args(), $this->fields->args( self::OBJECT_TYPE, WP_REST_Server::EDITABLE, $this->reserved_keys() ) ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/stock',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'change_stock' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'operation'      => array(
							'type'     => 'string',
							'enum'     => array( 'set', 'adjust' ),
							'required' => true,
						),
						'quantity'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'reason'         => array(
							'type'    => 'string',
							'enum'    => array( 'manual', 'delivery', 'loss', 'count' ),
							'default' => 'manual',
						),
						'note'           => array(
							'type'      => 'string',
							'maxLength' => 255,
							'default'   => '',
						),
						'expected_stock' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/movements',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item_movements' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array_diff_key( $this->movement_list->get_collection_params(), array( 'item_id' => true ) ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item_products' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $this->pagination_params(),
				),
			)
		);
	}

	/**
	 * Lists items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$page   = $this->items->query( StockItemQuery::from_array( $request->get_params() ) );
				$counts = $this->product_counts( array_map( static fn ( StockItem $item ): int => $item->id, $page->items ) );
				$rows   = array();

				foreach ( $page->items as $item ) {
					$rows[] = $this->with_fields(
						array_merge(
							$this->serializer->item( $item ),
							array(
								'products_count' => $counts[ $item->id ] ?? 0,
								'product'        => $this->product_link( $item ),
							)
						),
						$request
					);
				}

				return $this->paginated( $rows, $page );
			}
		);
	}

	/**
	 * Reads one item.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$item = $this->items->find( (int) $request['id'] );

				if ( null === $item ) {
					throw new NotFoundException( 'Stock item not found.' );
				}

				$plain     = $this->availability->available( array( $item->id ), 0, false )[ $item->id ];
				$available = $this->availability->available( array( $item->id ) )[ $item->id ];
				$since     = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

				return new WP_REST_Response(
					$this->with_fields(
						array_merge(
							$this->serializer->item( $item ),
							array(
								'products_count' => $this->product_counts( array( $item->id ) )[ $item->id ] ?? 0,
								'product'        => $this->product_link( $item ),
								'held'           => $plain->subtract( $available )->to_string(),
								'available'      => $available->to_string(),
								'consumed_30d'   => $this->movements->consumed_since( $item->id, $since )->to_string(),
								'unit_locked'    => $this->stock->unit_locked( $item ),
							)
						),
						$request
					),
					200
				);
			}
		);
	}

	/**
	 * Movements of one item.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item_movements( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$item_id = $this->existing_item_id( (int) $request['id'] );

				return $this->movement_list->list_response( MovementQuery::from_array( array_merge( $request->get_params(), array( 'item_id' => $item_id ) ) ) );
			}
		);
	}

	/**
	 * Products and variations that use one item, with their breakdown.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item_products( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$item_id  = $this->existing_item_id( (int) $request['id'] );
				$ids      = $this->products->existing_ids( $this->requirements->product_ids_for_items( array( $item_id ) ) );
				$per_page = max( 1, min( 100, (int) $request['per_page'] ) );
				$page_no  = max( 1, (int) $request['page'] );
				$page_ids = array_slice( $ids, ( $page_no - 1 ) * $per_page, $per_page );
				$own      = $this->requirements->for_products( $page_ids );
				$rows     = array();

				foreach ( $page_ids as $product_id ) {
					$product = wc_get_product( $product_id );

					if ( ! $product instanceof WC_Product ) {
						continue;
					}

					$details = $this->breakdown->for_product( $product );
					$line    = null;

					foreach ( $details['rows'] as $row ) {
						if ( $row['item_id'] === $item_id ) {
							$line = $row;
							break;
						}
					}

					// A variable parent is never "managed" (it isn't a supported product type), so
					// the breakdown never has a row for it; its own stored quantity for the item is
					// what the where-used listing is about, so fall back to it (I1).
					$own_set         = $own[ $product_id ] ?? null;
					$own_requirement = null === $own_set ? null : ( $own_set->all()[ $item_id ] ?? null );
					$per_unit        = $line['per_unit'] ?? ( null === $own_requirement ? null : $own_requirement->quantity->to_string() );

					$rows[] = array_merge(
						$this->serializer->product_summary( $product ),
						array(
							'per_unit'   => $per_unit,
							'managed'    => $details['managed'],
							'buildable'  => $details['buildable'],
							'bottleneck' => $details['bottleneck'],
							'enough_for' => $line['enough_for'] ?? null,
						)
					);
				}//end foreach

				return $this->paginated( $rows, new Page( $rows, count( $ids ), $page_no, $per_page ) );
			}
		);
	}

	/**
	 * Returns the ID when the item exists.
	 *
	 * @since 1.0.0
	 *
	 * @param int $item_id Item ID.
	 *
	 * @throws NotFoundException When it does not.
	 */
	private function existing_item_id( int $item_id ): int {
		if ( null === $this->items->find( $item_id ) ) {
			throw new NotFoundException( 'Stock item not found.' );
		}

		return $item_id;
	}

	/**
	 * Number of existing products and variations with a stored line for each item (I1) — the same
	 * "used by" definition {@see get_item_products()} lists: own stored lines, a variable parent's
	 * line not expanded to its variations, orphaned lines of deleted products excluded.
	 *
	 * Batched for the list: one query for every item's stored product IDs
	 * ({@see RequirementRepository::product_ids_by_item()}), then one `existing_ids()` query over
	 * their union, regardless of how many item IDs are passed.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 * @return array<int, int> Item ID => product count; items without lines are omitted.
	 *
	 * @phpstan-param list<int> $item_ids
	 *
	 * @throws DatabaseException When a read fails.
	 */
	private function product_counts( array $item_ids ): array {
		$grouped = $this->requirements->product_ids_by_item( $item_ids );

		if ( array() === $grouped ) {
			return array();
		}

		$union = array();

		foreach ( $grouped as $product_ids ) {
			$union = array_merge( $union, $product_ids );
		}

		$existing = array_flip( $this->products->existing_ids( array_values( array_unique( $union ) ) ) );
		$counts   = array();

		foreach ( $grouped as $item_id => $product_ids ) {
			$counts[ $item_id ] = count( array_intersect_key( array_flip( $product_ids ), $existing ) );
		}

		return $counts;
	}

	/**
	 * Product a ready units item belongs to, or null for a material.
	 *
	 * @param StockItem $item Item.
	 * @return array{id: int, name: string|null, edit_url: string|null, stock_mode: string|null}|null
	 */
	private function product_link( StockItem $item ): ?array {
		if ( null === $item->product_id ) {
			return null;
		}

		$product = wc_get_product( $item->product_id );

		if ( ! $product instanceof WC_Product ) {
			return array(
				'id'         => $item->product_id,
				'name'       => null,
				'edit_url'   => null,
				'stock_mode' => null,
			);
		}

		$summary = $this->serializer->product_summary( $product );

		return array(
			'id'         => $product->get_id(),
			'name'       => $product->get_name(),
			'edit_url'   => is_string( $summary['edit_url'] ) ? $summary['edit_url'] : null,
			'stock_mode' => $this->resolver->stock_mode( $product ),
		);
	}

	/**
	 * Runs Stocker's own write and the add-on field updates in the caller's transaction, so either both are
	 * saved or neither is, and queues `stocker_rest_item_saved` for after the commit.
	 *
	 * @param callable(): StockItem $write   Stocker's write; returns the saved item.
	 * @param WP_REST_Request       $request Request.
	 * @return array<string, mixed> The serialized saved item.
	 *
	 * @throws AddonFieldException When an add-on field rejects the write.
	 * @throws DatabaseException   When an add-on's last statement reported a deadlock.
	 */
	private function save_with_fields( callable $write, WP_REST_Request $request ): array {
		$row    = $this->serializer->item( $write() );
		$result = $this->fields->update( $row, $request, self::OBJECT_TYPE, $this->reserved_keys() );

		// An add-on may ignore a false from $wpdb after a deadlock rolled the transaction back; committing
		// then would report success for a write that is gone. Fail so DeadlockRetry runs it again.
		global $wpdb;

		if ( DeadlockDetector::reported_in( (string) $wpdb->last_error ) ) {
			throw new DatabaseException( 'An add-on write deadlocked: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Driver message for the log, not output.
		}

		if ( is_wp_error( $result ) ) {
			throw new AddonFieldException( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Error object, not output.
		}

		$this->transaction->after_commit(
			static function () use ( $row, $request ): void {
				/**
				 * Fires once after an item created or updated through the REST API (`POST /items`,
				 * `PUT /items/{id}`) and its add-on fields were committed. Does not fire when the write fails.
				 *
				 * @api
				 * @since 1.0.0
				 *
				 * @param array<string, mixed> $item    The serialized saved item (Stocker's keys; has `id`).
				 * @param WP_REST_Request      $request The request.
				 */
				do_action( 'stocker_rest_item_saved', $row, $request );
			}
		);

		return $row;
	}

	/**
	 * Adds the add-on fields to a response array of one item.
	 *
	 * @param array<string, mixed> $row     Item response array.
	 * @param WP_REST_Request      $request Request.
	 * @return array<string, mixed>
	 */
	private function with_fields( array $row, WP_REST_Request $request ): array {
		return $this->fields->read( $row, $request, self::OBJECT_TYPE, $this->own_schema(), $this->reserved_keys() );
	}

	/**
	 * The item schema without add-on fields.
	 *
	 * @return array<string, mixed>
	 */
	private function own_schema(): array {
		return array(
			'properties' => $this->own_properties(),
		);
	}

	/**
	 * Response keys that add-on fields must not reuse.
	 *
	 * @return list<string>
	 */
	private function reserved_keys(): array {
		return array_merge( array_keys( $this->own_properties() ), self::EXTRA_KEYS );
	}

	/**
	 * Creates an item, applying a non-zero initial stock through the stock service, both in one
	 * transaction retried on deadlock (`StockService::create_item()`).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$low_stock = $this->optional_quantity( $request['low_stock'] ?? null, 'low_stock' );
				$initial   = $this->quantity( (string) ( $request['stock'] ?? '0' ), 'stock' );
				$status    = StockItemStatus::tryFrom( (string) ( $request['status'] ?? 'active' ) ) ?? StockItemStatus::Active;
				$data      = StockItemData::create(
					(string) $request['name'],
					$this->optional_string( $request['sku'] ?? null ),
					(string) ( $request['unit'] ?? 'pcs' ),
					$low_stock,
					$status,
					(string) ( $request['notes'] ?? '' )
				);

				$context = $this->context( '' );
				$row     = $this->retry->run(
					fn (): array => $this->save_with_fields(
						fn (): StockItem => $this->stock->create_item( $data, $initial, $context ),
						$request
					)
				);

				return new WP_REST_Response( $this->with_fields( $row, $request ), 201 );
			}
		);
	}

	/**
	 * Partially updates editable fields.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$item_id = (int) $request['id'];
				$params  = $request->get_params();
				$status  = null;

				if ( array_key_exists( 'status', $params ) ) {
					$status = StockItemStatus::tryFrom( (string) $params['status'] ) ?? throw new ValidationException( array( 'status' => 'invalid' ) );
				}

				$sku       = array_key_exists( 'sku', $params ) ? $this->optional_string( $params['sku'] ) : null;
				$low_stock = array_key_exists( 'low_stock', $params ) ? $this->optional_quantity( $params['low_stock'], 'low_stock' ) : null;

				// The fields are assembled from the row read under the lock, never from an earlier read, so a field the
				// request leaves out keeps its value as it is now (a concurrent unit change is not undone).
				$row = $this->retry->run(
					fn (): array => $this->save_with_fields(
						fn (): StockItem => $this->stock->update_item(
							$item_id,
							function ( StockItem $current ) use ( $params, $status, $sku, $low_stock ): StockItemData {
								if ( $current->is_ready_units() ) {
									$this->reject_linked_changes( $current, $params );
								}

								return StockItemData::create(
									array_key_exists( 'name', $params ) ? (string) $params['name'] : $current->name,
									array_key_exists( 'sku', $params ) ? $sku : $current->sku,
									array_key_exists( 'unit', $params ) ? (string) $params['unit'] : $current->unit,
									array_key_exists( 'low_stock', $params ) ? $low_stock : $current->low_stock,
									$status ?? $current->status,
									array_key_exists( 'notes', $params ) ? (string) $params['notes'] : $current->notes
								);
							}
						),
						$request
					)
				);

				return new WP_REST_Response( $this->with_fields( $row, $request ), 200 );
			}
		);
	}

	/**
	 * A ready units item's name, unit and status follow its product (spec 2026-09-15 §2.1); unchanged values pass
	 * so the details form can save its other fields.
	 *
	 * @param StockItem            $item   Ready units item.
	 * @param array<string, mixed> $params Request parameters.
	 *
	 * @throws ValidationException When one of them would change.
	 */
	private function reject_linked_changes( StockItem $item, array $params ): void {
		$current = array(
			'name'   => $item->name,
			'unit'   => $item->unit,
			'status' => $item->status->value,
		);
		$errors  = array();

		foreach ( $current as $field => $value ) {
			if ( array_key_exists( $field, $params ) && ( ! is_scalar( $params[ $field ] ) || trim( (string) $params[ $field ] ) !== $value ) ) {
				$errors[ $field ] = 'linked_item';
			}
		}

		if ( array() !== $errors ) {
			throw new ValidationException( $errors ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
		}
	}

	/**
	 * Sets or adjusts an item's stock, through `StockService` (row lock, deadlock retry, and the
	 * `expected_stock` check all happen there, inside the same transaction as the write).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function change_stock( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$item_id  = (int) $request['id'];
				$quantity = $this->quantity( (string) $request['quantity'], 'quantity' );
				$reason   = MovementReason::tryFrom( (string) $request['reason'] ) ?? MovementReason::Manual;
				$context  = $this->context( (string) $request['note'], $reason );

				$target = $this->items->find( $item_id );

				if ( null === $target ) {
					throw new NotFoundException( 'Stock item not found.' );
				}

				$floor = null;

				if ( $target->is_ready_units() ) {
					if ( 0 !== $quantity->scaled() % Quantity::SCALE ) {
						throw new ValidationException( array( 'quantity' => 'whole_units' ) );
					}

					if ( 'set' === $request['operation'] && $quantity->is_negative() ) {
						throw new ValidationException( array( 'quantity' => 'negative' ) );
					}

					$floor = Quantity::zero();
				}

				$expected = $request['expected_stock'];
				$wanted   = is_string( $expected ) && '' !== $expected ? $this->quantity( $expected, 'expected_stock' ) : null;

				try {
					$movement = 'set' === $request['operation']
						? $this->stock->set( $item_id, $quantity, $context, $wanted )
						: $this->stock->adjust( $item_id, $quantity, $context, $floor, $wanted );
				} catch ( StockRowChangedException $e ) {
					throw new StockChangedException( $this->serializer->item( $e->item() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Serialized item data, not output.
				}

				$item = $this->items->find( $item_id );

				if ( null === $item ) {
					throw new NotFoundException( 'Stock item not found.' );
				}

				return new WP_REST_Response(
					array(
						'item'     => $this->with_fields( $this->serializer->item( $item ), $request ),
						'movement' => null === $movement ? null : $this->serializer->movement( $movement ),
					),
					200
				);
			}
		);
	}

	/**
	 * Arguments for creating an item.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function create_args(): array {
		return array(
			'name'      => array(
				'type'     => 'string',
				'required' => true,
			),
			'sku'       => array( 'type' => array( 'string', 'null' ) ),
			'unit'      => array(
				'type'    => 'string',
				'default' => 'pcs',
			),
			'low_stock' => array( 'type' => array( 'string', 'null' ) ),
			'status'    => array(
				'type'    => 'string',
				'enum'    => array( 'active', 'archived' ),
				'default' => 'active',
			),
			'notes'     => array(
				'type'    => 'string',
				'default' => '',
			),
			'stock'     => array(
				'type'    => 'string',
				'default' => '0',
			),
		);
	}

	/**
	 * Arguments for updating an item (no defaults, so missing fields stay unchanged).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'name'      => array( 'type' => 'string' ),
			'sku'       => array( 'type' => array( 'string', 'null' ) ),
			'unit'      => array( 'type' => 'string' ),
			'low_stock' => array( 'type' => array( 'string', 'null' ) ),
			'status'    => array(
				'type' => 'string',
				'enum' => array( 'active', 'archived' ),
			),
			'notes'     => array( 'type' => 'string' ),
		);
	}

	/**
	 * Parses a decimal string or throws a field validation error.
	 *
	 * @param string $value Raw value.
	 * @param string $field Field name for the error map.
	 *
	 * @throws ValidationException When the value is not a valid quantity.
	 */
	private function quantity( string $value, string $field ): Quantity {
		try {
			return $this->parse_quantity( $value );
		} catch ( InvalidArgumentException $e ) {
			throw new ValidationException( array( $field => 'invalid' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
		}
	}

	/**
	 * Optional quantity: null or empty string → null.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Field name.
	 *
	 * @throws ValidationException When the value is not a valid quantity.
	 */
	private function optional_quantity( mixed $value, string $field ): ?Quantity {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return $this->quantity( is_scalar( $value ) ? (string) $value : '', $field );
	}

	/**
	 * Optional string: null → null.
	 *
	 * @param mixed $value Raw value.
	 */
	private function optional_string( mixed $value ): ?string {
		return null === $value ? null : ( is_scalar( $value ) ? (string) $value : null );
	}

	/**
	 * Movement context for the current user.
	 *
	 * @param string         $note   Note.
	 * @param MovementReason $reason Reason chosen in the adjust dialog.
	 */
	private function context( string $note, MovementReason $reason = MovementReason::Manual ): MovementContext {
		$user_id = get_current_user_id();

		return new MovementContext( $reason, $user_id > 0 ? $user_id : null, null, null, $note );
	}

	/**
	 * Collection query arguments.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params(): array {
		return array_merge(
			$this->pagination_params(),
			array(
				'search'      => array(
					'description' => __( 'Search in name and SKU.', 'kishkin-stocker' ),
					'type'        => 'string',
					'default'     => '',
				),
				'status'      => array(
					'description' => __( 'Material status.', 'kishkin-stocker' ),
					'type'        => 'string',
					'enum'        => array( 'active', 'archived', 'any' ),
					'default'     => 'any',
				),
				'stock_state' => array(
					'description' => __( 'Stock level.', 'kishkin-stocker' ),
					'type'        => 'string',
					'enum'        => array( 'in', 'low', 'out' ),
				),
				'type'        => array(
					'description' => __( 'Materials, ready units, or both.', 'kishkin-stocker' ),
					'type'        => 'string',
					'enum'        => StockItemQuery::TYPES,
					'default'     => 'any',
				),
				'orderby'     => array(
					'description' => __( 'Sort column.', 'kishkin-stocker' ),
					'type'        => 'string',
					'enum'        => StockItemQuery::ORDERBY,
					'default'     => 'name',
				),
				'order'       => array(
					'description' => __( 'Sort direction.', 'kishkin-stocker' ),
					'type'        => 'string',
					'enum'        => array( 'asc', 'desc' ),
					'default'     => 'asc',
				),
			)
		);
	}

	/**
	 * Item JSON schema.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->fields->schema( $this->schema, self::OBJECT_TYPE, $this->reserved_keys() );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'stocker-item',
			'type'       => 'object',
			'properties' => $this->own_properties(),
		);

		return $this->fields->schema( $this->schema, self::OBJECT_TYPE, $this->reserved_keys() );
	}

	/**
	 * Schema properties of an item, without add-on fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function own_properties(): array {
		return array(
			'id'          => array(
				'type'     => 'integer',
				'readonly' => true,
			),
			'name'        => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'sku'         => array(
				'type'      => array( 'string', 'null' ),
				'maxLength' => 100,
			),
			'unit'        => array(
				'type'      => 'string',
				'maxLength' => 32,
			),
			'stock'       => array(
				'type'     => 'string',
				'readonly' => true,
			),
			'low_stock'   => array(
				'type' => array( 'string', 'null' ),
			),
			'status'      => array(
				'type' => 'string',
				'enum' => array( 'active', 'archived' ),
			),
			'stock_state' => array(
				'type'     => 'string',
				'enum'     => array( 'in', 'low', 'out' ),
				'readonly' => true,
			),
			'notes'       => array(
				'type' => 'string',
			),
			'created_at'  => array(
				'type'     => 'string',
				'format'   => 'date-time',
				'readonly' => true,
			),
			'updated_at'  => array(
				'type'     => 'string',
				'format'   => 'date-time',
				'readonly' => true,
			),
		);
	}
}
