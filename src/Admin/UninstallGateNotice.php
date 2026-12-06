<?php
/**
 * Stocker - Uninstall data-deletion gate notice.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;
use Stocker\Database\Uninstaller;
use Stocker\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Warns on the Plugins screen, right where "Delete" is clicked, when both of Uninstaller's gates are
 * armed and deleting Stocker will therefore also erase its data (owner decision 2026-09-19, M5
 * plan 1.4). Silent whenever either gate is off, which is the default and the common case.
 *
 * @since 1.0.0
 */
final class UninstallGateNotice implements Registrable {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings, for the site's own delete-data toggle.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Hooks `plugin_row_meta`.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'plugin_row_meta', array( $this, 'filter_row_meta' ), 10, 2 );
	}

	/**
	 * Appends the warning to this plugin's own row on the Plugins screen when both gates are armed.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $plugin_meta Existing row meta.
	 * @param string $plugin_file Plugin file the row belongs to, relative to the plugins directory.
	 *
	 * @phpstan-param list<string> $plugin_meta
	 * @phpstan-return list<string>
	 */
	public function filter_row_meta( array $plugin_meta, string $plugin_file ): array {
		if ( plugin_basename( STOCKER_FILE ) !== $plugin_file || ! $this->armed() ) {
			return $plugin_meta;
		}

		$plugin_meta[] = '<strong>' . esc_html__( 'Deleting this plugin will also erase its stock data. This can’t be undone.', 'kishkin-stocker' ) . '</strong>';

		return $plugin_meta;
	}

	/**
	 * Whether both of Uninstaller's gates allow data deletion on this site: the wp-config.php
	 * constant (network-wide) and this site's own toggle; @see Uninstaller::data_deletion_allowed(),
	 * which this mirrors using ordinary get_option()/current_user_can()-style WordPress functions
	 * instead of Uninstaller's own standalone-safe $wpdb access, because this class only ever runs
	 * inside a fully booted WordPress admin request, never from uninstall.php itself.
	 */
	private function armed(): bool {
		if ( ! defined( Uninstaller::REMOVE_ALL_DATA_CONSTANT ) || true !== constant( Uninstaller::REMOVE_ALL_DATA_CONSTANT ) ) {
			return false;
		}

		return $this->settings->delete_data_on_uninstall();
	}
}
