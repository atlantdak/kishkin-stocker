<?php
/**
 * Stocker - Recipe REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Domain\NotFoundException;
use Stocker\Recipes\BatchSaver;
use Stocker\Recipes\CompositionQuery;
use Stocker\Recipes\CountingFilterTooLarge;
use Stocker\Recipes\RecipeCopier;
use Stocker\Recipes\RowBuilder;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WC_Product_Variable;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /compositions`: a page of products with the quantities of the stock items chosen as columns,
 * `GET /compositions/{parent_id}/variations`: a variable parent's variations in the same shape, and
 * `POST /compositions/batch`: cell changes saved per product with the fingerprint the client read, and
 * `POST /compositions/copy`: one product's recipe copied onto others, with a dry run that returns the diff.
 *
 * @since 1.1.0
 */
final class CompositionsController extends RestController {

	public const DEFAULT_PER_PAGE = 25;

	public const MAX_PER_PAGE = 50;

	public const MAX_VARIATIONS_PER_PAGE = 100;

	/**
	 * Most IDs the `include` argument takes.
	 */
	public const MAX_INCLUDE = 100;

	/**
	 * Most rows (products) one batch save takes; the client splits larger saves.
	 */
	public const MAX_BATCH_ROWS = 50;

	/**
	 * Most cell changes one row of a batch save carries: a page shows at most RowBuilder::MAX_COLUMNS columns, the rest
	 * is room for edits typed in columns that were swapped out since.
	 */
	public const MAX_CHANGES_PER_ROW = 50;

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'compositions';

