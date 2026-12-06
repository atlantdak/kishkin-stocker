<?php
/**
 * Stocker - Uninstall.
 *
 * Removes plugin data when a site administrator permanently deletes Stocker through
 * wp-admin's Plugins screen, double-gated by Uninstaller::data_deletion_allowed() (owner decision
 * 2026-09-19, M5 plan 1.1). WordPress runs this file standalone, without loading
 * `kishkin-stocker.php` or WooCommerce first, so it must not depend on either: only the guard below,
 * the autoloader and the call to Uninstaller.
 *
 * @package Stocker
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Autoloader.php';

\Stocker\Autoloader::register( 'Stocker\\', __DIR__ . '/src' );

global $wpdb;

( new \Stocker\Database\Uninstaller( $wpdb ) )->run();
