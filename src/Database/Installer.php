<?php
/**
 * Stocker - Schema installer.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Stocker\Integration\Logger;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Installs and upgrades the schema, tracking the version in an option.
 *
 * An upgrade runs through an explicit version -> step map (self::steps()) instead of blindly
 * recreating everything: each entry names the version it lands on and a step that carries an
 * already-existing database from the version below it up to that one. Steps run in ascending
 * order, each one idempotent, and the stored version only advances past a step once that step is
 * confirmed to have actually landed (tables_exist()) - a step that dies partway leaves the option
 * at the last version that did land, so the next call resumes instead of skipping ahead.
 *
 * A single-flight lock guards the whole run: a plain option row inserted with add_option(), which
 * is atomic even under concurrent requests because the options table has a UNIQUE KEY on
 * option_name - the database itself, not PHP, decides which of two simultaneous callers gets it.
 * The lock carries a TTL so a run that dies mid-step (PHP fatal, request timeout, killed worker)
 * cannot wedge the site on an old schema version forever.
 *
 * maybe_upgrade() runs on plugins_loaded, i.e. on every request, so a persistently *failing*
 * install()/upgrade() (as opposed to a merely crashed one, which the lock above handles) is bounded
 * the same way: a failed attempt opens a backoff window (RETRY_OPTION, RETRY_BACKOFF_TTL) during
 * which maybe_upgrade() returns false immediately, without calling dbDelta() at all, instead of
 * repeating the same failing schema operation on every single request - see retry_deferred().
 *
 * @since 1.0.0
 */
final class Installer {

	public const OPTION = 'stocker_db_version';

	/**
	 * Single-flight upgrade lock option name.
	 *
	 * @since 1.0.0
	 */
	public const LOCK_OPTION = 'stocker_db_upgrade_lock';

	/**
	 * Lock TTL in seconds. Generous on purpose: this only needs to bound a *crashed* run, not a
	 * healthy one. A future step may do real data work on a slow host, and 300s is comfortably
	 * past any request's max_execution_time on ordinary hosting, so a lock still held past it
	 * belongs to a run that is dead, not merely slow.
	 *
	 * @since 1.0.0
	 */
	public const LOCK_TTL = 300;

	/**
	 * Retry-backoff marker option name. maybe_upgrade() runs on plugins_loaded, i.e. on every
	 * request including storefront traffic, so a persistently failing install()/upgrade() (missing
	 * CREATE privilege, InnoDB disabled, …) must not re-run dbDelta() on every single one of them -
	 * that is a self-inflicted DoS, not a retry. This option holds the unix timestamp of the last
	 * failed attempt; see retry_deferred().
	 *
	 * @since 1.0.0
	 */
	public const RETRY_OPTION = 'stocker_db_upgrade_retry';

	/**
	 * How long maybe_upgrade() backs off after a failed install()/upgrade() before trying dbDelta()
	 * again. Deliberately reused from LOCK_TTL rather than a second, unexplained number: LOCK_TTL
	 * already encodes this codebase's answer to "how long is comfortably past a stuck request on
	 * ordinary hosting" for the exact same family of failure (a broken schema operation); the retry
	 * backoff is that same tolerance applied to spacing out repeated attempts instead of bounding a
	 * single stuck one. A site that gets fixed (privilege granted, InnoDB enabled) is never made to
	 * wait it out regardless - success clears RETRY_OPTION immediately, see record_attempt().
	 *
	 * @since 1.0.0
	 */
	public const RETRY_BACKOFF_TTL = self::LOCK_TTL;

	/**
	 * Constructor.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Schema $schema Schema.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly Schema $schema
	) {
	}

	/**
	 * Creates or updates tables and stores the schema version.
	 *
	 * The version is only recorded once every table actually exists afterwards, so a partial
	 * failure (missing CREATE privilege, InnoDB disabled, …) leaves the option untouched. Called
	 * directly (e.g. the activation hook), this always tries again; called through maybe_upgrade(),
	 * a failure opens a backoff window (see RETRY_OPTION) instead of retrying on every request.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when every table exists and the version was recorded.
	 */
	public function install(): bool {
		$this->schema->create_tables();

		if ( ! $this->tables_exist() ) {
			return false;
		}

		update_option( self::OPTION, Schema::DB_VERSION, true );
		$this->check_postmeta_engine();

		return true;
	}

