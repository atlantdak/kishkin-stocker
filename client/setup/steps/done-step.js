/**
 * Step 4 (UX §6): "You are set", three links and the low stock email's status (its recipient and switch live in
 * WooCommerce, so this links there).
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

export default function DoneStep( { boot } ) {
	const { urls, lowStock } = boot;

	return (
		<div className="ks-wizard__step">
			<h2>{ __( 'You are set', 'kishkin-stocker' ) }</h2>
			<p>
				{ __(
					'Place a test order to see the stock move. Every change is written to Stock history.',
					'kishkin-stocker'
				) }
			</p>
			<ul className="ks-wizard__links">
				<li>
					<a href={ urls.components }>
						{ __( 'Add more materials', 'kishkin-stocker' ) }
					</a>
				</li>
				<li>
					<a href={ urls.products }>
						{ __( 'Set up variations', 'kishkin-stocker' ) }
					</a>
				</li>
				<li>
					<a href={ urls.movements }>
						{ __( 'See stock history', 'kishkin-stocker' ) }
					</a>
				</li>
			</ul>
			<p className="description">
				{ lowStock?.enabled && lowStock?.recipient
					? sprintf(
							/* translators: %s: email address. */
							__(
								'The low stock email goes to %s.',
								'kishkin-stocker'
							),
							lowStock.recipient
						)
					: __(
							'The low stock email is off.',
							'kishkin-stocker'
						) }{ ' ' }
				<a href={ lowStock?.settings_url }>
					{ __( 'Change it in WooCommerce', 'kishkin-stocker' ) }
				</a>
			</p>
		</div>
	);
}
