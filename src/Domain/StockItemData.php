<?php
/**
 * Stocker - Editable stock item fields.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Validated, normalized editable fields of a stock item. Stock is not editable here; use StockService.
 *
 * @since 1.0.0
 */
final class StockItemData {

	public const MAX_NAME = 200;

	public const MAX_SKU = 100;

	public const MAX_UNIT = 32;

	public const MAX_NOTES = 10000;

	/**
	 * Constructor.
	 *
	 * @param string          $name      Name.
	 * @param string|null     $sku       SKU.
	 * @param string          $unit      Unit.
	 * @param Quantity|null   $low_stock Low-stock threshold.
	 * @param StockItemStatus $status    Status.
	 * @param string          $notes     Notes.
	 */
	private function __construct(
		public readonly string $name,
		public readonly ?string $sku,
		public readonly string $unit,
		public readonly ?Quantity $low_stock,
		public readonly StockItemStatus $status,
		public readonly string $notes
	) {
	}

	/**
	 * Normalizes (trims, empty SKU → null, unit aliases → catalog code) and validates input.
	 *
	 * @since 1.0.0
	 *
	 * @param string          $name      Name.
	 * @param string|null     $sku       SKU.
	 * @param string          $unit      Unit.
	 * @param Quantity|null   $low_stock Low-stock threshold.
	 * @param StockItemStatus $status    Status.
	 * @param string          $notes     Notes.
	 *
	 * @throws ValidationException When any field is invalid.
	 */
	public static function create( string $name, ?string $sku, string $unit, ?Quantity $low_stock, StockItemStatus $status, string $notes ): self {
		$name  = trim( $name );
		$sku   = null === $sku ? null : trim( $sku );
		$sku   = '' === $sku ? null : $sku;
		$unit  = Unit::normalize( $unit );
		$notes = trim( $notes );

		$errors = array();

		if ( '' === $name ) {
			$errors['name'] = 'required';
		} elseif ( mb_strlen( $name ) > self::MAX_NAME ) {
			$errors['name'] = 'too_long';
		}

		if ( null !== $sku && mb_strlen( $sku ) > self::MAX_SKU ) {
			$errors['sku'] = 'too_long';
		}

		if ( '' === $unit ) {
			$errors['unit'] = 'required';
		} elseif ( mb_strlen( $unit ) > self::MAX_UNIT ) {
			$errors['unit'] = 'too_long';
		}

		if ( null !== $low_stock && $low_stock->is_negative() ) {
			$errors['low_stock'] = 'negative';
		}

		if ( mb_strlen( $notes ) > self::MAX_NOTES ) {
			$errors['notes'] = 'too_long';
		}

		if ( array() !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $errors is a field=>code array passed as structured data, not escaped/displayed output; the exception message itself is the literal 'Validation failed.'.
			throw new ValidationException( $errors );
		}

		return new self( $name, $sku, $unit, $low_stock, $status, $notes );
	}
}
