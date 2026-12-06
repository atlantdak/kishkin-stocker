<?php
/**
 * Stocker - Copies one product's recipe onto other products.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use Closure;
use Stocker\Api;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Requirement;
use Stocker\Domain\ValidationException;
use WC_Product;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Copy recipe and Apply recipe: gives the target products the source product's lines, either replacing their own
 * (`replace`) or adding the components they lack (`add_missing`).
 *
 * The variation mode travels with the lines, the stock (counting) mode never does. A variation target takes the mode
 * of a variation source on `replace`; from a simple product or a variable parent it becomes `override` on `replace`
 * and, on `add_missing`, `extend` when it was `inherit` and gets lines. A dry run reads only and returns the same
 * diff the real run saves: both go through {@see LineMerge}, and the real run through {@see BatchSaver}, so the
 * fingerprint of every target is checked under its row lock as in a batch save.
 *
 * A dry run also returns the fingerprint of every target it would change and of the source. An apply that sends them
 * back saves only what the preview showed: a target whose composition differs from the previewed one, one the preview
 * did not list, and every target when the source changed, come back as `conflict` and stay as they are. An apply
 * without them plans from the compositions it reads itself.
 *
 * @phpstan-type Snapshot array{lines: list<array{item_id: int, quantity: string}>, variation_mode: string|null}
 * @phpstan-type Change array{product_id: int, name: string, before: Snapshot, after: Snapshot}
 * @phpstan-type Failure array{product_id: int, status: string, errors?: array<string, string>, message?: string}
 * @phpstan-type Outcome array{changed: list<Change>, unchanged: int, failed: list<Failure>, fingerprints: array<int, string>, source_fingerprint: string}
 *
 * @since 1.1.0
 */
final class RecipeCopier {

	public const REPLACE     = 'replace';
	public const ADD_MISSING = 'add_missing';

	/**
	 * Most targets one call takes.
	 */
	public const MAX_TARGETS = 500;

	/**
	 * Constructor.
	 *
	 * @param Closure    $core  Returns the core's API; called only when a copy is planned.
	 * @param LineMerge  $merge Applies the changes to a target's lines.
	 * @param BatchSaver $saver Saves the planned rows.
	 * @phpstan-param Closure(): Api $core
	 */
	public function __construct(
		private readonly Closure $core,
		private readonly LineMerge $merge,
		private readonly BatchSaver $saver
	) {
	}

