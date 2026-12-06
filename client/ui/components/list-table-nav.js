/**
 * The `tablenav` above a list (UX §9 rule 3), in WP_List_Table's own order: a bulk-actions select with Apply, then one
 * dropdown per filterable field with a Filter button, and the item count on the end. The filters are read off the
 * DataViews `fields` (`filterBy` + `elements`/`getElements`), so every table that already declares its filters gets
 * the same bar; applying writes the DataViews `view.filters`.
 */

/**
 * WordPress dependencies
 */
import { Button, ComboboxControl, Modal } from '@wordpress/components';
import { useRegistry } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { itemsLabel } from './list-table/pager';

const DATE_OPERATORS = [ 'between', 'afterInc', 'beforeInc', 'inThePast' ];

/**
 * Period presets of a date filter (design v2 §1.7): `today` and the last 7, 30 or 90 days are stored on the view as
 * DataViews' `inThePast` operator (`{ value: days, unit: 'days' }`, 0 for today); `custom` is a `between`, `afterInc`
 * or `beforeInc` range of `YYYY-MM-DD` days.
 */
export const PERIOD_DAYS = { today: 0, 7: 7, 30: 30, 90: 90 };

/**
 * The period a date filter describes.
 *
 * @param {Object} filter The `view.filters` entry of the date field, if any.
 * @return {string} `''` (any time), `today`, `7`, `30`, `90` or `custom`.
 */
export function periodOf( filter ) {
	if ( ! filter ) {
		return '';
	}
	if ( 'inThePast' === filter.operator ) {
		const days = Number( filter.value?.value );
		return 0 === days ? 'today' : String( days );
	}
	return 'custom';
}

/**
 * The `{ from, to }` days of a custom range filter.
 *
 * @param {Object} filter The date field's filter.
 * @return {{from: string, to: string}} Days, `''` when open.
 */
export function rangeOf( filter ) {
	if ( 'between' === filter?.operator && Array.isArray( filter.value ) ) {
		return { from: filter.value[ 0 ] ?? '', to: filter.value[ 1 ] ?? '' };
	}
	return {
		from: 'afterInc' === filter?.operator ? filter.value : '',
		to: 'beforeInc' === filter?.operator ? filter.value : '',
	};
}

/**
 * Builds the date field's filter from a period and, for `custom`, its days.
 *
 * @param {string} field  Field id.
 * @param {string} period Period key.
 * @param {string} from   First day (custom).
 * @param {string} to     Last day (custom).
 * @return {Object|null} The filter, or null for any time / an open custom range.
 */
export function periodFilter( field, period, from = '', to = '' ) {
	if ( period in PERIOD_DAYS ) {
		return {
			field,
			operator: 'inThePast',
			value: { value: PERIOD_DAYS[ period ], unit: 'days' },
		};
	}
	if ( 'custom' !== period ) {
		return null;
	}
	if ( from && to ) {
		return { field, operator: 'between', value: [ from, to ] };
	}
	if ( from ) {
		return { field, operator: 'afterInc', value: from };
	}
	return to ? { field, operator: 'beforeInc', value: to } : null;
}

function fieldControl( field ) {
	const operators = field.filterBy?.operators ?? [];

	if (
		false === field.filterBy ||
		field.ksHideFromTablenav ||
		0 === operators.length
	) {
		return null;
	}
	if (
		operators.some( ( operator ) => DATE_OPERATORS.includes( operator ) )
	) {
		return 'date';
	}
	if ( ! operators.includes( 'is' ) ) {
		return null;
	}
	if ( field.elements || field.getElements ) {
		return 'combobox' === field.ksControl ? 'combobox' : 'select';
	}
	return 'integer' === field.type ? 'number' : null;
}

function valueOf( filters, id ) {
	return filters.find( ( filter ) => filter.field === id );
}

function useElements( field ) {
	const [ loaded, setLoaded ] = useState( null );

	useEffect( () => {
		if ( field.elements || ! field.getElements ) {
			return undefined;
		}
		let live = true;
		Promise.resolve( field.getElements() )
			.then( ( elements ) => live && setLoaded( elements ) )
			.catch( () => live && setLoaded( [] ) );
		return () => {
			live = false;
		};
	}, [ field ] );

	return field.elements ?? loaded ?? [];
}

function SelectFilter( { field, value, onChange } ) {
	const elements = useElements( field );
	const allLabel = sprintf(
		/* translators: %s: filter name, for instance Reason. */
		__( 'All: %s', 'kishkin-stocker' ),
		field.label
	);

	return (
		<>
			<label
				className="screen-reader-text"
				htmlFor={ `ks-filter-${ field.id }` }
			>
				{ field.label }
			</label>
			<select
				id={ `ks-filter-${ field.id }` }
				className="ks-select"
				value={ value ?? '' }
				onChange={ ( event ) => onChange( event.target.value ) }
			>
				<option value="">{ allLabel }</option>
				{ elements.map( ( element ) => (
					<option
						key={ element.value }
						value={ String( element.value ) }
					>
						{ element.label }
					</option>
				) ) }
			</select>
		</>
	);
}

