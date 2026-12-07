/**
 * Licence controls in the Add-ons page header, and the "where do I enter my key" explanation.
 *
 * The core never talks to the sales platform: every URL comes from the add-ons through the licence bridge
 * (`stocker_addon_license`). "Enter license key" opens the licence screen of an active add-on that has none; with no
 * such add-on it asks to activate an installed but inactive add-on first, or, with none installed, explains that keys
 * are entered after installing an add-on downloaded from the customer portal.
 */

/**
 * WordPress dependencies
 */
import { Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { ExternalAnchor } from './parts';

function summary( license ) {
	if ( license.bundle ) {
		return __( 'Bundle license', 'kishkin-stocker' );
	}

	if ( license.expired > 0 ) {
		return sprintf(
			/* translators: %d: number of expired licenses. */
			_n(
				'%d license expired',
				'%d licenses expired',
				license.expired,
				'kishkin-stocker'
			),
			license.expired
		);
	}

	return sprintf(
		/* translators: %d: number of licenses. */
		_n( '%d license', '%d licenses', license.licensed, 'kishkin-stocker' ),
		license.licensed
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.license   `license` from REST `/addons`.
 * @param {Function} props.onKeyHelp Opens the explanation.
 */
export function LicenseControls( { license, onKeyHelp } ) {
	const licensed = license.licensed > 0;
	const accountExternal = license.account_url === license.portal;
	const account = accountExternal ? (
		<ExternalAnchor
			className={
				licensed ? 'ks-kbtn ks-kbtn--ghost ks-kbtn--sm' : 'ks-ao-link'
			}
			href={ license.account_url }
		>
			{ __( 'My account', 'kishkin-stocker' ) }
		</ExternalAnchor>
	) : (
		<a
			className={
				licensed ? 'ks-kbtn ks-kbtn--ghost ks-kbtn--sm' : 'ks-ao-link'
			}
			href={ license.account_url }
		>
			{ __( 'My account', 'kishkin-stocker' ) }
		</a>
	);
	let enterKey = null;

	if ( license.key_url ) {
		enterKey = (
			<a
				className={
					licensed
						? 'ks-ao-link'
						: 'ks-kbtn ks-kbtn--ghost ks-kbtn--sm'
				}
				href={ license.key_url }
			>
				{ __( 'Enter license key', 'kishkin-stocker' ) }
			</a>
		);
	} else if ( ! licensed ) {
		enterKey = (
			<button
				type="button"
				className="ks-kbtn ks-kbtn--ghost ks-kbtn--sm"
				onClick={ onKeyHelp }
			>
				{ __( 'Enter license key', 'kishkin-stocker' ) }
			</button>
		);
	}

	return (
		<div className="ks-ao-license">
			{ licensed && (
				<span className="ks-ao-license__chip">
					<span
						className={ `ks-ao-license__dot${
							license.expired > 0 ? ' is-bad' : ''
						}` }
						aria-hidden="true"
					/>
					{ summary( license ) }
				</span>
			) }
			{ licensed ? (
				<>
					{ enterKey }
					{ account }
				</>
			) : (
				<>
					{ account }
					{ enterKey }
				</>
			) }
		</div>
	);
}

/**
 * The explanation when installed add-ons are only switched off: a key is entered on an active add-on's licence
 * screen, so each one is activated first, through the same REST call as its card.
 *
 * @param {Object}   props
 * @param {Object[]} props.inactive    Installed, compatible, inactive add-on cards.
 * @param {boolean}  props.canActivate The user has `activate_plugins`.
 * @param {Object}   props.busy        Running action (`{slug, action}`) or null.
 * @param {string}   props.error       Last activation error.
 * @param {Function} props.onActivate  Activates one add-on.
 */
function ActivateFirst( { inactive, canActivate, busy, error, onActivate } ) {
	return (
		<>
			<ul className="ks-ao-steps">
				{ inactive.map( ( addon ) => (
					<li key={ addon.slug }>
						{ sprintf(
							/* translators: %s: add-on name, for example Costs. */
							__(
								'Activate %s, then enter your key.',
								'kishkin-stocker'
							),
							addon.name
						) }
					</li>
				) ) }
			</ul>
			{ ! canActivate && (
				<p>
					{ __(
						'Ask an administrator to activate it',
						'kishkin-stocker'
					) }
				</p>
			) }
			{ error && (
				<p className="ks-ao-error" role="alert">
					{ error }
				</p>
			) }
			{ canActivate && (
				<div className="ks-ao-modal__actions">
					{ inactive.map( ( addon ) => (
						<button
							key={ addon.slug }
							type="button"
							className="ks-kbtn ks-kbtn--primary ks-kbtn--sm"
							disabled={ null !== busy }
							onClick={ () => onActivate( addon ) }
						>
							{ busy?.slug === addon.slug
								? __( 'Activating…', 'kishkin-stocker' )
								: sprintf(
										/* translators: %s: add-on name, for example Costs. */
										__( 'Activate %s', 'kishkin-stocker' ),
										addon.name
									) }
						</button>
					) ) }
				</div>
			) }
		</>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.license     `license` from REST `/addons`.
 * @param {Object}   props.links       Help links.
 * @param {Object[]} props.inactive    Installed, compatible, inactive add-on cards.
 * @param {boolean}  props.canActivate The user has `activate_plugins`.
 * @param {Object}   props.busy        Running action or null.
 * @param {string}   props.error       Last activation error.
 * @param {Function} props.onActivate  Activates one add-on.
 * @param {Function} props.onClose     Closes the dialog.
 */
export function KeyHelp( {
	license,
	links,
	inactive = [],
	canActivate = false,
	busy = null,
	error = '',
	onActivate = () => {},
	onClose,
} ) {
	if ( inactive.length > 0 ) {
		return (
			<Modal
				className="ks-ao-modal"
				title={ __(
					'Where to enter your license key',
					'kishkin-stocker'
				) }
				onRequestClose={ onClose }
				size="medium"
			>
				<ActivateFirst
					inactive={ inactive }
					canActivate={ canActivate }
					busy={ busy }
					error={ error }
					onActivate={ onActivate }
				/>
			</Modal>
		);
	}

	return (
		<Modal
			className="ks-ao-modal"
			title={ __( 'Where to enter your license key', 'kishkin-stocker' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<ol className="ks-ao-steps">
				<li>
					{ __(
						'Open your account and download the add-on you bought. The key is in the same place and in your purchase e-mail.',
						'kishkin-stocker'
					) }
				</li>
				<li>
					{ __(
						'Install the zip in Plugins › Add New › Upload Plugin, then activate it.',
						'kishkin-stocker'
					) }
				</li>
				<li>
					{ __(
						'The add-on asks for the key. With the bundle, one key works for every add-on.',
						'kishkin-stocker'
					) }
				</li>
			</ol>
			<div className="ks-ao-modal__actions">
				<ExternalAnchor
					className="ks-kbtn ks-kbtn--primary ks-kbtn--sm"
					href={ license.portal }
				>
					{ __( 'Open my account', 'kishkin-stocker' ) }
				</ExternalAnchor>
				{ license.upload_url && (
					<a
						className="ks-kbtn ks-kbtn--ghost ks-kbtn--sm"
						href={ license.upload_url }
					>
						{ __( 'Upload a plugin', 'kishkin-stocker' ) }
					</a>
				) }
				{ links.license_help && (
					<ExternalAnchor href={ links.license_help }>
						{ __( 'Help', 'kishkin-stocker' ) }
					</ExternalAnchor>
				) }
			</div>
		</Modal>
	);
}
