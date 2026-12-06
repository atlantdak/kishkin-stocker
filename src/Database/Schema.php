<?php
/**
 * Stocker - Database schema.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Custom table definitions (InnoDB, per site).
 *
 * @since 1.0.0
 */
final class Schema {

	public const DB_VERSION = '5';

	public const ITEMS = 'items';

	public const REQUIREMENTS = 'requirements';

	public const ORDER_LINES = 'order_lines';

	public const MOVEMENTS = 'movements';

	public const HOLDS = 'holds';

	/**
	 * Constructor.
	 *
	 * @param wpdb $wpdb Database connection.
	 */
	public function __construct( private readonly wpdb $wpdb ) {
	}

	/**
	 * Full table name for a short name constant.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name One of the table constants.
	 */
	public function table( string $name ): string {
		return $this->wpdb->prefix . 'stocker_' . $name;
	}

	/**
	 * All full table names.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string>
	 */
	public function table_names(): array {
		return array_map(
			array( $this, 'table' ),
			array( self::ITEMS, self::REQUIREMENTS, self::ORDER_LINES, self::MOVEMENTS, self::HOLDS )
		);
	}

	/**
	 * Creates or updates tables with dbDelta.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Map of query to dbDelta's result message for it.
	 */
	public function create_tables(): array {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		return dbDelta( $this->sql() );
	}

	/**
	 * Drops all plugin tables.
	 *
	 * @since 1.0.0
	 */
	public function drop_tables(): void {
		foreach ( $this->table_names() as $table ) {
			$sql = $this->wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table );

			// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
			// format string, which this fixed literal never is, so the guard is unreachable at
			// runtime and exists solely to satisfy PHPStan's argument type check on query().
			if ( null !== $sql ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
				$this->wpdb->query( $sql );
			}
		}
	}

	/**
	 * CREATE TABLE statements in dbDelta format.
	 *
	 * @return list<string>
	 */
	private function sql(): array {
		$collate = $this->wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$this->table( self::ITEMS )} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
name varchar(200) NOT NULL,
sku varchar(100) DEFAULT NULL,
unit varchar(32) NOT NULL DEFAULT 'pcs',
stock decimal(19,4) NOT NULL DEFAULT 0.0000,
low_stock decimal(19,4) DEFAULT NULL,
status varchar(20) NOT NULL DEFAULT 'active',
notes text NOT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
product_id bigint(20) unsigned DEFAULT NULL,
opening_movement_id bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY sku (sku),
KEY status (status),
UNIQUE KEY product_id (product_id)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$this->table( self::REQUIREMENTS )} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
product_id bigint(20) unsigned NOT NULL,
item_id bigint(20) unsigned NOT NULL,
quantity decimal(19,4) NOT NULL,
position int(11) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY product_item (product_id,item_id),
KEY item_id (item_id)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$this->table( self::ORDER_LINES )} (
order_item_id bigint(20) unsigned NOT NULL,
item_id bigint(20) unsigned NOT NULL,
order_id bigint(20) unsigned NOT NULL,
per_unit decimal(19,4) NOT NULL,
consumed decimal(19,4) NOT NULL DEFAULT 0.0000,
kind varchar(10) NOT NULL DEFAULT 'material',
units decimal(19,4) NOT NULL DEFAULT 0.0000,
restocked decimal(19,4) NOT NULL DEFAULT 0.0000,
PRIMARY KEY  (order_item_id,item_id),
KEY order_id (order_id)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$this->table( self::MOVEMENTS )} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
item_id bigint(20) unsigned NOT NULL,
delta decimal(19,4) NOT NULL,
stock_after decimal(19,4) NOT NULL,
reason varchar(32) NOT NULL,
order_id bigint(20) unsigned DEFAULT NULL,
order_item_id bigint(20) unsigned DEFAULT NULL,
user_id bigint(20) unsigned DEFAULT NULL,
note varchar(255) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
batch_id char(36) DEFAULT NULL,
PRIMARY KEY  (id),
KEY item_id (item_id,id),
KEY order_id (order_id),
KEY created_at (created_at),
KEY batch_id (batch_id)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$this->table( self::HOLDS )} (
order_id bigint(20) unsigned NOT NULL,
item_id bigint(20) unsigned NOT NULL,
quantity decimal(19,4) NOT NULL,
expires_at datetime NOT NULL,
PRIMARY KEY  (order_id,item_id),
KEY item_expires (item_id,expires_at),
KEY expires_at (expires_at)
) ENGINE=InnoDB {$collate};",
		);
	}
}
