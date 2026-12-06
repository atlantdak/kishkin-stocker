/**
 * CSV export download links (`admin-post.php?action=stocker_export`, `ExportController`).
 */

/**
 * WordPress dependencies
 */
import { addQueryArgs } from '@wordpress/url';

export const EXPORT_ACTION = 'stocker_export';

/**
 * Builds a download link.
 *
 * @param {Object} boot    Boot payload (`export.url`, `export.nonce`).
 * @param {string} type    `items`, `compositions` or `history`.
 * @param {Object} filters History filters (`item_id`, `reason`, `order_id`, `date_from`, `date_to`).
 * @return {string} URL.
 */
export function exportUrl( boot, type, filters = {} ) {
	return addQueryArgs( boot.export.url, {
		action: EXPORT_ACTION,
		type,
		_wpnonce: boot.export.nonce,
		...filters,
	} );
}

/**
 * The History screen's REST query without paging: the export writes every matching movement.
 *
 * @param {Object} restQuery `restQueryFromHistoryView()` result.
 * @return {Object} Filters only.
 */
export function historyExportFilters( restQuery ) {
	return Object.fromEntries(
		Object.entries( restQuery ).filter(
			( [ key ] ) => ! [ 'page', 'per_page' ].includes( key )
		)
	);
}
