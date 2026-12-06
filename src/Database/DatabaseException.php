<?php
/**
 * Stocker - Database exception.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a database query fails.
 *
 * @since 1.0.0
 */
final class DatabaseException extends RuntimeException {
}
