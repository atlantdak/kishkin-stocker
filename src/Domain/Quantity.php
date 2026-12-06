<?php
/**
 * Stocker - Fixed-point quantity value object.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable decimal quantity with four fractional digits, stored as a scaled integer.
 *
 * @api
 *
 * @since 1.0.0
 */
final class Quantity {

	public const SCALE = 10000;

	public const DECIMALS = 4;

	/**
	 * Largest absolute scaled value. Keeps `value * fraction` below PHP_INT_MAX during multiplication.
	 */
	public const MAX_SCALED = 900000000000000;

	/**
	 * Constructor.
	 *
	 * @param int $scaled Value multiplied by SCALE.
	 *
	 * @throws InvalidArgumentException When out of range.
	 */
	private function __construct( private readonly int $scaled ) {
		if ( abs( $scaled ) > self::MAX_SCALED ) {
			throw new InvalidArgumentException( 'Quantity is out of range.' );
		}
	}

	/**
	 * Zero quantity.
	 *
	 * @since 1.0.0
	 */
	public static function zero(): self {
		return new self( 0 );
	}

	/**
	 * Creates a quantity from an already scaled integer.
	 *
	 * @since 1.0.0
	 *
	 * @param int $scaled Value multiplied by SCALE.
	 */
	public static function from_scaled( int $scaled ): self {
		return new self( $scaled );
	}

	/**
	 * Creates a quantity from a whole number.
	 *
	 * @since 1.0.0
	 *
	 * @param int $value Whole units.
	 *
	 * @throws InvalidArgumentException When out of range.
	 */
	public static function from_int( int $value ): self {
		if ( abs( $value ) > intdiv( self::MAX_SCALED, self::SCALE ) ) {
			throw new InvalidArgumentException( 'Quantity is out of range.' );
		}

		return new self( $value * self::SCALE );
	}

	/**
	 * Creates a quantity from a WooCommerce stock amount (int or float), rounding to four decimals.
	 *
	 * @since 1.0.0
	 *
	 * @param int|float $value Number.
	 *
	 * @throws InvalidArgumentException When out of range or not finite.
	 */
	public static function from_number( int|float $value ): self {
		if ( is_int( $value ) ) {
			return self::from_int( $value );
		}

		if ( ! is_finite( $value ) || abs( $value ) > self::MAX_SCALED / self::SCALE ) {
			throw new InvalidArgumentException( 'Quantity is out of range.' );
		}

		return new self( (int) round( $value * self::SCALE ) );
	}

	/**
	 * Parses a decimal string such as `12`, `-3.5` or `7.2500` (dot separator, at most four decimals).
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Decimal string.
	 *
	 * @throws InvalidArgumentException When the format is invalid or out of range.
	 */
	public static function from_string( string $value ): self {
		if ( 1 !== preg_match( '/^(-?)(\d{1,12})(?:\.(\d{1,4}))?$/', trim( $value ), $matches ) ) {
			throw new InvalidArgumentException( 'Quantity must be a decimal number with at most four decimals.' );
		}

		$whole = (int) $matches[2];

		if ( $whole > intdiv( self::MAX_SCALED, self::SCALE ) ) {
			throw new InvalidArgumentException( 'Quantity is out of range.' );
		}

		$fraction = isset( $matches[3] ) ? (int) str_pad( $matches[3], self::DECIMALS, '0' ) : 0;
		$scaled   = $whole * self::SCALE + $fraction;

		return new self( '-' === $matches[1] ? -$scaled : $scaled );
	}

	/**
	 * Scaled integer value.
	 *
	 * @since 1.0.0
	 */
	public function scaled(): int {
		return $this->scaled;
	}

	/**
	 * Sum.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Addend.
	 */
	public function add( Quantity $other ): self {
		return new self( $this->scaled + $other->scaled );
	}

	/**
	 * Difference.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Subtrahend.
	 */
	public function subtract( Quantity $other ): self {
		return new self( $this->scaled - $other->scaled );
	}

