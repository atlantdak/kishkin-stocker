/**
 * Add-on columns for the Components table (spec §2.4.3.1): applies a `stocker.*.fields` filter to Stocker's
 * DataViews fields, validates what comes back and wraps every add-on cell in an error boundary.
 */

/**
 * External dependencies
 */
import { ErrorBoundary } from '@stocker/ui';

/**
 * Internal dependencies
 */
import { isAddonId } from '../../shared/slot-rules';
import { warnInvalid } from './debug';
import { collectAddonEntries } from './entries';

/**
 * Why an entry cannot become an add-on field, or null when its shape is fine. Id uniqueness and collisions with Stocker's
 * own ids are checked afterwards, across the whole list.
 *
 * @param {*} entry Entry returned by the filter.
 * @return {string|null} The reason, or null.
 */
function shapeProblem( entry ) {
	if ( ! entry || 'object' !== typeof entry ) {
		return 'the entry is not an object';
	}
	if ( ! isAddonId( entry.id ) ) {
		return 'the id must start with a lowercase add-on prefix and an underscore (for example "cm_cost")';
	}
	if ( 'string' !== typeof entry.label || '' === entry.label.trim() ) {
		return 'the label must be a non-empty string';
	}
	if ( 'function' !== typeof entry.render ) {
		return 'render must be a function';
	}
	if (
		undefined !== entry.getValue &&
		'function' !== typeof entry.getValue
	) {
		return 'getValue must be a function';
	}
	return null;
}

// Runs the add-on's `render` as a component, so a throw lands in the boundary and its hooks are legal.
function AddonCell( { render, ...props } ) {
	return render( props );
}

// Only these add-on properties reach DataViews. The rest (`type`, `elements`, `Edit`, `enableGlobalSearch`, …) would
// bring behaviour the REST list cannot back, or let an add-on reshape the table.
function toField( slot, entry ) {
	const field = {
		id: entry.id,
		label: entry.label,
		// The REST list cannot sort, filter or search by add-on data, whatever the add-on asked for.
		enableSorting: false,
		filterBy: false,
		enableGlobalSearch: false,
		render: ( props ) => (
			<ErrorBoundary fallback={ <span className="ks-muted">—</span> }>
				<AddonCell render={ entry.render } { ...props } />
			</ErrorBoundary>
		),
	};

	if ( undefined !== entry.header ) {
		field.header = entry.header;
	}
	if ( undefined !== entry.enableHiding ) {
		field.enableHiding = entry.enableHiding;
	}
	if ( entry.getValue ) {
		// DataViews calls `getValue` outside any boundary, so a throw here would take the whole table down.
		field.getValue = ( props ) => {
			try {
				return entry.getValue( props );
			} catch ( error ) {
				warnInvalid(
					slot,
					`getValue threw "${ error?.message }" for "${ entry.id }"`,
					entry
				);
				return undefined;
			}
		};
	}

	return field;
}

/**
 * Applies a fields filter to Stocker's fields.
 *
 * Stocker's fields come first, exactly as Stocker defined them and in Stocker's order (the filter works on copies, so it cannot
 * remove or alter them; redefining one under its id is dropped with a warning). Valid add-on fields follow in the
 * order the filter returned them. Invalid, reserved and duplicate entries are dropped (logged under `SCRIPT_DEBUG`).
 *
 * @param {string} slot       Filter name.
 * @param {Array}  liteFields Stocker's DataViews fields.
 * @param {Object} context    Passed to the filter: `{ view }`.
 * @return {{fields: Array, addonIds: string[], visibleAddonIds: string[]}} The fields to hand to DataViews, every
 *         add-on field id, and those that belong in the default view.
 */
export function applyFieldsSlot( slot, liteFields, context ) {
	const liteIds = liteFields.map( ( field ) => field.id );
	const unique = collectAddonEntries( {
		slot,
		lite: liteFields,
		context,
		idKey: 'id',
		reserved: liteIds,
		shapeProblem,
	} );

	return {
		fields: [
			...liteFields,
			...unique.map( ( entry ) => toField( slot, entry ) ),
		],
		addonIds: unique.map( ( entry ) => entry.id ),
		visibleAddonIds: unique
			.filter( ( entry ) => true !== entry.hiddenByDefault )
			.map( ( entry ) => entry.id ),
	};
}

/**
 * Adds the add-on columns to a default view. Narrow layouts keep Stocker's columns only.
 *
 * @param {Object}  view     DataViews view built from the URL.
 * @param {Object}  slot     Result of `applyFieldsSlot()`.
 * @param {boolean} isNarrow Whether the layout is narrow.
 * @return {Object} The view, with add-on ids appended to `fields` when they apply.
 */
export function viewWithAddonFields( view, slot, isNarrow ) {
	if ( isNarrow || 0 === slot.visibleAddonIds.length ) {
		return view;
	}

	return { ...view, fields: [ ...view.fields, ...slot.visibleAddonIds ] };
}
