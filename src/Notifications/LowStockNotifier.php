<?php
/**
 * Stocker - Low stock notifications.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Notifications;

use Stocker\Contracts\Registrable;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\StockState;
use Stocker\Domain\ThresholdCrossing;
use Stocker\Integration\Logger;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the low stock email, collects items that ran low or out during a request, queues one email for
 * them at the end of the request and sends it from Action Scheduler.
 *
 * @since 1.0.0
 */
final class LowStockNotifier implements Registrable {

	public const HOOK = 'stocker_send_low_stock_email';

	public const GROUP = 'stocker';

	/**
	 * Item IDs that crossed during this request.
	 *
	 * @var array<int, true>
	 */
	private array $crossed = array();

	/**
	 * True while `send()` runs: stock changes then never queue another email.
	 *
	 * @var bool
	 */
	private bool $sending = false;

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository $items Items, re-read before sending.
	 */
	public function __construct( private readonly StockItemRepository $items ) {
	}

	/**
	 * Hooks the email class, stock changes, the end of the request and the sender.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'add_email' ) );
		add_action( 'stocker_stock_changed', array( $this, 'on_stock_changed' ), 10, 2 );
		add_action( self::HOOK, array( $this, 'send' ), 10, 1 );
		// One pending set per request, queued once when the request ends (queue runners and WP-CLI included).
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * Adds the email to WooCommerce's emails, keyed by its ID (the settings section, W22).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $emails Email instances keyed by class or ID.
	 * @return mixed
	 */
	public function add_email( mixed $emails ): mixed {
		if ( is_array( $emails ) ) {
			$emails[ LowStockEmail::ID ] = new LowStockEmail();
		}

		return $emails;
	}

	/**
	 * Remembers an item whose movement crossed its low stock level or zero. Never throws.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $item     Changed item (current row).
	 * @param mixed $movement The movement.
	 */
	public function on_stock_changed( mixed $item, mixed $movement ): void {
		if ( $this->sending || ! $item instanceof StockItem || ! $movement instanceof Movement ) {
			return;
		}

		try {
			if ( ThresholdCrossing::crossed( $item->low_stock, $movement->delta, $movement->stock_after ) ) {
				$this->crossed[ $item->id ] = true;
			}
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not check the low stock level of stock item %d', $item->id ), $e, array( 'item_id' => $item->id ) );
		}
	}

	/**
	 * Item IDs waiting to be queued. Diagnostics and tests.
	 *
	 * @since 1.0.0
	 *
	 * @return list<int>
	 */
	public function pending_item_ids(): array {
		$ids = array_keys( $this->crossed );
		sort( $ids );

		return $ids;
	}

	/**
	 * Queues one email action for the pending items (W29), skipping the queue when an action for the identical set is
	 * already pending: two racing requests that crossed the same items then send one email, not two. Clears them only
	 * after Action Scheduler returned an action ID. Never throws: an exception or a 0 is logged and the IDs stay
	 * pending.
	 *
	 * @since 1.0.0
	 */
	public function flush(): void {
		$ids = $this->pending_item_ids();

		if ( array() === $ids ) {
			return;
		}

		$what = sprintf( 'Could not queue the low stock email for stock items %s', implode( ', ', $ids ) );
		$args = array( $ids );

		try {
			if ( as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				$this->crossed = array();

				return;
			}

			$action_id = as_enqueue_async_action( self::HOOK, $args, self::GROUP );
		} catch ( Throwable $e ) {
			Logger::error( $what, $e, array( 'item_ids' => $ids ) );

			return;
		}

		if ( 0 === $action_id ) {
			Logger::error( $what, new RuntimeException( 'Action Scheduler returned no action ID.' ), array( 'item_ids' => $ids ) );

			return;
		}

		$this->crossed = array();
	}

	/**
	 * The email's WooCommerce settings as the Email alerts section of Stocker › Settings shows them.
	 *
	 * @since 1.0.0
	 *
	 * @return array{enabled: bool, recipient: string, settings_url: string}
	 */
	public function email_status(): array {
		$email = WC()->mailer()->get_emails()[ LowStockEmail::ID ] ?? null;

		return array(
			'enabled'      => $email instanceof LowStockEmail && $email->is_enabled(),
			'recipient'    => $email instanceof LowStockEmail ? $email->get_recipient() : '',
			'settings_url' => admin_url( 'admin.php?page=wc-settings&tab=email&section=' . LowStockEmail::ID ),
		);
	}

	/**
	 * Action Scheduler callback: emails the items that are still active and low or out. May throw (a failed read, a
	 * template or mail failure), so Action Scheduler records the failure. Does not flush; stock changes made while
	 * sending are ignored, so the email never queues another email.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $item_ids Stock item IDs.
	 */
	public function send( mixed $item_ids ): void {
		$ids   = is_array( $item_ids ) ? array_values( array_filter( array_map( 'absint', $item_ids ) ) ) : array();
		$items = array_values(
			array_filter(
				$this->items->find_many( $ids ),
				static fn ( StockItem $item ): bool => StockItemStatus::Active === $item->status && StockState::In !== $item->stock_state()
			)
		);

		if ( array() === $items ) {
			return;
		}

		$email = WC()->mailer()->get_emails()[ LowStockEmail::ID ] ?? null;

		if ( ! $email instanceof LowStockEmail ) {
			return;
		}

		$this->sending = true;

		try {
			$email->trigger( $items );
		} finally {
			$this->sending = false;
		}
	}
}
