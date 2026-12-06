/**
 * Tracks the `(max-width: 782px)` breakpoint used to switch stacked/mobile layouts.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

const QUERY = '(max-width: 782px)';

export default function useIsNarrow() {
	const [ narrow, setNarrow ] = useState(
		() => window.matchMedia?.( QUERY ).matches ?? false
	);

	useEffect( () => {
		const list = window.matchMedia?.( QUERY );
		if ( ! list ) {
			return undefined;
		}
		const onChange = ( event ) => setNarrow( event.matches );
		list.addEventListener( 'change', onChange );
		return () => list.removeEventListener( 'change', onChange );
	}, [] );

	return narrow;
}
