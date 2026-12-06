/**
 * The unit a person picked last, remembered per user in the WordPress preferences store (R11, scope `stocker`, key
 * `lastUnit`). The default unit setting is gone: a new component starts on this, or on `pcs`.
 */

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';

const SCOPE = 'stocker';
const KEY = 'lastUnit';
const FALLBACK = 'pcs';

/**
 * @return {{lastUnit: string, rememberUnit: Function}} The remembered unit (`pcs` until one is chosen) and a setter
 *         that ignores an empty value.
 */
export function useLastUnit() {
	const stored = useSelect(
		( select ) => select( preferencesStore ).get( SCOPE, KEY ),
		[]
	);
	const { set } = useDispatch( preferencesStore );

	return {
		lastUnit:
			'string' === typeof stored && '' !== stored ? stored : FALLBACK,
		rememberUnit: ( unit ) => {
			if ( 'string' === typeof unit && '' !== unit.trim() ) {
				set( SCOPE, KEY, unit.trim() );
			}
		},
	};
}
