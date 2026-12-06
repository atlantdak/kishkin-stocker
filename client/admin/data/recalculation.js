/**
 * The "Recalculate all" state machine, shared by the Products screen and Settings → Tools.
 */

/**
 * External dependencies
 */
import { errorMessage } from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useReducer, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { fetchRecalculation, startRecalculation } from './api';
import { useRefreshStockData } from './hooks';

export const RECALC_POLL_INTERVAL = 3000;

export const INITIAL_RECALCULATION = Object.freeze( {
	status: 'idle',
	total: 0,
	pending: 0,
	error: '',
} );

const isRunning = ( status ) => 'starting' === status || 'polling' === status;

export function recalculationReducer( state, action ) {
	switch ( action.type ) {
		case 'START':
			return isRunning( state.status )
				? state
				: { status: 'starting', total: 0, pending: 0, error: '' };
		case 'STARTED': {
			if ( 'starting' !== state.status ) {
				return state;
			}

			const {
				products,
				queued,
				pending_products: pendingProducts,
			} = action.result;
			const pending = queued ? pendingProducts : 0;

			return pending > 0
				? {
						status: 'polling',
						total: Math.max( products, pending ),
						pending,
						error: '',
					}
				: { status: 'done', total: products, pending: 0, error: '' };
		}
		case 'PROGRESS':
			if ( 'polling' !== state.status ) {
				return state;
			}

			return action.pending > 0
				? {
						...state,
						total: Math.max( state.total, action.pending ),
						pending: action.pending,
					}
				: { ...state, status: 'done', pending: 0 };
		case 'FAILED':
			return isRunning( state.status )
				? { ...state, status: 'error', error: action.message }
				: state;
		case 'RESET':
			return INITIAL_RECALCULATION;
		default:
			return state;
	}
}

export function useRecalculation() {
	const [ state, dispatch ] = useReducer(
		recalculationReducer,
		INITIAL_RECALCULATION
	);
	const refresh = useRefreshStockData();
	const running = useRef( false );
	const mounted = useRef( false );
	const inFlight = useRef( false );

	useEffect( () => {
		mounted.current = true;

		return () => {
			mounted.current = false;
		};
	}, [] );

	useEffect( () => {
		running.current = isRunning( state.status );

		if ( 'polling' !== state.status ) {
			return undefined;
		}

		const timer = setInterval( async () => {
			if ( inFlight.current ) {
				return;
			}

			inFlight.current = true;

			try {
				const response = await fetchRecalculation();
				const pending = Number( response?.pending_products ?? 0 );

				if ( mounted.current ) {
					dispatch( { type: 'PROGRESS', pending } );

					if ( pending <= 0 ) {
						refresh();
					}
				}
			} catch ( error ) {
				if ( mounted.current ) {
					dispatch( {
						type: 'FAILED',
						message: errorMessage(
							error,
							__(
								'Progress couldn’t be checked.',
								'kishkin-stocker'
							)
						),
					} );
				}
			} finally {
				inFlight.current = false;
			}
		}, RECALC_POLL_INTERVAL );

		return () => clearInterval( timer );
	}, [ state.status, refresh ] );

	const start = useCallback( async () => {
		if ( running.current ) {
			return null;
		}

		running.current = true;
		dispatch( { type: 'START' } );

		try {
			const result = await startRecalculation();

			if ( mounted.current ) {
				dispatch( { type: 'STARTED', result } );
				refresh();
			}

			return { ok: true, result };
		} catch ( error ) {
			const message = errorMessage(
				error,
				__(
					'Recalculation didn’t start. Try again.',
					'kishkin-stocker'
				)
			);

			if ( mounted.current ) {
				dispatch( { type: 'FAILED', message } );
			}

			return { ok: false, message };
		}
	}, [ refresh ] );

	const reset = useCallback( () => dispatch( { type: 'RESET' } ), [] );

	return { state, start, reset };
}
