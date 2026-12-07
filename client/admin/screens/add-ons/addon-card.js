/**
 * One add-on card: icon, kicker, tagline, three bullets, a proof box, and a footer with the state chip, one action
 * and two links. All buttons use the brand styles, never WordPress blue.
 */

/**
 * External dependencies
 */
import { AlertIcon } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { cardView, money } from './card-view';
import { ActionButton, ExternalAnchor } from './parts';

export function Price( { prices } ) {
	return (
		<span className="ks-ao-price">
			{ money( prices.founding ) }{ ' ' }
			<small>{ __( 'first year', 'kishkin-stocker' ) }</small>
			<s>
				<span className="screen-reader-text">
					{ __( 'Regular price:', 'kishkin-stocker' ) }
				</span>
				{ money( prices.price ) }
			</s>
		</span>
	);
}

export function CardState( { view, prices } ) {
	if ( view.demo ) {
		return (
			<div className="ks-ao-state">
				<span
					className={ `ks-ao-chip ks-ao-chip--${ view.chip.tone } is-demo` }
				>
					{ view.chip.label }
				</span>
			</div>
		);
	}

	return (
		<div className="ks-ao-state">
			<span className={ `ks-ao-chip ks-ao-chip--${ view.chip.tone }` }>
				{ view.chip.label }
			</span>
			{ view.price && <Price prices={ prices } /> }
			{ ! view.price && view.note && (
				<span className="ks-ao-price is-note">{ view.note }</span>
			) }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.addon        Card from REST `/addons`.
 * @param {Object}   props.context      `cardView()` context.
 * @param {string}   props.busy         `activate` or `deactivate` while a request for this card runs, else empty.
 * @param {boolean}  props.locked       Another request is running.
 * @param {string}   props.error        Error from the last failed request, or empty.
 * @param {Function} props.onActivate   Activates the add-on.
 * @param {Function} props.onDeactivate Asks to deactivate the add-on.
 * @param {Function} props.onDetails    Opens the details panel.
 */
/**
 * The demo-mode action row: Buy (to the site) and, next to it, Activate or Open. Always the same height.
 *
 * @param {Object}   props
 * @param {Object}   props.view        `cardView()` result.
 * @param {string}   props.busyLabel   Text while busy, or empty.
 * @param {boolean}  props.disabled    Disabled while a request runs.
 * @param {string}   props.describedBy Id of the add-on title.
 * @param {Function} props.onActivate  Activates the add-on.
 */
export function DemoActions( {
	view,
	busyLabel = '',
	disabled = false,
	describedBy,
	onActivate,
} ) {
	return (
		<div
			className={ `ks-ao-card__actions${
				view.action && view.secondary ? ' is-pair' : ''
			}` }
		>
			{ view.action && (
				<ActionButton
					action={ view.action }
					block
					describedBy={ describedBy }
				/>
			) }
			{ view.secondary && (
				<ActionButton
					action={ view.secondary }
					block
					busyLabel={ busyLabel }
					disabled={ disabled }
					describedBy={ describedBy }
					onActivate={ onActivate }
				/>
			) }
		</div>
	);
}

export default function AddonCard( {
	addon,
	context,
	busy = '',
	locked = false,
	error = '',
	onActivate,
	onDeactivate,
	onDetails,
} ) {
	const view = cardView( addon, context );
	const titleId = `ks-ao-title-${ addon.slug }`;
	const hasCopy = !! addon.tagline;
	let busyLabel = '';

	if ( 'activate' === busy ) {
		busyLabel = __( 'Activating…', 'kishkin-stocker' );
	} else if ( 'deactivate' === busy ) {
		busyLabel = __( 'Deactivating…', 'kishkin-stocker' );
	}

	return (
		<li
			data-addon={ addon.slug }
			className={ `ks-ao-card${
				'active' === addon.status ? ' is-active' : ''
			}${ busy ? ' is-busy' : '' }${ hasCopy ? '' : ' is-plain' }${
				view.demo ? ' is-demo' : ''
			}` }
			aria-busy={ busy ? 'true' : undefined }
		>
			<div className="ks-ao-card__head">
				<span className="ks-ao-tile">
					{ addon.icon ? (
						<img src={ addon.icon } alt="" width="60" height="60" />
					) : null }
				</span>
				<div>
					<span className="ks-ao-kicker">
						{ sprintf(
							/* translators: %s: add-on name, for example Costs. */
							__( 'Stocker %s', 'kishkin-stocker' ),
							addon.name
						) }
						{ addon.version && (
							<span className="ks-ao-version">
								{ ' · ' }
								{ sprintf(
									/* translators: %s: version number. */
									__( 'version %s', 'kishkin-stocker' ),
									addon.version
								) }
							</span>
						) }
					</span>
					<h2 className="ks-ao-card__title" id={ titleId }>
						{ addon.tagline || addon.name }
					</h2>
				</div>
			</div>
			{ hasCopy ? (
				<ul className="ks-ao-bullets">
					{ addon.bullets.map( ( bullet ) => (
						<li key={ bullet }>{ bullet }</li>
					) ) }
				</ul>
			) : (
				<p className="ks-ao-bullets">{ addon.description }</p>
			) }
			{ hasCopy && addon.proof?.num ? (
				<div className="ks-ao-pays">
					<span className="ks-ao-pays__num">{ addon.proof.num }</span>
					<span className="ks-ao-pays__text">
						{ addon.proof.text }
					</span>
				</div>
			) : (
				<div />
			) }
			<div className="ks-ao-card__foot">
				<CardState view={ view } prices={ context.prices } />
				{ view.demo && (
					<div className="ks-ao-card__price">
						{ view.price && <Price prices={ context.prices } /> }
					</div>
				) }
				{ view.demo && (
					<DemoActions
						view={ view }
						busyLabel={ busyLabel }
						disabled={ locked || !! busy }
						describedBy={ titleId }
						onActivate={ onActivate }
					/>
				) }
				{ ! view.demo && view.action ? (
					<ActionButton
						action={ view.action }
						block
						busyLabel={ busyLabel }
						disabled={ locked || !! busy }
						describedBy={ titleId }
						onActivate={ onActivate }
					/>
				) : (
					! view.demo && <span className="ks-ao-card__spacer" />
				) }
				<div className="ks-ao-card__links">
					{ hasCopy ? (
						<button
							type="button"
							className="ks-ao-link"
							aria-describedby={ titleId }
							onClick={ onDetails }
						>
							{ __( 'Details', 'kishkin-stocker' ) }
						</button>
					) : (
						<span />
					) }
					<span className="ks-ao-card__links-end">
						{ view.keyUrl && (
							<a
								className="ks-ao-link"
								href={ view.keyUrl }
								aria-describedby={ titleId }
							>
								{ __( 'Enter license key', 'kishkin-stocker' ) }
							</a>
						) }
						{ 'active' === addon.status &&
							addon.settings_url &&
							! view.demo && (
								<a
									className="ks-ao-link"
									href={ addon.settings_url }
									aria-describedby={ titleId }
								>
									{ __( 'Settings', 'kishkin-stocker' ) }
								</a>
							) }
						{ view.canDeactivate && (
							<button
								type="button"
								className="ks-ao-link ks-ao-link--muted"
								aria-describedby={ titleId }
								disabled={ locked || !! busy }
								onClick={ onDeactivate }
							>
								{ __( 'Deactivate', 'kishkin-stocker' ) }
							</button>
						) }
						{ 'not_installed' === addon.status &&
							addon.links?.learn && (
								<ExternalAnchor
									className="ks-ao-link"
									href={ addon.links.learn }
								>
									{ __( 'Learn more', 'kishkin-stocker' ) }
								</ExternalAnchor>
							) }
					</span>
				</div>
				{ error && (
					<p className="ks-ao-error" role="alert">
						<AlertIcon size={ 16 } />
						{ error }
					</p>
				) }
			</div>
		</li>
	);
}
