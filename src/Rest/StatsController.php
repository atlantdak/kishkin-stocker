<?php
/**
 * Stocker - Overview statistics REST controller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use DateTimeImmutable;
use DateTimeZone;
use Stocker\Database\MovementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Requirements\ProductSnapshot;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/stats/movement` (the Overview chart: stock movement bucketed by day, ISO week or month in the site time zone)
 * and `/stats/now` (the four "Stock now" KPI counts).
 *
 * @since 1.1.0
 */
final class StatsController extends RestController {

	/**
	 * Longest range, in days, the movement chart may cover.
	 */
	public const MAX_DAYS = 366;

	/**
	 * Default range, in days, when no `from` is given.
	 */
	private const DEFAULT_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param MovementRepository  $movements Ledger.
	 * @param StockItemRepository $items     Items.
	 * @param ProductSnapshot     $snapshot  Materialized product snapshot.
	 */
	public function __construct(
		private readonly MovementRepository $movements,
		private readonly StockItemRepository $items,
		private readonly ProductSnapshot $snapshot
	) {
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.1.0
	 */
	public function register_routes(): void {
		$date = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		);

		register_rest_route(
			self::NAMESPACE,
			'/stats/movement',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_movement' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'from'     => $date + array( 'description' => __( 'First day, inclusive (Y-m-d, site time zone).', 'kishkin-stocker' ) ),
						'to'       => $date + array( 'description' => __( 'Last day, inclusive (Y-m-d, site time zone).', 'kishkin-stocker' ) ),
						'days'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_DAYS,
							'description' => __( 'The last N days ending today (site time zone); ignored when "from" is set.', 'kishkin-stocker' ),
						),
						'material' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'One stock item; omit for all materials.', 'kishkin-stocker' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/stats/now',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_now' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Current-state counts for the "Stock now" cards.
	 *
	 * @since 1.1.0
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_now() {
		return $this->respond(
			function (): WP_REST_Response {
				$counts  = $this->items->counts();
				$limited = 0;

				foreach ( $this->snapshot->rows() as $row ) {
					if ( $row['counting'] && null !== $row['buildable'] ) {
						++$limited;
					}
				}

				return new WP_REST_Response(
					array(
						'materials'        => $counts['materials'],
						'low_stock'        => $counts['low'],
						'out_of_stock'     => $counts['out'],
						'products_limited' => $limited,
					),
					200
				);
			}
		);
	}

	/**
	 * Stock movement over a range, bucketed for the Overview chart.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_movement( $request ) {
		$zone  = wp_timezone();
		$today = new DateTimeImmutable( 'today', $zone );
		$to    = $this->parse_day( $request->get_param( 'to' ), $zone ) ?? $today;
		$span  = is_numeric( $request->get_param( 'days' ) ) ? max( 1, (int) $request->get_param( 'days' ) ) : self::DEFAULT_DAYS;
		$from  = $this->parse_day( $request->get_param( 'from' ), $zone ) ?? $to->modify( '-' . ( $span - 1 ) . ' days' );

		if ( $from > $to ) {
			return new WP_Error( 'stocker_invalid_range', __( 'The start date must not be after the end date.', 'kishkin-stocker' ), array( 'status' => 400 ) );
		}

		$days = (int) $from->diff( $to )->days + 1;

		if ( $days > self::MAX_DAYS ) {
			return new WP_Error(
				'stocker_range_too_long',
				/* translators: %d: maximum number of days. */
				sprintf( __( 'Choose a period of at most %d days.', 'kishkin-stocker' ), self::MAX_DAYS ),
				array( 'status' => 400 )
			);
		}

		$material = $request->get_param( 'material' );
		$item_id  = is_numeric( $material ) && (int) $material > 0 ? (int) $material : null;
		$unit     = null;

		if ( null !== $item_id ) {
			$item = $this->items->find( $item_id );

			if ( null === $item ) {
				return new WP_Error( 'stocker_not_found', __( 'The requested record does not exist.', 'kishkin-stocker' ), array( 'status' => 404 ) );
			}

			$unit = $item->unit;
		}

		return $this->respond(
			function () use ( $from, $to, $days, $zone, $item_id, $unit ): WP_REST_Response {
				$bucket = $days <= 31 ? 'day' : ( $days <= 180 ? 'week' : 'month' );
				$utc    = new DateTimeZone( 'UTC' );
				$end    = $to->modify( '+1 day' );
				$slots  = $this->movements->movement_slots(
					$from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
					$end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
					$item_id
				);

				$buckets = array();

				for ( $start = $this->bucket_start( $from, $bucket ); $start < $end; $start = $this->next_bucket( $start, $bucket ) ) {
					$buckets[ $start->format( 'Y-m-d' ) ] = array(
						'in'        => Quantity::zero(),
						'out'       => Quantity::zero(),
						'in_count'  => 0,
						'out_count' => 0,
						'level'     => null,
					);
				}

				foreach ( $slots as $slot ) {
					$local = ( new DateTimeImmutable( '@' . ( $slot['slot'] * 900 ) ) )->setTimezone( $zone );
					$key   = $this->bucket_start( $local, $bucket )->format( 'Y-m-d' );

					if ( ! isset( $buckets[ $key ] ) ) {
						continue;
					}

					$buckets[ $key ]['in']         = $buckets[ $key ]['in']->add( $slot['in'] );
					$buckets[ $key ]['out']        = $buckets[ $key ]['out']->add( $slot['out'] );
					$buckets[ $key ]['in_count']  += $slot['in_count'];
					$buckets[ $key ]['out_count'] += $slot['out_count'];

					if ( null !== $slot['last_after'] ) {
						$buckets[ $key ]['level'] = $slot['last_after'];
					}
				}

				$opening = null === $item_id ? null : $this->movements->level_before( $item_id, $from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
				$level   = $opening;
				$out     = array();

				foreach ( $buckets as $start => $values ) {
					$row = array(
						'start'     => $start,
						'in'        => $values['in']->to_float(),
						'out'       => $values['out']->to_float(),
						'in_count'  => $values['in_count'],
						'out_count' => $values['out_count'],
					);

					if ( null !== $level ) {
						$level        = $values['level'] ?? $level;
						$row['level'] = $level->to_float();
					}

					$out[] = $row;
				}

				$data = array(
					'bucket'  => $bucket,
					'buckets' => $out,
				);

				if ( null !== $opening ) {
					$data['opening_level'] = $opening->to_float();
					$data['unit']          = $unit;
				}

				return new WP_REST_Response( $data, 200 );
			}
		);
	}

	/**
	 * Midnight of a `Y-m-d` day in a zone, or null when absent or not a real date.
	 *
	 * @param mixed        $value Raw parameter.
	 * @param DateTimeZone $zone  Site zone.
	 */
	private function parse_day( mixed $value, DateTimeZone $zone ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}

		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $zone );

		return false !== $day && $day->format( 'Y-m-d' ) === $value ? $day : null;
	}

	/**
	 * Local midnight that starts the bucket holding a moment: the day, the ISO week's Monday or the month's first.
	 *
	 * @param DateTimeImmutable $moment Moment in the site zone.
	 * @param string            $bucket `day`, `week` or `month`.
	 */
	private function bucket_start( DateTimeImmutable $moment, string $bucket ): DateTimeImmutable {
		$day = $moment->setTime( 0, 0 );

		if ( 'week' === $bucket ) {
			return $day->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' );
		}

		if ( 'month' === $bucket ) {
			return $day->modify( 'first day of this month' )->setTime( 0, 0 );
		}

		return $day;
	}

	/**
	 * Start of the bucket after one.
	 *
	 * @param DateTimeImmutable $start  Bucket start.
	 * @param string            $bucket `day`, `week` or `month`.
	 */
	private function next_bucket( DateTimeImmutable $start, string $bucket ): DateTimeImmutable {
		return match ( $bucket ) {
			'week'  => $start->modify( '+1 week' ),
			'month' => $start->modify( 'first day of next month' )->setTime( 0, 0 ),
			default => $start->modify( '+1 day' ),
		};
	}
}
