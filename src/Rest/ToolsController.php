<?php
/**
 * Stocker - Tools REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Tools\RepairService;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/tools` routes: recalculation and order reconciliation.
 *
 * @since 1.0.0
 */
final class ToolsController extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'tools';

	/**
	 * Constructor.
	 *
	 * @param RepairService       $repair    Repair actions.
	 * @param MovementsController $movements Movement rows for the reconcile response.
	 */
	public function __construct(
		private readonly RepairService $repair,
		private readonly MovementsController $movements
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
			'/' . $this->rest_base . '/recalculate',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'product_ids' => array(
							'type'    => 'array',
							'items'   => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'default' => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/reconcile',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reconcile' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'order_id' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Pending background recalculations.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->respond(
			fn (): WP_REST_Response => new WP_REST_Response( array( 'pending_products' => $this->repair->pending_products() ), 200 )
		);
	}

	/**
	 * Starts a recalculation.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				// The route's `args` schema already validates each entry as an integer >= 1; only the
				// PHPStan-required `list<int>` shape is enforced here, not re-validated.
				$ids    = array_values( array_map( 'intval', (array) $request['product_ids'] ) );
				$result = $this->repair->recalculate( $ids );

				return new WP_REST_Response(
					array(
						'products'         => $result['products'],
						'queued'           => $result['queued'],
						'failed'           => $result['failed'],
						'orphans_removed'  => $result['orphans_removed'],
						'pending_products' => $this->repair->pending_products(),
					),
					200
				);
			}
		);
	}

	/**
	 * Reconciles one order.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reconcile( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$result = $this->repair->reconcile_order( (int) $request['order_id'] );

				return new WP_REST_Response(
					array(
						'order_id'  => $result['order_id'],
						'lines'     => $result['lines'],
						'movements' => $this->movements->rows( $result['movements'] ),
					),
					200
				);
			}
		);
	}
}
