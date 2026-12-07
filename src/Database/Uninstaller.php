<?php
/**
 * Stocker - Uninstaller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Removes Stocker's data when the plugin is deleted through wp-admin, double-gated so a
 * `manage_woocommerce` shop manager can never destroy stock data alone (owner decision 2026-09-19,
 * M5 plan 1.1; research: `docs/learnings/2026-09-19-uninstall-data-deletion-leaders.md`).
 *
 * Data is removed only when BOTH are true:
 * - the `STOCKER_REMOVE_ALL_DATA` constant is defined as `true` in `wp-config.php` (only a
 *   server administrator with file access can set it, mirroring WooCommerce's own
 *   `WC_REMOVE_ALL_DATA`, `uninstall.php:49`). This constant lives in `wp-config.php`, so it applies
 *   to the whole network at once — an external, site-independent permission (owner decision
 *   2026-09-19, M5 plan 1.2);
 * - the `stocker_delete_data` option (`Settings::DELETE_DATA`) is `yes`. On a network this
 *   toggle is read per site (see run()): a site where it is off is left untouched even though the
 *   wp-config.php constant is network-wide, which is exactly what stops a single subsite's toggle
 *   from wiping the whole network the moment `uninstall.php` runs once, as super admin, from
 *   whichever site triggered the deletion (Codex #1, M5 plan 1.2).
 *
 * Depends on nothing but $wpdb: no Container/ServiceProvider is booted, and no WooCommerce or
 * Action Scheduler function is called outside a `function_exists()` guard, so `uninstall.php`
 * (which WordPress runs without ever loading `kishkin-stocker.php` or WooCommerce) can drive this to
 * completion, and this class can be exercised directly in a plain PHPUnit unit test. The same care
 * extends to the multisite additions below: is_multisite()/get_sites()/switch_to_blog() are core
 * WordPress functions always available whenever uninstall.php genuinely runs (WordPress itself is
 * always fully loaded to reach this file), but `UninstallPhpTest` deliberately loads *no* WordPress
 * functions at all to prove the file survives with nothing but $wpdb — so is_multisite() is still
 * read through a `function_exists()` guard here, treating "undefined" the same as "not multisite".
 *
 * @since 1.0.0
 */
final class Uninstaller {

	/**
	 * The wp-config.php constant name of the destructive gate.
	 *
	 * @since 1.0.0
	 */
	public const REMOVE_ALL_DATA_CONSTANT = 'STOCKER_REMOVE_ALL_DATA';

	/**
	 * Option name of the UI toggle gate; @see \Stocker\Settings\Settings::DELETE_DATA.
	 */
	private const DELETE_DATA_OPTION = 'stocker_delete_data';

	/**
	 * Action Scheduler hooks this plugin schedules, group `stocker`; @see
	 * \Stocker\Plugin::deactivate().
	 *
	 * @var list<string>
	 */
	private const SCHEDULED_HOOKS = array(
		'stocker_cleanup_holds',
		'stocker_materialize_products',
		'stocker_materialize_items',
		'stocker_reconcile_order',
		'stocker_send_low_stock_email',
	);

	/**
	 * Plugin options, deleted only when both gates are set; @see
	 * \Stocker\Database\Installer::OPTION, \Stocker\Database\Installer::LOCK_OPTION,
	 * \Stocker\Database\Installer::RETRY_OPTION, \Stocker\Settings\Settings::DELETE_DATA,
	 * \Stocker\Checkout\HoldService::OPTION,
	 * \Stocker\Settings\BackorderPolicy::OPTION, \Stocker\Setup\SetupState::OPTION, \Stocker\Setup\ExampleData::OPTION, \Stocker\Setup\ExampleData::LOCK_OPTION and the
	 * activation redirect transient (`ActivationRedirect::TRANSIENT`, stored as two options). `woocommerce_stocker_low_stock_settings`
	 * is WooCommerce's own settings-API key for `LowStockEmail::ID` (`get_option_key()` returns
	 * `$plugin_id . $id . '_settings'`, `$plugin_id = 'woocommerce_'`); the literal is used instead
	 * of loading `LowStockEmail`, which extends `WC_Email` and would fatal without WooCommerce loaded.
	 * `Installer::LOCK_OPTION`/`Installer::RETRY_OPTION` are transient bookkeeping (a single-flight
	 * lock and a retry-backoff marker) that would otherwise survive a reinstall with a stale
	 * timestamp; both self-heal (an expired TTL/window is stolen/ignored) even if left behind, but
	 * removing them on opt-in uninstall keeps the inventory exhaustive rather than leaving an
	 * unexplained exception to the "every option this plugin writes is listed here" rule.
	 *
	 * @var list<string>
	 */
	private const OPTIONS = array(
		'stocker_db_version',
		'stocker_db_upgrade_lock',
		'stocker_db_upgrade_retry',
		'stocker_delete_data',
		'stocker_hold_stock',
		'stocker_backorder_policy',
		'stocker_setup',
		'stocker_example',
		'stocker_example_lock',
		'_transient_stocker_activation_redirect',
		'_transient_timeout_stocker_activation_redirect',
		'woocommerce_stocker_low_stock_settings',
	);

