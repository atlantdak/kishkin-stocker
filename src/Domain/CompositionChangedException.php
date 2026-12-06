<?php
/**
 * Stocker - Composition changed since it was read.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A composition save was refused: the product's stored lines or variation mode no longer match the fingerprint
 * the caller read, so someone else changed them in between.
 *
 * @api
 *
 * @since 1.0.0
 */
final class CompositionChangedException extends RuntimeException {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( 'The composition changed since it was read.' );
	}
}
