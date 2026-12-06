<?php
/**
 * Stocker - Settings REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Database\Uninstaller;
use Stocker\Notifications\LowStockNotifier;
use Stocker\Settings\BackorderPolicy;
use Stocker\Settings\Settings;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/settings` route.
 *
 * @since 1.0.0
 */
final class SettingsController extends RestController {

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Settings.
	 * @param LowStockNotifier $notifier Low stock email status.
	 */
	public function __construct( private readonly Settings $settings, private readonly LowStockNotifier $notifier ) {
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/settings',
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
					'args'                => array(
						'hold_stock'               => array( 'type' => 'boolean' ),
						'delete_data_on_uninstall' => array( 'type' => 'boolean' ),
						'backorder_policy'         => array(
							'type' => 'string',
							'enum' => BackorderPolicy::POLICIES,
						),
					),
				),
			)
		);
	}

	/**
	 * Reads settings.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return new WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * Updates settings.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$this->settings->update( array_intersect_key( $request->get_params(), array_flip( array( 'hold_stock', 'delete_data_on_uninstall', 'backorder_policy' ) ) ) );

				return new WP_REST_Response( $this->payload(), 200 );
			}
		);
	}

	/**
	 * Settings plus the read-only low stock email status and the state of the `uninstall.php`
	 * data-deletion gate: the `delete_data_on_uninstall` option above is only one half of it (owner
	 * decision 2026-09-19, M5 plan 1.4); the other half is the wp-config.php constant named here,
	 * whose *current* defined-and-true state the "Data & uninstall" tab shows next to the toggle so
	 * an admin can tell whether their toggle will actually do anything. @see Uninstaller.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		return array_merge(
			$this->settings->to_array(),
			array(
				'low_stock_email' => $this->notifier->email_status(),
				'remove_all_data' => array(
					'constant'        => Uninstaller::REMOVE_ALL_DATA_CONSTANT,
					'constant_active' => defined( Uninstaller::REMOVE_ALL_DATA_CONSTANT ) && true === constant( Uninstaller::REMOVE_ALL_DATA_CONSTANT ),
				),
			)
		);
	}
}
