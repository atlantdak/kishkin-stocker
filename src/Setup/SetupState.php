<?php
/**
 * Stocker - Setup wizard state.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Setup;

use Stocker\Domain\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Where the merchant is in the setup wizard (R18): option `stocker_setup` `{status, step}`, never autoloaded.
 *
 * @since 1.1.0
 */
final class SetupState {

	public const OPTION = 'stocker_setup';

	public const PENDING = 'pending';

	public const SKIPPED = 'skipped';

	public const DONE = 'done';

	public const STATUSES = array( self::PENDING, self::SKIPPED, self::DONE );

	public const FIRST_STEP = 1;

	public const LAST_STEP = 4;

	/**
	 * The saved state; a fresh install, or an option that cannot be read, is pending at step 1.
	 *
	 * @since 1.1.0
	 *
	 * @return array{status: string, step: int}
	 */
	public function get(): array {
		$value  = get_option( self::OPTION, array() );
		$status = is_array( $value ) && isset( $value['status'] ) && is_string( $value['status'] ) && in_array( $value['status'], self::STATUSES, true ) ? $value['status'] : self::PENDING;
		$step   = is_array( $value ) && isset( $value['step'] ) && is_int( $value['step'] ) ? $value['step'] : self::FIRST_STEP;

		return array(
			'status' => $status,
			'step'   => max( self::FIRST_STEP, min( self::LAST_STEP, $step ) ),
		);
	}

	/**
	 * Saves a status and/or step; what is not given stays as it is.
	 *
	 * @since 1.1.0
	 *
	 * @param string|null $status `pending`, `skipped` or `done`.
	 * @param int|null    $step   1 to 4.
	 * @return array{status: string, step: int}
	 *
	 * @throws ValidationException With `status` or `step` set to `invalid`.
	 */
	public function update( ?string $status, ?int $step ): array {
		$errors = array();

		if ( null !== $status && ! in_array( $status, self::STATUSES, true ) ) {
			$errors['status'] = 'invalid';
		}

		if ( null !== $step && ( $step < self::FIRST_STEP || $step > self::LAST_STEP ) ) {
			$errors['step'] = 'invalid';
		}

		if ( array() !== $errors ) {
			throw new ValidationException( $errors ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		$current = $this->get();
		$next    = array(
			'status' => $status ?? $current['status'],
			'step'   => $step ?? $current['step'],
		);

		update_option( self::OPTION, $next, false );

		return $next;
	}
}
