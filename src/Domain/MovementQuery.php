<?php
/**
 * Stocker - Movement list query.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Normalized parameters for listing stock movements.
 *
 * @since 1.0.0
 */
final class MovementQuery {

	public const DEFAULT_PER_PAGE = 20;

	public const MAX_PER_PAGE = 100;

	/**
	 * Longest `days` window accepted (ten years).
	 */
	public const MAX_DAYS = 3660;

	/**
	 * Constructor.
	 *
	 * @param int|null            $item_id   Stock item filter.
	 * @param int|null            $order_id  Order filter.
	 * @param MovementReason|null $reason    Reason filter.
	 * @param string|null         $date_from GMT lower bound (inclusive).
	 * @param string|null         $date_to   GMT upper bound (inclusive).
	 * @param int                 $page      1-based page.
	 * @param int                 $per_page  Page size.
	 * @param int|null            $before_id  Only movements with a smaller ID (keyset paging, ID order).
	 * @param int|null            $product_id Product or variation: movements caused by its orders and production.
	 * @param int|null            $user_id    User filter.
	 * @param string|null         $batch_id   Batch (operation) ID filter, a lowercase UUID.
	 * @param bool                $id_order   Newest ID first instead of newest timestamp first (keyset paging).
	 */
	private function __construct(
		public readonly ?int $item_id,
		public readonly ?int $order_id,
		public readonly ?MovementReason $reason,
		public readonly ?string $date_from,
		public readonly ?string $date_to,
		public readonly int $page,
		public readonly int $per_page,
		public readonly ?int $before_id,
		public readonly ?int $product_id = null,
		public readonly ?int $user_id = null,
		public readonly ?string $batch_id = null,
		public readonly bool $id_order = false
	) {
	}

	/**
	 * Builds a query from untrusted input; invalid filters are dropped.
	 *
	 * Date bounds come either as GMT datetimes (`date_from`, `date_to`) or as calendar days of the site's timezone,
	 * which win when valid: `day_from` / `day_to` (`YYYY-MM-DD`, start and end of that day) and `days` (the last N
	 * days, today included). The day boundaries are computed here, in the site timezone, not in the browser's.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed>    $args Raw arguments.
	 * @param \DateTimeZone|null      $zone Timezone of the calendar days (default: the site's).
	 * @param \DateTimeImmutable|null $now  Current time (tests pass it).
	 */
	public static function from_array( array $args, ?\DateTimeZone $zone = null, ?\DateTimeImmutable $now = null ): self {
		$page     = isset( $args['page'] ) && is_numeric( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) && is_numeric( $args['per_page'] ) ? (int) $args['per_page'] : self::DEFAULT_PER_PAGE;
		$per_page = $per_page < 1 ? self::DEFAULT_PER_PAGE : min( self::MAX_PER_PAGE, $per_page );

		$from = self::datetime( $args['date_from'] ?? null );
		$to   = self::datetime( $args['date_to'] ?? null );

		if ( isset( $args['days'] ) || isset( $args['day_from'] ) || isset( $args['day_to'] ) ) {
			$zone ??= wp_timezone();
			$now  ??= new \DateTimeImmutable( 'now', $zone );
			$days   = self::positive_int( $args['days'] ?? null );
			$first  = null !== $days && $days <= self::MAX_DAYS
				? $now->setTimezone( $zone )->sub( new \DateInterval( 'P' . ( $days - 1 ) . 'D' ) )->setTime( 0, 0 )
				: self::day( $args['day_from'] ?? null, $zone );
			$last   = self::day( $args['day_to'] ?? null, $zone );

			if ( null !== $first ) {
				$from = self::gmt( $first );
			}
			if ( null !== $last ) {
				$to = self::gmt( $last->setTime( 23, 59, 59 ) );
			}
		}

		return new self(
			self::positive_int( $args['item_id'] ?? null ),
			self::positive_int( $args['order_id'] ?? null ),
			isset( $args['reason'] ) && is_string( $args['reason'] ) ? MovementReason::tryFrom( $args['reason'] ) : null,
			$from,
			$to,
			$page,
			$per_page,
			self::positive_int( $args['before_id'] ?? null ),
			self::positive_int( $args['product_id'] ?? null ),
			self::positive_int( $args['user_id'] ?? null ),
			self::uuid( $args['batch_id'] ?? null ),
			null !== self::positive_int( $args['before_id'] ?? null ) || 'id' === ( $args['order_by'] ?? null )
		);
	}

	/**
	 * Row offset.
	 *
	 * @since 1.0.0
	 */
	public function offset(): int {
		return ( $this->page - 1 ) * $this->per_page;
	}

	/**
	 * Positive integer or null.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function positive_int( mixed $value ): ?int {
		if ( ! is_numeric( $value ) || (int) $value < 1 ) {
			return null;
		}

		return (int) $value;
	}

	/**
	 * Lowercase UUID or null.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function uuid( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = strtolower( $value );

		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value ) ? $value : null;
	}

	/**
	 * Valid `Y-m-d H:i:s` datetime or null.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function datetime( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );

		return false !== $parsed && $parsed->format( 'Y-m-d H:i:s' ) === $value ? $value : null;
	}

	/**
	 * Start of a `YYYY-MM-DD` calendar day in the given timezone, or null when it is not a real day.
	 *
	 * @param mixed         $value Raw value.
	 * @param \DateTimeZone $zone  Timezone of the day.
	 */
	private static function day( mixed $value, \DateTimeZone $zone ): ?\DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}

		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $zone );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $value ? $parsed : null;
	}

	/**
	 * A moment as a GMT `Y-m-d H:i:s` string.
	 *
	 * @param \DateTimeImmutable $moment Moment.
	 */
	private static function gmt( \DateTimeImmutable $moment ): string {
		return $moment->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
