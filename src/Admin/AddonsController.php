<?php
/**
 * Stocker - Add-ons REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/addons` routes for the Add-ons screen: list the catalogue add-ons with their state, activate and deactivate them.
 *
 * Activation and deactivation need `activate_plugins` and a `stocker_addons` nonce on top of the REST cookie nonce,
 * and only touch plugins from the catalogue. Nothing is ever downloaded or installed.
 *
 * @since 1.0.0
 */
final class AddonsController extends RestController {

	public const NONCE = 'stocker_addons';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'addons';

	/**
	 * Constructor.
	 *
	 * @param Addons $addons Add-on catalogue and states.
	 */
	public function __construct( private readonly Addons $addons ) {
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
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/hints/(?P<slug>[a-z0-9-]+)/dismiss',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss_hint' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);

		foreach ( array( 'activate', 'deactivate' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $this->rest_base . '/(?P<slug>[a-z0-9-]+)/' . $action,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $action ),
						'permission_callback' => array( $this, 'change_permissions_check' ),
						'args'                => array(
							'nonce' => array(
								'type'     => 'string',
								'required' => true,
							),
						),
					),
				)
			);
		}
	}

	/**
	 * Add-on cards and whether the current user may change them.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return new WP_REST_Response( $this->collection(), 200 );
	}

	/**
	 * Hides an add-on hint for the current user for good.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss_hint( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! AddonHints::dismiss( get_current_user_id(), (string) $request->get_param( 'slug' ) ) ) {
			return new WP_Error( 'stocker_addon_unknown', __( 'Unknown add-on.', 'kishkin-stocker' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( array( 'dismissed' => true ), 200 );
	}

	/**
	 * Needs `activate_plugins` and a valid `stocker_addons` nonce.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function change_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to activate or deactivate add-ons.', 'kishkin-stocker' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$nonce = $request->get_param( 'nonce' );

		if ( ! is_string( $nonce ) || false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			return new WP_Error(
				'stocker_addons_bad_nonce',
				__( 'The link has expired. Reload the page and try again.', 'kishkin-stocker' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Activates a catalogue add-on.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function activate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entry = $this->installed_entry( (string) $request->get_param( 'slug' ) );

		if ( $entry instanceof WP_Error ) {
			return $entry;
		}

		if ( ! Addons::api_satisfies( STOCKER_API_VERSION, $entry['requires_api'] ) ) {
			return new WP_Error(
				'stocker_addon_incompatible',
				/* translators: %s: Stocker version, for example 1.1. */
				sprintf( __( 'This add-on needs Stocker %s or later.', 'kishkin-stocker' ), $entry['requires_stocker'] ),
				array( 'status' => 409 )
			);
		}

		if ( ! is_plugin_active( $entry['plugin'] ) ) {
			$result = activate_plugin( $entry['plugin'] );

			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'stocker_addon_activation_failed', $result->get_error_message(), array( 'status' => 500 ) );
			}
		}

		self::toggled( $entry['slug'], true );

		return new WP_REST_Response( $this->collection(), 200 );
	}

	/**
	 * Deactivates a catalogue add-on. Its data stays.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function deactivate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$entry = $this->installed_entry( (string) $request->get_param( 'slug' ) );

		if ( $entry instanceof WP_Error ) {
			return $entry;
		}

		if ( is_multisite() && is_plugin_active_for_network( $entry['plugin'] ) ) {
			return new WP_Error(
				'stocker_addon_network_active',
				__( 'This add-on is active for the whole network. Deactivate it in Network Admin.', 'kishkin-stocker' ),
				array( 'status' => 403 )
			);
		}

		if ( is_plugin_active( $entry['plugin'] ) ) {
			deactivate_plugins( $entry['plugin'], false, false );
		}

		self::toggled( $entry['slug'], false );

		return new WP_REST_Response( $this->collection(), 200 );
	}

	/**
	 * Fires `stocker_addon_toggled` after a successful activate or deactivate request (also when the add-on already
	 * was in that state), in every Add-ons screen mode.
	 *
	 * @param string $slug   Add-on slug, for example `stocker-costs`.
	 * @param bool   $active True after activation, false after deactivation.
	 */
	private static function toggled( string $slug, bool $active ): void {
		/**
		 * Fires after the Add-ons screen activated or deactivated a catalogue add-on through REST.
		 *
		 * @since 1.0.0
		 *
		 * @param string $slug   Add-on slug, for example `stocker-costs`.
		 * @param bool   $active True after activation, false after deactivation.
		 */
		do_action( 'stocker_addon_toggled', $slug, $active );
	}

	/**
	 * Response body: the cards and the current user's permission.
	 *
	 * @return array<string, mixed>
	 */
	private function collection(): array {
		return array(
			'can_activate' => current_user_can( 'activate_plugins' ),
		) + $this->addons->screen();
	}

	/**
	 * Catalogue entry for an installed add-on, or a 404 error.
	 *
	 * @param string $slug Add-on slug.
	 * @return array{slug: string, name: string, description: string, plugin: string, module: string, settings_view: string, requires_api: string, requires_stocker: string}|WP_Error
	 */
	private function installed_entry( string $slug ): array|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$entry = $this->addons->find( $slug );

		if ( null === $entry || ! array_key_exists( $entry['plugin'], get_plugins() ) ) {
			return new WP_Error(
				'stocker_addon_not_installed',
				__( 'This add-on is not installed.', 'kishkin-stocker' ),
				array( 'status' => 404 )
			);
		}

		return $entry;
	}
}
