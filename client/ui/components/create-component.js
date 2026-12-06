/**
 * "Create material" modal (UX §5): Name, Measured in (guessed from the name) and In stock now. The same control is
 * used on the Components screen, in the recipe table and in the setup wizard. It validates what it can, then hands
 * `{ name, unit, stock }` to `onSubmit`, which creates the record and may throw an error to show.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal, Notice, TextControl } from '@wordpress/components';
import { useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { guessUnit } from '../../shared/unit-guess';
import UnitSelect from '../../shared/unit-select';
import { parseAmount, unitLabel } from '../../shared/units';
import './create-component.css';

/**
 * @param {Object}   props
 * @param {Array}    props.units       Catalog from the boot payload.
 * @param {string}   props.initialName Name typed so far (the recipe combobox passes the search text).
 * @param {string}   props.initialUnit Unit to start on when the name gives no hint (the last unit used).
 * @param {Function} props.onSubmit    `async ( { name, unit, stock } ) => void`; `stock` is a canonical decimal string.
 *                                     It may throw: `error.message` is shown inside the popover.
 * @param {Function} props.onClose     Called on Cancel, Escape, a click outside and after a successful submit.
 * @param {Function} props.errorText   Optional `( error ) => string` for a thrown error; defaults to its message.
 */
export default function CreateComponent( {
	units,
	initialName = '',
	initialUnit = 'pcs',
	onSubmit,
	onClose,
	errorText = ( error ) => error?.message ?? '',
} ) {
	const id = useId();
	const [ name, setName ] = useState( initialName );
	const [ unit, setUnit ] = useState(
		guessUnit( initialName, units ) ?? initialUnit
	);
	const [ unitTouched, setUnitTouched ] = useState( false );
	const [ stock, setStock ] = useState( '' );
	const [ submitted, setSubmitted ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( '' );

	const changeName = ( next ) => {
		setName( next );

		if ( ! unitTouched ) {
			setUnit( guessUnit( next, units ) ?? initialUnit );
		}
	};

	const trimmed = name.trim();
	const stockResult =
		'' === stock.trim()
			? { value: '0', error: null }
			: parseAmount( stock, unit, units, {
					sign: 'nonnegative',
					name: trimmed,
				} );
	const errors = {
		name: '' === trimmed ? __( 'Enter a name.', 'kishkin-stocker' ) : '',
		unit:
			'' === unit.trim() ? __( 'Choose a unit.', 'kishkin-stocker' ) : '',
		stock: stockResult.error?.message ?? '',
	};
	const valid = ! errors.name && ! errors.unit && ! errors.stock;
	const shown = ( field ) => ( submitted ? errors[ field ] : '' );

	const submit = async ( event ) => {
		event.preventDefault();
		setSubmitted( true );
		setFailure( '' );

		if ( ! valid || busy ) {
			return;
		}

		setBusy( true );

		try {
			await onSubmit( {
				name: trimmed,
				unit: unit.trim(),
				stock: stockResult.value,
			} );
			onClose();
		} catch ( error ) {
			setBusy( false );
			setFailure(
				errorText( error ) ||
					__(
						'The material wasn’t created. Try again.',
						'kishkin-stocker'
					)
			);
		}
	};

	return (
		<Modal
			title={ __( 'Create material', 'kishkin-stocker' ) }
			size="medium"
			focusOnMount="firstContentElement"
			onRequestClose={ () => ! busy && onClose() }
			className="ks-create-modal"
		>
			<form className="ks-create" onSubmit={ submit } noValidate>
				{ failure && (
					<Notice status="error" isDismissible={ false }>
						{ failure }
					</Notice>
				) }
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					id={ `${ id }-name` }
					label={ __( 'Name', 'kishkin-stocker' ) }
					value={ name }
					onChange={ changeName }
					maxLength={ 200 }
					disabled={ busy }
					help={ shown( 'name' ) || undefined }
					aria-invalid={ !! shown( 'name' ) }
				/>
				<UnitSelect
					units={ units }
					value={ unit }
					onChange={ ( next ) => {
						setUnitTouched( true );
						setUnit( next );
					} }
					disabled={ busy }
					help={ shown( 'unit' ) || undefined }
					invalid={ !! shown( 'unit' ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					id={ `${ id }-stock` }
					className="ks-num"
					label={ sprintf(
						/* translators: %s: unit, for example ml. */
						__( 'In stock now (%s)', 'kishkin-stocker' ),
						unitLabel( unit, units ) || '—'
					) }
					value={ stock }
					onChange={ setStock }
					inputMode="decimal"
					autoComplete="off"
					placeholder="0"
					disabled={ busy }
					help={ shown( 'stock' ) || undefined }
					aria-invalid={ !! shown( 'stock' ) }
				/>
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
						accessibleWhenDisabled
						disabled={ busy }
					>
						{ __( 'Create', 'kishkin-stocker' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
