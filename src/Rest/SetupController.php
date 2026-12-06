<?php
/**
 * Stocker - Setup REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Setup\ExampleData;
use Stocker\Setup\SetupState;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|POST /setup` (the wizard's status and step) and `POST|DELETE /setup/example` (load and remove the perfume
 * example). Every route needs `manage_woocommerce`; cookie requests also need the REST nonce, which WordPress checks
 * before any callback runs.
 *
 * @since 1.1.0
 */
final class SetupController extends RestController {

	/**
	 * Constructor.
	 *
	 * @param SetupState  $state   Wizard state.
	 * @param ExampleData $example Example data.
	 */
	public function __construct(
		private readonly SetupState $state,
		private readonly ExampleData $example
	) {
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/setup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_state' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'status' => array(
							'type' => 'string',
							'enum' => SetupState::STATUSES,
						),
						'step'   => array(
							'type'    => 'integer',
							'minimum' => SetupState::FIRST_STEP,
							'maximum' => SetupState::LAST_STEP,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/setup/example',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'load_example' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_example' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * The wizard state and whether the example is loaded.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->respond( fn (): WP_REST_Response => new WP_REST_Response( $this->payload(), 200 ) );
	}

	/**
	 * Saves the wizard's status and/or step.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_state( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$status = $request['status'];
				$step   = $request['step'];

				$this->state->update(
					is_string( $status ) ? $status : null,
					is_numeric( $step ) ? (int) $step : null
				);

				return new WP_REST_Response( $this->payload(), 200 );
			}
		);
	}

	/**
	 * Creates the perfume example.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function load_example( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->respond(
			function (): WP_REST_Response {
				$this->example->load();

				return new WP_REST_Response( $this->payload(), 201 );
			}
		);
	}

	/**
	 * Removes the perfume example and reports what was deleted and what was archived instead.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_example( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->respond(
			function (): WP_REST_Response {
				$result = $this->example->remove();

				return new WP_REST_Response( array_merge( $this->payload(), array( 'removed' => $result ) ), 200 );
			}
		);
	}

	/**
	 * The state the wizard and the Overview read.
	 *
	 * @return array{status: string, step: int, example: array{item_ids: list<int>, product_ids: list<int>, created_at: string}|null}
	 */
	private function payload(): array {
		return array_merge( $this->state->get(), array( 'example' => $this->example->state() ) );
	}
}
