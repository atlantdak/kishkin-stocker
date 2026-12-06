/**
 * Settings → Settings tab (design v2 §2.1): section cards for Stock counting, Email alerts (a read-only summary of the
 * WooCommerce email that sends them) and, for a user allowed to, Data.
 */

/**
 * External dependencies
 */
import { Card } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { RadioControl } from '@wordpress/components';
import { createInterpolateElement, useId } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import DataSection from './data-section';
import { settingsFieldMessage } from './settings-form';

function holdTime( minutes ) {
	return minutes > 0
		? sprintf(
				/* translators: %d: minutes. */
				_n( '%d minute', '%d minutes', minutes, 'kishkin-stocker' ),
				minutes
			)
		: __( 'WooCommerce doesn’t hold stock', 'kishkin-stocker' );
}

function StockCounting( { draft, errors, onChange, disabled, wc } ) {
	const holdId = useId();
	const example =
		'strict' === draft.backorder_policy
			? __(
					'Example: an apron uses 1.5 m of linen and 1 m is left. The apron shows as out of stock until you add linen, even if the product allows backorders.',
					'kishkin-stocker'
				)
			: __(
					'Example: an apron uses 1.5 m of linen and 1 m is left. Customers can still order the apron on backorder, and linen stock goes below zero.',
					'kishkin-stocker'
				);

	return (
		<Card
			title={ __( 'Stock counting', 'kishkin-stocker' ) }
			help={ __(
				'How products that use materials are counted and sold.',
				'kishkin-stocker'
			) }
		>
			<div className="ks-card__body--form ks-stack ks-stack--form ks-settings-section">
				<fieldset className="ks-settings-field ks-stack ks-stack--compact">
					<legend className="ks-settings-label">
						{ __( 'When materials run out', 'kishkin-stocker' ) }
					</legend>
					<RadioControl
						hideLabelFromVision
						label={ __(
							'When materials run out',
							'kishkin-stocker'
						) }
						className="ks-settings-radios"
						selected={ draft.backorder_policy }
						options={ [
							{
								value: 'soft',
								label: __(
									'Keep taking backorders (default)',
									'kishkin-stocker'
								),
							},
							{
								value: 'strict',
								label: __(
									'Stop selling when materials run out',
									'kishkin-stocker'
								),
							},
						] }
						onChange={ ( value ) =>
							onChange( { ...draft, backorder_policy: value } )
						}
						disabled={ disabled }
					/>
					{ errors.backorder_policy ? (
						<p className="ks-field-error" role="alert">
							{ settingsFieldMessage() }
						</p>
					) : (
						<p className="ks-settings-example" aria-live="polite">
							{ example }
						</p>
					) }
				</fieldset>
				<div className="ks-settings-field ks-stack ks-stack--compact">
					<span className="ks-settings-label">
						{ __( 'Held by unpaid orders', 'kishkin-stocker' ) }
					</span>
					<label htmlFor={ holdId } className="ks-settings-check">
						<input
							id={ holdId }
							type="checkbox"
							checked={ draft.hold_stock }
							disabled={ disabled }
							onChange={ ( event ) =>
								onChange( {
									...draft,
									hold_stock: event.target.checked,
								} )
							}
						/>
						<span>
							{ __(
								'Hold materials while a customer pays (recommended)',
								'kishkin-stocker'
							) }
						</span>
					</label>
					<p className="ks-help">
						{ createInterpolateElement(
							sprintf(
								/* translators: %s: hold time, for example "60 minutes". */
								__(
									'Hold time: %s. It follows WooCommerce: change it in <a>WooCommerce › Settings › Products › Inventory</a>. Held amounts show as “Held by unpaid orders” on each material.',
									'kishkin-stocker'
								),
								holdTime( wc.holdStockMinutes )
							),
							{
								a: (
									// eslint-disable-next-line jsx-a11y/anchor-has-content
									<a href={ wc.inventorySettingsUrl } />
								),
							}
						) }
					</p>
				</div>
			</div>
		</Card>
	);
}

function EmailRow( { title, help, state, url } ) {
	return (
		<li className="ks-email-row">
			<div className="ks-email-row__text">
				<strong>{ title }</strong>
				<span className="ks-help">{ help }</span>
			</div>
			<span className="ks-email-row__state">{ state }</span>
			{ url && (
				<a
					className="ks-email-row__link"
					href={ url }
					aria-label={ sprintf(
						/* translators: %s: alert name, for example "Low stock materials". */
						__( 'Manage %s in WooCommerce', 'kishkin-stocker' ),
						title
					) }
				>
					{ __( 'Manage in WooCommerce', 'kishkin-stocker' ) }
				</a>
			) }
		</li>
	);
}

/**
 * Read-only summary of the WooCommerce email that sends material alerts: its state and recipient come from the email
 * object (`is_enabled()`, `get_recipient()`), and the link opens its exact WooCommerce › Emails section.
 *
 * @param {Object} props
 * @param {Object} props.status `low_stock_email` from the settings record.
 */
function EmailAlerts( { status } ) {
	let state = __( 'Disabled', 'kishkin-stocker' );

	if ( status?.enabled ) {
		state = status.recipient
			? sprintf(
					/* translators: %s: email address(es). */
					__( 'Enabled · to %s', 'kishkin-stocker' ),
					status.recipient
				)
			: __( 'Enabled · no valid email address', 'kishkin-stocker' );
	}

	return (
		<Card
			title={ __( 'Email alerts', 'kishkin-stocker' ) }
			help={ __(
				'One WooCommerce email, Low stock materials, sends both notifications below. It has a single on/off switch, so they are enabled or disabled together.',
				'kishkin-stocker'
			) }
		>
			<div className="ks-card__body--form ks-stack ks-stack--form">
				<ul className="ks-email-rows">
					<EmailRow
						title={ __( 'Low stock materials', 'kishkin-stocker' ) }
						help={ __(
							'Sent when a material falls to its Low stock threshold. One message lists every material that runs low at the same time.',
							'kishkin-stocker'
						) }
						state={ state }
						url={ status?.settings_url }
					/>
					<EmailRow
						title={ __(
							'Out of stock materials',
							'kishkin-stocker'
						) }
						help={ __(
							'Sent by the same email when a material reaches zero, listed as Out of stock. It has no switch of its own: it follows Low stock materials.',
							'kishkin-stocker'
						) }
						state={ state }
						url={ status?.settings_url }
					/>
				</ul>
				<p className="ks-help">
					{ __(
						'When a material counts as low is set on each material (Low stock threshold), not here.',
						'kishkin-stocker'
					) }
				</p>
			</div>
		</Card>
	);
}

export default function SettingsTab( {
	draft,
	errors,
	onChange,
	disabled,
	wc,
	emailStatus,
	gate,
	canDeleteData,
} ) {
	return (
		<div className="ks-stack ks-settings">
			<StockCounting
				draft={ draft }
				errors={ errors }
				onChange={ onChange }
				disabled={ disabled }
				wc={ wc }
			/>
			<EmailAlerts status={ emailStatus } />
			{ canDeleteData && (
				<DataSection
					draft={ draft }
					onChange={ onChange }
					gate={ gate }
					disabled={ disabled }
				/>
			) }
		</div>
	);
}
