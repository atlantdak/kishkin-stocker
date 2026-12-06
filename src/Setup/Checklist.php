<?php
/**
 * Stocker - Overview setup checklist.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Setup;

defined( 'ABSPATH' ) || exit;

/**
 * The four steps of the Overview "Setup" block (R18), each true when real data shows it is done: components exist,
 * a product has a recipe, a product counts its stock, and stock has moved (an order, a receipt or an adjustment).
 * Computed from data, never from the wizard's state.
 *
 * @since 1.1.0
 */
final class Checklist {

	/**
	 * Builds the checklist.
	 *
	 * @since 1.1.0
	 *
	 * @param int  $components Active components that are materials.
	 * @param int  $recipes    Products that have a recipe.
	 * @param int  $counting   Products that count their stock.
	 * @param bool $activity   Whether stock moved beyond the opening stock.
	 * @return array{components: bool, recipe: bool, counting: bool, activity: bool, done: bool}
	 */
	public static function build( int $components, int $recipes, int $counting, bool $activity ): array {
		$steps = array(
			'components' => $components > 0,
			'recipe'     => $recipes > 0,
			'counting'   => $counting > 0,
			'activity'   => $activity,
		);

		return $steps + array( 'done' => ! in_array( false, $steps, true ) );
	}
}