// A searchable dropdown for long lists (products with their SKU).
function ComboFilter( { field, value, onChange } ) {
	const elements = useElements( field );

	return (
		<div className="ks-combo-filter">
			<ComboboxControl
				__next40pxDefaultSize={ false }
				__nextHasNoMarginBottom
				hideLabelFromVision
				label={ field.label }
				placeholder={ field.filterPlaceholder ?? field.label }
				value={ undefined === value ? null : String( value ) }
				options={ elements.map( ( element ) => ( {
					value: String( element.value ),
					label: element.label,
				} ) ) }
				onChange={ ( next ) => onChange( next ?? '' ) }
			/>
		</div>
	);
}

// One Period select (Today, 7, 30, 90 days, Custom…); Custom reveals the two day inputs inline.
function PeriodFilter( { field, filter, onChange } ) {
	const stored = periodOf( filter );
	const [ custom, setCustom ] = useState( 'custom' === stored );
	const period = custom ? 'custom' : stored;
	const { from, to } = rangeOf( filter );
	const id = `ks-period-${ field.id }`;

	return (
		<span className="ks-daterange">
			<label className="screen-reader-text" htmlFor={ id }>
				{ __( 'Period', 'kishkin-stocker' ) }
			</label>
			<select
				id={ id }
				className="ks-select"
				value={ period }
				onChange={ ( event ) => {
					const next = event.target.value;
					setCustom( 'custom' === next );
					onChange( periodFilter( field.id, next, from, to ) );
				} }
			>
				<option value="">
					{ __( 'Any time', 'kishkin-stocker' ) }
				</option>
				<option value="today">
					{ __( 'Today', 'kishkin-stocker' ) }
				</option>
				<option value="7">
					{ __( 'Last 7 days', 'kishkin-stocker' ) }
				</option>
				<option value="30">
					{ __( 'Last 30 days', 'kishkin-stocker' ) }
				</option>
				<option value="90">
					{ __( 'Last 90 days', 'kishkin-stocker' ) }
				</option>
				<option value="custom">
					{ __( 'Custom…', 'kishkin-stocker' ) }
				</option>
			</select>
			{ 'custom' === period && (
				<>
					<label
						className="ks-daterange__field"
						htmlFor={ `ks-from-${ field.id }` }
					>
						<span>{ __( 'From', 'kishkin-stocker' ) }</span>
						<input
							id={ `ks-from-${ field.id }` }
							type="date"
							className="ks-input"
							value={ from }
							onChange={ ( event ) =>
								onChange(
									periodFilter(
										field.id,
										'custom',
										event.target.value,
										to
									)
								)
							}
						/>
					</label>
					<label
						className="ks-daterange__field"
						htmlFor={ `ks-to-${ field.id }` }
					>
						<span>{ __( 'To', 'kishkin-stocker' ) }</span>
						<input
							id={ `ks-to-${ field.id }` }
							type="date"
							className="ks-input"
							value={ to }
							onChange={ ( event ) =>
								onChange(
									periodFilter(
										field.id,
										'custom',
										from,
										event.target.value
									)
								)
							}
						/>
					</label>
				</>
			) }
		</span>
	);
}

function BulkModal( { action, items, onClose } ) {
	const { RenderModal } = action;

	return (
		<Modal
			title={ action.modalHeader ?? action.label }
			onRequestClose={ onClose }
			size="medium"
			focusOnMount="firstContentElement"
		>
			<RenderModal
				items={ items }
				closeModal={ onClose }
				onActionPerformed={ () => {} }
			/>
		</Modal>
	);
}

/**
 * Whether a table has anything for the tablenav besides the count (bulk actions or filters); without, the search box
 * and the count share one row.
 *
 * @param {Array} fields  DataViews fields.
 * @param {Array} actions DataViews actions.
 */
export function hasListControls( fields = [], actions = [] ) {
	return (
		actions.some( ( action ) => action.supportsBulk ) ||
		fields.some( ( field ) => null !== fieldControl( field ) )
	);
}