	/**
	 * Plans the copy and, unless it is a dry run, saves it.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $source_id  Product, variable parent or variation to copy from.
	 * @param array  $target_ids Products to copy to; the source itself is skipped.
	 * @param string $mode      `replace` or `add_missing`.
	 * @param bool   $dry_run    Whether to only report the diff.
	 * @param array  $previewed Fingerprint by target ID the dry run returned; null plans from the stored state.
	 * @param string $source_fingerprint The source's fingerprint the dry run returned; empty skips the check.
	 * @return array
	 *
	 * @phpstan-param list<int> $target_ids
	 * @phpstan-param array<int, string>|null $previewed
	 * @phpstan-return Outcome
	 *
	 * @throws ValidationException With `mode` or `target_ids` error codes.
	 * @throws NotFoundException   When the source does not exist or cannot hold a recipe.
	 */
	public function copy( int $source_id, array $target_ids, string $mode, bool $dry_run, ?array $previewed = null, string $source_fingerprint = '' ): array {
		if ( ! in_array( $mode, array( self::REPLACE, self::ADD_MISSING ), true ) ) {
			throw new ValidationException( array( 'mode' => 'invalid' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		$targets = array_values( array_unique( array_filter( $target_ids, static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $targets ) {
			throw new ValidationException( array( 'target_ids' => 'invalid' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		if ( count( $targets ) > self::MAX_TARGETS ) {
			throw new ValidationException( array( 'target_ids' => 'too_many' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A map of field => error code; never printed.
		}

		$source = wc_get_product( $source_id );

		if ( ! BatchSaver::supported( $source ) ) {
			throw new NotFoundException( 'Unknown source product.' );
		}

		// The source is read apart from the targets: its ID must not count against the core's 500-ID batch limit.
		$api          = ( $this->core )();
		$stored       = $api->stored_lines( $targets );
		$fingerprints = $api->composition_fingerprints( $targets );
		$source_now   = $api->composition_fingerprints( array( $source_id ) )[ $source_id ] ?? '';
		$source_moved = ! $dry_run && '' !== $source_fingerprint && $source_now !== $source_fingerprint;
		$source_lines = $api->stored_lines( array( $source_id ) )[ $source_id ] ?? array();
		$source_mode  = $source instanceof WC_Product_Variation ? $api->variation_mode( $source ) : null;

		$plan      = array();
		$changed   = array();
		$failed    = array();
		$unchanged = 0;

		foreach ( $targets as $target_id ) {
			if ( $target_id === $source_id ) {
				++$unchanged;
				continue;
			}

			$target = wc_get_product( $target_id );

			if ( ! BatchSaver::supported( $target ) ) {
				$failed[] = array(
					'product_id' => $target_id,
					'status'     => BatchSaver::NOT_FOUND,
					'errors'     => array( 'product_id' => 'not_found' ),
				);
				continue;
			}

			$current      = $stored[ $target_id ] ?? array();
			$current_mode = $target instanceof WC_Product_Variation ? $api->variation_mode( $target ) : null;
			$changes      = $this->changes( $current, $source_lines, $mode );
			$next_mode    = $this->next_mode( $current_mode, $source_mode, $mode, array() !== $changes );
			$after        = $this->merge->merge( $current, $changes );

			if ( self::signature( $current ) === self::signature( $after ) && $current_mode === $next_mode ) {
				++$unchanged;
				continue;
			}

			$expected = $dry_run || null === $previewed ? ( $fingerprints[ $target_id ] ?? '' ) : ( $previewed[ $target_id ] ?? null );

			if ( $source_moved || null === $expected ) {
				$failed[] = BatchSaver::conflict( $target_id );
				continue;
			}

			$plan[ $target_id ] = array(
				'product_id'     => $target_id,
				'fingerprint'    => $expected,
				'changes'        => $changes,
				'variation_mode' => $current_mode === $next_mode ? null : $next_mode,
			);

			$changed[ $target_id ] = array(
				'product_id' => $target_id,
				'name'       => $target->get_name(),
				'before'     => self::snapshot( $current, $current_mode ),
				'after'      => self::snapshot( $after, $next_mode ),
			);
		}//end foreach

		if ( ! $dry_run && array() !== $plan ) {
			foreach ( $this->saver->save( array_values( $plan ) ) as $result ) {
				if ( BatchSaver::SAVED === $result['status'] ) {
					continue;
				}

				unset( $changed[ $result['product_id'] ] );
				$failed[] = $result;
			}
		}

		$shown = array();

		foreach ( $changed as $target_id => $change ) {
			$shown[ $target_id ] = $fingerprints[ $target_id ] ?? '';
		}

		return array(
			'changed'            => array_values( $changed ),
			'unchanged'          => $unchanged,
			'failed'             => $failed,
			'fingerprints'       => $shown,
			'source_fingerprint' => $source_now,
		);
	}

	/**
	 * The cell changes that turn the target's lines into the result of the copy.
	 *
	 * @param array  $current Target's own lines.
	 * @param array  $source  Source's own lines.
	 * @param string $mode    `replace` or `add_missing`.
	 * @return array<int|string, string|null>
	 *
	 * @phpstan-param list<Requirement> $current
	 * @phpstan-param list<Requirement> $source
	 */
	private function changes( array $current, array $source, string $mode ): array {
		$have    = array();
		$changes = array();

		foreach ( $current as $line ) {
			$have[ $line->item_id ] = true;
		}

		if ( self::REPLACE === $mode ) {
			$keep = array();

			foreach ( $source as $line ) {
				$keep[ $line->item_id ] = true;
			}

			foreach ( $current as $line ) {
				if ( ! isset( $keep[ $line->item_id ] ) ) {
					$changes[ (string) $line->item_id ] = null;
				}
			}
		}

		foreach ( $source as $line ) {
			if ( self::REPLACE === $mode || ! isset( $have[ $line->item_id ] ) ) {
				$changes[ (string) $line->item_id ] = $line->quantity->to_string();
			}
		}

		return $changes;
	}

	/**
	 * The variation mode the target ends up with; null for a target that is not a variation.
	 *
	 * @param string|null $current_mode Target's mode now.
	 * @param string|null $source_mode  Source's mode when it is a variation.
	 * @param string      $mode         `replace` or `add_missing`.
	 * @param bool        $has_changes  Whether lines change.
	 */
	private function next_mode( ?string $current_mode, ?string $source_mode, string $mode, bool $has_changes ): ?string {
		if ( null === $current_mode ) {
			return null;
		}

		if ( self::REPLACE === $mode ) {
			return $source_mode ?? 'override';
		}

		return 'inherit' === $current_mode && $has_changes ? 'extend' : $current_mode;
	}

	/**
	 * The lines as a comparable string.
	 *
	 * @param array $lines Lines.
	 *
	 * @phpstan-param list<Requirement> $lines
	 */
	private static function signature( array $lines ): string {
		return implode( '|', array_map( static fn ( Requirement $line ): string => $line->item_id . ':' . $line->quantity->to_string(), $lines ) );
	}

	/**
	 * A recipe as the response shows it.
	 *
	 * @param array       $lines Lines.
	 * @param string|null $mode  Variation mode.
	 *
	 * @phpstan-param list<Requirement> $lines
	 * @phpstan-return Snapshot
	 */
	private static function snapshot( array $lines, ?string $mode ): array {
		return array(
			'lines'          => array_map(
				static fn ( Requirement $line ): array => array(
					'item_id'  => $line->item_id,
					'quantity' => $line->quantity->to_string(),
				),
				$lines
			),
			'variation_mode' => $mode,
		);
	}
}