	/**
	 * Installs a fresh site, or upgrades one whose stored version is behind Schema::DB_VERSION.
	 *
	 * A missing option (never installed) always goes through install(), which creates the full
	 * current schema directly - equivalent to running every step in the map from scratch. A stored
	 * version already at or past Schema::DB_VERSION (site restored from a newer backup, code rolled
	 * back) is left alone: comparison is monotonic, this never downgrades the option or re-runs
	 * steps. Only a stored version strictly behind Schema::DB_VERSION takes the single-flight lock
	 * and walks the step map.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when no upgrade was needed, or one was needed and completed; false when an
	 *              upgrade was needed but could not proceed (lock held elsewhere, backoff window
	 *              still open, or a step failed).
	 */
	public function maybe_upgrade(): bool {
		if ( $this->retry_deferred() ) {
			return false;
		}

		$stored = get_option( self::OPTION );

		if ( false === $stored ) {
			return $this->record_attempt( $this->install() );
		}

		$stored_version = (int) $stored;
		$target_version = (int) Schema::DB_VERSION;

		if ( $stored_version >= $target_version ) {
			return true;
		}

		if ( ! $this->acquire_lock() ) {
			return false;
		}

		try {
			return $this->record_attempt( $this->upgrade( $stored_version ) );
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Whether maybe_upgrade() is still inside the backoff window opened by a previous failed
	 * install()/upgrade() attempt (RETRY_OPTION, RETRY_BACKOFF_TTL). A site that has never failed
	 * (RETRY_OPTION absent, including every fresh install) is never deferred, so this never delays a
	 * clean site by even one request.
	 */
	private function retry_deferred(): bool {
		$failed_at = get_option( self::RETRY_OPTION );

		if ( false === $failed_at ) {
			return false;
		}

		return ( time() - (int) $failed_at ) < self::RETRY_BACKOFF_TTL;
	}

	/**
	 * Records the outcome of an install()/upgrade() attempt against the retry backoff.
	 *
	 * Success clears RETRY_OPTION immediately, so a site that gets fixed (privilege granted, InnoDB
	 * enabled) never has to wait out the rest of a window that no longer applies to it. Failure opens
	 * the window and reports the failure once via wp_trigger_error() - this method only runs when
	 * retry_deferred() just let the caller through, i.e. at most once per RETRY_BACKOFF_TTL, so this
	 * never spams the error log on every request the way the un-bounded retry did.
	 *
	 * @param bool $succeeded Whether the install()/upgrade() attempt just made left every table in
	 *                        place and its version recorded.
	 */
	private function record_attempt( bool $succeeded ): bool {
		if ( $succeeded ) {
			delete_option( self::RETRY_OPTION );

			return true;
		}

		update_option( self::RETRY_OPTION, (string) time(), false );

		wp_trigger_error(
			__METHOD__,
			sprintf(
				'Stocker could not create or update its database tables (a missing CREATE privilege, InnoDB disabled, or a similar server misconfiguration are the usual causes). It will not retry on every request for the next %d seconds; fix the underlying issue and the next attempt, once that wait is over, will pick it up.',
				self::RETRY_BACKOFF_TTL
			),
			E_USER_WARNING
		);

		return false;
	}

	/**
	 * Runs every step of self::steps() strictly after $from, in ascending version order. A step
	 * whose result fails tables_exist() stops the run immediately without recording that step's
	 * version, leaving the option at the last version that did land.
	 *
	 * @param int $from Stored version to upgrade from.
	 */
	private function upgrade( int $from ): bool {
		foreach ( $this->steps() as $version => $step ) {
			if ( $version <= $from ) {
				continue;
			}

			// A step that reports false (its column or key did not land, e.g. no ALTER privilege) stops the run like a
			// missing table does, so the version is not recorded and the step runs again after the retry backoff.
			if ( false === $step() || ! $this->tables_exist() ) {
				return false;
			}

			update_option( self::OPTION, (string) $version, true );

			$from = $version;
		}

		$this->check_postmeta_engine();

		return (int) Schema::DB_VERSION === $from;
	}

	/**
	 * Logs once when the postmeta table is not InnoDB: a composition save writes requirement lines and the
	 * variation mode meta in one transaction, which a non-transactional engine cannot roll back. Only runs while
	 * installing or upgrading, never per request.
	 */
	private function check_postmeta_engine(): void {
		$sql = $this->wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $this->wpdb->postmeta );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$status = $this->wpdb->get_row( $sql, ARRAY_A );

		if ( ! is_array( $status ) || ! isset( $status['Engine'] ) || ! is_string( $status['Engine'] ) || 0 === strcasecmp( 'InnoDB', $status['Engine'] ) ) {
			return;
		}

		Logger::error(
			'Composition lines and the variation mode are not atomic: the postmeta table does not use InnoDB',
			new DatabaseException( sprintf( 'Table %1$s uses the %2$s storage engine.', $this->wpdb->postmeta, $status['Engine'] ) )
		);
	}

	/**
	 * Version -> step map, sorted ascending regardless of write order. Each entry upgrades an
	 * existing database from the version immediately below its key up to that key. Every step must
	 * be idempotent - safe to re-run against a database it has already (fully or partially) applied
	 * to, since a crash can leave a step re-entered before its version is recorded.
	 *
	 * Versions are plain incrementing integers (Schema::DB_VERSION is never dotted), so keys are
	 * int - a numeric-string key ('3') would silently become the same int key at runtime anyway,
	 * which would otherwise fight the array<string, ...> type this map's own values want to declare.
	 *
	 * @return array<int, callable(): bool>
	 */
	private function steps(): array {
		$steps = array(
			3 => array( $this, 'migrate_to_3' ),
			4 => array( $this, 'migrate_to_4' ),
			5 => array( $this, 'migrate_to_5' ),
		);

		ksort( $steps );

		return $steps;
	}

	/**
	 * Step 2 -> 3. No structural or data change is due yet; this step exists to exercise the
	 * migration mechanism itself (map traversal, per-step idempotency, partial-failure handling)
	 * ahead of a real migration needing it. Re-running dbDelta is a safe, idempotent no-op against a
	 * schema that already matches it - it only ever adds or alters, never drops a table or a row.
	 */
	private function migrate_to_3(): bool {
		$this->schema->create_tables();

		return true;
	}

	/**
	 * Step 3 -> 4 (owner decision O11). Adds the `created_at` index to the movements table, which the
	 * time-window reads (consumption_by_item(), daily_activity()) filter on. dbDelta() only adds the
	 * missing key - it never touches rows - and is a no-op once the key exists, so the step is idempotent.
	 * Reverting O11 means removing the key from Schema::sql() and this step, and lowering DB_VERSION;
	 * a site already on version 4 keeps the (harmless) index.
	 */
	private function migrate_to_4(): bool {
		$this->schema->create_tables();

		return true;
	}

	/**
	 * Step 4 -> 5. Adds the nullable `batch_id` column and its index to the movements table: every movement of one
	 * production batch shares it, so History can list exactly that batch. dbDelta() only adds the missing column and
	 * key, leaving existing rows with NULL (movements recorded before this version belong to no batch), and is a no-op
	 * once both exist, so the step is idempotent. Reports false when the column is still missing afterwards (no ALTER
	 * privilege): every movement insert writes it, so the version must not be recorded without it.
	 */
	private function migrate_to_5(): bool {
		$this->schema->create_tables();

		$sql = $this->wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $this->schema->table( Schema::MOVEMENTS ), 'batch_id' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		return null !== $this->wpdb->get_row( $sql );
	}

	/**
	 * Acquires the single-flight upgrade lock, stealing it if the previous holder's TTL has
	 * expired. add_option() only succeeds for the first caller because option_name is a UNIQUE KEY
	 * in the options table, so the race between concurrent requests is resolved by the database.
	 */
	private function acquire_lock(): bool {
		$now = time();

		if ( add_option( self::LOCK_OPTION, (string) $now, '', false ) ) {
			return true;
		}

		$held_since = get_option( self::LOCK_OPTION );

		if ( false === $held_since || ( $now - (int) $held_since ) < self::LOCK_TTL ) {
			return false;
		}

		return update_option( self::LOCK_OPTION, (string) $now, false );
	}

	/**
	 * Releases the single-flight upgrade lock.
	 */
	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Whether every plugin table currently exists.
	 */
	private function tables_exist(): bool {
		foreach ( $this->schema->table_names() as $table ) {
			$sql = $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
			if ( $table !== $this->wpdb->get_var( $sql ) ) {
				return false;
			}
		}

		return true;
	}
}