export default function ListTableNav( {
	fields = [],
	view,
	onChangeView,
	actions = [],
	data = [],
	selection = [],
	onChangeSelection,
	totalItems = 0,
	getItemId,
	pager = null,
	children = null,
	onClearFilters = null,
} ) {
	const registry = useRegistry();
	const bulk = useMemo(
		() => actions.filter( ( action ) => action.supportsBulk ),
		[ actions ]
	);
	const controls = useMemo(
		() =>
			fields
				.map( ( field ) => ( { field, kind: fieldControl( field ) } ) )
				// In the order the fields declare them.
				.filter( ( control ) => control.kind ),
		[ fields ]
	);
	const current = JSON.stringify( view.filters ?? [] );
	const filtered = ( view.filters ?? [] ).some( ( filter ) =>
		controls.some( ( control ) => control.field.id === filter.field )
	);
	const [ draft, setDraft ] = useState( () => view.filters ?? [] );
	const [ bulkId, setBulkId ] = useState( '' );
	const [ modal, setModal ] = useState( null );

	useEffect( () => {
		setDraft( JSON.parse( current ) );
	}, [ current ] );

	const setDraftValue = ( id, filter ) =>
		setDraft( ( previous ) => [
			...previous.filter( ( entry ) => entry.field !== id ),
			...( filter ? [ filter ] : [] ),
		] );

	const apply = ( event ) => {
		event.preventDefault();
		onChangeView( { ...view, filters: draft, page: 1 } );
	};

	const selected = data.filter( ( item ) =>
		selection.includes( getItemId( item ) )
	);
	const action = bulk.find( ( entry ) => entry.id === bulkId );
	const eligible = action
		? selected.filter(
				( item ) => ! action.isEligible || action.isEligible( item )
			)
		: [];

	const runBulk = ( event ) => {
		event.preventDefault();
		if ( ! action || 0 === eligible.length ) {
			return;
		}
		if ( action.RenderModal ) {
			setModal( { action, items: eligible } );
			return;
		}
		action.callback?.( eligible, {
			registry,
			onActionPerformed: () => {},
		} );
	};

	const count = pager ?? (
		<div className="displaying-num">{ itemsLabel( totalItems ) }</div>
	);

	if ( 0 === bulk.length && 0 === controls.length ) {
		return (
			<div className="tablenav top ks-tablenav">
				{ children }
				{ count }
			</div>
		);
	}

	return (
		<div className="tablenav top ks-tablenav">
			{ bulk.length > 0 && (
				<form
					className="alignleft actions bulkactions"
					onSubmit={ runBulk }
				>
					<label
						className="screen-reader-text"
						htmlFor="ks-bulk-action"
					>
						{ __( 'Select bulk action', 'kishkin-stocker' ) }
					</label>
					<select
						id="ks-bulk-action"
						className="ks-select"
						value={ bulkId }
						onChange={ ( event ) =>
							setBulkId( event.target.value )
						}
					>
						<option value="">
							{ __( 'Bulk actions', 'kishkin-stocker' ) }
						</option>
						{ bulk.map( ( entry ) => (
							<option key={ entry.id } value={ entry.id }>
								{ 'function' === typeof entry.label
									? entry.label( selected )
									: entry.label }
							</option>
						) ) }
					</select>
					<Button
						size="compact"
						variant="secondary"
						type="submit"
						disabled={ ! action || 0 === eligible.length }
					>
						{ __( 'Apply', 'kishkin-stocker' ) }
					</Button>
				</form>
			) }
			{ controls.length > 0 && (
				<form className="alignleft actions" onSubmit={ apply }>
					{ controls.map( ( { field, kind } ) => {
						const entry = valueOf( draft, field.id );
						const setIs = ( value ) =>
							setDraftValue(
								field.id,
								'' === value
									? null
									: {
											field: field.id,
											operator: 'is',
											value:
												'integer' === field.type
													? Number( value )
													: value,
										}
							);
						if ( 'select' === kind ) {
							return (
								<SelectFilter
									key={ field.id }
									field={ field }
									value={ entry?.value }
									onChange={ setIs }
								/>
							);
						}
						if ( 'combobox' === kind ) {
							return (
								<ComboFilter
									key={ field.id }
									field={ field }
									value={ entry?.value }
									onChange={ setIs }
								/>
							);
						}
						if ( 'number' === kind ) {
							const label = field.filterLabel ?? field.label;
							return (
								<label
									key={ field.id }
									className="ks-tablenav__field"
									htmlFor={ `ks-filter-${ field.id }` }
								>
									<span>{ label }</span>
									<input
										id={ `ks-filter-${ field.id }` }
										type="number"
										min="1"
										className="ks-input ks-input--narrow"
										value={ entry?.value ?? '' }
										onChange={ ( event ) =>
											setIs( event.target.value )
										}
									/>
								</label>
							);
						}
						return (
							<PeriodFilter
								// Remounts when the applied filters change, so a cleared view leaves Custom.
								key={ `${ field.id }-${ current }` }
								field={ field }
								filter={ entry }
								onChange={ ( filter ) =>
									setDraftValue( field.id, filter )
								}
							/>
						);
					} ) }
					<Button size="compact" variant="secondary" type="submit">
						{ __( 'Filter', 'kishkin-stocker' ) }
					</Button>
					{ filtered && onClearFilters && (
						<Button
							variant="link"
							className="ks-tablenav__clear"
							onClick={ onClearFilters }
						>
							{ __( 'Clear filters', 'kishkin-stocker' ) }
						</Button>
					) }
				</form>
			) }
			{ count }
			{ modal && (
				<BulkModal
					action={ modal.action }
					items={ modal.items }
					onClose={ () => {
						setModal( null );
						onChangeSelection?.( [] );
						setBulkId( '' );
					} }
				/>
			) }
		</div>
	);
}
