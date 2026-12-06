/**
 * The filter round trip shared by the card and tab slots: hands a `@wordpress/hooks` filter copies of Stocker's own
 * entries, then keeps the valid add-on entries it returns. Stocker's entries never come from the filter.
 */

/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { uniqueBy } from '../../shared/slot-rules';
import { warnInvalid } from './debug';

/**
 * Applies a slot filter and returns the valid add-on entries, in the order the filter returned them.
 *
 * Stocker's entries are passed to the filter as shallow copies, so changing one in place changes nothing; an entry that
 * redefines a Stocker or reserved identity is dropped with a warning, as are invalid and duplicate entries (warnings
 * only appear under `SCRIPT_DEBUG`). A filter that throws or returns a non-array yields no add-on entries.
 *
 * @param {Object}   args
 * @param {string}   args.slot         Filter name.
 * @param {Array}    args.lite         Stocker's own entries.
 * @param {Object}   args.context      Second argument of the filter.
 * @param {string}   args.idKey        Property that identifies an entry (`id` or `key`).
 * @param {string[]} args.reserved     Identities no add-on entry may use (Stocker's own included).
 * @param {Function} args.shapeProblem Returns why an entry cannot be used, or null.
 * @return {Array} Valid add-on entries, as the add-on supplied them.
 */
export function collectAddonEntries( {
	slot,
	lite,
	context,
	idKey,
	reserved,
	shapeProblem,
} ) {
	const clones = lite.map( ( entry ) => ( { ...entry } ) );
	let filtered;

	try {
		filtered = applyFilters( slot, [ ...clones ], context );
	} catch ( error ) {
		warnInvalid( slot, `the filter threw "${ error?.message }"`, null );
		return [];
	}

	if ( ! Array.isArray( filtered ) ) {
		warnInvalid( slot, 'the filter must return an array', filtered );
		return [];
	}

	const candidates = [];
	filtered.forEach( ( entry ) => {
		if ( reserved.includes( entry?.[ idKey ] ) ) {
			if ( ! clones.includes( entry ) ) {
				warnInvalid(
					slot,
					`the ${ idKey } belongs to Stocker and cannot be redefined`,
					entry
				);
			}
			return;
		}
		const problem = shapeProblem( entry );
		if ( problem ) {
			warnInvalid( slot, problem, entry );
			return;
		}
		candidates.push( entry );
	} );

	const unique = uniqueBy( candidates, idKey, reserved );
	candidates
		.filter( ( entry ) => ! unique.includes( entry ) )
		.forEach( ( entry ) =>
			warnInvalid( slot, `the ${ idKey } is already taken`, entry )
		);

	return unique;
}
