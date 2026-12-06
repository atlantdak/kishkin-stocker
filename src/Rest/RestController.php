<?php
/**
 * Stocker - REST controller base.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use InvalidArgumentException;
use Stocker\Csv\CsvReader;
use Stocker\Database\DatabaseException;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Page;
use Stocker\Domain\Quantity;
use Stocker\Domain\ValidationException;
use Stocker\Integration\Logger;
use Stocker\Stock\InsufficientStockException;
use Throwable;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Shared permissions, error mapping and pagination for Stocker REST controllers.
 *
 * @since 1.0.0
 */
abstract class RestController extends WP_REST_Controller {

	public const NAMESPACE = 'stocker/v1';

	/**
	 * Route namespace.
	 *
	 * @var string
	 */
	protected $namespace = self::NAMESPACE;

	/**
	 * Whether the current user may manage stock.
	 *
	 * @since 1.0.0
	 *
	 * @return true|WP_Error
	 */
	public function can_manage(): bool|WP_Error {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage stock.', 'kishkin-stocker' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Permission check for listing.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->can_manage();
	}

	/**
	 * Permission check for reading one record.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->can_manage();
	}

	/**
	 * Permission check for creating.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->can_manage();
	}

	/**
	 * Permission check for updating.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature defined by WP_REST_Controller.
		return $this->can_manage();
	}

	/**
	 * Runs a handler and maps domain exceptions to REST errors.
	 *
	 * @since 1.0.0
	 *
	 * @param callable(): (WP_REST_Response|WP_Error) $callback Handler.
	 */
	protected function respond( callable $callback ): WP_REST_Response|WP_Error {
		try {
			return $callback();
		} catch ( AddonFieldException $e ) {
			$error  = $e->error();
			$data   = $error->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] ) ? (int) $data['status'] : 0;

			if ( $status >= 400 && $status <= 599 ) {
				return $error;
			}

			return new WP_Error(
				$error->get_error_code(),
				$error->get_error_message(),
				array_merge( is_array( $data ) ? $data : array(), array( 'status' => 400 ) )
			);
		} catch ( StockChangedException $e ) {
			return new WP_Error(
				'stocker_stock_changed',
				__( 'The stock changed while you were editing. Review the amount and save again.', 'kishkin-stocker' ),
				array(
					'status' => 409,
					'item'   => $e->item(),
				)
			);
		} catch ( InsufficientStockException $e ) {
			return new WP_Error(
				'stocker_insufficient_stock',
				__( 'There aren’t enough materials to make these units. Nothing was recorded.', 'kishkin-stocker' ),
				array(
					'status'    => 409,
					'shortages' => $e->shortages(),
				)
			);
		} catch ( ValidationException $e ) {
			return new WP_Error(
				'stocker_invalid',
				__( 'Some fields are invalid.', 'kishkin-stocker' ),
				array(
					'status' => 400,
					'errors' => $e->errors(),
				)
			);
		} catch ( NotFoundException $e ) {
			return new WP_Error( 'stocker_not_found', __( 'The requested record does not exist.', 'kishkin-stocker' ), array( 'status' => 404 ) );
		} catch ( DatabaseException $e ) {
			Logger::error( sprintf( 'REST request handled by %s failed', static::class ), $e );

			return new WP_Error( 'stocker_database', __( 'A database error occurred. Please try again.', 'kishkin-stocker' ), array( 'status' => 500 ) );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'REST request handled by %s failed', static::class ), $e );

			return new WP_Error( 'stocker_error', __( 'Something went wrong. Please try again.', 'kishkin-stocker' ), array( 'status' => 500 ) );
		}//end try
	}

	/**
	 * Parses a quantity field of a request: a decimal with a dot, or with one comma and one to four decimals (the
	 * same normalization as the CSV import, `CsvReader::decimal()`), at most four decimals, nothing else. No unit
	 * conversion happens on the server; the admin UI converts before it sends.
	 *
	 * @since 1.1.0
	 *
	 * @param string $value Raw field value.
	 *
	 * @throws InvalidArgumentException When it is not a valid quantity.
	 */
	protected function parse_quantity( string $value ): Quantity {
		return Quantity::from_string( CsvReader::decimal( trim( $value ) ) );
	}

	/**
	 * Collection response with pagination headers.
	 *
	 * @since 1.0.0
	 *
	 * @param list<array<string, mixed>> $data Serialized records.
	 * @param Page                       $page Page metadata.
	 *
	 * @phpstan-param Page<mixed> $page
	 */
	protected function paginated( array $data, Page $page ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $page->total );
		$response->header( 'X-WP-TotalPages', (string) $page->total_pages() );

		return $response;
	}

	/**
	 * `page` and `per_page` argument definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function pagination_params(): array {
		return array(
			'page'     => array(
				'description' => __( 'Current page of the collection.', 'kishkin-stocker' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page' => array(
				'description' => __( 'Maximum number of records per page.', 'kishkin-stocker' ),
				'type'        => 'integer',
				'default'     => 20,
				'minimum'     => 1,
				'maximum'     => 100,
			),
		);
	}
}
