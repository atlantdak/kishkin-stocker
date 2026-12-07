/**
 * The details panel of one add-on: what it adds, what stays free in Stocker, the proof box and the same action as its
 * card. Opened by `?details=<slug>`, so the add-on hints can link straight to it.
 */

/**
 * WordPress dependencies
 */
import { Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { CardState, DemoActions, Price } from './addon-card';
import { cardView } from './card-view';
import { ActionButton, ExternalAnchor } from './parts';

export default function AddonDetails( {
	addon,
	context,
	busy = '',
	locked = false,
	onActivate,
	onClose,
} ) {
	const view = cardView( addon, context );

	return (
		<Modal
			className="ks-ao-details"
			overlayClassName="ks-ao-details-overlay"
			title={ addon.tagline }
			onRequestClose={ onClose }
			headerActions={
				<span className="ks-ao-tile ks-ao-tile--sm">
					{ addon.icon && (
						<img src={ addon.icon } alt="" width="48" height="48" />
					) }
				</span>
			}
		>
			<div className="ks-ao-details__body">
				<div className="ks-ao-details__cols">
					<div>
						<h3>{ __( 'What it adds', 'kishkin-stocker' ) }</h3>
						<ul className="ks-ao-checks">
							{ addon.adds.map( ( line ) => (
								<li key={ line }>{ line }</li>
							) ) }
						</ul>
					</div>
					<div>
						<h3>
							{ __( 'Stays free in Stocker', 'kishkin-stocker' ) }
						</h3>
						<ul className="ks-ao-checks is-free">
							{ addon.free.map( ( line ) => (
								<li key={ line }>{ line }</li>
							) ) }
						</ul>
					</div>
				</div>
				{ addon.proof?.num && (
					<div className="ks-ao-pays">
						<span className="ks-ao-pays__num">
							{ addon.proof.num }
						</span>
						<span className="ks-ao-pays__text">
							{ addon.proof.text }
						</span>
					</div>
				) }
				<p className="ks-ao-details__media">
					{ addon.links?.demo && (
						<ExternalAnchor href={ addon.links.demo }>
							{ __( 'Watch the demo', 'kishkin-stocker' ) }
						</ExternalAnchor>
					) }
					{ addon.links?.learn && (
						<ExternalAnchor href={ addon.links.learn }>
							{ __( 'Learn more', 'kishkin-stocker' ) }
						</ExternalAnchor>
					) }
				</p>
			</div>
			<div className="ks-ao-details__foot">
				<CardState view={ view } prices={ context.prices } />
				{ view.demo && view.price && (
					<Price prices={ context.prices } />
				) }
				{ view.demo && (
					<DemoActions
						view={ view }
						disabled={ locked || !! busy }
						busyLabel={
							'activate' === busy
								? __( 'Activating…', 'kishkin-stocker' )
								: ''
						}
						onActivate={ onActivate }
					/>
				) }
				{ ! view.demo && view.action && (
					<ActionButton
						action={ view.action }
						disabled={ locked || !! busy }
						busyLabel={
							'activate' === busy
								? __( 'Activating…', 'kishkin-stocker' )
								: ''
						}
						onActivate={ onActivate }
					/>
				) }
			</div>
		</Modal>
	);
}
