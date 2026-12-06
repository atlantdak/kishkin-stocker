<?php
/**
 * Stocker - Validation exception.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries field-level validation error codes.
 *
 * @api
 *
 * @since 1.0.0
 */
final class ValidationException extends InvalidArgumentException {

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $errors Field name => error code.
	 */
	public function __construct( private readonly array $errors ) {
		parent::__construct( 'Validation failed.' );
	}

	/**
	 * Field name => error code.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}
}
