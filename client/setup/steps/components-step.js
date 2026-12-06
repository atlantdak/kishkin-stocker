/**
 * Step 1 (UX §6): "What do you make products from?" A quick-entry table (Name, Measured in, In stock) with three empty
 * rows and "Add row", and the perfume example as a shortcut. "Next" creates the filled rows.
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { guessUnit } from '../../shared/unit-guess';
import UnitSelect from '../../shared/unit-select';
import { parseAmount } from '../../shared/units';
import { createItem } from '../api';

const emptyRow = () => ( {
	name: '',
	unit: '',
	unitTouched: false,
	stock: '',
} );

export const initialRows = () => [ emptyRow(), emptyRow(), emptyRow() ];

const filled = ( row ) => '' !== row.name.trim() || '' !== row.stock.trim();

/**
 * Checks the rows. A row with a stock but no name, or an amount that does not parse, is an error; an empty row is
 * ignored.
 *
 * @param {Array} rows  The table rows.
 * @param {Array} units Unit catalog.
 * @return {Array} Per row: `{ row, name, unit, stock, errors }` for each filled row.
 */
export function checkRows( rows, units ) {
	return rows.filter( filled ).map( ( row ) => {
		const name = row.name.trim();
		const unit = '' === row.unit.trim() ? 'pcs' : row.unit.trim();
		const stock =
			'' === row.stock.trim()
				? { value: '0', error: null }
				: parseAmount( row.stock, unit, units, {
						sign: 'nonnegative',
						name,
					} );

		return {
			row,
			name,
			unit,
			stock: stock.value,
			errors: {
				name:
					'' === name ? __( 'Enter a name.', 'kishkin-stocker' ) : '',
				stock: stock.error?.message ?? '',
			},
		};
	} );
}

export default function ComponentsStep( {
	boot,
	hasMaterials,
	onLoadExample,
	onDone,
	registerNext,
} ) {
	const units = boot.units;
	const [ rows, setRows ] = useState( initialRows );
	const [ submitted, setSubmitted ] = useState( false );
	const [ failure, setFailure ] = useState( '' );

	// A row that was saved keeps its component's ID and is locked, so a retry after a later row failed only sends
	// the rows that are still missing.
	const update = ( index, patch ) =>
		setRows( ( current ) =>
			current.map( ( row, position ) =>
				position === index && ! row.savedId ? { ...row, ...patch } : row
			)
		);

	registerNext( async () => {
		setSubmitted( true );
		setFailure( '' );
		const checked = checkRows( rows, units );

		if (
			checked.some( ( entry ) => entry.errors.name || entry.errors.stock )
		) {
			return false;
		}

		if ( 0 === checked.length && ! hasMaterials ) {
			setFailure(
				__(
					'Add at least one material, or load the example.',
					'kishkin-stocker'
				)
			);
			return false;
		}

		try {
			for ( const entry of checked ) {
				if ( entry.row.savedId ) {
					continue;
				}

				const created = await createItem( {
					name: entry.name,
					unit: entry.unit,
					stock: entry.stock,
				} );
				const saved = entry.row;

				setRows( ( current ) =>
					current.map( ( row ) =>
						row === saved ? { ...row, savedId: created.id } : row
					)
				);
			}
		} catch ( error ) {
			setFailure(
				'string' === typeof error?.message
					? error.message
					: __(
							'A material couldn’t be saved. Try again.',
							'kishkin-stocker'
						)
			);
			return false;
		}

		onDone( checked.length );
		return true;
	} );

	return (
		<div className="ks-wizard__step">
			<h2>
				{ __( 'What do you make products from?', 'kishkin-stocker' ) }
			</h2>
			<p className="description">
				{ __(
					'List your materials: everything a product is made of. Oil in ml, bottles in pcs.',
					'kishkin-stocker'
				) }
			</p>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			<table className="ks-wizard__table">
				<thead>
					<tr>
						<th scope="col">{ __( 'Name', 'kishkin-stocker' ) }</th>
						<th scope="col">
							{ __( 'Measured in', 'kishkin-stocker' ) }
						</th>
						<th scope="col">
							{ __( 'In stock', 'kishkin-stocker' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row, index ) => {
						const entry = checkRows( [ row ], units )[ 0 ];
						const unit = '' === row.unit ? 'pcs' : row.unit;

						return (
							<tr key={ index }>
								<td
									data-label={ __(
										'Name',
										'kishkin-stocker'
									) }
								>
									<TextControl
										__next40pxDefaultSize
										__nextHasNoMarginBottom
										label={ sprintf(
											/* translators: %d: row number. */
											__(
												'Name, row %d',
												'kishkin-stocker'
											),
											index + 1
										) }
										hideLabelFromVision
										disabled={ !! row.savedId }
										value={ row.name }
										onChange={ ( name ) =>
											update( index, {
												name,
												unit: row.unitTouched
													? row.unit
													: ( guessUnit(
															name,
															units
														) ?? '' ),
											} )
										}
										help={
											submitted && entry?.errors.name
												? entry.errors.name
												: undefined
										}
									/>
								</td>
								<td
									data-label={ __(
										'Measured in',
										'kishkin-stocker'
									) }
								>
									<UnitSelect
										units={ units }
										disabled={ !! row.savedId }
										value={ unit }
										label={ sprintf(
											/* translators: %d: row number. */
											__(
												'Measured in, row %d',
												'kishkin-stocker'
											),
											index + 1
										) }
										onChange={ ( next ) =>
											update( index, {
												unit: next,
												unitTouched: true,
											} )
										}
									/>
								</td>
								<td
									data-label={ __(
										'In stock',
										'kishkin-stocker'
									) }
								>
									<TextControl
										__next40pxDefaultSize
										__nextHasNoMarginBottom
										label={ sprintf(
											/* translators: %d: row number. */
											__(
												'In stock, row %d',
												'kishkin-stocker'
											),
											index + 1
										) }
										hideLabelFromVision
										className="ks-num"
										disabled={ !! row.savedId }
										inputMode="decimal"
										value={ row.stock }
										onChange={ ( stock ) =>
											update( index, { stock } )
										}
										help={
											submitted && entry?.errors.stock
												? entry.errors.stock
												: undefined
										}
									/>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
			<div className="ks-wizard__actions-row">
				<Button
					variant="secondary"
					onClick={ () =>
						setRows( ( current ) => [ ...current, emptyRow() ] )
					}
				>
					{ __( 'Add row', 'kishkin-stocker' ) }
				</Button>
				<Button variant="link" onClick={ onLoadExample }>
					{ __( 'Load perfume example', 'kishkin-stocker' ) }
				</Button>
			</div>
		</div>
	);
}
