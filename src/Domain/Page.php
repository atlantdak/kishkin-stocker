<?php
/**
 * Stocker - Paginated result.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One page of a list plus the total number of matching records.
 *
 * @since 1.0.0
 *
 * @template T
 */
final class Page {

	/**
	 * Constructor.
	 *
	 * @param array $items    Records on this page.
	 * @param int   $total    Matching records across all pages.
	 * @param int   $page     1-based page number.
	 * @param int   $per_page Page size.
	 *
	 * @phpstan-param list<T> $items
	 */
	public function __construct(
		public readonly array $items,
		public readonly int $total,
		public readonly int $page,
		public readonly int $per_page
	) {
	}

	/**
	 * Number of pages.
	 *
	 * @since 1.0.0
	 */
	public function total_pages(): int {
		return $this->per_page > 0 ? (int) ceil( $this->total / $this->per_page ) : 0;
	}
}
