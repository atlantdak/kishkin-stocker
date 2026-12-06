<?php
/**
 * Stocker - The counting filter has too many candidates.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by CompositionQuery when filtering by stock counting would have to resolve more products than it may.
 *
 * It is not a RuntimeException: the REST layer maps those to a logged 500, and this is the caller's to fix by
 * narrowing the list, so the controller turns it into a 400.
 *
 * @since 1.0.0
 */
final class CountingFilterTooLarge extends Exception {

	/**
	 * Constructor.
	 *
	 * @param int $candidates Products the filter would have had to resolve.
	 * @param int $limit      Most it resolves.
	 */
	public function __construct( public readonly int $candidates, public readonly int $limit ) {
		parent::__construct( sprintf( 'The counting filter would resolve %1$d products; the limit is %2$d.', $candidates, $limit ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Two integers for the log, never output.
	}
}
