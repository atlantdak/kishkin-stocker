/**
 * The material's History card (design v2 §3.3): the ten latest stock changes as a card table, and a link to the full
 * Stock history filtered to this material.
 */

/**
 * External dependencies
 */
import {
	Card,
	CardTable,
	RouteLink,
	TableTime,
	errorMessage,
	reasonLabel,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useCollection } from '../../data/hooks';
import {
	ChangeCell,
	StockAfterCell,
	UserCell,
} from '../history/history-fields';

export function historyColumns() {
	return [
		{
			id: 'created_at',
			label: __( 'When', 'kishkin-stocker' ),
			// No maxWidth: a status pill or a date is short but longer in other languages, and must not be cut.
			minWidth: 120,
			priority: 1,
			render: ( row ) => <TableTime value={ row.created_at } />,
		},
		{
			id: 'delta',
			label: __( 'Change', 'kishkin-stocker' ),
			align: 'end',
			minWidth: 90,
			maxWidth: 120,
			priority: 1,
			render: ( row ) => <ChangeCell item={ row } />,
		},
		{
			id: 'stock_after',
			label: __( 'Stock after', 'kishkin-stocker' ),
			align: 'end',
			minWidth: 90,
			maxWidth: 120,
			priority: 2,
			render: ( row ) => <StockAfterCell item={ row } />,
		},
		{
			id: 'reason',
			label: __( 'Reason', 'kishkin-stocker' ),
			minWidth: 110,
			maxWidth: 160,
			priority: 2,
			render: ( row ) =>
				row.order_id ? (
					<>
						{ reasonLabel( row.reason ) }{ ' ' }
						<a className="ks-link" href={ row.order_url }>
							{ sprintf(
								/* translators: %d: order number. */
								__( '#%d', 'kishkin-stocker' ),
								row.order_id
							) }
						</a>
					</>
				) : (
					reasonLabel( row.reason )
				),
		},
		{
			id: 'user_name',
			label: __( 'By', 'kishkin-stocker' ),
			minWidth: 100,
			maxWidth: 140,
			priority: 3,
			render: ( row ) => <UserCell item={ row } />,
		},
	];
}

export default function HistoryCard( { item } ) {
	const query = useMemo(
		() => ( { item_id: item.id, per_page: 10 } ),
		[ item.id ]
	);
	const { records, isLoading, error, retry } = useCollection(
		'movement',
		query
	);

	return (
		<Card
			id="ks-history"
			className="ks-detail__history"
			title={ __( 'History', 'kishkin-stocker' ) }
			actions={
				<RouteLink
					className="ks-link ks-link--plain"
					target={ { module: 'stock', view: 'history' } }
					query={ { material: item.id } }
				>
					{ __( 'Open full history ›', 'kishkin-stocker' ) }
				</RouteLink>
			}
		>
			{ error ? (
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Retry', 'kishkin-stocker' ),
							onClick: retry,
						},
					] }
					className="ks-card-notice"
				>
					{ errorMessage(
						error,
						__( 'Stock history couldn’t load.', 'kishkin-stocker' )
					) }
				</Notice>
			) : (
				<CardTable
					columns={ historyColumns() }
					rows={ records ?? [] }
					isLoading={ isLoading }
					keyColumn="delta"
					caption={ __( 'Latest stock changes', 'kishkin-stocker' ) }
					empty={ __(
						'No stock changes yet. They appear after the first receive, sale or adjustment.',
						'kishkin-stocker'
					) }
				/>
			) }
		</Card>
	);
}
