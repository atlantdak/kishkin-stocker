/**
 * Pure id and key rules shared by every extension slot (fields, cards, tabs).
 */

// Must stay in step with `AdditionalFields::NAME_PATTERN` (src/Rest/AdditionalFields.php): a field an add-on shows in
// a table is the REST additional field of the same name, so both sides accept the same prefix rule.
const ADDON_ID = /^[a-z][a-z0-9]*_[a-z0-9_]+$/;
const SLUG = /^[a-z0-9-]{1,40}$/;

/**
 * Whether an id carries an add-on prefix: lowercase prefix, an underscore, then the rest (`pro_cost`, `e2e_flag`).
 *
 * @param {*} id Candidate id.
 * @return {boolean} True for a valid add-on id.
 */
export function isAddonId( id ) {
	return 'string' === typeof id && ADDON_ID.test( id );
}

/**
 * Whether a key is a slug: 1 to 40 lowercase letters, digits or hyphens.
 *
 * @param {*} key Candidate key.
 * @return {boolean} True for a valid slug.
 */
export function isSlug( key ) {
	return 'string' === typeof key && SLUG.test( key );
}

/**
 * Drops entries whose `key` value is reserved or already seen, keeping the first of each value.
 *
 * @param {Array}    list     Entries.
 * @param {string}   key      Property that identifies an entry.
 * @param {Iterable} reserved Values no entry may use.
 * @return {Array} A new list.
 */
export function uniqueBy( list, key, reserved = [] ) {
	const seen = new Set( reserved );

	return list.filter( ( entry ) => {
		const value = entry?.[ key ];

		if ( seen.has( value ) ) {
			return false;
		}
		seen.add( value );
		return true;
	} );
}
