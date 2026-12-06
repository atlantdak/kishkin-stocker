/**
 * Requirement line parsing, serialization, variation resolution and buildable preview. Mirrors the PHP
 * `RequirementResolver` variation modes and the buildable-count math used across the admin app.
 */

/**
 * Internal dependencies
 */
import {
	addQuantities,
	compareQuantities,
	enoughFor,
	parseQuantity,
} from '../shared/quantity';

/**
 * Parses a hidden input's JSON payload into requirement lines; malformed input becomes an empty list.
 *
 * @param {string} json `[{"item_id": int, "quantity": "decimal"}]`.
 * @return {Array} Requirement lines.
 */
export function parseLines( json ) {
	try {
		const data = JSON.parse( json );
		return Array.isArray( data )
			? data
					.filter(
						( row ) =>
							row &&
							Number.isInteger( row.item_id ) &&
							'string' === typeof row.quantity
					)
					.map( ( row ) => ( {
						item_id: row.item_id,
						quantity: row.quantity,
					} ) )
			: [];
	} catch {
		return [];
	}
}

/**
 * Serializes requirement lines back into a hidden input's JSON payload, dropping incomplete rows
 * (`item_id: 0`, a new row with no stock item chosen yet) and normalizing quantities.
 *
 * @param {Array} lines Requirement lines.
 * @return {string} JSON payload.
 */
export function serializeLines( lines ) {
	return JSON.stringify(
		lines
			.filter(
				( line ) => Number.isInteger( line.item_id ) && line.item_id > 0
			)
			.map( ( line ) => ( {
				item_id: line.item_id,
				quantity:
					parseQuantity( line.quantity ) ?? String( line.quantity ),
			} ) )
	);
}

/**
 * Whether a set of requirement lines has at least one complete row (a stock item chosen). Shared by
 * `ProductPanel` and `VariationPanel` so the definition of "has a composition" lives in one place.
 *
 * @param {Array} lines Requirement lines.
 * @return {boolean} Whether the composition is non-empty.
 */
export function hasLines( lines ) {
	return lines.some(
		( line ) => Number.isInteger( line.item_id ) && line.item_id > 0
	);
}

/**
 * Resolves a variation's effective requirement lines, mirroring `RequirementResolver`.
 *
 * @param {string} mode        `inherit`, `extend` or `override`.
 * @param {Array}  parentLines Variable parent's shared lines.
 * @param {Array}  ownLines    Variation's own lines.
 * @return {Array} Effective lines.
 */
export function effectiveLines( mode, parentLines, ownLines ) {
	if ( 'override' === mode ) {
		return ownLines;
	}
	if ( 'extend' !== mode ) {
		return parentLines;
	}

	const merged = new Map();
	[ ...parentLines, ...ownLines ].forEach( ( line ) => {
		const existing = merged.get( line.item_id );
		merged.set( line.item_id, {
			item_id: line.item_id,
			quantity: existing
				? addQuantities( existing.quantity, line.quantity )
				: ( parseQuantity( line.quantity ) ?? line.quantity ),
		} );
	} );

	return [ ...merged.values() ].sort( ( a, b ) => a.item_id - b.item_id );
}

/**
 * Computes the buildable preview for a set of requirement lines: per-row coverage, the overall
 * buildable count and which item is the bottleneck.
 *
 * @param {Array}  lines     Requirement lines.
 * @param {Object} itemsById Stock items keyed by id.
 * @return {Object} `{ invalid, buildable, bottleneckItemId, rows }`.
 */
export function previewLines( lines, itemsById ) {
	if ( 0 === lines.length ) {
		return {
			invalid: false,
			buildable: null,
			bottleneckItemId: null,
			rows: [],
		};
	}

	let invalid = false;
	let buildable = null;
	let bottleneckItemId = null;

	const rows = lines.map( ( line ) => {
		const item = itemsById[ line.item_id ];
		const quantity = parseQuantity( line.quantity );
		const valid =
			!! item &&
			null !== quantity &&
			compareQuantities( quantity, '0' ) > 0;

		if ( ! valid ) {
			invalid = true;
			return { item_id: line.item_id, enough_for: null, valid: false };
		}

		const stock = 'archived' === item.status ? '0' : item.stock;
		const covered = enoughFor( stock, quantity ) ?? 0;

		if (
			null === buildable ||
			covered < buildable ||
			( covered === buildable && line.item_id < bottleneckItemId )
		) {
			buildable = covered;
			bottleneckItemId = line.item_id;
		}

		return { item_id: line.item_id, enough_for: covered, valid: true };
	} );

	return invalid
		? { invalid: true, buildable: null, bottleneckItemId: null, rows }
		: { invalid: false, buildable, bottleneckItemId, rows };
}
