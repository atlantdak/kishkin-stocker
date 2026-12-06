/**
 * Stock item draft: state shape, validation and conversion to/from the REST record (prototype `renderItem()`
 * details form).
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { compareQuantities, parseQuantity } from '../../../shared/quantity';
import { requestFromExtra } from '../../slots/item-form';

export const SAVE_NOTICE_ID = 'stocker-item-save';

/**
 * A blank draft for a new stock item.
 *
 * @param {string} unit Default unit.
 * @return {Object} The draft.
 */
export function emptyDraft( unit = 'pcs' ) {
	return {
		name: '',
		sku: '',
		unit,
		low_stock: '',
		status: 'active',
		notes: '',
	};
}

/**
 * A draft prefilled from an existing item record.
 *
 * @param {Object} item The item record.
 * @return {Object} The draft.
 */
export function draftFromItem( item ) {
	return {
		name: item.name,
		sku: item.sku ?? '',
		unit: item.unit,
		low_stock: item.low_stock ?? '',
		status: item.status,
		notes: item.notes ?? '',
	};
}

/**
 * A draft for a new item duplicated from an existing one.
 *
 * @param {Object} item The source item record.
 * @return {Object} The draft.
 */
export function duplicateDraft( item ) {
	return {
		...draftFromItem( item ),
		/* translators: %s: name of the duplicated stock item. */
		name: sprintf( __( '%s (copy)', 'kishkin-stocker' ), item.name ),
		sku: '',
		status: 'active',
	};
}

// Add-on values live in `draft.extra[id]`; a value that was never set counts as empty.
function isExtraDirty( extra = {}, baseline = {} ) {
	return [ ...Object.keys( extra ), ...Object.keys( baseline ) ].some(
		( id ) => ( extra[ id ] ?? '' ) !== ( baseline[ id ] ?? '' )
	);
}

/**
 * Whether a draft differs from its baseline, add-on values (`extra`) included.
 *
 * @param {Object} draft    The current draft.
 * @param {Object} baseline The draft to compare against.
 * @return {boolean} Whether any tracked field changed.
 */
export function isDraftDirty( draft, baseline ) {
	return Object.keys( baseline ).some( ( key ) =>
		'extra' === key
			? isExtraDirty( draft.extra, baseline.extra )
			: draft[ key ] !== baseline[ key ]
	);
}

/**
 * Client-side validation for a draft.
 *
 * @param {Object} draft The draft.
 * @return {Record<string, string>} Field → error code map.
 */
export function validateDraft( draft ) {
	const errors = {};

	if ( '' === draft.name.trim() ) {
		errors.name = 'required';
	}
	if ( '' === draft.unit.trim() ) {
		errors.unit = 'required';
	}
	if ( '' !== draft.low_stock.trim() ) {
		const parsed = parseQuantity( draft.low_stock );
		if ( null === parsed ) {
			errors.low_stock = 'invalid';
		} else if ( compareQuantities( parsed, '0' ) < 0 ) {
			errors.low_stock = 'negative';
		}
	}

	return errors;
}

/**
 * Converts a draft to a REST record body. A ready-units item's name, unit and status follow the product, so only
 * `sku`, `low_stock` and `notes` are sent for it. Each add-on field adds its REST field after Stocker's own.
 *
 * @param {Object}  draft          The draft.
 * @param {Object}  options        Options.
 * @param {boolean} options.linked Whether the item is a ready-units item.
 * @param {Array}   options.fields Add-on form fields to send (the visible ones).
 * @return {Object} The record body.
 */
export function recordFromDraft( draft, { linked = false, fields = [] } = {} ) {
	const sku = draft.sku.trim();
	const lowStock = draft.low_stock.trim();
	const addons = requestFromExtra( fields, draft.extra );

	if ( linked ) {
		return {
			sku: '' === sku ? null : sku,
			low_stock: '' === lowStock ? null : parseQuantity( lowStock ),
			notes: draft.notes,
			...addons,
		};
	}

	return {
		name: draft.name.trim(),
		sku: '' === sku ? null : sku,
		unit: draft.unit.trim(),
		low_stock: '' === lowStock ? null : parseQuantity( lowStock ),
		status: draft.status,
		notes: draft.notes,
		...addons,
	};
}

/**
 * Human-readable message for a field validation error code.
 *
 * @param {string} field The field name.
 * @param {string} code  The error code.
 * @return {string} The message.
 */
export function fieldMessage( field, code ) {
	const messages = {
		name: {
			required: __( 'Enter a name for the material.', 'kishkin-stocker' ),
			too_long: __( 'Use 200 characters or fewer.', 'kishkin-stocker' ),
		},
		sku: {
			duplicate: __(
				'This SKU is already used. SKUs must be unique.',
				'kishkin-stocker'
			),
			too_long: __( 'Use 100 characters or fewer.', 'kishkin-stocker' ),
		},
		unit: {
			required: __( 'Choose a unit.', 'kishkin-stocker' ),
			too_long: __( 'Use 32 characters or fewer.', 'kishkin-stocker' ),
			locked: __(
				'Unit is locked: the material is used in recipes or has stock history.',
				'kishkin-stocker'
			),
		},
		low_stock: {
			negative: __( 'Enter 0 or more.', 'kishkin-stocker' ),
			invalid: __(
				'Enter a number, for example 20 or 2.5.',
				'kishkin-stocker'
			),
		},
		notes: {
			too_long: __(
				'Use 10,000 characters or fewer.',
				'kishkin-stocker'
			),
		},
		status: {
			invalid: __( 'Choose Active or Archived.', 'kishkin-stocker' ),
		},
	};

	return (
		messages[ field ]?.[ code ] ??
		__( 'Check this field.', 'kishkin-stocker' )
	);
}
