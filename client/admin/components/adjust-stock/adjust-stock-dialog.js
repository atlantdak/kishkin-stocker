/**
 * The Receive and Adjust dialogs (S8): Receive books a delivery (an amount above zero), Adjust adds or removes an
 * amount or sets a counted one. Both take what a person types ("0,5 l", "5 000 ml") through `parseAmount()`, preview
 * the result and save through `POST /items/{id}/stock`, and recover from a 409 concurrent-change conflict with the
 * fresh item.
 */

/**
 * External dependencies
 */
import {
	errorCode,
	errorMessage,
	useRouter,
	useStockerNotices,
	Pill,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import {
	Button,
	ComboboxControl,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useId, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	compareQuantities,
	formatQuantity,
	formatSigned,
	subtractQuantities,
} from '../../../shared/quantity';
import { parseAmount, unitLabel } from '../../../shared/units';
import { changeStock } from '../../data/api';
import { useCollection, useRefreshStockData } from '../../data/hooks';
import {
	adjustPreview,
	REASON_DEFAULTS,
	stockChangeBody,
} from './adjust-model';

function ItemPicker( { item, onChange, disabled } ) {
	const [ input, setInput ] = useState( '' );
	const [ search, setSearch ] = useState( '' );

	useEffect( () => {
		const timer = setTimeout( () => setSearch( input ), 250 );
		return () => clearTimeout( timer );
	}, [ input ] );

	const query = useMemo(
		() => ( {
			search,
			status: 'active',
			per_page: 20,
			orderby: 'name',
			order: 'asc',
		} ),
		[ search ]
	);
	const { records, isLoading } = useCollection( 'item', query );
	const choices =
		item && ! records.some( ( record ) => record.id === item.id )
			? [ item, ...records ]
			: records;

	return (
		<ComboboxControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Material', 'kishkin-stocker' ) }
			value={ item ? String( item.id ) : null }
			options={ choices.map( ( record ) => ( {
				value: String( record.id ),
				label: record.name,
			} ) ) }
			onFilterValueChange={ setInput }
			onChange={ ( value ) =>
				onChange(
					choices.find(
						( record ) => String( record.id ) === value
					) ?? null
				)
			}
			isLoading={ isLoading }
			disabled={ disabled }
		/>
	);
}

function amountHelp( wholeUnits, mode, receiving ) {
	if ( wholeUnits ) {
		return __(
			'Made them from materials? Use Make units so the materials are subtracted.',
			'kishkin-stocker'
		);
	}

	if ( receiving ) {
		return __(
			'You can type another unit, for example 0.5 l.',
			'kishkin-stocker'
		);
	}

	return 'add' === mode
		? __(
				'Use a minus sign to remove, for example −1.5.',
				'kishkin-stocker'
			)
		: __(
				'Enter what you counted. Stocker records the difference.',
				'kishkin-stocker'
			);
}

function amountSign( receiving, mode ) {
	if ( receiving ) {
		return 'positive';
	}

	return 'set' === mode ? 'nonnegative' : 'any';
}

// A typed amount that does not parse is an error preview; one that does goes through `adjustPreview()`.
function previewFor( { item, parsed, mode, wholeUnits } ) {
	if ( parsed.error ) {
		return {
			result: null,
			tone: 'error',
			message: parsed.error.message,
			canSave: false,
		};
	}

	return adjustPreview( {
		mode,
		amount: parsed.value,
		current: item.stock,
		lowStock: item.low_stock,
		unit: item.unit,
		wholeUnits,
	} );
}

function amountLabel( receiving, mode, unitText ) {
	if ( receiving ) {
		return sprintf(
			/* translators: %s: unit. */
			__( 'Received (%s)', 'kishkin-stocker' ),
			unitText
		);
	}

	return 'add' === mode
		? sprintf(
				/* translators: %s: unit. */
				__( 'Change by (%s)', 'kishkin-stocker' ),
				unitText
			)
		: sprintf(
				/* translators: %s: unit. */
				__( 'Counted amount (%s)', 'kishkin-stocker' ),
				unitText
			);
}

export default function AdjustStockDialog( {
	item: initialItem = null,
	picker = false,
	kind = picker ? 'receive' : 'adjust',
	onClose,
} ) {
	const receiving = 'receive' === kind;
	const { boot } = useRouter();
	const units = boot.units ?? [];
	const [ item, setItem ] = useState( initialItem );
	const [ mode, setMode ] = useState( 'add' );
	const [ amount, setAmount ] = useState( '' );
	const [ reason, setReason ] = useState(
		receiving ? 'delivery' : REASON_DEFAULTS.add
	);
	const [ reasonTouched, setReasonTouched ] = useState( false );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ conflict, setConflict ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	const notices = useStockerNotices();
	const modeLabel = useId();
	const refresh = useRefreshStockData();
	const wholeUnits = null !== ( item?.product_id ?? null );
	const parsed = item
		? parseAmount( amount, item.unit, units, {
				sign: amountSign( receiving, mode ),
				name: item.name,
			} )
		: null;
	const preview = item
		? previewFor( { item, parsed, mode, wholeUnits } )
		: null;
	const unit = item?.unit ?? '';
	const unitText = unitLabel( unit, units );
	// An empty amount is an error to `parseAmount()`, which is right for its contract but not a tone the panel should
	// ever show before the user has typed anything: suppress the tone (and the message) while the amount is blank.
	const amountEmpty = '' === amount.trim();
	const previewTone = amountEmpty ? '' : preview?.tone;
	// What the typed text means in the component's unit, when it is not already plain: "0,5 l" -> "500 ml".
	const converted =
		parsed && ! parsed.error && parsed.value !== amount.trim()
			? parsed.display
			: '';

	const switchMode = ( next ) => {
		setMode( next );
		setAmount( 'set' === next ? ( item?.stock ?? '' ) : '' );
		setReason( REASON_DEFAULTS[ next ] );
		setReasonTouched( false );
	};

	// While the user hasn't picked a reason explicitly, "Add or remove" follows the sign of the amount: a
	// removal is a loss, an addition "Other". "Set counted amount" always keeps `count`, and Receive is always a
	// delivery, so both are left alone here.
	const amountValue = parsed?.value ?? null;
	useEffect( () => {
		if ( receiving || 'add' !== mode || reasonTouched ) {
			return;
		}

		const negative =
			null !== amountValue && compareQuantities( amountValue, '0' ) < 0;
		setReason( negative ? 'loss' : 'manual' );
	}, [ amountValue, mode, reasonTouched, receiving ] );

	const undo = async ( saved, movement ) => {
		try {
			const response = await changeStock( saved.id, {
				operation: 'adjust',
				quantity: subtractQuantities( '0', movement.delta ),
				reason: 'manual',
				note: sprintf(
					/* translators: %d: movement ID. */
					__( 'Undo of change #%d', 'kishkin-stocker' ),
					movement.id
				),
			} );
			refresh();
			notices.success(
				sprintf(
					/* translators: 1: stock item name, 2: stock with unit. */
					__(
						'Change undone. %1$s is back to %2$s.',
						'kishkin-stocker'
					),
					response.item.name,
					formatQuantity( response.item.stock, response.item.unit )
				)
			);
		} catch ( error ) {
			notices.error(
				errorMessage(
					error,
					__( 'The change couldn’t be undone.', 'kishkin-stocker' )
				)
			);
		}
	};

	const save = async () => {
		if ( ! item || ! preview?.canSave || busy ) {
			return;
		}

		setBusy( true );
		setFailure( '' );

		try {
			const response = await changeStock(
				item.id,
				stockChangeBody( {
					mode,
					amount: parsed.value,
					current: item.stock,
					reason,
					note,
				} )
			);
			refresh();
			// Guards against a double click (or a rapid double activation) on the snackbar's "Undo" button
			// calling `changeStock()` twice for the same change: the flag is captured by this one closure, so
			// it's shared by every invocation of this particular `onClick`, but a separate save gets its own.
			let undone = false;
			notices.success(
				sprintf(
					/* translators: 1: stock item name, 2: new stock with unit. */
					__( '%1$s: %2$s', 'kishkin-stocker' ),
					response.item.name,
					formatQuantity( response.item.stock, response.item.unit )
				),
				response.movement
					? [
							{
								label: __( 'Undo', 'kishkin-stocker' ),
								onClick: () => {
									if ( undone ) {
										return;
									}
									undone = true;
									undo( response.item, response.movement );
								},
							},
						]
					: []
			);
			onClose();
		} catch ( error ) {
			setBusy( false );

			if (
				'stocker_stock_changed' === errorCode( error ) &&
				error.data?.item
			) {
				setItem( error.data.item );
				setConflict( true );
				return;
			}

			setFailure(
				errorMessage(
					error,
					__(
						'The stock change wasn’t saved. Try again.',
						'kishkin-stocker'
					)
				)
			);
		}
	};

	const delta =
		preview && null !== preview.result
			? subtractQuantities( preview.result, item.stock )
			: null;
	const deltaSign = delta ? compareQuantities( delta, '0' ) : 0;
	let deltaTone = 'grey';
	if ( deltaSign > 0 ) {
		deltaTone = 'green';
	} else if ( deltaSign < 0 ) {
		deltaTone = 'red';
	}

	// A disabled primary button always says why (design v2 §1.11).
	let blockedReason = '';
	if ( ! busy && ! item ) {
		blockedReason = __( 'Choose a material first.', 'kishkin-stocker' );
	} else if ( ! busy && amountEmpty ) {
		blockedReason = __( 'Enter an amount to save.', 'kishkin-stocker' );
	} else if ( ! busy && preview && ! preview.canSave ) {
		blockedReason = __( 'Fix the amount to save.', 'kishkin-stocker' );
	}

	let saveLabel = receiving
		? __( 'Receive', 'kishkin-stocker' )
		: __( 'Save stock change', 'kishkin-stocker' );
	if ( busy ) {
		saveLabel = __( 'Saving…', 'kishkin-stocker' );
	} else if ( conflict ) {
		saveLabel = __( 'Save again', 'kishkin-stocker' );
	}

	return (
		<Modal
			title={
				receiving
					? __( 'Receive', 'kishkin-stocker' )
					: __( 'Adjust stock', 'kishkin-stocker' )
			}
			onRequestClose={ () => ! busy && onClose() }
			shouldCloseOnClickOutside={ ! busy }
			size="medium"
			className="ks-adjust"
			overlayClassName="ks-adjust-overlay"
			focusOnMount="firstContentElement"
		>
			{ item && (
				<p className="ks-card__help ks-adjust__sub">
					{
						/* translators: 1: stock item name, 2: stock with unit. */ sprintf(
							__( '%1$s · %2$s in stock', 'kishkin-stocker' ),
							item.name,
							formatQuantity( item.stock, unitText )
						)
					}
				</p>
			) }
			<form
				className="ks-adjust__body"
				onSubmit={ ( event ) => {
					event.preventDefault();
					save();
				} }
			>
				{ conflict && (
					<Notice status="error" isDismissible={ false }>
						<strong>
							{ __(
								'Stock changed while you were editing.',
								'kishkin-stocker'
							) }
						</strong>{ ' ' }
						{
							/* translators: 1: stock item name, 2: current stock with unit. */ sprintf(
								__(
									'%1$s now has %2$s. Review the amount and save again.',
									'kishkin-stocker'
								),
								item.name,
								formatQuantity( item.stock, unitText )
							)
						}
					</Notice>
				) }
				{ failure && (
					<Notice status="error" isDismissible={ false }>
						{ failure }
					</Notice>
				) }
				{ picker && (
					<ItemPicker
						item={ item }
						onChange={ setItem }
						disabled={ busy }
					/>
				) }
				{ ! receiving && (
					<div className="ks-field">
						<span className="ks-label" id={ modeLabel }>
							{ __( 'How to change stock', 'kishkin-stocker' ) }
						</span>
						{ /* A segmented control in the WP accent (design v2 §1.12); ToggleGroupControl is still
						   experimental in @wordpress/components, which this plugin does not use. */ }
						<div
							className="ks-segmented"
							role="group"
							aria-labelledby={ modeLabel }
						>
							<button
								type="button"
								aria-pressed={ 'add' === mode }
								onClick={ () => switchMode( 'add' ) }
								disabled={ busy }
							>
								{ __( 'Add or remove', 'kishkin-stocker' ) }
							</button>
							<button
								type="button"
								aria-pressed={ 'set' === mode }
								onClick={ () => switchMode( 'set' ) }
								disabled={ busy }
							>
								{ __(
									'Set counted amount',
									'kishkin-stocker'
								) }
							</button>
						</div>
					</div>
				) }
				<div className="ks-field-row">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ amountLabel( receiving, mode, unitText ) }
						help={
							converted
								? /* translators: %s: the typed amount in the component's unit, for example 500 ml. */ sprintf(
										__( '= %s', 'kishkin-stocker' ),
										converted
									)
								: amountHelp( wholeUnits, mode, receiving )
						}
						value={ amount }
						onChange={ setAmount }
						inputMode="decimal"
						autoComplete="off"
						aria-invalid={ 'error' === previewTone }
						disabled={ ! item }
						readOnly={ busy }
						className="ks-num"
					/>
					{ ! receiving && (
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Reason', 'kishkin-stocker' ) }
							value={ reason }
							onChange={ ( value ) => {
								setReasonTouched( true );
								setReason( value );
							} }
							disabled={ busy }
							options={ [
								{
									value: 'loss',
									label: __(
										'Write-off: damage or loss',
										'kishkin-stocker'
									),
								},
								{
									value: 'count',
									label: __( 'Count', 'kishkin-stocker' ),
								},
								{
									value: 'manual',
									label: __( 'Other', 'kishkin-stocker' ),
								},
							] }
						/>
					) }
				</div>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Note (optional)', 'kishkin-stocker' ) }
					value={ note }
					onChange={ setNote }
					maxLength={ 255 }
					readOnly={ busy }
				/>
				{ item && preview && (
					<div
						className={ `ks-preview${ previewTone ? ` is-${ previewTone }` : '' }` }
						aria-live="polite"
					>
						<span className="ks-preview__label">
							{ __( 'New stock:', 'kishkin-stocker' ) }
						</span>
						<span className="screen-reader-text">
							{ null === preview.result
								? ''
								: sprintf(
										/* translators: 1: stock before the change, 2: stock after the change; both include the unit. */
										__(
											'Changed from %1$s to %2$s',
											'kishkin-stocker'
										),
										formatQuantity( item.stock, unitText ),
										formatQuantity(
											preview.result,
											unitText
										)
									) }
						</span>
						<span
							className="ks-preview__from ks-num"
							aria-hidden="true"
						>
							{ formatQuantity( item.stock, unitText ) }
						</span>
						<span aria-hidden="true">→</span>
						<strong
							className="ks-preview__to ks-num"
							aria-hidden="true"
						>
							{ null === preview.result
								? '—'
								: formatQuantity( preview.result, unitText ) }
						</strong>
						{ null !== preview.result && ! amountEmpty && delta && (
							<Pill tone={ deltaTone }>
								{ formatSigned( delta, unitText ) }
							</Pill>
						) }
						{ preview.message && ! amountEmpty && (
							<span className="ks-preview__msg">
								{ preview.message }
							</span>
						) }
					</div>
				) }
				<div className="ks-dialog-actions">
					{ blockedReason && (
						<span className="ks-dialog-actions__reason">
							{ blockedReason }
						</span>
					) }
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
						disabled={ busy || ! preview?.canSave }
						accessibleWhenDisabled
					>
						{ saveLabel }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
