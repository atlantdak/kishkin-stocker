/**
 * Stocker › Add-ons: the brand catalogue inside the Stocker shell. The page header carries the licence controls
 * (fed by the add-ons through the core's licence bridge), then the bundle, one card per add-on, the trust row and
 * help links. Install state changes go through REST `/addons`; nothing is downloaded or installed here.
 */

/**
 * External dependencies
 */
import {
	ConfirmDialog,
	PageHeader,
	errorMessage,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { changeAddon, fetchAddons } from '../../data/api';
import AddonCard from './addon-card';
import AddonDetails from './addon-details';
import BundleBlock from './bundle-block';
import { KeyHelp, LicenseControls } from './license-controls';
import { ExternalAnchor } from './parts';

const WPORG_URL = 'https://wordpress.org/plugins/kishkin-stocker/';

function TrustRow( { links, demo } ) {
	return (
		<section
			className="ks-ao-trust"
			aria-label={ __( 'How buying works', 'kishkin-stocker' ) }
		>
			<div className="ks-ao-trust__item">
				<span className="ks-ao-tick" aria-hidden="true" />
				<div>
					<b>{ __( '14-day refund', 'kishkin-stocker' ) }</b>
					<span>
						{ __(
							'Not a fit? Write to us within 14 days and get your money back.',
							'kishkin-stocker'
						) }{ ' ' }
						{ links.refund && (
							<ExternalAnchor href={ links.refund }>
								{ __( 'Refund policy', 'kishkin-stocker' ) }
							</ExternalAnchor>
						) }
					</span>
				</div>
			</div>
			<div className="ks-ao-trust__item">
				<span className="ks-ao-tick" aria-hidden="true" />
				<div>
					<b>{ __( 'One site per license', 'kishkin-stocker' ) }</b>
					<span>
						{ __(
							'Move it to another site any time from your account.',
							'kishkin-stocker'
						) }
					</span>
				</div>
			</div>
			{ demo ? (
				<div className="ks-ao-trust__item">
					<span className="ks-ao-tick" aria-hidden="true" />
					<div>
						<b>
							{ __(
								'Stocker itself is free',
								'kishkin-stocker'
							) }
						</b>
						<span>
							<ExternalAnchor href={ WPORG_URL }>
								{ __( 'Get Stocker free', 'kishkin-stocker' ) }
							</ExternalAnchor>{ ' ' }
							{ __(
								'from WordPress.org, then add only what you need.',
								'kishkin-stocker'
							) }
						</span>
					</div>
				</div>
			) : (
				<div className="ks-ao-trust__item">
					<span className="ks-ao-tick" aria-hidden="true" />
					<div>
						<b>{ __( 'See it live first', 'kishkin-stocker' ) }</b>
						<span>
							{ links.request_demo && (
								<ExternalAnchor href={ links.request_demo }>
									{ __(
										'Request a live demo',
										'kishkin-stocker'
									) }
								</ExternalAnchor>
							) }{ ' ' }
							{ __(
								'and we’ll send you a test shop.',
								'kishkin-stocker'
							) }
						</span>
					</div>
				</div>
			) }
		</section>
	);
}

function HelpLinks( { links } ) {
	return (
		<footer className="ks-ao-help">
			<span>{ __( 'Questions?', 'kishkin-stocker' ) }</span>
			{ links.docs && (
				<ExternalAnchor href={ links.docs }>
					{ __( 'Add-on docs', 'kishkin-stocker' ) }
				</ExternalAnchor>
			) }
			{ links.license_help && (
				<ExternalAnchor href={ links.license_help }>
					{ __( 'Where is my license key?', 'kishkin-stocker' ) }
				</ExternalAnchor>
			) }
			{ links.support && (
				<ExternalAnchor href={ links.support }>
					{ __( 'Contact us', 'kishkin-stocker' ) }
				</ExternalAnchor>
			) }
		</footer>
	);
}

export default function AddonsScreen() {
	const { boot, query, setQuery } = useRouter();
	const [ data, setData ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ busy, setBusy ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ confirming, setConfirming ] = useState( null );
	const [ keyHelp, setKeyHelp ] = useState( false );

	useEffect( () => {
		let live = true;

		fetchAddons()
			.then( ( response ) => live && setData( response ) )
			.catch(
				( error ) =>
					live &&
					setLoadError(
						errorMessage(
							error,
							__(
								'The add-ons could not be loaded.',
								'kishkin-stocker'
							)
						)
					)
			);

		return () => {
			live = false;
		};
	}, [] );

	const run = async ( addon, action ) => {
		let done = false;
		setBusy( { slug: addon.slug, action } );
		setErrors( ( current ) => ( { ...current, [ addon.slug ]: '' } ) );

		try {
			const response = await changeAddon(
				addon.slug,
				action,
				boot.addonsNonce
			);
			setData( response );
			done = true;
			speak(
				'activate' === action
					? sprintf(
							/* translators: %s: add-on name. */
							__( '%s is active.', 'kishkin-stocker' ),
							addon.name
						)
					: sprintf(
							/* translators: %s: add-on name. */
							__( '%s is deactivated.', 'kishkin-stocker' ),
							addon.name
						)
			);
		} catch ( error ) {
			setErrors( ( current ) => ( {
				...current,
				[ addon.slug ]: errorMessage(
					error,
					__( 'Something went wrong. Try again.', 'kishkin-stocker' )
				),
			} ) );
		} finally {
			setBusy( null );
		}

		return done;
	};

	const addons = data?.addons ?? [];
	const demo = 'demo' === data?.mode;
	const context = {
		demo,
		bundleOwned: ! demo && !! data?.bundle?.owned,
		canActivate: !! data?.can_activate,
		portal: data?.license?.portal ?? '',
		prices: data?.prices?.addon ?? { price: 29, founding: 19 },
	};
	const detailsSlug = 'string' === typeof query?.details ? query.details : '';
	const found = addons.find(
		( addon ) => addon.slug === detailsSlug && addon.tagline
	);
	// Opened from a contextual hint (`&from=hint`): its site links carry `utm_medium=hint`. Demo mode has no hints.
	const details =
		found && ! demo && 'hint' === query?.from && found.hint_links
			? { ...found, links: { ...found.links, ...found.hint_links } }
			: found;
	const inactive = addons.filter(
		( addon ) => 'inactive' === addon.status && addon.compatible
	);

	return (
		<div className="ks-addons">
			<PageHeader
				title={ __( 'Add-ons', 'kishkin-stocker' ) }
				ready={ !! data || !! loadError }
				actions={
					data?.license && ! demo ? (
						<LicenseControls
							license={ data.license }
							onKeyHelp={ () => setKeyHelp( true ) }
						/>
					) : null
				}
			/>
			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }
			{ ! data && ! loadError && <Spinner /> }
			{ data && (
				<div className="ks-ao">
					<section className="ks-ao-intro">
						<h2 className="ks-ao-h1">
							{ __(
								'Add what your shop needs',
								'kishkin-stocker'
							) }
						</h2>
						<p className="ks-ao-lead">
							{ __(
								'Each add-on does one job. Stocker itself stays free and keeps working without them.',
								'kishkin-stocker'
							) }
						</p>
					</section>
					<BundleBlock
						bundle={ data.bundle }
						prices={ data.prices }
						license={ data.license }
						addons={ addons }
						demo={ demo }
					/>
					<ul className="ks-ao-cards">
						{ addons.map( ( addon ) => (
							<AddonCard
								key={ addon.slug }
								addon={ addon }
								context={ context }
								busy={
									busy?.slug === addon.slug ? busy.action : ''
								}
								locked={ null !== busy }
								error={ errors[ addon.slug ] ?? '' }
								onActivate={ () => run( addon, 'activate' ) }
								onDeactivate={ () => setConfirming( addon ) }
								onDetails={ () =>
									setQuery( { details: addon.slug } )
								}
							/>
						) ) }
					</ul>
					<TrustRow links={ data.links ?? {} } demo={ demo } />
					<HelpLinks links={ data.links ?? {} } />
				</div>
			) }
			{ details && (
				<AddonDetails
					addon={ details }
					context={ context }
					busy={ busy?.slug === details.slug ? busy.action : '' }
					locked={ null !== busy }
					onActivate={ () => run( details, 'activate' ) }
					onClose={ () => setQuery( {} ) }
				/>
			) }
			{ keyHelp && data?.license && ! demo && (
				<KeyHelp
					license={ data.license }
					links={ data.links ?? {} }
					inactive={ inactive }
					canActivate={ context.canActivate }
					busy={ busy }
					error={
						busy
							? ''
							: inactive
									.map( ( addon ) => errors[ addon.slug ] )
									.filter( Boolean )
									.join( ' ' )
					}
					onActivate={ async ( addon ) => {
						if ( await run( addon, 'activate' ) ) {
							setKeyHelp( false );
						}
					} }
					onClose={ () => setKeyHelp( false ) }
				/>
			) }
			{ confirming && (
				<ConfirmDialog
					title={ sprintf(
						/* translators: %s: add-on name, for example Costs. */
						__( 'Deactivate %s?', 'kishkin-stocker' ),
						confirming.name
					) }
					confirmLabel={ __( 'Deactivate', 'kishkin-stocker' ) }
					isDestructive
					onCancel={ () => setConfirming( null ) }
					onConfirm={ () => {
						const addon = confirming;
						setConfirming( null );
						run( addon, 'deactivate' );
					} }
				>
					{ __(
						'Its data is kept and comes back when you activate it again.',
						'kishkin-stocker'
					) }
				</ConfirmDialog>
			) }
		</div>
	);
}
