/**
 * The item details form card: name, SKU, unit, reorder level, status and notes (prototype `renderItem()` details
 * form).
 */

/**
 * External dependencies
 */
import { Card, AlertIcon } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import {
	BaseControl,
	SelectControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import UnitSelect from '../../../shared/unit-select';
import { unitLabel } from '../../../shared/units';
import { ItemFormFields } from '../../slots/item-form';
import { fieldMessage } from './item-form';

// Low stock threshold with the material's unit as a suffix inside the field ("[100 | ml]", design v2 §3.3).
function ThresholdField( {
	id,
	value,
	onChange,
	unit,
	disabled,
	invalid,
	help,
} ) {
	return (
		<BaseControl
			__nextHasNoMarginBottom
			id={ id }
			label={ __( 'Low stock threshold', 'kishkin-stocker' ) }
			help={ help }
			className="ks-w-s"
		>
			<span className="ks-unit-input">
				<input
					id={ id }
					type="text"
					inputMode="decimal"
					className="components-text-control__input ks-num"
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
					disabled={ disabled }
					aria-invalid={ invalid }
					aria-describedby={
						[ unit && `${ id }__unit`, help && `${ id }__help` ]
							.filter( Boolean )
							.join( ' ' ) || undefined
					}
				/>
				{ unit && (
					<span
						id={ `${ id }__unit` }
						className="ks-unit-input__suffix"
					>
						{ unit }
					</span>
				) }
			</span>
		</BaseControl>
	);
}

export default function DetailsCard( {
	draft,
	errors,
	onChange,
	units,
	isNew,
	disabled,
	linked = false,
	item = null,
	addonFields = [],
	addonErrors = {},
	onAddonChange = () => {},
} ) {
	const thresholdId = `ks-low-stock-${ useId() }`;
	const unitCodes = units.map( ( unit ) => unit.code );
	const unitLocked = !! item?.unit_locked;
	const custom = ! unitCodes.includes( draft.unit ) && '' !== draft.unit;
	const set = ( key ) => ( value ) =>
		onChange( { ...draft, [ key ]: value } );
	const wrap = ( field, extra = '' ) =>
		`ks-field${ errors[ field ] ? ' ks-field--invalid' : '' }${ extra }`;
	const help = ( field, fallback = undefined ) =>
		errors[ field ] ? (
			<span className="ks-field-error">
				<AlertIcon size={ 16 } />
				{ fieldMessage( field, errors[ field ] ) }
			</span>
		) : (
			fallback
		);
	const common = {
		__next40pxDefaultSize: true,
		__nextHasNoMarginBottom: true,
		disabled,
	};

	let unitHelp;
	if ( linked ) {
		unitHelp = __( 'Follows the product.', 'kishkin-stocker' );
	} else if ( unitLocked ) {
		unitHelp = __(
			'Unit is locked: the material is used in recipes or has stock history.',
			'kishkin-stocker'
		);
	} else if ( custom ) {
		unitHelp = undefined;
	} else {
		unitHelp = help(
			'unit',
			isNew
				? undefined
				: __(
						'Changing the unit doesn’t convert amounts.',
						'kishkin-stocker'
					)
		);
	}

	return (
		<Card
			className="ks-detail__details"
			title={ __( 'Details', 'kishkin-stocker' ) }
			help={ __(
				'Name and SKU appear in orders, stock history and exports.',
				'kishkin-stocker'
			) }
		>
			<div className="ks-card__body--form ks-form ks-form--details">
				<div className={ wrap( 'name', ' is-wide' ) }>
					<TextControl
						{ ...common }
						className="ks-w-l"
						label={ __( 'Name', 'kishkin-stocker' ) }
						value={ draft.name }
						onChange={ set( 'name' ) }
						placeholder={ __(
							'For example: Linen fabric, natural',
							'kishkin-stocker'
						) }
						help={
							linked
								? __(
										'Follows the product.',
										'kishkin-stocker'
									)
								: help( 'name' )
						}
						aria-invalid={ !! errors.name }
						maxLength={ 200 }
						readOnly={ linked }
					/>
				</div>
				<div className={ wrap( 'sku' ) }>
					<TextControl
						{ ...common }
						className="ks-w-m ks-mono"
						label={ __( 'SKU', 'kishkin-stocker' ) }
						value={ draft.sku }
						onChange={ set( 'sku' ) }
						help={ help(
							'sku',
							__( 'Optional. Must be unique.', 'kishkin-stocker' )
						) }
						aria-invalid={ !! errors.sku }
						maxLength={ 100 }
					/>
				</div>
				<div className={ wrap( 'unit' ) }>
					<UnitSelect
						units={ units }
						value={ draft.unit }
						onChange={ set( 'unit' ) }
						label={ __( 'Unit', 'kishkin-stocker' ) }
						className="ks-w-s"
						disabled={ disabled || linked || unitLocked }
						help={ unitHelp }
						customHelp={ help(
							'unit',
							__(
								'For example: roll, sheet, pack.',
								'kishkin-stocker'
							)
						) }
						invalid={ !! errors.unit }
					/>
				</div>
				<div className={ wrap( 'low_stock' ) }>
					<ThresholdField
						id={ thresholdId }
						value={ draft.low_stock }
						onChange={ set( 'low_stock' ) }
						unit={
							draft.unit ? unitLabel( draft.unit, units ) : ''
						}
						disabled={ disabled }
						invalid={ !! errors.low_stock }
						help={ help(
							'low_stock',
							__(
								'Marked “Low” at or below this amount. Leave empty for no low stock threshold.',
								'kishkin-stocker'
							)
						) }
					/>
				</div>
				{ ! linked && (
					<div className="ks-field">
						<SelectControl
							{ ...common }
							className="ks-w-s"
							label={ __( 'Status', 'kishkin-stocker' ) }
							value={ draft.status }
							onChange={ set( 'status' ) }
							options={ [
								{
									value: 'active',
									label: __( 'Active', 'kishkin-stocker' ),
								},
								{
									value: 'archived',
									label: __( 'Archived', 'kishkin-stocker' ),
								},
							] }
						/>
					</div>
				) }
				<div className={ wrap( 'notes', ' is-wide' ) }>
					<TextareaControl
						__nextHasNoMarginBottom
						disabled={ disabled }
						className="ks-w-l"
						label={ __( 'Notes', 'kishkin-stocker' ) }
						value={ draft.notes }
						onChange={ set( 'notes' ) }
						rows={ 3 }
						help={ help( 'notes' ) }
					/>
				</div>
				<ItemFormFields
					fields={ addonFields }
					extra={ draft.extra }
					errors={ addonErrors }
					item={ item }
					disabled={ disabled }
					onChange={ onAddonChange }
				/>
			</div>
		</Card>
	);
}
