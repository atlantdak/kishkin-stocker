<?php
/**
 * Stocker - Movement reason.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Why a stock item's stock changed.
 *
 * @since 1.0.0
 */
enum MovementReason: string {
	case Manual     = 'manual';
	case Order      = 'order';
	case Restore    = 'restore';
	case Refund     = 'refund';
	case OrderEdit  = 'order_edit';
	case Import     = 'import';
	case Repair     = 'repair';
	case Delivery   = 'delivery';
	case Loss       = 'loss';
	case Count      = 'count';
	case Production = 'production';
}
