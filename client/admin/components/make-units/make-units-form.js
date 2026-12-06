/**
 * The Make units form, shared by the Products row action and the ready units item details (spec §6).
 */

/**
 * External dependencies
 */
import {
	errorCode,
	errorMessage,
	useStockerNotices,
	LoadingRegion,
	SkeletonLine,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Notice, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchRequirements, makeUnits } from '../../data/api';
import { useRefreshStockData } from '../../data/hooks';
import {
	heldWarningText,
	makePreview,
	parseUnits,
	shortageText,
} from './make-units-model';

export default function MakeUnitsForm( {
	productId,
	productName,
	onClose,
	showName = true,
	onBusyChange = () => {},
} ) {
	const [ state, setState ] = useState( { data: null, error: null } );
	const [ version, setVersion ] = useState( 0 );
	const [ input, setInput ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( [] );
	const refresh = useRefreshStockData();
	const notices = useStockerNotices();

	useEffect( () => {
		let active = true;
		fetchRequirements( productId ).then(
			( data ) => active && setState( { data, error: null } ),
			( error ) => active && setState( { data: null, error } )
		);
		return () => {
			active = false;
		};
	}, [ productId, version ] );

	const units = parseUnits( input );
	const ready = state.data?.ready?.units ?? 0;
	const preview = state.data
		? makePreview( { units, rows: state.data.breakdown ?? [], ready } )
		: null;

	const submit = async () => {
		if ( busy || null === units || ! preview?.canMake ) {
			return;
		}

		setBusy( true );
		onBusyChange( true );
		setFailure( [] );

		try {
			const result = await makeUnits( productId, {
				units,
				expected_ready: String( ready ),
			} );
			refresh();
			notices.success(
				[
					sprintf(
						/* translators: 1: units made, 2: product name, 3: ready units now. */
						__(
							'Made %1$d %2$s. Ready units: %3$d.',
							'kishkin-stocker'
						),
						units,
						productName,
						result.ready.units
					),
					...( result.warnings ?? [] ).map( ( row ) =>
						heldWarningText( row.name, row.held, row.unit )
					),
				].join( ' ' )
			);
			onClose();
		} catch ( error ) {
			setBusy( false );
			onBusyChange( false );

			if ( 'stocker_insufficient_stock' === errorCode( error ) ) {
				setFailure(
					( error.data?.shortages ?? [] ).map( ( row ) =>
						shortageText(
							row.name ?? `#${ row.item_id }`,
							row.needed,
							row.stock,
							row.unit ?? ''
						)
					)
				);
				return;
			}

			if ( 'stocker_stock_changed' === errorCode( error ) ) {
				setFailure( [
					__(
						'Ready units changed while you were editing. Review the numbers and try again.',
						'kishkin-stocker'
					),
				] );
				setVersion( ( current ) => current + 1 );
				return;
			}

			setFailure( [
				errorMessage(
					error,
					__( 'Nothing was recorded. Try again.', 'kishkin-stocker' )
				),
			] );
		}
	};

	return (
		<form
			className="ks-make-units ks-stack"
			onSubmit={ ( event ) => {
				event.preventDefault();
				submit();
			} }
		>
			{ showName && (
				<p className="ks-card__help">
					{ sprintf(
						/* translators: %s: product name. */
						__( 'Make units of %s', 'kishkin-stocker' ),
						productName
					) }
				</p>
			) }
			{ ! state.data && ! state.error && (
				<LoadingRegion>
					<SkeletonLine width="60%" />
					<SkeletonLine />
				</LoadingRegion>
			) }
			{ state.error && (
				<Notice status="error" isDismissible={ false }>
					{ errorMessage(
						state.error,
						__( 'This product couldn’t load.', 'kishkin-stocker' )
					) }
				</Notice>
			) }
			{ failure.length > 0 && (
				<Notice status="error" isDismissible={ false }>
					{ failure.map( ( text ) => (
						<p key={ text }>{ text }</p>
					) ) }
				</Notice>
			) }
			{ state.data && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'How many did you make?', 'kishkin-stocker' ) }
					value={ input }
					onChange={ setInput }
					inputMode="numeric"
					autoComplete="off"
					readOnly={ busy }
				/>
			) }
			{ preview && null !== units && (
				<div aria-live="polite" className="ks-stack">
					<ul className="ks-list">
						{ preview.rows.map( ( row ) => (
							<li key={ row.itemId }>{ row.text }</li>
						) ) }
						<li>
							<strong>{ preview.readyText }</strong>
						</li>
					</ul>
					{ preview.shortages.length > 0 && (
						<Notice status="error" isDismissible={ false }>
							{ preview.shortages.map( ( text ) => (
								<p key={ text }>{ text }</p>
							) ) }
						</Notice>
					) }
					{ preview.warnings.length > 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ preview.warnings.map( ( text ) => (
								<p key={ text }>{ text }</p>
							) ) }
						</Notice>
					) }
				</div>
			) }
			<div className="ks-dialog-actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ onClose }
					disabled={ busy }
				>
					{ __( 'Cancel', 'kishkin-stocker' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isBusy={ busy }
					disabled={ busy || null === units || ! preview?.canMake }
					accessibleWhenDisabled
				>
					{ null === units
						? __( 'Make units', 'kishkin-stocker' )
						: sprintf(
								/* translators: %d: units to make. */
								__( 'Make %d', 'kishkin-stocker' ),
								units
							) }
				</Button>
			</div>
		</form>
	);
}
