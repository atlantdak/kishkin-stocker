<?php
/**
 * Stocker - Cart validation.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Cart;

use Stocker\Checkout\CurrentOrder;
use Stocker\Contracts\Registrable;
use Stocker\Database\DatabaseException;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\Shortage;
use Stocker\Domain\ShortageCalculator;
use Stocker\Integration\Logger;
use Stocker\Requirements\ConsumptionCalculator;
use Stocker\Requirements\RequirementResolver;
use Stocker\Stock\AvailabilityService;
use WC_Cart;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Validates that a cart's combined stock item consumption is available.
 *
 * @since 1.0.0
 */
final class CartValidator implements Registrable {

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver   $resolver     Requirement resolver.
	 * @param AvailabilityService   $availability Availability.
	 * @param StockItemRepository   $items        Items (for names in messages).
	 * @param ShortageCalculator    $calculator   Shortage calculator.
	 * @param ConsumptionCalculator $consumption  Stock item consumption of cart lines.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly AvailabilityService $availability,
		private readonly StockItemRepository $items,
		private readonly ShortageCalculator $calculator,
		private readonly ConsumptionCalculator $consumption
	) {
	}

	/**
	 * Hooks cart checks (classic and Store API) and add-to-cart validation.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart' ), 20 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 20, 5 );
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'validate_update_cart' ), 20, 4 );
	}

	/**
	 * Adds an error notice per stock item the cart cannot get.
	 *
	 * The three validation entry points never throw: a database failure is logged and becomes one
	 * generic notice (and a rejected change), so the cart page never shows a fatal or SQL text.
	 *
	 * @since 1.0.0
	 */
	public function validate_cart(): void {
		$cart = $this->cart();

		if ( null === $cart ) {
			return;
		}

		try {
			$this->report_shortages( $this->cart_lines( $cart->get_cart() ), true );
		} catch ( DatabaseException $e ) {
			$this->report_failure( $e );
		}
	}

	/**
	 * Rejects adding a product when the cart plus the new line cannot get its stock items.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $passed       Result of earlier validation.
	 * @param mixed $product_id   Product ID.
	 * @param mixed $quantity     Quantity to add.
	 * @param mixed $variation_id Variation ID.
	 * @param mixed $variations   Selected attributes.
	 */
	public function validate_add_to_cart( mixed $passed, mixed $product_id = 0, mixed $quantity = 1, mixed $variation_id = 0, mixed $variations = array() ): bool {
		if ( ! $passed ) {
			return false;
		}

		$product = wc_get_product( absint( $variation_id ) > 0 ? absint( $variation_id ) : absint( $product_id ) );

		try {
			if ( ! $product instanceof WC_Product || ! $this->resolver->is_managed( $product ) ) {
				return true;
			}

			$cart    = $this->cart();
			$lines   = null === $cart ? array() : $this->cart_lines( $cart->get_cart() );
			$lines[] = array( $product, is_numeric( $quantity ) ? 0 + $quantity : 1 );

			// WooCommerce's add-to-cart stock check (WC_Cart::add_to_cart()) ignores held stock.
			return $this->report_shortages( $lines, false );
		} catch ( DatabaseException $e ) {
			$this->report_failure( $e );

			return false;
		}
	}

	/**
	 * Rejects a cart quantity change when the resulting combined consumption cannot get its stock items.
	 *
	 * Hooked to `woocommerce_update_cart_validation`, fired by `WC_Form_Handler::update_cart_action()`
	 * with `apply_filters( 'woocommerce_update_cart_validation', true, $cart_item_key, $values, $quantity )`
	 * (`includes/class-wc-form-handler.php`) before the new quantity is applied to the cart.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $passed        Result of earlier validation.
	 * @param mixed $cart_item_key Cart item key being updated.
	 * @param mixed $values        Cart item data (unused: the current cart already holds it).
	 * @param mixed $quantity      New quantity for the cart item.
	 */
	public function validate_update_cart( mixed $passed, mixed $cart_item_key, mixed $values, mixed $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		if ( ! is_string( $cart_item_key ) || ! is_numeric( $quantity ) ) {
			return true;
		}

		$cart = $this->cart();

		if ( null === $cart ) {
			return true;
		}

		try {
			// The updated cart is checked next by WC_Cart::check_cart_item_stock(), which counts held stock.
			return $this->report_shortages( $this->cart_lines( $cart->get_cart(), $cart_item_key, 0 + $quantity ), true );
		} catch ( DatabaseException $e ) {
			$this->report_failure( $e );

			return false;
		}
	}

	/**
	 * Logs a database failure during cart validation and adds one generic error notice per request.
	 *
	 * @param DatabaseException $error The caught failure; its text goes to the log only.
	 */
	private function report_failure( DatabaseException $error ): void {
		Logger::error( 'Could not validate the stock items of the cart', $error );

		$message = __( 'We could not check stock for the items in your cart. Please try again.', 'kishkin-stocker' );

		if ( ! wc_has_notice( $message, 'error' ) ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Adds an error notice per shortage not already explained by WooCommerce's own per-product stock check.
	 *
	 * @param list<array{0: WC_Product, 1: int|float}> $lines            Lines to check.
	 * @param bool                                     $count_held_stock Whether the WooCommerce check this mirrors counts stock held for other orders.
	 * @return bool True when nothing was reported.
	 */
	private function report_shortages( array $lines, bool $count_held_stock ): bool {
		$reported = array();

		foreach ( $this->shortages_for_lines( $lines, CurrentOrder::id() ) as $shortage ) {
			if ( ! $this->explained_by_product_stock( $shortage, $lines, $count_held_stock ) ) {
				$reported[] = $shortage;
				wc_add_notice( $this->message( $shortage ), 'error' );
			}
		}

		return array() === $reported;
	}

	/**
	 * Shortages for a set of product lines.
	 *
	 * @since 1.0.0
	 *
	 * @param list<array{0: WC_Product, 1: int|float}> $lines            Product and quantity per line.
	 * @param int                                      $exclude_order_id Order whose holds are ignored.
	 * @return list<Shortage>
	 */
	public function shortages_for_lines( array $lines, int $exclude_order_id = 0 ): array {
		$demand = $this->consumption->demand( $lines );

		if ( array() === $demand ) {
			return array();
		}

		$available = $this->availability->available( $this->consumption->item_ids( $demand ), $exclude_order_id );

		return $this->calculator->calculate( $this->consumption->split( $demand, $available ), $available );
	}

	/**
	 * True when one product (possibly in several cart lines) consumes the short item and
	 * WooCommerce's own stock check already rejects that product, so its notice explains the shortage.
	 *
	 * Mirrors WooCommerce: lines are grouped by `get_stock_managed_by_id()` and their quantities
	 * summed. The cart check (`WC_Cart::check_cart_item_stock()`) rejects a product that is out of
	 * stock or whose `stock < stock held for other orders + quantity in cart`
	 * (`wc_get_held_stock_quantity( $product, $current_order_id )`); the add-to-cart check
	 * (`WC_Cart::add_to_cart()`) ignores held stock.
	 *
	 * @param Shortage                                 $shortage         Shortage.
	 * @param list<array{0: WC_Product, 1: int|float}> $lines            Cart lines.
	 * @param bool                                     $count_held_stock Whether to count stock held for other orders.
	 */
	private function explained_by_product_stock( Shortage $shortage, array $lines, bool $count_held_stock ): bool {
		$products   = array();
		$quantities = array();

		foreach ( $lines as $line ) {
			if ( ! $this->consumption->consumes_stock_items( $line[0] ) || ! isset( $this->resolver->for_product( $line[0] )->all()[ $shortage->item_id ] ) ) {
				continue;
			}

			$stock_id                = $line[0]->get_stock_managed_by_id();
			$products[ $stock_id ]   = $line[0];
			$quantities[ $stock_id ] = ( $quantities[ $stock_id ] ?? 0 ) + $line[1];
		}

		$stock_id = array_key_first( $products );

		if ( null === $stock_id || 1 !== count( $products ) ) {
			return false;
		}

		$product  = $products[ $stock_id ];
		$quantity = $quantities[ $stock_id ];

		if ( ! $product->is_in_stock() ) {
			return true;
		}

		if ( ! $product->managing_stock() ) {
			return false;
		}

		if ( ! $count_held_stock ) {
			return ! $product->has_enough_stock( $quantity );
		}

		// Same order id WooCommerce itself passes here (includes/class-wc-cart.php:884,
		// `check_cart_item_stock()`): CurrentOrder::current_session_order_id(), not id() — see that
		// method's docblock for the isset()/false handling that makes the two differ.
		return (float) $product->get_stock_quantity() < wc_get_held_stock_quantity( $product, CurrentOrder::current_session_order_id() ) + $quantity;
	}

	/**
	 * Product lines of the cart, optionally substituting one cart item's quantity (for
	 * `woocommerce_update_cart_validation`, whose new quantity is not yet applied to the cart).
	 *
	 * @param array<mixed> $contents          Cart contents, keyed by cart item key.
	 * @param string|null  $override_key      Cart item key whose quantity is replaced.
	 * @param int|float    $override_quantity Quantity to use for $override_key.
	 * @return list<array{0: WC_Product, 1: int|float}>
	 */
	private function cart_lines( array $contents, ?string $override_key = null, int|float $override_quantity = 0 ): array {
		$lines = array();

		foreach ( $contents as $key => $cart_item ) {
			if ( ! is_array( $cart_item ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}

			$quantity = null !== $override_key && $override_key === (string) $key ? $override_quantity : ( $cart_item['quantity'] ?? null );

			if ( ! is_numeric( $quantity ) ) {
				continue;
			}

			$lines[] = array( $cart_item['data'], 0 + $quantity );
		}

		return $lines;
	}

	/**
	 * The shopper's cart, or null before it is loaded.
	 */
	private function cart(): ?WC_Cart {
		return $this->as_cart( WC()->cart );
	}

	/**
	 * Value from `WC()->cart` narrowed to `WC_Cart`, or null.
	 *
	 * `WC()->cart` is documented (and therefore inferred by PHPStan) as always `WC_Cart`, even
	 * though it defaults to null before `wc_load_cart()` runs; the runtime check here is real, so
	 * it is kept behind a `mixed`-typed helper parameter rather than checked at the call site,
	 * where the hook-reflection-typed value would make the check look like dead code.
	 *
	 * @param mixed $cart Value of `WC()->cart`.
	 */
	private function as_cart( mixed $cart ): ?WC_Cart {
		return $cart instanceof WC_Cart ? $cart : null;
	}

	/**
	 * Shopper-facing message for a shortage.
	 *
	 * @param Shortage $shortage Shortage.
	 */
	private function message( Shortage $shortage ): string {
		$item      = $this->items->find( $shortage->item_id );
		$available = $shortage->available->is_negative() ? Quantity::zero() : $shortage->available;

		return sprintf(
			/* translators: 1: stock item name, 2: available quantity, 3: unit of measure. */
			__( 'There is not enough %1$s for the items in your cart: only %2$s %3$s available.', 'kishkin-stocker' ),
			esc_html( null === $item ? '#' . $shortage->item_id : $item->name ),
			esc_html( $available->to_string() ),
			esc_html( null === $item ? '' : $item->unit )
		);
	}
}
