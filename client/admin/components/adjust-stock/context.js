/**
 * App-wide access to the Adjust stock dialog: any screen calls `useAdjustStock().open()` instead of mounting its
 * own dialog instance.
 */

/**
 * WordPress dependencies
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';

/**
 * Internal dependencies
 */
import AdjustStockDialog from './adjust-stock-dialog';

const AdjustStockContext = createContext( { open: () => {} } );

export function AdjustStockProvider( { children } ) {
	const [ request, setRequest ] = useState( null );
	// Fallback for `Modal`'s own `useFocusReturn`: remembers the element that opened the dialog so
	// focus can be restored to it if it's ever left on `document.body` after the dialog closes (e.g.
	// because something inside the dialog blurred while the Modal was still mounted).
	const openerRef = useRef( null );
	const open = useCallback( ( options = {} ) => {
		// This admin screen never runs inside an editor iframe, so the top-level `document` is always
		// the right one — unlike the components the `no-global-active-element` rule guards.
		// eslint-disable-next-line @wordpress/no-global-active-element
		const opener = document.activeElement;
		openerRef.current =
			opener instanceof window.HTMLElement && document.body !== opener
				? opener
				: null;
		setRequest( {
			item: options.item ?? null,
			picker: !! options.picker,
			kind: options.kind ?? ( options.picker ? 'receive' : 'adjust' ),
		} );
	}, [] );
	const close = useCallback( () => setRequest( null ), [] );
	const value = useMemo( () => ( { open } ), [ open ] );

	useEffect( () => {
		if ( request || ! openerRef.current ) {
			return undefined;
		}

		const opener = openerRef.current;
		openerRef.current = null;

		// Runs once the Modal has unmounted and had its own chance to return focus; only steps in
		// when nothing has focus at all, never taking focus away from something else.
		const timer = setTimeout( () => {
			// eslint-disable-next-line @wordpress/no-global-active-element
			const active = document.activeElement;
			if (
				opener.isConnected &&
				( null === active || document.body === active )
			) {
				opener.focus();
			}
		}, 0 );

		return () => clearTimeout( timer );
	}, [ request ] );

	return (
		<AdjustStockContext.Provider value={ value }>
			{ children }
			{ request && (
				<AdjustStockDialog
					item={ request.item }
					picker={ request.picker }
					kind={ request.kind }
					onClose={ close }
				/>
			) }
		</AdjustStockContext.Provider>
	);
}

export function useAdjustStock() {
	return useContext( AdjustStockContext );
}
