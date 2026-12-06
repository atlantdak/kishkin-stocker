/**
 * Server-state hooks over `core-data` for one entity kind, shared by Stocker and add-ons through the UI kit.
 */

/**
 * WordPress dependencies
 */
import {
	store as coreStore,
	useEntityRecord,
	useEntityRecords,
} from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { isResponseLike, normalizeApiError } from './errors';

// One normalization promise per raw `Response`: its body can only be read once, and `useRecord()`/
// `useCollection()`/`useSingleton()` may all observe the same resolution error object.
const normalizedErrors = new WeakMap();

function normalizedErrorFor( raw ) {
	if ( ! normalizedErrors.has( raw ) ) {
		normalizedErrors.set( raw, normalizeApiError( raw ) );
	}
	return normalizedErrors.get( raw );
}

/**
 * Normalizes a `core-data` resolution error, resolving a raw `Response` error asynchronously without reading a
 * `Response` shared by several hook instances more than once.
 *
 * @param {*} raw The raw resolution error.
 * @return {{error: (Object|null), pending: boolean}} The normalized error, and whether it is still resolving.
 */
function useNormalizedError( raw ) {
	const [ state, setState ] = useState( () =>
		isResponseLike( raw )
			? { error: null, pending: true }
			: { error: raw ?? null, pending: false }
	);

	useEffect( () => {
		if ( ! isResponseLike( raw ) ) {
			setState( { error: raw ?? null, pending: false } );
			return undefined;
		}

		let active = true;
		setState( { error: null, pending: true } );
		normalizedErrorFor( raw ).then( ( normalized ) => {
			if ( active ) {
				setState( { error: normalized, pending: false } );
			}
		} );

		return () => {
			active = false;
		};
	}, [ raw ] );

	return state;
}

/**
 * Builds the server-state hooks bound to one `core-data` entity kind (the `kind` the entities were registered with).
 *
 * @param {string} KIND The entity kind.
 * @return {{useCollection: Function, useRecord: Function, useSingleton: Function, useSaveRecord: Function, useRefreshData: Function}} The hooks.
 */
export function createDataHooks( KIND ) {
	/**
	 * Reads a paginated collection.
	 *
	 * @param {string} name  Entity name.
	 * @param {Object} query Query args.
	 * @return {{records: Array<Object>, totalItems: number, totalPages: number, isLoading: boolean, error: (Object|null), retry: Function}} Collection state.
	 */
	function useCollection( name, query ) {
		const { records, totalItems, totalPages, hasResolved, isResolving } =
			useEntityRecords( KIND, name, query );
		const rawError = useSelect(
			( select ) =>
				select( coreStore ).getResolutionError( 'getEntityRecords', [
					KIND,
					name,
					query,
				] ),
			[ name, query ]
		);
		const { error, pending } = useNormalizedError( rawError ?? null );
		const { invalidateResolution } = useDispatch( coreStore );
		const retry = useCallback(
			() =>
				invalidateResolution( 'getEntityRecords', [
					KIND,
					name,
					query,
				] ),
			[ invalidateResolution, name, query ]
		);

		return {
			records: records ?? [],
			totalItems: totalItems ?? 0,
			totalPages: totalPages ?? 0,
			isLoading: ! hasResolved || isResolving || pending,
			error,
			retry,
		};
	}

	/**
	 * Reads a single record by id.
	 *
	 * @param {string}             name Entity name.
	 * @param {number|string|null} id   Record id.
	 * @return {{record: (Object|null), isLoading: boolean, error: (Object|null), retry: Function}} Record state.
	 */
	function useRecord( name, id ) {
		const enabled = 'number' === typeof id;
		const { record, hasResolved, isResolving } = useEntityRecord(
			KIND,
			name,
			enabled ? id : 0,
			{ enabled }
		);
		const rawError = useSelect(
			( select ) =>
				enabled
					? select( coreStore ).getResolutionError(
							'getEntityRecord',
							[ KIND, name, id ]
						)
					: null,
			[ name, id, enabled ]
		);
		const { error, pending } = useNormalizedError( rawError ?? null );
		const { invalidateResolution } = useDispatch( coreStore );
		const retry = useCallback(
			() => invalidateResolution( 'getEntityRecord', [ KIND, name, id ] ),
			[ invalidateResolution, name, id ]
		);

		return {
			record: record ?? null,
			isLoading: enabled && ( ! hasResolved || isResolving || pending ),
			error,
			retry,
		};
	}

	/**
	 * Reads a keyless singleton entity (settings, stats).
	 *
	 * @param {string} name Entity name.
	 * @return {{record: (Object|null), isLoading: boolean, error: (Object|null), retry: Function}} Record state.
	 */
	function useSingleton( name ) {
		const state = useSelect(
			( select ) => {
				const store = select( coreStore );
				return {
					record: store.getEntityRecord( KIND, name ),
					isLoading: ! store.hasFinishedResolution(
						'getEntityRecord',
						[ KIND, name ]
					),
					error: store.getResolutionError( 'getEntityRecord', [
						KIND,
						name,
					] ),
				};
			},
			[ name ]
		);
		const { error, pending } = useNormalizedError( state.error ?? null );
		const { invalidateResolution } = useDispatch( coreStore );
		const retry = useCallback(
			() => invalidateResolution( 'getEntityRecord', [ KIND, name ] ),
			[ invalidateResolution, name ]
		);

		return {
			record: state.record ?? null,
			isLoading: state.isLoading || pending,
			error,
			retry,
		};
	}

	/**
	 * Saves a partial or new record of an entity through `core-data`.
	 *
	 * @param {string} name Entity name.
	 * @return {Function} Call with a record (including `id` for an update of a keyed entity) to save it; rejects on failure.
	 */
	function useSaveRecord( name ) {
		const { saveEntityRecord } = useDispatch( coreStore );

		return useCallback(
			( record ) =>
				saveEntityRecord( KIND, name, record, { throwOnError: true } ),
			[ saveEntityRecord, name ]
		);
	}

	/**
	 * Invalidates every collection and record resolution, forcing a refetch.
	 *
	 * @return {Function} Call to refresh all data.
	 */
	function useRefreshData() {
		const { invalidateResolutionForStoreSelector } =
			useDispatch( coreStore );

		return useCallback( () => {
			invalidateResolutionForStoreSelector( 'getEntityRecords' );
			invalidateResolutionForStoreSelector( 'getEntityRecord' );
		}, [ invalidateResolutionForStoreSelector ] );
	}

	return {
		useCollection,
		useRecord,
		useSingleton,
		useSaveRecord,
		useRefreshData,
	};
}
