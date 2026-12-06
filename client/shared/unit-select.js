/**
 * "Measured in" control: the catalog grouped as Count, Mass, Volume and Length, then a custom label (UX §4, R10).
 * A stored unit that is not in the catalog counts as custom and shows its own text field.
 */

/**
 * WordPress dependencies
 */
import { SelectControl, TextControl } from '@wordpress/components';
import { useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const CUSTOM = '__custom';

/**
 * Catalog groups in display order. `set` is a count too (it does not convert to `pcs`, but it is not a measure).
 *
 * @return {Array<{key: string, groups: string[], label: string}>} Option groups.
 */
function optionGroups() {
	return [
		{
			key: 'count',
			groups: [ 'count', 'set' ],
			label: __( 'Count', 'kishkin-stocker' ),
		},
		{
			key: 'mass',
			groups: [ 'mass' ],
			label: __( 'Mass', 'kishkin-stocker' ),
		},
		{
			key: 'volume',
			groups: [ 'volume' ],
			label: __( 'Volume', 'kishkin-stocker' ),
		},
		{
			key: 'length',
			groups: [ 'length' ],
			label: __( 'Length', 'kishkin-stocker' ),
		},
	];
}

/**
 * @param {Object}   props
 * @param {Array}    props.units       Catalog from the boot payload.
 * @param {string}   props.value       Stored unit (a catalog code or a custom label).
 * @param {Function} props.onChange    Called with the new stored unit; `''` while a custom label is still empty.
 * @param {string}   props.label       Label of the select.
 * @param {boolean}  props.disabled    Disables both controls.
 * @param {*}        props.help        Help or error shown under the select.
 * @param {string}   props.className   Class of both controls.
 * @param {string}   props.customLabel Label of the custom text field.
 * @param {*}        props.customHelp  Help shown under the custom text field.
 * @param {boolean}  props.invalid     Marks the custom field invalid.
 */
export default function UnitSelect( {
	units,
	value,
	onChange,
	label = __( 'Measured in', 'kishkin-stocker' ),
	disabled = false,
	help,
	className = '',
	customLabel = __( 'Custom unit', 'kishkin-stocker' ),
	customHelp,
	invalid = false,
} ) {
	// `custom` is derived, not tracked on its own: an explicit "Custom label…" choice turns it on, but as soon as the
	// value resyncs to a listed unit (Cancel, save, an external reset) it turns back off, instead of the select
	// showing "Custom label…" for a value it no longer matches.
	const [ explicitCustom, setExplicitCustom ] = useState( false );
	// The DataViews build carries its own copy of the components, whose generated control ids (`inspector-select-
	// control-0`) collide with ours on a screen that has a table; an explicit id keeps each label on its own control.
	const id = useId();
	const known = units.some( ( unit ) => unit.code === value );
	const custom = ! known && ( explicitCustom || '' !== value );

	return (
		<>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				id={ `${ id }-unit` }
				className={ className }
				label={ label }
				value={ custom ? CUSTOM : value }
				onChange={ ( next ) => {
					setExplicitCustom( CUSTOM === next );
					onChange( CUSTOM === next ? '' : next );
				} }
				disabled={ disabled }
				help={ help }
			>
				{ optionGroups().map( ( group ) => (
					<optgroup key={ group.key } label={ group.label }>
						{ units
							.filter( ( unit ) =>
								group.groups.includes( unit.group )
							)
							.map( ( unit ) => (
								<option key={ unit.code } value={ unit.code }>
									{ unit.label }
								</option>
							) ) }
					</optgroup>
				) ) }
				<option value={ CUSTOM }>
					{ __( 'Custom label…', 'kishkin-stocker' ) }
				</option>
			</SelectControl>
			{ custom && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					id={ `${ id }-custom` }
					className={ className }
					label={ customLabel }
					value={ value }
					onChange={ onChange }
					maxLength={ 32 }
					disabled={ disabled }
					help={ customHelp }
					aria-invalid={ invalid }
				/>
			) }
		</>
	);
}