	/**
	 * Constructor.
	 *
	 * @param CompositionQuery $query Finds the page of products.
	 * @param RowBuilder       $rows  Builds the rows.
	 * @param BatchSaver       $saver Saves the batches.
	 * @param RecipeCopier     $copier Copies a recipe onto other products.
	 */
	public function __construct(
		private readonly CompositionQuery $query,
		private readonly RowBuilder $rows,
		private readonly BatchSaver $saver,
		private readonly RecipeCopier $copier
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
			'/compositions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'page'            => array(
							'description' => __( 'Page of products.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'default'     => 1,
						),
						'per_page'        => array(
							'description' => __( 'Products per page.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_PER_PAGE,
							'default'     => self::DEFAULT_PER_PAGE,
						),
						'search'          => array(
							'description'       => __( 'Product name or SKU.', 'kishkin-stocker' ),
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'category'        => array(
							'description'       => __( 'Product category slug (the product_cat term slug, not its ID).', 'kishkin-stocker' ),
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_title',
						),
						'type'            => array(
							'description' => __( 'Product type.', 'kishkin-stocker' ),
							'type'        => 'string',
							'enum'        => CompositionQuery::TYPES,
							'default'     => 'any',
						),
						'has_composition' => array(
							'description' => __( 'Whether the product stores recipe lines.', 'kishkin-stocker' ),
							'type'        => 'string',
							'enum'        => CompositionQuery::HAS_COMPOSITION,
							'default'     => 'any',
						),
						'counting'        => array(
							'description' => __( 'How the product counts its stock; a variable parent counts by its variations.', 'kishkin-stocker' ),
							'type'        => 'string',
							'enum'        => CompositionQuery::COUNTING,
							'default'     => 'any',
						),
						'columns'         => $this->columns_arg(),
						'include'         => $this->include_arg( __( 'Only these products: simple products and variable parents by ID. Every other filter and the pagination are ignored, so a row can be read again whatever page it is on.', 'kishkin-stocker' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/compositions/(?P<parent_id>[\d]+)/variations',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_variations' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'parent_id' => array(
							'description' => __( 'Variable product.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
						'page'      => array(
							'description' => __( 'Page of variations.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'default'     => 1,
						),
						'per_page'  => array(
							'description' => __( 'Variations per page.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_VARIATIONS_PER_PAGE,
							'default'     => self::DEFAULT_PER_PAGE,
						),
						'columns'   => $this->columns_arg(),
						'include'   => $this->include_arg( __( 'Only these variations by ID. The pagination is ignored, so a row can be read again whatever page it is on.', 'kishkin-stocker' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/compositions/batch',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_batch' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'rows' => array(
							'description' => __( 'Products to save, each with the fingerprint it was read with and its cell changes.', 'kishkin-stocker' ),
							'type'        => 'array',
							'required'    => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_BATCH_ROWS,
							'items'       => array(
								'type'                 => 'object',
								'required'             => array( 'product_id', 'fingerprint', 'changes' ),
								'additionalProperties' => false,
								'properties'           => array(
									'product_id'     => array(
										'description' => __( 'Product, variable parent or variation.', 'kishkin-stocker' ),
										'type'        => 'integer',
										'minimum'     => 1,
									),
									'fingerprint'    => array(
										'description' => __( 'The fingerprint of the row as it was read.', 'kishkin-stocker' ),
										'type'        => 'string',
										'minLength'   => 1,
										'maxLength'   => 64,
									),
									'changes'        => array(
										'description'   => __( 'Quantity per material ID; null removes the line.', 'kishkin-stocker' ),
										'type'          => 'object',
										'maxProperties' => self::MAX_CHANGES_PER_ROW,
										'additionalProperties' => array(
											'type' => array( 'string', 'null' ),
										),
									),
									'variation_mode' => array(
										'description' => __( 'New recipe mode of a variation: inherit, extend or override.', 'kishkin-stocker' ),
										'type'        => array( 'string', 'null' ),
									),
								),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/compositions/copy',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'copy_recipe' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'source_id'          => array(
							'description' => __( 'Product, variable parent or variation to copy the recipe from.', 'kishkin-stocker' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'required'    => true,
						),
						'target_ids'         => array(
							'description' => __( 'Products to copy the recipe to.', 'kishkin-stocker' ),
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems'    => 1,
							'maxItems'    => RecipeCopier::MAX_TARGETS,
							'required'    => true,
						),
						'mode'               => array(
							'description' => __( 'Replace the recipe of each target, or only add the materials it lacks.', 'kishkin-stocker' ),
							'type'        => 'string',
							'enum'        => array( RecipeCopier::REPLACE, RecipeCopier::ADD_MISSING ),
							'required'    => true,
						),
						'dry_run'            => array(
							'description' => __( 'Only report what would change.', 'kishkin-stocker' ),
							'type'        => 'boolean',
							'default'     => false,
						),
						'fingerprints'       => array(
							'description'          => __( 'Fingerprint of each target as the dry run returned it; an apply saves only targets that still match.', 'kishkin-stocker' ),
							'type'                 => 'object',
							'additionalProperties' => array(
								'type' => 'string',
							),
						),
						'source_fingerprint' => array(
							'description' => __( 'Fingerprint of the source as the dry run returned it; an apply saves nothing when the source changed since.', 'kishkin-stocker' ),
							'type'        => 'string',
						),
					),
				),
			)
		);
	}

	/**
	 * Copies a recipe onto other products, or reports what that would change.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function copy_recipe( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				return new WP_REST_Response(
					$this->copier->copy(
						$this->int_param( $request['source_id'], 0 ),
						$this->id_list( $request['target_ids'] ),
						$this->string_param( $request['mode'], '' ),
						true === $request['dry_run'],
						$this->fingerprint_map( $request['fingerprints'] ),
						$this->string_param( $request['source_fingerprint'], '' )
					),
					200
				);
			}
		);
	}

	/**
	 * Saves the cell changes of up to MAX_BATCH_ROWS products. A row that fails (conflict, invalid values, unknown
	 * product) is reported in its result and never stops the others, so the response is 200 either way.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_batch( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$rows = array();

				foreach ( is_array( $request['rows'] ) ? $request['rows'] : array() as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					$changes = $row['changes'] ?? array();
					$mode    = $row['variation_mode'] ?? null;

					$rows[] = array(
						'product_id'     => $this->int_param( $row['product_id'] ?? null, 0 ),
						'fingerprint'    => $this->string_param( $row['fingerprint'] ?? null, '' ),
						'changes'        => is_array( $changes ) ? $changes : array(),
						'variation_mode' => is_string( $mode ) ? $mode : null,
					);
				}

				return new WP_REST_Response( array( 'results' => $this->saver->save( $rows ) ), 200 );
			}
		);
	}

	/**
	 * A page of products with their composition cells.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response|WP_Error {
				$include = $this->id_list( $request['include'] );

				if ( array() !== $include ) {
					// A row read again by ID: no filter and no page decides whether it is there.
					$page = $this->query->by_ids( $include );
				} else {
					try {
						$page = $this->query->parents(
							array(
								'page'            => $this->int_param( $request['page'], 1 ),
								'per_page'        => $this->int_param( $request['per_page'], self::DEFAULT_PER_PAGE ),
								'search'          => $this->string_param( $request['search'], '' ),
								'category'        => $this->string_param( $request['category'], '' ),
								'type'            => $this->string_param( $request['type'], 'any' ),
								'has_composition' => $this->string_param( $request['has_composition'], 'any' ),
								'counting'        => $this->string_param( $request['counting'], 'any' ),
							)
						);
					} catch ( CountingFilterTooLarge $e ) {
						return new WP_Error(
							'counting_filter_too_large',
							__( 'Too many products to filter by stock counting. Narrow the list by category or search first.', 'kishkin-stocker' ),
							array( 'status' => 400 )
						);
					}
				}//end if

				$data = $this->rows->page( $page['products'], $this->column_ids( $request['columns'] ) );

				return $this->page_response( $data, $page['total'], $page['pages'] );
			}
		);
	}

	/**
	 * A variable parent's variations.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_variations( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$parent = wc_get_product( $this->int_param( $request['parent_id'], 0 ) );

				if ( ! $parent instanceof WC_Product_Variable ) {
					throw new NotFoundException( 'Unknown variable product.' );
				}

				$per_page = $this->int_param( $request['per_page'], self::DEFAULT_PER_PAGE );
				$include  = $this->id_list( $request['include'] );
				$only     = array() !== $include ? $include : null;
				$data     = $this->rows->variations( $parent, $this->int_param( $request['page'], 1 ), $per_page, $this->column_ids( $request['columns'] ), $only );
				$pages    = null !== $only ? min( 1, $data['total'] ) : (int) ceil( $data['total'] / $per_page );

				return $this->page_response( $data['rows'], $data['total'], $pages );
			}
		);
	}

	/**
	 * The `columns` argument: up to RowBuilder::MAX_COLUMNS stock item IDs.
	 *
	 * @return array<string, mixed>
	 */
	private function columns_arg(): array {
		return array(
			'description' => __( 'Material IDs to show as columns. Pass the columns of the page the rows belong to: lines of other materials only count as other_lines, and the variations route picks no default columns.', 'kishkin-stocker' ),
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems'    => RowBuilder::MAX_COLUMNS,
			'default'     => array(),
		);
	}

	/**
	 * The `include` argument: up to MAX_INCLUDE positive IDs, as a list or a comma-separated string.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private function include_arg( string $description ): array {
		return array(
			'description' => $description,
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems'    => self::MAX_INCLUDE,
			'default'     => array(),
		);
	}

	/**
	 * A response with the WordPress pagination headers.
	 *
	 * @param mixed $data  Body.
	 * @param int   $total Records matching.
	 * @param int   $pages Pages of records.
	 */
	private function page_response( mixed $data, int $total, int $pages ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		return $response;
	}

	/**
	 * Positive, distinct item IDs of the `columns` argument, in the order given.
	 *
	 * @param mixed $value Argument value, already validated as an array of integers.
	 * @return array
	 *
	 * @phpstan-return list<int>
	 */
	private function column_ids( mixed $value ): array {
		return $this->id_list( $value );
	}

	/**
	 * Fingerprint by product ID of an object argument; null when the argument was not sent.
	 *
	 * @param mixed $value Argument value, already validated as an object of strings.
	 *
	 * @phpstan-return array<int, string>|null
	 */
	private function fingerprint_map( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$map = array();

		foreach ( $value as $id => $fingerprint ) {
			if ( is_numeric( $id ) && (int) $id > 0 && is_string( $fingerprint ) ) {
				$map[ (int) $id ] = $fingerprint;
			}
		}

		return $map;
	}

	/**
	 * Positive, distinct IDs of an array argument, in the order given.
	 *
	 * @param mixed $value Argument value, already validated as an array of integers.
	 * @return array
	 *
	 * @phpstan-return list<int>
	 */
	private function id_list( mixed $value ): array {
		$ids = array();

		foreach ( is_array( $value ) ? $value : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * An integer argument value.
	 *
	 * @param mixed $value   Argument value.
	 * @param int   $fallback Used when the value is not numeric.
	 */
	private function int_param( mixed $value, int $fallback ): int {
		return is_numeric( $value ) ? (int) $value : $fallback;
	}

	/**
	 * A string argument value.
	 *
	 * @param mixed  $value   Argument value.
	 * @param string $fallback Used when the value is not a string.
	 */
	private function string_param( mixed $value, string $fallback ): string {
		return is_string( $value ) ? $value : $fallback;
	}
}