	/**
	 * Product meta keys, deleted only when both gates are set; @see
	 * \Stocker\Requirements\RequirementResolver::VARIATION_MODE_META, ::STOCK_MODE_META.
	 *
	 * @var list<string>
	 */
	private const PRODUCT_META_KEYS = array(
		'_stocker_variation_mode',
		'_stocker_stock_mode',
	);

	/**
	 * User meta keys, deleted only when both gates are set; @see \Stocker\Admin\AddonHints::META. User meta lives in
	 * the network-wide `usermeta` table, so on a network the first site whose gates are set removes it for all users.
	 *
	 * @var list<string>
	 */
	private const USER_META_KEYS = array(
		'stocker_dismissed_addon_hints',
	);

	/**
	 * Upper bound on how many network sites one run() call visits when it resolves the site list
	 * itself (is_multisite() with no explicit $site_prefixes override). uninstall.php has no
	 * progress UI and runs synchronously from the "delete plugin" wp-admin request, so an unbounded
	 * loop over an enormous network risks hitting PHP's execution-time limit mid-run. 200 sites is
	 * comfortably beyond any network size this plugin's small-business WooCommerce audience is
	 * expected to run (owner decision 2026-09-17: "малый бизнес", M5 plan owner decisions #1); a
	 * network larger than that gets its first 200 sites (get_sites()'s own order, lowest site ID
	 * first) processed and a warning naming exactly how many sites were left untouched — never a
	 * silent partial run, see run_over_network().
	 */
	private const SITE_LIMIT = 200;

	/**
	 * Constructor.
	 *
	 * @param wpdb $wpdb Database connection.
	 */
	public function __construct( private readonly wpdb $wpdb ) {
	}

	/**
	 * Unschedules this plugin's Action Scheduler actions, then removes data on every processed site
	 * whose own gates allow it.
	 *
	 * Outside a network, or when $site_prefixes is given, this always processes exactly the sites
	 * named — no is_multisite()/get_sites()/switch_to_blog() call happens at all, so an integration
	 * test can prove per-site isolation (a foreign-prefixed table is never touched when its prefix
	 * is left out of the list) without a real multisite install: it supplies the prefix list itself
	 * (owner decision 2026-09-19, M5 plan 1.2 — no multisite PHPUnit harness is built for this).
	 *
	 * On a real network, with no override, every site in get_sites() (bounded by SITE_LIMIT) is
	 * visited through switch_to_blog()/restore_current_blog() — restored even when a site's own
	 * processing throws, via try/finally, so one bad site can never leave $wpdb pointed at the
	 * wrong blog for the rest of the run.
	 *
	 * A failure on one site is reported and the loop continues with the next one: it never aborts
	 * the remaining sites, and never lets a partial run report itself as fully successful.
	 *
	 * @since 1.0.0
	 *
	 * @param array|null $site_prefixes Explicit $wpdb table-name prefixes to process, one per site,
	 *                                  bypassing network discovery. Null (the default) resolves to
	 *                                  the current site's own prefix outside a network, or to every
	 *                                  network site when is_multisite() is true.
	 *
	 * @phpstan-param list<string>|null $site_prefixes
	 *
	 * @return bool True when every processed site completed without throwing; false when at least
	 *              one site failed — a caller must never treat that as "nothing left to do".
	 */
	public function run( ?array $site_prefixes = null ): bool {
		if ( null !== $site_prefixes ) {
			return $this->run_over_prefixes( $site_prefixes );
		}

		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			$this->process_current_site( true );
			return true;
		}

