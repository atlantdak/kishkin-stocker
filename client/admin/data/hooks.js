/**
 * Server-state hooks over `core-data` for the Stocker entities.
 */

/**
 * External dependencies
 */
import { createDataHooks } from '@stocker/ui';

/**
 * Internal dependencies
 */
import { KIND } from './entities';

const hooks = createDataHooks( KIND );

export const { useCollection, useRecord, useSingleton } = hooks;

/**
 * Saves a partial or new Stocker item record through `core-data`.
 *
 * @return {Function} Call with a record (including `id` for an update) to save it; rejects on failure.
 */
export function useSaveItem() {
	return hooks.useSaveRecord( 'item' );
}

/**
 * Invalidates every Stocker collection and record resolution, forcing a refetch.
 *
 * @return {Function} Call to refresh all stock data.
 */
export function useRefreshStockData() {
	return hooks.useRefreshData();
}

/**
 * Saves the Stocker settings singleton through `core-data`.
 *
 * @return {Function} Call with the new settings values to save them; rejects on failure.
 */
export function useSaveSettings() {
	return hooks.useSaveRecord( 'settings' );
}
