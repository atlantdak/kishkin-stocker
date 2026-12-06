/**
 * Add-on fields for the stock item form (spec §2.4.5): applies the `stocker.itemForm.fields` filter, validates what
 * comes back and offers the helpers the item screen needs to keep the values in its draft, validate them, send them
 * as REST additional fields and place server errors. Every call into add-on code is guarded, so a broken add-on field
 * never breaks the form.
 */

/**
 * External dependencies
 */
import { AlertIcon, ErrorBoundary, fieldErrorMessages } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { isAddonId, uniqueBy } from '../../shared/slot-rules';
import { ITEM_FORM_FIELDS_FILTER } from '../extension';
import { warnInvalid } from './debug';
import { collectAddonEntries } from './entries';

// Response keys of the items endpoint (`ItemsController` schema properties plus `EXTRA_KEYS`): the server ignores an
// additional field that reuses one, so an add-on field may not name one as its REST field.
const LITE_REST_FIELDS = [
	'id',
	'name',
	'sku',
	'unit',
	'stock',
	'low_stock',
	'status',
	'stock_state',
	'notes',
	'created_at',
	'updated_at',
	'product_id',
	'products_count',
	'product',
	'held',
	'available',
	'consumed_30d',
	'unit_locked',
];

const OPTIONAL_FUNCTIONS = [ 'validate', 'toRequest', 'hidden' ];

/**
 * Why an entry cannot become an add-on form field, or null when its shape is fine.
 *
 * @param {*} entry Entry returned by the filter.
 * @return {string|null} The reason, or null.
 */
function shapeProblem( entry ) {
	if ( ! entry || 'object' !== typeof entry ) {
		return 'the entry is not an object';
	}
	if ( ! isAddonId( entry.id ) ) {
		return 'the id must start with a lowercase add-on prefix and an underscore (for example "cm_unit_cost")';
	}
	if ( ! isAddonId( entry.restField ) ) {
		return 'restField must start with a lowercase add-on prefix and an underscore (for example "cm_unit_cost")';
	}
	if ( LITE_REST_FIELDS.includes( entry.restField ) ) {
		return 'restField belongs to Stocker and cannot be redefined';
	}
	if ( 'string' !== typeof entry.label || '' === entry.label.trim() ) {
		return 'the label must be a non-empty string';
	}
	if ( 'function' !== typeof entry.initial ) {
		return 'initial must be a function';
	}
	if ( 'function' !== typeof entry.render ) {
		return 'render must be a function';
	}
	const wrong = OPTIONAL_FUNCTIONS.find(
		( name ) =>
			undefined !== entry[ name ] && 'function' !== typeof entry[ name ]
	);
	return wrong ? `${ wrong } must be a function` : null;
}

// Calls add-on code that returns a value, falling back (and warning under SCRIPT_DEBUG) when it throws.
function guarded( entry, name, args, fallback ) {
	try {
		return entry[ name ]( ...args );
	} catch ( error ) {
		warnInvalid(
			ITEM_FORM_FIELDS_FILTER,
			`${ name } threw "${ error?.message }" for "${ entry.id }"`,
			entry
		);
		return fallback;
	}
}

// Only these add-on properties reach the screen. `render` stays the add-on's own function, so the component type is
// stable for as long as the add-on keeps handing back the same function.
function toField( entry ) {
	return {
		id: entry.id,
		restField: entry.restField,
		label: entry.label,
		render: entry.render,
		initial: ( item ) => {
			const value = guarded( entry, 'initial', [ item ], '' );
			return 'string' === typeof value ? value : '';
		},
		hidden: ( item ) =>
			entry.hidden
				? !! guarded( entry, 'hidden', [ item ], true )
				: false,
		validate: ( value ) => {
			if ( ! entry.validate ) {
				return null;
			}
			const message = guarded( entry, 'validate', [ value ], null );
			return 'string' === typeof message && '' !== message
				? message
				: null;
		},
		toRequest: ( value ) => {
			const fallback = '' === value ? null : value;
			return entry.toRequest
				? guarded( entry, 'toRequest', [ value ], fallback )
				: fallback;
		},
	};
}

/**
 * Applies the item form filter. Stocker has no fields of its own in this slot, so the filter starts from an empty list.
 *
 * @param {Object}      context       Passed to the filter.
 * @param {Object|null} context.item  The item being edited, or null for a new one.
 * @param {boolean}     context.isNew Whether the item is new.
 * @return {Array} Valid add-on fields, in the order the filter returned them. Invalid fields, and those repeating an
 *         id or REST field, are dropped (logged under `SCRIPT_DEBUG`).
 */
