/**
 * Stocker-scoped notice actions over `@wordpress/notices`.
 */

/**
 * WordPress dependencies
 */
import { useDispatch } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { store as noticesStore } from '@wordpress/notices';

export const NOTICE_CONTEXT = 'stocker';

/**
 * Success/error/remove actions scoped to the Stocker notice context.
 *
 * @return {{success: Function, error: Function, remove: Function}} Notice actions.
 */
export function useStockerNotices() {
	const { createSuccessNotice, createErrorNotice, removeNotice } =
		useDispatch( noticesStore );

	return useMemo(
		() => ( {
			success: ( message, actions = [] ) =>
				createSuccessNotice( message, {
					type: 'snackbar',
					context: NOTICE_CONTEXT,
					actions,
				} ),
			error: ( message, id ) =>
				createErrorNotice( message, {
					context: NOTICE_CONTEXT,
					id,
					isDismissible: true,
					explicitDismiss: true,
				} ),
			remove: ( id ) => removeNotice( id, NOTICE_CONTEXT ),
		} ),
		[ createSuccessNotice, createErrorNotice, removeNotice ]
	);
}
