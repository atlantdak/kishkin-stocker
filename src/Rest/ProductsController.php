<?php
/**
 * Stocker - Products REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use InvalidArgumentException;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Page;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\ManagedProductFinder;
use Stocker\Requirements\ProductBreakdown;
use Stocker\Requirements\RequirementResolver;
use Stocker\Requirements\RequirementService;
use Stocker\Stock\CanMakeService;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ProductStockService;
use Stocker\Stock\ReadyUnitsChangedException;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/products` routes: managed product overview and requirement editing.
 *
 * @since 1.0.0
 */
final class ProductsController extends RestController {

	/**
	 * REST object type of a product row (the schema title add-ons register their fields for).
	 */
	private const OBJECT_TYPE = 'stocker-product';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'products';

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements    Requirement storage.
	 * @param RequirementService     $service         Requirement saving.
	 * @param RequirementResolver    $resolver        Resolver.
	 * @param ManagedProductFinder   $finder          Managed products.
	 * @param MaterializationService $materialization Materialization.
	 * @param ProductBreakdown       $breakdown       Breakdown.
	 * @param StockItemRepository    $items           Items.
	 * @param Serializer             $serializer      Serializer.
	 * @param ProductStockService    $stock_modes     Stock modes and Make units.
	 * @param AdditionalFields       $fields          Add-on REST fields (read-only on product rows).
	 * @param CanMakeService         $can_make        "Can make" read model.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly RequirementService $service,
		private readonly RequirementResolver $resolver,
		private readonly ManagedProductFinder $finder,
		private readonly MaterializationService $materialization,
		private readonly ProductBreakdown $breakdown,
		private readonly StockItemRepository $items,
		private readonly Serializer $serializer,
		private readonly ProductStockService $stock_modes,
		private readonly AdditionalFields $fields,
		private readonly CanMakeService $can_make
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
					'args'                => array_merge(
						$this->pagination_params(),
						array(
							'search'          => array(
								'type'    => 'string',
								'default' => '',
							),
							'orderby'         => array(
								'type'    => 'string',
								'enum'    => array( 'id', 'buildable' ),
								'default' => 'id',
							),
							'order'           => array(
								'type'    => 'string',
								'enum'    => array( 'asc', 'desc' ),
								'default' => 'asc',
							),
							'buildable_below' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'counting'        => array(
								'type'    => 'string',
								'enum'    => array_merge( array( 'any' ), RequirementResolver::STOCK_MODES ),
								'default' => 'any',
							),
						)
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/can-make',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_can_make' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'ids' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/requirements',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'lines'            => array(
							'type'     => 'array',
							'required' => true,
						),
						'variation_mode'   => array(
							'type' => 'string',
							'enum' => array( RequirementResolver::MODE_INHERIT, RequirementResolver::MODE_EXTEND, RequirementResolver::MODE_OVERRIDE ),
						),
						'stock_mode'       => array(
							'type' => 'string',
							'enum' => RequirementResolver::STOCK_MODES,
						),
						// Variable products only: one mode for every variation (R12).
						'product_mode'     => array(
							'type' => 'string',
							'enum' => RequirementResolver::STOCK_MODES,
						),
						'ready_from_stock' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/make',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'make_units' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'units'          => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'expected_ready' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
			)
		);
	}

	/**
	 * Lists managed products.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$per_page = max( 1, min( 100, (int) $request['per_page'] ) );
				$page_no  = max( 1, (int) $request['page'] );
				$managed  = $this->finder->with_composition( (string) $request['search'], (string) $request['counting'] );

				$below     = isset( $request['buildable_below'] ) ? (int) $request['buildable_below'] : 0;
				$by_make   = 'buildable' === $request['orderby'];
				$need_full = $by_make || $below > 0;
				$pending   = array_flip( $this->materialization->pending_product_ids() );
				$desc      = 'desc' === $request['order'];

				if ( ! $need_full ) {
					// Ordering follows `id`: $managed is already ascending by ID (ManagedProductFinder).
					$slice = array_slice( $desc ? array_reverse( $managed ) : $managed, ( $page_no - 1 ) * $per_page, $per_page );

					// The memo serves this response only (rows and add-on field callbacks); dropped before the handler returns.
					try {
						$this->prime_requirements( $slice );
						$rows = array_map( fn ( WC_Product $product ): array => $this->with_fields( $this->overview_row( $product, $pending ), $request ), $slice );
					} finally {
						$this->requirements->forget_primed();
					}

					return $this->paginated( $rows, new Page( $rows, count( $managed ), $page_no, $per_page ) );
				}

				// Filtering (buildable_below) and/or full buildable ordering need every row broken down.
				// The memo serves this response only (rows and add-on field callbacks); dropped before the handler returns.
				try {
					$this->prime_requirements( $managed );
					$all = array_map( fn ( WC_Product $product ): array => $this->overview_row( $product, $pending ), $managed );

					if ( $below > 0 ) {
						$all = array_values( array_filter( $all, static fn ( array $row ): bool => null !== $row['buildable'] && $row['buildable'] < $below ) );
					}

					if ( $by_make ) {
						usort(
							$all,
							static function ( array $a, array $b ) use ( $desc ): int {
								if ( null === $a['buildable'] || null === $b['buildable'] ) {
									$nulls = ( null === $a['buildable'] ) <=> ( null === $b['buildable'] );

									return 0 !== $nulls ? $nulls : $a['id'] <=> $b['id'];
								}

								$order = $desc ? $b['buildable'] <=> $a['buildable'] : $a['buildable'] <=> $b['buildable'];

								return 0 !== $order ? $order : $a['id'] <=> $b['id'];
							}
						);
					} elseif ( $desc ) {
						// orderby=id, desc: $all is still ascending by ID (filtering preserves order).
						$all = array_reverse( $all );
					}

					$rows = array_map(
						fn ( array $row ): array => $this->with_fields( $row, $request ),
						array_slice( $all, ( $page_no - 1 ) * $per_page, $per_page )
					);
				} finally {
					$this->requirements->forget_primed();
				}//end try

				return $this->paginated( $rows, new Page( $rows, count( $all ), $page_no, $per_page ) );
			}
		);
	}

	/**
	 * Product row JSON schema (the keys of `overview_row()`), plus the usable add-on fields.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( ! $this->schema ) {
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => self::OBJECT_TYPE,
				'type'       => 'object',
				'properties' => $this->own_properties(),
			);
		}

		return $this->fields->schema( $this->schema, self::OBJECT_TYPE, $this->reserved_keys() );
	}

	/**
	 * Schema properties of a product row, without add-on fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function own_properties(): array {
		$readonly = array( 'readonly' => true );

		return array(
			'id'                 => array( 'type' => 'integer' ) + $readonly,
			'name'               => array( 'type' => 'string' ) + $readonly,
			'type'               => array( 'type' => 'string' ) + $readonly,
			'parent_id'          => array( 'type' => 'integer' ) + $readonly,
			'sku'                => array( 'type' => 'string' ) + $readonly,
			'stock_quantity'     => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'stock_status'       => array( 'type' => 'string' ) + $readonly,
			'edit_url'           => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'managed'            => array( 'type' => 'boolean' ) + $readonly,
			'stock_mode'         => array(
				'type' => 'string',
				'enum' => RequirementResolver::STOCK_MODES,
			) + $readonly,
			'ready'              => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'shop_stock'         => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'buildable'          => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'bottleneck'         => array(
				'type'       => array( 'object', 'null' ),
				'properties' => array(
					'item_id'     => array( 'type' => 'integer' ),
					'name'        => array( 'type' => array( 'string', 'null' ) ),
					'stock'       => array( 'type' => 'string' ),
					'unit'        => array( 'type' => array( 'string', 'null' ) ),
					'stock_state' => array( 'type' => array( 'string', 'null' ) ),
				),
			) + $readonly,
			'requirements_count' => array( 'type' => 'integer' ) + $readonly,
			'sync_pending'       => array( 'type' => 'boolean' ) + $readonly,
		);
	}

	/**
	 * Response keys that add-on fields must not reuse: every key of a product row.
	 *
	 * @return list<string>
	 */
	private function reserved_keys(): array {
		return array_keys( $this->own_properties() );
	}

	/**
	 * Loads the stored requirement lines of products into the repository memo in one query.
	 *
	 * @param array<int, WC_Product> $products Products whose rows are about to be built.
	 *
	 * @throws \Stocker\Database\DatabaseException When the read fails.
	 */
	private function prime_requirements( array $products ): void {
		$this->requirements->prime( array_values( array_map( static fn ( WC_Product $product ): int => $product->get_id(), $products ) ) );
	}

	/**
	 * Adds the add-on fields to one product row.
	 *
	 * @param array<string, mixed> $row     Product row.
	 * @param WP_REST_Request      $request Request.
	 * @return array<string, mixed>
	 */
	private function with_fields( array $row, WP_REST_Request $request ): array {
		return $this->fields->read( $row, $request, self::OBJECT_TYPE, array( 'properties' => $this->own_properties() ), $this->reserved_keys() );
	}

	/**
	 * How many units each of up to 100 products, variations or variable products can make now.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_can_make( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ids = array();

				foreach ( explode( ',', (string) $request['ids'] ) as $part ) {
					$part = trim( $part );

					if ( 1 !== preg_match( '/^[1-9]\d{0,17}$/', $part ) ) {
						throw new ValidationException( array( 'ids' => 'invalid' ) );
					}

					$ids[] = (int) $part;
				}

				$rows = $this->can_make->for_products( $ids );

				// An object keyed by product ID, also when empty.
				return new WP_REST_Response( array() === $rows ? (object) array() : $rows, 200 );
			}
		);
	}

	/**
	 * Reads a product's requirements.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response( $this->requirements_payload( $this->product( (int) $request['id'] ) ), 200 )
		);
	}

	/**
	 * Replaces a product's requirements and optionally its variation mode.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$product    = $this->product( (int) $request['id'] );
				$lines      = $this->parse_lines( $request['lines'] );
				$params     = $request->get_params();
				$mode       = array_key_exists( 'variation_mode', $params ) ? (string) $params['variation_mode'] : null;
				$stock_mode = array_key_exists( 'stock_mode', $params ) ? (string) $params['stock_mode'] : null;
				$all_modes  = array_key_exists( 'product_mode', $params ) ? (string) $params['product_mode'] : null;

				if ( null !== $mode && ! $product instanceof WC_Product_Variation ) {
					throw new ValidationException( array( 'variation_mode' => 'not_variation' ) );
				}

				if ( null !== $stock_mode && ! $this->resolver->is_supported( $product ) ) {
					throw new ValidationException( array( 'stock_mode' => 'not_supported' ) );
				}

				if ( null !== $all_modes && ! $product instanceof WC_Product_Variable ) {
					throw new ValidationException( array( 'product_mode' => 'not_variable' ) );
				}

				// Read before anything is saved: "Count the current stock as ready units" only applies to a
				// product that did not count, and deferral keeps the stock WooCommerce has until the end.
				$was_counting = $this->resolver->is_managed( $product );
				$counting_all = null !== $all_modes ? $this->stock_modes->counting_variations( $product ) : null;
				$this->materialization->defer();

				try {
					// Lines and variation mode in one locked transaction: an invalid item or mode leaves both untouched.
					$this->service->save_composition( $product->get_id(), $lines, $mode, null );

					$fresh = $this->product( $product->get_id() );

					if ( null !== $stock_mode ) {
						$this->stock_modes->set_mode( $fresh, $stock_mode, (bool) $request['ready_from_stock'], $was_counting );
					} else {
						$this->stock_modes->refresh_name( $fresh );
					}

					if ( null !== $all_modes ) {
						$this->stock_modes->set_product_mode( $fresh, $all_modes, (bool) $request['ready_from_stock'], $counting_all );
					}
				} finally {
					$this->materialization->flush();
				}

				return new WP_REST_Response( $this->requirements_payload( $this->product( $product->get_id() ) ), 200 );
			}
		);
	}

	/**
	 * Records units made from stock items.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function make_units( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$product  = $this->product( (int) $request['id'] );
				$expected = $request['expected_ready'];
				$user_id  = get_current_user_id();

				try {
					$result = $this->stock_modes->make(
						$product,
						(int) $request['units'],
						is_string( $expected ) && '' !== $expected ? $this->expected_quantity( $expected ) : null,
						new MovementContext( MovementReason::Production, $user_id > 0 ? $user_id : null )
					);
				} catch ( ReadyUnitsChangedException $e ) {
					throw new StockChangedException( $this->serializer->item( $e->item() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Serialized item data, not output.
				}

				return new WP_REST_Response(
					array(
						'ready'     => array(
							'item_id' => $result['ready']->id,
							'units'   => $result['ready']->stock->divide_floor( Quantity::from_int( 1 ) ),
						),
						'movements' => array_map( array( $this->serializer, 'movement' ), $result['movements'] ),
						'warnings'  => $result['held'],
					),
					200
				);
			}
		);
	}

	/**
	 * Parses `expected_ready`.
	 *
	 * @param string $value Raw value.
	 *
	 * @throws ValidationException When it is not a decimal.
	 */
	private function expected_quantity( string $value ): Quantity {
		try {
			return $this->parse_quantity( $value );
		} catch ( InvalidArgumentException $e ) {
			throw new ValidationException( array( 'expected_ready' => 'invalid' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
		}
	}

	/**
	 * Loads a product or throws.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @throws NotFoundException When missing.
	 */
	private function product( int $product_id ): WC_Product {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			throw new NotFoundException( 'Product not found.' );
		}

		return $product;
	}

	/**
	 * Parses `lines` from the request.
	 *
	 * @param mixed $raw Raw lines.
	 * @return array
	 *
	 * @phpstan-return list<Requirement>
	 *
	 * @throws ValidationException When a line is malformed.
	 */
	private function parse_lines( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw new ValidationException( array( 'lines' => 'invalid' ) );
		}

		$lines = array();

		foreach ( $raw as $line ) {
			if ( ! is_array( $line ) || ! isset( $line['item_id'], $line['quantity'] ) || ! is_numeric( $line['item_id'] ) || ! is_scalar( $line['quantity'] ) ) {
				throw new ValidationException( array( 'lines' => 'invalid' ) );
			}

			try {
				$lines[] = new Requirement( (int) $line['item_id'], $this->parse_quantity( (string) $line['quantity'] ) );
			} catch ( InvalidArgumentException $e ) {
				throw new ValidationException( array( 'lines' => 'invalid' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
			}
		}

		return $lines;
	}

	/**
	 * Overview row for a managed product.
	 *
	 * @param WC_Product      $product Product.
	 * @param array<int, int> $pending Product IDs waiting in background batches (flipped).
	 * @return array<string, mixed>
	 */
	private function overview_row( WC_Product $product, array $pending ): array {
		$details = $this->breakdown->for_product( $product );

		return array_merge(
			$this->serializer->product_summary( $product ),
			array(
				'managed'            => $details['managed'],
				'stock_mode'         => $details['stock_mode'],
				'ready'              => $details['ready'],
				'shop_stock'         => $details['shop_stock'],
				'buildable'          => $details['buildable'],
				'bottleneck'         => $details['bottleneck'],
				'requirements_count' => count( $details['rows'] ),
				'sync_pending'       => isset( $pending[ $product->get_id() ] ),
			)
		);
	}

	/**
	 * Requirements response payload.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	private function requirements_payload( WC_Product $product ): array {
		$is_variation = $product instanceof WC_Product_Variation;
		$own          = $this->requirements->lines_for_product( $product->get_id() );
		$parent       = $is_variation ? $this->requirements->lines_for_product( $product->get_parent_id() ) : null;
		$set          = $this->resolver->for_product( $product );
		$details      = $this->breakdown->for_product( $product, true );
		$item_ids     = array_map( static fn ( Requirement $line ): int => $line->item_id, array_merge( $own, $parent ?? array() ) );
		$items        = $this->items->find_many( array_values( array_unique( $item_ids ) ) );

		$describe = function ( array $lines ) use ( $items ): array {
			$rows = array();

			foreach ( $lines as $line ) {
				$item   = $items[ $line->item_id ] ?? null;
				$rows[] = array(
					'item_id'  => $line->item_id,
					'quantity' => $line->quantity->to_string(),
					'item'     => null === $item ? null : array(
						'name'   => $item->name,
						'unit'   => $item->unit,
						'stock'  => $item->stock->to_string(),
						'status' => $item->status->value,
					),
				);
			}

			return $rows;
		};

		$effective = array();

		foreach ( $set->all() as $item_id => $requirement ) {
			$effective[] = array(
				'item_id'  => $item_id,
				'quantity' => $requirement->quantity->to_string(),
			);
		}

		return array(
			'product'            => $this->serializer->product_summary( $product ),
			'variation_mode'     => $is_variation ? $this->resolver->variation_mode( $product ) : null,
			'lines'              => $describe( $own ),
			'parent_lines'       => null === $parent ? null : $describe( $parent ),
			'effective'          => $effective,
			'managed'            => $details['managed'],
			'buildable'          => $details['buildable'],
			'bottleneck_item_id' => $details['bottleneck']['item_id'] ?? null,
			'breakdown'          => $details['rows'],
			'stock_mode'         => $details['stock_mode'],
			'stock_mode_stored'  => null !== $this->resolver->stored_stock_mode( $product ),
			'product_mode'       => $this->resolver->product_mode( $product ),
			'ready'              => $this->ready_payload( $product ),
			'shop_stock'         => $details['shop_stock'],
		);
	}

	/**
	 * The product's ready units item when it is in `ready_and_items`.
	 *
	 * @param WC_Product $product Product.
	 * @return array{item_id: int, units: int}|null
	 */
	private function ready_payload( WC_Product $product ): ?array {
		if ( RequirementResolver::STOCK_READY !== $this->resolver->stock_mode( $product ) ) {
			return null;
		}

		$item = $this->items->find_by_product( $product->get_id() );

		return null === $item ? null : array(
			'item_id' => $item->id,
			'units'   => $item->stock->divide_floor( Quantity::from_int( 1 ) ),
		);
	}
}
