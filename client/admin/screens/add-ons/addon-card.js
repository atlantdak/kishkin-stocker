/**
 * One add-on card (design v2 §2.2): icon, name, version, a two-line value, and a footer with the status pill left and
 * the actions right.
 */

/**
 * External dependencies
 */
import { AlertIcon, Pill } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, FormToggle } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import AddonIcon from './addon-icon';

function StatusPill( { addon } ) {
	if ( 'active' === addon.status ) {
		return <Pill tone="green">{ __( 'Active', 'kishkin-stocker' ) }</Pill>;
	}

	if ( 'not_installed' === addon.status ) {
		return (
			<Pill outline>{ __( 'Not installed', 'kishkin-stocker' ) }</Pill>
		);
	}

	if ( ! addon.compatible ) {
		return (
			<Pill tone="grey">
				{ sprintf(
					/* translators: %s: Stocker version, for example 1.1. */
					__( 'Needs Stocker %s', 'kishkin-stocker' ),
					addon.requires
				) }
			</Pill>
		);
	}

	return <Pill tone="grey">{ __( 'Inactive', 'kishkin-stocker' ) }</Pill>;
}

/**
 * @param {Object}      props
 * @param {Object}      props.addon        Card data from REST `/addons`.
 * @param {string}      [props.iconUrl]    The add-on's mascot icon URL, if the core ships one.
 * @param {boolean}     props.canActivate  Whether the user has `activate_plugins`.
 * @param {string|null} props.busy         `activate` or `deactivate` while a request for this card runs.
 * @param {string}      props.error        WordPress' error message from the last failed request, or empty.
 * @param {boolean}     props.locked       Another card's request is running.
 * @param {Function}    props.onActivate   Activates the add-on.
 * @param {Function}    props.onDeactivate Asks to deactivate the add-on.
 */
export default function AddonCard( {
	addon,
	iconUrl = '',
	canActivate,
	busy,
	error,
	locked,
	onActivate,
	onDeactivate,
} ) {
	const nameId = `ks-addon-${ addon.slug }`;
	const installed = 'not_installed' !== addon.status;
	const incompatible = installed && ! addon.compatible;
	const disabled = locked || null !== busy;
	let actions = null;

	if ( ! canActivate ) {
		actions = null;
	} else if ( ! installed ) {
		actions = addon.get_url ? (
			<a
				className="ks-addon__link"
				href={ addon.get_url }
				target="_blank"
				rel="noopener noreferrer"
				aria-describedby={ nameId }
			>
				{ __( 'Get add-on ›', 'kishkin-stocker' ) }
			</a>
		) : null;
	} else if ( 'active' === addon.status || ! incompatible ) {
		const active = 'active' === addon.status;
		let toggleText = '';
		if ( 'activate' === busy ) {
			toggleText = __( 'Activating…', 'kishkin-stocker' );
		} else if ( 'deactivate' === busy ) {
			toggleText = __( 'Deactivating…', 'kishkin-stocker' );
		}
		// An active add-on without a screen of its own is not one Stocker manages here (no toggle).
		const canToggle = ! active || !! addon.open_url;

		actions = (
			<>
				{ active && addon.open_url && (
					<Button
						variant="link"
						className="ks-addon__open"
						href={ addon.open_url }
						aria-describedby={ nameId }
					>
						{ sprintf(
							/* translators: %s: add-on name, for example Costs. */
							__( 'Open %s', 'kishkin-stocker' ),
							addon.name
						) }
					</Button>
				) }
				{ active && addon.settings_url && (
					<Button
						variant="link"
						href={ addon.settings_url }
						aria-describedby={ nameId }
					>
						{ __( 'Settings', 'kishkin-stocker' ) }
					</Button>
				) }
				{ canToggle && (
					<span className="ks-addon__toggle">
						{ toggleText && (
							<span className="ks-addon__toggle-text">
								{ toggleText }
							</span>
						) }
						<FormToggle
							role="switch"
							checked={ active }
							disabled={ disabled }
							aria-label={ sprintf(
								/* translators: %s: add-on name, for example Costs. */
								__( '%s active', 'kishkin-stocker' ),
								addon.name
							) }
							aria-describedby={ nameId }
							onChange={ active ? onDeactivate : onActivate }
						/>
					</span>
				) }
			</>
		);
	}

	return (
		<li
			className={ `ks-addon${ null !== busy ? ' is-busy' : '' }` }
			aria-busy={ null !== busy ? 'true' : undefined }
		>
			<div className="ks-addon__body">
				<AddonIcon slug={ addon.slug } src={ iconUrl } />
				<div className="ks-addon__text">
					<h2 className="ks-addon__name" id={ nameId }>
						{ addon.name }
					</h2>
					{ addon.version && (
						<p className="ks-addon__version">
							{ sprintf(
								/* translators: %s: version number. */
								__( 'Version %s', 'kishkin-stocker' ),
								addon.version
							) }
						</p>
					) }
					{ addon.description && (
						<p className="ks-addon__desc">{ addon.description }</p>
					) }
				</div>
			</div>
			<div className="ks-addon__footer">
				<div className="ks-addon__status">
					<span className="ks-addon__status-label">
						{ __( 'Status:', 'kishkin-stocker' ) }
					</span>
					<StatusPill addon={ addon } />
				</div>
				{ actions && (
					<div className="ks-addon__actions">{ actions }</div>
				) }
				{ incompatible && (
					<p className="ks-addon__note">
						{ sprintf(
							/* translators: %s: Stocker version, for example 1.1. */
							__(
								'Update Stocker to %s or later to activate this add-on.',
								'kishkin-stocker'
							),
							addon.requires
						) }
					</p>
				) }
				{ ! canActivate && (
					<p className="ks-addon__note">
						{ __(
							'Ask an administrator to activate add-ons.',
							'kishkin-stocker'
						) }
					</p>
				) }
				{ error && (
					<p className="ks-addon__error" role="alert">
						<AlertIcon size={ 16 } />
						{ error }
					</p>
				) }
			</div>
		</li>
	);
}
