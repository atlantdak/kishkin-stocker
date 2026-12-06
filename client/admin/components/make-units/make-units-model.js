/**
 * Preview math of the Make units dialog: what N units use, what is left, ready units after, shortages and
 * stock held by unpaid orders (spec 2026-09-15 §6, owner answer Q1).
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	compareQuantities,
	formatQuantity,
	fromScaled,
	subtractQuantities,
	toScaled,
} from '../../../shared/quantity';

export function parseUnits( input ) {
	const text = String( input ?? '' ).trim();

	return /^[1-9]\d{0,5}$/.test( text ) ? Number( text ) : null;
}

export function multiplyQuantity( quantity, units ) {
	const scaled = toScaled( quantity );

	return null === scaled ? null : fromScaled( scaled * BigInt( units ) );
}

export function shortageText( name, needed, stock, unit ) {
	return sprintf(
		/* translators: 1: stock item name, 2: quantity required with unit, 3: quantity in stock with unit. */
		__(
			'Not enough %1$s. Required: %2$s. In stock: %3$s.',
			'kishkin-stocker'
		),
		name,
		formatQuantity( needed, unit ),
		formatQuantity( stock, unit )
	);
}

/**
 * The held-materials warning (spec §6): non-blocking, but names the consequence of paying the orders holding the
 * material so the merchant can weigh it. Shared by the dialog's preview and its success snackbar.
 *
 * @param {string} name Stock item name.
 * @param {string} held Held quantity.
 * @param {string} unit Unit.
 * @return {string} The warning text.
 */
export function heldWarningText( name, held, unit ) {
	return sprintf(
		/* translators: 1: held quantity with unit, 2: stock item name (used twice: "of Linen" and "Linen goes below 0"). */
		__(
			'%1$s of %2$s is held by unpaid orders. If they are paid, %2$s goes below 0.',
			'kishkin-stocker'
		),
		formatQuantity( held, unit ),
		name
	);
}

export function makePreview( { units, rows, ready } ) {
	if ( null === units ) {
		return {
			rows: [],
			readyText: null,
			shortages: [],
			warnings: [],
			canMake: false,
		};
	}

	const readyText = sprintf(
		/* translators: 1: ready units now, 2: ready units after. */
		__( 'Ready units: %1$d → %2$d', 'kishkin-stocker' ),
		ready,
		ready + units
	);

	// Spec §6 requires a non-empty composition to make units: an empty one has nothing to consume, so it must
	// never look makeable, even though nothing here is technically "short" (there's simply nothing to check).
	if ( 0 === rows.length ) {
		return {
			rows: [],
			readyText,
			shortages: [
				__(
					'This product has no materials to make units from.',
					'kishkin-stocker'
				),
			],
			warnings: [],
			canMake: false,
		};
	}

	const lines = [];
	const shortages = [];
	const warnings = [];

	rows.forEach( ( row ) => {
		const name = row.name ?? `#${ row.item_id }`;
		const unit = row.unit ?? '';
		const uses = multiplyQuantity( row.per_unit, units );
		const held = row.held ?? '0';

		if ( compareQuantities( uses, row.stock ) > 0 ) {
			shortages.push( shortageText( name, uses, row.stock, unit ) );
		} else if (
			compareQuantities( held, '0' ) > 0 &&
			compareQuantities( uses, subtractQuantities( row.stock, held ) ) > 0
		) {
			warnings.push( heldWarningText( name, held, unit ) );
		}

		lines.push( {
			itemId: row.item_id,
			text: sprintf(
				/* translators: 1: stock item name, 2: quantity used with unit, 3: quantity left with unit. */
				__( '%1$s: uses %2$s, %3$s left', 'kishkin-stocker' ),
				name,
				formatQuantity( uses, unit ),
				formatQuantity( subtractQuantities( row.stock, uses ), unit )
			),
		} );
	} );

	return {
		rows: lines,
		readyText,
		shortages,
		warnings,
		canMake: 0 === shortages.length,
	};
}
