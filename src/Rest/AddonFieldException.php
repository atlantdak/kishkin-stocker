<?php
/**
 * Stocker - A REST additional field rejected a write.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use RuntimeException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown inside the transaction of an items write when an add-on `update_callback` returns a `WP_Error`
 * (or throws), so Stocker's own write rolls back with it. `RestController::respond()` maps it back to the error.
 *
 * @internal
 */
final class AddonFieldException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param WP_Error $error Error the add-on returned.
	 */
	public function __construct( private readonly WP_Error $error ) {
		parent::__construct( 'A REST additional field rejected the write.' );
	}

	/**
	 * The add-on's error.
	 */
	public function error(): WP_Error {
		return $this->error;
	}
}
