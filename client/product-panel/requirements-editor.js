/**
 * The recipe table (UX §3.1): Component, Amount with its unit (typed in a compatible unit it is converted), In stock,
 * Enough for, remove. A new row can create the component on the spot with the shared "Create material" popover.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, TextControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import CreateComponent from '../ui/components/create-component';
import { useLastUnit } from '../shared/last-unit';
import { formatQuantity } from '../shared/quantity';
import { formatAmount, parseAmount, unitLabel } from '../shared/units';
import ItemSearch from './item-search';

// The text behind an amount field: what the person typed, else the stored quantity.
const textOf = ( line ) => line.text ?? line.quantity;

function AmountField( { line, item, units, onChange } ) {
	const unit = item?.unit ?? '';
	const text = textOf( line );
	const result =
		item && '' !== text.trim()
			? parseAmount( text, unit, units, {
					sign: 'positive',
					name: item.name,
				} )
			: null;
	const error = result?.error?.message ?? '';
	const converted =
		result && ! result.error && result.value !== text.trim()
			? result.display
			: '';
	let help;

	if ( error ) {
		help = <span className="ks-field-error">{ error }</span>;
	} else if ( converted ) {
		help = sprintf(
			/* translators: %s: the typed amount in the component's unit, for example 500 ml. */
			__( '= %s', 'kishkin-stocker' ),
			converted
		);
	}

	return (
		<div className={ `ks-amount${ item ? ' has-unit' : '' }` }>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: 1: component name, 2: unit. */
					__( 'Amount of %1$s (%2$s)', 'kishkin-stocker' ),
					item?.name ?? __( 'Choose a material', 'kishkin-stocker' ),
					unitLabel( unit, units )
				) }
				hideLabelFromVision
				className="ks-num"
				value={ text }
				inputMode="decimal"
				autoComplete="off"
				onChange={ ( next ) => {
					// Typed in a compatible unit ("0,5 l") it becomes the component's unit; what does not parse stores
					// nothing, so the preview and the save both treat the row as invalid until it is fixed.
					const parsed = item
						? parseAmount( next, unit, units, {
								sign: 'positive',
								name: item.name,
							} )
						: null;

					onChange( {
						text: next,
						quantity: parsed ? ( parsed.value ?? '' ) : next,
					} );
				} }
				aria-invalid={ !! error }
				help={ help }
			/>
			{ item && (
				<span className="ks-amount__unit" aria-hidden="true">
					{ unitLabel( unit, units ) }
				</span>
			) }
		</div>
	);
}