export function applyItemFormSlot( context ) {
	const byId = collectAddonEntries( {
		slot: ITEM_FORM_FIELDS_FILTER,
		lite: [],
		context,
		idKey: 'id',
		reserved: [],
		shapeProblem,
	} );
	const unique = uniqueBy( byId, 'restField' );

	byId.filter( ( entry ) => ! unique.includes( entry ) ).forEach( ( entry ) =>
		warnInvalid(
			ITEM_FORM_FIELDS_FILTER,
			'the restField is already taken',
			entry
		)
	);

	return unique.map( toField );
}

/**
 * The fields to show and send for an item.
 *
 * @param {Array}       fields Result of `applyItemFormSlot()`.
 * @param {Object|null} item   The item, or null for a new one.
 * @return {Array} The fields whose `hidden()` is false.
 */
export function visibleFields( fields, item ) {
	return fields.filter( ( field ) => ! field.hidden( item ) );
}

/**
 * Initial draft values of the fields.
 *
 * @param {Array}       fields Result of `applyItemFormSlot()`.
 * @param {Object|null} item   The item, or null for a new one.
 * @return {Record<string, string>} Field id → value.
 */
export function initialExtra( fields, item ) {
	return Object.fromEntries(
		fields.map( ( field ) => [ field.id, field.initial( item ) ] )
	);
}

/**
 * Client-side validation of the field values.
 *
 * @param {Array}                 fields Fields to validate (the visible ones).
 * @param {Record<string,string>} extra  Draft values.
 * @return {Record<string, string>} Field id → message, for the fields that failed.
 */
export function validateExtra( fields, extra ) {
	const errors = {};

	fields.forEach( ( field ) => {
		const message = field.validate( extra?.[ field.id ] ?? '' );
		if ( message ) {
			errors[ field.id ] = message;
		}
	} );

	return errors;
}

/**
 * The part of the REST request body the fields contribute.
 *
 * @param {Array}                 fields Fields to send (the visible ones).
 * @param {Record<string,string>} extra  Draft values.
 * @return {Record<string, *>} REST field → value.
 */
export function requestFromExtra( fields, extra ) {
	return Object.fromEntries(
		fields.map( ( field ) => [
			field.restField,
			field.toRequest( extra?.[ field.id ] ?? '' ),
		] )
	);
}

/**
 * Places a REST validation error (`data.params`, as `rest_invalid_param` or an add-on `WP_Error` sends it) on the
 * fields that own the named REST fields. The server message is used verbatim.
 *
 * @param {Array} fields Fields on screen.
 * @param {*}     error  The caught save error.
 * @return {Record<string, string>} Field id → message.
 */
export function fieldErrorsFromRest( fields, error ) {
	const messages = fieldErrorMessages( error );
	const errors = {};

	fields.forEach( ( field ) => {
		const message = messages[ field.restField ];
		if ( 'string' === typeof message && '' !== message ) {
			errors[ field.id ] = message;
		}
	} );

	return errors;
}

/**
 * The add-on fields inside the item form card, each in its own error boundary.
 *
 * @param {Object}                props
 * @param {Array}                 props.fields   Fields to show (the visible ones).
 * @param {Record<string,string>} props.extra    Draft values.
 * @param {Record<string,string>} props.errors   Field id → error message.
 * @param {Object|null}           props.item     The item, or null for a new one.
 * @param {boolean}               props.disabled Whether the form is saving.
 * @param {Function}              props.onChange Called with `( id, value )`.
 */
export function ItemFormFields( {
	fields,
	extra,
	errors,
	item,
	disabled,
	onChange,
} ) {
	if ( 0 === fields.length ) {
		return null;
	}

	return (
		<div className="ks-stack ks-stack--form is-wide">
			{ fields.map( ( field ) => {
				const Field = field.render;
				const error = errors[ field.id ] ?? null;
				const errorId = `ks-item-form-error-${ field.id }`;

				return (
					<div
						key={ field.id }
						role="group"
						aria-label={ field.label }
						aria-describedby={ error ? errorId : undefined }
						className={ `ks-field${
							error ? ' ks-field--invalid' : ''
						}` }
					>
						<ErrorBoundary
							fallback={
								<p className="ks-muted">
									{ __(
										'This field couldn’t load.',
										'kishkin-stocker'
									) }
								</p>
							}
						>
							<Field
								value={ extra?.[ field.id ] ?? '' }
								onChange={ ( value ) =>
									onChange( field.id, value )
								}
								error={ error }
								item={ item }
								disabled={ disabled }
							/>
						</ErrorBoundary>
						{ error && (
							<p id={ errorId } className="ks-field-error">
								<AlertIcon size={ 16 } />
								{ error }
							</p>
						) }
					</div>
				);
			} ) }
		</div>
	);
}
