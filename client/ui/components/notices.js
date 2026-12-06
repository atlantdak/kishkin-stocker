/**
 * Snackbar and inline notice rendering over the Stocker notice context.
 */

/**
 * WordPress dependencies
 */
import { SnackbarList } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { NOTICE_CONTEXT } from '../data/notices';

function useContextNotices() {
	const notices = useSelect(
		( select ) => select( noticesStore ).getNotices( NOTICE_CONTEXT ),
		[]
	);
	const { removeNotice } = useDispatch( noticesStore );

	return { notices, remove: ( id ) => removeNotice( id, NOTICE_CONTEXT ) };
}

export function Snackbars() {
	const { notices, remove } = useContextNotices();

	return (
		<div className="ks-snackbars">
			<SnackbarList
				notices={ notices.filter(
					( notice ) => 'snackbar' === notice.type
				) }
				onRemove={ remove }
			/>
		</div>
	);
}

const NOTICE_CLASSES = {
	success: 'notice-success',
	error: 'notice-error',
	warning: 'notice-warning',
	info: 'notice-info',
};

/**
 * The context's non-snackbar notices as WordPress admin notices (`div.notice.notice-<status>.inline`), so they read
 * like every other admin message (UX §9 rule 8).
 */
export function InlineNotices() {
	const { notices, remove } = useContextNotices();

	return notices
		.filter( ( notice ) => 'snackbar' !== notice.type )
		.map( ( notice ) => (
			<div
				key={ notice.id }
				className={ `notice ${
					NOTICE_CLASSES[ notice.status ] ?? 'notice-info'
				} inline ks-inline-notice${
					notice.isDismissible ? ' is-dismissible' : ''
				}` }
			>
				<p>{ notice.content }</p>
				{ notice.isDismissible && (
					<button
						type="button"
						className="notice-dismiss"
						onClick={ () => remove( notice.id ) }
					>
						<span className="screen-reader-text">
							{ __( 'Dismiss this notice', 'kishkin-stocker' ) }
						</span>
					</button>
				) }
			</div>
		) );
}
