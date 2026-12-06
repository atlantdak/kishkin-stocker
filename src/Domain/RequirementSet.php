<?php
/**
 * Stocker - Requirement set.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable, additive collection of requirements keyed by stock item ID.
 *
 * @api
 *
 * @since 1.0.0
 */
final class RequirementSet {

	/**
	 * Constructor.
	 *
	 * @param array<int, Requirement> $requirements Keyed by item ID, sorted ascending.
	 */
	private function __construct( private readonly array $requirements ) {
	}

	/**
	 * Empty set.
	 *
	 * @since 1.0.0
	 */
	public static function empty(): self {
		return new self( array() );
	}

	/**
	 * Copy with the requirement added; quantities for the same item are summed.
	 *
	 * @since 1.0.0
	 *
	 * @param Requirement $requirement Requirement.
	 */
	public function with( Requirement $requirement ): self {
		$requirements = $this->requirements;
		$existing     = $requirements[ $requirement->item_id ] ?? null;

		$requirements[ $requirement->item_id ] = null === $existing
			? $requirement
			: new Requirement( $requirement->item_id, $existing->quantity->add( $requirement->quantity ) );

		ksort( $requirements );

		return new self( $requirements );
	}

	/**
	 * Union of both sets, additive.
	 *
	 * @since 1.0.0
	 *
	 * @param RequirementSet $other Other set.
	 */
	public function merge( RequirementSet $other ): self {
		$merged = $this;

		foreach ( $other->requirements as $requirement ) {
			$merged = $merged->with( $requirement );
		}

		return $merged;
	}

	/**
	 * Whether the set has no requirements.
	 *
	 * @since 1.0.0
	 */
	public function is_empty(): bool {
		return array() === $this->requirements;
	}

	/**
	 * Requirements keyed by item ID, ascending.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, Requirement>
	 */
	public function all(): array {
		return $this->requirements;
	}

	/**
	 * Item IDs, ascending.
	 *
	 * @since 1.0.0
	 *
	 * @return list<int>
	 */
	public function item_ids(): array {
		return array_keys( $this->requirements );
	}

	/**
	 * Quantity of each item consumed by the given number of product units.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity $units Product units.
	 * @return array<int, Quantity> Keyed by item ID.
	 */
	public function consumption( Quantity $units ): array {
		$result = array();

		foreach ( $this->requirements as $item_id => $requirement ) {
			$result[ $item_id ] = $requirement->quantity->multiply( $units );
		}

		return $result;
	}
}
