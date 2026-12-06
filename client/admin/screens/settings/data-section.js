/**
 * Settings → Data section card: the delete-on-uninstall toggle, double-gated by the `STOCKER_REMOVE_ALL_DATA`
 * wp-config.php constant and this per-site option (owner decision 2026-09-19; @see Stocker\Database\Uninstaller).
 * Only rendered for a user `boot.canDeleteData` allows. The status pill is grey while nothing would be deleted and
 * amber only when both halves are set (design v2 §2.1).
 */

/**
 * External dependencies
 */
import { Card, Pill } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default function DataSection( { draft, onChange, gate, disabled } ) {
	const id = useId();
	const constantActive = !! gate?.constant_active;
	const constantName = gate?.constant ?? 'STOCKER_REMOVE_ALL_DATA';

	const armed = constantActive && !! draft.delete_data_on_uninstall;
	let pill = (
		<Pill tone="grey">{ __( 'Not set (safe)', 'kishkin-stocker' ) }</Pill>
	);

	if ( armed ) {
		pill = (
			<Pill tone="amber">
				{ __(
					'Set: data is deleted with the plugin',
					'kishkin-stocker'
				) }
			</Pill>
		);
	} else if ( constantActive ) {
		pill = (
			<Pill tone="grey">
				{ __(
					'Constant set, box not ticked (safe)',
					'kishkin-stocker'
				) }
			</Pill>
		);
	}

	return (
		<Card
			className="ks-data"
			title={ __( 'Data', 'kishkin-stocker' ) }
			help={ __(
				'What happens to Stocker’s data when the plugin is deleted.',
				'kishkin-stocker'
			) }
		>
			<div className="ks-card__body ks-card__body--form ks-stack--form ks-stack">
				<p className="ks-data__lead">
					{ __(
						'Deactivating Stocker never deletes anything. By default, deleting the plugin keeps your data too, so you can reinstall later and carry on where you left off.',
						'kishkin-stocker'
					) }
				</p>
				<div className="ks-stack--compact ks-stack">
					<label htmlFor={ id } className="ks-data__check">
						<input
							id={ id }
							type="checkbox"
							checked={ !! draft.delete_data_on_uninstall }
							disabled={ disabled }
							onChange={ ( event ) =>
								onChange( {
									...draft,
									delete_data_on_uninstall:
										event.target.checked,
								} )
							}
						/>
						<span>
							{ __(
								'Delete all Stocker data when the plugin is deleted',
								'kishkin-stocker'
							) }
						</span>
					</label>
					<p className="description">
						{ __(
							'This removes materials, their recipes, the full stock history, holds by unpaid orders, order stock lines and Stocker’s own settings. WooCommerce’s own product stock numbers stay untouched. It can’t be undone.',
							'kishkin-stocker'
						) }
					</p>
				</div>
				<div className="ks-data__gate">
					<p>
						<strong>
							{ __(
								'A second safeguard is required.',
								'kishkin-stocker'
							) }
						</strong>{ ' ' }
						{ constantActive
							? __(
									'A server administrator has already added the matching line to wp-config.php, so the box above takes effect.',
									'kishkin-stocker'
								)
							: __(
									'Ticking the box alone won’t delete anything. A server administrator also has to add this line to wp-config.php:',
									'kishkin-stocker'
								) }
					</p>
					<p>
						<code className="ks-mono">{ `define( '${ constantName }', true );` }</code>
					</p>
					<p className="ks-data__status">
						{ __( 'Status:', 'kishkin-stocker' ) } { pill }
					</p>
				</div>
				<p className="ks-help">
					{ __(
						'On a multisite network, this setting only applies to this site.',
						'kishkin-stocker'
					) }
				</p>
			</div>
		</Card>
	);
}
