/**
 * Stocker › Add-ons (design v2 §2.2, WPForms model for statuses and actions only): a card grid of the Stocker add-ons
 * with status views, search, and Open / Settings and an on/off switch (WPForms model). Nothing is downloaded or installed here.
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
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ViewLinks from '../../components/view-links';
import { changeAddon, fetchAddons } from '../../data/api';
import AddonCard from './addon-card';

const VIEWS = [ 'all', 'active', 'inactive', 'not_installed' ];

function viewLabel( key ) {
	return {
		all: __( 'All', 'kishkin-stocker' ),
		active: __( 'Active', 'kishkin-stocker' ),
		inactive: __( 'Inactive', 'kishkin-stocker' ),
		not_installed: __( 'Not installed', 'kishkin-stocker' ),
	}[ key ];
}

export default function AddonsScreen() {
	const { boot, query, setQuery, urlFor } = useRouter();
	const [ data, setData ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ busy, setBusy ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ confirming, setConfirming ] = useState( null );

	const status = VIEWS.includes( query?.status ) ? query.status : 'all';
	const search = 'string' === typeof query?.search ? query.search : '';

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

	const setListQuery = useCallback(
		( next ) => {
			const merged = { status, search, ...next };
			const clean = {};

			if ( 'all' !== merged.status ) {
				clean.status = merged.status;
			}
			if ( '' !== merged.search ) {
				clean.search = merged.search;
			}
			setQuery( clean );
		},
		[ status, search, setQuery ]
	);

	const addons = useMemo( () => data?.addons ?? [], [ data ] );

	const shown = useMemo( () => {
		const needle = search.trim().toLowerCase();

		return addons.filter(
			( addon ) =>
				( 'all' === status || addon.status === status ) &&
				( '' === needle ||
					`${ addon.name } ${ addon.description }`
						.toLowerCase()
						.includes( needle ) )
		);
	}, [ addons, status, search ] );

	const run = async ( addon, action ) => {
		setBusy( { slug: addon.slug, action } );
		setErrors( ( current ) => ( { ...current, [ addon.slug ]: '' } ) );

		try {
			const response = await changeAddon(
				addon.slug,
				action,
				boot.addonsNonce
			);
			setData( response );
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
	};

	const views = VIEWS.map( ( key ) => ( {
		key,
		label: viewLabel( key ),
		count:
			'all' === key
				? addons.length
				: addons.filter( ( addon ) => addon.status === key ).length,
		href: urlFor(
			{ module: 'addons' },
			'all' === key ? {} : { status: key }
		),
	} ) );

	return (
		<div className="ks-stack ks-addons">
			<PageHeader
				title={ __( 'Add-ons', 'kishkin-stocker' ) }
				ready={ !! data }
			/>
			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }
			{ ! data && ! loadError && <Spinner /> }
			{ data && (
				<>
					<div className="ks-addons__bar">
						<ViewLinks
							label={ __(
								'Filter add-ons by status',
								'kishkin-stocker'
							) }
							views={ views }
							current={ status }
							onSelect={ ( key ) =>
								setListQuery( { status: key } )
							}
						/>
						<p className="search-box">
							<label
								className="screen-reader-text"
								htmlFor="ks-addons-search"
							>
								{ __( 'Search add-ons', 'kishkin-stocker' ) }
							</label>
							<input
								type="search"
								id="ks-addons-search"
								className="ks-input"
								placeholder={ __(
									'Search add-ons',
									'kishkin-stocker'
								) }
								value={ search }
								onChange={ ( event ) =>
									setListQuery( {
										search: event.target.value,
									} )
								}
							/>
						</p>
					</div>
					{ shown.length > 0 ? (
						<ul className="ks-addons__grid">
							{ shown.map( ( addon ) => (
								<AddonCard
									key={ addon.slug }
									addon={ addon }
									iconUrl={
										boot.brand?.addons?.[ addon.slug ] ?? ''
									}
									canActivate={ data.can_activate }
									busy={
										busy?.slug === addon.slug
											? busy.action
											: null
									}
									locked={ null !== busy }
									error={ errors[ addon.slug ] ?? '' }
									onActivate={ () =>
										run( addon, 'activate' )
									}
									onDeactivate={ () =>
										setConfirming( addon )
									}
								/>
							) ) }
						</ul>
					) : (
						<div className="ks-addons__empty">
							{ boot.brand?.logo && (
								<img
									className="ks-brand-empty"
									src={ boot.brand.logo }
									alt=""
									width="96"
									height="96"
								/>
							) }
							<p>
								{ __( 'No add-ons match.', 'kishkin-stocker' ) }
							</p>
						</div>
					) }
				</>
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
