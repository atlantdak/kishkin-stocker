<?php
/**
 * Stocker - Low stock items email.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Notifications;

use Stocker\Domain\StockItem;
use Stocker\Domain\StockState;
use WC_Email;

defined( 'ABSPATH' ) || exit;

/**
 * Admin email listing stock items that reached their low stock level or ran out, one email per batch.
 *
 * Settings (on/off, recipients, subject, heading, format) live in WooCommerce → Settings → Emails.
 *
 * @since 1.0.0
 */
final class LowStockEmail extends WC_Email {

	public const ID = 'stocker_low_stock';

	/**
	 * Items of the email being sent.
	 *
	 * @var list<StockItem>
	 */
	private array $stock_items = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = self::ID;
		$this->title          = __( 'Low stock materials', 'kishkin-stocker' );
		$this->description    = __( 'Sent when materials reach their low stock threshold or run out. One email lists every material that did so at the same time; a material is included again only after it was restocked.', 'kishkin-stocker' );
		$this->template_html  = 'emails/stocker-low-stock.php';
		$this->template_plain = 'emails/plain/stocker-low-stock.php';
		$this->template_base  = STOCKER_DIR . 'templates/';

		parent::__construct();

		$this->recipient = $this->get_option( 'recipient', $this->default_recipient() );
	}

	/**
	 * Default subject.
	 *
	 * @since 1.0.0
	 */
	public function get_default_subject(): string {
		return __( '[{site_title}]: Materials are running low', 'kishkin-stocker' );
	}

	/**
	 * Default heading.
	 *
	 * @since 1.0.0
	 */
	public function get_default_heading(): string {
		return __( 'Materials need restocking', 'kishkin-stocker' );
	}

	/**
	 * Settings fields: WooCommerce's, plus recipients right after on/off.
	 *
	 * @since 1.0.0
	 */
	public function init_form_fields(): void {
		parent::init_form_fields();

		$this->form_fields = array_merge(
			array(
				'enabled'   => $this->form_fields['enabled'],
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'kishkin-stocker' ),
					'type'        => 'text',
					'description' => sprintf(
						/* translators: %s: default recipient email address. */
						__( 'Enter recipients (comma separated) for this email. Defaults to %s.', 'kishkin-stocker' ),
						'<code>' . esc_html( $this->default_recipient() ) . '</code>'
					),
					'placeholder' => '',
					'default'     => '',
					'desc_tip'    => true,
				),
			),
			$this->form_fields
		);
	}

	/**
	 * Sends one email listing the items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $items Items still low or out.
	 * @return bool Whether an email was sent.
	 *
	 * @throws \Throwable A template or mail failure, after the locale was restored. Only the Action Scheduler callback
	 *                    `LowStockNotifier::send()` calls this, so the failure never reaches WooCommerce flows.
	 *
	 * @phpstan-param list<StockItem> $items
	 */
	public function trigger( array $items ): bool {
		if ( array() === $items ) {
			return false;
		}

		$this->setup_locale();

		try {
			$this->stock_items = $items;

			if ( ! $this->is_enabled() || '' === $this->get_recipient() ) {
				return false;
			}

			return (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
			$this->stock_items = array();
		}
	}

	/**
	 * Template rows, one per item.
	 *
	 * @since 1.0.0
	 *
	 * @return list<array{name: string, sku: string, stock: string, threshold: string, state: string, url: string}>
	 */
	public function rows(): array {
		$rows = array();

		foreach ( $this->stock_items as $item ) {
			$rows[] = array(
				'name'      => $item->name,
				'sku'       => (string) $item->sku,
				'stock'     => trim( $item->stock->to_string() . ' ' . $item->unit ),
				'threshold' => null === $item->low_stock ? '—' : trim( $item->low_stock->to_string() . ' ' . $item->unit ),
				'state'     => match ( $item->stock_state() ) {
					StockState::Out => __( 'Out of stock', 'kishkin-stocker' ),
					StockState::Low => __( 'Low stock', 'kishkin-stocker' ),
					StockState::In  => __( 'In stock', 'kishkin-stocker' ),
				},
				'url'       => admin_url( 'admin.php?page=stocker&module=stock&view=item&id=' . $item->id ),
			);
		}

		return $rows;
	}

	/**
	 * HTML content.
	 *
	 * @since 1.0.0
	 */
	public function get_content_html(): string {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain text content.
	 *
	 * @since 1.0.0
	 */
	public function get_content_plain(): string {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Template variables.
	 *
	 * @param bool $plain Plain text template.
	 * @return array<string, mixed>
	 */
	private function template_args( bool $plain ): array {
		return array(
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'rows'               => $this->rows(),
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * WooCommerce's stock notification recipient, else the site admin email.
	 */
	private function default_recipient(): string {
		$recipient = get_option( 'woocommerce_stock_email_recipient' );

		return is_string( $recipient ) && '' !== trim( $recipient ) ? $recipient : (string) get_option( 'admin_email' );
	}
}
