<?php
/**
 * Stocker - Stock state.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Stock level classification of a stock item.
 *
 * @api
 *
 * @since 1.0.0
 */
enum StockState: string {
	case In  = 'in';
	case Low = 'low';
	case Out = 'out';
}
