/**
 * The Stock history screen (design v2 §3.4): every stock change on `ListTable`, filters in the URL, the two empty
 * states inside the frame.
 */

/**
 * External dependencies
 */
import {
	ListTable,
	InlineNotices,
	PageHeader,
	errorMessage,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button, Notice } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import AddonHint from '../../components/addon-hint';
import { useAdjustStock } from '../../components/adjust-stock/context';
import { useCollection } from '../../data/hooks';
import { historyFields } from './history-fields';
import {
	historyViewFromQuery,
	queryFromHistoryView,
	restQueryFromHistoryView,
} from './view-state';

export default function HistoryScreen() {
	const { query, setQuery } = useRouter();
	const adjust = useAdjustStock();
	const [ view, setView ] = useState( () => historyViewFromQuery( query ) );
	const restQuery = useMemo(
		() => restQueryFromHistoryView( view ),
		[ view ]
	);
	const { records, totalItems, totalPages, isLoading, error, retry } =
		useCollection( 'movement', restQuery );
	const batchId =
		view.filters?.find( ( filter ) => 'batch_id' === filter.field )
			?.value ?? '';
	const fields = useMemo( () => historyFields( batchId ), [ batchId ] );

	const onChangeView = ( next ) => {
		setView( next );
		setQuery( queryFromHistoryView( next ) );
	};

	const header = (
		<>
			<PageHeader title={ __( 'Stock history', 'kishkin-stocker' ) } />
			<AddonHint />
		</>
	);

	return (
		<>
			{ header }
			<InlineNotices />
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Retry', 'kishkin-stocker' ),
							onClick: retry,
						},
					] }
					className="ks-inline-notice"
				>
					<strong>
						{ __(
							'Stock history couldn’t load.',
							'kishkin-stocker'
						) }
					</strong>{ ' ' }
					{ errorMessage(
						error,
						__(
							'Stock changes are still being recorded. Retry in a moment.',
							'kishkin-stocker'
						)
					) }
				</Notice>
			) }
			<ListTable
				tableName="history"
				primaryField="item_name"
				keyField="delta"
				data={ records }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				isLoading={ isLoading }
				paginationInfo={ { totalItems, totalPages } }
				getItemId={ ( movement ) => String( movement.id ) }
				isItemClickable={ () => false }
				search={ false }
				actions={ [] }
				emptyMessage={ __(
					'No stock changes yet. They appear after the first receive, sale or adjustment.',
					'kishkin-stocker'
				) }
				emptyAction={
					<Button
						variant="link"
						onClick={ () => adjust.open( { picker: true } ) }
					>
						{ __( 'Receive stock', 'kishkin-stocker' ) }
					</Button>
				}
				emptyFiltered={ __(
					'No changes match these filters.',
					'kishkin-stocker'
				) }
				onClearFilters={ () =>
					onChangeView( historyViewFromQuery( {} ) )
				}
			/>
		</>
	);
}
