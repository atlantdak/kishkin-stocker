<?php
/**
 * Stocker - Not found exception.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a requested record does not exist.
 *
 * @api
 *
 * @since 1.0.0
 */
final class NotFoundException extends RuntimeException {
}