export default function RequirementsEditor( {
	lines,
	itemsById,
	preview,
	onChange,
	onKnownItem,
	globals,
	readOnly = false,
} ) {
	const units = globals.units ?? [];
	const { lastUnit, rememberUnit } = useLastUnit();
	const [ creating, setCreating ] = useState( null );
	const [ focusRow, setFocusRow ] = useState( null );
	const table = useRef( null );
	const used = lines.map( ( line ) => line.item_id );
	const update = ( index, patch ) =>
		onChange(
			lines.map( ( line, position ) =>
				position === index ? { ...line, ...patch } : line
			)
		);

	// After a component was created for a row, the cursor goes to that row's amount.
	useEffect( () => {
		if ( null === focusRow ) {
			return;
		}

		table.current
			?.querySelector( `[data-amount-row="${ focusRow }"] input` )
			?.focus();
		setFocusRow( null );
	}, [ focusRow, lines ] );

	const create = async ( { name, unit, stock } ) => {
		const index = creating.index;
		const created = await apiFetch( {
			path: `/${ globals.restNamespace }/items`,
			method: 'POST',
			data: { name, unit, stock },
		} );

		rememberUnit( unit );
		onKnownItem( created );
		update( index, { item_id: created.id } );
		setFocusRow( index );
	};

	return (
		<div className="ks-bom-wrap" ref={ table }>
			<table className="ks-bom">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Material', 'kishkin-stocker' ) }
						</th>
						<th scope="col" className="ks-bom__amount">
							{ __( 'Amount', 'kishkin-stocker' ) }
						</th>
						<th scope="col" className="ks-col-num">
							{ __( 'In stock', 'kishkin-stocker' ) }
						</th>
						<th scope="col" className="ks-col-num">
							{ __( 'Enough for', 'kishkin-stocker' ) }
						</th>
						{ ! readOnly && (
							<th scope="col" className="ks-bom__remove">
								<span className="screen-reader-text">
									{ __( 'Remove', 'kishkin-stocker' ) }
								</span>
							</th>
						) }
					</tr>
				</thead>
				<tbody>
					{ lines.map( ( line, index ) => {
						const item = itemsById[ line.item_id ];
						const row = preview.rows[ index ];
						const limits =
							! preview.invalid &&
							preview.bottleneckItemId === line.item_id &&
							lines.length > 1;
						const name =
							item?.name ??
							__( 'Choose a material', 'kishkin-stocker' );
						return (
							<tr
								key={ `${ line.item_id }-${ index }` }
								className={
									limits ? 'is-bottleneck' : undefined
								}
							>
								<td className="ks-bom__item">
									{ readOnly ? (
										<span>{ name }</span>
									) : (
										<ItemSearch
											label={ __(
												'Material',
												'kishkin-stocker'
											) }
											value={ line.item_id }
											known={ Object.values( itemsById ) }
											exclude={ used }
											restNamespace={
												globals.restNamespace
											}
											onSelect={ ( selected ) => {
												onKnownItem( selected );
												update( index, {
													item_id: selected.id,
												} );
												setFocusRow( index );
											} }
											onCreate={ ( text, anchor ) =>
												setCreating( {
													index,
													name: text,
													anchor,
												} )
											}
										/>
									) }
									{ ! readOnly && ! item && (
										<span className="ks-field-error">
											{ __(
												'Choose a material, or this row won’t be saved.',
												'kishkin-stocker'
											) }
										</span>
									) }
								</td>
								<td
									className="ks-bom__amount"
									data-amount-row={ index }
									data-label={ __(
										'Amount',
										'kishkin-stocker'
									) }
								>
									{ readOnly ? (
										<span className="ks-num">
											{ formatAmount(
												line.quantity,
												item?.unit ?? '',
												undefined,
												units
											) }
										</span>
									) : (
										<AmountField
											line={ line }
											item={ item }
											units={ units }
											onChange={ ( patch ) =>
												update( index, patch )
											}
										/>
									) }
								</td>
								<td
									className="ks-col-num"
									data-label={ __(
										'In stock',
										'kishkin-stocker'
									) }
								>
									{ item ? (
										<a
											className="ks-num ks-link ks-link--plain"
											href={ `${ globals.itemUrl }${ item.id }` }
											aria-label={ sprintf(
												/* translators: %s: component name. */
												__(
													'Open %s',
													'kishkin-stocker'
												),
												name
											) }
										>
											{ formatAmount(
												item.stock,
												item.unit,
												undefined,
												units
											) }
										</a>
									) : (
										<span className="ks-num">—</span>
									) }
								</td>
								<td
									className="ks-col-num"
									data-label={ __(
										'Enough for',
										'kishkin-stocker'
									) }
								>
									<span className="ks-num">
										{ row?.valid
											? formatQuantity(
													String( row.enough_for )
												)
											: '—' }
									</span>
									{ limits && (
										<span className="ks-limits-pill">
											{ __(
												'Limits',
												'kishkin-stocker'
											) }
										</span>
									) }
								</td>
								{ ! readOnly && (
									<td className="ks-bom__remove">
										<Button
											icon="trash"
											isDestructive
											size="compact"
											label={ sprintf(
												/* translators: %s: stock item name. */
												__(
													'Remove %s',
													'kishkin-stocker'
												),
												name
											) }
											onClick={ () =>
												onChange(
													lines.filter(
														( _, position ) =>
															position !== index
													)
												)
											}
										/>
									</td>
								) }
							</tr>
						);
					} ) }
				</tbody>
			</table>
			{ creating && (
				<CreateComponent
					anchor={ creating.anchor }
					units={ units }
					initialName={ creating.name }
					initialUnit={ lastUnit }
					onSubmit={ create }
					onClose={ () => setCreating( null ) }
					errorText={ ( failure ) =>
						'string' === typeof failure?.message
							? failure.message
							: ''
					}
				/>
			) }
		</div>
	);
}
