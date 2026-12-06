<?php
/**
 * Stocker - Low stock items email (HTML).
 *
 * Override by copying this file to yourtheme/woocommerce/emails/stocker-low-stock.php.
 *
 * @package Stocker
 *
 * @var string                                                                                             $email_heading
 * @var string                                                                                             $additional_content
 * @var list<array{name: string, sku: string, stock: string, threshold: string, state: string, url: string}> $rows
 * @var WC_Email                                                                                           $email
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<p><?php esc_html_e( 'These materials reached their low stock threshold or ran out:', 'kishkin-stocker' ); ?></p>

<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%;">
	<thead>
		<tr>
			<th class="td" scope="col"><?php esc_html_e( 'Material', 'kishkin-stocker' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'SKU', 'kishkin-stocker' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'In stock', 'kishkin-stocker' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'Low stock threshold', 'kishkin-stocker' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'State', 'kishkin-stocker' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $rows as $stocker_row ) : ?>
			<tr>
				<td class="td"><a href="<?php echo esc_url( $stocker_row['url'] ); ?>"><?php echo esc_html( $stocker_row['name'] ); ?></a></td>
				<td class="td"><?php echo esc_html( $stocker_row['sku'] ); ?></td>
				<td class="td"><?php echo esc_html( $stocker_row['stock'] ); ?></td>
				<td class="td"><?php echo esc_html( $stocker_row['threshold'] ); ?></td>
				<td class="td"><?php echo esc_html( $stocker_row['state'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