		return $this->run_over_network();
	}

	/**
	 * Processes an explicit list of $wpdb table-name prefixes, one per site, without ever calling
	 * switch_to_blog(): each prefix is applied to $wpdb->prefix directly (restored once the whole
	 * list is done, in a finally block), which is enough because every query this class issues
	 * builds its table name from $wpdb->prefix at call time — the same mechanism switch_to_blog()
	 * itself uses (wpdb::set_blog_id()).
	 *
	 * Unschedule Action Scheduler's actions only for the prefix that matches the caller's own,
	 * already-active site: Action Scheduler has no prefix parameter of its own, it always acts on
	 * whichever site $wpdb is currently pointed at, so unscheduling "for" an unrelated prefix here
	 * (with no genuine switch_to_blog() in effect) would really just unschedule the caller's own
	 * actions a second time. run_over_network() below switches for real, so it does not have this
	 * restriction.
	 *
	 * @param array $prefixes Table-name prefixes to process.
	 *
	 * @phpstan-param list<string> $prefixes
	 */
	private function run_over_prefixes( array $prefixes ): bool {
		$original_prefix = $this->wpdb->prefix;
		$all_succeeded   = true;

		foreach ( $prefixes as $prefix ) {
			$this->wpdb->prefix = $prefix;

			try {
				$this->process_current_site( $prefix === $original_prefix );
			} catch ( Throwable $e ) {
				$all_succeeded = false;
				$this->report_site_failure( $prefix, $e );
			}
		}

		$this->wpdb->prefix = $original_prefix;

		return $all_succeeded;
	}

	/**
	 * Resolves and processes every site in the current network, bounded by SITE_LIMIT, switching to
	 * each one for real so both the Action Scheduler unschedule and the data-deletion queries run
	 * against that site's own tables.
	 */
	private function run_over_network(): bool {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => self::SITE_LIMIT + 1,
			)
		);

		if ( count( $site_ids ) > self::SITE_LIMIT ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					'Network has more than %1$d sites; only the first %2$d (get_sites() order) were processed by this uninstall run. The rest were left untouched.',
					self::SITE_LIMIT,
					self::SITE_LIMIT
				),
				E_USER_WARNING
			);
			$site_ids = array_slice( $site_ids, 0, self::SITE_LIMIT );
		}

		$all_succeeded = true;

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );

			try {
				$this->process_current_site( true );
			} catch ( Throwable $e ) {
				$all_succeeded = false;
				$this->report_site_failure( (string) $site_id, $e );
			} finally {
				restore_current_blog();
			}
		}

		return $all_succeeded;
	}

	/**
	 * Runs this class's full 1.1 behaviour (unschedule + gated deletion) against whichever site
	 * $wpdb->prefix currently points at.
	 *
	 * @param bool $unschedule_actions Whether to unschedule this plugin's Action Scheduler actions
	 *                                 for the currently active site; see run_over_prefixes().
	 */
	private function process_current_site( bool $unschedule_actions ): void {
		if ( $unschedule_actions ) {
			$this->unschedule_actions();
		}

		if ( $this->data_deletion_allowed() ) {
			$this->drop_tables();
			$this->delete_options();
			$this->delete_product_meta();
			$this->delete_user_meta();
		}
	}

	/**
	 * Reports one site's failure without stopping the rest of the run; see run().
	 *
	 * @param string    $site Identifies the site that failed: a table-name prefix or a blog ID.
	 * @param Throwable $e    The exception it threw.
	 */
	private function report_site_failure( string $site, Throwable $e ): void {
		wp_trigger_error(
			__METHOD__,
			sprintf(
				'Stocker uninstall failed for site "%1$s": %2$s (%3$s). Other sites are still processed; this run does not count as fully done.',
				$site,
				$e->getMessage(),
				get_class( $e )
			),
			E_USER_WARNING
		);
	}

	/**
	 * Cancels the plugin's own scheduled actions, independent of the data-deletion gate above: a
	 * deleted plugin should never leave jobs Action Scheduler still tries to fire into code that no
	 * longer runs. This runs even at the default (no opt-in) gate — accepted by negative test #1.
	 */
	private function unschedule_actions(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			// Action Scheduler unavailable (WooCommerce already removed/deactivated first): the five
			// scheduled actions are left as-is. Cleaning the {prefix}actionscheduler_* tables
			// directly with raw SQL for five rows is a bigger risk (another plugin's tables, an
			// undocumented schema) than leaving a handful of orphaned, never-firing actions behind —
			// decision recorded 2026-09-19 (M5 plan 1.1). Historical (completed/failed/canceled)
			// Action Scheduler rows and the `stocker` group row are out of scope either way.
			return;
		}

		foreach ( self::SCHEDULED_HOOKS as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Whether both gates allow removing data.
	 */
	private function data_deletion_allowed(): bool {
		if ( ! defined( self::REMOVE_ALL_DATA_CONSTANT ) || true !== constant( self::REMOVE_ALL_DATA_CONSTANT ) ) {
			return false;
		}

		return 'yes' === $this->option( self::DELETE_DATA_OPTION );
	}

	/**
	 * Reads a raw option value straight from the options table: this class runs standalone, with no
	 * guarantee `get_option()` (and its object cache) is available.
	 *
	 * @param string $name Option name.
	 */
	private function option( string $name ): ?string {
		$sql = $this->wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $this->wpdb->prefix . 'options', $name );

		if ( null === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$value = $this->wpdb->get_var( $sql );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Drops the plugin's five custom tables; @see Schema::table_names().
	 */
	private function drop_tables(): void {
		( new Schema( $this->wpdb ) )->drop_tables();
	}

	/**
	 * Deletes the plugin's own options, then forgets them in the object cache.
	 */
	private function delete_options(): void {
		$this->delete_rows( 'options', 'option_name', self::OPTIONS );
		$this->forget_cached_options( self::OPTIONS );
	}

	/**
	 * Deletes the plugin's own product meta, then forgets the affected products' meta in the object cache.
	 */
	private function delete_product_meta(): void {
		$post_ids = $this->product_ids_with_meta( self::PRODUCT_META_KEYS );

		$this->delete_rows( 'postmeta', 'meta_key', self::PRODUCT_META_KEYS );
		$this->forget_cached_post_meta( $post_ids );
	}

	/**
	 * Deletes the plugin's own user meta, then forgets the affected users' meta in the object cache.
	 */
	private function delete_user_meta(): void {
		$table        = $this->wpdb->usermeta;
		$placeholders = implode( ', ', array_fill( 0, count( self::USER_META_KEYS ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is one '%s' per key, filled by prepare() from the spread keys.
		$select = $this->wpdb->prepare( "SELECT DISTINCT user_id FROM %i WHERE meta_key IN ({$placeholders})", $table, ...self::USER_META_KEYS );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- As above.
		$delete = $this->wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ({$placeholders})", $table, ...self::USER_META_KEYS );

		if ( null === $select || null === $delete ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; uninstall reads the table directly.
		$user_ids = array_map( 'intval', (array) $this->wpdb->get_col( $select ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above.
		$this->wpdb->query( $delete );

		if ( function_exists( 'wp_cache_delete' ) ) {
			foreach ( $user_ids as $user_id ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
		}
	}

	/**
	 * Reads the IDs of every post that carries one of the given meta keys, before those rows are deleted.
	 *
	 * @param array $keys Meta keys.
	 *
	 * @phpstan-param list<string> $keys
	 *
	 * @return list<int>
	 */
	private function product_ids_with_meta( array $keys ): array {
		$placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a run-time-built string of one '%s' per entry in $keys, which the sniff cannot count statically; each is filled by wpdb::prepare() itself from the spread $keys below.
		$sql = $this->wpdb->prepare( "SELECT DISTINCT post_id FROM %i WHERE meta_key IN ({$placeholders})", $this->wpdb->prefix . 'postmeta', ...$keys );

		if ( null === $sql ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$ids = $this->wpdb->get_col( $sql );

		return array_map( 'intval', $ids );
	}

	/**
	 * Drops the object cache entries of options whose rows were deleted straight from the table, so a
	 * persistent cache cannot serve a stale value (a setup state, the example-data record) after a
	 * reinstall. Guarded: this class runs without WordPress's cache functions in unit tests.
	 *
	 * @param array $names Option names.
	 *
	 * @phpstan-param list<string> $names
	 */
	private function forget_cached_options( array $names ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Drops the cached meta of posts whose meta rows were deleted straight from the table, so a
	 * persistent cache cannot bring `_stocker_stock_mode` back after a reinstall.
	 *
	 * @param array $post_ids Post IDs.
	 *
	 * @phpstan-param list<int> $post_ids
	 */
	private function forget_cached_post_meta( array $post_ids ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		foreach ( $post_ids as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
	}

	/**
	 * Deletes every row of $wpdb->prefix . $table whose $column matches one of $values.
	 *
	 * @param string $table  Table suffix, appended to $wpdb->prefix (`options`, `postmeta`).
	 * @param string $column Column matched against $values; always one of this class's own literals,
	 *                       never external input, so interpolating it directly is safe (column names
	 *                       cannot be passed as wpdb::prepare() placeholder values).
	 * @param array  $values Exact values to delete.
	 *
	 * @phpstan-param literal-string $column
	 * @phpstan-param list<string> $values
	 */
	private function delete_rows( string $table, string $column, array $values ): void {
		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$table_name   = $this->wpdb->prefix . $table;

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is one of this method's own literals ('option_name', 'meta_key'), interpolated directly (column names cannot be prepare() placeholder values); $placeholders is a run-time-built string of one '%s' per entry in $values, which the sniff cannot count statically, and each of those %s is filled by wpdb::prepare() itself from the spread $values below.
		$sql = $this->wpdb->prepare( "DELETE FROM %i WHERE {$column} IN ({$placeholders})", $table_name, ...$values );

		if ( null !== $sql ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
			$this->wpdb->query( $sql );
		}
	}
}
