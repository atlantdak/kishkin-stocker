<?php
/**
 * Stocker - The shopper's current checkout order.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the order the shopper is currently checking out from the WooCommerce session.
 *
 * @since 1.0.0
 */
final class CurrentOrder {

	/**
	 * ID of the shopper's current order, or 0 when there is none (or no session yet).
	 *
	 * A positive classic `order_awaiting_payment` comes before the Store API `store_api_draft_order`,
	 * the same precedence WooCommerce uses for the order whose held stock a shopper's own cart check
	 * ignores (`WC_Cart::check_cart_item_stock()`, `includes/class-wc-cart.php`).
	 *
	 * @since 1.0.0
	 */
	public static function id(): int {
		$session = self::as_session( WC()->session );

		if ( null === $session ) {
			return 0;
		}

		$awaiting = absint( $session->get( 'order_awaiting_payment', 0 ) );

		return $awaiting > 0 ? $awaiting : absint( $session->get( 'store_api_draft_order', 0 ) );
	}

	/**
	 * ID of the Store API draft order in the session, or 0.
	 *
	 * Matches WooCommerce's own `DraftOrderTrait::get_draft_order_id()`
	 * (`src/StoreApi/Utilities/DraftOrderTrait.php`): `wc()->session->get( 'store_api_draft_order', 0 )`,
	 * never `order_awaiting_payment`. Use this, not `id()`, wherever only the Store API's own draft
	 * order's reservation may be released (matching `CartRemoveItem::maybe_release_stock()`): a
	 * classic `order_awaiting_payment` order may still be paid through the pay-for-order link or a
	 * delayed gateway callback, so it must never be released here.
	 *
	 * @since 1.0.0
	 */
	public static function draft_order_id(): int {
		$session = self::as_session( WC()->session );

		return null === $session ? 0 : absint( $session->get( 'store_api_draft_order', 0 ) );
	}

	/**
	 * ID WooCommerce's own `WC_Cart::check_cart_item_stock()` passes to `wc_get_held_stock_quantity()`,
	 * reproduced for `CartValidator`'s parity check against that method.
	 *
	 * WooCommerce 11.2 changed that expression. Since 11.2 it reads `order_awaiting_payment` with
	 * `get()` and treats any falsy value (`false` once an order is paid or cancelled) as "no order",
	 * falling back to `store_api_draft_order` — the same result as `id()`. WooCommerce 11.0 and 11.1
	 * used `isset( WC()->session->order_awaiting_payment )`, true for a stored `false`, so they kept 0
	 * there. The parity check must match the running WooCommerce, so both are reproduced; a sentinel
	 * default to `WC_Session::get()` tells "never set" from "set to a falsy value".
	 *
	 * @since 1.0.0
	 */
	public static function current_session_order_id(): int {
		if ( version_compare( WC()->version, '11.2.0', '>=' ) ) {
			return self::id();
		}

		$session = self::as_session( WC()->session );

		if ( null === $session ) {
			return 0;
		}

		$unset    = new \stdClass();
		$awaiting = $session->get( 'order_awaiting_payment', $unset );

		return $unset !== $awaiting ? absint( $awaiting ) : absint( $session->get( 'store_api_draft_order', 0 ) );
	}

	/**
	 * Value of `WC()->session` narrowed to `WC_Session`, or null.
	 *
	 * `WC()->session` is documented (and so inferred by PHPStan) as always a `WC_Session`, but it
	 * stays null until WooCommerce initializes the session; the check is real, so it lives behind a
	 * `mixed` parameter (same pattern as `CartValidator::as_cart()`).
	 *
	 * @param mixed $session Value of `WC()->session`.
	 */
	private static function as_session( mixed $session ): ?\WC_Session {
		return $session instanceof \WC_Session ? $session : null;
	}
}
