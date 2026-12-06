/**
 * Row actions under a list's primary link (design v2 §1.7): `Edit | Receive | Adjust`, the WP_List_Table pattern.
 * Shown on row hover and focus-within on pointer devices, always on touch (`list-table.css`).
 */

/**
 * WordPress dependencies
 */
import { Children } from '@wordpress/element';

/**
 * @param {Object} props
 * @param {Object} props.children The actions (links or link buttons), joined by `|`.
 * @param {string} props.label    Accessible name of the group.
 */
export default function RowActions( { children, label } ) {
	const actions = Children.toArray( children ).filter( Boolean );

	if ( 0 === actions.length ) {
		return null;
	}
	return (
		<span className="ks-row-actions" role="group" aria-label={ label }>
			{ actions.map( ( action, index ) => (
				<span className="ks-row-actions__item" key={ index }>
					{ index > 0 && (
						<span
							className="ks-row-actions__sep"
							aria-hidden="true"
						>
							{ ' | ' }
						</span>
					) }
					{ action }
				</span>
			) ) }
		</span>
	);
}
