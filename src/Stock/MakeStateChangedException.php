<?php
/**
 * Stocker - The stock a batch would use changed since it was previewed.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Make units refused: the recipe, the stock or status of a component or of the ready units item, or the stock held for
 * unpaid orders no longer match the state token the caller read ({@see ProductStockService::make_token()}).
 *
 * @since 1.3.0
 */
final class MakeStateChangedException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $token The current state token.
	 */
	public function __construct( private readonly string $token ) {
		parent::__construct( 'The stock a batch would use changed since it was read.' );
	}

	/**
	 * The current state token.
	 *
	 * @since 1.3.0
	 */
	public function token(): string {
		return $this->token;
	}
}
