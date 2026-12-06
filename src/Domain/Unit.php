<?php
/**
 * Stocker - Unit catalog.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The built-in units of measure, their groups and conversion factors. A unit that is not in the catalog is a custom
 * label: free text, stored verbatim, never converted.
 *
 * Factors are powers of ten relative to the smallest unit of the group, so a conversion is a decimal-point shift on
 * a scaled integer and never touches a float.
 *
 * @since 1.0.0
 *
 * @phpstan-type UnitDefinition array{code: string, group: string, factor: int, aliases: list<string>}
 * @phpstan-type UnitPayload array{code: string, group: string, factor: int, label: string, aliases: list<string>}
 */
final class Unit {

	/**
	 * Code => group, factor to the group's smallest unit, and alternative spellings accepted on input
	 * (compared case-insensitively; a unit's own code is always accepted).
	 *
	 * `set` is a group of its own: it is not convertible with `pcs`.
	 */
	private const CATALOG = array(
		'pcs' => array(
			'group'   => 'count',
			'factor'  => 1,
			'aliases' => array( 'pc', 'piece', 'pieces', 'шт' ),
		),
		'set' => array(
			'group'   => 'set',
			'factor'  => 1,
			'aliases' => array(),
		),
		'g'   => array(
			'group'   => 'mass',
			'factor'  => 1,
			'aliases' => array( 'г', 'gr' ),
		),
		'kg'  => array(
			'group'   => 'mass',
			'factor'  => 1000,
			'aliases' => array( 'кг' ),
		),
		'ml'  => array(
			'group'   => 'volume',
			'factor'  => 1,
			'aliases' => array( 'мл' ),
		),
		'l'   => array(
			'group'   => 'volume',
			'factor'  => 1000,
			'aliases' => array( 'л', 'ltr' ),
		),
		'cm'  => array(
			'group'   => 'length',
			'factor'  => 1,
			'aliases' => array( 'см' ),
		),
		'm'   => array(
			'group'   => 'length',
			'factor'  => 100,
			'aliases' => array( 'м' ),
		),
	);

	/**
	 * Alias (lower case) => code, built on first use.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $lookup = null;

	/**
	 * The catalog without labels, in display order.
	 *
	 * @since 1.0.0
	 *
	 * @return list<UnitDefinition>
	 */
	public static function definitions(): array {
		$list = array();

		foreach ( self::CATALOG as $code => $definition ) {
			$list[] = array(
				'code'    => $code,
				'group'   => $definition['group'],
				'factor'  => $definition['factor'],
				'aliases' => $definition['aliases'],
			);
		}

		return $list;
	}

	/**
	 * The catalog with translated labels, as exported to JS in the boot payloads.
	 *
	 * @since 1.0.0
	 *
	 * @return list<UnitPayload>
	 */
	public static function payload(): array {
		$list = array();

		foreach ( self::definitions() as $definition ) {
			$list[] = array(
				'code'    => $definition['code'],
				'group'   => $definition['group'],
				'factor'  => $definition['factor'],
				'label'   => self::label( $definition['code'] ),
				'aliases' => $definition['aliases'],
			);
		}

		return $list;
	}

	/**
	 * Whether the code is a catalog unit (exact, canonical spelling).
	 *
	 * @since 1.0.0
	 *
	 * @param string $code Stored unit.
	 */
	public static function is_catalog( string $code ): bool {
		return isset( self::CATALOG[ $code ] );
	}

	/**
	 * Canonical spelling of a unit typed by a person or read from a file: trimmed, and a catalog code or alias
	 * (case-insensitive) becomes the catalog code. Anything else is returned trimmed and otherwise verbatim.
	 *
	 * @since 1.0.0
	 *
	 * @param string $input Raw unit.
	 */
	public static function normalize( string $input ): string {
		$unit = trim( $input );

		if ( '' === $unit ) {
			return $unit;
		}

		return self::lookup()[ mb_strtolower( $unit ) ] ?? $unit;
	}

	/**
	 * The group of a catalog unit, or null for a custom label.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code Stored unit.
	 */
	public static function group( string $code ): ?string {
		return self::CATALOG[ $code ]['group'] ?? null;
	}

	/**
	 * Factor of a catalog unit to the smallest unit of its group, or null for a custom label.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code Stored unit.
	 */
	public static function factor( string $code ): ?int {
		return self::CATALOG[ $code ]['factor'] ?? null;
	}

	/**
	 * Whether an amount typed in one unit can be converted to the other: both in the same catalog group, or the very
	 * same custom label.
	 *
	 * @since 1.0.0
	 *
	 * @param string $from Unit of the amount.
	 * @param string $to   Unit of the component.
	 */
	public static function compatible( string $from, string $to ): bool {
		if ( $from === $to ) {
			return true;
		}

		$group = self::group( $from );

		return null !== $group && self::group( $to ) === $group;
	}

	/**
	 * Translated display label of a unit; a custom label is returned as it is.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code Stored unit.
	 */
	public static function label( string $code ): string {
		return match ( $code ) {
			'pcs'   => _x( 'pcs', 'unit label', 'kishkin-stocker' ),
			'set'   => _x( 'set', 'unit label', 'kishkin-stocker' ),
			'g'     => _x( 'g', 'unit label', 'kishkin-stocker' ),
			'kg'    => _x( 'kg', 'unit label', 'kishkin-stocker' ),
			'ml'    => _x( 'ml', 'unit label', 'kishkin-stocker' ),
			'l'     => _x( 'l', 'unit label', 'kishkin-stocker' ),
			'cm'    => _x( 'cm', 'unit label', 'kishkin-stocker' ),
			'm'     => _x( 'm', 'unit label', 'kishkin-stocker' ),
			default => $code,
		};
	}

	/**
	 * Lower-case alias or code => code.
	 *
	 * @return array<string, string>
	 */
	private static function lookup(): array {
		if ( null === self::$lookup ) {
			$lookup = array();

			foreach ( self::CATALOG as $code => $definition ) {
				$lookup[ $code ] = $code;

				foreach ( $definition['aliases'] as $alias ) {
					$lookup[ mb_strtolower( $alias ) ] = $code;
				}
			}

			self::$lookup = $lookup;
		}

		return self::$lookup;
	}
}
