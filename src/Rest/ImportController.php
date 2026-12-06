<?php
/**
 * Stocker - Import REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Closure;
use Stocker\Csv\CsvReader;
use Stocker\Domain\ValidationException;
use Stocker\Import\CompositionImporter;
use Stocker\Import\ItemImporter;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /import`: checks (dry run) or imports a stock items or compositions CSV file.
 *
 * @since 1.0.0
 */
final class ImportController extends RestController {

	public const MAX_BYTES = 2097152;

	public const MAX_ROWS = 5000;

	/**
	 * Upload provenance check: `is_uploaded_file()` in production.
	 *
	 * Test seam, deliberately narrow: `ImportControllerTest` constructs its own controller with a closure that
	 * accepts only the fixture files it wrote, because `rest_do_request()` never goes through PHP's upload handling.
	 * The container never passes one.
	 *
	 * @var Closure(string): bool
	 */
	private readonly Closure $is_uploaded_file;

	/**
	 * Constructor.
	 *
	 * @param ItemImporter        $items            Stock item import.
	 * @param CompositionImporter $compositions     Composition import.
	 * @param Closure|null        $is_uploaded_file Test seam; null = `is_uploaded_file()`.
	 *
	 * @phpstan-param (Closure(string): bool)|null $is_uploaded_file
	 */
	public function __construct(
		private readonly ItemImporter $items,
		private readonly CompositionImporter $compositions,
		?Closure $is_uploaded_file = null
	) {
		$this->is_uploaded_file = $is_uploaded_file ?? static fn ( string $path ): bool => is_uploaded_file( $path );
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'type'    => array(
							'type'     => 'string',
							'enum'     => array( 'items', 'compositions' ),
							'required' => true,
						),
						'dry_run' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Checks or imports the uploaded file.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$table   = CsvReader::parse( $this->contents( $request->get_file_params() ), self::MAX_ROWS );
				$dry_run = (bool) $request['dry_run'];
				$report  = 'items' === $request['type'] ? $this->items->import( $table, $dry_run ) : $this->compositions->import( $table, $dry_run );

				return new WP_REST_Response( $report->to_array(), 200 );
			}
		);
	}

	/**
	 * Contents of the uploaded `file`. Reads only `get_file_params()['file']` (PHP's `$_FILES`), never a request
	 * parameter, so a client can't name a path; the temporary file must be a real, readable upload.
	 *
	 * @param array<string, mixed> $files File params from `WP_REST_Request::get_file_params()`.
	 *
	 * @throws ValidationException When the file is missing, failed to upload, is not an upload, is too large or not UTF-8.
	 */
	private function contents( array $files ): string {
		$file = $files['file'] ?? null;

		if ( ! is_array( $file ) || ! isset( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) || '' === $file['tmp_name'] ) {
			throw new ValidationException( array( 'file' => 'required' ) );
		}

		if ( UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			throw new ValidationException( array( 'file' => 'upload_failed' ) );
		}

		$path = $file['tmp_name'];

		if ( ! ( $this->is_uploaded_file )( $path ) || ! is_readable( $path ) ) {
			throw new ValidationException( array( 'file' => 'not_uploaded' ) );
		}

		$size = filesize( $path );

		if ( false === $size ) {
			throw new ValidationException( array( 'file' => 'not_uploaded' ) );
		}

		if ( $size > self::MAX_BYTES ) {
			throw new ValidationException( array( 'file' => 'too_large' ) );
		}

		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads PHP's temporary upload file.

		if ( false === $contents ) {
			throw new ValidationException( array( 'file' => 'not_uploaded' ) );
		}

		if ( ! mb_check_encoding( $contents, 'UTF-8' ) ) {
			throw new ValidationException( array( 'file' => 'not_utf8' ) );
		}

		return $contents;
	}
}
