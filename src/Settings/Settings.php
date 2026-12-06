<?php
/**
 * Stocker - Settings.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Settings;

use Stocker\Checkout\HoldService;
use Stocker\Domain\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to plugin options.
 *
 * @since 1.0.0
 */
final class Settings {

	public const DELETE_DATA = 'stocker_delete_data';

	/**
	 * Constructor.
	 *
	 * @param HoldService     $holds      Checkout holds.
	 * @param BackorderPolicy $backorders Backorder policy.
	 */
	public function __construct(
		private readonly HoldService $holds,
		private readonly BackorderPolicy $backorders
	) {
	}

	/**
	 * Whether checkout holds are enabled.
	 *
	 * @since 1.0.0
	 */
	public function hold_stock(): bool {
		return $this->holds->enabled();
	}

	/**
	 * Whether uninstalling removes plugin data.
	 *
	 * @since 1.0.0
	 */
	public function delete_data_on_uninstall(): bool {
		return 'yes' === get_option( self::DELETE_DATA, 'no' );
	}

	/**
	 * Backorder policy: `soft` or `strict`.
	 *
	 * @since 1.0.0
	 */
	public function backorder_policy(): string {
		return $this->backorders->current();
	}

	/**
	 * All settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array{hold_stock: bool, delete_data_on_uninstall: bool, backorder_policy: string}
	 */
	public function to_array(): array {
		return array(
			'hold_stock'               => $this->hold_stock(),
			'delete_data_on_uninstall' => $this->delete_data_on_uninstall(),
			'backorder_policy'         => $this->backorder_policy(),
		);
	}

	/**
	 * Partially updates settings.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $values Values to change.
	 *
	 * @throws ValidationException When the backorder policy is unknown.
	 */
	public function update( array $values ): void {
		if ( array_key_exists( 'backorder_policy', $values ) && ! in_array( $values['backorder_policy'], BackorderPolicy::POLICIES, true ) ) {
			throw new ValidationException( array( 'backorder_policy' => 'invalid' ) );
		}

		if ( array_key_exists( 'hold_stock', $values ) ) {
			update_option( HoldService::OPTION, $this->as_bool( $values['hold_stock'] ) ? 'yes' : 'no', true );
		}

		if ( array_key_exists( 'delete_data_on_uninstall', $values ) ) {
			update_option( self::DELETE_DATA, $this->as_bool( $values['delete_data_on_uninstall'] ) ? 'yes' : 'no', false );
		}

		if ( array_key_exists( 'backorder_policy', $values ) ) {
			// The check at the top of this method already guarantees a valid string here.
			// Fires add_option_/update_option_stocker_backorder_policy → BackorderPolicy::on_policy_changed().
			update_option( BackorderPolicy::OPTION, $values['backorder_policy'], true );
		}
	}

	/**
	 * Narrows a REST-boolean-typed value before `rest_sanitize_boolean()`.
	 *
	 * @param mixed $value Raw value.
	 */
	private function as_bool( mixed $value ): bool {
		return ( is_bool( $value ) || is_string( $value ) || is_int( $value ) ) && rest_sanitize_boolean( $value );
	}
}
