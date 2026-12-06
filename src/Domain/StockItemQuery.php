<?php
/**
 * Stocker - Stock item list query.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Normalized parameters for listing stock items.
 *
 * @since 1.0.0
 */
final class StockItemQuery {

	public const ORDERBY = array( 'id', 'name', 'sku', 'stock', 'updated_at' );

	public const DEFAULT_PER_PAGE = 20;

	public const MAX_PER_PAGE = 100;

	public const TYPES = array( 'any', 'material', 'ready' );

	/**
	 * Constructor.
	 *
	 * @param string               $search      Search term (name or SKU).
	 * @param StockItemStatus|null $status      Status filter; null = any.
	 * @param StockState|null      $stock_state Stock state filter.
	 * @param string               $type        Item type filter: `any`, `material` or `ready`.
	 * @param string               $orderby     Column.
	 * @param string               $order       `asc` or `desc`.
	 * @param int                  $page        1-based page.
	 * @param int                  $per_page    Page size.
	 */
	private function __construct(
		public readonly string $search,
		public readonly ?StockItemStatus $status,
		public readonly ?StockState $stock_state,
		public readonly string $type,
		public readonly string $orderby,
		public readonly string $order,
		public readonly int $page,
		public readonly int $per_page
	) {
	}

	/**
	 * Builds a query from untrusted input; invalid values fall back to defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 */
	public static function from_array( array $args ): self {
		$search  = isset( $args['search'] ) && is_string( $args['search'] ) ? trim( $args['search'] ) : '';
		$status  = isset( $args['status'] ) && is_string( $args['status'] ) ? StockItemStatus::tryFrom( $args['status'] ) : null;
		$state   = isset( $args['stock_state'] ) && is_string( $args['stock_state'] ) ? StockState::tryFrom( $args['stock_state'] ) : null;
		$orderby = isset( $args['orderby'] ) && in_array( $args['orderby'], self::ORDERBY, true ) ? (string) $args['orderby'] : 'name';
		$order   = isset( $args['order'] ) && is_string( $args['order'] ) && 'desc' === strtolower( $args['order'] ) ? 'desc' : 'asc';
		$type    = isset( $args['type'] ) && in_array( $args['type'], self::TYPES, true ) ? (string) $args['type'] : 'any';

		return new self( $search, $status, $state, $type, $orderby, $order, self::page( $args ), self::per_page( $args ) );
	}

	/**
	 * Row offset.
	 *
	 * @since 1.0.0
	 */
	public function offset(): int {
		return ( $this->page - 1 ) * $this->per_page;
	}

	/**
	 * Page argument (≥ 1).
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 */
	private static function page( array $args ): int {
		$page = isset( $args['page'] ) && is_numeric( $args['page'] ) ? (int) $args['page'] : 1;

		return max( 1, $page );
	}

	/**
	 * Per-page argument (1–100, default 20).
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 */
	private static function per_page( array $args ): int {
		$per_page = isset( $args['per_page'] ) && is_numeric( $args['per_page'] ) ? (int) $args['per_page'] : self::DEFAULT_PER_PAGE;

		if ( $per_page < 1 ) {
			return self::DEFAULT_PER_PAGE;
		}

		return min( self::MAX_PER_PAGE, $per_page );
	}
}