	/**
	 * Product, rounded half away from zero to four decimals.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $factor Factor.
	 *
	 * @throws InvalidArgumentException When the product is out of range.
	 */
	public function multiply( Quantity $factor ): self {
		if ( abs( (float) $this->scaled * (float) $factor->scaled / self::SCALE ) > self::MAX_SCALED ) {
			throw new InvalidArgumentException( 'Quantity is out of range.' );
		}

		$whole    = intdiv( $factor->scaled, self::SCALE );
		$fraction = $factor->scaled % self::SCALE;
		$partial  = $this->scaled * $fraction;
		$half     = intdiv( self::SCALE, 2 );
		$rounded  = intdiv( $partial + ( $partial >= 0 ? $half : -$half ), self::SCALE );

		return new self( $this->scaled * $whole + $rounded );
	}

	/**
	 * Negated value.
	 *
	 * @since 1.0.0
	 */
	public function negate(): self {
		return new self( -$this->scaled );
	}

	/**
	 * How many whole divisors fit into this quantity; 0 when this quantity is not positive.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $divisor Positive divisor.
	 *
	 * @throws InvalidArgumentException When the divisor is not positive.
	 */
	public function divide_floor( Quantity $divisor ): int {
		if ( $divisor->scaled <= 0 ) {
			throw new InvalidArgumentException( 'Divisor must be positive.' );
		}

		if ( $this->scaled <= 0 ) {
			return 0;
		}

		return intdiv( $this->scaled, $divisor->scaled );
	}

	/**
	 * Three-way comparison.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Other quantity.
	 * @return int -1, 0 or 1.
	 */
	public function compare( Quantity $other ): int {
		return $this->scaled <=> $other->scaled;
	}

	/**
	 * Equality.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Other quantity.
	 */
	public function equals( Quantity $other ): bool {
		return $this->scaled === $other->scaled;
	}

	/**
	 * Strictly greater.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Other quantity.
	 */
	public function greater_than( Quantity $other ): bool {
		return $this->scaled > $other->scaled;
	}

	/**
	 * Strictly less.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $other Other quantity.
	 */
	public function less_than( Quantity $other ): bool {
		return $this->scaled < $other->scaled;
	}

	/**
	 * Whether zero.
	 *
	 * @since 1.0.0
	 */
	public function is_zero(): bool {
		return 0 === $this->scaled;
	}

	/**
	 * Whether below zero.
	 *
	 * @since 1.0.0
	 */
	public function is_negative(): bool {
		return $this->scaled < 0;
	}

	/**
	 * Whether above zero.
	 *
	 * @since 1.0.0
	 */
	public function is_positive(): bool {
		return $this->scaled > 0;
	}

	/**
	 * Human form without trailing zeros, e.g. `12.5`.
	 *
	 * @since 1.0.0
	 */
	public function to_string(): string {
		$fraction = $this->fraction_digits();

		return $this->sign() . $this->whole_digits() . ( '0000' === $fraction ? '' : '.' . rtrim( $fraction, '0' ) );
	}

	/**
	 * Database form with four decimals, e.g. `12.5000`.
	 *
	 * @since 1.0.0
	 */
	public function to_db_string(): string {
		return $this->sign() . $this->whole_digits() . '.' . $this->fraction_digits();
	}

	/**
	 * Float for WooCommerce APIs that expect numbers.
	 *
	 * @since 1.0.0
	 */
	public function to_float(): float {
		return $this->scaled / self::SCALE;
	}

	/**
	 * Minus sign or empty string.
	 */
	private function sign(): string {
		return $this->scaled < 0 ? '-' : '';
	}

	/**
	 * Whole part digits.
	 */
	private function whole_digits(): string {
		return (string) intdiv( abs( $this->scaled ), self::SCALE );
	}

	/**
	 * Four fraction digits.
	 */
	private function fraction_digits(): string {
		return str_pad( (string) ( abs( $this->scaled ) % self::SCALE ), self::DECIMALS, '0', STR_PAD_LEFT );
	}
}
