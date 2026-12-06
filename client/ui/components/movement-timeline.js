/**
 * Stock movement text and the timeline list (prototype `moveText()` / `timelineRow()`).
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatDateTime } from '../../shared/format';
import {
	compareQuantities,
	formatQuantity,
	formatSigned,
} from '../../shared/quantity';
import { ReasonIcon } from './icons';

export function movementText( movement, showItem ) {
	const item =
		movement.item_name ?? __( 'Deleted material', 'kishkin-stocker' );
	const order = movement.order_id ?? 0;

	switch ( movement.reason ) {
		case 'order':
			return showItem
				? sprintf(
						/* translators: 1: order number, 2: stock item name. */
						__( 'Order #%1$d used %2$s', 'kishkin-stocker' ),
						order,
						item
					)
				: sprintf(
						/* translators: %d: order number. */
						__( 'Order #%d used stock', 'kishkin-stocker' ),
						order
					);
		case 'order_edit':
			return showItem
				? sprintf(
						/* translators: 1: order number, 2: stock item name. */
						__( 'Order #%1$d was edited: %2$s', 'kishkin-stocker' ),
						order,
						item
					)
				: sprintf(
						/* translators: %d: order number. */
						__( 'Order #%d was edited', 'kishkin-stocker' ),
						order
					);
		case 'refund':
			return showItem
				? sprintf(
						/* translators: 1: order number, 2: stock item name. */
						__(
							'Returned: order #%1$d refunded (%2$s)',
							'kishkin-stocker'
						),
						order,
						item
					)
				: sprintf(
						/* translators: %d: order number. */
						__( 'Returned: order #%d refunded', 'kishkin-stocker' ),
						order
					);
		case 'restore':
			return showItem
				? sprintf(
						/* translators: 1: order number, 2: stock item name. */
						__(
							'Returned: order #%1$d cancelled (%2$s)',
							'kishkin-stocker'
						),
						order,
						item
					)
				: sprintf(
						/* translators: %d: order number. */
						__(
							'Returned: order #%d cancelled',
							'kishkin-stocker'
						),
						order
					);
		case 'delivery':
			return showItem
				? sprintf(
						/* translators: %s: stock item name. */
						__( 'Delivery of %s', 'kishkin-stocker' ),
						item
					)
				: __( 'Delivery recorded', 'kishkin-stocker' );
		case 'loss':
			return showItem
				? sprintf(
						/* translators: %s: stock item name. */
						__( 'Write-off: %s', 'kishkin-stocker' ),
						item
					)
				: __( 'Write-off: damage or loss', 'kishkin-stocker' );
		case 'count':
			return showItem
				? sprintf(
						/* translators: 1: stock item name, 2: counted quantity with unit. */
						__( 'Count set %1$s to %2$s', 'kishkin-stocker' ),
						item,
						formatQuantity(
							movement.stock_after,
							movement.item_unit ?? ''
						)
					)
				: sprintf(
						/* translators: %s: counted quantity with unit. */
						__( 'Count set to %s', 'kishkin-stocker' ),
						formatQuantity(
							movement.stock_after,
							movement.item_unit ?? ''
						)
					);
		case 'import':
			return showItem
				? sprintf(
						/* translators: %s: stock item name. */
						__( 'Imported: %s', 'kishkin-stocker' ),
						item
					)
				: __( 'Imported', 'kishkin-stocker' );
		case 'repair':
			return showItem
				? sprintf(
						/* translators: %s: stock item name. */
						__( 'Repair: %s', 'kishkin-stocker' ),
						item
					)
				: __( 'Repair', 'kishkin-stocker' );
		default:
			return showItem
				? sprintf(
						/* translators: %s: stock item name. */
						__( 'Stock adjusted: %s', 'kishkin-stocker' ),
						item
					)
				: __( 'Stock adjusted', 'kishkin-stocker' );
	}
}

function details( movement ) {
	return [
		formatDateTime( movement.created_at ),
		movement.note ? `“${ movement.note }”` : '',
		movement.user_name
			? sprintf(
					/* translators: %s: user display name. */
					__( 'by %s', 'kishkin-stocker' ),
					movement.user_name
				)
			: '',
	]
		.filter( Boolean )
		.join( ' · ' );
}

export default function MovementTimeline( {
	movements,
	showItem = true,
	highlightId = null,
} ) {
	return (
		<ul className="ks-timeline">
			{ movements.map( ( movement ) => (
				<li
					key={ movement.id }
					className={
						movement.id === highlightId ? 'is-new' : undefined
					}
				>
					<ReasonIcon reason={ movement.reason } />
					<div>
						<div className="ks-timeline__what">
							{ movementText( movement, showItem ) }
						</div>
						<div className="ks-timeline__when">
							{ details( movement ) }
						</div>
					</div>
					<div
						className={ `ks-delta${ compareQuantities( movement.delta, '0' ) > 0 ? ' ks-delta--plus' : '' }` }
					>
						<span className="ks-num">
							{ formatSigned(
								movement.delta,
								movement.item_unit ?? ''
							) }
						</span>
						<small>
							{ sprintf(
								/* translators: %s: remaining stock with unit. */
								__( '%s left', 'kishkin-stocker' ),
								formatQuantity(
									movement.stock_after,
									movement.item_unit ?? ''
								)
							) }
						</small>
					</div>
				</li>
			) ) }
		</ul>
	);
}
