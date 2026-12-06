<?php
/**
 * Stocker - Low stock items email (plain text).
 *
 * Override by copying this file to yourtheme/woocommerce/emails/plain/stocker-low-stock.php.
 *
 * @package Stocker
 *
 * @var string                                                                                             $email_heading
 * @var string                                                                                             $additional_content
 * @var list<array{name: string, sku: string, stock: string, threshold: string, state: string, url: string}> $rows
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html__( 'These materials reached their low stock threshold or ran out:', 'kishkin-stocker' ) . "\n\n";

foreach ( $rows as $stocker_row ) {
	echo esc_html( $stocker_row['name'] . ( '' === $stocker_row['sku'] ? '' : ' (' . $stocker_row['sku'] . ')' ) . ' — ' . $stocker_row['state'] ) . "\n";
	/* translators: %s: current stock with unit. */
	echo esc_html( sprintf( __( 'In stock: %s', 'kishkin-stocker' ), $stocker_row['stock'] ) ) . "\n";
	/* translators: %s: low stock level with unit. */
	echo esc_html( sprintf( __( 'Low stock threshold: %s', 'kishkin-stocker' ), $stocker_row['threshold'] ) ) . "\n";
	// esc_url_raw(), not esc_url(): this is plain text, so the URL must not get HTML-entity-encoded ampersands.
	echo esc_url_raw( $stocker_row['url'] ) . "\n\n";
}

echo "----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
