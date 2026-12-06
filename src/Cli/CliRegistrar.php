<?php
/**
 * Stocker - WP-CLI command registration.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Cli;

use Stocker\Contracts\Registrable;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wp stocker` when WP-CLI is running.
 *
 * @since 1.0.0
 */
final class CliRegistrar implements Registrable {

	/**
	 * Constructor.
	 *
	 * @param CliCommand $command Command object.
	 */
	public function __construct( private readonly CliCommand $command ) {
	}

	/**
	 * Adds the command.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) ) {
			return;
		}

		WP_CLI::add_command( 'stocker', $this->command );
	}
}
