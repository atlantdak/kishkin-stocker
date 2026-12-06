<?php
/**
 * Stocker - Stock item status.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle status of a stock item.
 *
 * @api
 *
 * @since 1.0.0
 */
enum StockItemStatus: string {
	case Active   = 'active';
	case Archived = 'archived';
}
